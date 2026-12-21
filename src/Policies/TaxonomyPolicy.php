<?php

namespace Wm\WmPackage\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Wm\WmPackage\Policies\Concerns\AuthorizesViaBypassRoles;
use Wm\WmPackage\Services\RolesAndPermissionsService;

/**
 * Le tassonomie classificano i contenuti di tutte le app: `view-taxonomies` apre la sezione,
 * e la scrittura resta all'`Administrator` (oc:9158).
 *
 * Non hanno un `app_id`: un tipo di POI o un'attività valgono per l'intero shard, quindi qui
 * manca il «dove» che le altre policy chiedono insieme al permesso. Per questo non le vede chi
 * lavora sui contenuti di un'app sola — un `EcEditor` usa le classificazioni, non le apre —
 * mentre `Administrator` ed `Editor` sì.
 *
 * Il permesso è di sola lettura, e il nome lo dice: chi può cambiarle non cambia con oc:9158.
 * Restava all'`Administrator` da prima, con un test del package che lo verifica sui termini,
 * e il ticket chiedeva solo di togliere la sezione all'`EcEditor`. Il giorno che la scrittura
 * dovrà passare a un ruolo diverso servirà un secondo permesso, non un `hasRole()` in più.
 *
 * Un permesso solo per tutte le famiglie, e non uno per modello come per tracce, POI, layer e
 * feature collection: il criterio è che un permesso si spezza quando esiste un ruolo che ne
 * vuole solo metà, e nessun ruolo chiede oggi di separare i Temi dalle Attività.
 */
class TaxonomyPolicy
{
    use AuthorizesViaBypassRoles;
    use HandlesAuthorization;

    protected function governs(User $user): bool
    {
        return $user->can(RolesAndPermissionsService::VIEW_TAXONOMIES);
    }

    /**
     * Chi scrive: l'`Administrator`, come prima di oc:9158. L'`Editor` legge e non tocca.
     */
    protected function writes(User $user): bool
    {
        return $user->hasRole('Administrator');
    }

    public function viewAny(User $user): bool
    {
        return $this->governs($user);
    }

    public function view(User $user, object $model): bool
    {
        return $this->governs($user);
    }

    public function create(User $user): bool
    {
        return $this->writes($user);
    }

    public function update(User $user, object $model): bool
    {
        return $this->writes($user);
    }

    public function delete(User $user, object $model): bool
    {
        return $this->writes($user);
    }

    public function restore(User $user, object $model): bool
    {
        return $this->writes($user);
    }

    public function forceDelete(User $user, object $model): bool
    {
        return false;
    }
}
