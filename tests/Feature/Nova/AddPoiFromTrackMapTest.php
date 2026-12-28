<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Http\Requests\ResourceDetailRequest;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\Layer;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Nova\EcTrack as EcTrackResource;
use Wm\WmPackage\Nova\Fields\FeatureCollectionMap\src\EcTrackMap;
use Wm\WmPackage\Nova\Fields\FeatureCollectionMap\src\FeatureCollectionMap;
use Wm\WmPackage\Nova\Layer as LayerResource;
use Wm\WmPackage\Services\RolesAndPermissionsService;

/** Il pulsante «Aggiungi EC POI» sulla mappa della traccia (oc:9231): chi lo vede e dove porta. */
beforeEach(function () {
    // Aprire la detail view di una traccia senza DEM ne accoda il calcolo (oc:8660).
    Bus::fake();
    RolesAndPermissionsService::seedDatabase();
    [$this->trackApp, $this->otherApp] = $this->twoApps();
    $this->track = EcTrack::factory()->createQuietly(['app_id' => $this->trackApp->id]);
});

/** @param  class-string<NovaRequest>  $requestClass */
function addPointActionFor(User $user, object $resource, string $requestClass = ResourceDetailRequest::class): ?array
{
    test()->actingAs($user);
    $request = $requestClass::create('/');
    $request->setUserResolver(fn () => $user);

    $field = collect($resource->fields($request))->first(fn ($field) => $field instanceof FeatureCollectionMap);

    return $field?->meta()['addPointAction'] ?? null;
}

function userWithRole(string $role, ?App $app = null): User
{
    $user = User::factory()->create();
    $app ? $user->assignRole($role, $app->id) : $user->assignRole($role);

    return $user;
}

it('offers the button to who manages the pois of the app of the track', function () {
    $action = addPointActionFor(userWithRole('Editor', $this->trackApp), new EcTrackResource($this->track));

    expect($action['url'])->toBe("/resources/ec-pois/new?viaResource=ec-tracks&viaResourceId={$this->track->id}")
        ->and($action)->toHaveKeys(['label', 'cancelLabel', 'hint']);
});

it('offers the button to an administrator', function () {
    expect(addPointActionFor(userWithRole('Administrator'), new EcTrackResource($this->track)))->not->toBeNull();
});

it('hides the button from who manages the pois of another app', function () {
    expect(addPointActionFor(userWithRole('Editor', $this->otherApp), new EcTrackResource($this->track)))->toBeNull();
});

it('hides the button from who cannot manage pois', function () {
    expect(addPointActionFor(userWithRole('Contributor', $this->trackApp), new EcTrackResource($this->track)))->toBeNull();
});

/** Uno shard con policy proprie, scritte prima di `createForTrack`: ognuno gestisce le proprie tracce. */
class ShardPoiPolicy
{
    public function create(User $user): bool
    {
        return $user->hasRole('Editor');
    }
}

class ShardTrackPolicy
{
    public function update(User $user, EcTrack $track): bool
    {
        return $track->user_id === $user->id;
    }
}

it('asks create and update to a shard policy that does not know the button', function () {
    Gate::policy(EcPoi::class, ShardPoiPolicy::class);
    Gate::policy(EcTrack::class, ShardTrackPolicy::class);
    $owner = userWithRole('Editor', $this->trackApp);
    $this->track->forceFill(['user_id' => $owner->id])->saveQuietly();
    $contributor = userWithRole('Contributor', $this->trackApp);
    $contributorTrack = EcTrack::factory()->createQuietly(['app_id' => $this->trackApp->id, 'user_id' => $contributor->id]);

    expect(addPointActionFor($owner, new EcTrackResource($this->track)))->not->toBeNull()
        ->and(addPointActionFor(userWithRole('Editor', $this->trackApp), new EcTrackResource($this->track)))->toBeNull()
        ->and(addPointActionFor($contributor, new EcTrackResource($contributorTrack)))->toBeNull();
});

it('keeps the button out of the map field shared by the other resources', function () {
    $user = userWithRole('Administrator');
    $request = ResourceDetailRequest::create('/');
    $request->setUserResolver(fn () => $user);
    $this->actingAs($user);
    $layer = Layer::factory()->createQuietly(['app_id' => $this->trackApp->id]);
    $mapOf = fn (object $resource) => collect($resource->fields($request))->first(fn ($field) => $field instanceof FeatureCollectionMap);

    expect($mapOf(new EcTrackResource($this->track)))->toBeInstanceOf(EcTrackMap::class)
        ->and($mapOf(new EcTrackResource($this->track))->component())->toBe('ec-track-map')
        ->and($mapOf(new LayerResource($layer)))->not->toBeInstanceOf(EcTrackMap::class)
        ->and(method_exists(FeatureCollectionMap::class, 'addPointAction'))->toBeFalse();
});

it('asks the poi policy only in the detail view', function () {
    $resource = new EcTrackResource($this->track);

    expect(addPointActionFor(userWithRole('Administrator'), $resource, NovaRequest::class))->toBeNull();
});
