<?php

namespace Wm\WmPackage\Models;

use Wm\WmPackage\Models\Abstracts\Taxonomy;

/**
 * @property string|null $icon
 */
class TaxonomyPoiType extends Taxonomy
{
    protected function getRelationKey(): string
    {
        return 'poi_typeable';
    }

    /**
     * Un colore del type sulla mappa della traccia in Nova (oc:9231), da `properties`: `color` è lo
     * sfondo, `borderColor` il contorno. Vale solo un esadecimale (`#RGB` o `#RRGGBB`): con un valore
     * che non è un colore la mappa può smettere di disegnare.
     */
    public function mapColor(string $key): ?string
    {
        return self::hexColor(data_get($this->properties, $key));
    }

    /** Il colore, se è un esadecimale valido; altrimenti null. */
    public static function hexColor(mixed $color): ?string
    {
        return is_string($color) && preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/iD', $color) === 1 ? $color : null;
    }
}
