<?php

declare(strict_types=1);

use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\User;

function newUserReport(array $attributes = []): Report
{
    $app = App::factory()->createQuietly();

    return Report::create(array_merge([
        'app_id' => $app->id,
        'user_id' => null,
        'form_id' => 'report',
        'form_schema' => ['id' => 'report', 'fields' => []],
        'data' => ['email' => 'mario@x.it'],
    ], $attributes));
}

beforeEach(function () {
    config(['auth.providers.users.model' => User::class]);
});

it('links anonymous reports to a user created afterwards', function () {
    $report = newUserReport();

    $user = User::factory()->create(['email' => 'Mario@X.it']);

    expect($report->fresh()->user_id)->toBe($user->id);
});

it('does not change reports already linked to another user', function () {
    $other = User::factory()->create(['email' => 'altro@x.it']);
    $report = newUserReport(['user_id' => $other->id]);

    User::factory()->create(['email' => 'mario@x.it']);

    expect($report->fresh()->user_id)->toBe($other->id);
});

it('does not link reports with a different email', function () {
    $report = newUserReport(['data' => ['email' => 'luigi@x.it']]);

    User::factory()->create(['email' => 'mario@x.it']);

    expect($report->fresh()->user_id)->toBeNull();
});
