<?php

declare(strict_types=1);

use Ebess\AdvancedNovaMediaLibrary\Fields\Images;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Laravel\Nova\Http\Requests\NovaRequest;
use Tests\TestCase;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Nova\TaxonomyTerm as TaxonomyTermResource;
use Wm\WmPackage\Services\Models\MediaService;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    // UpdateAppConfigJob::uniqueVia() usa Cache::store('redis'): dallo shard serve l'array store (oc:8564).
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    Bus::fake();
    // MediaObserver assegna al media di un model senza app_id la prima App esistente.
    App::factory()->createQuietly();
});

function termImageTestTaxonomy(): TaxonomyTerm
{
    return TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.uniqid(),
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
}

it('keeps a single image on a taxonomy: a new upload replaces the previous one', function () {
    $taxonomy = termImageTestTaxonomy();

    $taxonomy->addMedia(UploadedFile::fake()->image('a.jpg', 800, 600))->toMediaCollection('default');
    $taxonomy->addMedia(UploadedFile::fake()->image('b.jpg', 800, 600))->toMediaCollection('default');

    $fresh = $taxonomy->fresh();
    expect($fresh->getMedia('default'))->toHaveCount(1)
        ->and($fresh->getFirstMedia('default')->file_name)->toBe('b.jpg');
});

it('keeps a single image on a term, like on its taxonomy', function () {
    $taxonomy = termImageTestTaxonomy();
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-geomining-'.uniqid(),
        'name' => ['it' => 'Passeggiate Geo-Minerarie'],
        'parent_id' => $taxonomy->id,
    ]);

    $term->addMedia(UploadedFile::fake()->image('a.jpg', 800, 600))->toMediaCollection('default');
    $term->addMedia(UploadedFile::fake()->image('b.jpg', 800, 600))->toMediaCollection('default');

    $fresh = $term->fresh();
    expect($fresh->getMedia('default'))->toHaveCount(1)
        ->and($fresh->getFirstMedia('default')->file_name)->toBe('b.jpg');
});

it('declares the 400x200 thumbnail conversion on the default collection', function () {
    $term = termImageTestTaxonomy();

    $term->registerMediaConversions();

    $names = collect($term->mediaConversions)->map(fn ($conversion) => $conversion->getName());

    expect($names)->toContain(MediaService::make()->thumbnailConversionName());
});

it('shows a single-image field on the default collection in the TaxonomyTerm resource', function () {
    $term = termImageTestTaxonomy();

    $field = collect((new TaxonomyTermResource($term))->fields(NovaRequest::create('/')))
        ->first(fn ($field) => $field instanceof Images && $field->attribute === 'default');

    expect($field)->not->toBeNull();

    $field->resolve($term);

    expect($field->meta['multiple'] ?? null)->toBeFalse();
});
