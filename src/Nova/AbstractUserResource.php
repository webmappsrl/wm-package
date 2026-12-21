<?php

namespace Wm\WmPackage\Nova;

use Illuminate\Validation\Rules;
use Laravel\Nova\Fields\HasMany;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Fields\MorphToMany;
use Laravel\Nova\Fields\Password;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Filters\Filter;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Nova;
use Vyuldashev\NovaPermission\PermissionBooleanGroup;
use Vyuldashev\NovaPermission\RoleBooleanGroup;
use Wm\WmPackage\Models\App as AppModel;
use Wm\WmPackage\Models\Assignment;
use Wm\WmPackage\Nova\Fields\UserAvatar;
use Wm\WmPackage\Nova\Filters\AppFilter;
use Wm\WmPackage\Services\RolesAndPermissionsService;

abstract class AbstractUserResource extends Resource
{
    /**
     * The single value that should be used to represent the resource when being displayed.
     *
     * @var string
     */
    public static $title = 'name';

    /**
     * The columns that should be searched.
     *
     * @var array
     */
    public static $search = [
        'id',
        'name',
        'email',
    ];

    /**
     * I permessi diretti arrivano con l'utente: la colonna che li mostra serve solo dove
     * righe residue esistono, e senza questo le cercherebbe una query per riga (oc:9158).
     *
     * @var array
     */
    public static $with = ['permissions'];

    /**
     * Get the fields displayed by the resource.
     *
     * @return array
     */
    public function fields(NovaRequest $request)
    {
        return [
            ID::make()->sortable(),

            UserAvatar::make()->maxWidth(50),

            Text::make(__('Name'), 'name')
                ->sortable()
                ->rules('required', 'max:255'),

            Text::make(__('Surname'), 'surname')
                ->sortable()
                ->rules('nullable', 'max:255'),

            Text::make(__('Email'), 'email')
                ->sortable()
                ->rules('required', 'email', 'max:254')
                ->creationRules('unique:users,email')
                ->updateRules('unique:users,email,{{resourceId}}'),

            Password::make(__('Password'), 'password')
                ->onlyOnForms()
                ->creationRules('required', Rules\Password::defaults())
                ->updateRules('nullable', Rules\Password::defaults()),
            ...array_filter([$this->getAppFieldForIndex()]),
            RoleBooleanGroup::make(__('Roles'), 'roles')
                ->readonly(fn (NovaRequest $request) => ! RolesAndPermissionsService::allowsUser($request->user()))
                ->fillUsing(function (NovaRequest $request, $model, $attribute, $requestAttribute) {
                    if (! RolesAndPermissionsService::allowsUser($request->user())) {
                        return;
                    }

                    if (! $request->exists($requestAttribute)) {
                        return;
                    }

                    $decoded = json_decode($request[$requestAttribute], true);
                    if (! is_array($decoded)) {
                        return;
                    }

                    $roles = collect($decoded)
                        ->filter(fn ($value) => $value)
                        ->keys();

                    if ($request->user()->id === $model->id && $model->hasRole('Administrator')) {
                        $roles = $roles->merge(['Administrator'])->unique();
                    }

                    // L'app su cui valgono i ruoli di contenuto (oc:9209). Dove lo shard ne ha
                    // una sola il campo non c'è e `syncRoles` la deduce; dove sono più di una
                    // arriva da qui, e senza di essa la scrittura si ferma invece di
                    // scegliere al posto di chi sta assegnando.
                    $appId = $request->filled('role_app') ? (int) $request->input('role_app') : null;

                    $model->syncRoles($roles->toArray(), ...array_filter([$appId]));
                }),

            // Su quale app valgono i ruoli di contenuto appena spuntati (oc:9209).
            //
            // Compare solo dove le app sono più di una: dove ce n'è una sola non c'è niente da
            // scegliere, e chiederlo sarebbe un passo in più per arrivare all'unica risposta
            // possibile — è il difetto che questo ticket chiude, non uno da spostare altrove.
            //
            // Non vale per i ruoli che non restringono: `Administrator` ha ogni potere su ogni
            // app, e far scegliere un'app prometterebbe un limite che nessun codice applica.
            Select::make(__('App of the roles'), 'role_app')
                ->options(fn () => AppModel::query()->orderBy('name')->pluck('name', 'id')->all())
                ->displayUsingLabels()
                ->help(__('The apps whose content the selected roles apply to. Roles that are not limited to an app ignore this.'))
                ->onlyOnForms()
                ->canSee(fn () => AppModel::query()->count() > 1)
                ->fillUsing(fn () => null),
            // I permessi si danno con i ruoli, mai alla singola persona: è la regola del team, e
            // un permesso diretto sopravvive al ruolo che l'ha ispirato — resta addosso a chi lo
            // ha anche quando gli si cambia mestiere, e non si vede da nessuna parte se non qui
            // (oc:9158). Quindi questo campo non ne scrive più: è di sola lettura, e compare solo
            // dove righe dirette esistono già, come residuo da togliere. Dove non ce ne sono —
            // forestas, oggi — la colonna sparisce dalla lista e dalla scheda.
            PermissionBooleanGroup::make(__('Permissions'), 'permissions')
                ->readonly()
                ->canSee(fn () => $this->resource?->exists && $this->resource->getDirectPermissions()->isNotEmpty())
                ->fillUsing(fn () => null),

            // Le stesse app, nella lista: un `MorphToMany` sull'index non c'è, e senza questa
            // La coppia ruolo-app, nella lista: dove un ruolo vale si vede da qui, senza
            // aprire gli utenti uno per uno (oc:9209). Un ruolo che non restringe si mostra
            // senza app, perché un'app non ce l'ha.
            Text::make(__('Roles'), fn () => $this->rolesWithAppsLabel())
                ->onlyOnIndex()
                ->canSee(fn (NovaRequest $request) => $request->user()?->can(RolesAndPermissionsService::MANAGE_ASSIGNMENTS) ?? false),

            HasMany::make(__('UGC POIs'), 'ugc_pois', static::ugcPoiResource())
                ->onlyOnDetail()
                ->canSee(fn (NovaRequest $request) => optional($request->user())->hasRole('Administrator')),
            HasMany::make(__('UGC Tracks'), 'ugc_tracks', static::ugcTrackResource())
                ->onlyOnDetail()
                ->canSee(fn (NovaRequest $request) => optional($request->user())->hasRole('Administrator')),
        ];
    }

    /**
     * La Resource con cui si aprono i POI UGC dell'utente.
     *
     * Qui c'era `App\Nova\UgcPoi`, cioe' la Resource di uno shard: il package non puo'
     * nominare una classe che nei suoi test e in un altro shard non esiste — chi non ce l'aveva
     * vedeva la scheda utente andare in errore. Il valore di riserva e' la Resource del package;
     * uno shard che ne ha una propria ridefinisce questo metodo e la mostra al posto suo.
     *
     * @return class-string
     */
    protected static function ugcPoiResource(): string
    {
        return class_exists(\App\Nova\UgcPoi::class) ? \App\Nova\UgcPoi::class : UgcPoi::class;
    }

    /**
     * La Resource con cui si aprono le app assegnate all'utente. Vedi `ugcPoiResource()`:
     * stessa ragione, il package non può nominare una classe che in uno shard può non esistere.
     *
     * @return class-string
     */
    protected static function appResource(): string
    {
        return class_exists(\App\Nova\App::class) ? \App\Nova\App::class : App::class;
    }

    /**
     * La Resource con cui si aprono le tracce UGC dell'utente. Vedi `ugcPoiResource()`.
     *
     * @return class-string
     */
    protected static function ugcTrackResource(): string
    {
        return class_exists(\App\Nova\UgcTrack::class) ? \App\Nova\UgcTrack::class : UgcTrack::class;
    }

    /**
     * Get the filters available for the resource.
     *
     * @return array<int, Filter>
     */
    public function filters(NovaRequest $request): array
    {
        return [
            new AppFilter,
        ];
    }

    /**
     * Nasconde l'azione "Impersonate" dalla pagina Detail: cliccarla da lì attiva un bug noto e mai
     * risolto di Laravel Nova (redirect al login per token CSRF stantio nel meta tag della SPA — non
     * rinfrescato durante la navigazione client-side, vedi docs/features/8231-aggiungere-impersonate/
     * e laravel/nova-issues#5773, #6082). Dall'Index l'azione resta disponibile: lì il problema non si
     * presenta perché la pagina viene sempre caricata "fresca".
     */
    public function authorizedToImpersonate(NovaRequest $request): bool
    {
        if ($request->isResourceDetailRequest()) {
            return false;
        }

        return parent::authorizedToImpersonate($request);
    }

    /**
     * Restituisce un array di ID delle app associate all'utente attraverso i UGC.
     * La relazione è indiretta: utente -> UGC (ugc_pois/ugc_tracks) -> app
     *
     * @return array<int>
     */
    protected function getApps(): array
    {
        $apps = collect();

        // App da ugcPois
        if ($this->ugcPois) {
            $apps = $apps->merge($this->ugcPois->pluck('app')->filter());
        }

        // App da ugcTracks
        if ($this->ugcTracks) {
            $apps = $apps->merge($this->ugcTracks->pluck('app')->filter());
        }

        // Rimuovi duplicati e restituisci array di ID
        return $apps->unique('id')->pluck('id')->toArray();
    }

    /**
     * Restituisce il campo app per l'index se esistono più app.
     * La relazione è indiretta: utente -> UGC (ugc_pois/ugc_tracks) -> app
     */
    protected function getAppFieldForIndex(): ?Text
    {
        $appCount = AppModel::count();

        if ($appCount > 1) {
            return Text::make(__('App'), function () {
                $appIds = $this->getApps();

                if (empty($appIds)) {
                    return '';
                }

                // Carica le app per ottenere i nomi
                $apps = AppModel::whereIn('id', $appIds)->get();

                // Genera link cliccabili per ogni app
                $links = $apps->map(function ($app) {
                    $url = Nova::url('/resources/apps/'.$app->id);

                    return '<a href="'.$url.'" class="link-default">'.$app->name.'</a>';
                });

                return $links->join(', ');
            })
                ->onlyOnIndex()
                ->sortable(false)
                ->asHtml();
        }

        return null;
    }
}
