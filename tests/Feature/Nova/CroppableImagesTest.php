<?php

declare(strict_types=1);

use Ebess\AdvancedNovaMediaLibrary\Fields\Images as EbessImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Nova\Fields\Hidden;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Resource;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Nova\Fields\ImageCredits;
use Wm\WmPackage\Nova\Fields\Images as WmImages;
use Wm\WmPackage\Nova\Layer;
use Wm\WmPackage\Nova\TaxonomyActivity;
use Wm\WmPackage\Nova\UgcPoi;

// Gira dallo shard (Tests\TestCase): escluso in phpunit.xml.dist (oc:9184).
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    // UpdateAppConfigJob::uniqueVia() usa Cache::store('redis'): dallo shard serve l'array store (oc:8564).
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    Bus::fake();
    // MediaObserver assegna al media di un model senza app_id la prima App esistente.
    App::factory()->createQuietly();
});

function croppableTestTerm(): TaxonomyTerm
{
    return TaxonomyTerm::create([
        'identifier' => 'croppable-'.uniqid(),
        'name' => ['it' => 'Termine di prova'],
    ]);
}

function croppableTestMedia(): Media
{
    return croppableTestTerm()
        ->addMedia(UploadedFile::fake()->image('a.jpg', 800, 600))
        ->toMediaCollection('default');
}

it('adds the crop query to the original url only', function () {
    $media = croppableTestMedia();

    $urls = (new WmImages('Image', 'default'))->getConversionUrls($media);
    $ebessUrls = (new EbessImages('Image', 'default'))->getConversionUrls($media);

    expect($urls['__original__'])->toBe($media->getFullUrl().'?'.WmImages::ORIGINAL_URL_QUERY)
        ->and(WmImages::ORIGINAL_URL_QUERY)->toBe('wm-crop=1');

    foreach (['form', 'indexView', 'detailView', 'preview'] as $key) {
        expect($urls[$key])->toBe($ebessUrls[$key]);
    }
});

it('appends the crop query with an ampersand when the url already has one', function () {
    $media = Mockery::mock(Media::class)->makePartial();
    $media->shouldReceive('getFullUrl')->andReturn('https://example.test/a.jpg?v=1');

    $urls = (new WmImages('Image', 'default'))->getConversionUrls($media);

    expect($urls['__original__'])->toBe('https://example.test/a.jpg?v=1&wm-crop=1');
});

it('leaves temporary urls untouched', function () {
    $declaring = (new ReflectionMethod(WmImages::class, 'getTemporaryConversionUrls'))->getDeclaringClass()->getName();

    expect($declaring)->not->toBe(WmImages::class);
});

/**
 * Esegue il campo come fa Nova al salvataggio del form: `__media__` porta id e file nuovi per
 * indice, `__media-custom-properties__` le proprietà di ogni indice.
 *
 * @param  array<int, int|UploadedFile>  $items
 * @param  array<int, array<string, mixed>>  $properties
 */
function croppableFill(WmImages $field, $model, array $items, array $properties): void
{
    $ids = array_filter($items, fn ($item) => ! $item instanceof UploadedFile);
    $files = array_filter($items, fn ($item) => $item instanceof UploadedFile);

    $request = NovaRequest::create('/nova-api/test', 'PUT', [
        '__media__' => ['default' => $ids],
        '__media-custom-properties__' => ['default' => $properties],
    ], [], ['__media__' => ['default' => $files]]);

    $callback = $field->fill($request, $model);
    $callback();
}

function croppablePhotoField(): WmImages
{
    return WmImages::make('Image', 'default')->customPropertiesFields(ImageCredits::fields());
}

function croppableTestPoi(): EcPoi
{
    return EcPoi::factory()->createQuietly();
}

function croppableAddPhoto($model, string $name, array $properties): Media
{
    return $model->addMedia(UploadedFile::fake()->image($name, 800, 600))
        ->withCustomProperties($properties)
        ->toMediaCollection('default');
}

it('sends the media id to the form with the custom properties', function () {
    $media = croppableTestMedia();
    $field = croppablePhotoField();

    $hidden = collect($field->meta['customPropertiesFields'])
        ->first(fn ($f) => $f->attribute === WmImages::SOURCE_MEDIA_ID);

    expect($field->serializeMedia($media)['custom_properties'][WmImages::SOURCE_MEDIA_ID])->toBe($media->getKey())
        ->and(WmImages::SOURCE_MEDIA_ID)->toBe('source_media_id')
        ->and($hidden)->toBeInstanceOf(Hidden::class)
        ->and(collect($field->meta['customPropertiesFields'])->pluck('attribute')->all())
        ->toBe(['caption', 'author', 'credits', 'source_media_id']);

    // Senza didascalia, autore e crediti niente campo nascosto: la matita aprirebbe un form vuoto.
    $plain = WmImages::make('Image', 'default');
    expect($plain->meta['customPropertiesFields'] ?? [])->toBe([])
        ->and($plain->serializeMedia($media)['custom_properties'])->not->toHaveKey(WmImages::SOURCE_MEDIA_ID);
});

it('keeps the custom properties of the photo a crop replaces', function () {
    $poi = croppableTestPoi();
    $old = croppableAddPhoto($poi, 'a.jpg', [
        'sardegnasentieri_import' => true,
        'sardegnasentieri_source_url' => 'https://example.test/a.jpg',
        'caption' => 'Vecchia',
        'author' => 'Rossi',
    ]);

    croppableFill(croppablePhotoField(), $poi->fresh(), [0 => UploadedFile::fake()->image('a.jpg', 400, 300)], [
        0 => ['caption' => 'Nuova', 'author' => 'Rossi', 'credits' => '', WmImages::SOURCE_MEDIA_ID => $old->getKey()],
    ]);

    $photos = $poi->fresh()->getMedia('default');
    $new = $photos->first();

    expect(Media::find($old->getKey()))->toBeNull()
        ->and($photos)->toHaveCount(1)
        ->and($new->getCustomProperty('sardegnasentieri_import'))->toBeTrue()
        ->and($new->getCustomProperty('sardegnasentieri_source_url'))->toBe('https://example.test/a.jpg')
        ->and($new->getCustomProperty('caption'))->toBe('Nuova')
        ->and(array_key_exists(WmImages::SOURCE_MEDIA_ID, $new->custom_properties))->toBeFalse();
});

it('keeps the position of a cropped photo', function () {
    $poi = croppableTestPoi();
    $a = croppableAddPhoto($poi, 'a.jpg', ['caption' => 'A']);
    $b = croppableAddPhoto($poi, 'b.jpg', ['caption' => 'B', 'sardegnasentieri_import' => true]);
    $c = croppableAddPhoto($poi, 'c.jpg', ['caption' => 'C']);

    croppableFill(croppablePhotoField(), $poi->fresh(), [
        0 => $a->getKey(),
        1 => UploadedFile::fake()->image('b.jpg', 400, 300),
        2 => $c->getKey(),
    ], [
        0 => ['caption' => 'A', WmImages::SOURCE_MEDIA_ID => $a->getKey()],
        1 => ['caption' => 'B', WmImages::SOURCE_MEDIA_ID => $b->getKey()],
        2 => ['caption' => 'C', WmImages::SOURCE_MEDIA_ID => $c->getKey()],
    ]);

    $photos = $poi->fresh()->getMedia('default');

    expect($photos->pluck('custom_properties.caption')->all())->toBe(['A', 'B', 'C'])
        ->and($photos[1]->getKey())->not->toBe($b->getKey())
        ->and($photos[1]->getCustomProperty('sardegnasentieri_import'))->toBeTrue();
});

it('ignores a source media id of another model', function () {
    $poi = croppableTestPoi();
    $other = croppableAddPhoto(croppableTestPoi(), 'x.jpg', ['sardegnasentieri_import' => true, 'caption' => 'Altra']);

    croppableFill(croppablePhotoField(), $poi->fresh(), [0 => UploadedFile::fake()->image('n.jpg', 400, 300)], [
        0 => ['caption' => 'Nuova', WmImages::SOURCE_MEDIA_ID => $other->getKey()],
    ]);

    $new = $poi->fresh()->getFirstMedia('default');

    expect($new->getCustomProperty('sardegnasentieri_import'))->toBeNull()
        ->and($new->getCustomProperty('caption'))->toBe('Nuova')
        ->and(array_key_exists(WmImages::SOURCE_MEDIA_ID, $new->custom_properties))->toBeFalse()
        ->and(Media::find($other->getKey())->getCustomProperty('caption'))->toBe('Altra');
});

it('leaves no source media id after a save without crops', function () {
    $poi = croppableTestPoi();
    $a = croppableAddPhoto($poi, 'a.jpg', ['caption' => 'A']);
    $b = croppableAddPhoto($poi, 'b.jpg', ['caption' => 'B']);

    croppableFill(croppablePhotoField(), $poi->fresh(), [0 => $a->getKey(), 1 => $b->getKey()], [
        0 => ['caption' => 'A', WmImages::SOURCE_MEDIA_ID => $a->getKey()],
        1 => ['caption' => 'B', WmImages::SOURCE_MEDIA_ID => $b->getKey()],
    ]);

    foreach ($poi->fresh()->getMedia('default') as $photo) {
        expect(array_key_exists(WmImages::SOURCE_MEDIA_ID, $photo->custom_properties))->toBeFalse();
    }
});

it('does not copy properties to a photo added from existing media', function () {
    config(['nova-media-library.enable-existing-media' => true]);
    $poi = croppableTestPoi();
    $source = croppableAddPhoto(croppableTestPoi(), 's.jpg', ['sardegnasentieri_import' => true, 'caption' => 'Sorgente']);

    croppableFill(croppablePhotoField(), $poi->fresh(), [0 => $source->getKey()], [
        0 => ['caption' => 'Sorgente'],
    ]);

    $copy = $poi->fresh()->getFirstMedia('default');

    expect($copy)->not->toBeNull()
        ->and($copy->getKey())->not->toBe($source->getKey())
        ->and($copy->getCustomProperty('sardegnasentieri_import'))->toBeNull()
        ->and($copy->getCustomProperty('caption'))->toBe('Sorgente');
});

it('warns that a crop deletes the original', function () {
    app()->setLocale('it');

    expect(WmImages::make('Image', 'default')->helpText)
        ->toBe("Ritagliare o ruotare una foto la sostituisce: l'originale viene eliminato e non si può recuperare.");

    foreach (['de', 'en', 'es', 'fr', 'it'] as $locale) {
        $translations = json_decode((string) file_get_contents(__DIR__.'/../../../resources/lang/'.$locale.'.json'), true);
        expect($translations)->toHaveKey(WmImages::CROP_WARNING);
    }
});

/**
 * Tutti i campi di una Resource, anche dentro pannelli e tab.
 *
 * @return list<mixed>
 */
function croppableResourceFields(Laravel\Nova\Resource $resource): array
{
    $request = NovaRequest::create('/nova-api/test', 'GET');
    $flatten = function ($items) use (&$flatten): array {
        $out = [];
        foreach ($items as $item) {
            $out[] = $item;
            foreach (['data', 'fields'] as $key) {
                if (is_object($item) && property_exists($item, $key) && is_iterable($item->{$key})) {
                    $out = array_merge($out, $flatten($item->{$key}));
                }
            }
        }

        return $out;
    };

    return $flatten($resource->fields($request));
}

function croppableField(Laravel\Nova\Resource $resource, string $attribute): mixed
{
    return collect(croppableResourceFields($resource))
        ->first(fn ($field) => $field instanceof EbessImages && $field->attribute === $attribute);
}

it('uses the croppable images field on the package photo fields', function () {
    $resources = [
        new Wm\WmPackage\Nova\EcPoi(EcPoi::factory()->makeOne()),
        new UgcPoi(new Wm\WmPackage\Models\UgcPoi),
        new Layer(new Wm\WmPackage\Models\Layer),
        new Wm\WmPackage\Nova\TaxonomyTerm(new TaxonomyTerm),
        new TaxonomyActivity(new Wm\WmPackage\Models\TaxonomyActivity),
    ];

    foreach ($resources as $resource) {
        expect(croppableField($resource, 'default'))->toBeInstanceOf(WmImages::class);
    }
});

it('removes the scissors from app images and the layer logo', function () {
    $logo = croppableField(new Layer(new Wm\WmPackage\Models\Layer), 'logo');
    expect($logo)->not->toBeInstanceOf(WmImages::class)
        ->and($logo->meta['croppable'])->toBeFalse();

    $appFields = collect(croppableResourceFields(new Wm\WmPackage\Nova\App(App::factory()->makeOne())))
        ->filter(fn ($field) => $field instanceof EbessImages);

    expect($appFields->pluck('attribute')->sort()->values()->all())
        ->toBe(['home_images', 'icon', 'icon_small', 'my_downloads', 'my_paths', 'share_frame', 'splash']);
    foreach ($appFields as $field) {
        expect($field)->not->toBeInstanceOf(WmImages::class)
            ->and($field->meta['croppable'])->toBeFalse();
    }
});

it('keeps the crop warning after a help text set by the resource', function () {
    app()->setLocale('it');
    $warning = __(WmImages::CROP_WARNING);

    $field = WmImages::make('Image', 'default')->help('Testo della Resource.');
    expect($field->helpText)->toBe('Testo della Resource.<br>'.$warning);

    $term = croppableField(new Wm\WmPackage\Nova\TaxonomyTerm(new TaxonomyTerm), 'default');
    $activity = croppableField(new TaxonomyActivity(new Wm\WmPackage\Models\TaxonomyActivity), 'default');
    expect($term->helpText)->toEndWith($warning)
        ->and($activity->helpText)->toEndWith($warning);
});

it('does not save the other photos when the form is saved', function () {
    $poi = croppableTestPoi();
    $a = croppableAddPhoto($poi, 'a.jpg', ['caption' => 'A', 'author' => '', 'credits' => '']);
    $b = croppableAddPhoto($poi, 'b.jpg', ['caption' => 'B', 'author' => '', 'credits' => '', 'sardegnasentieri_import' => true]);
    $c = croppableAddPhoto($poi, 'c.jpg', ['caption' => 'C', 'author' => '', 'credits' => '']);

    // Gli observer dei media partono solo se una foto cambia davvero (oc:9184).
    $updated = [];
    Event::listen('eloquent.updated: '.config('media-library.media_model'), function ($media) use (&$updated) {
        $updated[] = $media->getKey();
    });

    croppableFill(croppablePhotoField(), $poi->fresh(), [
        0 => $a->getKey(),
        1 => UploadedFile::fake()->image('b.jpg', 400, 300),
        2 => $c->getKey(),
    ], [
        0 => ['caption' => 'A', 'author' => '', 'credits' => '', WmImages::SOURCE_MEDIA_ID => $a->getKey()],
        1 => ['caption' => 'B', 'author' => '', 'credits' => '', WmImages::SOURCE_MEDIA_ID => $b->getKey()],
        2 => ['caption' => 'C', 'author' => '', 'credits' => '', WmImages::SOURCE_MEDIA_ID => $c->getKey()],
    ]);

    $photos = $poi->fresh()->getMedia('default');

    expect($updated)->not->toContain($a->getKey())
        ->and($updated)->not->toContain($c->getKey())
        ->and($photos[1]->getCustomProperty('sardegnasentieri_import'))->toBeTrue();
    foreach ($photos as $photo) {
        expect($photo->custom_properties)->not->toHaveKey(WmImages::SOURCE_MEDIA_ID);
    }
});

it('does not add the hidden field to fields without photo properties', function () {
    $fields = [
        croppableField(new UgcPoi(new Wm\WmPackage\Models\UgcPoi), 'default'),
        croppableField(new Wm\WmPackage\Nova\TaxonomyTerm(new TaxonomyTerm), 'default'),
        croppableField(new TaxonomyActivity(new Wm\WmPackage\Models\TaxonomyActivity), 'default'),
    ];

    foreach ($fields as $field) {
        expect($field->meta['customPropertiesFields'] ?? [])->toBe([]);
    }
});
