<?php

namespace Wm\WmPackage\Services\Models\App;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Wm\WmPackage\Jobs\UpdateAppConfigJob;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\TaxonomyActivity;

/**
 * Riscrive il `config.json` delle app che mostrano un'attività in un carosello della home quando
 * l'immagine di quell'attività cambia (oc:9080): a thumbnail 400×200 generata, o a immagine tolta.
 *
 * Gira su ogni media del package (import, UGC, layer): il controllo sul tipo si fa sulla stringa
 * `model_type`, senza query, e solo per un media di un'attività si leggono le app.
 */
class ActivityImageConfigRefresher
{
    public static function isActivityMedia(Media $media): bool
    {
        $type = (string) $media->model_type;
        $class = Relation::getMorphedModel($type) ?? $type;

        return is_a($class, TaxonomyActivity::class, true);
    }

    /**
     * Le App che hanno l'attività in un carosello `horizontal_scroll_activities`, una volta sola.
     * `config_home` si decodifica in PHP: un valore non JSON si salta, senza cast SQL che
     * potrebbero far fallire la transazione in corso.
     *
     * @return array<int, int>
     */
    public function appIdsUsingActivity(string $identifier): array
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

            if (in_array($identifier, HomeActivityImageResolver::activityIdentifiers($home), true)) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    public function refresh(Media $media): void
    {
        if (! self::isActivityMedia($media)) {
            return;
        }

        try {
            $activity = TaxonomyActivity::query()->find($media->model_id);
            $identifier = $activity?->identifier;
            if (! is_string($identifier) || $identifier === '') {
                return;
            }

            foreach ($this->appIdsUsingActivity($identifier) as $appId) {
                // afterCommit: la cancellazione da Nova gira in una transazione, e il job non deve
                // leggere il media ancora presente.
                UpdateAppConfigJob::dispatch($appId)->onQueue('default')->afterCommit();
            }
        } catch (\Throwable $e) {
            Log::error('Error dispatching UpdateAppConfigJob for an activity image', [
                'media_id' => $media->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
