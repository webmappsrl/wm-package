<?php

namespace Wm\WmPackage\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;
use Wm\WmPackage\Models\Interfaces\UserOwnedModelInterface;
use Wm\WmPackage\Observers\LayerMediaObserver;
use Wm\WmPackage\Observers\MediaObserver;
use Wm\WmPackage\Observers\TaxonomyActivityMediaObserver;
use Wm\WmPackage\Services\GeoJsonService;
use Wm\WmPackage\Traits\HasPackageFactory;
use Wm\WmPackage\Traits\OwnedByUserModel;

class Media extends SpatieMedia implements UserOwnedModelInterface
{
    use HasPackageFactory, OwnedByUserModel;

    protected $casts = [
        'manipulations' => 'array',
        'custom_properties' => 'array',
        'generated_conversions' => 'array',
        'responsive_images' => 'array',
    ];

    protected $fillable = [
        'app_id',
        'model_id',
        'model_type',
        'geometry',
        'collection_name',
        'name',
        'file_name',
        'disk',
        'custom_properties',
        'order_column',
        'user_id',
    ];

    protected static function booted()
    {
        Media::observe(MediaObserver::class);
        Media::observe(LayerMediaObserver::class);
        Media::observe(TaxonomyActivityMediaObserver::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class, 'app_id');
    }

    /**
     * Get the parent model (polymorphic relation).
     */
    public function model(): MorphTo
    {
        return $this->morphTo();
    }

    public function taxonomyActivities(): MorphToMany
    {
        return $this->morphToMany(TaxonomyActivity::class, 'taxonomy_activityable');
    }

    /**
     * Calculate the geojson of a model with only the geometry
     */
    public function getGeojson(): array
    {
        $geojson = GeoJsonService::make()->getModelAsGeojson($this);
        $geojson['properties'] = $this->custom_properties;

        return $geojson;
    }

    /**
     * FeatureCollection per Nova FeatureCollectionMap (geometry punto).
     */
    public function getFeatureCollectionMap(): array
    {
        $feature = $this->getGeojson();
        if (! $feature || ! isset($feature['geometry'])) {
            return GeoJsonService::make()->wrapAsFeatureCollection(null);
        }

        return GeoJsonService::make()->wrapAsFeatureCollection($feature);
    }
}
