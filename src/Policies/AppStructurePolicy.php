<?php

namespace Wm\WmPackage\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Policies\Concerns\AuthorizesViaBypassRoles;

/**
 * La struttura di un'app — i suoi layer, le sue feature collection — non è il suo contenuto
 * (oc:9158).
 *
 * Un layer decide quali contenuti l'app mostra e come li raggruppa: cambiarlo cambia l'app per
 * tutti quelli che la usano, mentre modificare una traccia cambia una traccia. Per questo la
 * governa chi possiede l'app, con il permesso di quel modello, e non chi ne lavora i contenuti su
 * assegnazione: un `EcEditor` modifica tracce e POI delle app a cui è assegnato, e lì si ferma.
 *
 * Il permesso dice **cosa**, l'app dice **dove**, come in `User::canEditApp()`: senza l'AND, chi
 * possiede l'app A governerebbe i layer dell'app B sullo stesso shard. L'`Administrator` passa
 * dal `before()` del trait, come in ogni altra policy del package.
 *
 * Vale per ogni shard: il ruolo `EcEditor` è del package, e con lui questa regola.
 */
abstract class AppStructurePolicy
{
    use AuthorizesViaBypassRoles;
    use HandlesAuthorization;

    /**
     * @param  object|null  $model  un `Layer` o una `FeatureCollection`: hanno in comune
     *                              l'`app_id`, non una classe base
     */
    /**
     * Il permesso che governa il modello: lo dichiara la sottoclasse, uno per modello (oc:9158).
     */
    abstract protected function permission(): string;

    protected function governs(User $user, ?object $model = null): bool
    {
        if (! $user->can($this->permission())) {
            return false;
        }

        if ($model === null) {
            return App::where('user_id', $user->id)->exists();
        }

        return $user->ownsApp($model->app_id);
    }

    public function viewAny(User $user): bool
    {
        return $this->governs($user);
    }

    public function view(User $user, object $model): bool
    {
        return $this->governs($user, $model);
    }

    public function create(User $user): bool
    {
        return $this->governs($user);
    }

    public function update(User $user, object $model): bool
    {
        return $this->governs($user, $model);
    }

    public function delete(User $user, object $model): bool
    {
        return $this->governs($user, $model);
    }

    public function restore(User $user, object $model): bool
    {
        return $this->governs($user, $model);
    }

    public function forceDelete(User $user, object $model): bool
    {
        return false;
    }

    public function replicate(User $user, object $model): bool
    {
        return $this->governs($user, $model);
    }
}
