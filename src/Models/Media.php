<?php

namespace Wm\WmPackage\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;
use Wm\WmPackage\Models\Interfaces\UserOwnedModelInterface;
use Wm\WmPackage\Observers\LayerMediaObserver;
use Wm\WmPackage\Observers\MediaObserver;
use Wm\WmPackage\Observers\TaxonomyMediaObserver;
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

    /**
     * Testo della didascalia per la ricerca (oc:9190): `caption` è un testo o un oggetto con le lingue
     * (`ImageCredits`). Si legge come `jsonb` solo la didascalia: un testo esce senza virgolette e con le
     * lettere accentate vere (PHP le salva come `\u00e0`), un oggetto con i soli valori, così le chiavi
     * delle lingue («it», «en») non diventano parole cercabili.
     */
    private const CAPTION_SEARCH_SQL = "(CASE jsonb_typeof((custom_properties->'caption')::jsonb)"
        ." WHEN 'string' THEN (custom_properties->'caption')::jsonb #>> '{}'"
        ." WHEN 'object' THEN (SELECT string_agg(value, ' ') FROM jsonb_each_text((custom_properties->'caption')::jsonb))"
        .' END)';

    protected static function booted()
    {
        Media::observe(MediaObserver::class);
        Media::observe(LayerMediaObserver::class);
        Media::observe(TaxonomyMediaObserver::class);
    }

    /**
     * Foto che hanno ogni parola del testo nel nome, nel nome del file o nella didascalia, senza
     * distinguere maiuscole e minuscole (oc:9190). I jolly `%` e `_` restano come nel `LIKE` della
     * ricerca di prima: una foto che quella trovava, questa la trova ancora.
     */
    public function scopeMatchingText(Builder $query, string $text): Builder
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words as $word) {
            $pattern = '%'.$word.'%';
            $query->where(function (Builder $query) use ($pattern) {
                $query->where('name', 'ilike', $pattern)
                    ->orWhere('file_name', 'ilike', $pattern)
                    ->orWhereRaw(self::CAPTION_SEARCH_SQL.' ilike ?', [$pattern]);
            });
        }

        return $query;
    }

    /**
     * Ricerca di «scegli un file esistente» dei campi immagine: il `MediaController` della libreria
     * ebess la usa al posto del suo `LIKE` su nome e nome del file quando il modello ha `search()`.
     * Dal più recente, come quella.
     */
    public static function search(string $text): Builder
    {
        return static::query()->matchingText($text)->latest();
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
