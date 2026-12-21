<?php

namespace Wm\WmPackage\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Policies\Concerns\AuthorizesViaBypassRoles;
use Wm\WmPackage\Services\RolesAndPermissionsService;

class EcTrackPolicy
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
    public function view(User $user, EcTrack $ecTrack)
    {
        // Admins are handled by before(). Editor/Validator can view Tracks of their own app(s).
        return $user->canEditApp($ecTrack->app_id, RolesAndPermissionsService::MANAGE_EC_TRACKS);
    }

    /**
     * Determine whether the user can create models.
     *
     * @return Response|bool
     */
    public function create(User $user)
    {
        return $user->can(RolesAndPermissionsService::MANAGE_EC_TRACKS);
    }

    /**
     * Determine whether the user can update the model.
     *
     * @return Response|bool
     */
    public function update(User $user, EcTrack $ecTrack)
    {
        // Admins are handled by before(). Editor/Validator can update Tracks of their own app(s).
        return $user->canEditApp($ecTrack->app_id, RolesAndPermissionsService::MANAGE_EC_TRACKS);
    }

    /**
     * Determine whether the user can delete the model.
     *
     * @return Response|bool
     */
    public function delete(User $user, EcTrack $ecTrack)
    {
        // Admins are handled by before(). Editor/Validator can delete Tracks of their own app(s).
        return $user->ownsApp($ecTrack->app_id);
    }

    /**
     * Determine whether the user can restore the model.
     *
     * @return Response|bool
     */
    public function restore(User $user, EcTrack $ecTrack)
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     *
     * @return Response|bool
     */
    public function forceDelete(User $user, EcTrack $ecTrack)
    {
        return false;
    }
}
