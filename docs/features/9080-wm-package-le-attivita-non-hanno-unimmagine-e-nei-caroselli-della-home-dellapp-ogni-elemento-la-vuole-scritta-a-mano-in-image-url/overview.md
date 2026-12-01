> Ticket: oc:9080
> Stato: approvata il 2026-12-01

# wm-package: le attività non hanno un'immagine, e nei caroselli della home dell'app ogni elemento la vuole scritta a mano in Image URL

## Cosa cambia

Una `TaxonomyActivity` può avere un'immagine, facoltativa, caricata dalla sua Resource Nova come
l'immagine di un `Layer`. Nei caroselli delle attività della home dell'app (layout
`horizontal_scroll_activities` del campo `config_home` della Resource `App`), un elemento con il
field `Image URL` vuoto esce nel `config.json` con la thumbnail 400×200 dell'immagine della sua
attività. Un elemento con `Image URL` compilato esce con quel valore, come oggi.

L'URL dell'attività si aggiunge quando si scrive il `config.json`, non si salva in `config_home`:
nel form dell'App il field resta vuoto, e il carosello segue l'immagine attuale dell'attività.
Quando l'immagine di un'attività cambia, il `config.json` delle app che la usano in un carosello
si riscrive.

La forma del box `horizontal_scroll` nel `config.json` non cambia: webapp, app e sito WordPress
continuano a leggere un URL in `image_url`.

## Perché

Nella home dell'app ci sono caroselli orizzontali delle attività, e ogni elemento oggi vuole
l'URL di un'immagine scritto a mano. Su Geohub le tassonomie avevano un'immagine, il package no.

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
- <a id="r2"></a>**R2** — Nel `config.json`, un elemento di un box `horizontal_scroll` con
  `item_type: "activities"` e `image_url` vuoto in `config_home` esce con l'URL della thumbnail
  400×200 dell'immagine della sua attività. Se l'attività non ha un'immagine, o la thumbnail non è
  ancora stata generata, `image_url` resta `""`, come oggi.
- <a id="r3"></a>**R3** — Un elemento con `Image URL` compilato esce con quel valore, anche se
  l'attività ha un'immagine. Un valore fatto di soli spazi vale come vuoto.
- <a id="r4"></a>**R4** — L'URL dell'attività non si salva in `config_home`: dopo il salvataggio
  dell'App il field `Image URL` di quell'elemento resta vuoto nel form.
- <a id="r5"></a>**R5** — Quando a un'attività si aggiunge, si sostituisce o si toglie l'immagine,
  il `config.json` di ogni App che ha quell'attività in un carosello `horizontal_scroll_activities`
  si riscrive: quando la thumbnail 400×200 è stata generata, se l'immagine è nuova; subito, se è
  stata tolta. Non si aspetta un ritardo fisso.
- <a id="r6"></a>**R6** — Le chiavi del `config.json` e la forma del box `horizontal_scroll` non
  cambiano. Il carosello dei tipi di POI (`horizontal_scroll_poi_types`) resta com'è.
- <a id="r7"></a>**R7** — [UX] L'help del field `Image URL` degli elementi dei caroselli delle
  tassonomie dice cosa succede quando resta vuoto: per un'attività si usa l'immagine
  dell'attività, per un tipo di POI l'elemento resta senza immagine. L'help del field immagine di
  `TaxonomyActivity` dice dove viene usata. I testi nuovi sono in tutte le lingue di
  `resources/lang/` (de, en, es, fr, it).
- <a id="r8"></a>**R8** — Tutto il lavoro sta in `wm-package`, senza migrazioni: la tabella `media`
  è polimorfica. Lo shard forestas riceve solo il nuovo puntatore del submodule.

## Rischi

Dalla challenge del 2026-12-01: 17 punti, verificati sul codice e sui dati di UAT e dev. Quattro
reali, gestiti così:

- **Thumbnail non ancora pronta.** Le conversion sono in coda sulla coda `default`, la stessa
  delle foto importate, e `MediaService::getThumbnailUrl()` costruisce l'URL senza controllare che
  il file esista. Con un ritardo fisso il `config.json` potrebbe pubblicare un URL che risponde
  404, e `wm-core` (`box.component.html`) mostrerebbe un'immagine rotta invece della foto di
  ripiego. Mitigazione: [R2](#r2) e [R5](#r5), riscrittura a conversion finita
  (`ConversionHasBeenCompletedEvent` di Spatie) e `image_url` vuoto finché la thumbnail non c'è.
- **Più immagini sulla stessa attività.** La collection `default` di `GeometryModel` non è
  `singleFile()`, e il field di Ebess accetta più file. Mitigazione: [R1](#r1), collection
  `default` registrata `singleFile()` su `TaxonomyActivity`.
- **Help condiviso fra i due caroselli.** `HorizontalScrollItemRepeatable` serve sia
  `horizontal_scroll_activities` sia `horizontal_scroll_poi_types`, e un elemento ricaricato non sa
  a quale layout appartiene. Mitigazione: [R7](#r7), un help valido per tutti e due. Dal form
  l'editor continua a non vedere quale immagine uscirà: la detail view dell'App non mostra gli
  elementi (bug precedente, commentato in `src/Nova/App.php`).
- **Su dev e UAT non si vede niente senza toccare dati veri.** I 7 elementi del carosello delle
  attività hanno l'`Image URL` scritto a mano, e su dev puntano ai file di UAT. Mitigazione: messa
  in opera su tutti e due gli ambienti, fatta da un `Administrator` (in forestas sia la Resource
  `App` sia le tassonomie sono solo sue): si salvano in `notes.md` i 7 URL di oggi, si carica su
  ogni attività il file che usa oggi il suo elemento, si svuotano i 7 `Image URL`, si controlla il
  `config.json` pubblicato. Gli URL salvati servono anche per tornare indietro: senza la feature,
  gli elementi svuotati uscirebbero con `""`. Il reset notturno di UAT non tocca né
  `taxonomy_activities` né la tabella `media` (`.claude/rules/import-sardegna-sentieri.md` di
  forestas, «Le attività invece non si troncano»), quindi le immagini caricate restano.

Ipotetici, lasciati com'erano: un Editor che svuota l'`Image URL` senza poter caricare l'immagine
(non in forestas); il media con l'`app_id` della prima App, che dipende dall'esistenza di quell'App
e dell'utente che l'ha caricato; un observer che fa query prima di controllare il model (nel piano
filtra subito); un'immagine unica per tutte le app di uno shard con più app; un PNG trasparente o
una conversion fallita; due cambi di immagine entro pochi secondi, con `UpdateAppConfigJob` unico;
media rimasti dopo un rollback.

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

Previsti, tutti in `wm-package`:

- `src/Nova/TaxonomyActivity.php` — field immagine
- `src/Models/TaxonomyActivity.php` — collection `default` `singleFile()`
- `src/Services/Models/App/AppConfigService.php` — `config_section_home()`, immagine dell'attività
  negli elementi senza `image_url`
- la riscrittura del `config.json` quando l'immagine di un'attività cambia: un listener di
  `ConversionHasBeenCompletedEvent` e un observer della cancellazione del media, e la loro
  registrazione
- `src/Nova/Flexible/ConfigHome/HorizontalScrollItemRepeatable.php` — help di `Image URL`
- `resources/lang/{de,en,es,fr,it}.json`
- test in `tests/Feature/`
