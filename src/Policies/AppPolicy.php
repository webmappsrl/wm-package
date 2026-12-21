<?php

namespace Wm\WmPackage\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Wm\WmPackage\Policies\Concerns\AuthorizesViaBypassRoles;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Services\RolesAndPermissionsService;

class AppPolicy
{
    use AuthorizesViaBypassRoles;
    use HandlesAuthorization;

    /**
     * Create a new policy instance.
     *
     * @return void
     */
    public function __construct() {}

    public function create(User $user): bool
    {
        return RolesAndPermissionsService::allowsUser($user);
    }

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, App $model): bool
    {
        return true;
    }

    public function update(User $user, App $model): bool
    {
        // L'owner configura la propria app; agli altri serve il permesso (oc:9158). Prima
        // rispondeva true a chiunque entrasse in Nova.
        return $user->ownsApp($model->id) || $user->can('manage-assignments');
    }

    public function delete(User $user, App $model): bool
    {
        // Cancellare un'app porta via con sé la configurazione di un intero prodotto: resta
        // agli amministratori, che passano dal before().
        return false;
    }

    public function restore(User $user, App $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, App $model): bool
    {
        return false;
    }

    public function emulate(User $user, App $model): bool
    {
        return true;
    }

    /**
     * Assegnare un utente a questa app (oc:9158).
     *
     * Nova autorizza quando il metodo non c'è: senza questi tre, il campo degli utenti assegnati
     * sarebbe aperto a chiunque entri in Nova. Il controllo è su un permesso, non su un ruolo,
     * così uno shard può darlo a chi vuole senza toccare il package.
     *
     * `can()` e non `hasPermissionTo()`: il primo passa dai Gate e rispetta il `before()` degli
     * amministratori, il secondo guarda solo la tabella e lancia se il permesso non esiste.
     */
    public function attachAnyUser(User $user, App $model): bool
    {
        return $user->can('manage-assignments');
    }

    public function attachUser(User $user, App $model, $assigned): bool
    {
        return $user->can('manage-assignments');
    }

    public function detachUser(User $user, App $model, $assigned): bool
    {
        return $user->can('manage-assignments');
    }
}
