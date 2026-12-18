# Import da GeoHub, OSM e tassonomie

Come il package importa contenuti e tassonomie da sorgenti esterne, e come deriva gli
identifier.

## Stato attuale

### Le tre sorgenti di `ImportTaxonomyWhere`

L'Action `ImportTaxonomyWhere` ha tre handler — `handleOsmfeatures()`, `handleOsm2cai()`,
`handleGeohub()` — che condividono `HasTaxonomyWhereImportHelpers` (risoluzione dell'App dal
Select, `assignTaxonomyUserFromApp()`, sync finale delle tracce).

**Generalizzato a EcPoi (oc:8487)**: `finalizeWithTracksSync()` è stato rinominato
`finalizeWithEcSync()` e ora sincronizza sia `EcTrack` sia `EcPoi` (prima solo track); stesso
discorso per il job dispatchato da `handleGeohub()` dopo la copia geometrie, rinominato da
`SyncTaxonomyWhereTracksJob` a `SyncTaxonomyWhereJob` (nessun alias di compatibilità).

`handleGeohub()` importa solo le where GeoHub con `admin_level IS NULL` — i territori non
coperti da OSMFeatures — collegate ai contenuti di un'App, via query raw sulla connessione
`geohub` di `config/wm-geohub-import.php`. È l'unico handler dietro un gate super-admin
(`RolesAndPermissionsService::allowsUser(auth()->user())` dentro il metodo, non su
`canSee()`/`canRun()`, che resterebbero più permissivi per le altre due sorgenti) (oc:8486).

**Lookup di idempotenza a due passi**: prima `properties->>'geohub_id'`, poi fallback su
`identifier` (lo slug GeoHub) — evita di duplicare un record già creato da un'altra sorgente o a
mano con lo stesso identifier (oc:8486).

### Identifier delle tassonomie

- La regola di derivazione **non** sta nell'observer: `TaxonomyObserver` chiama
  `generateIdentifier()`, sovrascrivibile dai modelli figli. Un `if ($model instanceof X)`
  nell'observer farebbe crescere una classe condivisa da cinque modelli in tutti i progetti.
- Il guard `if (empty($identifier))` **non va rimosso**: senza, l'identifier di
  `TaxonomyActivity` e `TaxonomyPoiType` verrebbe ricalcolato a ogni rename, rompendo i
  riferimenti persistiti nella config App.
- `TaxonomyWhere::generateIdentifier()` deriva da `properties['source']` + id della sorgente,
  **mai dal nome** quando un id esiste: i nomi OSMFeatures sono assenti o in lingue arbitrarie, e
  `Str::slug()` su alfabeti non latini restituisce stringa vuota. La collisione è impossibile per
  costruzione; la collisione residua è gestita da `withCollisionCounter()`, reso `public` per
  l'import GeoHub.
- `getSourceId()` riconosce `osmfeatures_id`, `osm2cai_id` e `properties['geohub_id']`, in
  quest'ordine.
- Il backfill della migration è in SQL puro: `TaxonomyWhere` estende `Polygon`, e risalvare via
  Eloquent farebbe transitare la geometria PostGIS attraverso l'ORM (oc:8469, oc:8486).

### Import GeoHub: ID e dipendenze

- `ImportTaxonomyJob::processDependencies()` passa l'ID **GeoHub** a
  `getTaxonomyMorphableRecords()`, non l'ID locale: i due divergono e il metodo interroga il DB
  GeoHub (oc:8013). Per i POI usa `$model->properties['geohub_id']` come ID autoritativo, che
  `$this->entityId` può non essere in scenari di re-import (oc:8041).
- `processDependencies()` usa `syncWithoutDetaching()`, non `sync()`: `sync()` azzerava tutte le
  associazioni lasciando solo l'ultimo tema importato (oc:8014).
- `ImportTaxonomyThemeJob` ha un `Log::error()` nel catch che il job gemello per le activity non
  ha: senza, i fallimenti appaiono come "completed" in Horizon e non si diagnosticano (oc:8014).
- I progetti con `wm-geohub-import.php` già pubblicato devono aggiornare a mano
  `default_dependencies['app']` (o ripubblicare con `--force`) quando ne viene aggiunta una.
  `taxonomy_poi_types` era assente, il che rendeva ininfluente il fix ID nel flusso standard
  (oc:8041). `taxonomy_when` e `taxonomy_target` hanno tuttora `'job' => ''` (oc:8014).

### Import GeoHub: campi JSON e `related_url` (oc:8679)

- Le colonne json/jsonb di Geohub arrivano dal query builder come **testo**: un campo mappato in
  `config/wm-geohub-import.php` come stringa semplice (`'campo' => 'campo'`) finisce in
  `properties` come stringa, non come oggetto. Per convertirlo serve un transformer di
  `DataTransformer` (`['field' => …, 'transformer' => [DataTransformer::class, '…']]`).
- `related_url` di POI e tracce passa da `DataTransformer::relatedUrlToArray`. Quando non ci sono
  link la chiave resta in `properties` con valore `null`, non sparisce.
- Le regole stanno nel trait `NormalizesRelatedUrl`, condiviso con l'import Excel
  (`EcPoiRowProcessor`): oggetto JSON, indirizzo semplice e i tre formati trovati sui POI di Geohub
  prod — stringa JSON `"https:\/\/…"`, lista spezzata in caratteri, lista WordPress
  `[{"net7webmap_related_url":…}]`. Un elemento di lista senza etichetta vale solo se inizia con
  `http(s)://`: così una lista spezzata sporca come quella del POI 39942 dà `null` e non un link
  per ogni carattere (oc:8679).
- Altri campi json delle tracce sono ancora copiati grezzi nel mapping, e non sono verificati:
  vedi `config/wm-geohub-import.php`.

### Import GeoHub: campi vuoti presi dai dati collegati (oc:8680)

- Su Geohub un POI o una traccia con `out_source_feature_id` mostra, per alcuni campi vuoti, il
  valore dei `tags` della riga di `out_source_features` collegata (`EcPoi::setOutSourceValue()`,
  `EcTrack::setOutSourceValue()`): il campo salvato resta vuoto, il testo si calcola a ogni lettura.
  L'import lo fa una volta sola, in `GeohubImportService::fetchData()` tramite
  `applyOutSourceFallback()`, e salva in `properties` il valore preso dai `tags`.
- Si accende per entità con la chiave `out_source_fallback` del mapping in
  `config/wm-geohub-import.php`: su `ec_poi` `description` ed `excerpt`, su `ec_track` anche `from`
  e `to`, con `strip_tags` sull'excerpt preso dai `tags` come fa Geohub nelle tracce. Le altre
  entità che passano da `fetchData()` (app, layer, media, UGC, tassonomie) non hanno la chiave e
  non cambiano.
- «Vuoto» è la regola di Geohub (`isReallyEmpty()`): null, stringa vuota, array vuoto, oppure
  array la cui **prima** lingua è vuota; in quel caso il campo si sostituisce per intero, anche se
  altre lingue avevano un testo. Il controllo si fa sul dato grezzo, prima di
  `DataTransformer::jsonToArray()`, che toglie le lingue vuote e farebbe risultare pieno
  `{"it":"","en":"Hello"}`.
- Un valore preso dai `tags` non si distingue più, su Maphub, da uno salvato su Geohub; se i `tags`
  cambiano su Geohub, Maphub li riceve solo con un nuovo import.
- Dopo un reimport le tracce già pubblicate mostrano ancora i dati vecchi: l'import non riscrive il
  loro JSON su wmfe né l'indice di ricerca. Vanno lanciate l'Action «Update Tracks on AWS» sulla
  scheda dell'App e la rigenerazione dell'indice.
- L'excerpt di una traccia non ha un limite di lunghezza. Fino a oc:8680 `EcTrackObserver::saving()`
  lo tagliava a 255 byte con `substr()`: i testi presi dai `tags` sono spesso più lunghi, e un taglio
  dentro una lettera accentata lanciava `JsonEncodingException`. In Nova l'observer gira dopo il
  commit (`$afterCommit`): i dati si salvavano, ma l'utente vedeva un errore e la traccia non si
  ripubblicava.

### Import GeoHub: cosa resta degli observer (oc:8677)

L'import salva con `persistQuietly()`, senza eventi Eloquent. Della logica degli observer applica
solo la regola su `properties.name` (`AbstractObserver::syncNameIntoProperties()`, la stessa che usa
`AbstractObserver::saving()`): su ogni modello con `name` traducibile copia le traduzioni in
`properties.name`. Sui layer l'effetto si perde: `Layer::save()` riscrive `properties.name` con la
stringa nella lingua corrente subito dopo, come faceva già prima. A differenza dell'import Excel
(sezione «Import Excel»), qui la regola non è duplicata. Il resto che gli observer farebbero si
recupera a fine batch (vedi `dispatchAfterEcImportBatch()`). Le colonne dell'app (`poi_searchables`,
`track_searchables` e le altre in comune con Geohub) le copia `ImportAppJob::transformData()` per
nome di colonna, senza passare dal mapping `fields` del config.

### Import GeoHub: quali media arrivano (oc:8678)

- Con la dipendenza `ec_media`, `GeohubImportService::getEcMediaIdsForApp()` sceglie copertina
  (`feature_image`) e galleria (`ec_media_ec_track`) delle tracce dell'utente dell'app o nei suoi
  layer, e copertina (`ec_pois.feature_image`) e galleria (`ec_media_ec_poi`) dei POI con lo stesso
  `user_id` con cui `ImportAppJob` sceglie i POI da importare. Fino a oc:8678 i POI non c'erano:
  arrivavano solo le loro immagini usate anche da una traccia.
- L'app si cerca per `user_id` e si prende la prima trovata: se su Geohub l'utente ha più app, i
  layer considerati possono essere quelli di un'altra.
- Restano fuori dalla selezione i media dei layer, sia la copertina (`layers.feature_image`) sia la
  galleria (`ec_media_layer`), e la galleria delle tracce senza copertina, perché
  `getTrackIdsFromMediaIds()` trova le tracce partendo dalle copertine. Un media selezionato per
  un'altra via si collega comunque anche ai layer.
- Lo scoping delle tassonomie (`getUsedTaxonomyGeohubIdsForApp()`, oc:8094) riusa la stessa
  selezione: un'app porta anche le tassonomie agganciate ai media dei suoi POI.
- Un media si collega a ogni POI, traccia e layer che su Geohub lo usa; per ognuno si prende il
  primo modello locale con quel `properties->geohub_id`
  (`EcMediaImportService::findEcMediaRelatedModels()`). Se non ne trova nessuno il job registra
  l'errore «No related model found for EC Media» e risulta completato: `ImportEcMediaJob` cattura
  ogni eccezione, quindi un batch con 0 job falliti non dimostra che tutte le immagini siano
  arrivate. Va guardato il log `wm-package-failed-jobs`: le immagini perse per un errore di rete si
  recuperano rilanciando lo stesso comando. Il modello manca quando il batch
  dei media gira prima di quello dei POI (vedi «Ordine e transazioni») e quando un consumer importa
  `ec_media` senza `ec_poi` (per esempio lo script `01-import-app-from-geohub.sh` di osm2cai2, che
  sta fuori da questo repo).
- Per dare le immagini a POI già importati si rilancia solo
  `wm:import-from-geohub app <id> --dependencies=ec_media`: un media con lo stesso `geohub_id` già
  presente sul modello si aggiorna, non si duplica. Una copertina che è anche in galleria su Geohub
  diventa un solo media locale, con `order_column = 0`. Per la galleria l'import non imposta un
  ordine: solo la copertina ha `order_column = 0`.
- **Dopo quel comando vanno ripubblicate le tracce**, con l'Action «Update Tracks on AWS» sulla
  scheda dell'App. A fine batch si rigenera solo `pois.geojson`, che l'app legge per i POI aperti
  dalla mappa; per un POI aperto da una traccia legge invece `related_pois` dal JSON della traccia su
  wmfe (`EcTrackPropertiesBuilder`), e l'import non lo riscrive: lì le immagini mancano finché la
  traccia non viene ripubblicata.
- **Quel comando non tocca solo i media**: prima delle dipendenze rifà l'import dell'App. Le colonne
  in comune con Geohub, compresa la home (`config_home`), tornano ai valori di Geohub e il
  `config.json` si ripubblica subito. Sui media già importati riscrive tutte le `custom_properties`:
  didascalia, autore e credits scritti in Nova (`ImageCredits`) si perdono. Su un'app già lavorata in
  Nova va controllato prima cosa c'è da salvare.

### Import da OSM

- L'Action `ImportEcPoiFromOsm` è registrata di default in `EcPoi::actions()` con `canSee` **e**
  `canRun` su `RolesAndPermissionsService::allows()`: `canSee` da solo non blocca l'esecuzione
  diretta, il gate è lato server (oc:8239).
- `OsmPoiImporter::findExistingEcPoiByOsmid()` filtra sempre per `app_id`: senza, due App sullo
  stesso DB con lo stesso `osmid` si sovrascriverebbero a vicenda (oc:8239).
- `OsmfeaturesClient::getAdminAreasIds()` non deve ripiegare su `reset($nameObj)`: l'endpoint
  `admin-areas/list` espone solo le traduzioni `name:<lang>`, mai il tag `name` base, che va
  letto dal dettaglio (oc:8469).
- Nessun `User-Agent` custom su `OsmClient`: rischio noto di rate-limit condiviso fra consumer
  che importano in parallelo, non risolto (oc:8239).

### Sincronizzazione taxonomy_where: generalizzata a EcPoi (oc:8487)

`GeometryComputationService::syncTracksTaxonomyWhere()` (solo `EcTrack`, tipo `MultiLineString`) è
stato generalizzato in `syncTaxonomyWhere(string|GeometryModel $model, ?int $modelId = null)`, che
copre anche `EcPoi` (`Point`) e accetta uno scoping opzionale a un singolo id. Rename senza alias
di compatibilità — decisione esplicita, nessun consumer esterno noto lo chiamava direttamente.

Il meccanismo è agganciato in più punti, tutti generalizzati a entrambi i modelli:
- Path automatico al salvataggio (`EcPoiService`/`EcTrackService::updateDataChain()`/`createDataChain()`),
  via un job scoped-per-record (`SyncModelTaxonomyWhereJob`) che sostituisce il vecchio
  `UpdateModelWithGeometryTaxonomyWhere` (via API OSMFeatures, solo Italia) su tutti i call site EC —
  UGC resta sul vecchio meccanismo.
- Azione Nova unica bulk `SyncEcTaxonomyWhereAction` (sostituisce `SyncTracksTaxonomyWhereAction`),
  dispatch in coda.
- L'hook automatico a fine batch di import (`ImportAppJob::attachBatchCompletionCallback()`, che
  chiama `dispatchAfterEcImportBatch()`) — risolve la causa per cui i contenuti importati restavano
  senza `taxonomy_where` (`persistQuietly()` disabilita gli observer durante l'import). Per i POI il
  ricalcolo è in catena prima di `BuildAppPoisGeojsonJob`, con un `catch` che rigenera il file anche
  se il ricalcolo fallisce; il batch delle immagini rigenera solo il file (oc:8677).

**Due comportamenti diversi sul "non trovo nulla in locale", a seconda del path** (oc:8487,
ripresa 2026-09-23) — `syncTaxonomyWhere()` ha un terzo parametro `?bool $preserveOnNoMatch =
null`, derivato da `$modelId` se non passato esplicitamente:

- **Path scoped-per-record** (`$modelId` valorizzato → `preserveOnNoMatch` default `false`):
  se non trova un'intersezione locale, `SyncModelTaxonomyWhereJob` **tenta un fallback via API
  OSMFeatures** (la stessa chiamata del vecchio meccanismo) prima di arrendersi. Se nemmeno l'API
  trova nulla, il campo viene **azzerato esplicitamente** — nessun valore precedente viene
  preservato: ogni ricalcolo riflette sempre lo stato vero (DB locale → API → vuoto). La scrittura
  finale del fallback è protetta da una guardia (`GeometryComputationService::writeTaxonomyWhereIfEmpty()`)
  che non sovrascrive un match locale arrivato nel frattempo (es. durante la chiamata HTTP).
- **Path bulk** (`$modelId` assente → `preserveOnNoMatch` default `true`, usato esplicitamente da
  `SyncTaxonomyWhereJob` e da `HasTaxonomyWhereImportHelpers::finalizeWithEcSync()`): nessun
  fallback via API. Se non trova un'intersezione locale, **lascia invariato** il valore esistente
  (upgrade-only) invece di azzerarlo — è la mitigazione di codice al rischio di azzeramento di
  massa quando la copertura locale è insufficiente (dettaglio storico sotto).

### Import Excel

`EcPoiRowProcessor::apply()` deve sincronizzare `properties['name']` da `getTranslations('name')`
dopo il loop: `saveQuietly()` bypassa `AbstractObserver::saving()`, che normalmente fa la sync.
La logica è quindi duplicata fra observer e processor — debito accettato per tenere il fix
minimale. `EcTrackRowProcessor` non è affetto, non usa `setTranslation` per il nome (oc:8063).

## Come ci siamo arrivati

- **Tutti i campi che Geohub ricava dai `tags`** (oc:8680, non fatto): sulle tracce Geohub ne
  ricava 18 (anche `distance`, `ascent`, `ref`, `cai_scale`, `difficulty`, `related_url`…). Il
  ticket chiedeva solo testo breve, descrizione, partenza e arrivo, e la dev ha tenuto quei 4; gli
  altri restano un possibile ticket a parte. Attenzione: i 9 campi calcolati dal DEM (`distance`,
  `ascent`, `descent`, `ele_*`, `duration_*`) non si possono aggiungere a `fields` e basta, perché al
  ricalcolo `EcTrackService::updateManualData()` li copierebbe in `manual_data` come correzioni
  manuali. Allo stesso modo Geohub toglie l'HTML da **ogni**
  excerpt di traccia, l'import solo da quello preso dai `tags`.
- **Due copie della logica di `related_url`** (oc:8679, superata): nel primo ciclo
  `DataTransformer::relatedUrlToArray` copiava `EcPoiRowProcessor::normalizeRelatedUrlToAssoc`, con
  un commento incrociato, per non toccare l'import Excel. La review dell'overview l'ha scartata:
  nel package non c'erano altre logiche copiate, e per i normalizzatori il modello è un trait
  condiviso (`NormalizesHexColor`).
- `handleGeohub()` chiamava `syncTracksTaxonomyWhere()` in modo sincrono subito dopo il dispatch
  asincrono dei job di geometria, come fanno ancora gli altri due handler: è una race condition —
  la sync trova sempre geometrie vuote e riporta "0 tracks". Corretto solo per GeoHub con
  `Bus::batch($jobs)->then(fn () => SyncTaxonomyWhereTracksJob::dispatch())` (rinominato in
  `SyncTaxonomyWhereJob` da oc:8487, generalizzato a EcPoi). **Lo stesso difetto esiste ancora in
  `handleOsmfeatures()`/`handleOsm2cai()`**: considerato mai osservato in oc:8486, **è stato
  osservato in oc:8588** su camminiditalia. Dopo l'import di regioni e comuni, il ricalcolo
  automatico ha lasciato tutte le 1285 tracce con la sola regione, perché le geometrie dei
  comuni arrivavano dopo dai job di dettaglio. Mitigazione in oc:8588: `wm:resync-taxonomy-where`
  avvisa se ci sono where senza geometria. La correzione nell'import resta da fare.
- Prima di oc:8486 l'Action non aveva alcuna copertura di test, su nessuna delle tre sorgenti.
- **`syncTaxonomyWhere()` faceva un `UPDATE` incondizionato ovunque, gestito solo operativamente**
  (fino a oc:8487, ripresa 2026-09-23): se la copertura locale era insufficiente, il sync azzerava
  qualsiasi `taxonomy_where` già presente, su ogni path (scoped e bulk). Misurato (2026-09-16, DB
  di sviluppo Maphub): con sola copertura locale Corsica/Francia/2x Sardegna (4 poligoni, nessuno
  sull'Italia continentale), un lancio del sync avrebbe azzerato 93 `EcPoi` su 93 con
  `taxonomy_where` allora popolato (dati region+comune da OSMFeatures). La mitigazione era solo
  operativa: importare where sufficienti prima di lanciare il sync su un'app. Superato dal
  parametro `preserveOnNoMatch` (vedi "Stato attuale" sopra): il path bulk ora ha una mitigazione
  di codice (upgrade-only), il path scoped ha il fallback via API che rende l'azzeramento un esito
  legittimo (non trovato da nessuna parte) invece che una perdita di dati per copertura locale
  incompleta. La procedura di sequencing manuale resta comunque valida per il solo path bulk.

## Trappole dell'import, raccolte dai cantieri

**Ordine e transazioni**

- `GeohubImportService::MODEL_IMPORT_ORDER` **non garantisce l'ordine**: il path di produzione
  (`ImportAppJob::queueEntityImport()`) dispatcha un `Bus::batch()` indipendente per dipendenza,
  senza chaining. L'ordine vale solo per `importAll()` da CLI (oc:8094).
- Un errore Postgres non gestito dentro un batch sincrono **aborta la transazione per tutte le
  query successive**, incluso il tracking del batch: il comando fallisce con
  `current transaction is aborted`, che nasconde la causa vera (oc:8158).
- Un `catch` che logga senza `throw` fa apparire il job **completato** su Horizon: nessun retry,
  nessun fallimento visibile. La convenzione di `BaseImportJob`/`BaseUgcImportJob` è rilanciare
  sempre (oc:8158). Sotto `QUEUE_CONNECTION=sync` il `release()` non rimette il job in coda: i
  retry manuali non si riproducono in locale (oc:8158).

**Pivot e match**

- `syncWithoutDetaching([$id => $pivotData])` con pivot data **non vuoto** chiama
  `updateExistingPivot()` anche su un pivot già esistente, sovrascrivendo valori reali (es.
  `duration_forward`/`backward` azzerati a ogni re-import). Con array vuoto non tocca nulla:
  serve l'exists-check prima di `attach()` (oc:8094).
- Il match per identifier ha un fallback `LIKE '%…%'`: su 502 `taxonomy_themes` reali produce 33
  collisioni di sottostringa. Il match esatto va tentato **prima** (oc:8094).
- `getTaxonomyMorphableRecords()` fa `whereIn()` senza batching: per una taxonomy molto diffusa
  supera il limite PDO di 65.535 parametri — ancora senza chunking (oc:8094).
- `import_mapping.*.relations.morphable_models` usa la chiave `media` per
  `taxonomy_activity`/`poi_types` e `ec_media` per `taxonomy_theme`: non è una fonte affidabile
  da cui derivare un FQCN (oc:8094).

**Dati e colonne**

- `users.app_id` ha lo stesso nome e significato incompatibile fra i due sistemi: stringa SKU su
  GeoHub, intero FK in locale. Va esclusa esplicitamente dalla copia cieca delle colonne
  (oc:8158).
- `BaseImportJob::transformData()` forza `user_id` al proprietario dell'app quando c'è `app_id`:
  corretto per gli EC, sbagliato per gli UGC, che hanno un autore proprio — i job UGC devono
  sovrascriverlo (oc:8158).
- `json_decode()` di una stringa malformata ritorna `null`, non `[]`: il `?? '{}'` copre solo la
  chiave assente, serve un cast esplicito prima del `foreach` (oc:8094).
- `DataTransformer::jsonToArray` e `nullableJsonToArray` vanno in `TypeError` quando il JSON
  decodificato non è un array (`"false"` → `array_filter(false)`): non usarli su campi che su
  Geohub possono contenere scalari (oc:8679).
- Un `LineString` con un solo punto fa fallire persino `ST_GeomFromWKB()` a livello Postgres: non
  si intercetta con una query PostGIS, serve parsare i byte (E)WKB in PHP (oc:8158).
- `get_headers($url, 1)[0]` ritorna `false` su URL irraggiungibile, e
  `EcMediaImportService` lo tratta come «non è un'immagine» — messaggio fuorviante, corretto solo
  nel path UGC (oc:8158).

**Compatibilità e configurazione**

- `UniqueConstraintViolationException` esiste solo da Laravel 11, ma il package dichiara
  `^10.0 || ^11.0 || ^12.0 || ^13.0`: va intercettata `QueryException` con SQLSTATE `23505`
  (oc:8158).
- Doppia whitelist delle dipendenze — `ImportAppJob::getAllowedDependencies` (contiene gli UGC) e
  quella di default da config. Se non allineate, `--dependencies=...,ugc_poi` viene scartato
  **silenziosamente** (oc:8158).
- `GeohubImportService::$logger` è un `Illuminate\Log\Logger` concreto catturato nel costruttore:
  `Log::spy()` non intercetta quei log, va mockata la classe concreta e iniettata via reflection
  (oc:8094).
- `Wm\WmPackage\Models\UgcMedia` **non esiste**, ma è ancora referenziata da
  `AppClassificationService` (endpoint attivo `ranked_users_near_pois.json`) e da
  `GeometryComputationService` (oc:8158).
