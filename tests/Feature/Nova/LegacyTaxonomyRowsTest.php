<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Nova\Http\Requests\NovaRequest;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Models\TaxonomyWhere;
use Wm\WmPackage\Nova\Concerns\BuildsTaxonomyFields;

uses(DatabaseTransactions::class);

/**
 * Le opzioni delle tassonomie storiche si leggono solo nelle colonne che servono, e una volta
 * sola per richiesta: Nova costruisce i campi di una Resource una volta per ogni voce di un
 * elenco di relazione, e con `select *` sulle Zone (7.930 righe, 104 MB di cui 93 di geometry)
 * il menu di attach impiegava due minuti (oc:8974).
 */
function taxonomyFieldsHost(array $taxonomies): object
{
    return new class($taxonomies)
    {
        use BuildsTaxonomyFields;

        public $resource;

        public function __construct(private array $taxonomies)
        {
            $this->resource = new EcTrack;
        }

        protected function legacyTaxonomies(): array
        {
            return $this->taxonomies;
        }

        public function build(string $default = 'General'): array
        {
            return $this->makeLegacyTaxonomyFieldsByTab($default);
        }
    };
}

it('non legge la colonna geometry delle Zone', function () {
    TaxonomyWhere::query()->forceCreate(['name' => ['it' => 'Zona di prova'], 'identifier' => 'oc8974-zona']);

    $queries = [];
    DB::listen(function ($q) use (&$queries) {
        // La query delle opzioni, non quella con cui Schema::hasColumn guarda le colonne.
        if (str_contains($q->sql, 'from "taxonomy_wheres"') && str_starts_with($q->sql, 'select')) {
            $queries[] = $q->sql;
        }
    });

    taxonomyFieldsHost([[
        'key' => 'wheres', 'relation' => 'taxonomyWheres', 'model' => TaxonomyWhere::class,
        'label' => 'Zones', 'tab' => 'General', 'hidden' => [],
    ]])->build();

    expect($queries)->not->toBeEmpty();
    expect($queries[0])->not->toContain('geometry');
    expect($queries[0])->toContain('"id"')->toContain('"name"')->toContain('"identifier"');
});

it('legge le righe una volta sola per quante costruzioni dei campi', function () {
    TaxonomyWhere::query()->forceCreate(['name' => ['it' => 'Zona di prova'], 'identifier' => 'oc8974-zona-2']);

    $letture = 0;
    DB::listen(function ($q) use (&$letture) {
        if (str_contains($q->sql, 'from "taxonomy_wheres"') && str_starts_with($q->sql, 'select')) {
            $letture++;
        }
    });

    $taxonomies = [[
        'key' => 'wheres', 'relation' => 'taxonomyWheres', 'model' => TaxonomyWhere::class,
        'label' => 'Zones', 'tab' => 'General', 'hidden' => [],
    ]];

    foreach (range(1, 5) as $i) {
        taxonomyFieldsHost($taxonomies)->build();
    }

    expect($letture)->toBe(1);
});

it('legge la colonna icon dove esiste, e il nome tradotto', function () {
    $activity = TaxonomyActivity::query()->forceCreate([
        'name' => ['it' => 'Attività di prova'],
        'identifier' => 'oc8974-attivita',
        'icon' => 'hiking',
    ]);

    $queries = [];
    DB::listen(function ($q) use (&$queries) {
        if (str_contains($q->sql, 'from "taxonomy_activities"') && str_starts_with($q->sql, 'select')) {
            $queries[] = $q->sql;
        }
    });

    $fields = taxonomyFieldsHost([[
        'key' => 'activities', 'relation' => 'taxonomyActivities', 'model' => TaxonomyActivity::class,
        'label' => 'Activities', 'tab' => 'Activities', 'hidden' => [],
    ]])->build();

    // Su taxonomy_activities la colonna icon esiste e va letta: senza, le icone sparirebbero.
    expect($queries)->not->toBeEmpty();
    expect($queries[0])->toContain('"icon"');

    $choice = collect($fields['Activities'] ?? [])->last();
    $option = collect($choice->meta()['options'] ?? [])->firstWhere('value', (string) $activity->id);

    expect($option)->not->toBeNull();
    expect($option['label'])->toBe('Attività di prova');
});

/**
 * Le righe dichiarate `hidden` sono quelle che uno shard non vuole offrire in una tassonomia
 * storica. Due garanzie vanno tenute insieme: non compaiono fra le opzioni, e salvando il campo
 * non si perdono le relazioni verso di loro, che l'utente non ha mai visto.
 */
function hiddenActivitiesDefinition(array $hidden): array
{
    return [[
        'key' => 'activities', 'relation' => 'taxonomyActivities', 'model' => TaxonomyActivity::class,
        'label' => 'Activities', 'tab' => 'Activities', 'hidden' => $hidden,
    ]];
}

it('non offre fra le opzioni le righe dichiarate hidden', function () {
    TaxonomyActivity::query()->forceCreate(['name' => ['it' => 'Visibile'], 'identifier' => 'hidden-test-visible']);
    TaxonomyActivity::query()->forceCreate(['name' => ['it' => 'Nascosta'], 'identifier' => 'hidden-test-hidden']);

    $fields = taxonomyFieldsHost(hiddenActivitiesDefinition(['hidden-test-hidden']))->build();
    $labels = collect(collect($fields['Activities'])->last()->meta()['options'])->pluck('label')->all();

    expect($labels)->toContain('Visibile')
        ->and($labels)->not->toContain('Nascosta');
});

it('salvando non stacca una riga hidden, ma stacca una offerta e deselezionata', function () {
    Storage::fake('wmfe');

    $visible = TaxonomyActivity::query()->forceCreate(['name' => ['it' => 'Visibile'], 'identifier' => 'hidden-test-visible']);
    $hidden = TaxonomyActivity::query()->forceCreate(['name' => ['it' => 'Nascosta'], 'identifier' => 'hidden-test-hidden']);
    $kept = TaxonomyActivity::query()->forceCreate(['name' => ['it' => 'Tenuta'], 'identifier' => 'hidden-test-kept']);

    $track = EcTrack::factory()->createQuietly();
    $track->taxonomyActivities()->attach([$visible->id, $hidden->id, $kept->id]);

    $fields = taxonomyFieldsHost(hiddenActivitiesDefinition(['hidden-test-hidden']))->build();
    $field = collect($fields['Activities'])->last();

    // L'utente lascia selezionata solo «Tenuta»: «Visibile» è deselezionata, «Nascosta» non gli
    // è mai stata mostrata.
    ($field->fill(
        NovaRequest::create('/nova-api/ec-tracks/'.$track->id, 'PUT', [
            'legacy_taxonomy_activities' => (string) $kept->id,
        ]),
        $track
    ))();

    // La controprova sta nella riga offerta e deselezionata: senza, il test passerebbe anche se
    // il campo non staccasse mai nulla.
    expect($track->fresh()->taxonomyActivities->pluck('id')->sort()->values()->all())
        ->toBe(collect([$hidden->id, $kept->id])->sort()->values()->all());
});
