<?php

use Illuminate\Support\Facades\DB;
use Wm\WmPackage\TrailRegistry\Enums\TrailApplicationStatus;
use Wm\WmPackage\TrailRegistry\Models\TrailApplication;

/**
 * Lo stato `cancelled` deve essere ammesso dal database, non solo dall'enum
 * (oc:9062). Il vincolo `trail_applications_status_check` e' l'unico punto che
 * un test con un doppio non vedrebbe: qui la riga si rilegge dal database.
 */
beforeEach(function () {
    runTrailRegistryStubs();
    config(['wm-package.features.trail_registry.enabled' => true]);
});

it('accetta lo stato annullato nel database', function () {
    $application = TrailApplication::factory()->cancelled()->create();

    expect(DB::table('trail_applications')->where('id', $application->getKey())->value('status'))
        ->toBe('cancelled');
});

it('conserva la motivazione della chiusura di una domanda annullata', function () {
    $application = TrailApplication::factory()->cancelled()->create([
        'closure_reason' => 'Ritirata dal richiedente',
    ]);

    expect(DB::table('trail_applications')->where('id', $application->getKey())->value('closure_reason'))
        ->toBe('Ritirata dal richiedente');
});

it('ammette una domanda annullata senza motivazione', function () {
    $application = TrailApplication::factory()->cancelled()->create();

    expect($application->fresh()->closure_reason)->toBeNull()
        ->and($application->fresh()->status)->toBe(TrailApplicationStatus::Cancelled);
});
