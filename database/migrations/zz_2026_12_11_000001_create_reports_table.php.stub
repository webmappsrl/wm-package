<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Segnalazioni degli utenti di un'App (oc:9129).
 *
 * `form_schema` è una copia del solo form usato per validare la segnalazione, non dell'intero
 * array di form dell'App: un cambio successivo dello schema non tocca le segnalazioni già salvate.
 * Il contenuto segnalato è un riferimento polimorfico (`reportable_type`, `reportable_id`) a uno dei
 * modelli di `wm-package.reports.reportable_models`: senza FK, perché una FK non può puntare a più
 * tabelle. Quando il contenuto viene cancellato, il trait `HasReports` del modello azzera i due campi
 * e la segnalazione resta; se viene cancellato l'utente, `user_id` va a null per la FK.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reports')) {
            Schema::create('reports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
                // crea anche l'indice composto (reportable_type, reportable_id)
                $table->nullableMorphs('reportable');
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('form_id');
                $table->jsonb('form_schema');
                $table->jsonb('data');
                $table->timestamps();

                $table->index('app_id');
                $table->index('user_id');
            });

            // Per agganciare le segnalazioni anonime all'utente che nasce con quella email (R8).
            DB::statement("CREATE INDEX reports_data_email_index ON reports ((lower(data->>'email')))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
