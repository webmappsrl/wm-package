<?php

namespace Wm\WmPackage\Policies;

use Illuminate\Auth\Access\HandlesAuthorization;
use Wm\WmPackage\Policies\Concerns\AuthorizesViaBypassRoles;
use Wm\WmPackage\Models\User;

/**
 * Chi può vedere e modificare le schede utente (oc:9158).
 *
 * Prima di questo lavoro la policy esisteva ma non era registrata da nessuna parte, e Nova,
 * quando una policy manca, autorizza: chiunque entrasse in Nova poteva aprire e modificare la
 * scheda di chiunque altro. Registrarla toglie un accesso, ed è l'unico punto del ticket che
 * lo fa: va provato su ogni shard prima del rilascio.
 *
 * La regola è una sola: ciascuno vede e modifica sé stesso; per gli altri serve il permesso.
 */
class UserPolicy
{
    use AuthorizesViaBypassRoles;
    use HandlesAuthorization;

    /**
     * Create a new policy instance.
     *
     * @return void
     */
    public function __construct() {}

    public function viewAny(User $user): bool
    {
        // Sempre vero: la lista esiste anche per chi può vedere solo sé stesso, e cosa ci
        // compare lo decide l'indexQuery della Resource, non questo metodo.
        return true;
    }

    public function view(User $user, User $model): bool
    {
        return $user->can('view_user') || $user->id === $model->id;
    }

    public function create(User $user): bool
    {
        return $user->can('create_user');
    }

    public function update(User $user, User $model): bool
    {
        return $user->can('edit_user') || $user->id === $model->id;
    }

    public function delete(User $user, User $model): bool
    {
        // Mai sé stessi: un utente che si cancella da solo lascia i suoi contenuti senza autore.
        return $user->can('delete_user') && $user->id !== $model->id;
    }

    public function restore(User $user, User $model): bool
    {
        return $user->can('delete_user');
    }

    public function forceDelete(User $user, User $model): bool
    {
        return $user->can('delete_user');
    }

    public function emulate(User $user, User $model): bool
    {
        // Il ruolo qui era 'Admin', che non esiste: in questi shard si chiama 'Administrator',
        // quindi il metodo rispondeva sempre false. Oggi passa dal before() del trait.
        return $user->hasRole('Administrator') && $user->id !== $model->id;
    }

    /**
     * Assegnare questo utente a un'app, dalla sua scheda (oc:9158).
     *
     * Gli stessi tre metodi stanno su `AppPolicy`, perché l'operazione si può fare dai due lati
     * e Nova guarda la policy del lato da cui parte: dichiararli solo di là lascerebbe aperta
     * la scheda utente.
     */
    public function attachAnyApp(User $user, User $model): bool
    {
        return $user->can('manage-assignments');
    }

    public function attachApp(User $user, User $model, $app): bool
    {
        return $user->can('manage-assignments');
    }

    public function detachApp(User $user, User $model, $app): bool
    {
        return $user->can('manage-assignments');
    }
}
