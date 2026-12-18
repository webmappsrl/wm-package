<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Wm\WmPackage\Jobs\FetchGravatarAvatarJob;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Observers\ReportUserObserver;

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

/**
 * Il modello utente di uno shard: una sottoclasse di quello del package sulla stessa tabella,
 * come `App\Models\User` di forestas. Nella suite `App\Models\User` è un alias del modello del
 * package (tests/Pest.php), quindi per avere due eventi distinti serve una classe vera.
 */
class ReportShardUser extends User
{
    protected $table = 'users';
}

/**
 * Rifà la registrazione del boot con `auth.providers.users.model` puntato a $model, partendo
 * da nessun listener: il boot del provider è già avvenuto con la config di default.
 */
function observeUsersAs(string $model): void
{
    $events = User::getEventDispatcher();
    $events->forget('eloquent.created: '.User::class);
    $events->forget('eloquent.created: '.ReportShardUser::class);

    config(['auth.providers.users.model' => $model]);
    ReportUserObserver::observeUserModels();
}

function createdListeners(string $class): int
{
    return count(User::getEventDispatcher()->getListeners('eloquent.created: '.$class));
}

afterEach(function () {
    Report::flushSchemaCache();
});

it('links reports to a package user also when the shard configures a subclass', function () {
    observeUsersAs(ReportShardUser::class);
    $report = newUserReport();

    // il signup dell'App crea il modello del package, non quello dello shard
    $user = User::factory()->create(['email' => 'mario@x.it']);

    expect($report->fresh()->user_id)->toBe($user->id);
});

it('links reports to a user created with the shard subclass', function () {
    observeUsersAs(ReportShardUser::class);
    $report = newUserReport();

    $user = ReportShardUser::query()->forceCreate([
        'name' => 'Mario',
        'email' => 'mario@x.it',
        'password' => bcrypt('secret'),
    ]);

    expect($report->fresh()->user_id)->toBe($user->id);
});

it('observes each user class once, also when the configured model is the package one or its alias', function (string $configured, int $shardListeners) {
    observeUsersAs($configured);

    expect(createdListeners(User::class))->toBe(1)
        ->and(createdListeners(ReportShardUser::class))->toBe($shardListeners);
})->with([
    'subclass' => [ReportShardUser::class, 1],
    'package model' => [User::class, 0],
    'alias of the package model' => ['App\\Models\\User', 0],
    'class that does not exist' => ['App\\Models\\Missing', 0],
]);

it('does nothing more when the user event arrives twice', function () {
    $report = newUserReport();
    $user = User::factory()->create(['email' => 'mario@x.it']);
    $other = User::factory()->create(['email' => 'altro@x.it']);

    (new ReportUserObserver)->created($user);
    (new ReportUserObserver)->created($other);

    expect($report->fresh()->user_id)->toBe($user->id);
});

it('links reports to the user that signs up from the app', function () {
    Bus::fake([FetchGravatarAvatarJob::class]);
    config(['jwt.secret' => str_repeat('s', 64)]);
    observeUsersAs(ReportShardUser::class);
    $report = newUserReport();

    $this->postJson('/api/auth/signup', [
        'email' => 'Mario@X.it',
        'password' => 'secret-password',
        'name' => 'Mario',
    ])->assertSuccessful();

    $user = User::query()->where('email', 'mario@x.it')->firstOrFail();
    expect($report->fresh()->user_id)->toBe($user->id);
});

it('creates users without error when the reports table is missing', function () {
    Schema::drop('reports');
    Report::flushSchemaCache();

    $user = User::factory()->create(['email' => 'mario@x.it']);

    expect($user->exists)->toBeTrue()
        ->and(Report::tableExists())->toBeFalse();
});
