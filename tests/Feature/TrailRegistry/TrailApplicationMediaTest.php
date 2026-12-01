<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\TrailRegistry\Models\TrailApplication;

/**
 * Le dieci collection dell'istanza (oc:8960, oc:9063). Tengono tutte un file
 * solo, perche' il protocollo concordato con lo sportello prevede i retry e un
 * reinvio deve sostituire, non affiancare. Le fotografie non fanno eccezione:
 * il campo 70 del format ne ammette da una a cinque, e sono cinque collection
 * distinte invece di una galleria.
 */
beforeEach(function () {
    runTrailRegistryStubs();
    config(['wm-package.features.trail_registry.enabled' => true]);

    // Stesso setup di ApproveTrailApplicationTest, per gli stessi motivi:
    // Bus::fake() tiene fuori i job che chiamano servizi esterni e l'observer
    // dell'App; la sequenza riparte da 1 perche' MediaObserver, quando il
    // modello padre non ha `app_id` — e trail_applications non ce l'ha —
    // ripiega sull'app 1; lo shard serve alle conversioni di GeometryModel.
    Bus::fake();
    DB::statement('ALTER SEQUENCE apps_id_seq RESTART WITH 1');
    config(['wm-package.shard_name' => 'wm_package_testing']);
    App::factory()->createQuietly();

    // Il disco dei media del package e' `wmfe` (wm-media-library.disk_name,
    // MEDIA_DISK): senza il fake su quello si tenta davvero S3.
    Storage::fake(config('media-library.disk_name', 'wmfe'));
    Storage::fake('wmfe');
    Storage::fake('public');
});

it('registra le dieci collection dell istanza', function () {
    $application = TrailApplication::factory()->create();

    $names = collect($application->getRegisteredMediaCollections())->pluck('name')->all();

    expect($names)->toContain(
        'report',
        'original_geometry',
        'trail_data_sheet',
        'authorizations',
        'maintenance_plan',
        'photo_1',
        'photo_2',
        'photo_3',
        'photo_4',
        'photo_5',
    );
});

it('tiene un solo file in ogni collection dell istanza', function () {
    $application = TrailApplication::factory()->create();
    $ours = array_merge(
        TrailApplication::SINGLE_FILE_COLLECTIONS,
        TrailApplication::PHOTO_COLLECTIONS,
    );

    $found = collect($application->getRegisteredMediaCollections())
        ->filter(fn ($collection) => in_array($collection->name, $ours, true));

    // Senza questa riga il ciclo sotto non assertirebbe nulla finche' le
    // collection non esistono, e il test passerebbe per vuoto.
    expect($found)->toHaveCount(count(array_unique($ours)));

    foreach ($found as $collection) {
        expect($collection->singleFile)->toBeTrue();
    }
});

it('tiene fuori dal sentiero pubblicato ogni allegato dell istruttoria', function () {
    // All'approvazione i media dell'istanza vengono copiati sul sentiero, meno
    // quelli elencati in COLLECTIONS_NOT_COPIED_ON_APPROVAL. E' una lista di
    // esclusione: una collection che manca viene pubblicata, e Media::copy()
    // duplica il file sul disco, quindi la copia non si disfa scollegandola.
    $application = TrailApplication::factory()->create();

    // Fuori dal conto le due collection che non sono allegati dell'istruttoria:
    // il tracciato, che sul sentiero ci va apposta, e la `default` del modello
    // base, che nessuna chiamata del canale scrive.
    $registered = collect($application->getRegisteredMediaCollections())
        ->pluck('name')
        ->reject(fn (string $name) => in_array($name, [TrailApplication::ORIGINAL_GEOMETRY_COLLECTION, 'default'], true));

    expect($registered->diff(TrailApplication::COLLECTIONS_NOT_COPIED_ON_APPROVAL)->all())->toBe([]);
});
