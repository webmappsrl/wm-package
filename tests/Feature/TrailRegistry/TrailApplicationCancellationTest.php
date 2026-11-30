<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\TrailRegistry\Enums\TrailApplicationStatus;
use Wm\WmPackage\TrailRegistry\Enums\TrailCodeStatus;
use Wm\WmPackage\TrailRegistry\Exceptions\InvalidTrailApplicationTransitionException;
use Wm\WmPackage\TrailRegistry\Models\TrailApplication;
use Wm\WmPackage\TrailRegistry\TrailRegistryService;

/**
 * L'annullamento come operazione del service (oc:9062): chiude una domanda
 * ancora in compilazione e restituisce al settore il numero che aveva
 * prenotato. Lo usa la chiamata del canale; da Nova non si fa, perche' la
 * decisione e' dello sportello e non di Forestas.
 */
beforeEach(function () {
    runTrailRegistryStubs();

    // Le stesse ragioni di TrailApplicationDecisionTest: observer che
    // chiamerebbero servizi esterni, l'app di riferimento dei media, lo shard
    // che StorageService pretende.
    Bus::fake();
    DB::statement('ALTER SEQUENCE apps_id_seq RESTART WITH 1');
    config(['wm-package.shard_name' => 'wm_package_testing']);
    App::factory()->createQuietly();

    makeSector('ZNUB5', 'POLYGON((0 0, 0 10, 10 10, 10 0, 0 0))');

    $this->application = TrailApplication::factory()->create([
        'name' => 'Domanda del monte',
        'status' => TrailApplicationStatus::UnderCompilation,
    ]);
    DB::statement(
        'UPDATE trail_applications SET geometry = ST_GeomFromText(?, 4326) WHERE id = ?',
        ['MULTILINESTRING Z ((1 1 0, 2 2 0))', $this->application->id]
    );
    $this->application->refresh();

    $this->code = app(TrailRegistryService::class)->reserve($this->application);
});

it('annulla una domanda in compilazione e libera il suo numero', function () {
    $application = $this->application->fresh();

    $cancelledNow = app(TrailRegistryService::class)
        ->cancel($application, 'Ritirata dal richiedente');

    $fresh = $this->application->fresh();
    expect($cancelledNow)->toBeTrue()
        ->and($fresh->status)->toBe(TrailApplicationStatus::Cancelled)
        ->and($fresh->closure_reason)->toBe('Ritirata dal richiedente')
        // Come reject(), allinea anche l'istanza che il chiamante ha in mano.
        ->and($application->status)->toBe(TrailApplicationStatus::Cancelled)
        ->and($application->closure_reason)->toBe('Ritirata dal richiedente');

    expect($this->code->fresh()->status)->toBe(TrailCodeStatus::Released)
        ->and($this->code->fresh()->events->last()->reason)->toBe('application_cancelled');
});

it('accetta un annullamento senza motivazione', function () {
    $cancelledNow = app(TrailRegistryService::class)->cancel($this->application->fresh());

    expect($cancelledNow)->toBeTrue()
        ->and($this->application->fresh()->status)->toBe(TrailApplicationStatus::Cancelled)
        ->and($this->application->fresh()->closure_reason)->toBeNull();
});

it('restituisce false quando la domanda e gia annullata', function () {
    $service = app(TrailRegistryService::class);
    $service->cancel($this->application->fresh(), 'Ritirata dal richiedente');
    $events = $this->code->fresh()->events()->count();

    $cancelledNow = $service->cancel($this->application->fresh(), 'Un altro motivo');

    expect($cancelledNow)->toBeFalse()
        // La motivazione della prima chiamata non si sovrascrive: la domanda
        // era gia' chiusa, e questa chiamata non ha deciso niente.
        ->and($this->application->fresh()->closure_reason)->toBe('Ritirata dal richiedente')
        ->and($this->code->fresh()->events()->count())->toBe($events);
});

it('non annulla una domanda che non e in compilazione', function (string $status) {
    DB::table('trail_applications')->where('id', $this->application->id)
        ->update(['status' => $status]);

    expect(fn () => app(TrailRegistryService::class)->cancel($this->application->fresh(), 'motivo'))
        ->toThrow(InvalidTrailApplicationTransitionException::class);

    expect(DB::table('trail_applications')->where('id', $this->application->id)->value('status'))
        ->toBe($status);
    expect($this->application->fresh()->closure_reason)->toBeNull();
    expect($this->code->fresh()->status)->toBe(TrailCodeStatus::Reserved);
})->with([
    'in istruttoria' => 'under_review',
    'respinta' => 'rejected',
    'approvata' => 'approved',
]);

it('annulla una domanda che non ha un codice attivo', function () {
    // Il numero puo' essere gia' stato liberato — per esempio da una
    // sostituzione — e l'annullamento non deve inciampare su activeCode nullo.
    app(TrailRegistryService::class)->release($this->code, 'number_replaced');

    $cancelledNow = app(TrailRegistryService::class)->cancel($this->application->fresh());

    expect($cancelledNow)->toBeTrue()
        ->and($this->application->fresh()->status)->toBe(TrailApplicationStatus::Cancelled);
});

it('fa vincere una sola di due chiusure ravvicinate', function () {
    $service = app(TrailRegistryService::class);
    $application = $this->application->fresh();

    $results = [
        $service->cancel($application, 'Ritirata dal richiedente'),
        $service->cancel($this->application->fresh(), 'Dichiarata non procedibile'),
    ];

    expect(array_filter($results))->toHaveCount(1)
        ->and($this->application->fresh()->closure_reason)->toBe('Ritirata dal richiedente');
});
