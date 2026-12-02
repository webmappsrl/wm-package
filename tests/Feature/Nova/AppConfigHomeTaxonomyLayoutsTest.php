<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Panel;
use Tests\TestCase;
use Whitecube\NovaFlexibleContent\Flexible;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Nova\App as AppResource;
use Wm\WmPackage\Nova\Flexible\ConfigHome\HorizontalScrollItemRepeatable;
use Wm\WmPackage\Services\Models\MediaService;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    Bus::fake();
    App::factory()->createQuietly();
});

function taxonomyLayoutsConfigHomeField(App $model): Flexible
{
    $request = NovaRequest::create('/');
    foreach ((new AppResource($model))->fields($request) as $item) {
        $fields = $item instanceof Panel ? collect($item->data) : collect([$item]);
        $found = $fields->first(fn ($f) => $f instanceof Flexible && $f->attribute === 'config_home');
        if ($found) {
            return $found;
        }
    }

    throw new RuntimeException('config_home field not found on App resource');
}

/** @return array<int, string> */
function taxonomyLayoutNames(Flexible $field): array
{
    return collect($field->meta['layouts'] ?? [])
        ->map(fn ($layout) => is_array($layout) ? ($layout['name'] ?? null) : $layout->name())
        ->filter()
        ->values()
        ->all();
}

it('offers one horizontal scroll layout for each taxonomy enabled on the app', function () {
    $app = App::factory()->createQuietly();
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $taxonomy->apps()->attach($app->id);

    $names = taxonomyLayoutNames(taxonomyLayoutsConfigHomeField($app));

    expect($names)->toContain('horizontal_scroll_'.$taxonomy->identifier)
        ->and($names)->toContain('horizontal_scroll_activities')
        ->and($names)->toContain('horizontal_scroll_poi_types');
});

it('does not offer a layout for a taxonomy that is not enabled on the app', function () {
    $app = App::factory()->createQuietly();
    $other = TaxonomyTerm::create([
        'identifier' => 'route-type-'.uniqid(),
        'name' => ['it' => 'Tipologia percorso'],
    ]);

    $names = taxonomyLayoutNames(taxonomyLayoutsConfigHomeField($app));

    expect($names)->not->toContain('horizontal_scroll_'.$other->identifier);
});

it('does not offer a layout for a term: only taxonomies get a carousel', function () {
    $app = App::factory()->createQuietly();
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $taxonomy->apps()->attach($app->id);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-mtb-'.$suffix,
        'name' => ['it' => 'Circuiti di Mountain Bike'],
        'parent_id' => $taxonomy->id,
    ]);
    $term->apps()->attach($app->id);

    $names = taxonomyLayoutNames(taxonomyLayoutsConfigHomeField($app));

    expect($names)->not->toContain('horizontal_scroll_'.$term->identifier);
});

it('builds the config home field on a new App, where there is no id yet', function () {
    $field = taxonomyLayoutsConfigHomeField(new App);

    $names = taxonomyLayoutNames($field);

    expect($names)->toContain('horizontal_scroll_activities')
        ->and($names)->toContain('title');
});

it('resolves a stored taxonomy box back to the layout of its taxonomy', function () {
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
    $app = App::factory()->createQuietly([
        'config_home' => json_encode([
            'HOME' => [
                [
                    'box_type' => 'horizontal_scroll',
                    'item_type' => $taxonomy->identifier,
                    'title' => ['it' => 'Catalogo'],
                    'items' => [
                        ['title' => ['it' => 'Geo-Minerarie'], 'res' => $term->identifier, 'image_url' => ''],
                    ],
                ],
            ],
        ]),
    ]);
    $taxonomy->apps()->attach($app->id);

    $field = taxonomyLayoutsConfigHomeField($app);
    $field->resolve($app);

    $group = collect($field->value)->first();

    $name = is_array($group) ? ($group['layout'] ?? null) : $group->name();

    expect($group)->not->toBeNull()
        ->and($name)->toBe('horizontal_scroll_'.$taxonomy->identifier);
});

it('marks in the item select the taxonomies that have no image', function () {
    $app = App::factory()->createQuietly();
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $taxonomy->apps()->attach($app->id);
    $withImage = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-mtb-'.$suffix,
        'name' => ['it' => 'Circuiti di Mountain Bike'],
        'parent_id' => $taxonomy->id,
    ]);
    $withoutImage = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-spiritual-'.$suffix,
        'name' => ['it' => 'Itinerari dello Spirito'],
        'parent_id' => $taxonomy->id,
    ]);
    $withImage->addMedia(UploadedFile::fake()->image('mtb.jpg', 800, 600))->toMediaCollection('default');

    $options = (new AppResource($app))->horizontalScrollTaxonomyTermOptions($taxonomy->fresh());

    expect($options[$withoutImage->identifier])->toContain(__('no image'))
        ->and($options[$withImage->identifier])->not->toContain(__('no image'));
});

it('renders a read-only preview with the thumbnail that will reach config.json', function () {
    $app = App::factory()->createQuietly();
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $taxonomy->apps()->attach($app->id);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-mtb-'.$suffix,
        'name' => ['it' => 'Circuiti di Mountain Bike'],
        'parent_id' => $taxonomy->id,
    ]);
    $media = $term->addMedia(UploadedFile::fake()->image('mtb.jpg', 800, 600))->toMediaCollection('default');
    $media->markAsConversionGenerated(MediaService::make()->thumbnailConversionName());
    $media->save();

    $html = (new AppResource($app))->horizontalScrollPreviewHtml(
        $taxonomy->identifier,
        [['res' => $term->identifier, 'image_url' => '']]
    );

    expect($html)->toContain((string) MediaService::make()->getThumbnailUrl($media->fresh()));
});

it('escapes a hand written image_url in the preview', function () {
    $app = App::factory()->createQuietly();
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-mtb-'.$suffix,
        'name' => ['it' => 'Circuiti di Mountain Bike'],
        'parent_id' => $taxonomy->id,
    ]);

    $html = (new AppResource($app))->horizontalScrollPreviewHtml(
        $taxonomy->identifier,
        [['res' => $term->identifier, 'image_url' => '"><script>alert(1)</script>']]
    );

    expect($html)->not->toContain('<script>')
        ->and($html)->toContain('&lt;script&gt;');
});

it('shows a placeholder in the preview when the taxonomy has no image', function () {
    $app = App::factory()->createQuietly();
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-spiritual-'.$suffix,
        'name' => ['it' => 'Itinerari dello Spirito'],
        'parent_id' => $taxonomy->id,
    ]);

    $html = (new AppResource($app))->horizontalScrollPreviewHtml(
        $taxonomy->identifier,
        [['res' => $term->identifier, 'image_url' => '']]
    );

    expect($html)->toContain(__('no image'))
        ->and($html)->not->toContain('<img');
});

it('stores the items of a taxonomy carousel instead of emptying them on save', function () {
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario', 'en' => 'Tipologia itinerario'],
    ]);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-mtb-'.$suffix,
        'name' => ['it' => 'Circuiti MTB', 'en' => 'Circuiti MTB'],
        'parent_id' => $taxonomy->id,
    ]);
    $app = App::factory()->createQuietly(['config_home' => null]);
    $taxonomy->apps()->attach($app->id);

    $groups = [[
        'layout' => 'horizontal_scroll_'.$taxonomy->identifier,
        'key' => 'new-group-1',
        'attributes' => [
            'translations_title_it' => 'Catalogo',
            'items' => [[
                'type' => HorizontalScrollItemRepeatable::key(),
                'fields' => ['res' => $term->identifier, 'image_url' => ''],
            ]],
        ],
    ]];

    $field = taxonomyLayoutsConfigHomeField($app);
    $symfonyRequest = HttpRequest::create("/nova-api/apps/{$app->id}", 'PUT', ['config_home' => $groups]);
    $request = NovaRequest::createFrom($symfonyRequest, new NovaRequest);

    $callback = $field->fill($request, $app);
    if (is_callable($callback)) {
        $callback();
    }
    $app->saveQuietly();

    $home = json_decode($app->fresh()->getRawOriginal('config_home'), true);
    $box = collect($home['HOME'] ?? [])->first(fn ($b) => ($b['item_type'] ?? null) === $taxonomy->identifier);

    expect($box)->not->toBeNull()
        ->and($box['items'] ?? [])->toHaveCount(1)
        ->and($box['items'][0]['res'])->toBe($term->identifier);
});

it('keeps the layout of a taxonomy that is no longer enabled but is still used in config_home', function () {
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-mtb-'.$suffix,
        'name' => ['it' => 'Circuiti MTB'],
        'parent_id' => $taxonomy->id,
    ]);
    // L'App usa il carosello ma la tassonomia non è accesa su di lei.
    $app = App::factory()->createQuietly([
        'config_home' => json_encode(['HOME' => [[
            'box_type' => 'horizontal_scroll',
            'item_type' => $taxonomy->identifier,
            'items' => [['res' => $term->identifier, 'image_url' => '']],
        ]]]),
    ]);

    $names = taxonomyLayoutNames(taxonomyLayoutsConfigHomeField($app));

    expect($names)->toContain('horizontal_scroll_'.$taxonomy->identifier);
});

it('never generates a layout for a taxonomy named like the native activities carousel', function () {
    // `poi_types` non è un caso possibile: l'identifier di una tassonomia deve essere kebab-case
    // e l'underscore viene rifiutato dal modello. Resta `activities`.
    $app = App::factory()->createQuietly();
    $taxonomy = TaxonomyTerm::create(['identifier' => 'activities', 'name' => ['it' => 'Collisione']]);
    $taxonomy->apps()->attach($app->id);

    $names = taxonomyLayoutNames(taxonomyLayoutsConfigHomeField($app->fresh()));

    expect(collect($names)->filter(fn ($n) => $n === 'horizontal_scroll_activities'))->toHaveCount(1);
});

it('renders the preview when the group arrives as an array, as on the detail view', function () {
    $app = App::factory()->createQuietly();
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-mtb-'.$suffix,
        'name' => ['it' => 'Circuiti MTB'],
        'parent_id' => $taxonomy->id,
    ]);
    $media = $term->addMedia(UploadedFile::fake()->image('mtb.jpg', 800, 600))->toMediaCollection('default');
    $media->markAsConversionGenerated(MediaService::make()->thumbnailConversionName());
    $media->save();

    $field = collect((new AppResource($app))->horizontal_scroll_taxonomy_layout($taxonomy))
        ->first(fn ($f) => $f->attribute === 'items_preview');

    // Il gruppo come lo passa la detail view: un array, non un oggetto.
    $field->resolve(['items' => [['res' => $term->identifier, 'image_url' => '']]]);

    expect($field->value)->toContain((string) MediaService::make()->getThumbnailUrl($media->fresh()));
});

it('renders the preview when items arrive as Repeater blocks, as Nova passes them', function () {
    $app = App::factory()->createQuietly();
    $activity = TaxonomyActivity::create([
        'identifier' => 'horse-'.uniqid(),
        'name' => ['it' => 'Equitazione'],
    ]);
    $media = $activity->addMedia(UploadedFile::fake()->image('horse.jpg', 800, 600))->toMediaCollection('default');
    $media->markAsConversionGenerated(MediaService::make()->thumbnailConversionName());
    $media->save();

    $html = (new AppResource($app))->horizontalScrollPreviewHtml('activities', [[
        'type' => HorizontalScrollItemRepeatable::key(),
        'fields' => ['res' => $activity->identifier, 'image_url' => ''],
    ]]);

    expect($html)->toContain((string) MediaService::make()->getThumbnailUrl($media->fresh()))
        ->and($html)->not->toContain(__('no image'));
});

// L'icona non si può verificare qui: IconSvgService legge il file delle icone dal disco `wmfe`,
// che il `Storage::fake()` del beforeEach azzera. Il ramo con l'icona è stato provato sui dati
// reali dello shard (`txn-horse-riding`, 2154 caratteri di SVG).
it('shows the translated name of the taxonomy in the preview, not its identifier', function () {
    $app = App::factory()->createQuietly();
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-horse-'.$suffix,
        'name' => ['it' => 'Vie a cavallo', 'en' => 'Horse routes'],
        'parent_id' => $taxonomy->id,
        // Nome preso dal file di icone del progetto, lo stesso che usa `horse-difficulty`.
        'icon' => 'txn-horse-riding',
    ]);

    $html = (new AppResource($app))->horizontalScrollPreviewHtml(
        $taxonomy->identifier,
        [['res' => $term->identifier, 'image_url' => '']]
    );

    expect($html)->toContain('Vie a cavallo')
        ->and($html)->not->toContain($term->identifier);
});

it('omits the icon when the taxonomy has none', function () {
    $app = App::factory()->createQuietly();
    $suffix = uniqid();
    $taxonomy = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-'.$suffix,
        'name' => ['it' => 'Tipologia itinerario'],
    ]);
    $term = TaxonomyTerm::create([
        'identifier' => 'itinerary-type-mtb-'.$suffix,
        'name' => ['it' => 'Circuiti MTB'],
        'parent_id' => $taxonomy->id,
    ]);

    $html = (new AppResource($app))->horizontalScrollPreviewHtml(
        $taxonomy->identifier,
        [['res' => $term->identifier, 'image_url' => '']]
    );

    expect($html)->toContain('Circuiti MTB')
        ->and($html)->not->toContain('<svg');
});
