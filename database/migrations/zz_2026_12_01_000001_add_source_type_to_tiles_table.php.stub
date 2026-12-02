<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tipo della mappa di sfondo (raster o vettoriale) e mappa «Vector tile» di wm-tiles (oc:9085).
 *
 * Il nome è provvisorio (scrum del 2 dicembre 2026): non «Webmapp vettoriale»; quello definitivo
 * è ancora da decidere.
 *
 * È una migration nuova, e non una riga in più nello stub che crea `tiles`, perché gli shard
 * quello stub l'hanno già pubblicato e lanciato: una riga aggiunta lì non arriverebbe a nessuno.
 * La mappa vettoriale non viene associata a nessuna App (`app_tile`): si sceglie in Nova.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tiles', 'source_type')) {
            Schema::table('tiles', function (Blueprint $table) {
                $table->string('source_type')->default('raster')->after('server_xyz');
            });
        }

        $now = now();
        $exists = DB::table('tiles')->where('attribution', 'webmapp_vector')->exists();

        DB::table('tiles')->updateOrInsert(
            ['attribution' => 'webmapp_vector'],
            array_merge([
                'label' => json_encode(['it' => 'Vector tile', 'en' => 'Vector tile'], JSON_UNESCAPED_UNICODE),
                'icon' => 'tile-default',
                'server_xyz' => 'https://tiles.maphub.it/style-openlayers.json',
                'source_type' => 'vector',
                'link' => 'https://webmapp.it/',
                'updated_at' => $now,
            ], $exists ? [] : ['created_at' => $now])
        );
    }

    public function down(): void
    {
        DB::table('tiles')->where('attribution', 'webmapp_vector')->delete();

        if (Schema::hasColumn('tiles', 'source_type')) {
            Schema::table('tiles', function (Blueprint $table) {
                $table->dropColumn('source_type');
            });
        }
    }
};
