<?php

namespace Wm\WmPackage\Nova\Flexible\ConfigHome;

use Illuminate\Support\Facades\Config;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Fields\Repeater\Repeatable;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;
use Wm\WmPackage\Models\TaxonomyActivity as TaxonomyActivityModel;
use Wm\WmPackage\Models\TaxonomyPoiType as TaxonomyPoiTypeModel;
use Wm\WmPackage\Nova\Fields\FlexibleTranslatable;

/**
 * Repeatable block for the `horizontal_scroll_activities` and `horizontal_scroll_poi_types` Flexible layouts
 * on the `config_home` field. Other `config_home` layouts (title, layer, slug, external_url) do not use it.
 */
class HorizontalScrollItemRepeatable extends Repeatable
{
    /**
     * Select options map (taxonomy identifier => label). Not the per-row field values.
     *
     * @var array<string, string>
     */
    protected array $options = [];

    /**
     * @param  array<string, string>  $optionsOrData  Either taxonomy options map (from `::make(...)`), or
     *                                                hydrated row `['res' => ..., 'image_url' => ...]` passed by Nova.
     */
    public function __construct(array $optionsOrData = [])
    {
        if ($this->isTaxonomySelectOptionsMap($optionsOrData)) {
            $this->options = $optionsOrData;
            parent::__construct();
        } else {
            parent::__construct($optionsOrData);
        }
    }

    /**
     * Returns true when the array looks like a taxonomy options map (identifier => label), not a hydrated repeater row.
     *
     * @param  array<string, string>  $data
     */
    private function isTaxonomySelectOptionsMap(array $data): bool
    {
        if ($data === []) {
            return false;
        }

        foreach (array_keys($data) as $key) {
            if ($key === 'res' || $key === 'image_url' || $key === 'title') {
                continue;
            }

            return true;
        }

        return false;
    }

    public static function key(): string
    {
        return 'horizontal-scroll-item';
    }

    /**
     * @return array<int, Field>
     */
    public function fields(NovaRequest $request): array
    {
        $options = $this->options !== [] ? $this->options : $this->defaultTaxonomyOptionsForSelect();
        $languages = Config::get('wm-app-languages.languages', []);

        $fields = [
            Select::make(__('Item'), 'res')
                ->options($options)
                ->displayUsingLabels()
                ->rules('required'),
        ];

        $fields[] = FlexibleTranslatable::simple(__('Title'), [Text::make(__('Title'), 'title')])
            ->nullable()
            ->help(__('Overrides the default taxonomy label for this item in config JSON; leave empty to use the taxonomy name.'));

        // Un solo testo per tutti i caroselli: un elemento ricaricato non sa a quale layout
        // appartiene (defaultTaxonomyOptionsForSelect() li unisce), e i layout delle tassonomie di
        // `taxonomy_terms` sono generati a runtime, uno per famiglia (oc:9080).
        $fields[] = Text::make(__('Image URL'), 'image_url')
            ->nullable()
            ->help(__('If left empty: the image uploaded on the selected taxonomy is used, and the item stays without an image when that taxonomy has none — as always happens for POI types, which cannot have one. If filled in, this URL is used.'));

        return $fields;
    }

    /**
     * Loads taxonomy options when the hydrated instance was constructed without the template options map.
     *
     * @return array<string, string>
     */
    private function defaultTaxonomyOptionsForSelect(): array
    {
        $activities = TaxonomyActivityModel::query()
            ->get(['identifier', 'name'])
            ->mapWithKeys(function (TaxonomyActivityModel $activity) {
                return [
                    $activity->identifier => $this->taxonomyLabel($activity->name, $activity->identifier),
                ];
            });

        $poiTypes = TaxonomyPoiTypeModel::query()
            ->get(['identifier', 'name'])
            ->mapWithKeys(function (TaxonomyPoiTypeModel $poiType) {
                $identifier = 'poi_type_'.$poiType->identifier;

                return [
                    $identifier => $this->taxonomyLabel($poiType->name, $identifier),
                ];
            });

        return $activities->merge($poiTypes)->sortKeys()->all();
    }

    /**
     * @param  mixed  $name
     */
    private function taxonomyLabel($name, ?string $fallback): string
    {
        if (is_array($name)) {
            return (string) ($name['it'] ?? $name['en'] ?? $fallback);
        }

        if (is_string($name) && $name !== '') {
            return $name;
        }

        return (string) $fallback;
    }
}
