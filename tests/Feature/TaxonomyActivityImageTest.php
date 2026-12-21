<?php

declare(strict_types=1);

use Ebess\AdvancedNovaMediaLibrary\Fields\Images as EbessImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Laravel\Nova\Http\Requests\NovaRequest;
use Tests\TestCase;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Nova\Fields\Images as WmImages;
use Wm\WmPackage\Nova\TaxonomyActivity as TaxonomyActivityResource;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    // UpdateAppConfigJob::uniqueVia() usa Cache::store('redis'): dallo shard serve l'array store (oc:8564).
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    Bus::fake();
    // MediaObserver assegna al media di un model senza app_id la prima App esistente.
    App::factory()->createQuietly();
});

it('keeps a single image on an activity: a new upload replaces the previous one', function () {
    $activity = TaxonomyActivity::create(['identifier' => 'hiking-'.uniqid(), 'name' => ['it' => 'Escursionismo']]);

    $activity->addMedia(UploadedFile::fake()->image('a.jpg', 800, 600))->toMediaCollection('default');
    $activity->addMedia(UploadedFile::fake()->image('b.jpg', 800, 600))->toMediaCollection('default');

    $fresh = $activity->fresh();
    expect($fresh->getMedia('default'))->toHaveCount(1)
        ->and($fresh->getFirstMedia('default')->file_name)->toBe('b.jpg');
});

it('shows a single-image field on the default collection in the TaxonomyActivity resource', function () {
    $activity = TaxonomyActivity::create(['identifier' => 'hiking-'.uniqid(), 'name' => ['it' => 'Escursionismo']]);

    $field = collect((new TaxonomyActivityResource($activity))->fields(NovaRequest::create('/')))
        ->first(fn ($field) => $field instanceof EbessImages && $field->attribute === 'default');

    expect($field)->not->toBeNull();

    $field->resolve($activity);

    expect($field->meta['multiple'] ?? null)->toBeFalse()
        // Dopo il testo della Resource, l'avviso che il ritaglio elimina l'originale (oc:9184).
        ->and($field->helpText)->toBe(__('Used in the activity carousels of the app home when an item has no Image URL. One image only: a new upload replaces the current one.').'<br>'.__(WmImages::CROP_WARNING));
});
