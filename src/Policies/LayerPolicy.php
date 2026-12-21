<?php

namespace Wm\WmPackage\Policies;

use Wm\WmPackage\Services\RolesAndPermissionsService;

/**
 * I layer sono struttura dell'app: valgono le regole di `AppStructurePolicy` (oc:9158).
 *
 * Prima di oc:9158 questa policy autorizzava con `canEditApp()`, cioè con il permesso sui
 * contenuti: un utente assegnato a un'app poteva rifarne i layer. Ora serve `manage-layers`,
 * che hanno i ruoli che l'app la possiedono.
 */
class LayerPolicy extends AppStructurePolicy
{
    protected function permission(): string
    {
        return RolesAndPermissionsService::MANAGE_LAYERS;
    }
}
