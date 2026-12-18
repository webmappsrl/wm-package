<?php

namespace Wm\WmPackage\Nova\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Laravel\Nova\Filters\Filter;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Nova\Report as ReportResource;
use Wm\WmPackage\Policies\ReportPolicy;

/**
 * Filtro per form delle segnalazioni (oc:9129): un `report_form` può avere più form (sentieri,
 * itinerari, cammini) e in Nova le loro segnalazioni vanno distinte.
 *
 * Le opzioni sono i `form_id` delle segnalazioni che l'utente può vedere (`ReportPolicy::readableAppIds()`,
 * come gli altri due filtri), con la label tradotta dell'istantanea `form_schema` della
 * segnalazione più recente di quel form. Il filtro e la colonna «Form» dell'index compaiono solo
 * con almeno due form distinti (`isUseful()`): con uno solo non distinguono niente.
 */
class ReportFormFilter extends Filter
{
    /** Chiave degli attributi della richiesta dove si memorizzano le opzioni. */
    public const REQUEST_CACHE_KEY = 'wm-package.report_form_options';

    /**
     * `Filter::name()` non traduce `$name`: si ridefinisce il metodo.
     */
    public function name()
    {
        return __('Form');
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

        return $query->where('form_id', $value);
    }

    /**
     * @return array<string, string> etichetta → `form_id`
     */
    public function options(Request $request)
    {
        return self::formOptions($request);
    }

    /**
     * Se fra le segnalazioni visibili all'utente ci sono almeno due form distinti.
     */
    public static function isUseful(Request $request): bool
    {
        return count(self::formOptions($request)) >= 2;
    }

    /**
     * Le opzioni, calcolate una volta per richiesta: la Resource chiede `isUseful()` per ogni riga
     * dell'index, e senza memoria sarebbe una query per riga.
     *
     * @return array<string, string>
     */
    public static function formOptions(Request $request): array
    {
        if (! $request->attributes->has(self::REQUEST_CACHE_KEY)) {
            $request->attributes->set(self::REQUEST_CACHE_KEY, self::computeOptions($request));
        }

        return $request->attributes->get(self::REQUEST_CACHE_KEY);
    }

    /**
     * @return array<string, string>
     */
    private static function computeOptions(Request $request): array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return [];
        }

        $appIds = ReportPolicy::readableAppIds($user);

        // la segnalazione più recente di ogni form: la sua istantanea dà la label attuale
        $latestIds = Report::query()
            ->when($appIds !== null, fn ($query) => $query->whereIn('app_id', $appIds))
            ->groupBy('form_id')
            ->selectRaw('max(id) as id')
            ->pluck('id');

        $labels = Report::query()
            ->whereIn('id', $latestIds)
            ->orderBy('form_id')
            ->get(['id', 'form_id', 'form_schema'])
            ->mapWithKeys(fn (Report $report) => [$report->form_id => ReportResource::formLabel($report)]);

        // due form con la stessa label sarebbero una voce sola: lì si aggiunge il form_id
        $counts = array_count_values($labels->all());

        return $labels
            // un form_id numerico diventa una chiave intera dell'array: si riporta a stringa
            ->mapWithKeys(fn (string $label, int|string $formId) => [($counts[$label] > 1 ? "$label ($formId)" : $label) => (string) $formId])
            ->all();
    }
}
