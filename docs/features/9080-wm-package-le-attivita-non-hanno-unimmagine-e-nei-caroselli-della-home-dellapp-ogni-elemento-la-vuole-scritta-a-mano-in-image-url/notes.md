> Ticket: oc:9080
> Overview approvata il 2026-12-01 · impronta `5884dae2a804f57677a71242b54d508bad04cd20`

# Notes — Immagine delle attività nei caroselli della home dell'app

## Modifiche ai requisiti

Nessuna, per ora.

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
