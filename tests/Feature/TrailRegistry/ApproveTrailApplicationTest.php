<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Laravel\Nova\Fields\ActionFields;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\Engine;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackDemJob;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Services\Models\EcTrackService;
use Wm\WmPackage\TrailRegistry\Enums\TrailApplicationStatus;
use Wm\WmPackage\TrailRegistry\Enums\TrailCodeStatus;
use Wm\WmPackage\TrailRegistry\Exceptions\InvalidTrailChoicesException;
use Wm\WmPackage\TrailRegistry\Models\TrailApplication;
use Wm\WmPackage\TrailRegistry\Nova\Actions\ApproveTrailApplication;
use Wm\WmPackage\TrailRegistry\Nova\Actions\RejectTrailApplication;
use Wm\WmPackage\TrailRegistry\TrailRegistryService;

beforeEach(function () {
    runTrailRegistryStubs();

    // EcTrackObserver mette in coda UpdateEcTrack3DDemJob, che chiama davvero
    // un servizio esterno; App::factory()->create() farebbe scattare
    // AppObserver::saved() (shard_name non configurato in questo ambiente).
    Bus::fake();
    // La sequenza si riavvia da 1 perche' MediaObserver, quando il modello
    // padre non ha una colonna `app_id` (e trail_applications non ce l'ha),
    // ripiega sull'app 1: senza un'App con quell'id l'insert del media viola
    // la chiave esterna. Riguarda solo l'ambiente di test.
    DB::statement('ALTER SEQUENCE apps_id_seq RESTART WITH 1');
    // Le conversioni media di GeometryModel passano da StorageService, che
    // pretende uno shard: in questo ambiente non e' configurato e il getter
    // tipizzato solleva.
    config(['wm-package.shard_name' => 'wm_package_testing']);
    App::factory()->createQuietly();

    makeSector('ZNUB5', 'POLYGON((0 0, 0 10, 10 10, 10 0, 0 0))');

    $this->application = TrailApplication::factory()->create(['name' => 'Domanda del monte']);
    DB::statement(
        'UPDATE trail_applications SET geometry = ST_GeomFromText(?, 4326) WHERE id = ?',
        ['MULTILINESTRING Z ((1 1 0, 2 2 0))', $this->application->id]
    );
    $this->application->refresh();

    $this->code = app(TrailRegistryService::class)->reserve($this->application);
});

function emptyActionFields(): ActionFields
{
    return new ActionFields(collect(), collect());
}

it('approvando crea il sentiero, gli attacca la geometria e assegna il codice', function () {
    $before = EcTrack::count();

    (new ApproveTrailApplication)->handle(
        emptyActionFields(),
        collect([$this->application->fresh()]),
    );

    expect(EcTrack::count())->toBe($before + 1);

    $track = EcTrack::latest('id')->first();
    expect($track->name)->toBe('Domanda del monte');

    $wkt = DB::selectOne('SELECT ST_AsText(geometry::geometry) AS wkt FROM ec_tracks WHERE id = ?', [$track->id])->wkt;
    expect($wkt)->toContain('MULTILINESTRING');

    $code = $this->code->fresh();
    expect($code->status)->toBe(TrailCodeStatus::Assigned)
        ->and($code->ec_track_id)->toBe($track->id)
        ->and($code->code)->toBe('ZNUB500')
        ->and($code->trail_application_id)->toBe($this->application->id);

    expect($this->application->fresh()->status)->toBe(TrailApplicationStatus::Approved);
});

it('dopo una rinomina il registro mostra il nome nuovo e l EcTrack nasce con quello', function () {
    // La rinomina e' quella del form di Nova sulle istanze d'ufficio (oc:9180):
    // un update del modello, non una scrittura SQL.
    $this->application->update(['name' => 'Sentiero del Monte Linas']);

    expect($this->code->refresh()->denomination)->toBe('Sentiero del Monte Linas');

    (new ApproveTrailApplication)->handle(
        emptyActionFields(),
        collect([$this->application->fresh()]),
    );

    $track = EcTrack::latest('id')->first();
    expect($track->getTranslation('name', 'it'))->toBe('Sentiero del Monte Linas');
});

it('approvando due volte non crea due sentieri', function () {
    $action = new ApproveTrailApplication;

    $action->handle(emptyActionFields(), collect([$this->application->fresh()]));
    $before = EcTrack::count();
    $action->handle(emptyActionFields(), collect([$this->application->fresh()]));

    expect(EcTrack::count())->toBe($before);
});

it('attacca al sentiero il tipo configurato dal consumer', function () {
    // Niente factory: HasPackageFactory non ne risolve una per
    // TaxonomyActivity in questo ambiente (vedi CLAUDE.md del package).
    // Insert diretto: TaxonomyActivity::create() farebbe scattare
    // TaxonomyObserver, che scrive su storage (shard_name non configurato in
    // questo ambiente); e HasPackageFactory non risolve una factory per
    // questo modello (vedi CLAUDE.md del package).
    $activityId = DB::table('taxonomy_activities')->insertGetId([
        'name' => json_encode(['it' => 'Sentiero']),
        'identifier' => 'hiking-trail',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $activity = TaxonomyActivity::findOrFail($activityId);
    config(['wm-package.features.trail_registry.trail_type_identifier' => 'hiking-trail']);
    // TaxonomyActivityablesObserver, sull'insert in pivot, costruisce
    // AppIconsService, che legge lo shard: in questo ambiente non e'
    // configurato e il getter tipizzato solleva.
    config(['wm-package.shard_name' => 'wm_package_testing']);
    // ...e da li' arriva al disco S3 reale per leggere icons.json.
    Storage::fake('wmfe');

    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    $track = EcTrack::latest('id')->first();

    expect($track->taxonomyActivities()->pluck('taxonomy_activities.id')->all())->toContain($activity->id);
});

it('approva comunque se la tassonomia del tipo non e configurata', function () {
    config(['wm-package.features.trail_registry.trail_type_identifier' => 'inesistente']);

    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    expect($this->application->fresh()->status)->toBe(TrailApplicationStatus::Approved);
});

it('respingendo libera il numero con la causa nella storia', function () {
    (new RejectTrailApplication)->handle(
        emptyActionFields(),
        collect([$this->application->fresh()]),
    );

    $code = $this->code->fresh();

    expect($code->status)->toBe(TrailCodeStatus::Released);
    expect($code->events->last()->reason)->toBe('application_rejected');
    expect($this->application->fresh()->status)->toBe(TrailApplicationStatus::Rejected);
});

it('non respinge un istanza gia approvata: il numero assegnato non torna libero', function () {
    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    $track = EcTrack::latest('id')->first();

    (new RejectTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    $code = $this->code->fresh();

    expect($code->status)->toBe(TrailCodeStatus::Assigned)
        ->and($code->ec_track_id)->toBe($track->id);
    expect($this->application->fresh()->status)->toBe(TrailApplicationStatus::Approved);
    expect($code->events->pluck('reason')->all())->not->toContain('application_rejected');

    // Il numero non torna proponibile a una seconda domanda.
    expect(app(TrailRegistryService::class)->availableNumbers('ZNUB5'))->not->toContain(0);
});

it('respingendo salva la motivazione insieme allo stato', function () {
    (new RejectTrailApplication)->handle(
        new ActionFields(collect(['closure_reason' => 'Tracciato sovrapposto al sentiero 105']), collect()),
        collect([$this->application->fresh()]),
    );

    $application = $this->application->fresh();

    expect($application->status)->toBe(TrailApplicationStatus::Rejected)
        ->and($application->closure_reason)->toBe('Tracciato sovrapposto al sentiero 105');
});

it('la motivazione del respingimento e obbligatoria e al massimo di 2000 caratteri', function () {
    // Le regole si verificano sul campo: chiamando handle() a mano Nova non
    // valida nulla, e un test senza motivazione passerebbe comunque (oc:8567).
    $field = collect((new RejectTrailApplication)->fields(NovaRequest::create('/')))
        ->firstWhere('attribute', 'closure_reason');

    expect($field)->not->toBeNull()
        ->and($field->rules)->toContain('required', 'max:2000');
});

it('non scrive la motivazione su un istanza gia approvata', function () {
    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    (new RejectTrailApplication)->handle(
        new ActionFields(collect(['closure_reason' => 'Motivo che non deve arrivare']), collect()),
        collect([$this->application->fresh()]),
    );

    $application = $this->application->fresh();

    expect($application->status)->toBe(TrailApplicationStatus::Approved)
        ->and($application->closure_reason)->toBeNull();
});

it('non approva un istanza gia respinta', function () {
    (new RejectTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    $before = EcTrack::count();

    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    expect(EcTrack::count())->toBe($before);
    expect($this->application->fresh()->status)->toBe(TrailApplicationStatus::Rejected);
});

it('mette in coda la catena degli observer per il sentiero creato', function () {
    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    // La catena e' quella di EcTrackService::createDataChain(), che l'INSERT
    // diretto non fa scattare: senza, il sentiero nasce senza quota,
    // dislivelli, pendenze, tassonomie territoriali ne indice di ricerca.
    // Sotto Bus::fake() si verifica che venga MESSA IN CODA, non eseguita.
    Bus::assertDispatched(UpdateEcTrackDemJob::class);
});

it('i valori manuali corretti in istruttoria restano sul sentiero dopo la catena', function () {
    // La factory valorizza `properties` come array jsonb (`[]`), non oggetto:
    // `COALESCE(properties, '{}'::jsonb) || ?::jsonb` su un array produce un
    // array con l'oggetto dentro (`[{"manual_data": ...}]`), non un oggetto
    // con la chiave `manual_data` — stesso schema usato dal job di update.
    DB::statement(
        "UPDATE trail_applications SET properties = CASE WHEN jsonb_typeof(properties) = 'object' THEN properties ELSE '{}'::jsonb END || ?::jsonb WHERE id = ?",
        [json_encode(['manual_data' => ['duration_forward' => 180]]), $this->application->id]
    );

    expect($this->application->fresh()->properties['manual_data']['duration_forward'])->toBe(180);

    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    $track = EcTrack::query()->latest('id')->first();
    app(EcTrackService::class)->updateManualData($track);

    expect($track->fresh()->properties['manual_data']['duration_forward'])->toBe(180);
});

it('il file originale arriva sul sentiero', function () {
    Storage::fake('public');
    Storage::fake('wmfe');

    $this->application->addMediaFromString(gpxContentForApproval())
        ->usingFileName('traccia.gpx')
        ->toMediaCollection(TrailApplication::ORIGINAL_GEOMETRY_COLLECTION);

    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$this->application->fresh()]));

    $track = EcTrack::query()->latest('id')->first();
    expect($track->getFirstMedia(TrailApplication::ORIGINAL_GEOMETRY_COLLECTION))->not->toBeNull();
});

function gpxContentForApproval(): string
{
    return '<?xml version="1.0"?><gpx version="1.1"><trk><trkseg><trkpt lat="1" lon="1"/><trkpt lat="2" lon="2"/></trkseg></trk></gpx>';
}

it('carica un allegato su un istanza e lo salva col model_type reale', function () {
    Storage::fake('public');

    $application = $this->application->fresh();
    $media = $application->addMediaFromString('contenuto')
        ->usingFileName('allegato.txt')
        ->toMediaCollection('default', 'public');

    expect($media->exists)->toBeTrue()
        ->and($media->model_type)->toBe(TrailApplication::class);

    expect(Storage::disk('public')->exists($media->getPathRelativeToRoot()))->toBeTrue();
});

it('approvando copia gli allegati sul sentiero, file compreso', function () {
    Storage::fake('public');

    $application = $this->application->fresh();
    $application->addMediaFromString('contenuto')
        ->usingFileName('allegato.txt')
        ->toMediaCollection('default', 'public');

    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$application->fresh()]));

    expect($this->application->fresh()->status)->toBe(TrailApplicationStatus::Approved);
    expect($this->code->fresh()->status)->toBe(TrailCodeStatus::Assigned);

    $track = EcTrack::latest('id')->first();
    $copied = $track->getMedia('default');

    // L'allegato deve ARRIVARE: la sola assenza di eccezioni passerebbe anche
    // con la copia rotta.
    expect($copied)->toHaveCount(1);
    expect($copied->first()->file_name)->toBe('allegato.txt');

    $path = $copied->first()->getPathRelativeToRoot();
    expect(Storage::disk('public')->exists($path))->toBeTrue();
    expect(Storage::disk('public')->get($path))->toBe('contenuto');

    // L'originale resta all'istanza: la copia non e' uno spostamento.
    expect($application->fresh()->getMedia('default'))->toHaveCount(1);
});

it('approvando non copia api_data sul sentiero', function () {
    $application = $this->application->fresh();
    $application->writeApiData([
        'from' => 'Baunei',
        'surveying_subjects' => [['subject' => 'person']],
    ]);

    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$application->fresh()]));

    $track = EcTrack::latest('id')->first();

    // I dati del canale API restano sull'istanza: sul sentiero finirebbero nel
    // GeoJSON pubblico, con dentro e-mail e nomi di persone fisiche
    // (oc:8960).
    expect($track->properties)->not->toHaveKey('api_data');
    expect($this->application->fresh()->api_data)->toHaveKey('surveying_subjects');
});

it('approvando non copia gli allegati dell istanza, ma continua a copiare gli altri', function () {
    Storage::fake('public');

    $application = $this->application->fresh();
    $application->addMediaFromString('relazione')
        ->usingFileName('relazione.pdf')
        ->toMediaCollection(TrailApplication::REPORT_COLLECTION, 'public');
    $application->addMediaFromString('contenuto')
        ->usingFileName('allegato.txt')
        ->toMediaCollection('default', 'public');

    (new ApproveTrailApplication)->handle(emptyActionFields(), collect([$application->fresh()]));

    $track = EcTrack::latest('id')->first();

    expect($track->getMedia(TrailApplication::REPORT_COLLECTION))->toBeEmpty()
        ->and($track->getMedia('default'))->toHaveCount(1);

    // E restano all'istanza, dove l'operatore li istruisce.
    expect($application->fresh()->getMedia(TrailApplication::REPORT_COLLECTION))->toHaveCount(1);
});

// --- Le scelte dell'operatore sul sentiero (oc:9038) ---

/**
 * Semina quanto serve alle scelte: le attivita' `hiking` e `mtb`, la famiglia
 * dell'attivita' primaria con i suoi termini e le due scale di difficolta'.
 * Insert diretti: TaxonomyObserver scriverebbe su storage.
 */
function seedChoicesTaxonomy(): void
{
    Storage::fake('wmfe');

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

/** @param array<string, mixed> $choices */
function approveWith(array $choices): EcTrack
{
    return app(TrailRegistryService::class)->approve(TrailApplication::query()->firstOrFail(), null, $choices);
}

it('porta sul sentiero le attivita confermate e la primaria', function () {
    seedChoicesTaxonomy();

    $track = approveWith(['activities' => ['hiking', 'mtb'], 'primary_activity' => 'hiking']);

    expect($track->taxonomyActivities->pluck('identifier')->all())->toContain('hiking', 'mtb')
        ->and($track->term('primary-activity')->identifier)->toBe('primary-activity-hiking');
});

it('porta sul sentiero le difficolta delle sole famiglie confermate', function () {
    seedChoicesTaxonomy();

    $track = approveWith([
        'activities' => ['hiking'],
        'difficulty' => ['hiking-difficulty' => 'EE', 'mtb-difficulty' => 'BC'],
    ]);

    // Il livello della famiglia `mtb` e' di un'attivita' non confermata: il
    // prefill di una famiglia nascosta non deve finire sul sentiero.
    expect($track->term('hiking-difficulty')->identifier)->toBe('hiking-difficulty-EE')
        ->and($track->terms('mtb-difficulty'))->toBeEmpty();
});

it('lascia una sola primaria anche se la si riscrive', function () {
    seedChoicesTaxonomy();

    $track = approveWith(['activities' => ['hiking'], 'primary_activity' => 'hiking']);

    expect($track->terms('primary-activity'))->toHaveCount(1);
});

it('ferma l\'approvazione se il termine della primaria non esiste', function () {
    seedChoicesTaxonomy();
    TaxonomyTerm::where('identifier', 'primary-activity-hiking')->delete();
    $before = EcTrack::count();

    expect(fn () => approveWith(['activities' => ['hiking'], 'primary_activity' => 'hiking']))
        ->toThrow(InvalidArgumentException::class);

    // La transazione e' tornata indietro: niente sentiero, istanza ancora in
    // istruttoria, numero ancora riservato.
    expect(EcTrack::count())->toBe($before)
        ->and(TrailApplication::first()->status)->toBe(TrailApplicationStatus::UnderReview)
        ->and($this->code->fresh()->status)->toBe(TrailCodeStatus::Reserved);
});

it('ferma l\'approvazione se il termine di una difficolta non esiste', function () {
    seedChoicesTaxonomy();
    TaxonomyTerm::where('identifier', 'hiking-difficulty-EE')->delete();

    expect(fn () => approveWith(['activities' => ['hiking'], 'difficulty' => ['hiking-difficulty' => 'EE']]))
        ->toThrow(InvalidArgumentException::class);

    expect(TrailApplication::first()->status)->toBe(TrailApplicationStatus::UnderReview);
});

it('rifiuta una primaria che non e fra le attivita confermate', function () {
    seedChoicesTaxonomy();

    expect(fn () => approveWith(['activities' => ['mtb'], 'primary_activity' => 'hiking']))
        ->toThrow(InvalidTrailChoicesException::class);

    expect(fn () => approveWith(['activities' => [], 'primary_activity' => 'hiking']))
        ->toThrow(InvalidTrailChoicesException::class);

    expect(TrailApplication::first()->status)->toBe(TrailApplicationStatus::UnderReview);
});

it('approva anche senza scelte, come un\'istanza d\'ufficio', function () {
    $track = approveWith([]);

    expect($track)->toBeInstanceOf(EcTrack::class)
        ->and($track->taxonomyTerms)->toBeEmpty();

    // Le quattro chiavi si scrivono anche senza scelte: `approved_at` dice che
    // l'approvazione e' passata da qui, il resto che la decisione era vuota.
    $properties = $this->application->fresh()->properties;

    expect($properties['approved_activities'])->toBe([])
        ->and($properties['approved_difficulty'])->toBeEmpty()
        ->and($properties['approved_primary_activity'])->toBeNull()
        ->and($properties['approved_at'])->not->toBeNull();
});

it('l\'Action raccoglie i campi e li passa al service', function () {
    seedChoicesTaxonomy();

    $result = (new ApproveTrailApplication)->handle(
        new ActionFields(collect([
            'activities' => ['hiking', 'mtb'],
            'primary_activity' => 'mtb',
            'difficulty__hiking-difficulty' => 'E',
            'difficulty__mtb-difficulty' => 'OC',
        ]), collect()),
        collect([$this->application->fresh()]),
    );

    $track = EcTrack::latest('id')->first();

    expect($track->term('primary-activity')->identifier)->toBe('primary-activity-mtb')
        ->and($track->term('hiking-difficulty')->identifier)->toBe('hiking-difficulty-E')
        ->and($track->term('mtb-difficulty')->identifier)->toBe('mtb-difficulty-OC')
        ->and($this->application->fresh()->status)->toBe(TrailApplicationStatus::Approved);
});

it('l\'Action risponde con un messaggio, non con un 500, se le scelte non si scrivono', function () {
    seedChoicesTaxonomy();
    TaxonomyTerm::where('identifier', 'primary-activity-hiking')->delete();

    $result = (new ApproveTrailApplication)->handle(
        new ActionFields(collect(['activities' => ['hiking'], 'primary_activity' => 'hiking']), collect()),
        collect([$this->application->fresh()]),
    );

    // ActionResponse espone la chiave con ArrayAccess, non con un array vero.
    expect((string) ($result['danger'] ?? ''))->toContain('primary-activity-hiking')
        ->and($this->application->fresh()->status)->toBe(TrailApplicationStatus::UnderReview);
});

it('non indicizza la traccia mentre la transazione e aperta', function () {
    seedChoicesTaxonomy();

    // In locale `scout.queue` e' false: senza `withoutSyncingToSearch()` l'attach
    // di tassonomia indicizzerebbe in modo sincrono una traccia non committata.
    config(['scout.driver' => 'spy', 'scout.queue' => false]);
    $engine = Mockery::spy(Engine::class);
    // Senza singleton app(EngineManager::class) e' un'istanza nuova a ogni risoluzione.
    app()->singleton(EngineManager::class, fn ($app) => new EngineManager($app));
    app(EngineManager::class)->extend('spy', fn () => $engine);

    approveWith(['activities' => ['hiking'], 'primary_activity' => 'hiking']);

    $engine->shouldNotHaveReceived('update');
});

it('fissa nella domanda la decisione e il momento in cui e stata presa', function () {
    seedChoicesTaxonomy();
    $this->application->update(['properties' => ['app_id' => 1, 'dem_data' => ['ele' => 5], 'manual_data' => ['ascent' => 10]]]);

    approveWith(['activities' => ['hiking', 'mtb'], 'primary_activity' => 'mtb']);

    $properties = $this->application->fresh()->properties;

    expect($properties['approved_primary_activity'])->toBe('mtb')
        ->and($properties['approved_activities'])->toBe(['hiking', 'mtb'])
        ->and($properties['approved_at'])->not->toBeNull()
        ->and(Carbon::parse($properties['approved_at'])->isToday())->toBeTrue()
        // le chiavi gia' presenti restano: e' un merge, non un rimpiazzo
        ->and($properties['app_id'])->toBe(1)
        ->and($properties['dem_data'])->toBe(['ele' => 5])
        ->and($properties['manual_data'])->toBe(['ascent' => 10]);
});

it('non tocca la proposta ricevuta', function () {
    seedChoicesTaxonomy();
    $this->application->forceFill(['api_data' => ['activities' => ['hiking'], 'primary_activity' => 'hiking']])->save();

    approveWith(['activities' => ['mtb'], 'primary_activity' => 'mtb']);

    expect($this->application->fresh()->api_data['primary_activity'])->toBe('hiking');
});

it('la decisione resta sulla domanda e non finisce nelle properties del sentiero', function () {
    seedChoicesTaxonomy();

    $track = approveWith(['activities' => ['hiking'], 'primary_activity' => 'hiking']);

    $properties = $track->fresh()->properties;

    // Una a una: `not->toHaveKeys()` passerebbe anche con tre chiavi su quattro.
    foreach (['approved_activities', 'approved_difficulty', 'approved_primary_activity', 'approved_at'] as $key) {
        expect($properties)->not->toHaveKey($key);
    }
});
