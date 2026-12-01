<?php

namespace Wm\WmPackage\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    use HandlesAuthorization;

    /**
     * Create a new policy instance.
     *
     * @return void
     */
    public function __construct() {}

    /**
     * Perform pre-authorization checks.
     *
     * @param  string  $ability
     * @return void|bool
     */
    public function before(User $user, $ability)
    {
        // checkPermissionTo() e non hasPermissionTo(): il permesso lo crea solo seedDatabase(), che
        // negli shard senza import GeoHub non parte mai. hasPermissionTo() lancerebbe
        // PermissionDoesNotExist e Nova andrebbe in 500 per ogni utente non Administrator (oc:9071).
        return $user->hasRole('Administrator') || $user->checkPermissionTo('manage roles and permissions');
    }

    public function viewAny(User $user): bool
    {

        return false;
    }

    public function view(User $user, Role $model): bool
    {

        return false;
    }

    public function create(User $user): bool
    {

        return false;
    }

    public function update(User $user, Role $model): bool
    {

        return false;
    }

    public function delete(User $user, Role $model): bool
    {

        return false;
    }

    public function restore(User $user, Role $model): bool
    {

        return false;
    }

    public function forceDelete(User $user, Role $model): bool
    {

        return false;
    }
}
