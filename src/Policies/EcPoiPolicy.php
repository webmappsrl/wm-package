<?php

namespace Wm\WmPackage\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Policies\Concerns\AuthorizesViaBypassRoles;
use Wm\WmPackage\Services\RolesAndPermissionsService;

class EcPoiPolicy
{
    use AuthorizesViaBypassRoles;
    use HandlesAuthorization;

    /**
     * Determine whether the user can view any models.
     *
     * @return Response|bool
     */
    public function viewAny(User $user)
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     *
     * @return Response|bool
     */
    public function view(User $user, EcPoi $ecPoi)
    {
        // Admins are handled by before(). Editor/Validator can view POIs of their own app(s).
        return $user->canEditApp($ecPoi->app_id, RolesAndPermissionsService::MANAGE_EC_POIS);
    }

    /**
     * Determine whether the user can create models.
     *
     * @return Response|bool
     */
    public function create(User $user)
    {
        return $user->can(RolesAndPermissionsService::MANAGE_EC_POIS);
    }

    /**
     * Chi può creare un POI partendo da una traccia (oc:9231): serve il permesso sui POI proprio
     * sull'app di quella traccia, perché il POI nasce lì.
     */
    public function createForTrack(User $user, EcTrack $track): bool
    {
        return $user->canEditApp($track->app_id, RolesAndPermissionsService::MANAGE_EC_POIS);
    }

    /**
     * Determine whether the user can update the model.
     *
     * @return Response|bool
     */
    public function update(User $user, EcPoi $ecPoi)
    {
        // Admins are handled by before(). Editor/Validator can update POIs of their own app(s).
        return $user->canEditApp($ecPoi->app_id, RolesAndPermissionsService::MANAGE_EC_POIS);
    }

    /**
     * Determine whether the user can delete the model.
     *
     * @return Response|bool
     */
    public function delete(User $user, EcPoi $ecPoi)
    {
        // Admins are handled by before(). Editor/Validator can delete POIs of their own app(s).
        return $user->ownsApp($ecPoi->app_id);
    }

    /**
     * Determine whether the user can restore the model.
     *
     * @return Response|bool
     */
    public function restore(User $user, EcPoi $ecPoi)
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     *
     * @return Response|bool
     */
    public function forceDelete(User $user, EcPoi $ecPoi)
    {
        return false;
    }
}
