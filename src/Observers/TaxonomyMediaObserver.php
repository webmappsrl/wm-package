<?php

namespace Wm\WmPackage\Observers;

use Wm\WmPackage\Models\Media;
use Wm\WmPackage\Services\Models\App\TaxonomyImageConfigRefresher;

/**
 * Quando l'immagine di una tassonomia viene tolta (anche perché una nuova la sostituisce),
 * riscrive subito il `config.json` delle app che la mostrano nei caroselli della home (oc:9080).
 * L'arrivo di un'immagine nuova lo gestisce RefreshAppConfigOnTaxonomyThumbnail, a thumbnail
 * pronta.
 */
class TaxonomyMediaObserver
{
    public function deleted(Media $media): void
    {
        (new TaxonomyImageConfigRefresher)->refresh($media);
    }
}
