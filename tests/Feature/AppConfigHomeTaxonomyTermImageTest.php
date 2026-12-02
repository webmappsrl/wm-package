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
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Services\Models\App\AppConfigService;
use Wm\WmPackage\Services\Models\MediaService;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    Bus::fake();
    // MediaObserver assegna al media di un model senza app_id la prima App esistente: deve
    // esisterne una prima che il media venga creato.
    App::factory()->createQuietly();
});

function termImageTestApp(array $home): App
{
    $app = App::factory()->createQuietly();
    DB::table('apps')->where('id', $app->id)->update(['config_home' => json_encode(['HOME' => $home])]);

    return $app->fresh();
}

function termImageTestHome(App $app): array
{
    return (new AppConfigService($app->fresh()))->config()['HOME'] ?? [];
}

/** @return array{0: TaxonomyTerm, 1: TaxonomyTerm, 2: ?Media} */
function termImageTestTaxonomyWithTerm(bool $withImage = true, bool $thumbnailGenerated = true): array
{
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-geomining-'.$suffix,
        'name' => ['it' => 'Passeggiate Geo-Minerarie'],
        'parent_id' => $taxonomy->id,
    ]);

    $media = null;
    if ($withImage) {
        /** @var Media $media */
        $media = $term->addMedia(UploadedFile::fake()->image('geo.jpg', 800, 600))->toMediaCollection('default');
        if ($thumbnailGenerated) {
            $media->markAsConversionGenerated(MediaService::make()->thumbnailConversionName());
            $media->save();
        }
        $media = $media->fresh();
    }

    return [$taxonomy, $term, $media];
}

function termImageTestBox(TaxonomyTerm $taxonomy, array $items): array
{
    return [
        'box_type' => 'horizontal_scroll',
        'item_type' => $taxonomy->identifier,
        'title' => ['it' => 'Catalogo', 'en' => 'Catalogue'],
        'items' => $items,
    ];
}

it('uses the term thumbnail when the item image_url is empty', function () {
    [$taxonomy, $term, $media] = termImageTestTaxonomyWithTerm();
    $app = termImageTestApp([
        termImageTestBox($taxonomy, [['res' => $term->identifier, 'image_url' => '']]),
    ]);

    $home = termImageTestHome($app);
    $box = collect($home)->first(fn ($b) => ($b['item_type'] ?? null) === $taxonomy->identifier);

    expect($box)->not->toBeNull()
        ->and($box['items'][0]['image_url'])->toBe((string) MediaService::make()->getThumbnailUrl($media));
});

it('keeps a filled image_url on a term item', function () {
    [$taxonomy, $term] = termImageTestTaxonomyWithTerm();
    $app = termImageTestApp([
        termImageTestBox($taxonomy, [['res' => $term->identifier, 'image_url' => 'https://example.test/custom.jpg']]),
    ]);

    $box = collect(termImageTestHome($app))->first(fn ($b) => ($b['item_type'] ?? null) === $taxonomy->identifier);

    expect($box['items'][0]['image_url'])->toBe('https://example.test/custom.jpg');
});

it('leaves the image_url empty when the term has no image', function () {
    [$taxonomy, $term] = termImageTestTaxonomyWithTerm(withImage: false);
    $app = termImageTestApp([
        termImageTestBox($taxonomy, [['res' => $term->identifier, 'image_url' => '']]),
    ]);

    $box = collect(termImageTestHome($app))->first(fn ($b) => ($b['item_type'] ?? null) === $taxonomy->identifier);

    expect($box['items'][0]['image_url'] ?? '')->toBe('');
});

it('leaves the image_url empty while the term thumbnail is still queued', function () {
    [$taxonomy, $term] = termImageTestTaxonomyWithTerm(thumbnailGenerated: false);
    $app = termImageTestApp([
        termImageTestBox($taxonomy, [['res' => $term->identifier, 'image_url' => '']]),
    ]);

    $box = collect(termImageTestHome($app))->first(fn ($b) => ($b['item_type'] ?? null) === $taxonomy->identifier);

    expect($box['items'][0]['image_url'] ?? '')->toBe('');
});
