<?php

namespace Wm\WmPackage\TrailRegistry\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Wm\WmPackage\Models\Abstracts\MultiLineString;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\TrailRegistry\Database\Factories\TrailApplicationFactory;
use Wm\WmPackage\TrailRegistry\Enums\TrailApplicationStatus;
use Wm\WmPackage\TrailRegistry\Enums\TrailCodeStatus;
use Wm\WmPackage\TrailRegistry\Jobs\UpdateTrailApplicationDemJob;
use Wm\WmPackage\TrailRegistry\Schema\ApplicationSchema;
use Wm\WmPackage\TrailRegistry\TrailRegistryClasses;

/**
 * La domanda di accatastamento di un sentiero.
 *
 * Eredita da MultiLineString (quindi da GeometryModel) e non da EcTrack: riusa
 * geometria PostGIS ed esportazioni senza portarsi dietro indicizzazione nella
 * ricerca, observer, preferiti e rigenerazione delle mappe vettoriali, che su
 * una domanda non ancora approvata la farebbero comparire nell'app.
 *
 * Non esistono istanze non prevalidate: se il controllo formale non passa,
 * l'API rifiuta e Nova non salva. Ogni riga qui porta quindi gia' il proprio
 * codice riservato, anche quando e' `under_compilation`.
 *
 * Esistono invece istanze **incomplete**: in `under_compilation` lo sportello
 * ha creato la domanda e non ha ancora finito di consegnarla — i dati e la
 * geometria ci sono, gli allegati no, perche' viaggiano in chiamate separate.
 * I dati che arrivano dall'API vivono nella colonna `api_data`, fuori da
 * `properties`: quella finisce intera nel GeoJSON del modello, e di li' nelle
 * chiamate verso l'esterno. Si scrivono una volta sola alla creazione e non si
 * correggono: l'operatore li accetta o li respinge, non li modifica
 * (oc:8960).
 *
 * Alla creazione accoda il calcolo del DEM (oc:8571): vedi il docblock di
 * `booted()`.
 *
 * @property int $id
 * @property int $user_id
 * @property string $source
 * @property TrailApplicationStatus $status
 * @property string|null $name
 * @property array<string, mixed>|null $api_data
 * @property array<string, mixed>|null $properties
 * @property string|null $closure_reason
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Collection<int, TrailRegistryCode> $codes
 * @property-read TrailRegistryCode|null $activeCode
 */
class TrailApplication extends MultiLineString
{
    /**
     * Dichiarata e non ricavata dal nome della classe, come negli altri modelli
     * del Catasto: uno shard puo' sostituire questo modello con una sottoclasse
     * (`wm-package.features.trail_registry.models.application`), ed Eloquent,
     * senza questa riga, le farebbe cercare una tabella col nome di lei.
     */
    protected $table = 'trail_applications';

    /**
     * Il valore di `source` delle istanze d'ufficio, quelle che l'operatore
     * crea dal form di Nova (lo scrive la Resource in beforeCreate()). Le
     * altre arrivano dal canale API con `source = 'api'` (oc:9180).
     */
    public const SOURCE_OFFICE = 'office';

    /**
     * Il file caricato dall'utente, conservato tale e quale: la geometria in
     * colonna riceve la quota del nostro DEM, e questo resta il riferimento
     * di cio' che e' stato dichiarato.
     */
    public const ORIGINAL_GEOMETRY_COLLECTION = 'original_geometry';

    /**
     * Gli altri cinque allegati del format (campi 67, 69, 70, 71, 72), che
     * arrivano in chiamate separate dopo la creazione (oc:8960).
     */
    public const REPORT_COLLECTION = 'report';

    public const TRAIL_DATA_SHEET_COLLECTION = 'trail_data_sheet';

    public const AUTHORIZATIONS_COLLECTION = 'authorizations';

    public const MAINTENANCE_PLAN_COLLECTION = 'maintenance_plan';

    /**
     * La documentazione fotografica (campo 70) ne ammette da una a cinque, e
     * sono cinque posti distinti invece di una galleria: cosi' il SUS sostituisce
     * una fotografia venuta male rimandandola sulla sua collection, come fa con
     * ogni altro allegato, e il limite di cinque e' un fatto della struttura
     * invece di una regola da far rispettare (oc:9063).
     *
     * I posti non sono una sequenza con un significato: `photo_1` e' obbligatoria
     * perche' il format ne pretende almeno una, le altre quattro sono facoltative.
     */
    public const PHOTO_1_COLLECTION = 'photo_1';

    public const PHOTO_2_COLLECTION = 'photo_2';

    public const PHOTO_3_COLLECTION = 'photo_3';

    public const PHOTO_4_COLLECTION = 'photo_4';

    public const PHOTO_5_COLLECTION = 'photo_5';

    /**
     * L'unico punto in cui i cinque nomi si scrivono: ogni altro elenco lo
     * distende con `...self::PHOTO_COLLECTIONS`. Scriverli a mano altrove
     * significa poter dimenticarne uno, e in
     * `COLLECTIONS_NOT_COPIED_ON_APPROVAL` una dimenticanza pubblica una
     * fotografia dell'istruttoria sul sentiero, senza possibilita' di disfarla.
     */
    public const PHOTO_COLLECTIONS = [
        self::PHOTO_1_COLLECTION,
        self::PHOTO_2_COLLECTION,
        self::PHOTO_3_COLLECTION,
        self::PHOTO_4_COLLECTION,
        self::PHOTO_5_COLLECTION,
    ];

    /**
     * Gli allegati dell'istanza non passano sul sentiero all'approvazione:
     * sono documenti dell'istruttoria — relazione, tabella dati,
     * autorizzazioni, piano di manutenzione, fotografie del rilievo — e sul
     * sentiero pubblicato diventerebbero URL scaricabili. `Media::copy()`
     * duplica il file sul disco, quindi una copia fatta per errore non si
     * annulla scollegandola (oc:8960).
     *
     * La traccia originale non e' qui: continua a essere copiata, come prima
     * di questo lavoro.
     */
    public const COLLECTIONS_NOT_COPIED_ON_APPROVAL = [
        self::REPORT_COLLECTION,
        self::TRAIL_DATA_SHEET_COLLECTION,
        self::AUTHORIZATIONS_COLLECTION,
        self::MAINTENANCE_PLAN_COLLECTION,
        ...self::PHOTO_COLLECTIONS,
    ];

    /**
     * Le collection che tengono un documento solo: un reinvio lo sostituisce.
     * Ci sono anche le cinque fotografie, che da oc:9063 non fanno eccezione.
     */
    public const SINGLE_FILE_COLLECTIONS = [
        self::ORIGINAL_GEOMETRY_COLLECTION,
        self::REPORT_COLLECTION,
        self::TRAIL_DATA_SHEET_COLLECTION,
        self::AUTHORIZATIONS_COLLECTION,
        self::MAINTENANCE_PLAN_COLLECTION,
        ...self::PHOTO_COLLECTIONS,
    ];

    protected $fillable = [
        'user_id',
        'source',
        'status',
        'name',
        'reference',
        'geometry',
        'properties',
        'closure_reason',
    ];

    protected $casts = [
        'properties' => 'array',
        'api_data' => 'array',
        'status' => TrailApplicationStatus::class,
    ];

    /**
     * HasPackageFactory risolve la factory da get_called_class(): senza questo
     * override, una sottoclasse in un altro namespace romperebbe ::factory().
     * Vedi CLAUDE.md di questo repo.
     */
    protected static function newFactory(): Factory
    {
        return TrailApplicationFactory::new();
    }

    /**
     * Il calcolo DEM parte a ogni istanza nuova, dopo il commit: Nova crea
     * l'istanza e riserva il codice nella stessa transazione, e se la
     * prenotazione fallisce non deve restare in coda un job per una riga che
     * non esiste (oc:8571).
     */
    protected static function booted(): void
    {
        static::created(function (TrailApplication $application) {
            // Il lock si prende anche qui: il dettaglio che Nova apre subito
            // dopo non deve accodare un secondo job (oc:8660).
            $application->acquireDemLock();
            UpdateTrailApplicationDemJob::dispatch($application->id)->afterCommit();
        });
    }

    /**
     * Il file caricato, conservato tale e quale: la geometria riceve la quota
     * del nostro DEM, e questo resta il riferimento di cio' che e' stato
     * dichiarato.
     */
    public function registerMediaCollections(): void
    {
        parent::registerMediaCollections();

        // Le fotografie sono qui dentro: cinque collection a file singolo, come
        // ogni altro allegato. Un reinvio sostituisce, quindi il retry dopo un
        // timeout e' innocuo senza bisogno di riconoscere il contenuto, e le
        // fotografie non possono essere piu' di cinque perche' i posti sono
        // cinque (oc:9063).
        foreach (self::SINGLE_FILE_COLLECTIONS as $collection) {
            $this->addMediaCollection($collection)->singleFile();
        }
    }

    /**
     * La colonna che tiene il payload dell'API, conservato com'e' arrivato.
     *
     * E' una colonna e non una chiave dentro `properties` perche'
     * GeoJsonService::getModelAsGeojson riversa `properties` per intero nella
     * Feature, e quella Feature viaggia verso il servizio DEM e verso il
     * sentiero pubblicato: e-mail e nomi delle persone indicate come soggetti
     * uscirebbero da ogni strada che serializza l'istanza, e starebbe a chi
     * scrive quella strada ricordarsene. Fuori da `properties` non ci sono
     * strade da ricordare.
     *
     * Non e' fillable: si scrive solo con writeApiData() e mergeApiData(),
     * dal canale e finche' la domanda e' in compilazione. Nessuna interfaccia
     * dell'ufficio lo modifica (oc:8960).
     */
    public const API_DATA_COLUMN = 'api_data';

    /**
     * I campi che l'istanza deve contenere perche' la consegna si consideri
     * conclusa, con gli identifier del format (campi 29-65).
     *
     * L'elenco non vive piu' qui: lo dichiara `ApplicationSchema`, che lo
     * shard puo' ridefinire nel container. Ci sono solo i campi obbligatori
     * incondizionatamente. Non c'e' `keeping_subjects` (58), perche' il
     * custode e' facoltativo, ne' `difficulty` (37), di cui il format valida
     * la forma senza chiederne la presenza.
     *
     * Attenzione: questo elenco dice quali campi devono *esserci*, non che
     * forma abbiano. Una lista di soggetti non vuota ma con dentro oggetti
     * malformati supera il controllo: la forma la governano le regole dello
     * schema, applicate su ogni consegna.
     *
     * Dalla compilazione in piu' riprese questa obbligatorieta' **vale alla
     * conferma**, non alla creazione: la domanda nasce con il minimo, e
     * creazione e modifiche controllano la forma di cio' che hanno davanti,
     * non la presenza di cio' che manca ancora.
     *
     * @return list<string>
     */
    public static function requiredApiFields(): array
    {
        return app(ApplicationSchema::class)->requiredFieldNames();
    }

    /**
     * Gli allegati obbligatori. `authorizations` (campo 71) non c'e': l'esito
     * del tavolo tecnico lo dichiara facoltativo, contro la colonna formale del
     * foglio, e fra le due vale l'esito.
     *
     * Delle fotografie c'e' solo la prima: il campo 70 ne pretende almeno una,
     * e le altre quattro collection sono facoltative come le autorizzazioni
     * (oc:9063).
     *
     * @return list<string>
     */
    public static function requiredAttachments(): array
    {
        return [
            self::REPORT_COLLECTION,             // 67
            self::ORIGINAL_GEOMETRY_COLLECTION,  // 68
            self::TRAIL_DATA_SHEET_COLLECTION,   // 69
            self::PHOTO_1_COLLECTION,            // 70
            self::MAINTENANCE_PLAN_COLLECTION,   // 72
        ];
    }

    /**
     * Cosa manca perche' la consegna sia completa, in forma strutturata e non
     * in prosa, cosi' che lo sportello possa mostrare l'errore accanto ai campi
     * giusti.
     *
     * @return array{fields: list<string>, attachments: list<string>}
     */
    public function missingForConfirmation(): array
    {
        $apiData = (array) ($this->api_data ?? []);

        $fields = array_values(array_filter(
            static::requiredApiFields(),
            fn (string $field) => ! isset($apiData[$field])
                || $apiData[$field] === ''
                || $apiData[$field] === [],
        ));

        $attachments = array_values(array_filter(
            static::requiredAttachments(),
            fn (string $collection) => $this->getMedia($collection)->isEmpty(),
        ));

        return ['fields' => $fields, 'attachments' => $attachments];
    }

    /**
     * Scrive il payload nella colonna `api_data`.
     *
     * Passa da SQL e non da Eloquent perche' `updated_at` non va toccato: e'
     * una consegna dell'API, non una modifica dell'operatore, e il trafficCop
     * di Nova rifiuterebbe con 409 il salvataggio di chi ha aperto il form un
     * attimo prima.
     */
    public function writeApiData(array $payload): void
    {
        $this->getConnection()->update(
            sprintf(
                'UPDATE %s SET %s = ?::jsonb WHERE id = ?',
                $this->getTable(),
                self::API_DATA_COLUMN,
            ),
            [json_encode($payload, JSON_THROW_ON_ERROR), $this->getKey()],
        );

        // Il modello in memoria resterebbe senza i dati appena scritti: chi
        // serializza l'istanza subito dopo la consegna risponderebbe con
        // api_data vuoto.
        $this->setAttribute(self::API_DATA_COLUMN, $payload);
        $this->syncOriginalAttribute(self::API_DATA_COLUMN);
    }

    /**
     * Fonde un payload parziale su quello gia' salvato.
     *
     * E' cio' che serve alla compilazione in piu' riprese: i campi che
     * arrivano sostituiscono, quelli che non arrivano restano, quelli che la
     * chiamata cancella spariscono. Gli elenchi si sostituiscono per intero,
     * e cosi' anche `difficulty`, che e' un oggetto: la lettera di RFC 7396
     * lo fonderebbe chiave per chiave, ma una difficolta' si dichiara tutta
     * insieme, come le attivita' a cui si riferisce.
     *
     * La scrittura passa dallo stesso `writeApiData()`, quindi vale anche
     * qui la ragione per cui non si tocca `updated_at`.
     *
     * @param  array<string, mixed>  $payload  i campi che arrivano
     * @param  list<string>  $deleted  i campi da togliere
     */
    public function mergeApiData(array $payload, array $deleted = []): void
    {
        $merged = array_merge((array) ($this->api_data ?? []), $payload);

        foreach ($deleted as $field) {
            unset($merged[$field]);
        }

        $this->writeApiData($merged);
    }

    public function dispatchDem(): void
    {
        UpdateTrailApplicationDemJob::dispatch($this->id);
    }

    /**
     * Il codice di cui mostrare la mappa: quello attivo, oppure, per
     * un'istanza respinta, l'ultimo che ha avuto.
     */
    public function mapCode(): ?TrailRegistryCode
    {
        return $this->activeCode ?? $this->codes()->latest('id')->first();
    }

    /**
     * La versione della mappa dell'istanza: quella del codice mostrato, piu'
     * lo stato dell'istanza — «Approva» e «Respingi» cambiano l'istanza anche
     * quando il codice non cambia id (oc:8662).
     */
    public function mapVersion(): string
    {
        return sprintf(
            '%s-%s-%d',
            $this->mapCode()?->mapVersion() ?? 'none',
            $this->status->value,
            $this->updated_at?->getTimestamp() ?? 0,
        );
    }

    /**
     * La mappa del codice, la stessa della scheda nel registro: settore,
     * vicini, traccia dell'istanza e, se approvata, il sentiero. Chi cambia
     * TrailRegistryCode::getFeatureCollectionMap() cambia anche questa.
     *
     * Dalla scheda dell'istanza numero e profilo stanno sulla traccia
     * proposta anche dopo l'approvazione: e' quella che il gestore valuta
     * (oc:8662).
     */
    public function getFeatureCollectionMap(): array
    {
        return $this->mapCode()?->getFeatureCollectionMap(TrailRegistryCode::MAP_SUBJECT_APPLICATION)
            ?? parent::getFeatureCollectionMap();
    }

    /**
     * Il nome di classe reale, non l'alias del morphMap.
     *
     * GeometryModel::getMorphClass() compone meccanicamente
     * 'App\Models\'.class_basename($this). Quell'alias ha senso per i modelli
     * storici, perche' `App\Models\EcTrack` esiste davvero nei progetti
     * consumer e nel database ci sono righe gia' salvate con quel valore: e'
     * compatibilita' con dati esistenti. `App\Models\TrailApplication` invece
     * non esiste in nessun consumer — l'istanza vive solo nel package — e
     * aggiungerlo al morphMap condiviso sarebbe una finzione imposta a tutti i
     * progetti che usano il package, catasto o no. La tabella delle istanze
     * nasce vuota, quindi non c'e' alcun dato storico da rispettare, che e' la
     * sola ragione per cui quegli alias esistono.
     *
     * Senza questo override risolvere `$media->model` solleva un
     * Error («Class "App\Models\TrailApplication" not found»): non si
     * riescono ne' a caricare gli allegati di un'istanza (MediaObserver
     * legge il modello per ricavare `app_id`) ne' a copiarli sul sentiero
     * all'approvazione.
     */
    public function getMorphClass(): string
    {
        return static::class;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<TrailRegistryCode, $this> */
    public function codes(): HasMany
    {
        return $this->hasMany(TrailRegistryClasses::code());
    }

    /**
     * Il codice attivo di questa istanza: quello riservato prima
     * dell'istruttoria, quello assegnato dopo l'approvazione.
     */
    public function activeCode(): HasOne
    {
        return $this->hasOne(TrailRegistryClasses::code())
            ->whereIn('status', array_map(
                fn (TrailCodeStatus $s) => $s->value,
                TrailCodeStatus::active(),
            ));
    }
}
