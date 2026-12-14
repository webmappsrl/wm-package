# App, `config.json` e funzioni di prodotto

Cosa finisce nel `config.json` che il frontend consuma, e le scelte che lo governano: theme,
condivisione social, preferiti, asset. Deep link e QR verso l'app hanno una pagina a sé:
[link-e-qr-code-verso-l-app.md](link-e-qr-code-verso-l-app.md).

## Stato attuale

### Il contratto di scrittura

`AppObserver::saved()` chiama `writeAppConfigOnAws()` — quindi `config()`, che concatena 12+
sezioni — **sincronamente dentro il salvataggio Nova**. Un'eccezione in una qualsiasi sezione
blocca con 500 il salvataggio di *qualsiasi* campo dell'App, non solo quello toccato: ogni lettura
di `properties->*` va difensiva (`??`, `is_array()`, `empty()`) (oc:8367).

Lo stesso observer scrive su AWS anche per un'App appena creata: nei test serve
`App::factory()->createQuietly()` (oc:7749, oc:8242).

### Rigenerazione asincrona da cambi su Layer

Oltre al percorso sincrono di `AppObserver::saved()` (sopra), `config.json` si rigenera anche in
modo **asincrono** via `UpdateAppConfigJob::dispatch($appId)`, dispatchato da più punti (almeno
8): `LayerObserver`, `TileObserver`, `FeatureCollection`, `FeatureCollectionService`,
`ImportAppJob` (due punti, batch layer e fallback sincrono), `RecalculateAppLayerAttributesAction`
(consumer), `RecalculateLayerAttributesJob` (consumer), e `LayerMediaObserver` (nuovo, vedi
sotto).

**Un cambio isolato di un media (logo o immagine) su un `Layer` non faceva scattare nessuno di
questi trigger** (oc:8564): `LayerObserver::updateAppConf()` è gated su
`wasChanged('properties')`, che un upload/rimozione di media non tocca mai; nessun altro punto
osservava eventi `Media`. `LayerMediaObserver` (`src/Observers/LayerMediaObserver.php`,
registrato in aggiunta a `MediaObserver` su `Media::booted()`) chiude questo gap: su
`created`/`deleted` di un media di **qualsiasi** collection di un Layer, dispatcha
`UpdateAppConfigJob` con lo stesso delay di 10s (`->delay(now()->addSeconds(10))`) usato da
`LayerObserver::updateAppConf()`, per lasciare tempo alle conversion (thumbnail, registrate per
l'intero modello da `GeometryModel::registerMediaConversions()`, non per singola collection) di
generarsi prima della rigenerazione. `logo_image` legge sempre l'originale
(`getFirstMediaUrl('logo')`); `feature_image` legge esplicitamente la thumbnail
(`MediaService::getThumbnailUrl()`) — solo il secondo avrebbe davvero bisogno del delay, ma è
applicato a entrambi per semplicità.

**`ShouldBeUnique` su Postgres, dentro una transazione, richiede `uniqueVia()` su Redis** — non
scontato, e riguarda ogni futuro job unico dispatchato da un salvataggio Nova. `UpdateAppConfigJob`
implementa `ShouldBeUniqueUntilProcessing` (oc:8488, oc:8959) con lock di default su `CACHE_STORE=database`.
`Illuminate\Cache\DatabaseLock::acquire()` prova un `INSERT` e, se fallisce per chiave duplicata,
ripiega su un `UPDATE` nello **stesso** try/catch — su PostgreSQL una query fallita dentro una
transazione blocca (`25P02`) tutte le query successive nella stessa transazione, quindi anche
l'`UPDATE` di fallback fallisce. Nova avvolge ogni salvataggio risorsa in una transazione
(`ResourceUpdateController`), quindi qualunque dispatch di un job `ShouldBeUnique` con lock su
database, quando la riga esiste già, fa fallire con 500 il salvataggio che lo dispatcha —
indipendentemente da quale osservatore lo scatena. Fix: `uniqueVia(): Repository { return
Cache::store('redis'); }` — pattern già preesistente e idiomatico nel package
(`BuildAppPoisGeojsonJob::uniqueVia()`, non introdotto da oc:8564). **Debito noto**: altri job
`ShouldBeUnique`/`ShouldBeUniqueUntilProcessing` nel package/consumer (`UpdateLayerGeometryJob`,
`ReindexEcTrackSearchableJob`, `SyncAutoLayerAfterPoiTaxonomyChangeJob`,
`SyncAutoLayerAfterTrackTaxonomyChangeJob`, `DispatcherAppPbfsDebouncedJob`,
`RecalculateLayerAttributesJob` del consumer) non hanno `uniqueVia()` e restano esposti allo
stesso rischio se dispatchati da dentro una transazione — non risolti in oc:8564.

**`Bus::fake()` non isola i test da questo lock**: l'acquisizione (`UniqueLock::acquire()`) gira
in `PendingDispatch::shouldDispatch()`, dentro `__destruct()`, **prima** che il Dispatcher fake
sostituisca quello vero — quindi un test che dispatcha un job `ShouldBeUnique` con
`uniqueVia()` su Redis dipende comunque da una connessione Redis reale, anche sotto
`Bus::fake()`. In un test serve `config(['cache.stores.redis.driver' => 'array'])` per isolarsi
davvero (vedi `tests/Feature/LayerMediaObserverTest.php`, stesso workaround già presente in
`tests/Unit/Models/EcPoiAppRelationTest.php` per `BuildAppPoisGeojsonJob`). La CI del package
(`run-tests.yml`) non provisiona un servizio Redis — solo Postgres.

### Filtro dei tipi di POI (`MAP.filters.poi_types`)

Il filtro (presente solo se `filter_poi_type` è acceso sull'App) elenca i tipi distinti dei POI
che la mappa mostra: quelli di `App::globalEcPois()`, cioè `app_id` dell'App e `global = true`
(tutti i POI dell'App se la colonna `global` non esiste). È lo stesso metodo che usa
`getAllPoisGeojson()` per `pois.geojson`, così filtro e mappa non possono divergere. Il gemello
`MAP.filters.poi_type` (app precedenti alla .45) ha le stesse opzioni. Il frontend (`wm-core`)
mostra una voce solo se sulla mappa ha almeno un POI (oc:8911).

`pois.geojson` e config si rigenerano da un punto solo, `AppPoiOutputsService::dispatchRegeneration()`,
chiamato da `TaxonomyPoiTypeablesObserver` (collegamento o rimozione di un tipo) e da
`EcPoiObserver::saved`/`deleted`. Al salvataggio di un POI la config si rigenera solo se il POI è
nuovo o se cambiano `global` o `app_id`: sono gli unici cambi del POI che toccano il filtro. Le
regole del servizio (oc:8911):

- entrambi i job vanno in coda con `->afterCommit()`: con `after_commit = false` sulla coda Redis
  dei consumer, un worker veloce leggerebbe i dati prima del commit della transazione Nova;
- la config non va in coda finché `ImportAppJob::layerBatchIsPublishReady()` è falso: durante
  l'import Geohub dei layer dell'App, e anche dopo un batch layer fallito o annullato finché scade
  il segnale in cache (6 ore). L'import collega i tipi con gli eventi attivi, e la config va
  scritta solo a layer batch integro (oc:8488). Salvare l'App in Nova la rigenera comunque.

Da oc:8959 il lock di `UpdateAppConfigJob` si libera quando il job parte, e `WithoutOverlapping`
per app impedisce che due esecuzioni scrivano insieme: una modifica arrivata mentre il job sta già
costruendo la config si accoda e viene applicata. Prima, con `ShouldBeUnique`, veniva scartata fino
alla modifica successiva. Quel limite resta per `BuildAppPoisGeojsonJob` (oc:8911).

Debito noto (oc:8911):
- il ramo `poi_type` di `AppController::getFeaturesByAppAndTerm`
  (`/api/app/webapp/{app}/taxonomies/poi_type/{term_id}`) cerca ancora i POI con `user_id` del
  proprietario dell'App. Nessun frontend lo chiama (`webmapp-app`, `wm-webapp`, `wm-elements`,
  `wm-layer-map`); non è escluso che lo usi qualche backend;
- la modifica in blocco di `global` (`BulkEditAction`) salva con `saveQuietly()`: non rigenera né
  la config né `pois.geojson`;
- su Laravel 11 (carg) un rollback della transazione dopo il dispatch non libera il lock unico del
  job, che resta preso fino a `uniqueFor`; da Laravel 12 lo libera `Queue::enqueueUsing()`.

### Immagine delle tassonomie nei caroselli della home (`HOME`)

Un elemento di un box `horizontal_scroll` con `image_url` vuoto (o di soli spazi) esce nel
`config.json` con la thumbnail 400×200 dell'immagine della tassonomia scelta; un `image_url`
compilato vince. L'`item_type` del box dice quale tassonomia cercare: `activities` sono le
`TaxonomyActivity`, `poi_types` i tipi di POI — che un'immagine non possono averla e restano come
sono — e **qualunque altro valore è l'identifier di una tassonomia di `taxonomy_terms`**, i cui
elementi sono i suoi termini. È la stessa convenzione di `properties.taxonomies` nel dettaglio,
dove le tassonomie storiche hanno chiavi fisse e le altre compaiono con il proprio identifier.

I layout di quei caroselli non sono scritti nel codice: la Resource `App` ne genera uno per ogni
tassonomia accesa sull'app, più quelle già citate in `config_home` — altrimenti spegnerne una
cancellerebbe il box salvato al primo salvataggio. Il dettaglio è nei docblock di
`HomeTaxonomyImageResolver` e `TaxonomyImageConfigRefresher` (oc:9080). Perché è fatto così:

- **L'URL si aggiunge alla scrittura del `config.json`, non si salva in `config_home`**: nel form
  di Nova il field `Image URL` resta vuoto, e il carosello segue l'immagine attuale dell'attività
  senza che qualcuno debba risalvare l'App (oc:9080).
- **Finché la thumbnail non è generata l'elemento esce con `""`**: con un URL che risponde 404
  `wm-core` mostra un'immagine rotta invece della sua foto di ripiego
  (`box/box/box.component.html`, `[src]="data.image_url?data.image_url:defaultPhotoPath"`,
  verificato su `develop` il 2026-12-01) (oc:9080).
- **La riscrittura parte quando la thumbnail è pronta** (`ConversionHasBeenCompletedEvent`), non
  dopo un ritardo fisso: le conversion stanno sulla coda `default` con quelle dell'import, e
  un'attesa fissa può finire prima del file. Per i media dei layer resta invece il ritardo di 10
  secondi di `LayerMediaObserver` descritto sopra (oc:9080).
- **Un'immagine sola per attività** (collection `default` `singleFile()`): il carosello non deve
  scegliere fra più foto, e un riordino in Nova non scatenerebbe nessuna riscrittura (oc:9080).
- **Un'immagine sola per tassonomia** vale anche per i termini: `TaxonomyTerm` non deriva da
  `GeometryModel`, quindi dichiara da sé collection e conversion, con `User` come precedente
  (oc:9080).
- **Chi configura vede cosa otterrà**: la select dell'elemento segnala le tassonomie senza
  immagine, e la detail view mostra un'anteprima con la miniatura, il nome tradotto e l'icona.
  L'anteprima passa dallo stesso `HomeTaxonomyImageResolver` che scrive il file, così non può
  divergere da ciò che l'app riceve; l'`image_url`, scritto a mano, è sanificato con `e()` (oc:9080).
- Il media di un'attività si crea solo grazie a un alias nella `morphMap`; per un `TaxonomyTerm`
  quell'alias **non serve**, perché non eredita `getMorphClass()` da `GeometryModel`: vedi la
  trappola in `.claude/rules/modelli.md` (oc:9080).

### Theme

Lo storage resta `properties->theme->*` in **snake_case** (`primary_color`, `secondary_color`,
`tertiary_color`, `default_feature_color`, `font_family_header`, `font_family_content`); nessuna
migrazione dati. `AppConfigService::THEME_KEY_MAP` è l'unico punto che traduce verso le chiavi
camelCase attese da `ITHEME` in wm-core (`primary`, `secondary`, `tertiary`,
`defaultFeatureColor`, `fontFamilyHeader`, `fontFamilyContent`). Stesso pattern già in produzione
su geohub (`ConfTrait`).

- Nessuna chiave vuota o `null` entra nell'array `THEME`: il frontend applica i propri default.
- `config_section_theme()` valida anche il **formato** colore, non solo presenza e tipo: un
  `preg_match` sulle sole chiavi che finiscono in `_color`. I due campi font restano testo libero.
  Il gap era raggiungibile solo scrivendo direttamente su `properties->theme->*`, bypassando la
  regex di Nova.
- La regex del color picker tollera 3 o 6 cifre; il campo Nova `Color` è un `<input type="color">`
  nativo che produce sempre 6 — il ramo a 3 serve ai valori scritti via API o tinker. La notazione
  con alpha è esclusa: `theme.ts::getCSSVariables()` assume sempre un array RGB a 3 componenti.
- `hexToRgba()` va **sempre** preceduto da `sanitizeHexColor($value, $fallback)`
  (`src/helpers.php`), su qualunque valore, anche quelli "già corretti altrove" — `fill_color` e
  `stroke_color` delle `FeatureCollection` sono campi Nova di testo libero, senza validazione, e
  passano dallo stesso percorso.
- Il tab "Theme" espone oggi 4 color picker: `primary`, `secondary`, `tertiary`,
  `default_feature_color`. `success`/`warning`/`danger` sono fuori in via definitiva (oc:8367).

**Cambio visivo retroattivo, voluto**: ogni App con quei colori già impostati cambierà aspetto al
primo save dopo il deploy. Nessun comando di backfill, un re-save rigenera il `config.json`.

Restano orfane ma inerti le colonne DB `apps.primary_color`, `font_family_header`,
`font_family_content`, `default_feature_color`: non rimosse, nessun altro consumer trovato
(oc:8367).

### Deep link, QR e well-known registry

Spostati in [link-e-qr-code-verso-l-app.md](link-e-qr-code-verso-l-app.md), insieme al link unico
dell'App (oc:8803).

### Condivisione su Instagram/Facebook Stories

`POST /api/share-story-image` è **stateless**: cerca la `UgcTrack` per `properties->uuid`,
verifica l'ownership (403 se non è dell'utente, 404 se l'uuid non esiste) e deriva l'app da
`$ugcTrack->properties['app_id'] ?? $ugcTrack->app_id`. **Mai** da un `app_id` inviato dal client:
è ciò che elimina alla radice il rischio che un utente ottenga lo `story_frame` di un'altra app.

Il compositing sta in `StoryShareImageService` (non in `MediaService`, che ha responsabilità
ristretta a `exif()`): screenshot mappa di qualunque aspect ratio + statistiche + `story_frame` in
un'immagine 1080×1920, con le coordinate in `StoryImageLayout`. I font sono vendorizzati
(`resources/fonts/DejaVuSans{,-Bold}.ttf`) per avere lo stesso rendering a prescindere
dall'ambiente. Nessun rate-limit dedicato, solo la validazione dei 10MB sullo screenshot
(oc:8183).

La mappa la disegna `MapRenderService`: `render(UgcTrack …)` è un involucro del metodo generico
`renderLayers()`, e l'immagine UGC è rimasta identica al pixel, fissata da un test di
caratterizzazione sull'md5 del PNG (oc:8702).

`renderLayers()` accetta anche etichette di testo facoltative (`labels`: testo, lon/lat, colore,
corpo, contorno, font), centrate sul punto e disegnate per ultime; un'etichetta che si
sovrapporrebbe a una già disegnata si salta. Le usa l'immagine del cammino completato del
passaporto in camminiditalia (oc:8703); chi non le passa ottiene la stessa immagine di prima.

### Preferiti sui layer

Trait `Favoriteable` su `Layer`, mirror di `EcTrack`; endpoint
`layer/favorite/{add,remove,toggle,list}`. Nessuno scoping `app_id`: il legame è Layer↔App, non
Layer↔Utente. Il flag `show_favorites` vive in `properties` (nessuna migration) ed è esposto come
`OPTIONS.showFavorites` in camelCase; il campo Nova sta nel tab "Frontend". `list()` usa
`MediaService::getThumbnailUrl()` (400×200), non `getFirstMediaUrl()` — pattern consolidato per le
risposte leggere (oc:8176).

### Asset e icone dell'API

- `getOrDownloadIcon()` usa `getMedia($type)->first()` come unica fonte: `isset($app->$type)`
  controlla la colonna DB, che con l'upload via Spatie è sempre `null`, e restituisce sempre
  `false` per le media collection. Nessun fallback sulla colonna — un'app con solo la colonna
  valorizzata riceve 404, comportamento atteso e diagnosticabile.
- `$mediaItem->mime_type` è il campo nativo corretto; `getCustomProperty('mime-type')` può essere
  `null` (oc:7913).
- `($disk->getConfig()['driver'] ?? 'local')`: il fake disk dei test non ha la chiave `driver`, e
  `local` è il default semanticamente giusto.
- **Naming misto, deliberato**: nel `config.json` le chiavi sono camelCase (`APP.myPaths`,
  `APP.myDownloads`), mentre media collection Spatie, route API e attributi Nova restano
  snake_case.
- `icon_notify` e `logo_homepage` hanno route e metodi controller ma **non** hanno
  `registerMediaCollections()` né campi Nova: non usarli come pattern di riferimento (oc:7480).
- Gli URL in `config.json` passano da `getFirstMediaUrl()`, non da `route()`: evita il conflitto
  fra i due gruppi `webmapp` che condividono `->name('webmapp.')` in `routes/api.php` (oc:7480).

### Altri campi App

- `AppController::layer()` ha un `if ($layer->feature_image)` sempre falso: codice vestigiale
  copiato dal pattern `EcTrack`, `Layer` non ha quell'attributo (oc:8272).
- `App::author()` è un `belongsTo(User::class)` che inferirebbe `author_id`, ma la colonna è
  `user_id`: la FK esplicita è obbligatoria (oc:7749, oc:8242).
- La dipendenza visiva auth → geolocalizzazione in Nova: in detail un `Text` `onlyOnDetail()`
  `asHtml()` mostra un'icona verde o rossa; in edit `mobileAuthDependent()` tiene il grayed-out, e
  il Boolean usa `->onlyOnForms()` (non `hideFromIndex()`) per non duplicarsi in detail.
  `AppConfigService` non è toccato: il config riflette sempre il valore reale nel DB (oc:7852).

## Come ci siamo arrivati

- `config_section_map()` leggeva `$this->app->primary_color`, una colonna DB reale mai scritta da
  Nova: restava sempre al default `#de1b0d` della migration, indipendentemente dal colore scelto
  dall'admin. Corretto leggendo `properties['theme']['primary_color']` con `sanitizeHexColor()`,
  stesso pattern già in `StoryShareImageService::resolveAccentColor()` (oc:8367).
- Il primo fix validava solo `$primaryColor` prima di `hexToRgba()`, lasciando scoperti
  `fill_color`/`stroke_color` sullo stesso percorso — che è raggiungibile anche da un endpoint
  pubblico non autenticato, `AppController::baseConfig()`: un valore malformato in una
  `FeatureCollection` produce un 500 continuo, non un rischio puntuale al save. Da lì
  l'estrazione di `sanitizeHexColor()` come helper globale (oc:8367).
- Il conteggio dei consumatori CSS reali su `webmapp-app` è stato misurato, non dedotto:
  `primary` ~64 usi, `secondary` 2, `tertiary` 0, `success`/`warning` 0, `danger` 4 (solo
  semantici), `defaultFeatureColor` ignorato da `map-core`. Su quel dato sono stati rimossi tutti
  e sei; poi `secondary`, `tertiary` e `default_feature_color` sono stati **ripristinati** per
  decisione esplicita del dev. Il consumo CSS reale non è stato il criterio decisivo finale su
  cosa esporre in Nova. Se in futuro servisse più spazio per il brand, la scelta corretta sarebbe
  `light`/`dark` (50/63 consumatori), non riciclare ruoli semantici (oc:8367).
- Una prima versione di `ShareStoryImageController` derivava l'app da una relazione
  `User belongsTo App` via `users.app_id` — nel farlo si è scoperto che quella colonna non viene
  mai popolata dal flusso di signup live. Bug preesistente e reale, segnalato come indipendente,
  non risolto (oc:8183).

- L'immagine dell'attività nel carosello si poteva risolvere al salvataggio dell'App, come fa
  `ConfigHomeResolver::mergeItemImage()` per il carosello POI/tracce: scartato, perché l'URL
  finirebbe in `config_home`, ricomparirebbe nel form come se fosse scritto a mano e un cambio
  d'immagine dell'attività non arriverebbe più al carosello. Per il sito WordPress, che doveva
  leggere le stesse immagini, sono stati scartati una sezione nuova del `config.json` e
  l'`image_url` nelle opzioni di `MAP.filters.activities`: il sito legge gli stessi box di `HOME`
  della webapp, e `wm-core` copia dentro ogni elemento del carosello l'opzione del filtro con
  `identifier` uguale al suo `title`, che vincerebbe sull'immagine scritta a mano
  (`store/conf/conf.selector.ts`, `confHOME`, verificato su `develop` il 2026-12-01) (oc:9080).

## Il `config.json` dopo un import da GeoHub (oc:8488)

Dopo l'import one-off di un'app da GeoHub, il `config.json` prodotto coincide con quello di GeoHub
su tutte le sezioni che devono coincidere, **senza passaggi manuali**.

Il cantiere è organizzato per causa e non per sintomo, ed è la cosa da sapere prima di riaprirlo: il
ticket elencava sei sintomi, l'analisi ne ha trovate **tre cause** — 18 delle 20 divergenze
osservate condividono la stessa causa radice, le altre due un'altra — più una quarta che non produce
ancora divergenze ma distruggerebbe il fix delle prime tre al primo re-import. Chi interviene lavora
sulle cause: `docs/features/8488-config-app-allineamento-geohub-post-import/`.

## Il campo bounding box (oc:7756)

`map_bbox` nella resource Nova `App`, tab «map», è un campo testo editabile con `copyable()` e un
help text che rimanda a boundingbox.klokantech.com per generarlo.

## Stampa PDF delle schede (oc:8982)

`OPTIONS.ec_pdf_enabled` c'è sempre (default `false`) e dice al frontend e al sito se mostrare il pulsante
di stampa, che costruisce da sé il link a `/print/{ec-track|ec-poi}/{id}` dello shard. Il dato è
`properties.ec_pdf_enabled` dell'App (campo «Print PDF», tab «frontend»), non la colonna
`print_track_enable` che arriva da Geohub.

**Chiave deprecata.** `OPTIONS.print_track_enable` ha lo stesso valore e resta per la web app e l'app, che
leggono già la chiave di Geohub. I nuovi frontend leggono `ec_pdf_enabled`; la vecchia si toglie quando
nessuno la legge più (il commento `@deprecated` sta in `AppConfigService`).
Dettagli in `docs/resources/Print.md`.
