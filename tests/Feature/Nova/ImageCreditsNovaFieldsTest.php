<?php

declare(strict_types=1);

use Ebess\AdvancedNovaMediaLibrary\Fields\Images;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;
use Tests\TestCase;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\Layer;
use Wm\WmPackage\Models\Media;
use Wm\WmPackage\Nova\Fields\ImageCredits;
use Wm\WmPackage\Nova\Layer as LayerResource;
use Wm\WmPackage\Nova\Media as MediaResource;

/**
 * Didascalia, autore e crediti in Nova (oc:9190): sulla foto di un Layer, come tracce e POI, e nella
 * pagina «Media», che cerca come «scegli un file esistente» e per id.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    Storage::fake('public');
    config(['wm-media-library.disk_name' => 'public', 'media-library.disk_name' => 'public']);
});

function novaCreditsPhoto(array $customProperties = [], string $fileName = 'foto.png'): Media
{
    $poi = EcPoi::factory()->createQuietly(['app_id' => App::factory()->createQuietly()->id, 'properties' => []]);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $media = $poi->addMediaFromString($png)->usingFileName($fileName)
        ->withCustomProperties($customProperties)->toMediaCollection('default');

    return Media::query()->findOrFail($media->id);
}

it('chiede didascalia, autore e crediti sulla foto di un Layer', function () {
    $images = collect((new LayerResource(new Layer))->fields(NovaRequest::create('/')))
        ->first(fn ($field) => $field instanceof Images && $field->attribute === 'default');

    expect($images)->not->toBeNull()
        ->and(collect($images->meta['customPropertiesFields'])->pluck('attribute')->all())
        ->toBe([ImageCredits::CAPTION, ImageCredits::AUTHOR, ImageCredits::CREDITS]);
});

it('mostra didascalia, autore e crediti nella pagina «Media»', function () {
    $photo = novaCreditsPhoto(['caption' => 'Il Monte Corrasi', 'author' => 'Autore', 'sardegnasentieri_nid' => 12]);
    $fields = collect((new MediaResource($photo))->fields(NovaRequest::create('/')))
        ->filter(fn ($field) => $field instanceof Text && str_starts_with($field->attribute, 'custom_properties->'))
        ->each(fn (Text $field) => $field->resolve($photo));

    expect($fields->pluck('attribute')->values()->all())
        ->toBe(['custom_properties->caption', 'custom_properties->author', 'custom_properties->credits'])
        ->and($fields->pluck('value')->values()->all())->toBe(['Il Monte Corrasi', 'Autore', null]);
});

it('salva i crediti dalla pagina «Media» senza toccare le altre custom properties', function () {
    $photo = novaCreditsPhoto(['caption' => 'Il Monte Corrasi', 'sardegnasentieri_nid' => 12]);
    $request = NovaRequest::create('/', 'PUT', ['custom_properties->author' => 'Nuovo autore', 'custom_properties->credits' => 'Agenzia']);

    collect((new MediaResource($photo))->fields($request))
        ->filter(fn ($field) => $field instanceof Text && str_starts_with($field->attribute, 'custom_properties->'))
        ->each(fn (Text $field) => $field->fill($request, $photo));
    $photo->save();

    expect($photo->fresh()->custom_properties)->toMatchArray([
        'caption' => 'Il Monte Corrasi',
        'author' => 'Nuovo autore',
        'credits' => 'Agenzia',
        'sardegnasentieri_nid' => 12,
    ]);
});

it('cerca nella pagina «Media» per parole e per id', function () {
    $photo = novaCreditsPhoto(['caption' => 'Ponte tibetano'], 'Nuraghe_20Muschiu.jpg');
    $other = novaCreditsPhoto([], 'Monte_20Corrasi.jpg');
    $search = new ReflectionMethod(MediaResource::class, 'applySearch');
    $ids = fn (string $text) => $search->invoke(null, Media::query()->whereIn('id', [$photo->id, $other->id]), $text)->pluck('id')->all();

    expect($ids('nuraghe muschiu'))->toBe([$photo->id])
        ->and($ids('TIBETANO'))->toBe([$photo->id])
        ->and($ids((string) $other->id))->toBe([$other->id]);
});
