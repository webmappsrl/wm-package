<?php

namespace Wm\WmPackage\Services\Report;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Wm\WmPackage\Models\TaxonomyTerm;

/**
 * La chiave `filter` di un campo `reportable` (oc:9129): limita i contenuti sceglibili a quelli
 * che hanno almeno uno dei `terms` di una tassonomia.
 *
 *     {"filter": {"taxonomy": "route-type", "terms": ["route-type-trail"]}}
 *     {"filter": {"taxonomy": "activities", "terms": ["hiking", "trekking"]}}
 *
 * `taxonomy` si risolve così:
 * - una `key` di `config('wm-package.legacy_taxonomies')` (oggi `activities`, `poi_types`): la
 *   tabella del suo `model` e la relazione dichiarata nella sua `relation`;
 * - altrimenti una famiglia di `taxonomy_terms` (riga radice con quell'`identifier`): la relazione
 *   `taxonomyTerms()`, e i `terms` sono i figli diretti della famiglia, perché la gerarchia è a due
 *   livelli (`TaxonomyTerm`).
 *
 * A differenza di `depends_on` non c'è una chiave `legacy`: il nome della tassonomia basta, e un
 * nome che vale per entrambe le parti è rifiutato come ambiguo.
 */
class ReportableFilter
{
    /**
     * Risolve la tassonomia del filtro per la classe del contenuto.
     *
     * @param  class-string<Model>  $class
     * @return array{relation: string, query: Builder}|string la relazione e la query dei termini della
     *                                                        tassonomia, oppure il motivo del rifiuto:
     *                                                        `unknown`, `ambiguous`, `relation`
     */
    public static function resolve(string $class, string $taxonomy): array|string
    {
        $legacy = collect((array) config('wm-package.legacy_taxonomies', []))
            ->first(fn ($entry) => is_array($entry) && ($entry['key'] ?? null) === $taxonomy);
        $family = TaxonomyTerm::query()->taxonomies()->where('identifier', $taxonomy)->first();

        if ($legacy !== null && $family !== null) {
            return 'ambiguous';
        }

        if ($legacy !== null) {
            $relation = $legacy['relation'] ?? null;
            $model = $legacy['model'] ?? null;

            if (! is_string($relation) || ! is_string($model) || ! is_subclass_of($model, Model::class)) {
                return 'unknown';
            }

            // `models` dice a quali contenuti si applica la tassonomia storica, come nei campi Nova:
            // la relazione sta nel trait comune, quindi anche una EcTrack risponde a taxonomyPoiTypes().
            $models = (array) ($legacy['models'] ?? []);
            if (! method_exists($class, $relation) || ($models !== [] && ! in_array(class_basename($class), $models, true))) {
                return 'relation';
            }

            return ['relation' => $relation, 'query' => $model::query()];
        }

        if ($family !== null) {
            if (! method_exists($class, 'taxonomyTerms')) {
                return 'relation';
            }

            return [
                'relation' => 'taxonomyTerms',
                'query' => TaxonomyTerm::query()->where('taxonomy_terms.parent_id', $family->id),
            ];
        }

        return 'unknown';
    }

    /**
     * Gli identifier di `$terms` che non sono termini della tassonomia risolta.
     *
     * @param  array{relation: string, query: Builder}  $resolved
     * @param  list<string>  $terms
     * @return list<string>
     */
    public static function missingTerms(array $resolved, array $terms): array
    {
        $table = $resolved['query']->getModel()->getTable();
        $found = (clone $resolved['query'])->whereIn("$table.identifier", $terms)->pluck("$table.identifier")->all();

        return array_values(array_diff(array_unique($terms), $found));
    }

    /**
     * Se il contenuto `$id` ha almeno uno dei `$terms` della tassonomia risolta (OR).
     *
     * @param  class-string<Model>  $class
     * @param  array{relation: string, query: Builder}  $resolved
     * @param  list<string>  $terms
     */
    public static function matches(string $class, int $id, array $resolved, array $terms): bool
    {
        $ids = (clone $resolved['query'])
            ->whereIn($resolved['query']->getModel()->getTable().'.identifier', $terms)
            ->pluck($resolved['query']->getModel()->getQualifiedKeyName())
            ->all();

        if ($ids === []) {
            return false;
        }

        return $class::query()
            ->whereKey($id)
            ->whereHas($resolved['relation'], fn (Builder $query) => $query->whereIn($query->getModel()->getQualifiedKeyName(), $ids))
            ->exists();
    }
}
