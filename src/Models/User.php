<?php

namespace Wm\WmPackage\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use ChristianKuri\LaravelFavorite\Traits\Favoriteability;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Laravel\Nova\Auth\Impersonatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;
use Tymon\JWTAuth\Contracts\JWTSubject;
use Wm\WmPackage\Nova\Filters\AppFilter;
use Wm\WmPackage\Services\RolesAndPermissionsService;
use Wm\WmPackage\Services\RolesPerAppBackfillService;
use Wm\WmPackage\Traits\HasPackageFactory;

/**
 * Undocumented class
 *
 * @property string $name
 * @property string $email
 * @property array $sku
 * @property Carbon $last_login_at
 */
class User extends Authenticatable implements HasMedia, JWTSubject
{
    use Favoriteability, HasApiTokens, HasPackageFactory, Impersonatable, InteractsWithMedia, Notifiable;

    // I quattro metodi di spatie che oc:9209 riscrive restano raggiungibili con un altro nome:
    // gli override qui sotto decidono su quale app agire e poi chiamano questi.
    use HasRoles {
        roles as protected spatieRoles;
        permissions as protected spatiePermissions;
        assignRole as protected spatieAssignRole;
        removeRole as protected spatieRemoveRole;
        givePermissionTo as protected spatieGivePermissionTo;
        revokePermissionTo as protected spatieRevokePermissionTo;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name',
        'surname',
        'email',
        'password',
        'app_id',
        'properties',
    ];

    protected $guard_name = 'web';

    public const AVATAR_CONVERSION_SIZE = 150;

    // Naming coerente con MediaService::getMediaConversionNameByWidthAndHeight()
    // (usato per le gallerie EcTrack/EcPoi: "thumbnail_{width}_{height}") — stessa
    // convenzione, dimensione nel nome, senza però dipendere da quella classe.
    public const AVATAR_CONVERSION_NAME = 'avatar_'.self::AVATAR_CONVERSION_SIZE.'_'.self::AVATAR_CONVERSION_SIZE;

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'properties' => 'array',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array
     */
    protected $appends = ['geopass', 'avatar_url'];

    public function apps(): HasMany
    {
        return $this->hasMany(App::class);
    }

    public function ecTracks(): HasMany
    {
        return $this->hasMany(EcTrack::class);
    }

    public function ugc_pois(): HasMany
    {
        return $this->hasMany(UgcPoi::class);
    }

    public function ecPois()
    {
        return $this->hasMany(EcPoi::class);
    }

    public function layers(): HasMany
    {
        return $this->hasMany(Layer::class);
    }

    public function ugc_tracks(): HasMany
    {
        return $this->hasMany(UgcTrack::class);
    }

    /**
     * Limit users to those who own at least one UGC POI or UGC track for the given app.
     * Used by {@see AppFilter} when the table has no `app_id` column.
     * From a query builder: `Model::query()->getAppsFromUgc($appId)`.
     */
    public function scopeGetAppsFromUgc(Builder $query, mixed $appId): Builder
    {
        if (blank($appId)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($appId) {
            $q->whereHas('ugc_pois', fn (Builder $pois) => $pois->where('app_id', $appId))
                ->orWhereHas('ugc_tracks', fn (Builder $tracks) => $tracks->where('app_id', $appId));
        });
    }

    public function taxonomy_targets(): HasMany
    {
        return $this->hasMany(TaxonomyTarget::class);
    }

    public function downloadableEcTracks(): BelongsToMany
    {
        return $this->belongsToMany(EcTrack::class, 'downloadable_ec_track_user');
    }

    /**
     * Get the identifier that will be stored in the subject claim of the JWT.
     *
     * @return mixed
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     */
    public function getJWTCustomClaims(): array
    {
        return [];
    }

    /**
     * Get the current logged User
     */
    public static function getLoggedUser(): ?self
    {
        return isset(auth()->user()->id)
            ? self::find(auth()->user()->id)
            : null;
    }

    /**
     * defines the default roles of this app
     *
     * @param  User|null  $user
     */
    public static function isInDefaultRoles(self $user)
    {
        if ($user->hasRole('Author') || $user->hasRole('Contributor')) {
            return true;
        }

        return false;
    }

    /**
     * defines whether at least one app associated to the user has Dashboard show true or not
     *
     * @param  User|null  $user
     */
    public function hasDashboardShow($app_id = null)
    {
        $apps = $this->apps;
        $result = false;

        if ($app_id) {
            foreach ($apps as $app) {
                if ($app->id == $app_id) {
                    if ($app->dashboard_show == true) {
                        $result = true;
                    }
                }
            }

            return $result;
        }

        foreach ($apps as $app) {
            if ($app->dashboard_show == true) {
                $result = true;
            }
        }

        return $result;
    }

    /**
     * defines whether at least one app associated to the user has Classification show true or not
     *
     * @param  User|null  $user
     */
    public function hasClassificationShow($app_id = null)
    {
        $apps = $this->apps;
        $result = false;

        if ($app_id) {
            foreach ($apps as $app) {
                if ($app->id == $app_id) {
                    if ($app->classification_show == true) {
                        $result = true;
                    }
                }
            }

            return $result;
        }

        foreach ($apps as $app) {
            if ($app->classification_show == true) {
                $result = true;
            }
        }

        return $result;
    }

    /**
     * defines whether at least one app owned by the user has UGC registration
     * enabled (auth_show_at_startup AND geolocation_record_enable both true)
     *
     * @param  int|null  $app_id  limit the check to a single owned app
     */
    public function hasUgcEnabled(?int $app_id = null): bool
    {
        $apps = $this->apps;
        $result = false;

        if ($app_id) {
            foreach ($apps as $app) {
                if ($app->id == $app_id) {
                    if ($app->auth_show_at_startup == true && $app->geolocation_record_enable == true) {
                        $result = true;
                    }
                }
            }

            return $result;
        }

        foreach ($apps as $app) {
            if ($app->auth_show_at_startup == true && $app->geolocation_record_enable == true) {
                $result = true;
            }
        }

        return $result;
    }

    /**
     * IDs of the apps owned by the user (via the `apps.user_id` "author" relation).
     */
    public function ownedAppIds(): Collection
    {
        return $this->apps->pluck('id');
    }

    /**
     * Whether the user owns the app with the given id (via the `apps.user_id` "author" relation).
     */
    public function ownsApp(?int $appId): bool
    {
        return $this->ownedAppIds()->contains($appId);
    }


    /* ---------------------------------------------------------------------------------------
     | Un ruolo vale su un'app (oc:9209)
     |
     | Tre regole, e la terza è quella che si dimentica:
     |
     | 1. Una domanda che non nomina un'app — `hasRole()`, `can()` — significa «su almeno
     |    un'app». È il senso che quelle domande hanno sempre avuto: 78 controlli nel package
     |    le fanno, e nessuno di loro vuole sapere di un'app in particolare.
     | 2. Una domanda su un'app precisa la nomina, e passa da una query. Mai impostando il
     |    contesto: Nova chiama le policy una volta per riga, e un contesto lasciato lì
     |    condizionerebbe tutto quello che viene dopo nella stessa richiesta.
     | 3. Una **scrittura** ha sempre un'app. Dove lo shard ne ha una sola si deduce; dove ne
     |    ha molte va detta; se non c'è modo di saperla, si fallisce invece di indovinare.
     --------------------------------------------------------------------------------------- */

    /**
     * I ruoli: senza contesto, quelli di ogni app.
     *
     * Spatie filtra sempre per l'app corrente, e con nessuna app corrente non trova niente:
     * fuori da una richiesta — comandi, job, test — ogni `can()` tornerebbe falso in silenzio.
     * Qui invece nessun contesto vuol dire «non mi interessa l'app», e i ruoli sono tutti.
     *
     * `distinct()` perché chi ha lo stesso ruolo su due app lo prenderebbe due volte.
     */
    public function roles(): MorphToMany
    {
        if (getPermissionsTeamId() !== null) {
            return $this->spatieRoles();
        }

        return $this->morphToMany(
            config('permission.models.role'),
            'model',
            config('permission.table_names.model_has_roles'),
            config('permission.column_names.model_morph_key'),
            app(PermissionRegistrar::class)->pivotRole
        )->distinct();
    }

    /**
     * I permessi diretti, con la stessa regola dei ruoli.
     *
     * Non se ne scrivono più da oc:9158 — i permessi si danno con i ruoli — ma dove righe
     * vecchie esistono devono restare visibili, altrimenti sparirebbero dalla scheda di Nova
     * che serve proprio a toglierle.
     */
    public function permissions(): MorphToMany
    {
        if (getPermissionsTeamId() !== null) {
            return $this->spatiePermissions();
        }

        return $this->morphToMany(
            config('permission.models.permission'),
            'model',
            config('permission.table_names.model_has_permissions'),
            config('permission.column_names.model_morph_key'),
            app(PermissionRegistrar::class)->pivotPermission
        )->distinct();
    }

    /**
     * Un permesso dato direttamente a una persona, senza passare da un ruolo.
     *
     * Vale la stessa regola dei ruoli (oc:9209): un permesso sui contenuti vale per un'app, e
     * `model_has_permissions` ha la stessa colonna obbligatoria. Senza questo, spatie
     * scriverebbe il contesto corrente — nullo fuori da una richiesta — su una colonna che
     * non ammette nulli.
     *
     * L'app si passa come ultimo argomento, come in `assignRole`.
     */
    public function givePermissionTo(...$permissions): static
    {
        $appId = null;
        $last = end($permissions);

        if (is_int($last)) {
            $appId = (int) array_pop($permissions);
        }

        // `givePermissionTo` accetta sia più argomenti sia un array solo: come in `assignRole`,
        // si appiattisce prima di guardare un permesso per volta.
        foreach (collect($permissions)->flatten() as $permission) {
            $this->withAppContext(
                $this->appIdForPermission($permission, $appId),
                fn () => $this->spatieGivePermissionTo($permission)
            );
        }

        return $this;
    }

    /**
     * Toglie un permesso diretto su tutte le app in cui è scritto.
     *
     * Come `removeRole`: si toglie quello che c'è, non quello che c'è nel contesto corrente,
     * perché chi revoca un permesso vuole che la persona non ce l'abbia più da nessuna parte.
     */
    public function revokePermissionTo($permission): static
    {
        $permissionClass = app(PermissionRegistrar::class)->getPermissionClass();
        $name = $permission instanceof \Spatie\Permission\Contracts\Permission
            ? $permission->name
            : (string) $permission;

        $ids = $permissionClass::where('name', $name)->pluck('id');

        DB::table(config('permission.table_names.model_has_permissions'))
            ->where(config('permission.column_names.model_morph_key'), $this->getKey())
            ->where('model_type', $this->getMorphClass())
            ->whereIn(app(PermissionRegistrar::class)->pivotPermission, $ids)
            ->delete();

        $this->unsetRelation('permissions');
        $this->forgetCachedPermissions();

        return $this;
    }

    /**
     * L'app per cui vale un permesso dato direttamente: la stessa regola dei ruoli.
     */
    public function appIdForPermission(mixed $permission, ?int $appId = null): int
    {
        $name = $permission instanceof \Spatie\Permission\Contracts\Permission
            ? $permission->name
            : (string) $permission;

        if (! str_starts_with($name, 'manage-')) {
            return App::ANY;
        }

        if ($appId !== null) {
            return $appId;
        }

        $apps = App::query()->pluck('id');

        if ($apps->isEmpty()) {
            return App::ANY;
        }

        throw_if($apps->count() !== 1, \InvalidArgumentException::class,
            'Il permesso ['.$name.'] vale sui contenuti di un\'app, quindi va dato dicendo '
            .'quale: lo shard ne ha '.$apps->count().'.');

        return (int) $apps->first();
    }

    /**
     * I ruoli con l'app per cui valgono, per la lista di Nova: «Editor (Sardegna Sentieri)».
     *
     * Un ruolo che non restringe si mostra senza app, perché un'app non ce l'ha: scriverne una
     * direbbe che vale solo lì. Ogni ruolo compare una volta sola, anche se la stessa persona
     * ce l'ha su più app: in quel caso le app stanno insieme, accanto al ruolo.
     */
    public function rolesWithAppsLabel(): string
    {
        $rows = DB::table(config('permission.table_names.model_has_roles').' as mhr')
            ->join(config('permission.table_names.roles').' as r', 'r.id', '=', 'mhr.'.app(PermissionRegistrar::class)->pivotRole)
            ->leftJoin('apps as a', 'a.id', '=', 'mhr.app_id')
            ->where('mhr.'.config('permission.column_names.model_morph_key'), $this->getKey())
            ->where('mhr.model_type', $this->getMorphClass())
            ->orderBy('r.name')
            ->get(['r.name as role', 'a.name as app']);

        return $rows->groupBy('role')
            ->map(function ($group, $role) {
                $apps = $group->pluck('app')->filter()->unique()->implode(', ');

                return $apps === '' ? $role : "{$role} ({$apps})";
            })
            ->implode(', ') ?: '—';
    }

    /**
     * Esegue qualcosa con un'app come contesto, e rimette com'era quando ha finito.
     *
     * Ripristina il **valore di prima**, non azzera: `syncRoles` di spatie chiama `assignRole`
     * e `removeRole`, che rientrano qui dentro, e azzerare lascerebbe la chiamata esterna a
     * lavorare senza contesto — cioè, per la regola 1, su tutte le app.
     */
    protected function withAppContext(int $appId, callable $callback): mixed
    {
        $previous = getPermissionsTeamId();
        setPermissionsTeamId($appId);
        $this->unsetRelation('roles')->unsetRelation('permissions');

        try {
            return $callback();
        } finally {
            setPermissionsTeamId($previous);
            $this->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    /**
     * Su quale app va scritto questo ruolo.
     *
     * Un ruolo che non restringe niente va su `App::ANY`: dire «Administrator sull'app 2»
     * suggerirebbe un limite che non c'è, e lo legherebbe a un'app che può sparire. Un ruolo
     * di contenuto vuole un'app vera — l'unica dello shard se ce n'è una sola, altrimenti
     * quella che gli viene detta.
     *
     * @throws \InvalidArgumentException se un ruolo di contenuto non ha un'app
     */
    public function appIdForRole(mixed $role, ?int $appId = null): int
    {
        if (! $this->roleRestrictsByApp($role)) {
            return App::ANY;
        }

        if ($appId !== null) {
            return $appId;
        }

        $apps = App::query()->pluck('id');

        // Nessuna app: il ruolo si registra senza restringere. Lo stato «zero app» appartiene
        // all'installazione, non all'autorizzazione — il seeder di uno shard nuovo crea
        // l'utente con il suo ruolo prima dell'app, e fermarsi qui lo farebbe fallire. Quando
        // l'app arriva, il ruolo vale su di essa perché è l'unica.
        if ($apps->isEmpty()) {
            return App::ANY;
        }

        throw_if($apps->count() !== 1, \InvalidArgumentException::class,
            'Il ruolo ['.$this->roleName($role).'] vale sui contenuti di un\'app, quindi va '
            .'assegnato dicendo quale: lo shard ne ha '.$apps->count().'.');

        return (int) $apps->first();
    }

    /**
     * Un ruolo restringe per app se porta almeno un permesso sui contenuti e non scavalca le
     * policy.
     *
     * `Administrator` ha tutti i permessi `manage-*`, ma `AuthorizesViaBypassRoles` gli dà
     * ogni cosa su ogni app senza guardare l'app: legarlo a una scriverebbe un limite che
     * nessun codice applica.
     */
    public function roleRestrictsByApp(mixed $role): bool
    {
        $name = $this->roleName($role);

        if (in_array($name, RolesPerAppBackfillService::bypassRoleNames(), true)) {
            return false;
        }

        $roleClass = app(PermissionRegistrar::class)->getRoleClass();

        return $roleClass::where('name', $name)
            ->first()
            ?->permissions
            ->contains(fn ($permission) => str_starts_with($permission->name, 'manage-'))
            ?? false;
    }

    protected function roleName(mixed $role): string
    {
        return is_string($role) ? $role : ($role->name ?? (string) $role);
    }

    /**
     * Assegna un ruolo, sull'app a cui appartiene.
     *
     * @param  int|null  $appId  l'app su cui il ruolo vale; serve solo per i ruoli di contenuto,
     *                           e solo dove le app sono più di una
     */
    public function assignRole(...$roles): static
    {
        $appId = (count($roles) && is_int(end($roles))) ? array_pop($roles) : null;

        foreach (collect($roles)->flatten() as $role) {
            $this->withAppContext(
                $this->appIdForRole($role, $appId),
                fn () => $this->spatieAssignRole($role)
            );
        }

        return $this;
    }

    /**
     * Toglie un ruolo, ovunque sia stato dato.
     *
     * Non solo sull'app corrente: chi lo toglie dalla scheda di Nova lo vede sparire, e se una
     * riga su un'altra app restasse indietro quella persona lo avrebbe ancora senza che si
     * veda da nessuna parte.
     */
    public function removeRole($role): static
    {
        $name = $this->roleName($role);

        $roleClass = app(PermissionRegistrar::class)->getRoleClass();
        $roleIds = $roleClass::where('name', $name)->pluck('id');

        DB::table(config('permission.table_names.model_has_roles'))
            ->where(config('permission.column_names.model_morph_key'), $this->getKey())
            ->where('model_type', $this->getMorphClass())
            ->whereIn(app(PermissionRegistrar::class)->pivotRole, $roleIds)
            ->delete();

        $this->unsetRelation('roles')->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this;
    }

    /**
     * Porta i ruoli dell'utente a essere esattamente questi.
     *
     * Non delega in blocco a spatie perché i ruoli di un elenco possono avere destinazioni
     * diverse: `['Administrator', 'EcEditor']` vuol dire uno su `App::ANY` e l'altro su
     * un'app vera. E il `detach` di spatie agisce solo sull'app corrente, mentre togliere un
     * ruolo deve toglierlo da tutte: altrimenti chi lo leva da qui se lo ritrova altrove.
     *
     * In transazione: tra il togliere e il rimettere c'è un istante in cui l'utente non ha
     * ruoli, e se quell'utente è l'amministratore che sta modificando se stesso, un errore a
     * metà lo chiuderebbe fuori da Nova.
     *
     * @param  int|null  $appId  l'app per i ruoli di contenuto, dove le app sono più di una
     */
    public function syncRoles(...$roles): static
    {
        $appId = (count($roles) && is_int(end($roles))) ? array_pop($roles) : null;
        $wanted = collect($roles)->flatten()->filter();

        // Prima di toccare niente: se un ruolo di contenuto non ha un'app, si ferma qui, con
        // i ruoli di prima ancora al loro posto.
        $destinations = $wanted->mapWithKeys(fn ($role) => [
            $this->roleName($role) => $this->appIdForRole($role, $appId),
        ]);

        return DB::transaction(function () use ($wanted, $destinations) {
            $table = config('permission.table_names.model_has_roles');

            DB::table($table)
                ->where(config('permission.column_names.model_morph_key'), $this->getKey())
                ->where('model_type', $this->getMorphClass())
                ->delete();

            $this->unsetRelation('roles')->unsetRelation('permissions');

            foreach ($wanted as $role) {
                $this->withAppContext(
                    $destinations[$this->roleName($role)],
                    fn () => $this->spatieAssignRole($role)
                );
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return $this;
        });
    }

    /**
     * Se l'utente può fare una certa cosa su una certa app: ha il permesso, e di quell'app è
     * owner oppure vi è assegnato.
     *
     * È il punto unico che le policy chiamano al posto di `ownsApp()` per `view` e `update`, e
     * il permesso glielo passano: `manage-ec-tracks` la policy delle tracce, `manage-ec-pois`
     * quella dei POI, e così via. I permessi sono per modello proprio perché un ruolo può
     * volerne solo alcuni (oc:9158).
     *
     * Le due condizioni rispondono a domande diverse, e servono entrambe: il permesso dice
     * **cosa** quell'utente può toccare e l'app dice **dove**. Prima il permesso non c'era e
     * l'ambito faceva anche il lavoro dell'altro, così un ruolo non diceva niente di quello che
     * la persona sa fare.
     *
     * `delete` resta su `ownsApp()`: cancellare non è editare, e in produzione i dati sono
     * permanenti.
     *
     * @param  string  $permission  una delle costanti `MANAGE_*` di `RolesAndPermissionsService`
     */
    public function canEditApp(?int $appId, string $permission): bool
    {
        return $appId !== null && $this->editableAppIds($permission)->contains($appId);
    }

    /**
     * Le app su cui l'utente può esercitare un permesso: quelle in cui ha un ruolo che lo
     * porta, più quelle di cui è owner.
     *
     * Il permesso fa parte della domanda, e non è un dettaglio (oc:9209): chiedendo solo «su
     * quali app ha un ruolo» risponderebbe di sì anche per un `Sus`, che un ruolo ce l'ha e
     * permessi no — misurato, gli faceva vedere tutte le tracce dello shard.
     *
     * Una query, non il contesto di spatie: le policy di Nova girano una volta per riga, e un
     * contesto impostato qui resterebbe addosso ai `canSee` dei campi e del menu che vengono
     * dopo, nella stessa richiesta.
     *
     * I ruoli che non restringono stanno su `App::ANY`, che non è un'app: chi li ha passa dal
     * bypass delle policy, non da qui.
     *
     * @param  string  $permission  una delle costanti `MANAGE_*` di `RolesAndPermissionsService`
     */
    public function editableAppIds(string $permission): Collection
    {
        $withPermission = DB::table(config('permission.table_names.model_has_roles').' as mhr')
            ->join(config('permission.table_names.role_has_permissions').' as rhp', 'rhp.role_id', '=', 'mhr.'.app(PermissionRegistrar::class)->pivotRole)
            ->join(config('permission.table_names.permissions').' as p', 'p.id', '=', 'rhp.permission_id')
            ->where('mhr.'.config('permission.column_names.model_morph_key'), $this->getKey())
            ->where('mhr.model_type', $this->getMorphClass())
            ->where('p.name', $permission)
            ->where('mhr.app_id', '!=', App::ANY)
            ->distinct()
            ->pluck('mhr.app_id');

        return $this->ownedAppIds()->merge($withPermission)->unique()->values();
    }

    /**
     * Determine if the user can impersonate another user.
     *
     * Composes (does not replace) Nova's native `viewNova` check — defense in depth:
     * only Administrator, and only if the base Nova permission also holds.
     */
    public function canImpersonate()
    {
        return $this->hasRole('Administrator') && Gate::forUser($this)->check('viewNova');
    }

    /**
     * Determine if the user can be impersonated.
     *
     * Requires Nova access (`access-nova` permission): every `nova-api/*` route, including
     * stop impersonating, requires the `viewNova` gate. Impersonating a user without
     * `access-nova` (e.g. Guest) would leave the administrator stuck with a 403 on any
     * Nova action, including "Stop impersonating".
     */
    public function canBeImpersonated()
    {
        return $this->can('access-nova');
    }

    /**
     * Determine if the user is an administrator.
     *
     * @return bool
     */
    public function getGeoPassAttribute()
    {
        $pass = $this->attributes['geopass'] = $this->password;

        return $pass;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')->singleFile();
    }

    /**
     * Crop quadrato per rendere l'avatar visivamente coerente (rotondo via CSS)
     * indipendentemente dall'aspect ratio della foto originale. Sincrono
     * (nonQueued): l'avatar deve essere corretto già nella risposta HTTP che
     * segue l'upload, senza dipendere dal worker Horizon.
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        $this
            ->addMediaConversion(self::AVATAR_CONVERSION_NAME)
            ->nonQueued()
            ->fit(Fit::Crop, self::AVATAR_CONVERSION_SIZE, self::AVATAR_CONVERSION_SIZE);
    }

    public function getAvatarUrlAttribute(): ?string
    {
        $media = $this->getFirstMedia('avatar');

        if (! $media) {
            return null;
        }

        if ($media->hasGeneratedConversion(self::AVATAR_CONVERSION_NAME)) {
            return $media->getUrl(self::AVATAR_CONVERSION_NAME);
        }

        // Rete di sicurezza: se la conversion non è generabile (es. formato
        // immagine non supportato dal motore GD/Imagick), il media resta
        // comunque salvato e servito — non ritagliato, ma non un URL rotto.
        return $media->getUrl();
    }

    public function getMorphClass()
    {
        return 'App\\Models\\User';
    }

    /**
     * Return the user as array with privacy filtered by provided app id.
     */
    public function toAppArray($appId): array
    {
        $userArray = $this->toArray();

        if (! isset($userArray['properties'])) {
            $userArray['properties'] = [];
        }

        if (isset($userArray['properties']['privacy'])) {
            $privacy = $userArray['properties']['privacy'];
            $userArray['properties']['privacy'] = isset($privacy[$appId]) ? array_values($privacy[$appId]) : [];
        } else {
            $userArray['properties']['privacy'] = [];
        }

        unset($userArray['password']);

        return $userArray;
    }
}
