<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Media;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Services\Models\App\AppConfigService;
use Wm\WmPackage\Services\Models\MediaService;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    // Le conversion restano in coda: quando serve, la thumbnail si segna come generata a mano.
    Bus::fake();
});

/**
 * Un'App con `config_home` scritto direttamente nella colonna, come lo salva il resolver di Nova.
 */
function activityImageTestApp(array|string $home): App
{
    $app = App::factory()->createQuietly();
    DB::table('apps')->where('id', $app->id)->update([
        'config_home' => is_string($home) ? $home : json_encode($home),
    ]);

    return $app->fresh();
}

function activityImageTestHome(App $app): array
{
    return (new AppConfigService($app->fresh()))->config()['HOME'] ?? [];
}

function activityImageTestBox(array $items, string $itemType = 'activities'): array
{
    return [
        'box_type' => 'horizontal_scroll',
        'item_type' => $itemType,
        'title' => ['it' => 'Attività', 'en' => 'Activities'],
        'items' => $items,
    ];
}

function activityImageTestItem(string $res, string $imageUrl = ''): array
{
    return ['title' => ['it' => 'Escursionismo', 'en' => 'Hiking'], 'res' => $res, 'image_url' => $imageUrl];
}

function activityImageTestActivity(bool $thumbnailGenerated = true): array
{
    $activity = TaxonomyActivity::create(['identifier' => 'hiking-'.uniqid(), 'name' => ['it' => 'Escursionismo']]);
    /** @var Media $media */
    $media = $activity->addMedia(UploadedFile::fake()->image('hiking.jpg', 800, 600))->toMediaCollection('default');

    if ($thumbnailGenerated) {
        $media->markAsConversionGenerated(MediaService::make()->thumbnailConversionName());
        $media->save();
    }

    return [$activity, $media->fresh()];
}

it('uses the activity thumbnail when the item image_url is empty', function () {
    App::factory()->createQuietly();
    [$activity, $media] = activityImageTestActivity();
    $app = activityImageTestApp(['HOME' => [activityImageTestBox([activityImageTestItem($activity->identifier)])]]);

    expect(activityImageTestHome($app)[0]['items'][0]['image_url'])->toBe(MediaService::make()->getThumbnailUrl($media));
});

it('keeps the manual image_url when it is filled in', function () {
    App::factory()->createQuietly();
    [$activity] = activityImageTestActivity();
    $app = activityImageTestApp(['HOME' => [activityImageTestBox([activityImageTestItem($activity->identifier, 'https://example.com/manual.jpg')])]]);

    expect(activityImageTestHome($app)[0]['items'][0]['image_url'])->toBe('https://example.com/manual.jpg');
});

it('treats a whitespace-only image_url as empty', function () {
    App::factory()->createQuietly();
    [$activity, $media] = activityImageTestActivity();
    $app = activityImageTestApp(['HOME' => [activityImageTestBox([activityImageTestItem($activity->identifier, '   ')])]]);

    expect(activityImageTestHome($app)[0]['items'][0]['image_url'])->toBe(MediaService::make()->getThumbnailUrl($media));
});

it('leaves image_url empty when the activity has no image', function () {
    $activity = TaxonomyActivity::create(['identifier' => 'hiking-'.uniqid(), 'name' => ['it' => 'Escursionismo']]);
    $app = activityImageTestApp(['HOME' => [activityImageTestBox([activityImageTestItem($activity->identifier)])]]);

    expect(activityImageTestHome($app)[0]['items'][0]['image_url'])->toBe('');
});

it('leaves image_url empty while the thumbnail is not generated yet', function () {
    App::factory()->createQuietly();
    [$activity] = activityImageTestActivity(thumbnailGenerated: false);
    $app = activityImageTestApp(['HOME' => [activityImageTestBox([activityImageTestItem($activity->identifier)])]]);

    expect(activityImageTestHome($app)[0]['items'][0]['image_url'])->toBe('');
});

it('leaves image_url empty when the activity in res no longer exists', function () {
    $app = activityImageTestApp(['HOME' => [activityImageTestBox([activityImageTestItem('missing-'.uniqid())])]]);

    expect(activityImageTestHome($app)[0]['items'][0]['image_url'])->toBe('');
});

it('skips items whose res is not a string', function () {
    App::factory()->createQuietly();
    activityImageTestActivity();
    $item = ['title' => ['it' => 'Senza res'], 'res' => null, 'image_url' => ''];
    $app = activityImageTestApp(['HOME' => [activityImageTestBox([$item])]]);

    expect(activityImageTestHome($app)[0]['items'][0])->toBe($item);
});

it('does not touch poi_types items', function () {
    App::factory()->createQuietly();
    [$activity] = activityImageTestActivity();
    // Stesso identifier dell'attività, ma in un carosello dei tipi di POI: resta senza immagine.
    $item = activityImageTestItem($activity->identifier);
    $app = activityImageTestApp(['HOME' => [activityImageTestBox([$item], 'poi_types')]]);

    expect(activityImageTestHome($app)[0]['items'][0])->toBe($item);
});

it('keeps the horizontal_scroll box keys unchanged', function () {
    App::factory()->createQuietly();
    [$activity] = activityImageTestActivity();
    $box = activityImageTestBox([activityImageTestItem($activity->identifier)]);
    $app = activityImageTestApp(['HOME' => [$box]]);

    $out = activityImageTestHome($app)[0];

    expect(array_keys($out))->toBe(array_keys($box))
        ->and(array_keys($out['items'][0]))->toBe(array_keys($box['items'][0]));
});

it('returns config_home unchanged when HOME or items have an unexpected shape', function (array|string $home) {
    $app = activityImageTestApp($home);

    // Niente `not->toThrow(Throwable::class)`: con un'interfaccia Pest controlla solo che il
    // messaggio contenga «Throwable», e la negazione passa anche quando la closure lancia.
    // Un'eccezione qui fa fallire il test da sola.
    $config = (new AppConfigService($app->fresh()))->config();

    expect($config)->toBeArray();
})->with([
    'HOME assente' => [['OTHER' => []]],
    'items non array' => [['HOME' => [['box_type' => 'horizontal_scroll', 'item_type' => 'activities', 'items' => 'x']]]],
    'box non array' => [['HOME' => ['x']]],
    'config_home non JSON' => ['non json'],
]);

it('names the 400x200 thumbnail conversion in one place', function () {
    expect(MediaService::make()->thumbnailConversionName())->toBe('thumbnail_400_200');
});
