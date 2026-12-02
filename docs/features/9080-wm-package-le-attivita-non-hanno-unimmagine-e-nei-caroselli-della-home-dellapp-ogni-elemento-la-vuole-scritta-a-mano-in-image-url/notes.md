> Ticket: oc:9080
> Overview approvata il 2026-12-01 · impronta `5884dae2a804f57677a71242b54d508bad04cd20`

# Notes — Immagine delle attività nei caroselli della home dell'app

## Modifiche ai requisiti

### 2026-12-02 — L'immagine si estende alle tassonomie di `taxonomy_terms`
- **Requisito:** [R9](overview.md#r9)
- **Effetto:** aggiunto
- **Decide:** dev (2026-12-02, dialogo di pianificazione)
- **Perché:** il `customer_request` del ticket chiede che «le tassonomie» possano avere
  un'immagine, al plurale, e il punto 1 di «Cosa fare» dice «le tassonomie possono avere
  un'immagine, facoltativa». Il lavoro chiuso il 2026-12-01 ha coperto la sola
  `TaxonomyActivity`, per la decisione riportata nella voce del 2026-12-01 «Solo
  `TaxonomyActivity`». Il dev riprende la parte rimasta scoperta dentro la stessa PR.
- **Scartato:** un ticket nuovo con una PR propria — terrebbe oc:9080 chiuso com'è, ma
  spezzerebbe in due cartelle la storia dell'immagine sulle tassonomie.
- **Testo nuovo:**
  > Un `TaxonomyTerm` può avere un'immagine, facoltativa e una sola, caricata dalla sua Resource
  > Nova. Il field si comporta come `icon`: compare su ogni record, famiglia o termine che sia, ed
  > è nascosto dall'index. Caricarne una nuova sostituisce la precedente.

### 2026-12-02 — I caroselli della home sanno elencare i termini di una famiglia
- **Requisito:** [R10](overview.md#r10)
- **Effetto:** aggiunto
- **Decide:** dev (2026-12-02, dialogo di pianificazione)
- **Perché:** l'immagine sul termine non arriva a nessuna uscita se non esiste un box che elenchi
  i termini: i tre layout `horizontal_scroll` registrati in `src/Nova/App.php:940-942` coprono
  attività, tipi di POI e poi/track, e nessuno conosce `taxonomy_terms`. È l'unico pezzo che per
  le attività non serviva, perché il loro layout esisteva dal 2026-04-23 (commit `5e937526`).
- **Scartato:** un layout unico con una select della famiglia dentro il box — chi configura
  sceglierebbe da una tendina di 72 termini mescolati fra 14 famiglie; e due campi dipendenti,
  scartati perché `dependsOn()` dentro un `Repeater` dentro un `Flexible` tocca due trappole già
  registrate nel repo (oc:8569, oc:8675).
- **Testo nuovo:**
  > Il campo `config_home` della Resource `App` offre un layout `horizontal_scroll` per ogni
  > famiglia di `taxonomy_terms` accesa sull'app, generato a runtime e non scritto nel codice.
  > Dentro il box si scelgono i termini di quella famiglia e, per ciascuno, un `Image URL`
  > facoltativo: le stesse operazioni dei caroselli già esistenti.

### 2026-12-02 — Forma del box dei termini nel `config.json`
- **Requisito:** [R11](overview.md#r11)
- **Effetto:** aggiunto
- **Decide:** dev (2026-12-02, dialogo di pianificazione)
- **Perché:** è il contratto verso app e webapp, e segue la convenzione che il repo usa già in
  `properties.taxonomies` del dettaglio, dove le tassonomie storiche hanno chiavi fisse e le
  famiglie di `taxonomy_terms` compaiono con il proprio identifier.
- **Scartato:** un `item_type` fisso (`taxonomy_terms`) con la famiglia in una chiave `taxonomy`
  accanto — una chiave in più per un'informazione che `item_type` porta già, e una forma diversa
  da quella che il dettaglio usa per la stessa cosa.
- **Testo nuovo:**
  > Nel `config.json` un box dei termini esce con `box_type: "horizontal_scroll"` e `item_type`
  > uguale all'identifier della famiglia (per esempio `itinerary-type`). Un elemento con
  > `Image URL` vuoto esce con la thumbnail 400×200 dell'immagine del suo termine; un elemento con
  > `Image URL` compilato esce con quel valore. Come per le attività ([R4](overview.md#r4)), l'URL
  > ricavato non si salva in `config_home`.

### 2026-12-02 — Il `config.json` segue l'immagine del termine
- **Requisito:** [R12](overview.md#r12)
- **Effetto:** aggiunto
- **Decide:** dev (2026-12-02, dialogo di pianificazione)
- **Perché:** la conversion 400×200 è asincrona, quindi al salvataggio l'URL non esiste ancora:
  senza questo requisito il carosello resterebbe con l'immagine vuota fino alla successiva
  scrittura del `config.json`. È lo stesso problema già risolto per le attività da
  [R5](overview.md#r5), con lo stesso meccanismo.
- **Testo nuovo:**
  > Quando a un termine si aggiunge, si sostituisce o si toglie l'immagine, il `config.json` delle
  > app che lo usano in un carosello si riscrive da sé, senza che nessuno riapra la Resource `App`.

### 2026-12-02 — Chi costruisce il carosello vede l'immagine che verrà usata
- **Requisito:** [R13](overview.md#r13)
- **Effetto:** aggiunto
- **Decide:** dev (2026-12-02, dialogo di pianificazione)
- **Perché:** oggi nel form il field `Image URL` è vuoto e l'help è un testo fisso: chi configura
  non sa se la tassonomia scelta ha davvero un'immagine, e se non ce l'ha l'elemento esce senza,
  cosa che si scopre solo guardando l'app. Con quattordici famiglie l'help non può più descrivere
  tutti i casi.
- **Scartato:** l'anteprima dentro il form, che cambia al cambiare dell'`Elemento`: richiede un
  campo reattivo dentro un `Repeater` dentro un `Flexible`, cioè la trappola oc:8675 (i campi di
  un layout Flexible si scambiano i valori fra gruppi per il clone superficiale di
  `Layout::cloneField()`). Resta un miglioramento possibile più avanti.
- **Testo nuovo:**
  > [UX] Chi costruisce un carosello vede l'immagine che verrà usata, in due momenti. Mentre
  > sceglie: l'etichetta nella select dell'`Elemento` segnala le tassonomie senza immagine.
  > Dopo aver salvato: la detail view della Resource `App` mostra, per ogni elemento del box, la
  > miniatura che finirà nel `config.json` — l'immagine della tassonomia, oppure l'`Image URL` se
  > compilato — e un posto vuoto dove l'immagine manca. L'anteprima è di sola lettura e l'URL che
  > vi compare è sanificato con `e()`, perché `image_url` è scritto a mano e il contenuto finisce
  > nella pagina come HTML (stessa ragione della trappola sull'`help()` reso con `v-html`).

### 2026-12-02 — L'help di `Image URL` deve parlare anche dei termini
- **Requisito:** [R7](overview.md#r7)
- **Effetto:** modificato
- **Decide:** dev (2026-12-02, dialogo di pianificazione)
- **Perché:** il testo approvato nomina solo attività e tipi di POI. Con i caroselli dei termini
  diventa inesatto: un elemento di una famiglia senza immagine si comporta come un'attività, non
  come un tipo di POI. Il commento nel codice spiega perché l'help è uno solo per tutti i layout:
  un elemento ricaricato non sa a quale layout appartiene.
- **Testo nuovo:**
  > [UX] L'help del field `Image URL` degli elementi dei caroselli delle tassonomie dice cosa
  > succede quando resta vuoto: si usa l'immagine caricata sulla tassonomia scelta — attività o
  > termine — e l'elemento resta senza immagine se quella tassonomia non ne ha una, come accade
  > sempre per i tipi di POI, che un'immagine non possono averla. L'help del field immagine di
  > `TaxonomyActivity` e di `TaxonomyTerm` dice dove viene usata. I testi nuovi sono in tutte le
  > lingue di `resources/lang/` (de, en, es, fr, it).

### 2026-12-02 — L'anteprima mostra anche nome e icona
- **Requisito:** [R13](overview.md#r13)
- **Effetto:** modificato
- **Decide:** dev (2026-12-02, provando in Nova: «crea un box gradevole alla vista dove fai una
  reale anteprima foto nome e mettiamo anche icona se c'è»)
- **Perché:** la prima versione mostrava la miniatura e l'identifier. Con l'identifier chi
  configura non riconosce la tassonomia — `itinerary-type-geomining` invece di «Passeggiate
  Geo-Minerarie» — e senza l'icona l'anteprima non somiglia a quello che l'utente vedrà.
- **Testo nuovo:**
  > [UX] Chi costruisce un carosello vede l'immagine che verrà usata, in due momenti. Mentre
  > sceglie: l'etichetta nella select dell'`Elemento` segnala le tassonomie senza immagine. Dopo
  > aver salvato: la detail view della Resource `App` mostra, per ogni elemento del box, la
  > miniatura che finirà nel `config.json` — l'immagine della tassonomia, oppure l'`Image URL` se
  > compilato — con il nome tradotto, l'icona della tassonomia quando c'è, e un posto vuoto dove
  > l'immagine manca. L'anteprima è di sola lettura e l'URL che vi compare è sanificato con `e()`,
  > perché `image_url` è scritto a mano e il contenuto finisce nella pagina come HTML.

### 2026-12-02 — «come oggi» in un requisito di un'overview chiusa
- **Requisito:** [R2](overview.md#r2)
- **Effetto:** modificato
- **Decide:** agente (correzione redazionale, segnalata dal controllo di chiusura)
- **Perché:** il requisito diceva «`image_url` resta `""`, come oggi». In un'overview chiusa
  «oggi» non si sa più a quando si riferisca: il senso era «come prima di questo lavoro». Il
  comportamento non cambia.
- **Testo nuovo:**
  > Nel `config.json`, un elemento di un box `horizontal_scroll` con `item_type: "activities"` e
  > `image_url` vuoto in `config_home` esce con l'URL della thumbnail 400×200 dell'immagine della
  > sua attività. Se l'attività non ha un'immagine, o la thumbnail non è ancora stata generata,
  > `image_url` resta `""`, come prima di questo lavoro.

## Divergenze dal piano, task per task

### Task 1: Immagine sulla `TaxonomyActivity`

Task di [R1](overview.md#r1) e [R7](overview.md#r7). Oltre ai file del piano, `src/WmPackageServiceProvider.php`: nella `morphMap` c'è un alias nuovo,
`'App\Models\TaxonomyActivity' => Models\TaxonomyActivity::class`. Senza, il primo test del task
falliva prima ancora di arrivare alla collection: vedi «Bug trovati». È lo stesso schema degli alias
che ci sono già per `Layer`, `EcPoi`, `EcTrack`. Il controllo «media di un'attività» del Task 4
(`Relation::getMorphedModel()` e poi `is_a()`) funziona proprio grazie a questo alias.

### Task 2: L'immagine dell'attività negli elementi del carosello

Task di [R2](overview.md#r2), [R3](overview.md#r3) e [R6](overview.md#r6). Tre differenze dal
piano:
- **Un `config_home` non JSON** faceva morire `config_section_home()` con un `TypeError`, e il test
  del caso era verde per costruzione: vedi «Bug trovati». `config_section_home()` ora lascia la
  home con il solo titolo e scrive un warning, e il test chiama `config()` e ne controlla il
  risultato. Trovato dalla review finale.
- **Il nome della conversion 400×200** non si ricava più con
  `getMediaConversionNameByWidthAndHeight(400, 200)`, come diceva «Global Constraints»: c'è
  `MediaService::thumbnailConversionName()`, usato da `getThumbnailUrl()`, dal resolver, dal
  listener del Task 4 e dai test, con un test suo. Cleanup della review interna.
- **I test sono 15, non 10**: il caso «forma inattesa» gira su un dataset di 4 valori, e c'è il test
  del nome della conversion. Gli helper globali del file hanno il prefisso `activityImageTest…`,
  per non collidere con altri file della suite (cleanup della review interna).

### Task 4: Riscrittura del `config.json` quando cambia l'immagine di un'attività

Task di [R5](overview.md#r5). Due differenze dal piano:
- il listener confronta la conversion con `MediaService::thumbnailConversionName()` (vedi il
  Task 2);
- il test della cancellazione verifica anche `$job->afterCommit === true`, come chiede la regola dei
  test del package: `Bus::fake()` non onora `afterCommit()`. Trovato dalla review finale; il test è
  stato visto rosso togliendo `afterCommit()` dal codice. L'helper del file è
  `refreshTestCompleteConversion()`.

## Bug trovati

### 2026-12-02 — Le conversion fallivano dopo il rename del listener
Trovato dal dev provando in Nova: l'immagine caricata su un termine non compariva nell'anteprima,
e il media aveva una sola conversion su dodici. La causa non era il codice ma il worker:
`PerformConversionsJob` falliva con `ReflectionException: Class
"Wm\WmPackage\Listeners\RefreshAppConfigOnActivityThumbnail" does not exist`. È la trappola già
scritta in `.claude/rules/job-e-import.md` — un worker Horizon già avviato gira con le classi
caricate prima della modifica — più il fatto che **un job accodato prima del rename porta il nome
vecchio serializzato nel payload** e fallisce al retry.
Risolto riavviando Horizon e rigenerando la conversion (`media-library:regenerate --ids=`). Dopo
il riavvio nessun fallimento: l'unico job rotto era antecedente.
**Per il rilascio:** dopo il deploy serve `horizon:terminate`, e i job di conversion eventualmente
in coda in quel momento vanno rilanciati, perché cercano il listener col nome vecchio.

### 2026-12-02 — L'anteprima diceva «senza immagine» su un'attività che l'immagine ce l'ha
Trovato dal dev provando in Nova, su `horse`, il cui media ha `thumbnail_400_200: true`. Due cause
sovrapposte, entrambe sulla forma del dato che l'anteprima riceve:
- gli elementi del Repeater arrivano come blocchi `{type, fields}`, mentre in `config_home` sono
  piatti: l'anteprima leggeva un `res` che lì non c'è. Ora regge tutte e due le forme;
- il gruppo Flexible, sulla detail view, è un array con gli attributi annidati sotto `attributes`,
  non al primo livello. Ora si cerca in tutte e tre le forme (oggetto Layout, array piatto, array
  con `attributes`).
Un elemento senza `res` ora viene saltato invece di diventare una card vuota (era un rilievo della
review).

### 2026-12-02 — `showOnDetail()` sul Repeater rompeva la detail view della App
Trovato dal dev provando in Nova: «Attempt to read property "items" on array». Il docblock di
`horizontalScrollItemsRepeater()` annotava il `->showOnDetail()` mancante come bug da correggere
«if/when this box gets the same treatment» del box Poi/Traccia: quel trattamento è un `get()`
proprio nel preset. Senza, `Presets\JSON::get()` di Nova fa `$model->{$attribute}` e sulla detail
view il gruppo Flexible arriva come **array**, non come modello. Il `showOnDetail()` è stato tolto
e il docblock ora riporta la causa precisa invece dell'invito a correggere. Il riepilogo sul
dettaglio lo dà il campo `Preview`, che mostra anche le immagini.
Stesso difetto nell'anteprima, corretto insieme: leggeva gli `items` solo da un oggetto, e sulla
detail view riceve un array.

### 2026-12-02 — Il carosello di una tassonomia si salvava sempre vuoto
Trovato dalla review a contesto fresco, confermato sul codice e riprodotto con un test.
`ConfigHomeResolver::resolveTaxonomyItem()` conosceva solo `activities` e `poi_types` e tornava
`[]` per ogni altro `item_type`; `fromRepeaterItems()` scarta gli elementi con risultato vuoto.
Effetto: si configurava il carosello in Nova, si salvava, e `config_home` riceveva `"items": []`.
I test non l'avevano colto perché coprivano la lettura e la scrittura del `config.json`, non il
percorso di salvataggio dal form. Risolto con il ramo dei termini e un test di round-trip
(`stores the items of a taxonomy carousel instead of emptying them on save`).

### 2026-12-02 — L'anteprima rubava gli elementi al Repeater
Il campo dell'anteprima usava l'attributo `items`, lo stesso del Repeater: due campi con lo stesso
attributo nello stesso layout si sovrascrivono nel `fill`, e il carosello delle attività perdeva
gli elementi al salvataggio. L'ha colto un test esistente del lavoro precedente. L'anteprima usa
ora `items_preview` e legge il valore dal gruppo in `resolveUsing()`.

### 2026-12-02 — Spegnere una tassonomia cancellava il suo carosello
I layout si generavano dalle sole tassonomie accese sull'app. Un box salvato la cui tassonomia
veniva staccata restava senza layout, e il primo salvataggio dell'App — anche di un campo
scollegato — lo cancellava da `config_home`. Ora i layout si generano anche per le tassonomie già
citate in `config_home`.

### 2026-12-01 — Un media su una `TaxonomyActivity` non si poteva creare
`GeometryModel::getMorphClass()` restituisce `'App\\Models\\'.class_basename($this)`, quindi il media
di un'attività si salva con `model_type` `App\Models\TaxonomyActivity`. In forestas quella classe non
esiste, e la `morphMap` del package non aveva l'alias: `MediaObserver::creating()` legge
`$media->model` e muore con `Class "App\Models\TaxonomyActivity" not found`, un `Error` che il suo
`catch (\Exception)` non intercetta. Trovato dal primo test del Task 1; corretto con l'alias nella
`morphMap` (`src/WmPackageServiceProvider.php`).

### 2026-12-01 — Un `config_home` non JSON faceva morire la scrittura del `config.json`
`AppConfigService::config_section_home()` restituiva `null` quando `json_decode()` falliva, e il tipo
di ritorno `array` lanciava un `TypeError`: `UpdateAppConfigJob` falliva e il `config.json` non si
riscriveva. Era così già prima del ticket. Il test scritto per questo caso era verde per costruzione:
`expect(fn)->not->toThrow(Throwable::class)` con un'interfaccia fa controllare a Pest solo che il
messaggio contenga «Throwable», e la negazione conta quel fallimento come successo
(`vendor/pestphp/pest/src/Mixins/Expectation.php`). Trovato dalla review finale; il test ora chiama
`config()` e ne controlla il risultato, e un `config_home` illeggibile lascia la home con il solo
titolo e un warning nel log.

### 2026-12-02 — La CI della PR si fermava prima di lanciare i test
I tre file di test nuovi usano `Tests\TestCase` di forestas ma non erano negli `<exclude>` di
`phpunit.xml.dist`: sulla CI del package Pest li caricava e si fermava con «The class
`Tests\TestCase` was not found». Aggiunti all'elenco, come gli altri 98 test che si lanciano dallo
shard; la suite lanciata come sulla CI (package da solo, PHP 8.4, Laravel 12, Nova 5.7.6, Postgres
usa e getta) dà 2282 test passati e 9 saltati. La regola ora è in `.claude/rules/test.md`.

## Decisioni

### 2026-12-02 — Refresher, listener e observer rinominati e generalizzati
`ActivityImageConfigRefresher` → `TaxonomyImageConfigRefresher`,
`RefreshAppConfigOnActivityThumbnail` → `RefreshAppConfigOnTaxonomyThumbnail`,
`TaxonomyActivityMediaObserver` → `TaxonomyMediaObserver`. Stessa ragione del resolver: ora
valgono per le attività **e** per `taxonomy_terms`, e il nome con «Activity» ne descriveva metà.
L'identifier non si cerca più con una query su `TaxonomyActivity`, ma risolvendo la classe dal
`model_type` del media: così vale per qualunque tassonomia senza un ramo per tipo.

### 2026-12-02 — `activities` e `poi_types` non entrano fra gli identifier riservati
`TaxonomyTerm::RESERVED_TAXONOMY_IDENTIFIERS` protegge `activity`, `theme`, `poi-type`, `where`,
e un test (`TaxonomyTermReservedIdentifierTest`) impone che coincida **esattamente** con le chiavi
di `DetailTaxonomiesService::LEGACY_TAXONOMIES`: è la riserva del dettaglio, non quella dei
caroselli. Aggiungerci i due valori dei caroselli romperebbe quel test e confonderebbe due
riserve diverse. Rischio residuo accettato: una tassonomia creata con identifier `activities` o
`poi_types` produrrebbe un `item_type` che collide con i due valori fissi dei caroselli. Richiede
che qualcuno scelga a mano proprio quei nomi.

### 2026-12-02 — `HomeActivityImageResolver` rinominato in `HomeTaxonomyImageResolver`
Il resolver ora riempie l'`image_url` per le attività **e** per i termini di `taxonomy_terms`:
il nome con «Activity» descriveva solo metà del suo lavoro. Rinominato con `git mv` perché la PR
non è ancora mergiata e nessuno fuori dal branch dipende da quel nome. Il metodo statico
`activityIdentifiers()` diventa `taxonomyIdentifiers()` per la stessa ragione.

### 2026-12-02 — La chiave del layout di una tassonomia è il suo identifier
Il layout generato si chiama `horizontal_scroll_<identifier>`, e quella chiave finisce dentro
`config_home`. Se la tassonomia venisse rinominata o cancellata, il box salvato resterebbe con una
chiave senza layout corrispondente. Non costruiamo una protezione: l'identifier di una tassonomia
è **già** una chiave stabile usata altrove — nei `LABELS` del `config.json`, in
`properties.taxonomies` del dettaglio e nei filtri dei frontend — quindi rinominarlo è una rottura
che esiste prima e indipendentemente da questo lavoro. Il carosello non aggiunge un rischio
nuovo, usa la stessa chiave di tutti gli altri.

### 2026-12-02 — Nessun alias nella `morphMap` per `TaxonomyTerm`
Per `TaxonomyActivity` l'alias `App\Models\TaxonomyActivity` era obbligatorio, perché
`GeometryModel::getMorphClass()` scrive il tipo come `App\Models\<Classe>` e senza alias il
media non si poteva creare. `TaxonomyTerm` estende `Illuminate\Database\Eloquent\Model` e usa
quindi il `getMorphClass()` di Laravel. Verificato creando un media in transazione e leggendo la
riga: `model_type = Wm\WmPackage\Models\TaxonomyTerm`. Nessun alias aggiunto.
Come per le attività, il media prende `app_id` dalla prima App e la geometria di ripiego di
`MediaObserver::setDefaultValues()`: `taxonomy_terms` non ha né `app_id` né `geometry`. Nessuna
eccezione, il media si crea; resta il cleanup già annotato per le attività.

### 2026-12-01 — Tag associati al ticket
Associati su Orchestrator, con il sì del dev: `wm-package` (id 635) e `forestas` (id 676). Tag di
contenuto non proposti: il dev ha chiesto di saltarli.

### 2026-12-01 — L'immagine si carica come file, non si scrive come URL
- **Decide:** dev
- **Perché:** il model è già predisposto (`GeometryModel` implementa `HasMedia` con la collection
  `default` e le thumbnail), come per Layer, POI e tracce; niente migrazione da pubblicare negli
  shard.
- **Scartato:** una colonna `image_url` sulle tabelle `taxonomy_*`: è lo stesso gesto manuale di
  oggi spostato sulla tassonomia, e richiede migrazione e stub.

### 2026-12-01 — L'URL dell'attività si aggiunge alla scrittura del `config.json`
- **Decide:** dev
- **Perché:** il carosello segue l'immagine attuale dell'attività, e nel form `Image URL` resta
  vuoto finché non lo scrive l'editor.
- **Scartato:** risolverlo al salvataggio dell'App, come fa `mergeItemImage()` per il carosello
  POI/tracce: l'URL finirebbe in `config_home`, comparirebbe nel form come se fosse scritto a mano,
  e un cambio d'immagine dell'attività non arriverebbe più al carosello.

### 2026-12-01 — Solo `TaxonomyActivity`
- **Decide:** Giuseppe (scrum delle 10:30: «ora al momento mettila solo in attività»; «ci penserò
  io a sistemare taxonomy terms»), confermato dal dev.
- **Scartato:** anche `TaxonomyPoiType` e `TaxonomyTerm`. Sui tipi di POI c'è anche un motivo
  pratico: il reset notturno di forestas tronca `taxonomy_poi_types`
  (`app/Console/Commands/ImportSardegnaSentieriCommand.php`), e un'immagine caricata lì sparirebbe
  ogni notte su UAT.

### 2026-12-01 — Il sito leggerà i box `horizontal_scroll` di `HOME`
- **Decide:** Giuseppe (scrum delle 10:30: «la fonte per Web e WordPress deve essere la stessa»;
  «Di base non devi modificare le chiavi»).
- **Scartato:** una sezione nuova del `config.json` con le immagini di tutte le tassonomie;
  l'`image_url` nelle opzioni di `MAP.filters.activities` (in `wm-core` le opzioni del filtro
  vengono copiate dentro gli elementi del carosello e vincono, `conf.selector.ts:125-134`); un'API
  dedicata per il sito (proposta da Alessandro in call, non accolta).

### 2026-12-01 — Thumbnail 400×200
- **Decide:** dev
- **Perché:** è la misura del `feature_image` dei layer e delle immagini scritte a mano oggi nei
  caroselli di UAT; leggera per una card.
- **Scartato:** l'originale, sempre nitido ma pesante quanto il file caricato. Sul sito (card 3:2
  da circa 233×155 px CSS) la 400×200 risulta un po' morbida sugli schermi ad alta densità e
  tagliata ai lati: accettato.

### 2026-12-01 — Riscrittura a thumbnail pronta, non con un ritardo fisso
- **Decide:** dev (challenge)
- **Perché:** le conversion stanno sulla coda `default` con quelle dell'import, e un URL pubblicato
  prima del file fa vedere in `wm-core` un'immagine rotta invece della foto di ripiego.
- **Scartato:** il ritardo fisso di 10 secondi di `LayerMediaObserver`.

### 2026-12-01 — Un help unico per i due caroselli delle tassonomie
- **Decide:** dev (challenge)
- **Scartato:** un help diverso per layout: `HorizontalScrollItemRepeatable` ricaricato non sa a
  quale layout appartiene, e distinguerlo vuol dire toccare il caricamento degli elementi salvati.

### 2026-12-01 — Bypass del blocco PHPStan al review-gate
- **Decide:** dev (Rubens), con conferma esplicita e separata dal commit; la responsabilità del bypass è sua.
- **Quando:** 2026-12-01T11:44:09Z
- **Motivazione:** 18 errori preesistenti su righe non toccate di `AppConfigService.php` e
  `WmPackageServiceProvider.php`, emersi lanciando PHPStan dallo shard senza il vendor del package;
  righe del diff e file nuovi senza errori.
- **Scartato:** far girare PHPStan come nella CI del package prima del commit: il package in locale
  non ha un `vendor` proprio, e la CI del package controlla comunque la PR.

### 2026-12-01 — PHPStan del package: la CI non lo esegue
La voce «Bypass del blocco PHPStan al review-gate» dice, fra le alternative scartate, che «la CI del
package controlla comunque la PR»: non è vero, ed era un'affermazione dell'agente. Il workflow
`phpstan.yml` di wm-package è `disabled_manually` su GitHub (`.claude/rules/test.md` del package,
aggiornata da `develop` il 30/11). Il controllo che vale è quello che la regola indica: l'esito
filtrato sui file toccati. Fatto così al review-gate: 0 errori sulle righe del diff e sui quattro file
nuovi; i 18 errori di `AppConfigService.php` e `WmPackageServiceProvider.php` stanno su righe non
toccate. La PR passerà comunque dal workflow `run-tests` del package, che invece gira.

## Messa in opera

Su dev e su UAT, dopo merge e deploy, la fa un `Administrator` (in forestas sia la Resource `App`
sia le tassonomie sono solo sue). Si mettono in opera tutti e 7 gli elementi del carosello delle
attività (decisione del dev).

**Al bump del puntatore di `wm-package` in forestas.** Dopo il rebase su `develop` del
2026-12-01 il package porta anche lavoro del Catasto Sentieri (oc:9062, oc:9063, oc:9084) con
migrazioni del dominio opzionale `trail_registry`, che `vendor:publish` non pubblica: va seguita
la procedura delle migrazioni del package. Finché non sono pubblicate, dallo shard falliscono
`SusTestDecisionTest` › «respinge una domanda in istruttoria e salva il motivo» (`column
"closure_reason" of relation "trail_applications" does not exist`) e
`WmPackagePublishMissingMigrationsCommandTest` › «with option accepts a declared domain without
stubs». Nessuno dei due passa da file di questo ticket.

**URL scritti a mano nel `config.json` di UAT il 2026-12-01**
(`https://forestas.uat.maphub.it/wmfe/forestasuat/1/config.json`). Su dev gli elementi sono gli
stessi e puntano agli stessi file di UAT. Servono per ricaricare gli stessi file sulle attività e
per tornare indietro: senza la feature, un elemento svuotato esce con `""`.

| `res` | `image_url` |
|---|---|
| `hiking` | `https://forestas.uat.maphub.it/wmfe/forestasuat/1/media/16021/escursionismo_400x200.jpg` |
| `mtb` | `https://forestas.uat.maphub.it/wmfe/forestasuat/1/media/16022/mtb.jpg` |
| `accessible-trails` | `https://forestas.uat.maphub.it/wmfe/forestasuat/1/media/16023/sentieri_accessibili_400x200.jpg` |
| `educational-trails` | `https://forestas.uat.maphub.it/wmfe/forestasuat/1/media/16024/sentieri_didattici.jpg` |
| `trekking` | `https://forestas.uat.maphub.it/wmfe/forestasuat/1/media/16025/trekking.jpg` |
| `nordic-walking` | `https://forestas.uat.maphub.it/wmfe/forestasuat/1/media/16028/views_from_above_400x200.jpg` |
| `horse` | `https://forestas.uat.maphub.it/wmfe/forestasuat/1/media/16026/ippovie_400x200.jpg` |

## Follow-up

- **Un box `horizontal_scroll` con un `item_type` sconosciuto** riceve comunque `image_url: ""`
  su ogni elemento, e può far partire un `UpdateAppConfigJob` per app che quella tassonomia non la
  usano: `HomeTaxonomyImageResolver::isTaxonomyBox()` riconosce un carosello per esclusione
  (`item_type` non vuoto e diverso da `poi_types`), mentre `ConfigHomeResolver` lo riconosce per
  prefisso della chiave. Due regole per la stessa decisione: un predicato condiviso le
  riunirebbe. Spreco, non corruzione.
- **L'anteprima della detail view esegue due query per carosello** a ogni render, perché istanzia
  `HomeTaxonomyImageResolver` per ciascun gruppo.
- **Un elemento senza `res`** compare nell'anteprima come card vuota invece di essere saltato.
- **Le etichette della select delle attività** ora possono portare il suffisso «senza immagine», e
  l'ordinamento `->sort()` lavora sulle etichette suffissate: l'ordine di quella tendina può
  cambiare rispetto a prima.
- **Una tassonomia con identifier `activities`** è esclusa dalla generazione dei layout per non
  collidere con il carosello nativo. `poi_types` non è un caso possibile: l'identifier deve essere
  kebab-case e l'underscore viene rifiutato dal modello.

- **Il carosello «Catalogo» del sito** (8 `itinerary-type` di `taxonomy_terms` più i cammini) non
  ha immagini: nessun layout `horizontal_scroll` elenca termini di `taxonomy_terms`, e su UAT
  itinerari e cammini non hanno attività vere (108 itinerari solo con `itinerary`, 52 cammini solo
  con `walk` e `itinerary`). Dipende dal riordino di `taxonomy_terms` che fa Giuseppe. Per la card
  dei cammini c'è già il `feature_image` del layer 8 «Cammini di Sardegna».
- **Il sito** (`wp-forestas`, `forestas_home_activity_cards()`) costruisce le card del «Catasto
  per attività» da `MAP.filters.activities`, non da `HOME`: va adeguato perché legga i box
  `horizontal_scroll`. Oggi i due insiemi coincidono (7 e 7), ma per caso.
- **`nordic-walking` su UAT** usa `views_from_above_400x200.jpg` (media 16028), la stessa
  immagine del tipo di POI «Sguardi dall'alto»: sembra un errore della configurazione. Nella messa
  in opera si ricarica lo stesso file, e il dubbio resta alla redazione.
- **L'immagine sui tipi di POI**: quando servirà, il reset notturno di forestas che tronca
  `taxonomy_poi_types` la cancellerebbe ogni notte su UAT.
- **La detail view dell'App non mostra gli elementi dei caroselli delle tassonomie** (bug
  precedente, commentato in `src/Nova/App.php` sopra `horizontalScrollItemsRepeater()`): dalla
  detail view non si vede quale immagine uscirà.
- **Su Geohub un layer senza immagine prendeva quella di una sua tassonomia** (`ConfTrait.php`,
  sezione layer). In wm-package oggi il layer usa solo il proprio media.
- **Le attività `trail`, `itinerary` e `walk`** ricalcano il tipo di percorso: vanno sistemate
  (scrum delle 10:30, Giuseppe).

- **L'alias nella `morphMap` copre solo `TaxonomyActivity`.** Le altre tassonomie salvano i media
  con `model_type` `App\Models\<Classe>` (`GeometryModel::getMorphClass()`): un field immagine su
  `TaxonomyPoiType`, `TaxonomyTheme`, `TaxonomyWhere`… fa di nuovo morire `MediaObserver::creating()`
  dove lo shard non ha la classe. Attenzione: camminiditalia ha una vera
  `App\Models\TaxonomyPoiType`, e un alias nel package sposterebbe lì la risoluzione dalla sua classe
  a quella del package.
- **`expect(fn)->not->toThrow(Throwable::class)` è sempre verde** quando l'eccezione non contiene
  «Throwable» nel messaggio. Lo stesso schema c'è in `tests/Unit/Models/UserHasUgcEnabledTest.php`,
  `tests/Feature/TrailRegistry/TrailApplicationApiDataFieldsTest.php` (due punti) e
  `tests/Feature/Nova/Filters/TaxonomyTermFilterTest.php`.
- **`PackageResourceSaveTest` › «salva il tipo percorso anche sulla scheda di un POI»** fallisce
  dallo shard con `StrayRequestException` verso osmfeatures (`SyncModelTaxonomyWhereJob`): il test non
  finge l'HTTP e il `TestCase` di forestas blocca la rete (oc:9001). Non passa da file di questo
  ticket.

## Info per altri ticket

- In `wm-core` (`develop`, `conf.selector.ts`, `confHOME`) un box `horizontal_scroll` compare
  nell'app solo se `MAP.filters` ha un filtro con la chiave uguale al suo `item_type`, e ogni
  elemento riceve per intero l'opzione del filtro con `identifier` uguale al suo `title` (vince
  l'opzione). Utile a chi aggiunge un tipo di carosello o un campo alle opzioni dei filtri.
