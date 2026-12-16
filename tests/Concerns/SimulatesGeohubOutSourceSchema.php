<?php

namespace Wm\WmPackage\Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Impalcatura di test, non codice di produzione (oc:8680): GeohubImportService::applyOutSourceFallback()
 * legge la tabella Geohub out_source_features, che nel database locale non esiste perché Maphub non
 * replica quella parte dello schema di Geohub. La tabella si crea dentro la transazione del test,
 * così DatabaseTransactions la toglie alla fine, invece che con una migration: rispecchia uno schema
 * che esiste solo su Geohub.
 *
 * Va usata insieme a SharesGeohubConnectionWithLocal, che fa leggere la connessione "geohub" dal
 * database locale.
 */
trait SimulatesGeohubOutSourceSchema
{
    private function simulateGeohubOutSourceSchema(): void
    {
        if (! Schema::hasTable('out_source_features')) {
            Schema::create('out_source_features', function (Blueprint $table) {
                $table->id();
                $table->json('tags')->nullable();
            });
        }
    }

    /**
     * Inserisce una riga di out_source_features con tags salvato come stringa JSON, come nel database
     * vero di Geohub: un json_decode mancante nel codice sotto test fa fallire il test invece di
     * passare inosservato.
     */
    private function insertOutSourceFeature(array|string $tags): int
    {
        return DB::table('out_source_features')->insertGetId([
            'tags' => is_string($tags) ? $tags : json_encode($tags),
        ]);
    }
}
