> Ticket: oc:9080
> Stato: chiusa il 2026-12-02 · approvata il 2026-12-01

# wm-package: le attività non hanno un'immagine, e nei caroselli della home dell'app ogni elemento la vuole scritta a mano in Image URL

## Cosa cambia

Una `TaxonomyActivity` può avere un'immagine, facoltativa, caricata dalla sua Resource Nova come
l'immagine di un `Layer`. Nei caroselli delle attività della home dell'app (layout
`horizontal_scroll_activities` del campo `config_home` della Resource `App`), un elemento con il
field `Image URL` vuoto esce nel `config.json` con la thumbnail 400×200 dell'immagine della sua
attività. Un elemento con `Image URL` compilato esce con quel valore, come prima di questo lavoro.

L'URL dell'attività si aggiunge quando si scrive il `config.json`, non si salva in `config_home`:
nel form dell'App il field resta vuoto, e il carosello segue l'immagine attuale dell'attività.
Quando l'immagine di un'attività cambia, il `config.json` delle app che la usano in un carosello
si riscrive.

La forma del box `horizontal_scroll` nel `config.json` non cambia: webapp, app e sito WordPress
continuano a leggere un URL in `image_url`.

## Perché

Nella home dell'app ci sono caroselli orizzontali delle attività, e prima di questo lavoro ogni
elemento voleva l'URL di un'immagine scritto a mano. Su Geohub le tassonomie avevano un'immagine,
il package no.

*Fonte:* scrum del 01/12/2026, call delle 08:23, Giuseppe: «In automatico prende l'immagine della
tassonomia», e «quell'URL immagine rimane». Call delle 10:30, Giuseppe: «ora al momento mettila
solo in attività»; «la fonte per Web e WordPress deve essere la stessa»; «Di base non devi
modificare le chiavi». Il sito WordPress di forestas (carosello «Catasto per attività» della home)
leggerà le stesse immagini dagli stessi box di `HOME`.

## Punto di partenza

Oggi, in `wm-package`:

- **Media delle tassonomie.** `TaxonomyActivity` estende `Taxonomy` → `Polygon` → `GeometryModel`,
  che implementa già `HasMedia` con la collection `default` e le conversion delle thumbnail in coda
  (`src/Models/Abstracts/GeometryModel.php`, `registerMediaConversions()`, `->queued()`). Nessuna
  Resource delle tassonomie ha un field per caricare un'immagine: `AbstractTaxonomyResource::fields()`
  ha nome, descrizione, icona e properties, e `src/Nova/TaxonomyActivity.php` aggiunge le tracce
  associate. Nel DB locale di forestas non c'è nessun media di una tassonomia.
- **Chi può modificare un'attività.** `TaxonomyActivityPolicy::update()` restituisce `true` solo
  per il ruolo `Administrator`.
- **Il media di un model senza `app_id`.** `MediaObserver::creating()` gli assegna la prima App
  esistente (`App::query()->min('id')`) e la geometria di ripiego, e scrive un warning nel log.
- **Il carosello delle attività.** `ConfigHomeResolver::fromRepeaterItems()` salva in `config_home`
  l'`image_url` così come è stato scritto. `AppConfigService::config_section_home()` copia
  `config_home` nel `config.json` senza ricalcolare nulla (`getRawOriginal('config_home')`). Il
  layout POI/tracce (`horizontal_scroll_poi_track`) fa già «immagine del model se manca quella
  manuale», ma al salvataggio: `mergeItemImage()` scrive l'URL del POI dentro `config_home`.
- **La riscrittura del `config.json`.** `LayerMediaObserver` accoda `UpdateAppConfigJob` 10 secondi
  dopo la creazione o la cancellazione di un media di un `Layer`, per dare tempo alle conversion.
  Nessun observer lo fa per i media delle tassonomie.
- **La thumbnail 400×200** è la misura che `AppConfigService::config_section_map()` usa per il
  `feature_image` dei layer (`MediaService::getThumbnailUrl()`).
- **Le app.** `wm-core` (`develop`, `conf.selector.ts`, `confHOME`) mostra un box
  `horizontal_scroll` solo se in `MAP.filters` c'è un filtro con la chiave uguale al suo
  `item_type`, e copia dentro ogni elemento l'opzione del filtro con `identifier` uguale al `title`
  dell'elemento.
- **UAT di forestas.** `HOME` ha un carosello delle attività con 7 elementi (`hiking`, `mtb`,
  `accessible-trails`, `educational-trails`, `trekking`, `nordic-walking`, `horse`), tutti con
  l'`Image URL` scritto a mano verso immagini già caricate su wmfe.

## Requisiti

- <a id="r1"></a>**R1** — La Resource Nova `TaxonomyActivity` ha un field per caricare
  un'immagine facoltativa, nella collection `default` del model, come il field `Image` della
  Resource `Layer`. L'immagine è una sola: caricarne una nuova sostituisce la precedente. Le altre
  tassonomie non hanno il field.
  - Verifica: [TaxonomyActivityImageTest.php](../../../tests/Feature/TaxonomyActivityImageTest.php) › `keeps a single image on an activity: a new upload replaces the previous one`
  - Verifica: [TaxonomyActivityImageTest.php](../../../tests/Feature/TaxonomyActivityImageTest.php) › `shows a single-image field on the default collection in the TaxonomyActivity resource`
- <a id="r2"></a>**R2** — Nel `config.json`, un elemento di un box `horizontal_scroll` con
  `item_type: "activities"` e `image_url` vuoto in `config_home` esce con l'URL della thumbnail
  400×200 dell'immagine della sua attività. Se l'attività non ha un'immagine, o la thumbnail non è
  ancora stata generata, `image_url` resta `""`, come prima di questo lavoro.
  - Verifica: [AppConfigHomeActivityImageTest.php](../../../tests/Feature/AppConfigHomeActivityImageTest.php) › `uses the activity thumbnail when the item image_url is empty`
  - Verifica: [AppConfigHomeActivityImageTest.php](../../../tests/Feature/AppConfigHomeActivityImageTest.php) › `leaves image_url empty while the thumbnail is not generated yet`
  - Verifica: [AppConfigHomeActivityImageTest.php](../../../tests/Feature/AppConfigHomeActivityImageTest.php) › `leaves image_url empty when the activity has no image`
- <a id="r3"></a>**R3** — Un elemento con `Image URL` compilato esce con quel valore, anche se
  l'attività ha un'immagine. Un valore fatto di soli spazi vale come vuoto.
  - Verifica: [AppConfigHomeActivityImageTest.php](../../../tests/Feature/AppConfigHomeActivityImageTest.php) › `keeps the manual image_url when it is filled in`
  - Verifica: [AppConfigHomeActivityImageTest.php](../../../tests/Feature/AppConfigHomeActivityImageTest.php) › `treats a whitespace-only image_url as empty`
- <a id="r4"></a>**R4** — L'URL dell'attività non si salva in `config_home`: dopo il salvataggio
  dell'App il field `Image URL` di quell'elemento resta vuoto nel form.
  - Verifica: [AppConfigHomeHorizontalScrollTest.php](../../../tests/Feature/Nova/AppConfigHomeHorizontalScrollTest.php) › `stores an empty image_url in config_home when the activity has an image`
- <a id="r5"></a>**R5** — Quando a un'attività si aggiunge, si sostituisce o si toglie l'immagine,
  il `config.json` di ogni App che ha quell'attività in un carosello `horizontal_scroll_activities`
  si riscrive: quando la thumbnail 400×200 è stata generata, se l'immagine è nuova; subito, se è
  stata tolta. Non si aspetta un ritardo fisso.
  - Verifica: [TaxonomyActivityImageConfigRefreshTest.php](../../../tests/Feature/TaxonomyActivityImageConfigRefreshTest.php) › `dispatches UpdateAppConfigJob for each app using the activity when its 400x200 thumbnail is completed`
  - Verifica: [TaxonomyActivityImageConfigRefreshTest.php](../../../tests/Feature/TaxonomyActivityImageConfigRefreshTest.php) › `dispatches UpdateAppConfigJob when the activity image is deleted`
  - Verifica: a mano — agente e dev, 2026-12-01: in locale, immagine caricata sull'attività `hiking` e `Image URL` svuotato; Horizon ha eseguito `PerformConversionsJob` e subito dopo `UpdateAppConfigJob`, e il `config.json` su MinIO ha l'URL `…/media/97360/conversions/dolomiti-1200x630-thumbnail_400_200.jpg`, che risponde 200
- <a id="r6"></a>**R6** — Le chiavi del `config.json` e la forma del box `horizontal_scroll` non
  cambiano. Il carosello dei tipi di POI (`horizontal_scroll_poi_types`) resta com'è.
  - Verifica: [AppConfigHomeActivityImageTest.php](../../../tests/Feature/AppConfigHomeActivityImageTest.php) › `keeps the horizontal_scroll box keys unchanged`
  - Verifica: [AppConfigHomeActivityImageTest.php](../../../tests/Feature/AppConfigHomeActivityImageTest.php) › `does not touch poi_types items`
- <a id="r7"></a>**R7** — [UX] L'help del field `Image URL` degli elementi dei caroselli delle
  tassonomie dice cosa succede quando resta vuoto: si usa l'immagine caricata sulla tassonomia
  scelta — attività o termine — e l'elemento resta senza immagine se quella tassonomia non ne ha
  una, come accade sempre per i tipi di POI, che un'immagine non possono averla. L'help del field
  immagine di `TaxonomyActivity` e di `TaxonomyTerm` dice dove viene usata. I testi nuovi sono in
  tutte le lingue di `resources/lang/` (de, en, es, fr, it).
  - Verifica: [AppConfigHomeHorizontalScrollTest.php](../../../tests/Feature/Nova/AppConfigHomeHorizontalScrollTest.php) › `explains in the Image URL help what happens when it is left empty`
  - Verifica: [TaxonomyActivityImageTest.php](../../../tests/Feature/TaxonomyActivityImageTest.php) › `shows a single-image field on the default collection in the TaxonomyActivity resource`
- <a id="r8"></a>**R8** — Tutto il lavoro sta in `wm-package`, senza migrazioni: la tabella `media`
  è polimorfica. Lo shard forestas riceve solo il nuovo puntatore del submodule.
  - Verifica: a mano — agente, 2026-12-01: `git diff --stat develop -- database/` vuoto; in forestas `php artisan wm-package:publish-missing-migrations --dry-run` dice «Tutti gli stub wm-package obbligatori risultano allineati al database»

- <a id="r9"></a>**R9** — Un `TaxonomyTerm` può avere un'immagine, facoltativa e una sola,
  caricata dalla sua Resource Nova. Il field si comporta come `icon`: compare su ogni record,
  famiglia o termine che sia, ed è nascosto dall'index. Caricarne una nuova sostituisce la
  precedente.
  - Verifica: [TaxonomyTermImageTest.php](../../../tests/Feature/TaxonomyTermImageTest.php) › `keeps a single image on a taxonomy: a new upload replaces the previous one`
  - Verifica: [TaxonomyTermImageTest.php](../../../tests/Feature/TaxonomyTermImageTest.php) › `shows a single-image field on the default collection in the TaxonomyTerm resource`
- <a id="r10"></a>**R10** — Il campo `config_home` della Resource `App` offre un layout
  `horizontal_scroll` per ogni famiglia di `taxonomy_terms` accesa sull'app, generato a runtime e
  non scritto nel codice. Dentro il box si scelgono i termini di quella famiglia e, per ciascuno,
  un `Image URL` facoltativo: le stesse operazioni dei caroselli già esistenti.
  - Verifica: [AppConfigHomeTaxonomyLayoutsTest.php](../../../tests/Feature/Nova/AppConfigHomeTaxonomyLayoutsTest.php) › `offers one horizontal scroll layout for each taxonomy enabled on the app`
  - Verifica: [AppConfigHomeTaxonomyLayoutsTest.php](../../../tests/Feature/Nova/AppConfigHomeTaxonomyLayoutsTest.php) › `keeps the layout of a taxonomy that is no longer enabled but is still used in config_home`
- <a id="r11"></a>**R11** — Nel `config.json` un box dei termini esce con
  `box_type: "horizontal_scroll"` e `item_type` uguale all'identifier della famiglia (per esempio
  `itinerary-type`). Un elemento con `Image URL` vuoto esce con la thumbnail 400×200 dell'immagine
  del suo termine; un elemento con `Image URL` compilato esce con quel valore. Come per le attività
  ([R4](#r4)), l'URL ricavato non si salva in `config_home`.
  - Verifica: [AppConfigHomeTaxonomyTermImageTest.php](../../../tests/Feature/AppConfigHomeTaxonomyTermImageTest.php) › `uses the term thumbnail when the item image_url is empty`
  - Verifica: [AppConfigHomeTaxonomyLayoutsTest.php](../../../tests/Feature/Nova/AppConfigHomeTaxonomyLayoutsTest.php) › `stores the items of a taxonomy carousel instead of emptying them on save`
- <a id="r12"></a>**R12** — Quando a un termine si aggiunge, si sostituisce o si toglie l'immagine,
  il `config.json` delle app che lo usano in un carosello si riscrive da sé, senza che nessuno
  riapra la Resource `App`.
  - Verifica: [TaxonomyTermImageConfigRefreshTest.php](../../../tests/Feature/TaxonomyTermImageConfigRefreshTest.php) › `rewrites the config of the apps using a term when its thumbnail is ready`
  - Verifica: [TaxonomyTermImageConfigRefreshTest.php](../../../tests/Feature/TaxonomyTermImageConfigRefreshTest.php) › `dispatches UpdateAppConfigJob when the term image is deleted`
- <a id="r13"></a>**R13** — [UX] Chi costruisce un carosello vede l'immagine che verrà usata, in
  due momenti. Mentre sceglie: l'etichetta nella select dell'`Elemento` segnala le tassonomie senza
  immagine. Dopo aver salvato: la detail view della Resource `App` mostra, per ogni elemento del
  box, la miniatura che finirà nel `config.json` — l'immagine della tassonomia, oppure l'`Image
  URL` se compilato — con il nome tradotto, l'icona della tassonomia quando c'è, e un posto vuoto
  dove l'immagine manca. L'anteprima è di sola lettura e l'URL che vi compare è sanificato con
  `e()`, perché `image_url` è scritto a mano e il contenuto finisce nella pagina come HTML.
  - Verifica: [AppConfigHomeTaxonomyLayoutsTest.php](../../../tests/Feature/Nova/AppConfigHomeTaxonomyLayoutsTest.php) › `marks in the item select the taxonomies that have no image`
  - Verifica: [AppConfigHomeTaxonomyLayoutsTest.php](../../../tests/Feature/Nova/AppConfigHomeTaxonomyLayoutsTest.php) › `escapes a hand written image_url in the preview`
  - Verifica: [AppConfigHomeTaxonomyLayoutsTest.php](../../../tests/Feature/Nova/AppConfigHomeTaxonomyLayoutsTest.php) › `shows the translated name of the taxonomy in the preview, not its identifier`

## Rischi

Dalla challenge del 2026-12-01: 17 punti, verificati sul codice e sui dati di UAT e dev. Quattro
reali, tre superati dal lavoro e uno aperto:

- **Thumbnail non ancora pronta**: superato con [R2](#r2) e [R5](#r5). Il `config.json` si
  riscrive a conversion finita, e finché la thumbnail non c'è l'elemento esce con `""`.
- **Più immagini sulla stessa attività**: superato con [R1](#r1), collection `default`
  `singleFile()`.
- **Help condiviso fra tutti i caroselli**: superato con [R7](#r7). Che la detail view dell'App
  non mostri gli elementi del box resta vero — `->showOnDetail()` sul Repeater rompe la pagina,
  vedi «Bug trovati» in [notes.md](notes.md) — ma non è più un problema per chi configura, perché
  [R13](#r13) mostra lì l'anteprima con le immagini.
- **Su dev e UAT non si vede niente senza toccare dati veri**: aperto. È la messa in opera dopo
  merge e deploy, Task 6 di [plan.md](plan.md), con i 7 URL del 2026-12-01 salvati in
  [notes.md](notes.md), sezione «Messa in opera».

Dal secondo ciclo, 2026-12-02:

- **I job in coda al momento del rilascio**: reale, e va gestito al deploy. Il rename del listener
  rende irrisolvibile il nome serializzato nei payload già accodati: dopo il deploy serve
  `horizon:terminate`, e le conversion eventualmente in coda vanno rilanciate. È successo in
  locale ed è in «Bug trovati» di [notes.md](notes.md).
- **Una tassonomia con identifier `activities`**: superato nel codice, che la esclude dalla
  generazione dei layout. `poi_types` non è un caso possibile: l'identifier deve essere kebab-case
  e il modello rifiuta l'underscore.
- **Spegnere una tassonomia accesa**: superato con [R10](#r10), che genera il layout anche per le
  tassonomie già citate in `config_home`.

Ipotetici, lasciati com'erano: un Editor che svuota l'`Image URL` senza poter caricare l'immagine
(non in forestas); il media con l'`app_id` della prima App; un'immagine unica per tutte le app di
uno shard con più app; un PNG trasparente o una conversion fallita; due cambi di immagine entro
pochi secondi; media rimasti dopo un rollback; uno shard con un proprio `App\Models\TaxonomyActivity`
che non estende la classe del package, che l'alias nella `morphMap` manderebbe sulla classe del
package.

## Out of scope

- L'immagine su `TaxonomyPoiType` e sui termini di `taxonomy_terms`: Giuseppe, call delle 10:30,
  «mettila solo in attività» e «ci penserò io a sistemare taxonomy terms».
- Il carosello «Catalogo» del sito (tipi di itinerario e cammini) e l'adeguamento del sito
  WordPress (`wp-forestas`) perché le card leggano i box di `HOME`: si fanno nel sito, dopo questo
  ticket.
- L'icona personalizzata degli elementi del carosello: rinviata nella call delle 10:30.
- Togliere le attività `trail`, `itinerary` e `walk`, che ricalcano il tipo di percorso.
- Svuotare gli `Image URL` scritti a mano su UAT: è una scelta della redazione, elemento per
  elemento.
- Misure diverse dalla 400×200.

## Moduli toccati

Toccati davvero, da `git diff --name-only` fra la base del branch e HEAD, più i file della
chiusura:

- `.claude/rules/job-e-import.md`
- `.claude/rules/modelli.md`
- `.claude/rules/nova.md`
- `.claude/rules/test.md`
- `CLAUDE.md`
- `docs/features/9080-wm-package-le-attivita-non-hanno-unimmagine-e-nei-caroselli-della-home-dellapp-ogni-elemento-la-vuole-scritta-a-mano-in-image-url/notes.md`
- `docs/features/9080-wm-package-le-attivita-non-hanno-unimmagine-e-nei-caroselli-della-home-dellapp-ogni-elemento-la-vuole-scritta-a-mano-in-image-url/overview.md`
- `docs/features/9080-wm-package-le-attivita-non-hanno-unimmagine-e-nei-caroselli-della-home-dellapp-ogni-elemento-la-vuole-scritta-a-mano-in-image-url/plan.md`
- `docs/knowledge/configurazione-app-e-config-json.md`
- `phpunit.xml.dist`
- `resources/lang/de.json`
- `resources/lang/en.json`
- `resources/lang/es.json`
- `resources/lang/fr.json`
- `resources/lang/it.json`
- `src/Listeners/RefreshAppConfigOnTaxonomyThumbnail.php`
- `src/Models/Media.php`
- `src/Models/TaxonomyActivity.php`
- `src/Models/TaxonomyTerm.php`
- `src/Nova/App.php`
- `src/Nova/Flexible/ConfigHome/HorizontalScrollItemRepeatable.php`
- `src/Nova/Flexible/Resolvers/ConfigHomeResolver.php`
- `src/Nova/TaxonomyActivity.php`
- `src/Nova/TaxonomyTerm.php`
- `src/Observers/TaxonomyMediaObserver.php`
- `src/Providers/EventServiceProvider.php`
- `src/Services/Models/App/AppConfigService.php`
- `src/Services/Models/App/HomeTaxonomyImageResolver.php`
- `src/Services/Models/App/TaxonomyImageConfigRefresher.php`
- `src/Services/Models/MediaService.php`
- `src/WmPackageServiceProvider.php`
- `tests/Feature/AppConfigHomeActivityImageTest.php`
- `tests/Feature/AppConfigHomeTaxonomyTermImageTest.php`
- `tests/Feature/Nova/AppConfigHomeHorizontalScrollTest.php`
- `tests/Feature/Nova/AppConfigHomeTaxonomyLayoutsTest.php`
- `tests/Feature/TaxonomyActivityImageConfigRefreshTest.php`
- `tests/Feature/TaxonomyActivityImageTest.php`
- `tests/Feature/TaxonomyTermImageConfigRefreshTest.php`
- `tests/Feature/TaxonomyTermImageTest.php`
