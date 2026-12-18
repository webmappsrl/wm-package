<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Schema del form delle segnalazioni dell'App (oc:9129), come JSON in un campo di testo.
 * Vuoto = segnalazioni spente per quell'App.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('apps', 'report_form')) {
            Schema::table('apps', function (Blueprint $table) {
                $table->text('report_form')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('apps', 'report_form')) {
            Schema::table('apps', function (Blueprint $table) {
                $table->dropColumn('report_form');
            });
        }
    }
};
