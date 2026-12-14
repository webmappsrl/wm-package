---
paths:
  - "src/Jobs/**"
  - "src/Commands/**"
  - "src/Imports/**"
  - "src/Services/**"
---

# Trappole: job, code e import

Si applica quando tocchi job, comandi artisan, import o servizi del package.

- Modificare una classe Job **non ha effetto su un worker Horizon già in esecuzione**: gira con la
  classe caricata in memoria prima della modifica, il batch resta fermo e non c'è alcuna eccezione
  visibile. Riavvia il worker prima di verificare.
- Un `catch` che logga senza rilanciare fa apparire il job **completato** su Horizon: nessun retry,
  nessun fallimento visibile (oc:8158, oc:8014).
- Un errore Postgres non gestito dentro un batch sincrono aborta la transazione per tutte le query
  successive, e il messaggio che vedi nasconde la causa vera (oc:8158).
- `MODEL_IMPORT_ORDER` non garantisce l'ordine: in produzione ogni dipendenza è un `Bus::batch()`
  indipendente, senza chaining (oc:8094).
- `syncWithoutDetaching()` con pivot data non vuoto **sovrascrive** un pivot esistente: serve
  l'exists-check prima dell'`attach()` (oc:8094).
- Non chiamare una sync sincrona subito dopo il dispatch asincrono di job che ne producono
  l'input: è una race condition che riporta zero risultati senza errori (oc:8486).
- Un job `ShouldBeUnique` con lock su `CACHE_STORE=database`, dispatchato dentro una transazione
  (es. un salvataggio Nova), fa fallire con `25P02` su PostgreSQL se la riga di lock esiste già —
  `DatabaseLock::acquire()` (Laravel) prova un `INSERT` e ripiega su `UPDATE` nello stesso
  try/catch, e Postgres blocca tutte le query dopo la prima fallita nella stessa transazione. Usa
  `uniqueVia() { return Cache::store('redis'); }` (oc:8564, pattern preesistente in
  `BuildAppPoisGeojsonJob`).
- Nelle query raw con binding posizionali l'operatore jsonb `?` va scritto `??`, altrimenti PDO lo
  prende per un segnaposto (oc:8588).
- Niente commenti `--` con token tipo `:parola` (per esempio `oc:8588`) dentro una query raw:
  sotto PHP < 8.4 PDO non salta i commenti e può leggerli come segnaposti nominati, in conflitto
  con quelli posizionali. I commenti vanno nel PHP (oc:8588).
- `$this->confirm()` in un comando lanciato senza terminale (`--no-interaction`, scheduler,
  `Artisan::call`) restituisce il default senza chiedere: un comando che chiede conferma deve
  avere un `--force` e fallire se la conferma manca (oc:8588).
- `Bus::chain()` non rispetta `ShouldBeUnique` del primo job: `PendingChain::dispatch()` passa dal
  `Dispatcher` e non da `PendingDispatch`, dove vive il controllo. Per non accodare due volte una
  catena prendi un lock esplicito prima del dispatch, come `MultiLineString::acquireDemLock()`
  (oc:8660).
- `Bus::chain()` si ferma al primo job che fallisce, e i successivi non partono: se uno deve
  partire comunque serve un `->catch()` che lo lanci (oc:8677, `ImportAppJob::dispatchAfterEcImportBatch()`).
  Le catene di EcTrack che pubblicano passano da `EcTrackService::dispatchChainWithFallback()`, che
  al fallimento accoda le classi di ripiego che il chiamante gli passa (PBF e pubblicazione): una
  catena nuova di EcTrack che pubblica va accodata da lì, non con `Bus::chain()` diretto (oc:9050).
  Non rinominare `EcTrackService::dispatchFallbackJobs()`: il nome è serializzato nei payload in coda.
- `ST_Length(geom::geography)` su una geometria 3D conta anche i dislivelli: per una lunghezza in
  pianta usa `ST_Length(ST_Force2D(geom::geometry)::geography)` (oc:8719).
- Per confrontare una geometria UGC salvata con una ricostruita non usare `ST_Equals`, che è
  esatto e la dà diversa per differenze di arrotondamento: usa `ST_HausdorffDistance` con la
  tolleranza `UgcTrackCleanupService::SAME_GEOMETRY_TOLERANCE_DEGREES` (oc:8719).
- **Rinominare un listener o un job rende irrisolvibili i payload già in coda**: il nome della
  classe è serializzato lì dentro, e al retry il worker muore con `ReflectionException: Class … does
  not exist`. Dopo un deploy che rinomina serve `horizon:terminate`, e i job accodati prima vanno
  rilanciati — per le conversion, `media-library:regenerate --ids=` (oc:9080, stessa ragione per cui
  `EcTrackService::dispatchFallbackJobs()` non si rinomina).
