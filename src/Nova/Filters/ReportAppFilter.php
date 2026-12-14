<?php

namespace Wm\WmPackage\Nova\Filters;

use Illuminate\Http\Request;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Policies\ReportPolicy;

/**
 * Filtro per App delle segnalazioni (oc:9129, R9).
 *
 * Le segnalazioni hanno la colonna `app_id` come gli UGC: `apply()` è quello
 * di AppFilter. Le opzioni invece seguono ReportPolicy: tutte le App per
 * l'Administrator, per l'Editor solo le sue con le segnalazioni accese. La
 * classe a sé tiene distinta anche la chiave del filtro nella query string di
 * Nova.
 */
class ReportAppFilter extends AppFilter
{
    /**
     * @return array<string, int>
     */
    public function options(Request $request)
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return [];
        }

        $appIds = ReportPolicy::readableAppIds($user);
        $apps = $appIds === null ? App::query() : App::query()->whereIn('id', $appIds);

        return $apps->pluck('id', 'name')->toArray();
    }
}
