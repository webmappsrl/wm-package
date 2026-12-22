<?php

namespace Wm\WmPackage\Nova\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Laravel\Nova\Http\Requests\NovaRequest;

/**
 * Limita la lista di una Resource alle app su cui l'utente può lavorare (oc:9158).
 *
 * Esisteva due volte con lo stesso corpo, in `AbstractEcResource` e in `Nova\Layer`, e la
 * seconda copia è rimasta indietro quando la prima è passata alle assegnazioni: i Layer
 * sparivano dalla lista di un utente che poteva aprirli. Da qui in poi il filtro è uno solo.
 *
 * Gli UGC non lo usano: `AbstractUgcResource` resta su `ownedAppIds()`, perché l'assegnazione
 * riguarda i contenuti editoriali e non quelli caricati dagli utenti.
 */
trait ScopedToEditableApps
{
    /**
     * @param  Builder  $query
     * @return Builder
     */
    public static function indexQuery(NovaRequest $request, $query)
    {
        $user = Auth::user();

        if ($user && ! $user->hasRole('Administrator')) {
            $table = $query->getModel()->getTable();
            if (Schema::hasColumn($table, 'app_id')) {
                // Le app in cui quell'utente ha **questo** permesso, più quelle di cui è
                // owner. Senza il permesso nella domanda, chiunque abbia un ruolo qualsiasi
                // vedrebbe tutto: un `Sus` compreso (oc:9209).
                return $query->whereIn('app_id', $user->editableAppIds(static::editPermission()));
            }
        }

        return $query;
    }

    /**
     * Il permesso che questa Resource richiede sui propri contenuti.
     *
     * Non si ricava dal modello: la corrispondenza fra una Resource e il suo permesso è una
     * scelta, e le Resource che montano questo trait la dichiarano. Una che non lo fa si
     * ferma qui, invece di non filtrare niente senza dirlo.
     */
    public static function editPermission(): string
    {
        throw new \LogicException(static::class.' usa ScopedToEditableApps ma non dichiara '
            .'editPermission(): senza, la lista non saprebbe su quale permesso restringere.');
    }
}
