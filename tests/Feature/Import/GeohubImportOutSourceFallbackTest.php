<?php

namespace Wm\WmPackage\Tests\Feature\Import;

// Wm\WmPackage\Tests\ non è nell'autoload-dev del consumer (maphub): i trait si caricano a mano,
// come in ImportUgcTrackJobTest.
require_once __DIR__.'/../../Concerns/SharesGeohubConnectionWithLocal.php';
require_once __DIR__.'/../../Concerns/SimulatesGeohubOutSourceSchema.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Services\Import\GeohubImportService;
use Wm\WmPackage\Tests\Concerns\SharesGeohubConnectionWithLocal;
use Wm\WmPackage\Tests\Concerns\SimulatesGeohubOutSourceSchema;

/**
 * Ripiego sui dati collegati di Geohub (oc:8680): quando excerpt, description, from o to sono vuoti
 * su Geohub e l'elemento ha out_source_feature_id, l'import prende il valore dai tags di
 * out_source_features, come fa Geohub (EcPoi/EcTrack::setOutSourceValue()).
 *
 * Le righe Geohub sono nella forma che fetchData() ha dopo handleTranslatableAttributes(): sui POI
 * excerpt e description sono già array, sulle tracce sono stringhe JSON.
 */
class GeohubImportOutSourceFallbackTest extends TestCase
{
    use DatabaseTransactions, SharesGeohubConnectionWithLocal, SimulatesGeohubOutSourceSchema;

    private GeohubImportService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shareGeohubConnectionWithLocal();
        $this->simulateGeohubOutSourceSchema();
        $this->service = app(GeohubImportService::class);
    }

    public function test_fills_the_poi_excerpt_and_description_from_the_out_source_tags_when_empty(): void
    {
        $osfId = $this->insertOutSourceFeature([
            'excerpt' => ['it' => 'Testo breve'],
            'description' => ['it' => 'Descrizione lunga'],
        ]);

        $data = $this->service->applyOutSourceFallback([
            'id' => 1,
            'out_source_feature_id' => $osfId,
            'excerpt' => ['it' => ''],
            'description' => ['es' => null],
        ], 'ec_poi');

        $this->assertSame(['it' => 'Testo breve'], $data['excerpt']);
        $this->assertSame(['it' => 'Descrizione lunga'], $data['description']);
    }

    public function test_fills_the_track_excerpt_description_from_and_to_from_the_out_source_tags_when_empty(): void
    {
        $osfId = $this->insertOutSourceFeature([
            'excerpt' => ['it' => 'Testo breve'],
            'description' => ['it' => 'Descrizione lunga'],
            'from' => 'San Lorenzo a Vaccoli',
            'to' => 'Lucca',
        ]);

        $data = $this->service->applyOutSourceFallback([
            'id' => 1,
            'out_source_feature_id' => $osfId,
            'excerpt' => '{"it":""}',
            'description' => null,
            'from' => null,
            'to' => '',
        ], 'ec_track');

        $this->assertSame(['it' => 'Testo breve'], $data['excerpt']);
        $this->assertSame(['it' => 'Descrizione lunga'], $data['description']);
        $this->assertSame('San Lorenzo a Vaccoli', $data['from']);
        $this->assertSame('Lucca', $data['to']);
    }

    public function test_strips_html_from_the_track_excerpt_taken_from_the_tags(): void
    {
        $osfId = $this->insertOutSourceFeature([
            'excerpt' => ['it' => '<p>Testo <strong>breve</strong></p>', 'en' => '<p>Short</p>'],
            'description' => ['it' => '<p>Descrizione</p>'],
        ]);

        $data = $this->service->applyOutSourceFallback([
            'id' => 1,
            'out_source_feature_id' => $osfId,
            'excerpt' => null,
            'description' => null,
        ], 'ec_track');

        $this->assertSame(['it' => 'Testo breve', 'en' => 'Short'], $data['excerpt']);
        // Geohub toglie l'HTML solo dall'excerpt.
        $this->assertSame(['it' => '<p>Descrizione</p>'], $data['description']);
    }

    public function test_keeps_html_in_the_poi_excerpt_taken_from_the_tags(): void
    {
        $osfId = $this->insertOutSourceFeature(['excerpt' => ['it' => '<p>Testo</p>']]);

        $data = $this->service->applyOutSourceFallback([
            'id' => 1,
            'out_source_feature_id' => $osfId,
            'excerpt' => null,
        ], 'ec_poi');

        $this->assertSame(['it' => '<p>Testo</p>'], $data['excerpt']);
    }

    public function test_treats_a_field_whose_first_language_is_empty_as_empty(): void
    {
        $osfId = $this->insertOutSourceFeature(['excerpt' => ['it' => 'Dai tags']]);

        $poi = $this->service->applyOutSourceFallback([
            'id' => 1,
            'out_source_feature_id' => $osfId,
            'excerpt' => ['it' => '', 'en' => 'Hello'],
        ], 'ec_poi');
        $track = $this->service->applyOutSourceFallback([
            'id' => 1,
            'out_source_feature_id' => $osfId,
            'excerpt' => '{"it":"","en":"Hello"}',
        ], 'ec_track');

        $this->assertSame(['it' => 'Dai tags'], $poi['excerpt']);
        $this->assertSame(['it' => 'Dai tags'], $track['excerpt']);
    }

    public function test_treats_null_empty_string_and_a_null_only_language_as_empty(): void
    {
        $osfId = $this->insertOutSourceFeature(['excerpt' => ['it' => 'Dai tags']]);

        foreach ([null, '', '{}', '{"es":null}', ['es' => null], []] as $empty) {
            $data = $this->service->applyOutSourceFallback([
                'id' => 1,
                'out_source_feature_id' => $osfId,
                'excerpt' => $empty,
            ], 'ec_track');

            $this->assertSame(['it' => 'Dai tags'], $data['excerpt'], 'valore vuoto: '.json_encode($empty));
        }
    }

    public function test_keeps_a_field_that_is_not_empty(): void
    {
        $osfId = $this->insertOutSourceFeature([
            'excerpt' => ['it' => 'Dai tags'],
            'from' => 'Dai tags',
        ]);

        $data = $this->service->applyOutSourceFallback([
            'id' => 1,
            'out_source_feature_id' => $osfId,
            'excerpt' => '{"it":"Salvato su Geohub"}',
            'from' => 'Salvato su Geohub',
        ], 'ec_track');

        $this->assertSame('{"it":"Salvato su Geohub"}', $data['excerpt']);
        $this->assertSame('Salvato su Geohub', $data['from']);
    }

    public function test_leaves_the_row_unchanged_without_out_source_feature_id(): void
    {
        $row = ['id' => 1, 'out_source_feature_id' => null, 'excerpt' => null];

        $this->assertSame($row, $this->service->applyOutSourceFallback($row, 'ec_track'));
    }

    public function test_leaves_the_row_unchanged_when_the_out_source_feature_does_not_exist(): void
    {
        $row = ['id' => 1, 'out_source_feature_id' => 987654321, 'excerpt' => null];

        $this->assertSame($row, $this->service->applyOutSourceFallback($row, 'ec_track'));
    }

    public function test_leaves_the_field_unchanged_when_the_tags_do_not_have_it(): void
    {
        $osfId = $this->insertOutSourceFeature(['name' => ['it' => 'Solo il nome']]);
        $row = ['id' => 1, 'out_source_feature_id' => $osfId, 'excerpt' => null, 'from' => ''];

        $this->assertSame($row, $this->service->applyOutSourceFallback($row, 'ec_track'));
    }

    public function test_does_nothing_for_an_entity_without_out_source_fallback(): void
    {
        $osfId = $this->insertOutSourceFeature(['excerpt' => ['it' => 'Dai tags']]);
        $row = ['id' => 1, 'out_source_feature_id' => $osfId, 'excerpt' => null];

        $this->assertSame($row, $this->service->applyOutSourceFallback($row, 'ugc_poi'));
    }

    /**
     * Il collegamento con l'import vero: fetchData() su ec_tracks applica il ripiego. Gli altri test
     * chiamano applyOutSourceFallback() direttamente, e resterebbero verdi anche se la chiamata in
     * fetchData() sparisse.
     */
    public function test_fetch_data_applies_the_fallback_to_a_geohub_track(): void
    {
        $this->addGeohubColumns('ec_tracks', ['excerpt', 'description', 'from', 'to']);
        $outSourceFeatureId = $this->insertOutSourceFeature([
            'excerpt' => ['it' => '<p>Testo breve</p>'],
            'from' => 'San Lorenzo a Vaccoli',
            'to' => 'Lucca',
        ]);
        $app = App::factory()->createQuietly();
        $trackId = DB::table('ec_tracks')->insertGetId([
            'name' => json_encode(['it' => 'Traccia Geohub']),
            'properties' => json_encode([]),
            'app_id' => $app->id,
            'geometry' => DB::raw("ST_GeomFromText('LINESTRINGZ(11 44 0, 11.1 44.1 0)', 4326)"),
            'excerpt' => '{"it":""}',
            'from' => null,
            'to' => null,
            'out_source_feature_id' => $outSourceFeatureId,
        ]);

        $data = $this->service->fetchData($trackId, 'ec_tracks');

        $this->assertSame(['it' => 'Testo breve'], $data['excerpt']);
        $this->assertSame('San Lorenzo a Vaccoli', $data['from']);
        $this->assertSame('Lucca', $data['to']);
    }

    /**
     * Come sopra, per i POI: oltre al ripiego, controlla che il valore arrivi in properties.
     */
    public function test_fetch_data_applies_the_fallback_to_a_geohub_poi(): void
    {
        $this->addGeohubColumns('ec_pois', ['excerpt', 'description']);
        $outSourceFeatureId = $this->insertOutSourceFeature([
            'excerpt' => ['it' => '<p>Testo breve</p>'],
            'description' => ['it' => 'Descrizione lunga'],
        ]);
        $app = App::factory()->createQuietly();
        $poiId = DB::table('ec_pois')->insertGetId([
            'name' => json_encode(['it' => 'POI Geohub']),
            'properties' => json_encode([]),
            'app_id' => $app->id,
            'geometry' => DB::raw("ST_GeomFromText('POINTZ(11 44 0)', 4326)"),
            'excerpt' => '{"es":null}',
            'description' => '{"it":""}',
            'out_source_feature_id' => $outSourceFeatureId,
        ]);

        $properties = $this->service->transformProperties($this->service->fetchData($poiId, 'ec_pois'), 'ec_poi');

        $this->assertSame(['it' => '<p>Testo breve</p>'], $properties['excerpt']);
        $this->assertSame(['it' => 'Descrizione lunga'], $properties['description']);
    }

    public function test_the_track_excerpt_taken_from_the_tags_reaches_properties_through_the_transformer(): void
    {
        $osfId = $this->insertOutSourceFeature([
            'excerpt' => ['it' => '<p>Testo</p>'],
            'from' => 'San Lorenzo a Vaccoli',
        ]);

        $data = $this->service->applyOutSourceFallback([
            'id' => 1,
            'out_source_feature_id' => $osfId,
            'excerpt' => '{"it":""}',
            'description' => '{"it":"Descrizione"}',
            'from' => null,
            'to' => 'Lucca',
        ], 'ec_track');
        $properties = $this->service->transformProperties($data, 'ec_track');

        $this->assertSame(['it' => 'Testo'], $properties['excerpt']);
        $this->assertSame(['it' => 'Descrizione'], $properties['description']);
        $this->assertSame('San Lorenzo a Vaccoli', $properties['from']);
        $this->assertSame('Lucca', $properties['to']);
    }

    /**
     * Aggiunge le colonne di Geohub che la tabella locale non ha, dentro la transazione del test:
     * DatabaseTransactions le annulla alla fine.
     *
     * @param  array<int, string>  $textColumns
     */
    private function addGeohubColumns(string $tableName, array $textColumns): void
    {
        Schema::table($tableName, function (Blueprint $table) use ($tableName, $textColumns) {
            foreach ($textColumns as $column) {
                if (! Schema::hasColumn($tableName, $column)) {
                    $table->text($column)->nullable();
                }
            }
            if (! Schema::hasColumn($tableName, 'out_source_feature_id')) {
                $table->unsignedBigInteger('out_source_feature_id')->nullable();
            }
        });
    }
}
