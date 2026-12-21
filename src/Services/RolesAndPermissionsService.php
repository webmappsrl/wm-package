<?php

namespace Wm\WmPackage\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesAndPermissionsService
{
    public const MANAGE_ASSIGNMENTS = 'manage-assignments';

    /**
     * Leggere il log delle modifiche fatte da Nova, cioè `action_events` (oc:9158).
     *
     * Lo hanno l'`Administrator` e l'`Editor`, su ogni shard: l'`Editor` è il ruolo di chi
     * possiede l'app e i suoi contenuti, e «chi ha toccato questa traccia» è una domanda che si
     * fa lui prima di chiunque altro. Fuori resta chi lavora sui contenuti senza possederli —
     * `Validator` ed `EcEditor` — perché il log è anche il registro di cosa ha fatto ciascuno, e
     * fra colleghi non si legge.
     */
    public const VIEW_ACTION_LOG = 'view-action-log';

    /**
     * I quattro permessi sulle cose di un'app, uno per modello (oc:9158).
     *
     * Un permesso dice **cosa** si può toccare; **dove**, lo dice l'app, di cui l'utente deve
     * essere owner o a cui deve essere assegnato — le due condizioni stanno insieme in
     * `User::canEditApp()`. Sono quattro e non due perché un ruolo che ne vuole solo metà esiste
     * già: l'`EcEditor` lavora su tracce e POI, e i layer non deve nemmeno vederli. Finché un
     * permesso copriva più modelli, quel ruolo non si poteva comporre senza toccare il codice.
     *
     * Contenuti: tracce e POI, a chi li lavora. Struttura: layer e feature collection, a chi
     * possiede l'app — un layer decide quali contenuti l'app mostra, e cambiarlo cambia l'app
     * per tutti quelli che la usano.
     */
    public const MANAGE_EC_TRACKS = 'manage-ec-tracks';

    public const MANAGE_EC_POIS = 'manage-ec-pois';

    public const MANAGE_LAYERS = 'manage-layers';

    public const MANAGE_FEATURE_COLLECTIONS = 'manage-feature-collections';

    /**
     * Aprire le tassonomie: un permesso per tutte le famiglie, perché valgono per l'intero
     * shard e non per una singola app, e perché nessun ruolo chiede oggi di separarle. È di
     * sola lettura: scrivere una tassonomia resta dell'`Administrator`, come prima (oc:9158).
     */
    public const VIEW_TAXONOMIES = 'view-taxonomies';

    public static function allows(?Request $request): bool
    {
        $user = $request !== null ? $request->user() : null;

        return self::allowsUser($user);
    }

    public static function allowsUser(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        $email = $user->email ?? null;

        return self::allowsEmail(is_string($email) ? $email : null);
    }

    public static function allowsEmail(?string $email): bool
    {
        if ($email === null || $email === '') {
            return false;
        }

        // Il default di `config()` scatta solo se la chiave manca: qui la chiave esiste sempre
        // (config/wm-package.php) e vale null quando l'env non elenca nessuna email, quindi il
        // ripiego va fatto sul valore, non sull'assenza.
        $allowed = config('wm-package.super_admin_emails');

        /** @var array<int, string> $allowed */
        $allowed = is_array($allowed) ? $allowed : ['team@webmapp.it'];

        return in_array($email, $allowed, true);
    }

    /**
     * Run the database seeds.
     *
     * @return void
     */
    public static function seedDatabase()
    {
        Role::firstOrCreate(['name' => 'Administrator']);
        Role::firstOrCreate(['name' => 'Editor']);
        Role::firstOrCreate(['name' => 'Validator']);
        Role::firstOrCreate(['name' => 'Guest']); // can login but no permissions
        Role::firstOrCreate(['name' => 'Contributor']); // end-user role for imported UGC authors, no Nova access
        // Chi lavora sui contenuti EC degli ambiti a cui è assegnato, e su nient'altro: nasce
        // senza permessi, e tutto quello che può fare glielo dà l'assegnazione (oc:9158).
        Role::firstOrCreate(['name' => 'EcEditor']);

        // I permessi sui contenuti EC e i ruoli che li hanno: l'`EcEditor`, che nasce per
        // quello, e i tre che già lavoravano sugli EC prima che i permessi esistessero. Senza
        // questi ultimi, al deploy perderebbero l'accesso ai contenuti su ogni shard (oc:9158).
        foreach ([self::MANAGE_EC_TRACKS, self::MANAGE_EC_POIS] as $contentPermission) {
            Permission::firstOrCreate(['name' => $contentPermission]);

            foreach (['Administrator', 'Editor', 'Validator', 'EcEditor'] as $roleName) {
                Role::where('name', $roleName)->first()?->givePermissionTo($contentPermission);
            }
        }

        Permission::firstOrCreate(['name' => 'validate source surveys']);
        Permission::firstOrCreate(['name' => 'validate pois']);
        Permission::firstOrCreate(['name' => 'validate tracks']);
        Permission::firstOrCreate(['name' => 'manage roles and permissions']);
        Permission::firstOrCreate(['name' => 'access-nova']);
        Permission::firstOrCreate(['name' => self::MANAGE_ASSIGNMENTS]);
        Permission::firstOrCreate(['name' => self::VIEW_ACTION_LOG]);
        Permission::firstOrCreate(['name' => self::MANAGE_LAYERS]);
        Permission::firstOrCreate(['name' => self::MANAGE_FEATURE_COLLECTIONS]);
        Permission::firstOrCreate(['name' => self::VIEW_TAXONOMIES]);
        // Operare sulla scheda di un altro utente (oc:9158): senza, la UserPolicy lascia a
        // ciascuno la sola scheda propria.
        foreach (['view_user', 'create_user', 'edit_user', 'delete_user'] as $userPermission) {
            Permission::firstOrCreate(['name' => $userPermission]);
        }

        $adminRole = Role::where('name', 'Administrator')->first();
        $adminRole->givePermissionTo('validate source surveys');
        $adminRole->givePermissionTo('validate pois');
        $adminRole->givePermissionTo('validate tracks');
        $adminRole->givePermissionTo('manage roles and permissions');
        $adminRole->givePermissionTo('access-nova');
        // Assegnare un utente a un'app o a un altro ambito (oc:9158).
        $adminRole->givePermissionTo(self::MANAGE_ASSIGNMENTS);
        $adminRole->givePermissionTo(self::VIEW_ACTION_LOG);
        $adminRole->givePermissionTo([self::MANAGE_LAYERS, self::MANAGE_FEATURE_COLLECTIONS, self::VIEW_TAXONOMIES]);
        $adminRole->givePermissionTo(['view_user', 'create_user', 'edit_user', 'delete_user']);

        // Il Catasto Sentieri: assegnato ai due ruoli che lo aprivano prima (oc:9158).
        Permission::firstOrCreate(['name' => 'access-trail-registry']);
        $adminRole->givePermissionTo('access-trail-registry');

        Role::where('name', 'Editor')->first()->givePermissionTo('access-nova');
        Role::where('name', 'Editor')->first()->givePermissionTo('access-trail-registry');
        Role::where('name', 'Editor')->first()->givePermissionTo(self::VIEW_ACTION_LOG);
        Role::where('name', 'Editor')->first()->givePermissionTo([self::MANAGE_LAYERS, self::MANAGE_FEATURE_COLLECTIONS, self::VIEW_TAXONOMIES]);
        Role::where('name', 'Validator')->first()->givePermissionTo('access-nova');

        // L'`EcEditor` lavora in Nova tutto il giorno: senza questo permesso ci entra lo stesso,
        // perché il gate guarda il ruolo, ma per ogni controllo che legge `access-nova` resta un
        // estraneo — a cominciare da «Impersonate», che lo richiede per non lasciare chi
        // impersona bloccato in un 403 (oc:9158).
        Role::where('name', 'EcEditor')->first()?->givePermissionTo('access-nova');
    }
}
