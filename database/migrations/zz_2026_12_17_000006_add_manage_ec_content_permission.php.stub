<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Il permesso di lavorare sui contenuti EC — tracce, POI, layer (oc:9158).
     *
     * Dice **cosa** un utente può toccare; **dove** lo dice l'app, di cui deve essere owner o a
     * cui deve essere assegnato. Prima il permesso non esisteva e `User::canEditApp()` guardava
     * solo l'app: un ruolo non diceva niente di quello che la persona sa fare.
     *
     * **Il permesso va ai ruoli che già lavoravano sugli EC** — `Administrator`, `Editor`,
     * `Validator` — oltre che al nuovo `EcEditor`. Senza di loro questa migrazione toglierebbe
     * l'accesso ai contenuti a ogni utente di ogni shard: è il motivo per cui le due cose stanno
     * nello stesso file e non in due.
     */
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => 'manage-ec-content',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionId = DB::table('permissions')
            ->where('name', 'manage-ec-content')
            ->where('guard_name', 'web')
            ->value('id');

        $roleIds = DB::table('roles')
            ->whereIn('name', ['Administrator', 'Editor', 'Validator', 'EcEditor'])
            ->where('guard_name', 'web')
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
            ]);
        }

        // Senza questo il permesso può non essere visto finché la cache di spatie non scade.
        app()['cache']->forget('spatie.permission.cache');
    }

    public function down(): void
    {
        // Volutamente vuota, come le altre migrazioni di ruoli e permessi: togliere un permesso
        // già assegnato farebbe saltare i vincoli su `role_has_permissions`.
    }
};
