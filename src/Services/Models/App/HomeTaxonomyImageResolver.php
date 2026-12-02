<?php

namespace Wm\WmPackage\Services\Models\App;

use Spatie\MediaLibrary\HasMedia;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Services\Models\MediaService;

/**
 * Immagine della tassonomia negli elementi dei caroselli della home (oc:9080).
 *
 * In `config_home` un elemento di un box `horizontal_scroll` può avere `image_url` vuoto: nel
 * `config.json` esce con la thumbnail 400×200 dell'immagine della tassonomia scelta. L'URL non si
 * salva in `config_home`, si aggiunge qui quando si scrive il file, così il carosello segue
 * l'immagine attuale e nel form di Nova il field resta vuoto.
 *
 * L'`item_type` del box dice quale tassonomia cercare: `activities` sono le `TaxonomyActivity`,
 * `poi_types` i tipi di POI — che un'immagine non ce l'hanno e restano senza — e qualunque altro
 * valore è l'identifier di una tassonomia di `taxonomy_terms`, i cui elementi sono i suoi termini.
 *
 * Un `image_url` compilato vince. Finché la thumbnail non è stata generata (le conversion sono in
 * coda) l'elemento resta con `""`: l'app mostra la sua foto di ripiego invece di un'immagine rotta,
 * e il `config.json` si riscrive quando la conversion finisce (TaxonomyImageConfigRefresher).
 * Le chiavi del box e degli elementi non cambiano.
 */
class HomeTaxonomyImageResolver
{
    private const BOX_TYPE = 'horizontal_scroll';

    private const ACTIVITY_ITEM_TYPE = 'activities';

    /** I tipi di POI non hanno un'immagine: i loro elementi restano com'erano. */
    private const POI_TYPE_ITEM_TYPE = 'poi_types';

    /**
     * @param  array<mixed>  $home  `config_home` decodificato, con la chiave `HOME`
     * @return array<mixed>
     */
    public function resolve(array $home): array
    {
        $identifiers = self::taxonomyIdentifiers($home);

        if ($identifiers === []) {
            return $home;
        }

        $activities = TaxonomyActivity::query()
            ->whereIn('identifier', $identifiers)
            ->with('media')
            ->get()
            ->keyBy('identifier');

        $terms = TaxonomyTerm::query()
            ->whereIn('identifier', $identifiers)
            ->with('media')
            ->get()
            ->keyBy('identifier');

        foreach ($home['HOME'] as $boxIndex => $box) {
            if (! self::isTaxonomyBox($box)) {
                continue;
            }

            $isActivityBox = ($box['item_type'] ?? null) === self::ACTIVITY_ITEM_TYPE;

            foreach ($box['items'] as $itemIndex => $item) {
                if (! is_array($item) || ! is_string($item['res'] ?? null)) {
                    continue;
                }

                $manual = $item['image_url'] ?? '';
                if (is_string($manual) && trim($manual) !== '') {
                    continue;
                }

                $taxonomy = $isActivityBox
                    ? $activities->get($item['res'])
                    : $terms->get($item['res']);

                $home['HOME'][$boxIndex]['items'][$itemIndex]['image_url'] = $this->thumbnailUrl($taxonomy);
            }
        }

        return $home;
    }

    /**
     * Gli identifier (`res`) delle tassonomie citate nei caroselli, senza doppioni.
     *
     * @param  array<mixed>  $home  `config_home` decodificato, con la chiave `HOME`
     * @return array<int, string>
     */
    public static function taxonomyIdentifiers(array $home): array
    {
        if (! is_array($home['HOME'] ?? null)) {
            return [];
        }

        $identifiers = [];

        foreach ($home['HOME'] as $box) {
            if (! self::isTaxonomyBox($box)) {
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

    private static function isTaxonomyBox(mixed $box): bool
    {
        if (! is_array($box)
            || ($box['box_type'] ?? null) !== self::BOX_TYPE
            || ! is_array($box['items'] ?? null)) {
            return false;
        }

        $itemType = $box['item_type'] ?? null;

        return is_string($itemType)
            && $itemType !== ''
            && $itemType !== self::POI_TYPE_ITEM_TYPE;
    }

    private function thumbnailUrl(?HasMedia $taxonomy): string
    {
        $media = $taxonomy?->getFirstMedia('default');
        if ($media === null) {
            return '';
        }

        $mediaService = MediaService::make();

        return $media->hasGeneratedConversion($mediaService->thumbnailConversionName())
            ? (string) $mediaService->getThumbnailUrl($media)
            : '';
    }
}
