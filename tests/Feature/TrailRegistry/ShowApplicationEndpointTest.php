<?php

use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Nova\Fields\ActionFields;
use Wm\WmPackage\Http\Controllers\Api\TrailRegistry\ShowApplicationController;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Tests\Feature\TrailRegistry\Support\ShardTrailApplication;
use Wm\WmPackage\TrailRegistry\Enums\TrailApplicationStatus;
use Wm\WmPackage\TrailRegistry\Enums\TrailCodeStatus;
use Wm\WmPackage\TrailRegistry\Models\TrailApplication;
use Wm\WmPackage\TrailRegistry\Nova\Actions\ApproveTrailApplication;
use Wm\WmPackage\TrailRegistry\Schema\ApplicationSchema;
use Wm\WmPackage\TrailRegistry\TrailRegistryService;

/**
 * L'endpoint di stato di una domanda (oc:8968).
 *
 * E' l'unico punto da cui chi chiama legge la domanda, e non cambia nulla: si
 * interroga in polling. Le rotte vivono nello shard e nel package non
 * esistono: qui se ne registra una al volo, con un nome neutro.
 */
beforeEach(function () {
    runTrailRegistryStubs();
    config(['wm-package.features.trail_registry.enabled' => true]);

    Bus::fake();
    DB::statement('ALTER SEQUENCE apps_id_seq RESTART WITH 1');
    config(['wm-package.shard_name' => 'wm_package_testing']);
    App::factory()->createQuietly();
    Storage::fake(config('media-library.disk_name', 'wmfe'));
    Storage::fake('wmfe');
    Storage::fake('public');

    Route::get('/test-trail-registry/applications/{application}', ShowApplicationController::class)
        ->middleware(['auth:api', SubstituteBindings::class])
        ->name('trail-registry-test.applications.show');

    config(['jwt.secret' => 'segreto-di-prova-per-il-guard-api']);
    $this->actingAs(User::factory()->create(), 'api');
});

function showApplication(TrailApplication|int $application)
{
    $id = $application instanceof TrailApplication ? $application->getKey() : $application;

    return test()->getJson(route('trail-registry-test.applications.show', $id));
}

/**
 * Scrive `dem_data` da SQL, come fa il calcolo vero.
 */
function statusDemData(TrailApplication $application, array $demData): void
{
    DB::update(
        "UPDATE trail_applications SET properties = jsonb_set(CASE WHEN jsonb_typeof(properties) = 'object' THEN properties ELSE '{}'::jsonb END, '{dem_data}', ?::jsonb) WHERE id = ?",
        [json_encode($demData), $application->getKey()]
    );
}

/**
 * Scrive la geometria da SQL, come il resto del package: mai dall'ORM.
 */
function statusGeometry(TrailApplication $application, string $wkt): void
{
    DB::update('UPDATE trail_applications SET geometry = ST_GeomFromText(?, 4326)::geography WHERE id = ?', [$wkt, $application->getKey()]);
}

/**
 * Una domanda con il suo codice riservato, portati entrambi nello stato
 * indicato. Lo stato si scrive da SQL: il modello e' geometrico, e risalvarlo
 * via Eloquent corrompe la geometria.
 */
function applicationWithCode(TrailApplicationStatus $status, TrailCodeStatus $codeStatus, ?string $rejectionReason = null): TrailApplication
{
    makeSector('ZNUB5', 'POLYGON((0 0, 0 10, 10 10, 10 0, 0 0))');

    $application = TrailApplication::factory()->complete()->create();
    statusGeometry($application, 'MULTILINESTRING Z ((1 1 100, 2 2 200))');
    $code = app(TrailRegistryService::class)->reserve($application->refresh());

    $code->newQuery()->whereKey($code->getKey())->update(['status' => $codeStatus->value]);
    $application->newQuery()->whereKey($application->getKey())->update([
        'status' => $status->value,
        'closure_reason' => $rejectionReason,
    ]);

    return $application->refresh();
}

it('legge una domanda in compilazione senza numero e senza motivo', function () {
    $application = TrailApplication::factory()->complete()->create();

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('id', $application->getKey())
        ->assertJsonPath('status', 'under_compilation')
        ->assertJsonPath('code', null)
        ->assertJsonPath('closure_reason', null)
        ->assertJsonStructure(['id', 'submitted_data', 'attachments', 'status', 'dem_data', 'dem_status', 'code', 'approved_data', 'closure_reason']);
});

it('restituisce i dati dichiarati come sono stati registrati, senza la versione dello schema', function () {
    $application = TrailApplication::factory()->create(['name' => 'Sentiero del Monte Arcosu']);
    $application->writeApiData([
        'from' => 'Case Marganai',
        'distance' => '12.5',
        'activities' => ['hiking', 'mtb'],
        'difficulty' => ['hiking' => 'EE'],
        'keeping_subjects' => [],
        ApplicationSchema::VERSION_KEY => '1',
    ]);

    showApplication($application)
        ->assertOk()
        ->assertExactJson([
            'id' => $application->getKey(),
            'submitted_data' => [
                'name' => 'Sentiero del Monte Arcosu',
                'from' => 'Case Marganai',
                'distance' => '12.5',
                'activities' => ['hiking', 'mtb'],
                'difficulty' => ['hiking' => 'EE'],
                'keeping_subjects' => [],
            ],
            'attachments' => [
                'report' => 0,
                'trail_data_sheet' => 0,
                'authorizations' => 0,
                'maintenance_plan' => 0,
                'photo_1' => 0,
                'photo_2' => 0,
                'photo_3' => 0,
                'photo_4' => 0,
                'photo_5' => 0,
            ],
            'status' => 'under_review',
            'dem_data' => null,
            'dem_status' => 'computed',
            'code' => null,
            'approved_data' => null,
            'closure_reason' => null,
        ]);
});

it('conta gli allegati caricati per collection, con zero dove mancano', function () {
    $application = TrailApplication::factory()->create();
    $application->addMedia(UploadedFile::fake()->create('relazione.pdf', 10, 'application/pdf'))->toMediaCollection('report');
    $application->addMedia(UploadedFile::fake()->image('uno.jpg'))->toMediaCollection('photo_1');
    $application->addMedia(UploadedFile::fake()->image('due.jpg', 20, 20))->toMediaCollection('photo_2');

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('attachments.report', 1)
        ->assertJsonPath('attachments.photo_1', 1)
        ->assertJsonPath('attachments.photo_2', 1)
        ->assertJsonPath('attachments.photo_3', 0)
        ->assertJsonPath('attachments.photo_4', 0)
        ->assertJsonPath('attachments.photo_5', 0)
        ->assertJsonPath('attachments.trail_data_sheet', 0)
        ->assertJsonPath('attachments.maintenance_plan', 0)
        ->assertJsonPath('attachments.authorizations', 0);
});

it('non trasmette una domanda completa: leggere non cambia nulla', function () {
    // E' la ragione per cui la lettura e' un endpoint a se': una domanda
    // completa in compilazione, letta, non deve finire in istruttoria.
    $application = TrailApplication::factory()->complete()->create();

    showApplication($application)->assertOk();
    showApplication($application)->assertOk();

    expect($application->refresh()->status)->toBe(TrailApplicationStatus::UnderCompilation);
});

it('non mostra il numero riservato durante l istruttoria', function () {
    // Il riservato puo' ancora cambiare: mostrato ora, chi chiama lo
    // tratterebbe come definitivo.
    $application = applicationWithCode(TrailApplicationStatus::UnderReview, TrailCodeStatus::Reserved);

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('status', 'under_review')
        ->assertJsonPath('code', null);
});

it('mostra il numero del sentiero a domanda approvata', function () {
    // Approvata con l'action vera, non scrivendo lo stato: un codice assegnato
    // deve appartenere a un sentiero (vincolo `holder_check`), e il sentiero
    // lo crea l'approvazione.
    $application = applicationWithCode(TrailApplicationStatus::UnderReview, TrailCodeStatus::Reserved);
    (new ApproveTrailApplication)->handle(new ActionFields(collect(), collect()), collect([$application]));
    $application->refresh();

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('code', 'ZNUB500')
        ->assertJsonPath('closure_reason', null);
});

it('mostra il motivo a domanda respinta, e nessun numero', function () {
    $application = applicationWithCode(TrailApplicationStatus::Rejected, TrailCodeStatus::Released, 'Tracciato sovrapposto al sentiero 105');

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('status', 'rejected')
        ->assertJsonPath('closure_reason', 'Tracciato sovrapposto al sentiero 105')
        ->assertJsonPath('code', null);
});

it('non mostra un motivo rimasto scritto su una domanda che non e respinta', function () {
    // Il motivo appartiene al respingimento: se una domanda torna in
    // istruttoria con il campo ancora valorizzato, non e' un esito.
    $application = applicationWithCode(TrailApplicationStatus::UnderReview, TrailCodeStatus::Reserved, 'Motivo di un esito precedente');

    showApplication($application)->assertOk()->assertJsonPath('closure_reason', null);
});

// `dem_status` segue `needsDem()`, il criterio che decide se il calcolo viene
// riaccodato: con una geometria valida e i dati assenti il calcolo e' davvero in
// arrivo.
it('dichiara il calcolo in elaborazione se i dati tecnici mancano e la geometria e valida', function () {
    $application = TrailApplication::factory()->complete()->create();
    statusGeometry($application, 'MULTILINESTRING Z ((1 1 100, 2 2 200))');

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('dem_status', 'processing')
        ->assertJsonPath('dem_data', null);
});

it('non promette il calcolo se la geometria manca, perche nessun ricalcolo ripartirebbe', function () {
    $application = TrailApplication::factory()->complete()->create();

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('dem_status', 'computed')
        ->assertJsonPath('dem_data', null);
});

it('non promette il calcolo se la geometria non e valida', function () {
    $application = TrailApplication::factory()->complete()->create();
    statusGeometry($application, 'MULTILINESTRING Z ((1 1 0, 1 1 0))');
    expect(DB::selectOne('SELECT ST_IsValid(geometry::geometry) AS v FROM trail_applications WHERE id = ?', [$application->getKey()])->v)->toBeFalse();

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('dem_status', 'computed')
        ->assertJsonPath('dem_data', null);
});

it('dichiara il calcolo in elaborazione se i dati ci sono ma le quote sono tutte a zero', function () {
    $application = TrailApplication::factory()->complete()->create();
    statusGeometry($application, 'MULTILINESTRING Z ((1 1 0, 2 2 0))');
    statusDemData($application, ['distance' => 12.5]);

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('dem_status', 'processing')
        ->assertJsonPath('dem_data.distance', 12.5);
});

it('restituisce i dati tecnici gia calcolati', function () {
    $application = TrailApplication::factory()->complete()->create();
    statusGeometry($application, 'MULTILINESTRING Z ((1 1 100, 2 2 200))');
    statusDemData($application, ['distance' => 12.5, 'ascent' => 340]);

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('dem_status', 'computed')
        ->assertJsonPath('dem_data.distance', 12.5)
        ->assertJsonPath('dem_data.ascent', 340);
});

it('su un risultato parziale restituisce cio che c e senza promettere il completamento', function () {
    $application = TrailApplication::factory()->complete()->create();
    statusGeometry($application, 'MULTILINESTRING Z ((1 1 100, 2 2 200))');
    statusDemData($application, ['distance' => 12.5, 'ascent' => null, 'duration_forward' => null]);

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('dem_status', 'computed')
        ->assertJsonPath('dem_data.distance', 12.5)
        ->assertJsonPath('dem_data.ascent', null);
});

it('risponde allo stesso modo su una domanda d ufficio e su un identificatore inesistente', function () {
    $office = TrailApplication::factory()->complete()->create(['source' => 'office']);
    $missingId = $office->getKey() + 1000;

    $onOffice = showApplication($office);
    $onMissing = showApplication($missingId);

    expect($onOffice->status())->toBe(404)
        ->and($onMissing->status())->toBe(404);

    // Il corpo e' lo stesso a meno dell'identificatore, quando l'handler lo cita.
    $normalize = fn ($response, $id) => str_replace((string) $id, '{id}', $response->getContent());
    expect($normalize($onOffice, $office->getKey()))->toBe($normalize($onMissing, $missingId));
});

it('legge la domanda anche con la classe che lo shard ha configurato', function () {
    $application = TrailApplication::factory()->complete()->create();
    config(['wm-package.features.trail_registry.models.application' => ShardTrailApplication::class]);

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('id', $application->getKey())
        ->assertJsonPath('status', 'under_compilation');
});

/**
 * Una domanda approvata con l'action vera, poi con la decisione riscritta da
 * SQL: sostituisce le scelte dell'operatore senza seminare le tassonomie.
 * `approve()` non sincronizza le properties sull'istanza passata: si ricarica.
 *
 * @param  array<string, mixed>  $decision
 */
function approvedApplication(array $decision = []): TrailApplication
{
    $application = applicationWithCode(TrailApplicationStatus::UnderReview, TrailCodeStatus::Reserved);
    (new ApproveTrailApplication)->handle(new ActionFields(collect(), collect()), collect([$application]));

    if ($decision !== []) {
        DB::update(
            'UPDATE trail_applications SET properties = properties || ?::jsonb WHERE id = ?',
            [json_encode($decision), $application->getKey()]
        );
    }

    return $application->fresh();
}

it('restituisce la decisione accanto alla proposta', function () {
    $application = approvedApplication([
        'approved_activities' => ['hiking', 'mtb'],
        'approved_difficulty' => ['hiking-difficulty' => 'E'],
        'approved_primary_activity' => 'mtb',
        'approved_at' => '2026-11-24T10:15:00+00:00',
    ]);
    $application->writeApiData([
        'activities' => ['hiking'],
        'primary_activity' => 'hiking',
        ApplicationSchema::VERSION_KEY => '1',
    ]);

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('submitted_data.primary_activity', 'hiking')
        ->assertJsonPath('approved_data.primary_activity', 'mtb')
        ->assertJsonPath('approved_data.activities', ['hiking', 'mtb'])
        ->assertJsonPath('approved_data.difficulty', ['hiking-difficulty' => 'E'])
        ->assertJsonPath('approved_data.approved_at', '2026-11-24T10:15:00+00:00');
});

/**
 * Attacca al sentiero della domanda una classificazione, e restituisce l'identifier della
 * famiglia e quello del termine.
 *
 * Gli identifier sono unici: un identifier fisso gia' presente fa scattare il controllo dei
 * doppioni di `TaxonomyObserver`, e quali tassonomie esistano dipende dallo shard.
 *
 * @return array{0: string, 1: string}
 */
function classifyApplicationTrack(TrailApplication $application, string $prefix): array
{
    $track = $application->activeCode?->ecTrack;
    expect($track)->not->toBeNull();

    $family = TaxonomyTerm::create([
        'identifier' => $prefix.'-'.uniqid(),
        'name' => ['it' => 'Famiglia di prova'],
    ]);
    $term = TaxonomyTerm::create([
        'identifier' => $prefix.'-term-'.uniqid(),
        'parent_id' => $family->id,
        'name' => ['it' => 'Termine di prova'],
    ]);
    $track->taxonomyTerms()->attach($term->id);

    return [(string) $family->identifier, (string) $term->identifier];
}

it('restituisce le classificazioni del sentiero che il Catasto dichiara', function () {
    $application = approvedApplication(['approved_at' => '2026-11-24T10:15:00+00:00']);

    [$validationFamily, $validationTerm] = classifyApplicationTrack($application, 'validation');
    [$walkabilityFamily, $walkabilityTerm] = classifyApplicationTrack($application, 'walkability');

    config(['wm-package.features.trail_registry.api.track_taxonomies' => [
        'validation_status' => $validationFamily,
        'walkability_status' => $walkabilityFamily,
    ]]);

    showApplication($application->fresh())
        ->assertOk()
        ->assertJsonPath('approved_data.validation_status', $validationTerm)
        ->assertJsonPath('approved_data.walkability_status', $walkabilityTerm);
});

it('restituisce null per una classificazione che il sentiero non ha', function () {
    $application = approvedApplication(['approved_at' => '2026-11-24T10:15:00+00:00']);

    config(['wm-package.features.trail_registry.api.track_taxonomies' => [
        'validation_status' => 'una-famiglia-che-il-sentiero-non-porta',
    ]]);

    // La chiave c'e' lo stesso: chi legge non deve distinguere «assente» da «non classificato».
    showApplication($application->fresh())
        ->assertOk()
        ->assertJsonPath('approved_data.validation_status', null)
        ->assertJsonStructure(['approved_data' => ['validation_status']]);
});

it('non aggiunge classificazioni dove il Catasto non ne dichiara', function () {
    $application = approvedApplication(['approved_at' => '2026-11-24T10:15:00+00:00']);

    // E' il default del package: quali classificazioni esistano lo sa lo shard, non questo codice.
    config(['wm-package.features.trail_registry.api.track_taxonomies' => []]);

    $decision = showApplication($application->fresh())->assertOk()->json('approved_data');

    expect(array_keys($decision))
        ->toBe(['activities', 'difficulty', 'primary_activity', 'approved_at']);
});

it('non restituisce una decisione su una domanda non ancora approvata', function () {
    $application = applicationWithCode(TrailApplicationStatus::UnderReview, TrailCodeStatus::Reserved);

    showApplication($application)->assertOk()->assertJsonPath('approved_data', null);
});

it('non restituisce una decisione su una domanda respinta', function () {
    $application = applicationWithCode(TrailApplicationStatus::Rejected, TrailCodeStatus::Released, 'Motivo');

    showApplication($application)->assertOk()->assertJsonPath('approved_data', null);
});

it('restituisce una decisione senza scelte come decisione presa, con la difficolta come oggetto', function () {
    $application = approvedApplication();

    $response = showApplication($application)->assertOk();

    $response->assertJsonPath('approved_data.activities', [])
        ->assertJsonPath('approved_data.primary_activity', null);
    expect($response->json('approved_data.approved_at'))->not->toBeNull()
        ->and($response->getContent())->toContain('"difficulty":{}');
});

it('tollera una domanda approvata prima che la decisione venisse registrata', function () {
    $application = approvedApplication();
    DB::update(
        "UPDATE trail_applications SET properties = properties - 'approved_activities' - 'approved_difficulty' - 'approved_primary_activity' - 'approved_at' WHERE id = ?",
        [$application->getKey()]
    );

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('status', 'approved')
        ->assertJsonPath('approved_data', null);
});

/**
 * Semina quanto serve alle scelte reali: le attivita' `hiking` e `mtb`, la
 * famiglia della primaria e le due scale di difficolta'. Copia di
 * `seedChoicesTaxonomy()` di ApproveTrailApplicationTest, con altro nome: le
 * funzioni dei test sono globali e due definizioni uguali andrebbero in
 * conflitto nella suite intera.
 */
function seedStatusChoicesTaxonomy(): void
{
    foreach (['hiking', 'mtb'] as $identifier) {
        DB::table('taxonomy_activities')->insert([
            'name' => json_encode(['it' => $identifier]),
            'identifier' => $identifier,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $families = [
        'primary-activity' => ['hiking', 'mtb'],
        'hiking-difficulty' => ['E', 'EE'],
        'mtb-difficulty' => ['BC', 'OC'],
    ];

    foreach ($families as $family => $suffixes) {
        $parentId = DB::table('taxonomy_terms')->insertGetId([
            'identifier' => $family,
            'name' => json_encode(['it' => $family]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($suffixes as $position => $suffix) {
            DB::table('taxonomy_terms')->insert([
                'identifier' => "{$family}-{$suffix}",
                'name' => json_encode(['it' => $suffix]),
                'parent_id' => $parentId,
                'sort_order' => $position,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}

it('legge dall endpoint la decisione scritta dall approvazione vera, con le sue chiavi', function () {
    // Lega i nomi delle chiavi fra chi le scrive (TrailRegistryService) e chi
    // le legge (l'endpoint): una rinomina da una parte sola rompe questo test.
    Storage::fake('wmfe');
    seedStatusChoicesTaxonomy();
    $application = applicationWithCode(TrailApplicationStatus::UnderReview, TrailCodeStatus::Reserved);
    $application->writeApiData(['activities' => ['hiking'], 'primary_activity' => 'hiking', ApplicationSchema::VERSION_KEY => '1']);

    app(TrailRegistryService::class)->approve($application->fresh(), null, [
        'activities' => ['hiking', 'mtb'],
        'difficulty' => ['hiking-difficulty' => 'EE'],
        'primary_activity' => 'mtb',
    ]);

    $response = showApplication($application)->assertOk();

    $response->assertJsonPath('status', 'approved')
        ->assertJsonPath('submitted_data.primary_activity', 'hiking')
        ->assertJsonPath('approved_data.activities', ['hiking', 'mtb'])
        ->assertJsonPath('approved_data.difficulty', ['hiking-difficulty' => 'EE'])
        ->assertJsonPath('approved_data.primary_activity', 'mtb');
    expect(Carbon::parse($response->json('approved_data.approved_at'))->isToday())->toBeTrue()
        ->and($response->json('approved_data.approved_at'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/');
});

it('non restituisce la decisione se lo stato non e approvato, anche con le chiavi nelle properties', function (TrailApplicationStatus $status) {
    $application = applicationWithCode($status, $status === TrailApplicationStatus::Rejected ? TrailCodeStatus::Released : TrailCodeStatus::Reserved);
    DB::update(
        'UPDATE trail_applications SET properties = properties || ?::jsonb WHERE id = ?',
        [json_encode([
            'approved_activities' => ['hiking'],
            'approved_difficulty' => [],
            'approved_primary_activity' => 'hiking',
            'approved_at' => '2026-11-24T10:15:00+00:00',
        ]), $application->getKey()]
    );

    showApplication($application)->assertOk()->assertJsonPath('approved_data', null);
})->with([
    'under_review' => TrailApplicationStatus::UnderReview,
    'rejected' => TrailApplicationStatus::Rejected,
]);

it('restituisce lo stato annullato con la sua motivazione', function () {
    $application = TrailApplication::factory()->cancelled()->create([
        'closure_reason' => 'Ritirata dal richiedente',
    ]);

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('status', 'cancelled')
        ->assertJsonPath('closure_reason', 'Ritirata dal richiedente');
});

it('restituisce una domanda annullata senza motivazione con closure_reason nullo', function () {
    $application = TrailApplication::factory()->cancelled()->create();

    showApplication($application)
        ->assertOk()
        ->assertJsonPath('status', 'cancelled')
        ->assertJsonPath('closure_reason', null);
});
