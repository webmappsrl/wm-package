<?php

namespace Wm\WmPackage\Policies;

use Wm\WmPackage\Services\RolesAndPermissionsService;

/**
 * Le feature collection sono struttura dell'app: valgono le regole di `AppStructurePolicy`
 * (oc:9158). Hanno un permesso proprio, `manage-feature-collections`, perché un domani uno
 * shard può aprirle a chi non tocca i layer.
 */
class FeatureCollectionPolicy extends AppStructurePolicy
{
    protected function permission(): string
    {
        return RolesAndPermissionsService::MANAGE_FEATURE_COLLECTIONS;
    }
}
