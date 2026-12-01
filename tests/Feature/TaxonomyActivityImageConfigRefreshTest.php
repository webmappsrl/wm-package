<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\Events\ConversionHasBeenCompletedEvent;
use Tests\TestCase;
use Wm\WmPackage\Jobs\UpdateAppConfigJob;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Layer;
use Wm\WmPackage\Models\Media;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Services\Models\App\ActivityImageConfigRefresher;
use Wm\WmPackage\Services\Models\MediaService;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    // UpdateAppConfigJob::uniqueVia() usa Cache::store('redis'): dallo shard serve l'array store (oc:8564).
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    Bus::fake();
});

/**
 * Un'App con un carosello delle attività che cita gli identifier dati, scritto nella colonna.
 *
 * @param  array<int, string>  $identifiers
 */
function refreshTestApp(array $identifiers, int $carousels = 1): App
{
    $box = [
        'box_type' => 'horizontal_scroll',
        'item_type' => 'activities',
        'title' => ['it' => 'Attività'],
        'items' => array_map(fn (string $res) => ['title' => ['it' => $res], 'res' => $res, 'image_url' => ''], $identifiers),
    ];
    $app = App::factory()->createQuietly();
    DB::table('apps')->where('id', $app->id)->update(['config_home' => json_encode(['HOME' => array_fill(0, $carousels, $box)])]);

    return $app->fresh();
}

/**
 * @return array{0: TaxonomyActivity, 1: Media}
 */
function refreshTestActivityWithImage(): array
{
    $activity = TaxonomyActivity::create(['identifier' => 'hiking-'.uniqid(), 'name' => ['it' => 'Escursionismo']]);
    /** @var Media $media */
    $media = $activity->addMedia(UploadedFile::fake()->image('hiking.jpg', 800, 600))->toMediaCollection('default');

    return [$activity, $media];
}

function refreshTestCompleteConversion(Media $media, string $name): void
{
    event(new ConversionHasBeenCompletedEvent($media, Conversion::create($name)));
}

it('dispatches UpdateAppConfigJob for each app using the activity when its 400x200 thumbnail is completed', function () {
    App::factory()->createQuietly();
    [$activity, $media] = refreshTestActivityWithImage();
    $first = refreshTestApp([$activity->identifier]);
    $second = refreshTestApp(['other-'.uniqid(), $activity->identifier]);

    refreshTestCompleteConversion($media, MediaService::make()->thumbnailConversionName());

    Bus::assertDispatched(UpdateAppConfigJob::class, fn (UpdateAppConfigJob $job) => $job->appId === $first->id);
    Bus::assertDispatched(UpdateAppConfigJob::class, fn (UpdateAppConfigJob $job) => $job->appId === $second->id);
});

it('dispatches one job per app when an app has the activity in two carousels', function () {
    App::factory()->createQuietly();
    [$activity] = refreshTestActivityWithImage();
    $app = refreshTestApp([$activity->identifier], carousels: 2);

    expect((new ActivityImageConfigRefresher)->appIdsUsingActivity($activity->identifier))->toBe([$app->id]);
});

it('does not dispatch for apps whose carousels do not use the activity', function () {
    App::factory()->createQuietly();
    [, $media] = refreshTestActivityWithImage();
    $app = refreshTestApp(['other-'.uniqid()]);

    refreshTestCompleteConversion($media, MediaService::make()->thumbnailConversionName());

    Bus::assertNotDispatched(UpdateAppConfigJob::class, fn (UpdateAppConfigJob $job) => $job->appId === $app->id);
});

it('does not dispatch for other conversions of the activity image', function () {
    App::factory()->createQuietly();
    [$activity, $media] = refreshTestActivityWithImage();
    $app = refreshTestApp([$activity->identifier]);

    refreshTestCompleteConversion($media, 'thumbnail_150_150');

    Bus::assertNotDispatched(UpdateAppConfigJob::class, fn (UpdateAppConfigJob $job) => $job->appId === $app->id);
});

it('does not dispatch and does not query apps for media of other models', function () {
    App::factory()->createQuietly();
    $layer = Layer::factory()->createQuietly();
    /** @var Media $media */
    $media = $layer->addMedia(UploadedFile::fake()->image('layer.jpg', 800, 600))->toMediaCollection('default');
    $dispatchedBefore = Bus::dispatched(UpdateAppConfigJob::class)->count();

    $appQueries = 0;
    DB::listen(function ($query) use (&$appQueries) {
        if (str_contains($query->sql, '"apps"')) {
            $appQueries++;
        }
    });

    refreshTestCompleteConversion($media, MediaService::make()->thumbnailConversionName());

    expect($appQueries)->toBe(0)
        ->and(Bus::dispatched(UpdateAppConfigJob::class)->count())->toBe($dispatchedBefore);
});

it('dispatches UpdateAppConfigJob when the activity image is deleted', function () {
    App::factory()->createQuietly();
    [$activity, $media] = refreshTestActivityWithImage();
    $app = refreshTestApp([$activity->identifier]);

    $media->delete();

    // Bus::fake() non onora afterCommit(): si verifica il flag (regola dei test del package, oc:8571).
    Bus::assertDispatched(UpdateAppConfigJob::class, fn (UpdateAppConfigJob $job) => $job->appId === $app->id && $job->afterCommit === true);
});

it('skips apps whose config_home is not valid JSON', function () {
    App::factory()->createQuietly();
    [$activity] = refreshTestActivityWithImage();
    $broken = App::factory()->createQuietly();
    DB::table('apps')->where('id', $broken->id)->update(['config_home' => 'non json']);
    $valid = refreshTestApp([$activity->identifier]);

    expect((new ActivityImageConfigRefresher)->appIdsUsingActivity($activity->identifier))->toBe([$valid->id]);
});
