# Media, upload e avatar

Come il package gestisce i media Spatie e i campi media di Nova.

## Stato attuale

### Validazione dei campi media Nova

**Su un campo `Ebess\AdvancedNovaMediaLibrary\Fields\Media` si usa `singleMediaRules()`, mai
`->rules()`.** `->rules()` popola `collectionMediaRules`, validato in `fillAttributeFromRequest`
contro l'**intero array della collection** — un mix di ID di media esistenti e file nuovi. Ogni
rule basata su file (`dimensions`, `image`, `mimes`) fallisce sempre lì, perché un array non è mai
un'istanza `File`, e questo blocca **ogni** salvataggio del form con quel campo già valorizzato,
anche senza toccarlo. `singleMediaRules()` valida solo i file effettivamente caricati (oc:8247).

`Images::make()` (Ebess) applica sempre `$defaultValidatorRules = ['image']`, unito con
`array_merge()` alle tue `singleMediaRules` e **non sovrascrivibile**. Con Laravel 12 la regola
`image` esclude l'SVG, quindi ogni SVG viene rifiutato prima ancora di arrivare alle tue regole.
`Files::make()` ha invece `$defaultValidatorRules = []` (oc:8272).

I messaggi di validazione di una rule imbustata in un field Nova non hanno un canale diretto: si
passa dalla convenzione Laravel `validation.custom.<attribute>.<rule>` in
`resources/lang-php/{locale}/validation.php`, che va registrata con
`$this->loadTranslationsFrom(__DIR__.'/../resources/lang-php')` (**senza namespace**) in
`WmPackageServiceProvider::boot()` — diverso da `loadJsonTranslationsFrom()`, già presente per le
stringhe `__('...')`, che è un gruppo separato. Laravel non sostituisce `:min_width`/`:min_height`
nel messaggio di `dimensions` (nessun `replaceDimensions` nel replacer): le soglie vanno scritte
a mano nel messaggio (oc:8247). La cartella è separata da `resources/lang/` perché Laravel rilegge
i `*.json` anche da ogni path PHP registrato senza namespace, dopo la `lang/` dello shard: con la
cartella dei JSON le voci del package vincevano su quelle dello shard (oc:8773). Il namespace
(`wm-package::validation...`) non è praticabile: Ebess chiama `Validator::make()` senza messaggi e
Laravel cerca `validation.custom.*` solo nel gruppo globale.

Il messaggio custom **non è mostrabile nel toast di Nova**: per gli errori 422 il core mostra
sempre la stringa fissa "There was a problem submitting the form.", non personalizzabile senza
patchare il vendor (oc:8247).

### Upload via campo `File`

- Nel callback `->store()`, `return null` significa per Nova «scrivi `null` sull'attributo» e
  **distrugge il valore esistente** a ogni update senza file. `return true` = non toccare;
  `return <stringa>` = persisti quel valore (oc:8175).
- Il callback `->store()` gira **prima** del `save()`: in creazione `$model->id` è ancora `null`,
  quindi l'upload in create va fatto in un `afterCreate()` statico sulla Resource — e lì serve
  `updateQuietly()`, altrimenti l'observer `saved` rilancia `UpdateAppConfigJob` due volte
  (oc:8175).
- Senza `->disk('wmfe')` Nova cerca il file sul disco locale invece che su MinIO, e il Download
  dal detail non funziona (oc:8175).
- `dependsOn` sui campi `File` non si attiva al primo render del form in Nova 5 (la `FormData` è
  vuota sul GET `update-fields`): il campo risulta sempre nascosto. Esito empirico, dipende dal
  vendor (oc:8175).
- `Laravel\Nova\Fields\File::$storageCallback` è `public`: nei test si accede direttamente, niente
  reflection (oc:8175).
- `php.ini` con `upload_max_filesize` al default (2M) fa fallire con `validation.uploaded` upload
  ben sotto il limite dichiarato nelle regole Nova: i due limiti vanno allineati (oc:8175).

### Avatar

`avatar_url` punta a una conversion `Fit::Crop` 150×150 (`avatar_150_150`) su `User`, non
all'originale.

- La conversion è **self-contained**: non riusa
  `MediaService::getMediaConversionNameByWidthAndHeight()` né
  `config('wm-package.services.image.thumbnail_sizes')`, che generano *tutte* le dimensioni per le
  gallerie EcTrack/EcPoi — dominio diverso. Il naming resta coerente per convenzione
  (`{prefix}_{width}_{height}`).
- È generata in modo **sincrono** (`->nonQueued()`), non in coda come da default Spatie: una
  conversion in coda dipende dal worker Horizon, e un client mobile offline-first potrebbe non
  richiedere mai più `avatar_url` dopo che la coda l'ha generata, rendendo il fix silenziosamente
  inefficace.
- Nessun try/catch attorno a `toMediaCollection('avatar')`: Spatie salva comunque la riga `Media`
  prima di generare le conversion, quindi un fallimento lascia il media salvato ma non ritagliato,
  e `getAvatarUrlAttribute()` ripiega su `getUrl()` tramite `hasGeneratedConversion()` — mai un
  URL rotto.
- `FetchGravatarAvatarJob` deriva l'estensione dal `Content-Type` reale con
  `Symfony\Component\Mime\MimeTypes` (fallback `jpg`), non più hardcoded `.jpg`: Gravatar può
  restituire PNG. E richiede `s=300` invece del default 80×80, altrimenti un crop 150×150
  upscalerebbe una sorgente più piccola (oc:8343).

Nessun backfill per gli avatar già esistenti: la feature padre (oc:8163) è su un server dev, non
in produzione (oc:8343).

### Didascalia, autore e credits delle foto

Didascalia, autore e credits di una foto stanno nelle custom properties del media, con le chiavi
`caption`, `author` e `credits` (`Wm\WmPackage\Nova\Fields\ImageCredits`, oc:8959). La tabella
`media` non ha colonne per questi dati, e il package li scrive e li legge solo lì:

- **In Nova** il campo immagini di `AbstractEcResource` (collection `default`, tracce e POI) e
  quello della Resource `Layer` (oc:9190) li fanno scrivere su ogni foto con
  `customPropertiesFields(ImageCredits::fields())`: la matita sulla foto apre la finestra con i tre
  campi, e il valore si salva con il salvataggio della risorsa. Uno shard con un suo campo immagini
  usa gli stessi campi, con lo stesso metodo: forestas lo fa nei campi media di tracce, POI ed enti.
  La pagina «Media» di Nova li mostra e li fa modificare con `ImageCredits::resourceFields()`, che
  scrivono nelle custom properties con il percorso JSON (`custom_properties->author`) e lasciano
  com'è il resto (le chiavi dell'import, per esempio).
- **La foto di un layer esce nel `config.json`** con tutto il media (`MAP.layers[].media`, custom
  properties comprese; senza custom properties la chiave è una lista vuota `[]`), e
  `feature_image` resta l'URL della miniatura 400×200. Il `config.json` si rigenera quando cambiano
  le custom properties di una foto di un layer (`LayerMediaObserver::updated()`): l'observer
  guarda prima `wasChanged('custom_properties')`, poi la classe in `model_type`, quindi gli altri
  salvataggi di media (conversioni, ordine, foto di POI e tracce) non caricano il modello e non
  accodano nulla (oc:9190).
- **In uscita** ogni foto li porta accanto a `id`, `url` e `thumbnail`: `MediaResource`
  (`feature_image` e `image_gallery` del file della traccia su AWS e di `EcPoiResource`) e
  `GeoJsonService` (`feature_image` e `image_gallery` di `getGeojson()`). Un valore assente o
  vuoto esce `null`, la chiave c'è sempre.
- **`caption` è la chiave che wm-core mostra sotto la foto** (`image-detail`, con il pipe
  `wmtrans`): può essere una stringa o un oggetto con le lingue. Il campo Nova scrive una stringa.
  `author` e `credits` oggi nessuna app li legge: li chiede il WordPress di forestas, e sono dati
  che chiedono anche altri clienti (scrum del 2026-11-11).

**Perché con la foto e non a parte.** Il primo tentativo li metteva in un oggetto separato del
dettaglio, per id del media (`properties.forestas.image_credits` di forestas): un dato che vive
sulla foto deve uscire con la foto, così chi la mostra non deve abbinare due elenchi. In più
`JsonResource::filter()` trasforma in lista un array con chiavi tutte numeriche, quindi nel file su
AWS la mappa per id perdeva gli id (oc:8959).

### Ritaglio delle foto (le forbici)

I campi foto del package usano `Wm\WmPackage\Nova\Fields\Images`, che estende `Images` di ebess
(oc:9184). Negli import, dove servono entrambe, si chiamano `WmImages` ed `EbessImages`. La usano
`AbstractEcResource`, `AbstractUgcResource`, l'«Image» di `Layer`, `TaxonomyTerm` e
`TaxonomyActivity`; uno shard con campi foto propri è coperto solo se la adotta (forestas sì,
osm2cai2 no: i suoi cinque campi restano con le forbici vuote).

- **Perché le forbici aprivano una finestra vuota.** Senza `conversionOnForm` la miniatura del form
  è l'originale, caricato da un `<img>` senza `crossorigin`; S3 aggiunge
  `Access-Control-Allow-Origin` solo alle richieste con `Origin`, quindi la copia in cache del
  browser non lo ha. Il cropper ricarica lo stesso URL con `crossOrigin="anonymous"`, il browser
  usa la copia in cache e il controllo CORS fallisce. La classe aggiunge `wm-crop=1` all'URL
  `__original__` (con `&` se c'è già una query string): per il browser è un altro indirizzo. Gli
  URL temporanei firmati non si toccano.
- **Salvare un ritaglio sostituisce la foto**: ebess cancella il media vecchio con il suo file e ne
  crea uno nuovo, con un `id` nuovo. L'originale non si recupera; lo dice un avviso sotto il campo
  (`CROP_WARNING`, tradotto nelle cinque lingue, accodato al `help()` della Resource).
- **Le proprietà della foto vecchia passano a quella ritagliata**, solo nei campi con didascalia,
  autore e crediti. Il campo nascosto `source_media_id` porta al form l'id di ogni foto; al
  salvataggio la classe lo toglie dalla richiesta prima di ebess e accoppia gli id alle foto per
  posizione, perché ebess le ordina con lo stesso indice della richiesta. Sulla foto ritagliata
  ricopia le `custom_properties` della vecchia (chiavi dell'import comprese), tranne i campi del
  form. La posizione la mette ebess. Se il numero di foto salvate non torna, non ricopia niente.
- **Campi senza didascalia, autore e crediti** (foto UGC, immagini delle tassonomie): niente campo
  nascosto, perché farebbe comparire la matita con un form vuoto. Lì il ritaglio non conserva le
  altre proprietà; sulle UGC si perde `sha256`.
- **Niente forbici** sui campi di `App` e sul logo dei layer (`->croppable(false)`): hanno misure
  fisse e il ritaglio è libero.
- **Una foto scelta con «Add Existing Media» si ritaglia dopo il salvataggio.** Prima i suoi URL
  arrivano dalla `MediaResource` di ebess, senza il parametro, e il cropper resta vuoto.
- **Il JS di ebess è parte del contratto**: la copia delle `custom_properties` sulla foto
  ritagliata (`Gallery.vue`) e l'ordine per indice (`Media::setOrder()`). A ogni aggiornamento di
  ebess va ripetuta la prova nel browser: i test PHP non vedono il JS.

Strade scartate (oc:9184):

- **`conversionOnForm('thumbnail_400_200')`**, cioè la miniatura piccola nel form: una foto appena
  caricata si vedrebbe rotta finché la coda non genera la miniatura.
- **Archiviare l'originale in una collection nascosta**: il redattore non potrebbe ripristinarlo da
  solo, e i file originali li hanno i clienti.
- **Salvare `source_media_id` sulle foto e toglierlo dopo**, come nella prima versione: a ogni
  salvataggio del form partivano gli observer dei media di tutte le foto, anche senza ritaglio.
- **Sostituire la rotta di «Add Existing Media»** per ritagliare prima del salvataggio: un pezzo
  da mantenere a ogni aggiornamento di ebess, per un caso che si aggira salvando.

### Ricerca delle foto

`Media::scopeMatchingText()` trova le foto che hanno **ogni parola** del testo nel nome, nel nome
del file o nella didascalia, senza distinguere maiuscole e minuscole (`ILIKE`), dal più recente
(oc:9190). La usano due posti:

- **«Scegli un file esistente»** dei campi immagine (`enableExistingMedia()`): il `MediaController`
  della libreria ebess chiama `$mediaClass::search($text)` quando il modello ha il metodo statico
  `search()`, e altrimenti fa un `LIKE` su nome e nome del file. `Media::search()` gli dà la
  ricerca per parole; le collection nascoste (`hide-media-collections`) le toglie ancora la
  libreria, dopo.
- **La pagina «Media» di Nova** (`Nova\Media::applySearch()`): la stessa ricerca, più l'id quando
  il testo è un numero, come la ricerca di Nova di prima (`$search` = id, name).

Cosa tiene della ricerca di prima, e perché:

- **I jolly `%` e `_` restano jolly**, come nel `LIKE`: un testo che prima trovava una foto la
  trova ancora (il test `MediaSearchTest` lo controlla su testi con `_`, `%` e spazi).
- **I nomi importati con `_20` al posto dello spazio** (`Nuraghe_20Muschiu.jpg`) si trovano
  scrivendo le parole («nuraghe muschiu»), perché ogni parola si cerca da sola.
- **Maiuscole e minuscole non contano più**: il `LIKE` di prima le distingueva, e in produzione
  «miali» non trovava nessuna delle 9 foto con «Miali» nel nome (18/12/2026, segnalato in oc:9183).
- **La didascalia si legge come `jsonb`**: un testo esce con le lettere accentate vere (PHP le
  salva come `\u00e0` nel JSON della colonna, e un `ILIKE` sul testo grezzo non troverebbe
  «località»); un oggetto per lingua si legge con i soli valori, così «it» ed «en» non diventano
  parole cercabili.

Tempi misurati il 18/12/2026 con `EXPLAIN ANALYZE` in sola lettura, per query (una ricerca ne fa
due, il conteggio e la pagina): forestas produzione, 5.620 media, da circa 2 a 26-28 ms;
camminiditalia produzione, 4.705 media, da 3 a 8-12 ms; osm2cai2 UAT, 14.912 media, da 6-11 a
45-51 ms. Nessun indice: con quei numeri non serve, e un indice trigram andrebbe creato in ogni
shard.

### Copiare un media su un altro modello

Si usa `Media::copy()` di Spatie, non `replicate()`: lo fanno ad esempio la conversione UgcPoi →
EcPoi (`ConvertUgcPoiToEcPoi::copyMedia()`, oc:8967) e l'approvazione di un'istanza del Catasto
Sentieri (`TrailRegistryService`). Cosa fa e non fa `copy()`, e come lo compensa la conversione,
è nel docblock di `copyMedia()`. Qui il perché:

- **Il percorso del file contiene l'id del media** (`WmfePathGenerator` →
  `DefaultPathGenerator::getBasePath()` usa `$media->getKey()`): una riga duplicata con un id nuovo
  punta a una cartella vuota. E `replicate()` copia anche l'`uuid`, che ha un indice unico
  (`media_uuid_unique`).
- **Perché non basta rigenerare l'uuid.** Era la correzione più piccola e toglie l'errore 500, ma
  lascia l'EcPoi con una foto che non si apre: provato in locale, URL della copia → HTTP 404
  (oc:8967). La rigenerazione dell'uuid c'era fino al commit `4013dc65` (18/09/2025), che l'ha tolta
  e ha fatto emergere il bug.
- **Il try/catch attorno alla copia era la causa del 500**: dentro la transazione che Nova apre per
  l'action, l'errore SQL intercettato la lasciava invalidata (il meccanismo è nella trappola su
  Postgres in `.claude/rules/job-e-import.md`). Ogni UgcPoi ora gira in un savepoint senza catch
  dentro la closure; i file già copiati si cancellano fuori, perché il rollback annulla le righe ma
  non lo storage.

### Foto che non generano le miniature (finfo)

**Sintomo.** Una foto il cui Exif fa fallire libmagic resta senza miniature: il job
`PerformConversionsJob` finisce in `failed_jobs` con un `ErrorException` che inizia con
`finfo_file(): Failed identify data`. Su forestas il messaggio finisce con
`name use count (50) exceeded`. Il media esiste e l'originale si apre, ma `generated_conversions`
è vuoto. Se la foto è in una traccia o in un POI, il file su wmfe contiene comunque gli URL delle
miniature, che rispondono 404.

**Cosa fa la correzione.** `Wm\WmPackage\Support\MediaLibrary\FinfoTolerantFileManipulator` è
registrata nel container al posto del `FileManipulator` di medialibrary. Durante le conversion
ignora solo l'`E_WARNING` che inizia con `finfo_file(): Failed identify data`; ogni altro errore va
al gestore precedente. Copre sia il job in coda (`PerformConversionsJob`) sia le conversion
sincrone. Le responsive images non sono coperte.

**Cosa non fa.** Le foto che erano già fallite restano senza conversion: vanno rigenerate a mano.

**Trovare gli id.**

- Dai `failed_jobs`: i payload dei `PerformConversionsJob` la cui exception contiene
  `finfo_file(): Failed identify data` portano l'id del media.
- Dalla tabella `media`: i media immagine con `generated_conversions` vuoto. Comprende anche le
  foto appena caricate le cui conversion sono ancora in coda: guardare a coda vuota.

**Rigenerare.**

```bash
php artisan media-library:regenerate --ids=<id,…> --force
```

In produzione `--force` serve: il comando chiede conferma, e lanciato senza terminale (per esempio
da `ssh … docker exec`) prende la risposta di default e si annulla senza rigenerare niente.

Gli URL delle miniature nei file di tracce e POI su wmfe non cambiano dopo la rigenerazione:
medialibrary costruisce l'URL della conversion dal percorso del file, quindi quei file non vanno
riscritti.

**Rotazione.** Con `spatie/image` precedente alla 3.9.10 l'Exif di quelle foto non viene letto, e
quindi non c'è la rotazione automatica. Dalla 3.9.10 in poi (richiede PHP `^8.4`) l'Exif si
recupera.

**Limiti della correzione.**

- Il warning si riconosce dall'inizio del messaggio: se libmagic cambia testo, la conversion torna a
  fallire come prima della correzione, non con un errore nuovo.
- Uno shard che registra nel container un suo `FileManipulator` sostituisce quello del package e
  perde la correzione.
- La classe sovrascrive `FileManipulator::performConversions()` di medialibrary 11.21.0: una 11.x
  che ne cambiasse la firma darebbe un errore fatale al primo `composer update`, e la CI del
  package, che risolve l'ultima 11.x, è il primo posto dove si vedrebbe. (oc:9141)

### Altro

- Spatie `getMedia()` senza argomento legge la collection `default`: aggiungere una collection
  `logo` non interferisce con `feature_image` (oc:8272).
- `show_image_on_map` su `EcPoi` vive in `properties` JSON, senza migration. Non c'è fallback a
  livello di categoria POI (nessun caso d'uso reale). È esposto solo in `RelatedEcPoiResource`,
  dentro `feature_image` e solo se `getMedia()->isNotEmpty()`; il campo Nova è `->readonly()`
  quando il POI non ha media. **Non** chiamare `->toArray($request)` esplicitamente su
  `RelatedEcPoiResource` in `getRelatedPois()`: causa un crash su `MediaResource(null)` — va
  mantenuto il `->toArray()` sulla collection (oc:7645).
