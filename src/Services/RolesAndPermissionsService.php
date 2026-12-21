<?php

namespace Wm\WmPackage\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesAndPermissionsService
{
    /**
     * Il permesso di lavorare sui contenuti EC — tracce, POI, layer (oc:9158).
     *
     * Dice **cosa** un utente può toccare; **dove** lo dice l'app, di cui deve essere owner o a
     * cui deve essere assegnato. Le due condizioni stanno insieme in `User::canEditApp()`.
     */
    public const MANAGE_EC_CONTENT = 'manage-ec-content';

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

        // Il permesso sui contenuti EC, e i ruoli che lo hanno: l'`EcEditor`, che nasce per
        // quello, e i tre che già lavoravano sugli EC prima che il permesso esistesse. Senza
        // questi ultimi, al deploy perderebbero l'accesso ai contenuti su ogni shard (oc:9158).
        Permission::firstOrCreate(['name' => self::MANAGE_EC_CONTENT]);

        foreach (['Administrator', 'Editor', 'Validator', 'EcEditor'] as $roleName) {
            Role::where('name', $roleName)->first()?->givePermissionTo(self::MANAGE_EC_CONTENT);
        }

        Permission::firstOrCreate(['name' => 'validate source surveys']);
        Permission::firstOrCreate(['name' => 'validate pois']);
        Permission::firstOrCreate(['name' => 'validate tracks']);
        Permission::firstOrCreate(['name' => 'manage roles and permissions']);
        Permission::firstOrCreate(['name' => 'access-nova']);
        Permission::firstOrCreate(['name' => 'manage-assignments']);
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
        $adminRole->givePermissionTo('manage-assignments');
        $adminRole->givePermissionTo(['view_user', 'create_user', 'edit_user', 'delete_user']);

        // Il Catasto Sentieri: assegnato ai due ruoli che lo aprivano prima (oc:9158).
        Permission::firstOrCreate(['name' => 'access-trail-registry']);
        $adminRole->givePermissionTo('access-trail-registry');

        Role::where('name', 'Editor')->first()->givePermissionTo('access-nova');
        Role::where('name', 'Editor')->first()->givePermissionTo('access-trail-registry');
        Role::where('name', 'Validator')->first()->givePermissionTo('access-nova');
    }
}
