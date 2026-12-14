<?php

namespace Wm\WmPackage\Nova\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Laravel\Nova\Filters\Filter;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Nova\Report as ReportResource;
use Wm\WmPackage\Policies\ReportPolicy;

/**
 * Filtro per sentiero delle segnalazioni (oc:9129, R6).
 *
 * Le opzioni sono solo i sentieri che hanno almeno una segnalazione: l'elenco
 * di tutte le EcTrack di uno shard sarebbe lungo centinaia di voci, quasi
 * tutte inutili qui. Per chi non è Administrator contano solo le
 * segnalazioni delle App che ReportPolicy gli concede.
 *
 * Il riferimento è polimorfico: il filtro guarda le segnalazioni con
 * `reportable_type` uguale al tipo della traccia (`getMorphClass()` del modello
 * dell'alias `ec_track`, cioè `ec_track_model`) e ne usa `reportable_id`. Resta un filtro per sentiero: i
 * POI sarebbero un elenco diverso, e un filtro unico mescolerebbe gli id.
 */
class ReportEcTrackFilter extends Filter
{
    /**
     * `Filter::name()` non traduce `$name`: si ridefinisce il metodo.
     */
    public function name()
    {
        return __('Trail');
    }

    /**
     * @param  Builder  $query
     * @param  mixed  $value
     * @return Builder
     */
    public function apply(Request $request, $query, $value)
    {
        if (blank($value)) {
            return $query;
        }

        return $query->where('reportable_type', self::trackMorphClass())->where('reportable_id', $value);
    }

    /**
     * @return array<string, int>
     */
    public function options(Request $request)
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return [];
        }

        $trackModel = Report::reportableModelFor('ec_track') ?? EcTrack::class;
        $appIds = ReportPolicy::readableAppIds($user);
        $ids = Report::query()
            ->where('reportable_type', self::trackMorphClass())
            ->when($appIds !== null, fn ($query) => $query->whereIn('app_id', $appIds))
            ->distinct()
            ->pluck('reportable_id');

        return $trackModel::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            // l'id nell'etichetta: due sentieri con lo stesso nome sarebbero una voce sola
            ->mapWithKeys(function ($track) {
                $id = (int) $track->getKey();
                // il modello è una classe della config: getTranslations() c'è sulle tracce, non su Model
                $name = is_callable([$track, 'getTranslations']) ? call_user_func([$track, 'getTranslations'], 'name') : $track->getAttribute('name');

                return [trim((ReportResource::localized($name) ?? '').' (#'.$id.')') => $id];
            })
            ->all();
    }

    /**
     * Il tipo polimorfico salvato per le tracce: la stessa classe dell'alias `ec_track` che usa
     * ReportService.
     */
    private static function trackMorphClass(): string
    {
        $trackModel = Report::reportableModelFor('ec_track') ?? EcTrack::class;

        return (new $trackModel)->getMorphClass();
    }
}
