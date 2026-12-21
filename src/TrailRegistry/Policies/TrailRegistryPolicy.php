<?php

namespace Wm\WmPackage\TrailRegistry\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Chi vede e usa il Catasto in Nova: chi ha il permesso `access-trail-registry` (oc:9158),
 * in ogni shard che accende il dominio. Prima erano i ruoli Administrator ed Editor (oc:8700):
 * il permesso nasce assegnato a quei due, quindi il comportamento non cambia, ma ora uno shard
 * può darlo o toglierlo a un ruolo senza toccare il package.
 *
 * Serve una policy, non bastano gli authorizedTo*() delle Resource: senza
 * policy `authorizable()` e' falso e Nova non controlla detail, modifica e
 * download aperti per URL (`Authorizable::authorizeTo()`). Le Action con
 * `canRun()` saltano comunque l'autorizzazione della Resource
 * (`ActionModelCollection::filterForExecution()`): per questo `allows()` e'
 * pubblico, e le Action lo richiamano nel proprio `canRun()`.
 *
 * Perche' tre classi e non una: il Gate di Laravel toglie il nome della classe
 * dagli argomenti prima di chiamare la policy, quindi `create()` non puo'
 * sapere per quale modello viene chiamato. Questa base ha le regole comuni
 * (sola lettura, nessuna cancellazione) e una sottoclasse per modello
 * dichiara solo cio' che la distingue: TrailApplicationPolicy crea e modifica,
 * le altre due restano in sola lettura.
 *
 * Non va usata fuori da Nova: le API del Catasto non chiamano `can()` sui
 * suoi modelli, e non devono iniziare a farlo per effetto di questa regola.
 */
class TrailRegistryPolicy
{
    public const PERMISSION = 'access-trail-registry';

    /**
     * I ruoli a cui il permesso nasce assegnato. Serve alla migrazione e al seed, non al
     * controllo: a regime chi entra nel Catasto lo dice il permesso, non questa lista.
     */
    public const ROLES = ['Administrator', 'Editor'];

    /**
     * L'unico punto in cui sta il controllo: Policy, Action e Resource degli
     * shard (forestas: le righe del registro) chiamano questo metodo.
     */
    public static function allows(?Authenticatable $user): bool
    {
        return $user !== null
            // PHPStan crede che Authenticatable abbia can() (trait Spatie visto dall'analisi);
            // a runtime l'utente puo' non averlo, quindi il controllo resta.
            && method_exists($user, 'can') // @phpstan-ignore function.alreadyNarrowedType
            && $user->can(self::PERMISSION);
    }

    public function viewAny(Authenticatable $user): bool
    {
        return static::allows($user);
    }

    public function view(Authenticatable $user, Model $model): bool
    {
        return static::allows($user);
    }

    /**
     * Di base niente si crea da Nova: codici e anomalie li scrivono il service
     * e l'import. Le istanze lo ridefiniscono.
     */
    public function create(Authenticatable $user): bool
    {
        return false;
    }

    /**
     * Di base niente si modifica da Nova. Le istanze lo ridefiniscono.
     */
    public function update(Authenticatable $user, Model $model): bool
    {
        return false;
    }

    public function delete(Authenticatable $user, Model $model): bool
    {
        return false;
    }

    public function restore(Authenticatable $user, Model $model): bool
    {
        return false;
    }

    public function forceDelete(Authenticatable $user, Model $model): bool
    {
        return false;
    }

    public function replicate(Authenticatable $user, Model $model): bool
    {
        return false;
    }

    public function runAction(Authenticatable $user, Model $model): bool
    {
        return static::allows($user);
    }

    public function runDestructiveAction(Authenticatable $user, Model $model): bool
    {
        return static::allows($user);
    }
}
