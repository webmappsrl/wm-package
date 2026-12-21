<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Il ruolo di chi lavora sui contenuti EC degli ambiti a cui è assegnato (oc:9158).
     *
     * Nasce nudo, e non è una dimenticanza: le policy EC guardano l'assegnazione e non il ruolo,
     * quindi un utente con questo ruolo e nessuna assegnazione non vede niente, e con
     * un'assegnazione vede e modifica i contenuti di quell'ambito. Il ruolo dice soltanto che
     * quell'utente non ha poteri globali.
     *
     * Sta nel package perché il caso è di tutti gli shard: un'entità che raggruppa contenuti e
     * le persone che la seguono. Il mestiere che quelle persone hanno presso il cliente — su
     * forestas i sette sportelli del sentiero — resta fuori dal nome.
     *
     * Quello che serve in più si aggiunge con un altro ruolo: per il Catasto, per esempio, i
     * ruoli si sommano e i permessi con loro.
     */
    public function up(): void
    {
        DB::table('roles')->insertOrIgnore([
            'name' => 'EcEditor',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Volutamente vuota, come `add_contributor_role`: togliere un ruolo già assegnato
        // farebbe saltare i vincoli su `model_has_roles`.
    }
};
