<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('trail_applications')) {
            return;
        }

        Schema::create('trail_applications', function (Blueprint $table) {
            $table->id();

            // Chi ha inserito l'istanza nel Catasto: il client API quando
            // arriva da API, l'utente autenticato quando nasce d'ufficio.
            // Non e' il proponente (che non ha un account qui) e non e'
            // l'operatore che istruisce.
            $table->foreignId('user_id')->constrained('users');

            // Come e' arrivata la domanda. Mai il nome dello sportello:
            // questo codice servira' anche Lombardia e Toscana.
            $table->string('source', 16);

            // Il riferimento con cui il sistema esterno che ha consegnato la
            // domanda la chiama a casa propria: completa `source`, che dice
            // solo da dove arriva. Per lo sportello sardo e' il numero della
            // pratica, altrove sara' un protocollo diverso.
            //
            // Nullable perche' una domanda nata d'ufficio non ha nessun
            // sistema esterno dietro, e perche' uno shard puo' accendere il
            // Catasto senza avere un canale API: l'obbligo vive nella
            // richiesta del canale, non qui. L'indice unico lo ammette, e
            // Postgres non confronta fra loro i NULL.
            //
            // L'unicita' non e' solo un'integrita': e' cio' che rende
            // ritentabile una creazione andata in timeout. Chi richiama con
            // un riferimento gia' presente riceve un errore che nomina la
            // domanda esistente, e da li' riprende con le modifiche.
            $table->string('reference')->nullable()->unique();

            $table->string('status', 32)->index();

            $table->text('name')->nullable();
            $table->jsonb('properties')->nullable();

            // Colonna propria e non una chiave dentro `properties` (oc:8960):
            // il GeoJSON del modello (GeoJsonService::getModelAsGeojson)
            // riversa `properties` per intero nella Feature, e quella Feature
            // viaggia verso il servizio DEM e verso il sentiero pubblicato.
            // Qui dentro ci sono e-mail, nomi, codici fiscali e partite IVA
            // dichiarati dal richiedente: tenerli fuori da `properties` li
            // tiene fuori da ogni serializzazione, senza doversene ricordare
            // caso per caso.
            $table->jsonb('api_data')->nullable();

            // Perche' l'istanza si e' chiusa, qualunque delle due chiusure
            // sia stata: il respingimento deciso da Forestas, che lo scrive
            // nell'azione «Respingi» e torna al richiedente, o l'annullamento
            // deciso dal canale. Una colonna sola perche' i due casi non
            // possono coesistere, e chi ha deciso lo dice gia' `status`
            // (oc:8567, oc:9062). Null finche' l'istanza e' aperta, e anche
            // dopo un annullamento senza motivazione, che e' ammesso.
            $table->text('closure_reason')->nullable();

            // geography, non geometry: stesso tipo di ec_tracks.geometry
            // (create_ec_tracks_table.php.stub) e taxonomy_wheres.geometry.
            // Quando un'istanza viene approvata (Task 10) la sua geometria
            // viene copiata sul nuovo EcTrack con un UPDATE diretto — con
            // tipi disallineati quella copia fallirebbe o perderebbe la
            // coordinata Z.
            $table->geography('geometry', 'multiLineStringz')->nullable();

            $table->timestamps();
        });

        DB::statement('
            CREATE INDEX IF NOT EXISTS trail_applications_geometry_gist
            ON trail_applications USING GIST (geometry)
        ');

        DB::statement("
            ALTER TABLE trail_applications
            ADD CONSTRAINT trail_applications_source_check
            CHECK (source IN ('api', 'office'))
        ");

        DB::statement("
            ALTER TABLE trail_applications
            ADD CONSTRAINT trail_applications_status_check
            CHECK (status IN ('under_compilation', 'under_review', 'rejected', 'approved', 'cancelled'))
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('trail_applications');
    }
};
