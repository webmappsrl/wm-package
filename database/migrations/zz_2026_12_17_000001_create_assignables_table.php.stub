<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Assegnazioni di un utente a un ambito, con un ruolo (oc:9158). L'ambito è polimorfico
        // perché i modelli che possono farne da ambito non stanno tutti qui: App è del package,
        // Ente vive in forestas. Per lo stesso motivo non c'è una foreign key sul lato ambito —
        // la vincolerebbe ai soli modelli noti a questa migration. Le righe orfane le evita il
        // trait di pulizia montato su ogni modello registrato come ambito, non il database.
        //
        // L'owner NON si scrive qui: resta apps.user_id. Sono due cose diverse — l'owner è uno
        // solo e questa tabella non sa esprimere «uno solo per ambito».
        if (! Schema::hasTable('assignables')) {
            Schema::create('assignables', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->morphs('assignable');

                // Il ruolo sul legame: una stringa di questa tabella, non un ruolo di
                // spatie/laravel-permission, con cui non si somma e non si confronta.
                $table->string('role');

                // A differenza degli altri pivot qui i timestamps servono: un'assegnazione è un
                // diritto dato a una persona, e da quando vale fa parte della tracciabilità che
                // questo ticket chiede.
                $table->timestamps();

                // Il ruolo resta FUORI dalla chiave, al contrario di enteables: lì un ente può
                // essere insieme gestore e manutentore dello stesso sentiero, perché sono fatti
                // distinti; qui il ruolo è un livello di potere, e due righe per la stessa coppia
                // aprirebbero la domanda su quale vince. Allargare la chiave dopo è indolore,
                // restringerla no.
                $table->unique(['user_id', 'assignable_type', 'assignable_id'], 'assignables_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assignables');
    }
};
