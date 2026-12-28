<?php

use Laravel\Nova\Fields\BelongsTo;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Nova;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Nova\EcPoi as EcPoiResource;
use Wm\WmPackage\Nova\EcTrack as EcTrackResource;
use Wm\WmPackage\Nova\Fields\FeatureCollectionMap\src\FeatureCollectionMap;
use Wm\WmPackage\Services\RolesAndPermissionsService;

/** Il form di creazione del POI aperto dalla mappa di una traccia (oc:9231). */
beforeEach(function () {
    RolesAndPermissionsService::seedDatabase();
    Nova::resources([EcTrackResource::class, EcPoiResource::class]);
    [$this->trackApp, $this->otherApp] = $this->twoApps();
    $this->track = EcTrack::factory()->createQuietly(['app_id' => $this->trackApp->id]);
    $this->editor = User::factory()->create();
    $this->editor->assignRole('Editor', $this->trackApp->id);
});

/** @return array{app: mixed, context: ?string} */
function poiCreationDefaults(User $user, array $query): array
{
    test()->actingAs($user);
    $request = NovaRequest::create('/', 'GET', ['editing' => 'true', 'editMode' => 'create', ...$query]);
    $request->setUserResolver(fn () => $user);
    app()->instance(NovaRequest::class, $request);
    $fields = collect((new EcPoiResource(new EcPoi))->fields($request));

    $appField = $fields->first(fn ($field) => $field instanceof BelongsTo && $field->attribute === 'app');
    $mapField = $fields->first(fn ($field) => $field instanceof FeatureCollectionMap);

    return [
        'app' => (fn () => $this->resolveDefaultValue($request))->call($appField),
        'context' => $mapField->meta()['contextGeojsonUrl'] ?? null,
    ];
}

it('starts from the app and the drawing of the track', function () {
    expect(poiCreationDefaults($this->editor, ['viaResource' => 'ec-tracks', 'viaResourceId' => $this->track->id]))
        ->toBe([
            'app' => $this->trackApp->id,
            'context' => "/nova-vendor/feature-collection-map/ec-tracks/{$this->track->id}",
        ]);
});

it('is the usual form without a track', function () {
    expect(poiCreationDefaults($this->editor, []))->toBe(['app' => null, 'context' => null]);
});

it('still proposes the only app of the shard', function () {
    $this->track->deleteQuietly();
    App::query()->whereKeyNot($this->otherApp->id)->get()->each->deleteQuietly();

    expect(poiCreationDefaults($this->editor, []))->app->toBe($this->otherApp->id);
});

it('ignores a track that does not exist', function () {
    expect(poiCreationDefaults($this->editor, ['viaResource' => 'ec-tracks', 'viaResourceId' => 999999]))
        ->toBe(['app' => null, 'context' => null]);
});

it('ignores a track of an app the user does not manage', function () {
    $foreign = EcTrack::factory()->createQuietly(['app_id' => $this->otherApp->id]);

    expect(poiCreationDefaults($this->editor, ['viaResource' => 'ec-tracks', 'viaResourceId' => $foreign->id]))
        ->toBe(['app' => null, 'context' => null]);
});

it('ignores a resource that is not a track', function () {
    expect(poiCreationDefaults($this->editor, ['viaResource' => 'ec-pois', 'viaResourceId' => $this->track->id]))
        ->toBe(['app' => null, 'context' => null]);
});
