<?php

namespace Wm\WmPackage\Models;

use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Wm\WmPackage\Models\Abstracts\Taxonomy;

class TaxonomyActivity extends Taxonomy
{
    protected function getRelationKey(): string
    {
        return 'activityable';
    }

    public function layers(): MorphToMany
    {
        return $this->morphedByMany(Layer::class, 'taxonomy_'.$this->getRelationKey())
            ->using(TaxonomyActivityable::class); // this is necessary to make events on pivot working
        // https://github.com/chelout/laravel-relationship-events/issues/16
    }

    /**
     * Un'attività ha un'immagine sola: caricarne una nuova sostituisce la precedente, e il
     * carosello delle attività della home non deve scegliere fra più foto (oc:9080). Le
     * conversion restano quelle di GeometryModel, che lavorano sulla collection `default`.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('default')->singleFile();
    }

    public function ecTracks(): MorphToMany
    {
        $ecTrackModel = config('wm-package.ec_track_model', EcTrack::class);

        return $this->morphedByMany($ecTrackModel, 'taxonomy_'.$this->getRelationKey())
            ->using(TaxonomyActivityable::class)
            ->withPivot(['duration_forward', 'duration_backward']);
    }
}
