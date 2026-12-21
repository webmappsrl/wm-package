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
                // Owner e assegnato insieme, senza che l'utente scelga un contesto.
                return $query->whereIn('app_id', $user->editableAppIds());
            }
        }

        return $query;
    }
}
