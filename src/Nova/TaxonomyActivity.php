<?php

namespace Wm\WmPackage\Nova;

use Laravel\Nova\Fields\MorphToMany;
use Laravel\Nova\Http\Requests\NovaRequest;
use Wm\WmPackage\Nova\Fields\Images as WmImages;

class TaxonomyActivity extends AbstractTaxonomyResource
{
    public static $model = \Wm\WmPackage\Models\TaxonomyActivity::class;

    public static function label(): string
    {
        return __('Activities');
    }

    public static function singularLabel(): string
    {
        return __('Activity');
    }

    /**
     * The single value that should be used to represent the resource when being displayed.
     *
     * @var string
     */
    public static $title = 'name';

    public function fields(NovaRequest $request): array
    {
        return [
            ...parent::fields($request),
            // Usata dai caroselli delle attività della home quando un elemento non ha Image URL
            // (oc:9080). Niente ->rules(): sui campi media valida l'intera collection e blocca
            // ogni salvataggio (oc:8247).
            WmImages::make(__('Image'), 'default')
                ->help(__('Used in the activity carousels of the app home when an item has no Image URL. One image only: a new upload replaces the current one.')),
            MorphToMany::make('Tracks Associate', 'ecTracks', EcTrack::class)
                ->display('name')
                ->help('Punti di interesse associati a questa tassonomia'),
        ];
    }
}
