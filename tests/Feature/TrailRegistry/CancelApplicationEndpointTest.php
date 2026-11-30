<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Wm\WmPackage\Http\Controllers\Api\TrailRegistry\CancelApplicationController;
use Wm\WmPackage\Http\Controllers\Api\TrailRegistry\ConfirmApplicationController;
use Wm\WmPackage\Http\Controllers\Api\TrailRegistry\PatchApplicationController;
use Wm\WmPackage\Http\Controllers\Api\TrailRegistry\StoreAttachmentController;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\TrailRegistry\Enums\TrailApplicationStatus;
use Wm\WmPackage\TrailRegistry\Models\TrailApplication;

/**
 * L'endpoint di annullamento della domanda (oc:9062).
 *
 * Le rotte vivono nello shard e nel package non esistono: qui se ne registra
 * una al volo, con un nome neutro, che punta al controller.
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

    Route::post('/test-trail-registry/applications/{application}/cancel', CancelApplicationController::class)
        ->middleware(['auth:api', SubstituteBindings::class])
        ->name('trail-registry-test.applications.cancel');

    // Le altre tre chiamate che una domanda annullata deve rifiutare dicendo
    // perche': servono qui per confrontare i messaggi.
    Route::patch('/test-trail-registry/applications/{application}', PatchApplicationController::class)
        ->middleware(['auth:api', SubstituteBindings::class])
        ->name('trail-registry-test.applications.patch');
    Route::post('/test-trail-registry/applications/{application}/attachments', StoreAttachmentController::class)
        ->middleware(['auth:api', SubstituteBindings::class])
        ->name('trail-registry-test.applications.attachments');
    Route::post('/test-trail-registry/applications/{application}/confirm', ConfirmApplicationController::class)
        ->middleware(['auth:api', SubstituteBindings::class])
        ->name('trail-registry-test.applications.confirm');

    config(['jwt.secret' => 'segreto-di-prova-per-il-guard-api']);
    $this->actingAs(User::factory()->create(), 'api');
});

function cancelApplication(TrailApplication|int $application, array $payload = [])
{
    $id = $application instanceof TrailApplication ? $application->getKey() : $application;

    return test()->postJson(route('trail-registry-test.applications.cancel', $id), $payload);
}

it('annulla una domanda in compilazione e dice com e andata', function () {
    $application = TrailApplication::factory()->create([
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);

    cancelApplication($application, ['closure_reason' => 'Ritirata dal richiedente'])
        ->assertOk()
        ->assertJsonPath('id', $application->getKey())
        ->assertJsonPath('status', 'cancelled')
        ->assertJsonPath('already_cancelled', false);

    expect($application->refresh()->status)->toBe(TrailApplicationStatus::Cancelled)
        ->and($application->refresh()->closure_reason)->toBe('Ritirata dal richiedente');
});

it('annulla anche senza motivazione', function () {
    $application = TrailApplication::factory()->create([
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);

    cancelApplication($application)->assertOk()->assertJsonPath('already_cancelled', false);

    expect($application->refresh()->closure_reason)->toBeNull();
});

it('alla seconda chiamata risponde 200 e dice che era gia annullata', function () {
    // Chi ritenta dopo un timeout di rete non deve credere di non aver chiuso
    // niente: la risposta e' un successo come la prima.
    $application = TrailApplication::factory()->create([
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);

    cancelApplication($application)->assertOk()->assertJsonPath('already_cancelled', false);
    cancelApplication($application)
        ->assertOk()
        ->assertJsonPath('status', 'cancelled')
        ->assertJsonPath('already_cancelled', true);
});

it('rifiuta una motivazione piu lunga del limite', function () {
    $application = TrailApplication::factory()->create([
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);

    cancelApplication($application, ['closure_reason' => str_repeat('a', 2001)])
        ->assertStatus(422)
        ->assertJsonValidationErrors('closure_reason');

    expect($application->refresh()->status)->toBe(TrailApplicationStatus::UnderCompilation);
});

it('rifiuta una motivazione che non e testo', function () {
    $application = TrailApplication::factory()->create([
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);

    cancelApplication($application, ['closure_reason' => ['a', 'b']])
        ->assertStatus(422)
        ->assertJsonValidationErrors('closure_reason');
});

it('non annulla una domanda gia trasmessa o decisa', function (TrailApplicationStatus $status) {
    $application = TrailApplication::factory()->create();
    $application->newQuery()->whereKey($application->getKey())->update(['status' => $status->value]);

    cancelApplication($application)
        ->assertStatus(409)
        ->assertJsonStructure(['error']);

    expect($application->refresh()->status)->toBe($status);
})->with([
    'in istruttoria' => [TrailApplicationStatus::UnderReview],
    'respinta' => [TrailApplicationStatus::Rejected],
    'approvata' => [TrailApplicationStatus::Approved],
]);

it('risponde allo stesso modo su una domanda d ufficio e su un identificatore inesistente', function () {
    // Una domanda che non e' nata da questo canale, per chi chiama non esiste:
    // le due risposte devono essere identiche parola per parola, altrimenti si
    // potrebbero scorrere gli identificatori e capire quali esistono.
    $office = TrailApplication::factory()->create([
        'source' => 'office',
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);
    $missingId = $office->getKey() + 1000;

    $onOffice = cancelApplication($office);
    $onMissing = cancelApplication($missingId);

    expect($onOffice->status())->toBe(404)
        ->and($onMissing->status())->toBe(404);

    // Il corpo e' lo stesso a meno dell'identificatore, quando l'handler lo
    // cita: stesso criterio di ConfirmApplicationEndpointTest.
    $normalize = fn ($response, $id) => str_replace((string) $id, '{id}', $response->getContent());
    expect($normalize($onOffice, $office->getKey()))->toBe($normalize($onMissing, $missingId))
        ->and($onOffice->headers->get('Content-Type'))->toBe($onMissing->headers->get('Content-Type'));

    // Una domanda d'ufficio non si annulla dal canale.
    expect($office->refresh()->status)->toBe(TrailApplicationStatus::UnderCompilation);
});

it('non restituisce i dati della domanda', function () {
    // La risposta dice com'e' andata l'azione, non com'e' la domanda: lo stato
    // completo si legge dall'endpoint di lettura.
    $application = TrailApplication::factory()->create([
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);

    $json = cancelApplication($application)->assertOk()->json();

    expect(array_keys($json))->toEqualCanonicalizing(['id', 'status', 'already_cancelled']);
});

it('dice che la domanda e annullata, non che e stata trasmessa, quando rifiuta una modifica', function () {
    $application = TrailApplication::factory()->create([
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);
    cancelApplication($application)->assertOk();

    $onCancelled = test()->patchJson(
        route('trail-registry-test.applications.patch', $application->getKey()),
        ['name' => 'Nome nuovo']
    )->assertStatus(409);

    $submitted = TrailApplication::factory()->create(['status' => TrailApplicationStatus::UnderReview]);
    $onSubmitted = test()->patchJson(
        route('trail-registry-test.applications.patch', $submitted->getKey()),
        ['name' => 'Nome nuovo']
    )->assertStatus(409);

    expect($onCancelled->json('error'))->not->toBe($onSubmitted->json('error'));
});

it('dice che la domanda e annullata quando rifiuta un allegato', function () {
    $application = TrailApplication::factory()->create([
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);
    cancelApplication($application)->assertOk();

    $onCancelled = test()->postJson(
        route('trail-registry-test.applications.attachments', $application->getKey()),
        ['collection' => 'report', 'file' => UploadedFile::fake()->create('report.pdf', 10)]
    )->assertStatus(409);

    $submitted = TrailApplication::factory()->create(['status' => TrailApplicationStatus::UnderReview]);
    $onSubmitted = test()->postJson(
        route('trail-registry-test.applications.attachments', $submitted->getKey()),
        ['collection' => 'report', 'file' => UploadedFile::fake()->create('report.pdf', 10)]
    )->assertStatus(409);

    expect($onCancelled->json('error'))->not->toBe($onSubmitted->json('error'));
});

it('dice che la domanda e annullata quando rifiuta la conferma', function () {
    $application = TrailApplication::factory()->complete()->create();
    cancelApplication($application)->assertOk();

    $onCancelled = test()->postJson(
        route('trail-registry-test.applications.confirm', $application->getKey())
    )->assertStatus(409);

    $decided = TrailApplication::factory()->create(['status' => TrailApplicationStatus::Rejected]);
    $onDecided = test()->postJson(
        route('trail-registry-test.applications.confirm', $decided->getKey())
    )->assertStatus(409);

    expect($onCancelled->json('error'))->not->toBe($onDecided->json('error'));
});
