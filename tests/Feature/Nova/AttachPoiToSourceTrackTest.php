<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Nova;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\TaxonomyPoiType;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Nova\App as AppResource;
use Wm\WmPackage\Nova\EcPoi as EcPoiResource;
use Wm\WmPackage\Nova\EcTrack as EcTrackResource;
use Wm\WmPackage\Services\Models\EcTrackService;
use Wm\WmPackage\Services\RolesAndPermissionsService;

/**
 * Il POI creato dalla mappa di una traccia si collega a quella traccia (oc:9231), con una vera
 * richiesta di creazione di Nova.
 */
beforeEach(function () {
    Bus::fake();
    Http::fake();
    RolesAndPermissionsService::seedDatabase();
    Nova::auth(fn () => true);
    // Nova accumula le Resource fra un test e l'altro: con `EcPoi` del package già registrata, la
    // richiesta userebbe quella.
    $this->registeredResources = Nova::$resources;
    Nova::$resources = [];
    Nova::resources([EcTrackResource::class, PoiResourceWithoutUser::class, AppResource::class]);
    [$this->trackApp, $this->otherApp] = $this->twoApps();
    $this->track = EcTrack::factory()->createQuietly(['app_id' => $this->trackApp->id, 'properties' => []]);
    $this->editor = User::factory()->create();
    $this->editor->assignRole('Editor', $this->trackApp->id);
});

afterEach(function () {
    Nova::$resources = $this->registeredResources;
});

/** Nella suite del package `App\Nova\User` è una classe astratta senza modello: il campo non si apre. */
class PoiResourceWithoutUser extends EcPoiResource
{
    public static function uriKey(): string
    {
        return 'ec-pois';
    }

    public function fields(NovaRequest $request): array
    {
        return array_values(array_filter(
            parent::fields($request),
            fn ($field) => ($field->attribute ?? null) !== 'user'
        ));
    }
}

/** @param  array<string, mixed>  $fields */
function createPoiFrom(EcTrack $track, ?int $appId = null, array $fields = []): TestResponse
{
    $query = http_build_query([
        'editing' => 'true', 'editMode' => 'create', 'viaResource' => 'ec-tracks', 'viaResourceId' => $track->id,
    ]);

    return test()->actingAs(test()->editor)->postJson("/nova-api/ec-pois?{$query}", [
        'translations_name_it' => 'Frana di prova',
        'name' => ['it' => 'Frana di prova'],
        'app' => $appId ?? test()->trackApp->id,
        'geometry' => json_encode(['type' => 'Point', 'coordinates' => [9.1, 40.1]]),
        'global' => true,
        'viaResource' => 'ec-tracks',
        'viaResourceId' => $track->id,
        ...$fields,
    ]);
}

it('links the poi once and rebuilds the track after the link', function () {
    $linkedWhenRebuilt = [];
    $this->mock(EcTrackService::class)->shouldReceive('updateDataChain')
        ->andReturnUsing(function (EcTrack $track) use (&$linkedWhenRebuilt) {
            $linkedWhenRebuilt[] = $track->ecPois()->count();
        });

    createPoiFrom($this->track)->assertCreated();

    expect($this->track->ecPois()->pluck('name')->all())->toHaveCount(1)
        ->and($linkedWhenRebuilt)->toBe([1]);
});

it('does not link a poi moved to another app in the form', function () {
    $this->editor->assignRole('Editor', $this->otherApp->id);

    createPoiFrom($this->track, $this->otherApp->id)->assertCreated();

    expect(EcPoi::latest('id')->first()->app_id)->toBe($this->otherApp->id)
        ->and($this->track->ecPois()->count())->toBe(0);
});

it('links the poi only after the commit, when its type is already saved', function () {
    $seen = null;
    $this->mock(EcTrackService::class)->shouldReceive('updateDataChain')
        ->andReturnUsing(function (EcTrack $track) use (&$seen) {
            $seen = $track->ecPois()->first()?->taxonomyPoiTypes->pluck('identifier')->all();
        });
    $type = TaxonomyPoiType::query()->create(['name' => ['it' => 'Frana'], 'identifier' => 'landslide-'.uniqid()]);
    $key = collect(config('wm-package.legacy_taxonomies'))->firstWhere('relation', 'taxonomyPoiTypes')['key'];

    // Il form scrive il type dopo il salvataggio del POI.
    createPoiFrom($this->track, fields: ["legacy_taxonomy_{$key}" => (string) $type->id])->assertCreated();

    expect($seen)->toBe([$type->identifier]);
});

it('does not link when the shard turns it off', function () {
    config(['wm-package.attach_new_poi_to_source_track' => false]);

    createPoiFrom($this->track)->assertCreated();

    expect($this->track->ecPois()->count())->toBe(0);
});

it('creates the poi without linking a track the user does not manage', function () {
    $foreign = EcTrack::factory()->createQuietly(['app_id' => $this->otherApp->id, 'properties' => []]);
    $before = EcPoi::count();

    createPoiFrom($foreign)->assertCreated();

    expect(EcPoi::count())->toBe($before + 1)
        ->and($foreign->ecPois()->count())->toBe(0);
});
