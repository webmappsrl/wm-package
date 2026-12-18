<?php

namespace Wm\WmPackage\Policies;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\User;

/**
 * Segnalazioni in Nova (oc:9129, R9): in sola lettura, nessuna creazione né
 * modifica per nessuno, Administrator compreso; solo l'Administrator cancella.
 *
 * La lettura dipende dall'interruttore `reports_enabled` delle App:
 * - l'Administrator vede tutte le segnalazioni, ma solo se almeno un'App ha
 *   le segnalazioni accese: altrimenti la Resource non compare;
 * - l'Editor, gestore di App (`apps.user_id`), vede solo le segnalazioni delle
 *   sue App con le segnalazioni accese, e nulla se non ne ha;
 * - tutti gli altri ruoli, Validator compreso, non le vedono: non c'è niente
 *   da validare e contengono dati personali.
 *
 * La stessa regola la usano `indexQuery()` della Resource e i filtri, tramite
 * {@see self::readableAppIds()}. Qui non si usa AuthorizesViaBypassRoles: il
 * suo `before()` concederebbe ai ruoli di bypass anche create, update e delete.
 */
class ReportPolicy
{
    public function viewAny(User $user): bool
    {
        $appIds = self::readableAppIds($user);

        return $appIds === null || $appIds->isNotEmpty();
    }

    public function view(User $user, Report $report): bool
    {
        $appIds = self::readableAppIds($user);

        return $appIds === null || $appIds->contains($report->app_id);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Report $report): bool
    {
        return false;
    }

    /**
     * La cancellazione porta via anche gli allegati: Nova cancella passando dal
     * modello, e il media library toglie i file all'evento `deleted`.
     */
    public function delete(User $user, Report $report): bool
    {
        return $user->hasRole('Administrator');
    }

    public function restore(User $user, Report $report): bool
    {
        return false;
    }

    public function forceDelete(User $user, Report $report): bool
    {
        return false;
    }

    /**
     * Le App di cui l'utente vede le segnalazioni: null vuol dire tutte
     * (Administrator, con almeno un'App accesa), una collection vuota nessuna.
     *
     * @return Collection<int, int>|null
     */
    public static function readableAppIds(User $user): ?Collection
    {
        if ($user->hasRole('Administrator')) {
            return self::appsWithReportsEnabled()->exists() ? null : collect();
        }

        if ($user->hasRole('Editor')) {
            return self::appsWithReportsEnabled()->where('user_id', $user->id)->pluck('id');
        }

        return collect();
    }

    /**
     * Le App con l'interruttore acceso. Il campo Boolean di Nova salva in
     * `properties` un booleano JSON, e il query builder confronta il valore
     * come jsonb (`("properties"->'reports_enabled')::jsonb = 'true'::jsonb`).
     *
     * @return Builder<App>
     */
    private static function appsWithReportsEnabled()
    {
        return App::query()->where('properties->reports_enabled', true);
    }
}
