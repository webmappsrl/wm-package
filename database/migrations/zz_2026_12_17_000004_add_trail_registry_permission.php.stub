<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Il Catasto passa dai ruoli a un permesso (oc:9158). Nasce assegnato ad Administrator ed
     * Editor, cioè ai due ruoli che lo aprivano prima: nessuno guadagna o perde l'accesso con
     * questa migrazione.
     *
     * Gira anche dove il dominio è spento: un permesso in più non apre niente, e lo shard che
     * accendesse il Catasto dopo se lo troverebbe già a posto.
     */
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => 'access-trail-registry',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionId = DB::table('permissions')
            ->where('name', 'access-trail-registry')
            ->where('guard_name', 'web')
            ->value('id');

        $roleIds = DB::table('roles')
            ->whereIn('name', ['Administrator', 'Editor'])
            ->where('guard_name', 'web')
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
            ]);
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Volutamente vuota: vedi la migrazione di access-nova.
    }
};
