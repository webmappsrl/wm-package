<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * I permessi che la UserPolicy richiede per operare sulla scheda di un altro utente
     * (oc:9158). Senza di questi la policy, una volta registrata, chiuderebbe la gestione
     * utenti a tutti tranne che agli Administrator, che passano dal before().
     */
    public function up(): void
    {
        $names = ['view_user', 'create_user', 'edit_user', 'delete_user'];

        foreach ($names as $name) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $name,
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $roleId = DB::table('roles')
            ->where('name', 'Administrator')
            ->where('guard_name', 'web')
            ->value('id');

        if ($roleId) {
            $permissionIds = DB::table('permissions')
                ->whereIn('name', $names)
                ->where('guard_name', 'web')
                ->pluck('id');

            foreach ($permissionIds as $permissionId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]);
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Volutamente vuota: vedi la migrazione di access-nova.
    }
};
