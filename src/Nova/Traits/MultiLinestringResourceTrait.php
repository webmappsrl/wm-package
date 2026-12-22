<?php

namespace Wm\WmPackage\Nova\Traits;

use Laravel\Nova\Http\Requests\NovaRequest;
use Wm\WmPackage\Nova\Fields\FeatureCollectionMap\src\FeatureCollectionMap;

trait MultiLinestringResourceTrait
{
    public function fields(NovaRequest $request): array
    {
        return [
            ...parent::fields($request),
            FeatureCollectionMap::make('Geometry', 'geometry')
                ->hideFromIndex()
                ->required()
                // required() disegna solo l'asterisco: la regola vera serve, altrimenti una
                // creazione senza geometria finisce in un 500 sul NOT NULL (oc:9181). Solo in
                // creazione: in update il campo mappa non invia la geometria se non la si tocca.
                ->creationRules('required'),
        ];
    }
}
