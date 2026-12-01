<?php

namespace Wm\WmPackage\Listeners;

use Spatie\MediaLibrary\Conversions\Events\ConversionHasBeenCompletedEvent;
use Wm\WmPackage\Services\Models\App\ActivityImageConfigRefresher;
use Wm\WmPackage\Services\Models\MediaService;

/**
 * Quando la thumbnail 400×200 dell'immagine di un'attività è pronta, riscrive il `config.json`
 * delle app che la mostrano nei caroselli della home (oc:9080). Si aspetta la conversion invece
 * di un ritardo fisso: le conversion stanno in coda con quelle dell'import, e un URL pubblicato
 * prima del file farebbe vedere un'immagine rotta nell'app.
 */
class RefreshAppConfigOnActivityThumbnail
{
    public function handle(ConversionHasBeenCompletedEvent $event): void
    {
        $thumbnail = MediaService::make()->getMediaConversionNameByWidthAndHeight(400, 200);

        if ($event->conversion->getName() !== $thumbnail) {
            return;
        }

        (new ActivityImageConfigRefresher)->refresh($event->media);
    }
}
