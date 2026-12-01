<?php

namespace Wm\WmPackage\Services\Models\App;

use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Services\Models\MediaService;

/**
 * Immagine dell'attività negli elementi dei caroselli delle attività della home (oc:9080).
 *
 * In `config_home` un elemento di un box `horizontal_scroll` con `item_type: "activities"` può avere
 * `image_url` vuoto: nel `config.json` esce con la thumbnail 400×200 dell'immagine della sua
 * attività. L'URL non si salva in `config_home`, si aggiunge qui quando si scrive il file, così il
 * carosello segue l'immagine attuale dell'attività e nel form di Nova il field resta vuoto.
 *
 * Un `image_url` compilato vince. Finché la thumbnail non è stata generata (le conversion sono in
 * coda) l'elemento resta con `""`: l'app mostra la sua foto di ripiego invece di un'immagine rotta,
 * e il `config.json` si riscrive quando la conversion finisce (ActivityImageConfigRefresher).
 * Le chiavi del box e degli elementi non cambiano.
 */
class HomeActivityImageResolver
{
    private const BOX_TYPE = 'horizontal_scroll';

    private const ITEM_TYPE = 'activities';

    /**
     * @param  array<mixed>  $home  `config_home` decodificato, con la chiave `HOME`
     * @return array<mixed>
     */
    public function resolve(array $home): array
    {
        $identifiers = self::activityIdentifiers($home);

        if ($identifiers === []) {
            return $home;
        }

        $activities = TaxonomyActivity::query()
            ->whereIn('identifier', $identifiers)
            ->with('media')
            ->get()
            ->keyBy('identifier');

        foreach ($home['HOME'] as $boxIndex => $box) {
            if (! self::isActivitiesBox($box)) {
                continue;
            }

            foreach ($box['items'] as $itemIndex => $item) {
                if (! is_array($item) || ! is_string($item['res'] ?? null)) {
                    continue;
                }

                $manual = $item['image_url'] ?? '';
                if (is_string($manual) && trim($manual) !== '') {
                    continue;
                }

                $home['HOME'][$boxIndex]['items'][$itemIndex]['image_url'] = $this->thumbnailUrl($activities->get($item['res']));
            }
        }

        return $home;
    }

    /**
     * Gli identifier (`res`) delle attività citate nei caroselli delle attività, senza doppioni.
     *
     * @param  array<mixed>  $home  `config_home` decodificato, con la chiave `HOME`
     * @return array<int, string>
     */
    public static function activityIdentifiers(array $home): array
    {
        if (! is_array($home['HOME'] ?? null)) {
            return [];
        }

        $identifiers = [];

        foreach ($home['HOME'] as $box) {
            if (! self::isActivitiesBox($box)) {
                continue;
            }

            foreach ($box['items'] as $item) {
                if (is_array($item) && is_string($item['res'] ?? null) && $item['res'] !== '') {
                    $identifiers[] = $item['res'];
                }
            }
        }

        return array_values(array_unique($identifiers));
    }

    private static function isActivitiesBox(mixed $box): bool
    {
        return is_array($box)
            && ($box['box_type'] ?? null) === self::BOX_TYPE
            && ($box['item_type'] ?? null) === self::ITEM_TYPE
            && is_array($box['items'] ?? null);
    }

    private function thumbnailUrl(?TaxonomyActivity $activity): string
    {
        $media = $activity?->getFirstMedia('default');
        if ($media === null) {
            return '';
        }

        $mediaService = MediaService::make();
        $conversion = $mediaService->getMediaConversionNameByWidthAndHeight(400, 200);

        return $media->hasGeneratedConversion($conversion) ? (string) $mediaService->getThumbnailUrl($media) : '';
    }
}
