<?php

namespace Wm\WmPackage\Services\Models\App;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Wm\WmPackage\Jobs\UpdateAppConfigJob;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Models\TaxonomyTerm;

/**
 * Riscrive il `config.json` delle app che mostrano una tassonomia in un carosello della home
 * quando la sua immagine cambia (oc:9080): a thumbnail 400×200 generata, o a immagine tolta.
 *
 * Vale per le `TaxonomyActivity` e per le tassonomie e i termini di `taxonomy_terms`.
 * Gira su ogni media del package (import, UGC, layer): il controllo sul tipo si fa sulla stringa
 * `model_type`, senza query, e solo per un media di una tassonomia si leggono le app.
 */
class TaxonomyImageConfigRefresher
{
    /** @var array<int, class-string> */
    private const TAXONOMY_CLASSES = [TaxonomyActivity::class, TaxonomyTerm::class];

    public static function isTaxonomyMedia(Media $media): bool
    {
        $type = (string) $media->model_type;
        $class = Relation::getMorphedModel($type) ?? $type;

        foreach (self::TAXONOMY_CLASSES as $taxonomyClass) {
            if (is_a($class, $taxonomyClass, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le App che citano quell'identifier in un carosello della home, una volta sola.
     * `config_home` si decodifica in PHP: un valore non JSON si salta, senza cast SQL che
     * potrebbero far fallire la transazione in corso.
     *
     * @return array<int, int>
     */
    public function appIdsUsingTaxonomy(string $identifier): array
    {
        $ids = [];

        $rows = DB::table((new App)->getTable())
            ->whereNotNull('config_home')
            ->orderBy('id')
            ->get(['id', 'config_home']);

        foreach ($rows as $row) {
            $home = is_string($row->config_home) ? json_decode($row->config_home, true) : null;
            if (! is_array($home)) {
                continue;
            }

            if (in_array($identifier, HomeTaxonomyImageResolver::taxonomyIdentifiers($home), true)) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    public function refresh(Media $media): void
    {
        if (! self::isTaxonomyMedia($media)) {
            return;
        }

        try {
            $identifier = $this->taxonomyIdentifier($media);
            if ($identifier === null) {
                return;
            }

            foreach ($this->appIdsUsingTaxonomy($identifier) as $appId) {
                // afterCommit: la cancellazione da Nova gira in una transazione, e il job non deve
                // leggere il media ancora presente.
                UpdateAppConfigJob::dispatch($appId)->onQueue('default')->afterCommit();
            }
        } catch (\Throwable $e) {
            Log::error('Error dispatching UpdateAppConfigJob for a taxonomy image', [
                'media_id' => $media->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * L'identifier della tassonomia a cui il media appartiene, o null se non si risolve: un media
     * rimasto senza il suo modello non deve far fallire nulla.
     */
    private function taxonomyIdentifier(Media $media): ?string
    {
        $type = (string) $media->model_type;
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! class_exists($class)) {
            return null;
        }

        $taxonomy = $class::query()->find($media->model_id);
        $identifier = $taxonomy?->identifier;

        return is_string($identifier) && $identifier !== '' ? $identifier : null;
    }
}
