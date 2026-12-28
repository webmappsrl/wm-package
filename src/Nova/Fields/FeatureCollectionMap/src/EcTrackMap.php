<?php

namespace Wm\WmPackage\Nova\Fields\FeatureCollectionMap\src;

/**
 * La mappa di una traccia: quella comune più il pulsante «Aggiungi EC POI» (oc:9231). Sta in un campo a sé
 * perché `FeatureCollectionMap` serve anche layer, aree, enti e UGC, dove il pulsante non ha senso.
 */
class EcTrackMap extends FeatureCollectionMap
{
    /** @var string */
    public $component = 'ec-track-map';

    /**
     * Pulsante dentro la mappa del dettaglio per creare un punto con un clic: il clic apre
     * `$createUrl` con `lon` e `lat` in più. Con `null` il pulsante non c'è.
     *
     * @param  string|null  $createUrl  percorso di Nova senza il prefisso, come lo vuole Nova.visit()
     * @return $this
     */
    public function addPointAction(?string $createUrl): static
    {
        return $this->withMeta(['addPointAction' => $createUrl === null ? null : [
            'url' => $createUrl,
            'label' => __('Add EC POI'),
            'cancelLabel' => __('Cancel adding POI'),
            'hint' => __('Click the point on the map. Press Esc to cancel.'),
        ]]);
    }
}
