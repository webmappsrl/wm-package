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
use Wm\WmPackage\Listeners\RefreshAppConfigOnTaxonomyThumbnail;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Media;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Services\Models\App\TaxonomyImageConfigRefresher;
use Wm\WmPackage\Services\Models\MediaService;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    Bus::fake();
    // MediaObserver assegna al media di un model senza app_id la prima App esistente.
    App::factory()->createQuietly();
});

/** @return array{0: TaxonomyTerm, 1: TaxonomyTerm} */
function refreshTermTestTaxonomy(): array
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

    return [$taxonomy, $term];
}

function refreshTermTestApp(TaxonomyTerm $taxonomy, string $termIdentifier): App
{
    $app = App::factory()->createQuietly();
    DB::table('apps')->where('id', $app->id)->update([
        'config_home' => json_encode(['HOME' => [[
            'box_type' => 'horizontal_scroll',
            'item_type' => $taxonomy->identifier,
            'title' => ['it' => 'Catalogo'],
            'items' => [['res' => $termIdentifier, 'image_url' => '']],
        ]]]),
    ]);

    return $app->fresh();
}

function refreshTermTestMedia(TaxonomyTerm $term): Media
{
    /** @var Media $media */
    $media = $term->addMedia(UploadedFile::fake()->image('geo.jpg', 800, 600))->toMediaCollection('default');

    return $media->fresh();
}

it('rewrites the config of the apps using a term when its thumbnail is ready', function () {
    [$taxonomy, $term] = refreshTermTestTaxonomy();
    $app = refreshTermTestApp($taxonomy, $term->identifier);
    $media = refreshTermTestMedia($term);

    Bus::fake();
    (new RefreshAppConfigOnTaxonomyThumbnail)->handle(new ConversionHasBeenCompletedEvent(
        $media,
        new Conversion(MediaService::make()->thumbnailConversionName())
    ));

    Bus::assertDispatched(UpdateAppConfigJob::class, fn ($job) => true);
});

it('ignores a conversion that is not the 400x200 thumbnail', function () {
    [$taxonomy, $term] = refreshTermTestTaxonomy();
    refreshTermTestApp($taxonomy, $term->identifier);
    $media = refreshTermTestMedia($term);

    Bus::fake();
    (new RefreshAppConfigOnTaxonomyThumbnail)->handle(new ConversionHasBeenCompletedEvent(
        $media,
        new Conversion('thumbnail_100_100')
    ));

    Bus::assertNotDispatched(UpdateAppConfigJob::class);
});

it('recognises a media of a taxonomy term as a taxonomy media', function () {
    [, $term] = refreshTermTestTaxonomy();
    $media = refreshTermTestMedia($term);

    expect(TaxonomyImageConfigRefresher::isTaxonomyMedia($media))->toBeTrue();
});

it('does not dispatch for an app that does not use that term', function () {
    [$taxonomy, $term] = refreshTermTestTaxonomy();
    [$otherTaxonomy, $otherTerm] = refreshTermTestTaxonomy();
    refreshTermTestApp($otherTaxonomy, $otherTerm->identifier);
    $media = refreshTermTestMedia($term);

    Bus::fake();
    (new TaxonomyImageConfigRefresher)->refresh($media);

    Bus::assertNotDispatched(UpdateAppConfigJob::class);
});

it('dispatches UpdateAppConfigJob when the term image is deleted', function () {
    [$taxonomy, $term] = refreshTermTestTaxonomy();
    refreshTermTestApp($taxonomy, $term->identifier);
    $media = refreshTermTestMedia($term);

    Bus::fake();
    $media->delete();

    Bus::assertDispatched(UpdateAppConfigJob::class);
});
