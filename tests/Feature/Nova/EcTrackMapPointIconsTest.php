<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Laravel\Nova\Nova;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\TaxonomyPoiType;
use Wm\WmPackage\Services\IconSvgService;

/**
 * I POI sulla mappa della traccia escono con il nome dell'icona del loro type (oc:9231); i disegni
 * si chiedono a parte, all'endpoint `point-icons`.
 */
beforeEach(function () {
    $this->testApp = App::factory()->createQuietly();
    $this->track = EcTrack::factory()->createQuietly(['app_id' => $this->testApp->id, 'properties' => []]);
    $this->poi = EcPoi::factory()->createQuietly(['app_id' => $this->testApp->id]);
    $this->track->ecPois()->attach($this->poi->id);
});

function mapPoiProperties(EcTrack $track): array
{
    $features = $track->fresh()->getFeatureCollectionMap()['features'];

    return collect($features)->firstWhere('geometry.type', 'Point')['properties'];
}

it('gives each poi the icon of its type', function () {
    $type = TaxonomyPoiType::query()->create(['name' => ['it' => 'Ulivo'], 'identifier' => 'olive-tree-'.uniqid(), 'icon' => 'txn-olive-tree']);
    $this->poi->taxonomyPoiTypes()->attach($type->id);

    expect(mapPoiProperties($this->track))
        ->pointIcon->toBe('txn-olive-tree')
        ->pointIconColor->toBe('darkorange')
        ->tooltip->not->toBeEmpty()
        ->link->toContain('ec-pois/'.$this->poi->id);
});

it('leaves a poi without type as a circle', function () {
    expect(mapPoiProperties($this->track))->pointIcon->toBeNull();
});

it('draws a poi without colors in its type in orange with a white border, with or without an icon', function () {
    $default = ['pointIconColor' => 'darkorange', 'pointFillColor' => 'darkorange', 'pointStrokeColor' => 'white'];

    expect(mapPoiProperties($this->track))->toMatchArray($default);

    attachPoiType($this->poi, ['source_id' => '1']);

    expect(mapPoiProperties($this->track))->toMatchArray($default);
});

it('draws a poi in the colors of its type', function () {
    attachPoiType($this->poi, ['color' => '#2563EB', 'borderColor' => '#000']);

    expect(mapPoiProperties($this->track))
        ->toMatchArray(['pointIconColor' => '#2563EB', 'pointFillColor' => '#2563EB', 'pointStrokeColor' => '#000']);
});

it('uses the colors of a type without icon when no type has one', function () {
    attachPoiType($this->poi, ['color' => '#2563EB'], null);

    expect(mapPoiProperties($this->track))->toMatchArray(['pointIcon' => null, 'pointFillColor' => '#2563EB']);

    attachPoiType($this->poi, ['color' => '#118833']);

    expect(mapPoiProperties($this->track))->toMatchArray(['pointIcon' => 'txn-olive-tree', 'pointFillColor' => '#118833']);
});

it('uses the default color of the shard when the type has none', function () {
    config(['wm-package.poi_map_color' => '#118833']);

    expect(mapPoiProperties($this->track))->toMatchArray(['pointIconColor' => '#118833', 'pointFillColor' => '#118833']);

    attachPoiType($this->poi, ['color' => '#2563EB']);

    expect(mapPoiProperties($this->track))->toMatchArray(['pointIconColor' => '#2563EB', 'pointFillColor' => '#2563EB']);
});

it('stays orange when the default color of the shard is not hexadecimal', function (mixed $color) {
    config(['wm-package.poi_map_color' => $color]);

    expect(mapPoiProperties($this->track))->toMatchArray(['pointIconColor' => 'darkorange', 'pointFillColor' => 'darkorange']);
})->with([null, '', 'arancione']);

it('ignores a color that is not hexadecimal, because the map would stop drawing', function (mixed $color) {
    attachPoiType($this->poi, ['color' => $color, 'borderColor' => $color]);

    expect(mapPoiProperties($this->track))->toMatchArray(['pointFillColor' => 'darkorange', 'pointStrokeColor' => 'white']);
})->with(['arancione', '#12', '', 7, [['#ffffff']]]);

it('returns only the drawings the icon set has', function () {
    Nova::auth(fn () => true);
    Cache::flush();
    Storage::disk('wmfe')->put('webmapp/json/icons.json', (string) json_encode([
        'height' => 1024,
        'icons' => [['paths' => ['M1 1h2v2z']]],
        'selection' => [['name' => 'txn-olive-tree']],
    ]));
    resetIconSvgService();

    $this->getJson('/nova-vendor/feature-collection-map/point-icons?names=txn-olive-tree,txn-unknown')
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('txn-olive-tree', fn (string $svg) => str_contains($svg, 'M1 1h2v2z'));

    resetIconSvgService();
});

it('returns an empty object without names', function () {
    Nova::auth(fn () => true);

    expect($this->getJson('/nova-vendor/feature-collection-map/point-icons')->assertOk()->getContent())->toBe('{}');
});

function attachPoiType(EcPoi $poi, array $properties, ?string $icon = 'txn-olive-tree'): void
{
    $type = TaxonomyPoiType::query()->create(['name' => ['it' => 'Ulivo'], 'identifier' => 'olive-tree-'.uniqid(), 'icon' => $icon, 'properties' => $properties]);
    $poi->taxonomyPoiTypes()->attach($type->id);
}

/** I disegni restano in una proprietà statica per tutta la durata del processo. */
function resetIconSvgService(): void
{
    foreach (['pathsByName', 'height'] as $property) {
        (new ReflectionProperty(IconSvgService::class, $property))->setValue(null, null);
    }
}
