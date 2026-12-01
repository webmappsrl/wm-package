<?php

namespace Wm\WmPackage\Observers;

use Wm\WmPackage\Models\Media;
use Wm\WmPackage\Services\Models\App\ActivityImageConfigRefresher;

/**
 * Quando l'immagine di un'attività viene tolta (anche perché una nuova la sostituisce), riscrive
 * subito il `config.json` delle app che la mostrano nei caroselli della home (oc:9080). L'arrivo
 * di un'immagine nuova lo gestisce RefreshAppConfigOnActivityThumbnail, a thumbnail pronta.
 */
class TaxonomyActivityMediaObserver
{
    public function deleted(Media $media): void
    {
        (new ActivityImageConfigRefresher)->refresh($media);
    }
}
