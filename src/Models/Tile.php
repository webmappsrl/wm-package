<?php

namespace Wm\WmPackage\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Translatable\HasTranslations;
use Wm\WmPackage\Observers\TileObserver;

/**
 * @property string $attribution
 * @property string $server_xyz
 * @property string $source_type
 * @property string|null $icon
 * @property string|null $link
 */
class Tile extends Model
{
    use HasTranslations;

    protected static function booted()
    {
        parent::booted();
        static::observe(TileObserver::class);
    }

    /** Mappa a immagini: `server_xyz` è un template `{z}/{x}/{y}`. */
    public const SOURCE_TYPE_RASTER = 'raster';

    /** Mappa vettoriale di wm-tiles: `server_xyz` è l'URL di uno style JSON (oc:9085). */
    public const SOURCE_TYPE_VECTOR = 'vector';

    protected $table = 'tiles';

    protected $fillable = [
        'attribution',
        'label',
        'icon',
        'server_xyz',
        'source_type',
        'link',
    ];

    /** Una mappa creata senza indicare il tipo è raster, come tutte quelle nate prima di oc:9085. */
    protected $attributes = [
        'source_type' => self::SOURCE_TYPE_RASTER,
    ];

    public array $translatable = [
        'label',
    ];

    public function isVector(): bool
    {
        return $this->source_type === self::SOURCE_TYPE_VECTOR;
    }

    public function apps()
    {
        return $this->belongsToMany(App::class, 'app_tile')
            ->withPivot('sort_order')
            ->withTimestamps();
    }
}
