<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Nova\App as NovaApp;

/**
 * Una sottoclasse della traccia, come `App\Models\EcTrack` di uno shard: il boot di
 * HasReports deve scattare anche per lei.
 */
class ReportModelTestTrack extends EcTrack
{
    protected $table = 'ec_tracks';
}

afterEach(function () {
    Report::flushSchemaCache();
});

it('stores data and form schema as arrays', function () {
    $report = Report::factory()->create([
        'form_schema' => ['id' => 'segnalazione', 'fields' => [['name' => 'email']]],
        'data' => ['email' => 'a@example.com', 'note' => 'ok'],
    ])->fresh();

    expect($report->form_schema)->toEqual(['id' => 'segnalazione', 'fields' => [['name' => 'email']]])
        ->and($report->data)->toEqual(['email' => 'a@example.com', 'note' => 'ok'])
        ->and($report->app)->toBeInstanceOf(App::class)
        ->and($report->app->reports)->toHaveCount(1);
});

it('keeps the report when its ec track is deleted, with the reference set to null', function () {
    $track = EcTrack::factory()->createQuietly(['osmid' => null]);
    $report = Report::factory()->create(['reportable_type' => $track->getMorphClass(), 'reportable_id' => $track->id]);
    $other = Report::factory()->create(['reportable_type' => $track->getMorphClass(), 'reportable_id' => $track->id + 1000]);

    expect($report->reportable->id)->toBe($track->id)
        ->and($track->reports)->toHaveCount(1);

    $track->delete();

    $fresh = $report->fresh();
    expect($fresh)->not->toBeNull()
        ->and($fresh->reportable_type)->toBeNull()
        ->and($fresh->reportable_id)->toBeNull()
        ->and($other->fresh()->reportable_id)->toBe($track->id + 1000);
});

it('clears the reference also when a subclass of the track is deleted', function () {
    $track = ReportModelTestTrack::query()->findOrFail(EcTrack::factory()->createQuietly(['osmid' => null])->id);
    $report = Report::factory()->create(['reportable_type' => $track->getMorphClass(), 'reportable_id' => $track->id]);

    $track->delete();

    expect($report->fresh()->reportable_id)->toBeNull()
        ->and($report->fresh()->reportable_type)->toBeNull();
});

it('keeps the report when its ec poi is deleted, with the reference set to null', function () {
    $poi = EcPoi::factory()->createQuietly(['osmid' => null]);
    $report = Report::factory()->create(['reportable_type' => $poi->getMorphClass(), 'reportable_id' => $poi->id]);

    expect($poi->reports)->toHaveCount(1)
        ->and($report->reportable)->toBeInstanceOf(EcPoi::class);

    $poi->delete();

    expect($report->fresh()->reportable_id)->toBeNull();
});

it('keeps the report when its user is deleted', function () {
    $user = User::factory()->create();
    $report = Report::factory()->create(['user_id' => $user->id]);

    expect($user->reports)->toHaveCount(1);

    $user->delete();

    expect($report->fresh()->user_id)->toBeNull();
});

it('adds the report_form column to apps', function () {
    $app = App::factory()->createQuietly(['report_form' => '{"id":"x"}']);

    expect($app->fresh()->report_form)->toBe('{"id":"x"}');
});

it('deletes tracks and pois without error when the reports table is missing', function () {
    $track = EcTrack::factory()->createQuietly(['osmid' => null]);
    $poi = EcPoi::factory()->createQuietly();
    Schema::drop('reports');
    Report::flushSchemaCache();

    $track->delete();
    $poi->delete();

    expect(EcTrack::query()->whereKey($track->id)->exists())->toBeFalse()
        ->and(EcPoi::query()->whereKey($poi->id)->exists())->toBeFalse();
});

it('shows the report form field on the app only when the column exists', function () {
    $attributes = fn (): array => collect($this->callPrivateMethod(new NovaApp(new App), 'acquisition_form_tab'))
        ->pluck('attribute')->all();

    expect($attributes())->toContain('report_form');

    Schema::table('apps', fn (Blueprint $table) => $table->dropColumn('report_form'));
    Report::flushSchemaCache();

    expect($attributes())->not->toContain('report_form')
        ->toContain('poi_acquisition_form');
});
