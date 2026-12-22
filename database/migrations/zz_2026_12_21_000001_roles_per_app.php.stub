<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Services\RolesPerAppBackfillService;

return new class extends Migration
{
    /**
     * Un ruolo si assegna per un'app (oc:9209).
     *
     * `model_has_roles` prende `app_id` e se lo mette in chiave: la stessa persona può avere
     * ruoli diversi su app diverse, e l'assegnazione senza app smette di essere rappresentabile.
     * È la funzione `teams` di spatie, dove il team è l'App — con `permission.teams` acceso e
     * `team_foreign_key` a `app_id` nella config dello shard.
     *
     * Sostituisce `assignables` (oc:9158), che diceva su quali app una persona lavora ma non con
     * quale ruolo su ciascuna: quel dato vive ora sulla stessa riga del ruolo, e la tabella se ne
     * va in fondo a questo file.
     *
     * Tutto in transazione: se il backfill non sa dove mettere una riga si ferma, e il database
     * resta com'era. Il `down()` non ricostruisce niente — prima di lanciarla si fa un dump,
     * come dice il howto.
     */
    public function up(): void
    {
        DB::transaction(function () {
            $this->addNullableAppColumns();

            // Scritto e provato a parte, in RolesPerAppBackfillService: una migration non si
            // può mettere alla prova, perché la suite crea lo schema su tabelle vuote e il
            // passaggio che conta — righe già esistenti — non verrebbe mai esercitato.
            app(RolesPerAppBackfillService::class)->run();

            DB::table('model_has_permissions')->whereNull('app_id')->update(['app_id' => App::ANY]);
            $this->lockDownAppColumns();

            // `assignables` non serve più: diceva «questa persona lavora su quest'app», che
            // ora è scritto accanto al ruolo. La sua create (oc:9158) è protetta da
            // `Schema::hasTable`, quindi toglierla da lì non la toglierebbe dove è già nata.
            Schema::dropIfExists('assignables');
        });

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * La colonna arriva nullable e senza default.
     *
     * Senza default per scelta: un default resta sulla colonna per sempre, e ogni insert futuro
     * che si dimentica l'app finirebbe sulla prima app senza un errore. Nullable solo per il
     * tempo del backfill, perché le righe esistenti non hanno ancora un valore.
     *
     * Nessuna foreign key: App::ANY non corrisponde a nessuna riga di `apps`, e una cascata
     * toglierebbe il ruolo a chi ce l'ha registrato su un'app poi cancellata.
     */
    private function addNullableAppColumns(): void
    {
        foreach (['model_has_roles', 'model_has_permissions'] as $table) {
            if (! Schema::hasColumn($table, 'app_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->unsignedBigInteger('app_id')->nullable();
                    $t->index('app_id');
                });
            }
        }

        // Su `roles` la colonna resta nullable per sempre: la definizione di un ruolo è
        // condivisa fra le app, e un ruolo legato a un'app avrebbe nome uguale e permessi
        // diversi a seconda dell'app, che non è il modello di nessuno shard. Spatie la vuole
        // comunque, per la propria unique.
        if (! Schema::hasColumn('roles', 'app_id')) {
            Schema::table('roles', function (Blueprint $t) {
                $t->unsignedBigInteger('app_id')->nullable();
                $t->index('app_id');
            });

            DB::statement('ALTER TABLE roles DROP CONSTRAINT IF EXISTS roles_name_guard_name_unique');
            DB::statement('ALTER TABLE roles ADD CONSTRAINT roles_app_id_name_guard_name_unique UNIQUE (app_id, name, guard_name)');
        }
    }

    /** Finito il backfill, l'app diventa obbligatoria ed entra nelle chiavi. */
    private function lockDownAppColumns(): void
    {
        DB::statement('ALTER TABLE model_has_roles ALTER COLUMN app_id SET NOT NULL');
        DB::statement('ALTER TABLE model_has_permissions ALTER COLUMN app_id SET NOT NULL');

        DB::statement('ALTER TABLE model_has_roles DROP CONSTRAINT IF EXISTS model_has_roles_pkey');
        DB::statement('ALTER TABLE model_has_roles ADD PRIMARY KEY (app_id, role_id, model_id, model_type)');

        DB::statement('ALTER TABLE model_has_permissions DROP CONSTRAINT IF EXISTS model_has_permissions_pkey');
        DB::statement('ALTER TABLE model_has_permissions ADD PRIMARY KEY (app_id, permission_id, model_id, model_type)');
    }

    /**
     * Toglie le colonne e rimette le chiavi di prima.
     *
     * Quale app avesse ogni assegnazione non si recupera: le righe moltiplicate dal backfill —
     * un ruolo di contenuto su tre app possedute — tornano una sola, e quale fosse l'originale
     * nessuno lo sa più. `assignables` non torna. Per tornare davvero indietro serve il dump.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE model_has_roles DROP CONSTRAINT IF EXISTS model_has_roles_pkey');
        DB::statement('ALTER TABLE model_has_permissions DROP CONSTRAINT IF EXISTS model_has_permissions_pkey');

        foreach (['model_has_roles', 'model_has_permissions', 'roles'] as $table) {
            if (Schema::hasColumn($table, 'app_id')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('app_id'));
            }
        }

        DB::statement('ALTER TABLE model_has_roles ADD PRIMARY KEY (role_id, model_id, model_type)');
        DB::statement('ALTER TABLE model_has_permissions ADD PRIMARY KEY (permission_id, model_id, model_type)');
        DB::statement('ALTER TABLE roles DROP CONSTRAINT IF EXISTS roles_app_id_name_guard_name_unique');
        DB::statement('ALTER TABLE roles ADD CONSTRAINT roles_name_guard_name_unique UNIQUE (name, guard_name)');
    }
};
