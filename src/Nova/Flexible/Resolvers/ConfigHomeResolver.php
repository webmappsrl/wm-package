<?php

namespace Wm\WmPackage\Nova\Flexible\Resolvers;

use Illuminate\Support\Collection;
use Whitecube\NovaFlexibleContent\Layouts\Layout;
use Whitecube\NovaFlexibleContent\Value\ResolverInterface;
use Wm\WmPackage\Models\EcPoi as EcPoiModel;
use Wm\WmPackage\Models\EcTrack as EcTrackModel;
use Wm\WmPackage\Models\Layer;
use Wm\WmPackage\Models\TaxonomyActivity as TaxonomyActivityModel;
use Wm\WmPackage\Models\TaxonomyPoiType as TaxonomyPoiTypeModel;
use Wm\WmPackage\Models\TaxonomyTerm as TaxonomyTermModel;
use Wm\WmPackage\Nova\Flexible\ConfigHome\HorizontalScrollItemRepeatable;
use Wm\WmPackage\Nova\Flexible\ConfigHome\HorizontalScrollPoiTrackItemRepeatable;
use Wm\WmPackage\Nova\Traits\HasFlexibleTranslatableFields;

class ConfigHomeResolver implements ResolverInterface
{
    /** Prefisso della chiave dei layout generati per le tassonomie di `taxonomy_terms` (oc:9080). */
    private const TAXONOMY_LAYOUT_PREFIX = 'horizontal_scroll_';

    use HasFlexibleTranslatableFields;

    public function get($resource, $attribute, $layouts): Collection
    {
        $value = is_object($resource) && method_exists($resource, 'getRawOriginal')
            ? $resource->getRawOriginal($attribute)
            : null;

        if (($value === null || $value === '') && is_object($resource)) {
            $value = $resource->{$attribute} ?? null;
        }

        if ($value === null || $value === '') {
            return collect();
        }

        $data = $this->decodePayload($value);

        if (empty($data['HOME'])) {
            return collect();
        }

        $result = collect();

        foreach ($data['HOME'] as $item) {
            $item = $this->normalizeRow($item);

            if (! isset($item['box_type'])) {
                continue;
            }

            $layoutName = $this->resolveLayoutName($item);
            $layout = $layouts->find($layoutName);

            if (! $layout) {
                continue;
            }

            $attributes = $this->getAttributesForItem($item);
            $result->push($layout->duplicateAndHydrate(uniqid('', true), $attributes));
        }

        return $result;
    }

    public function set($resource, $attribute, $groups)
    {
        if ($groups->isEmpty()) {
            $resource->{$attribute} = json_encode(['HOME' => []]);

            return $resource;
        }

        $homeData = [];

        foreach ($groups as $groupIndex => $layout) {
            $homeData[] = $this->buildElement($resource, $attribute, $layout, $groupIndex);
        }

        $resource->{$attribute} = json_encode(['HOME' => $homeData]);

        return $resource;
    }

    // -------------------------------------------------------------------------
    // GET helpers
    // -------------------------------------------------------------------------

    private function resolveLayoutName(array $item): string
    {
        if (($item['box_type'] ?? null) === 'horizontal_scroll') {
            $itemType = $item['item_type'] ?? null;

            return match ($itemType) {
                'activities' => 'horizontal_scroll_activities',
                'poi_types' => 'horizontal_scroll_poi_types',
                // Ogni altro `item_type` è l'identifier di una tassonomia di `taxonomy_terms`, e
                // il suo layout porta lo stesso identifier nella chiave (oc:9080).
                default => is_string($itemType) && $itemType !== ''
                    ? self::TAXONOMY_LAYOUT_PREFIX.$itemType
                    : 'horizontal_scroll',
            };
        }

        if (in_array($item['box_type'] ?? null, ['base', 'horizontal_scroll_geo'], true)) {
            return 'horizontal_scroll_poi_track';
        }

        return $item['box_type'];
    }

    private function getAttributesForItem(array $item): array
    {
        $attributes = array_filter($item, fn ($key) => $key !== 'box_type', ARRAY_FILTER_USE_KEY);

        if (
            ($item['box_type'] ?? null) !== 'layer'
            && isset($attributes['title'])
            && is_string($attributes['title'])
            && $attributes['title'] !== ''
        ) {
            // Titolo legacy in testo semplice (Geohub lo salva così in config_home, non nel
            // formato traducibile atteso da FlexibleTranslatable). Questo blocco gira per
            // POSIZIONE nel codice prima di qualunque branch specifico per box_type, quindi
            // normalizza il title di QUALSIASI box che ce l'ha (non solo il box "title" che
            // ha originato il fix) — l'unica eccezione è il box "layer", escluso esplicitamente
            // dalla condizione sopra. Senza questa normalizzazione, il campo Nova non riesce a
            // popolarsi e al primo salvataggio dell'app — anche non toccando questo box —
            // buildGenericElement() lo scarta: decodeTranslatableValue() fa json_decode() su
            // un testo semplice, che non è JSON valido, torna null, quindi []. Stesso difetto
            // che buildLayerElement() chiude per il box layer con logica propria — per questo
            // va escluso qui sotto (review: applicare questa normalizzazione anche al box
            // layer avrebbe rotto la sua garanzia "preserva l'id/title originali esatti quando
            // il layer non risolve", introdotta da questo stesso ticket).
            //
            // decodeTranslatableValue() prima di tutto: un titolo legacy può essere ANCHE una
            // stringa JSON che codifica già la forma traducibile corretta (formato
            // esplicitamente supportato dal trait, non un'ipotesi) — va decodificato, non
            // avvolto di nuovo come testo grezzo, altrimenti il JSON letterale finirebbe
            // scritto come testo visibile in ogni lingua.
            $decoded = $this->decodeTranslatableValue($attributes['title']);

            // Precompilare tutte le lingue configurate con lo stesso testo, non solo la
            // prima: un salvataggio senza toccare questo campo deve restituire un valore non
            // vuoto in ogni lingua, altrimenti il filtro per-lingua di
            // decodeTranslatableValue() lo scarterebbe comunque per le lingue rimaste vuote.
            $attributes['title'] = $decoded !== []
                ? $decoded
                : array_fill_keys(config('wm-tab-translatable.locales', ['it', 'en']), $attributes['title']);
        }

        if (($item['box_type'] ?? null) === 'horizontal_scroll') {
            $attributes['items'] = $this->toRepeaterItems(
                $this->normalizeHorizontalScrollItemsInput($item),
                (string) ($item['item_type'] ?? '')
            );
            unset($attributes['item'], $attributes['activity_item'], $attributes['poi_type_item']);
        }

        if (in_array($item['box_type'] ?? null, ['horizontal_scroll_geo', 'base'], true)) {
            $attributes['items'] = $this->toPoiTrackRepeaterItems(
                $this->normalizeHorizontalScrollItemsInput($item)
            );
        }

        return $attributes;
    }

    // -------------------------------------------------------------------------
    // SET helpers — one method per box_type
    // -------------------------------------------------------------------------

    private function buildElement($resource, string $attribute, Layout $layout, int $groupIndex): array
    {
        return match ($layout->name()) {
            'layer' => $this->buildLayerElement($layout),
            'horizontal_scroll_activities' => $this->buildHorizontalScrollElement($resource, $attribute, $layout, $groupIndex, 'activities'),
            'horizontal_scroll_poi_types' => $this->buildHorizontalScrollElement($resource, $attribute, $layout, $groupIndex, 'poi_types'),
            'horizontal_scroll_poi_track' => $this->buildPoiTrackElement($resource, $attribute, $layout, $groupIndex),
            // Il layout di una tassonomia di `taxonomy_terms`: l'`item_type` è il suo identifier,
            // cioè la chiave del layout senza il prefisso (oc:9080).
            default => str_starts_with($layout->name(), self::TAXONOMY_LAYOUT_PREFIX)
                ? $this->buildHorizontalScrollElement(
                    $resource,
                    $attribute,
                    $layout,
                    $groupIndex,
                    substr($layout->name(), strlen(self::TAXONOMY_LAYOUT_PREFIX))
                )
                : $this->buildGenericElement($layout),
        };
    }

    private function buildGenericElement(Layout $layout): array
    {
        $element = ['box_type' => $layout->name()];

        foreach ($layout->getAttributes() as $key => $val) {
            if ($key === 'title') {
                $val = $this->decodeTranslatableValue($val);
                if ($val !== []) {
                    $element[$key] = $val;
                }
            } elseif (! is_null($val) && $val !== '') {
                $element[$key] = $val;
            }
        }

        return $element;
    }

    private function buildLayerElement(Layout $layout): array
    {
        $element = ['box_type' => 'layer'];

        foreach ($layout->getAttributes() as $key => $val) {
            if ($key === 'layer' && $val) {
                $element[$key] = (int) $val;
            } elseif (! is_null($val) && $val !== '') {
                $element[$key] = $val;
            }
        }

        if (! isset($element['layer'])) {
            return $element;
        }

        $layer = Layer::find($element['layer']);

        if (! $layer) {
            // Id non risolvibile: PRESERVARLO invece di riassegnarlo. Le options() della
            // Select contengono solo id locali: un id Geohub residuo in config_home (finestra
            // tra import e remap) non ha corrispondenza, e riscrivere anche il title
            // renderebbe la corruzione indistinguibile da una configurazione voluta. oc:8488.
            return $element;
        }

        $element['title'] = $layer->getStringName() ?: 'Layer #'.$layer->id;

        return $element;
    }

    private function buildHorizontalScrollElement($resource, string $attribute, Layout $layout, int $groupIndex, string $itemType): array
    {
        $element = ['box_type' => 'horizontal_scroll', 'item_type' => $itemType];

        foreach ($layout->getAttributes() as $key => $val) {
            if (! is_null($val) && $val !== '') {
                $element[$key] = $val;
            }
        }

        $itemsPayload = $this->resolveRepeaterItemsPayload($attribute, $layout, $element['items'] ?? null);
        $normalizedItems = $this->fromRepeaterItems($itemsPayload, $itemType);
        $rawGroupAttrs = $this->findRawFlexibleGroupAttributes($attribute, (string) $layout->inUseKey());

        if (empty($normalizedItems) && $this->shouldPreserveRepeaterItemsFromDb($rawGroupAttrs, $itemsPayload, $normalizedItems)) {
            $previousItems = $this->previousHorizontalScrollItemsForGroup($resource, $attribute, $groupIndex, $itemType);
            if ($previousItems !== null && $previousItems !== []) {
                $normalizedItems = $this->fromRepeaterItems($previousItems, $itemType);
            }
        }

        $element['items'] = ! empty($normalizedItems) ? $normalizedItems : [];

        return $this->finalizeHorizontalScrollElement($element);
    }

    /**
     * Box `horizontal_scroll_poi_track` (persisted `box_type: 'base'`, legacy `'horizontal_scroll_geo'`):
     * each item points directly to a single `EcPoi`/`EcTrack`. Both Select fields (Poi, Track) in
     * `HorizontalScrollPoiTrackItemRepeatable` are always visible in Nova — `dependsOn()` does not work for
     * fields nested this deep inside a Flexible > Repeater > Repeatable (verified reading
     * `vendor/laravel/nova/src/Http/Controllers/UpdateFieldController.php`).
     */
    private function buildPoiTrackElement($resource, string $attribute, Layout $layout, int $groupIndex): array
    {
        $element = ['box_type' => 'base'];

        foreach ($layout->getAttributes() as $key => $val) {
            if (! is_null($val) && $val !== '') {
                $element[$key] = $val;
            }
        }

        $itemsPayload = $this->resolveRepeaterItemsPayload($attribute, $layout, $element['items'] ?? null);
        $normalizedItems = $this->fromPoiTrackRepeaterItems($itemsPayload, $resource);
        $rawGroupAttrs = $this->findRawFlexibleGroupAttributes($attribute, (string) $layout->inUseKey());

        if (empty($normalizedItems) && $this->shouldPreserveRepeaterItemsFromDb($rawGroupAttrs, $itemsPayload, $normalizedItems)) {
            $previousItems = $this->previousPoiTrackItemsForGroup($resource, $attribute, $groupIndex);
            if ($previousItems !== null && $previousItems !== []) {
                $normalizedItems = $this->fromPoiTrackRepeaterItems($previousItems, $resource);
            }
        }

        $element['items'] = ! empty($normalizedItems) ? $normalizedItems : [];

        return $this->finalizePoiTrackElement($element);
    }

    // -------------------------------------------------------------------------
    // Taxonomy repeater helpers
    // -------------------------------------------------------------------------

    private function toRepeaterItems(array $items, string $itemType): array
    {
        return array_values(array_map(function ($item) {
            if (is_array($item) && isset($item['fields']) && is_array($item['fields'])) {
                $item = $item['fields'];
            }

            return [
                'type' => HorizontalScrollItemRepeatable::key(),
                'fields' => [
                    'res' => $item['res'] ?? null,
                    'image_url' => $item['image_url'] ?? null,
                    'title' => is_array($item['title'] ?? null) ? $item['title'] : [],
                ],
            ];
        }, $items));
    }

    private function fromRepeaterItems($items, string $itemType): array
    {
        $items = $this->normalizeRepeaterInput($items);

        if (! is_array($items)) {
            return [];
        }

        $normalized = [];

        foreach ($items as $item) {
            $fields = $this->extractRepeaterFields($item);
            $res = $fields['res'] ?? null;

            if (empty($res)) {
                continue;
            }

            $taxonomyItem = $this->resolveTaxonomyItem($itemType, (string) $res);

            if (! is_array($taxonomyItem) || empty($taxonomyItem['res'])) {
                continue;
            }

            $title = $this->mergeItemTitle($fields, $taxonomyItem['title'] ?? []);

            if ($title === []) {
                continue;
            }

            $normalized[] = [
                'title' => $title,
                'res' => $taxonomyItem['res'],
                'image_url' => is_string($fields['image_url'] ?? '') ? ($fields['image_url'] ?? '') : '',
            ];
        }

        return $normalized;
    }

    private function extractRepeaterFields($item): array
    {
        $item = $this->normalizeRepeaterInput($item);

        if (! is_array($item)) {
            return [];
        }

        foreach ([$item['fields'] ?? null, $item['attributes'] ?? null, $item['value'] ?? null, $item] as $candidate) {
            $candidate = $this->normalizeRepeaterInput($candidate);

            if (! is_array($candidate)) {
                continue;
            }

            $res = $candidate['res'] ?? null;

            if (! empty($res)) {
                return [
                    'res' => $res,
                    'image_url' => is_string($candidate['image_url'] ?? '') ? ($candidate['image_url'] ?? '') : '',
                    'title' => is_array($candidate['title'] ?? null) ? $candidate['title'] : [],
                ];
            }
        }

        return [];
    }

    private function mergeItemTitle(array $fields, array $taxonomyTitle): array
    {
        $customTitle = is_array($fields['title'] ?? null) ? $fields['title'] : [];
        $merged = [];

        foreach ($taxonomyTitle as $locale => $taxonomyValue) {
            $custom = trim((string) ($customTitle[$locale] ?? ''));
            $merged[$locale] = $custom !== '' ? $custom : $taxonomyValue;
        }

        foreach ($customTitle as $locale => $custom) {
            if (! isset($merged[$locale]) && trim((string) $custom) !== '') {
                $merged[$locale] = trim((string) $custom);
            }
        }

        return $merged !== [] ? $merged : $taxonomyTitle;
    }

    private function resolveTaxonomyItem(string $itemType, string $res): array
    {
        if ($itemType === 'activities') {
            $activity = TaxonomyActivityModel::query()
                ->where('identifier', $res)
                ->first(['identifier', 'name']);

            if (! $activity || empty($activity->identifier)) {
                return [];
            }

            $title = $this->normalizeTaxonomyTitle($activity->name, $activity->identifier);

            return $title !== [] ? ['title' => $title, 'res' => $activity->identifier] : [];
        }

        if ($itemType === 'poi_types') {
            $identifier = str_starts_with($res, 'poi_type_') ? substr($res, 9) : $res;

            $poiType = TaxonomyPoiTypeModel::query()
                ->where('identifier', $identifier)
                ->first(['identifier', 'name']);

            if (! $poiType || empty($poiType->identifier)) {
                return [];
            }

            $title = $this->normalizeTaxonomyTitle($poiType->name, 'poi_type_'.$poiType->identifier);

            return $title !== [] ? ['title' => $title, 'res' => 'poi_type_'.$poiType->identifier] : [];
        }

        // Ogni altro `item_type` è l'identifier di una tassonomia di `taxonomy_terms`: l'elemento
        // è un suo termine. Senza questo ramo gli elementi venivano scartati da
        // fromRepeaterItems() e il carosello si salvava vuoto (oc:9080).
        $term = TaxonomyTermModel::query()
            ->where('identifier', $res)
            ->whereHas('parent', fn ($query) => $query->where('identifier', $itemType))
            ->first(['identifier', 'name']);

        if (! $term || empty($term->identifier)) {
            return [];
        }

        $title = $this->normalizeTaxonomyTitle($term->name, $term->identifier);

        return $title !== [] ? ['title' => $title, 'res' => $term->identifier] : [];
    }

    private function normalizeTaxonomyTitle($name, string $fallback): array
    {
        if (is_array($name) && ! empty($name)) {
            return $name;
        }

        if (is_string($name) && $name !== '') {
            return ['it' => $name, 'en' => $name];
        }

        return ['it' => $fallback, 'en' => $fallback];
    }

    // -------------------------------------------------------------------------
    // Poi/Track repeater helpers
    // -------------------------------------------------------------------------

    private function toPoiTrackRepeaterItems(array $items): array
    {
        return array_values(array_map(function ($item) {
            if (is_array($item) && isset($item['fields']) && is_array($item['fields'])) {
                $item = $item['fields'];
            }

            return [
                'type' => HorizontalScrollPoiTrackItemRepeatable::key(),
                'fields' => [
                    'poi_id' => $item['poi_id'] ?? null,
                    'track_id' => $item['track_id'] ?? null,
                    'image_url' => $item['image_url'] ?? null,
                    'title' => is_array($item['title'] ?? null) ? $item['title'] : [],
                ],
            ];
        }, $items));
    }

    /**
     * Resolve `horizontal_scroll_poi_track` items against `EcPoi`/`EcTrack`, scoped to the App being saved
     * so an item can never reference a record belonging to another app. `title`/`image_url` are inherited
     * from the linked model (translatable `name`, first media of the default collection) when not specified
     * as an override — same principle as `mergeItemTitle()` for taxonomy items, applied at save time because
     * `AppConfigService::config_section_home()` reads the already-saved JSON without ever calling back into
     * this resolver. Rows with neither or both of `poi_id`/`track_id` filled, or referencing a record that
     * no longer exists (or belongs to another app), are discarded silently.
     */
    private function fromPoiTrackRepeaterItems($items, $resource): array
    {
        $items = $this->normalizeRepeaterInput($items);

        if (! is_array($items)) {
            return [];
        }

        $appId = is_object($resource) ? ($resource->id ?? null) : null;

        $normalized = [];

        foreach ($items as $item) {
            $fields = $this->extractPoiTrackRepeaterFields($item);

            $hasPoi = ! empty($fields['poi_id'] ?? null);
            $hasTrack = ! empty($fields['track_id'] ?? null);

            if ($hasPoi === $hasTrack) {
                continue;
            }

            if (! $appId) {
                continue;
            }

            if ($hasPoi) {
                $poi = EcPoiModel::query()->where('app_id', $appId)->find($fields['poi_id']);

                if (! $poi) {
                    continue;
                }

                $title = $this->mergeItemTitle($fields, $poi->getTranslations('name'));

                if ($title === []) {
                    continue;
                }

                $normalized[] = [
                    'title' => $title,
                    'image_url' => $this->mergeItemImage($fields, (string) $poi->getFirstMediaUrl()),
                    'poi_id' => (int) $poi->id,
                ];

                continue;
            }

            $track = EcTrackModel::query()->where('app_id', $appId)->find($fields['track_id']);

            if (! $track) {
                continue;
            }

            $title = $this->mergeItemTitle($fields, $track->getTranslations('name'));

            if ($title === []) {
                continue;
            }

            $normalized[] = [
                'title' => $title,
                'image_url' => $this->mergeItemImage($fields, (string) $track->getFirstMediaUrl()),
                'track_id' => (int) $track->id,
            ];
        }

        return $normalized;
    }

    private function mergeItemImage(array $fields, string $defaultImage): string
    {
        $custom = trim((string) ($fields['image_url'] ?? ''));

        return $custom !== '' ? $custom : $defaultImage;
    }

    private function extractPoiTrackRepeaterFields($item): array
    {
        $item = $this->normalizeRepeaterInput($item);

        if (! is_array($item)) {
            return [];
        }

        foreach ([$item['fields'] ?? null, $item['attributes'] ?? null, $item['value'] ?? null, $item] as $candidate) {
            $candidate = $this->normalizeRepeaterInput($candidate);

            if (! is_array($candidate)) {
                continue;
            }

            $poiId = $candidate['poi_id'] ?? null;
            $trackId = $candidate['track_id'] ?? null;

            if (! empty($poiId) || ! empty($trackId)) {
                return [
                    'poi_id' => $poiId,
                    'track_id' => $trackId,
                    'image_url' => is_string($candidate['image_url'] ?? '') ? ($candidate['image_url'] ?? '') : '',
                    'title' => is_array($candidate['title'] ?? null) ? $candidate['title'] : [],
                ];
            }
        }

        return [];
    }

    // -------------------------------------------------------------------------
    // Finalize helpers
    // -------------------------------------------------------------------------

    private function finalizeHorizontalScrollElement(array $element): array
    {
        $title = is_array($element['title'] ?? null)
            ? array_filter($element['title'], static fn ($v) => ! is_null($v) && $v !== '')
            : [];

        $items = array_values(array_map(function ($row) {
            if (is_array($row) && is_array($row['title'] ?? null)) {
                $row['title'] = array_filter($row['title'], static fn ($v) => ! is_null($v) && $v !== '');
            }

            return $row;
        }, is_array($element['items'] ?? null) ? $element['items'] : []));

        return [
            'box_type' => 'horizontal_scroll',
            'item_type' => $element['item_type'] ?? null,
            'title' => $title,
            'items' => $items,
        ];
    }

    private function finalizePoiTrackElement(array $element): array
    {
        $title = is_array($element['title'] ?? null)
            ? array_filter($element['title'], static fn ($v) => ! is_null($v) && $v !== '')
            : [];

        $items = array_values(array_map(function ($row) {
            if (is_array($row) && is_array($row['title'] ?? null)) {
                $row['title'] = array_filter($row['title'], static fn ($v) => ! is_null($v) && $v !== '');
            }

            return $row;
        }, is_array($element['items'] ?? null) ? $element['items'] : []));

        $result = [
            'box_type' => 'base',
            'items' => $items,
        ];

        if ($title !== []) {
            $result['title'] = $title;
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Payload / request helpers
    // -------------------------------------------------------------------------

    private function decodePayload($value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function normalizeRow($item): array
    {
        if (is_object($item)) {
            return json_decode(json_encode($item), true) ?: [];
        }

        return is_array($item) ? $item : [];
    }

    private function normalizeHorizontalScrollItemsInput(array $item): array
    {
        $raw = $item['items'] ?? null;

        if ($raw === null || $raw === '') {
            return [];
        }

        if ($raw instanceof Collection) {
            $raw = $raw->all();
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? array_values($decoded) : [];
        }

        if (is_object($raw)) {
            $raw = json_decode(json_encode($raw), true);
        }

        return is_array($raw) ? array_values($raw) : [];
    }

    private function resolveRepeaterItemsPayload(string $flexibleAttribute, Layout $layout, $fromAttributes)
    {
        if (! $this->repeaterPayloadLooksEmpty($fromAttributes)) {
            return $fromAttributes;
        }

        $raw = $this->findRawFlexibleGroupAttributes($flexibleAttribute, (string) $layout->inUseKey());

        return $raw['items'] ?? $fromAttributes;
    }

    private function repeaterPayloadLooksEmpty($payload): bool
    {
        if ($payload === null || $payload === '') {
            return true;
        }

        $normalized = $this->normalizeRepeaterInput($payload);

        return ! is_array($normalized) || count($normalized) === 0;
    }

    private function findRawFlexibleGroupAttributes(string $flexibleAttribute, string $groupKey): ?array
    {
        $raw = request()->input($flexibleAttribute);

        if (! is_array($raw)) {
            return null;
        }

        foreach ($raw as $row) {
            if (is_array($row) && ($row['key'] ?? null) === $groupKey) {
                $attrs = $row['attributes'] ?? null;

                return is_array($attrs) ? $attrs : null;
            }
        }

        return null;
    }

    private function previousHorizontalScrollItemsForGroup($resource, string $attribute, int $groupIndex, string $expectedItemType): ?array
    {
        $value = is_object($resource) && method_exists($resource, 'getRawOriginal')
            ? $resource->getRawOriginal($attribute)
            : null;

        if (($value === null || $value === '') && is_object($resource)) {
            $value = $resource->{$attribute} ?? null;
        }

        $payload = $this->decodePayload($value);
        $home = $payload['HOME'] ?? [];

        if (! isset($home[$groupIndex])) {
            return null;
        }

        $block = $this->normalizeRow($home[$groupIndex]);

        if (($block['box_type'] ?? null) !== 'horizontal_scroll' || ($block['item_type'] ?? null) !== $expectedItemType) {
            return null;
        }

        $items = $block['items'] ?? null;

        return is_array($items) && $items !== [] ? array_values($items) : null;
    }

    private function previousPoiTrackItemsForGroup($resource, string $attribute, int $groupIndex): ?array
    {
        $value = is_object($resource) && method_exists($resource, 'getRawOriginal')
            ? $resource->getRawOriginal($attribute)
            : null;

        if (($value === null || $value === '') && is_object($resource)) {
            $value = $resource->{$attribute} ?? null;
        }

        $payload = $this->decodePayload($value);
        $home = $payload['HOME'] ?? [];

        if (! isset($home[$groupIndex])) {
            return null;
        }

        $block = $this->normalizeRow($home[$groupIndex]);

        if (! in_array($block['box_type'] ?? null, ['horizontal_scroll_geo', 'base'], true)) {
            return null;
        }

        $items = $block['items'] ?? null;

        return is_array($items) && $items !== [] ? array_values($items) : null;
    }

    private function shouldPreserveRepeaterItemsFromDb(?array $rawGroupAttributes, mixed $itemsPayload, array $normalizedItems): bool
    {
        if ($normalizedItems !== []) {
            return false;
        }

        if (! $this->repeaterPayloadLooksEmpty($itemsPayload)) {
            return false;
        }

        if ($rawGroupAttributes !== null && array_key_exists('items', $rawGroupAttributes)) {
            if ($this->isExplicitEmptyRepeaterItems($rawGroupAttributes['items'])) {
                return false;
            }
        }

        return true;
    }

    private function isExplicitEmptyRepeaterItems(mixed $submitted): bool
    {
        if ($submitted === [] || $submitted === null) {
            return true;
        }

        if (is_string($submitted)) {
            $trimmed = trim($submitted);
            if ($trimmed === '' || $trimmed === '[]' || $trimmed === 'null') {
                return true;
            }

            $decoded = json_decode($submitted, true);

            return is_array($decoded) && $decoded === [];
        }

        return false;
    }

    private function normalizeRepeaterInput($items)
    {
        if ($items instanceof Collection) {
            return $items->all();
        }

        if (is_string($items)) {
            $decoded = json_decode($items, true);

            return is_array($decoded) ? $decoded : $items;
        }

        if (is_object($items)) {
            return json_decode(json_encode($items), true);
        }

        return $items;
    }
}
