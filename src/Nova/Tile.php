<?php

namespace Wm\WmPackage\Nova;

use Closure;
use Kongulov\NovaTabTranslatable\NovaTabTranslatable;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Resource;
use Wm\WmPackage\Models\Tile as TileModel;
use Wm\WmPackage\Nova\Fields\IconSelect\IconSelect;

class Tile extends Resource
{
    public static $model = TileModel::class;

    public static $title = 'attribution';

    public static $search = [
        'id',
        'attribution',
    ];

    public static function label(): string
    {
        return __('Tiles');
    }

    public static function singularLabel(): string
    {
        return __('Tile');
    }

    public function fields(NovaRequest $request): array
    {
        return [
            ID::make()->sortable(),
            Text::make(__('Attribution'), 'attribution')
                ->sortable()
                ->rules('required', 'max:255')
                ->creationRules('unique:tiles,attribution')
                ->updateRules('unique:tiles,attribution,{{resourceId}}'),
            NovaTabTranslatable::make([
                Text::make(__('Label'), 'label'),
            ]),
            IconSelect::make(__('Icon'), 'icon')
                ->loadFromIconsFile()
                ->searchPlaceholder(__('Search an icon for the tile...'))
                ->help(__('Select an icon name from icons.json')),
            Select::make(__('Source type'), 'source_type')
                ->options([
                    TileModel::SOURCE_TYPE_RASTER => __('Raster (XYZ)'),
                    TileModel::SOURCE_TYPE_VECTOR => __('Vector (style JSON)'),
                ])
                ->displayUsingLabels()
                ->default(TileModel::SOURCE_TYPE_RASTER)
                ->rules('required', 'in:'.TileModel::SOURCE_TYPE_RASTER.','.TileModel::SOURCE_TYPE_VECTOR),
            Text::make(__('Server XYZ'), 'server_xyz')
                ->rules('required', 'max:255', $this->serverXyzMatchesSourceType($request))
                ->help(__('Raster: URL template (e.g. https://example.com/{z}/{x}/{y}.png). Vector: URL of the style JSON (e.g. https://tiles.maphub.it/style-openlayers.json, ?set= included).')),
            Text::make(__('Link'), 'link')
                ->nullable()
                ->hideFromIndex()
                ->rules('nullable', 'max:255')
                ->help(__('Link used over the attribution tag in the app (optional)')),
        ];
    }

    /**
     * Rifiuta le combinazioni tipo/URL che nel frontend darebbero una mappa vuota senza errori
     * (oc:9085): una raster deve avere il template completo, una vettoriale l'URL di uno style.
     */
    private function serverXyzMatchesSourceType(NovaRequest $request): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($request): void {
            $url = (string) $value;
            $hasZ = str_contains($url, '{z}');
            $hasX = str_contains($url, '{x}');
            // `{-y}` è la riga in schema TMS, che OpenLayers accetta al posto di `{y}`
            $hasY = str_contains($url, '{y}') || str_contains($url, '{-y}');

            if ($request->input('source_type') === TileModel::SOURCE_TYPE_VECTOR) {
                if ($hasZ || $hasX || $hasY) {
                    $fail(__('A vector tile needs the URL of a style JSON, not a tile template.'));
                }

                return;
            }

            if (! ($hasZ && $hasX && $hasY)) {
                $fail(__('A raster tile needs {z}, {x} and {y} in the URL.'));
            }
        };
    }
}
