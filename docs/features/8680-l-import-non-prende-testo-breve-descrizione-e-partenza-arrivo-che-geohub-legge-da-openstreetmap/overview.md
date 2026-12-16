> Ticket: oc:8680
> Stato: approvata il 2026-12-16

# L'import non prende testo breve, descrizione e partenza/arrivo che Geohub legge da OpenStreetMap

## Cosa cambia

Quando l'import da Geohub trova vuoti `excerpt` o `description` di un POI, oppure `excerpt`,
`description`, `from` o `to` di una traccia, e l'elemento ha dati collegati in
`out_source_features` (colonna `out_source_feature_id`), prende il valore da `tags` di quei dati
collegati, come fa Geohub quando li mostra. Su Maphub arriva così lo stesso testo che l'app
mostrava su Geohub.

## Perché

Il collaudo dell'import di Itinera Romanica PLUS (Geohub 28 → maphub dev 3, 01/10/2026, tag
[COLLAUDO][ITINERA-ROMANICA-PLUS][2026]1) ha trovato vuoti l'`excerpt` di 73 POI su 73 e di 18
tracce su 18, la `description` di 3 POI (Geohub 2499, 2543, 2551) e `from`/`to` di 3 tracce su 3
(31715, 31722, 31723). Per esempio la traccia Geohub 31722 (Maphub 68) su Geohub mostra «da San
Lorenzo a Vaccoli a Lucca», su Maphub niente. In tutti i casi il campo salvato su Geohub è vuoto e
il testo sta nei `tags` dei dati collegati.

Il ticket parla di dati OpenStreetMap, ma `out_source_features` raccoglie dati esterni di più
fonti: per questa app le descrizioni dei POI sembrano venire da un sito WordPress
(`OutSourceImporterFeatureWP`). Il meccanismo è lo stesso.

## Punto di partenza

- **Geohub** (`app/Models/EcPoi.php::setOutSourceValue()`, `app/Models/EcTrack.php::setOutSourceValue()`):
  se l'elemento ha `out_source_feature_id` e il campo è «davvero vuoto» (`isReallyEmpty()`: null,
  `empty()`, array vuoto, oppure array la cui **prima** lingua è vuota), sostituisce l'intero campo
  con `tags[<campo>]` dei dati collegati. Sui POI lo fa per `description` ed `excerpt`, sulle tracce
  per 18 campi, fra cui `description`, `excerpt`, `from`, `to`.
- **Formato dei `tags`** (`OutSourceImporterFeatureWP`, `OutSourceImporterFeatureOSM2CAI`):
  `description` ed `excerpt` sono per lingua (`{"it": "…"}`), `from` e `to` stringhe semplici; è
  lo stesso formato che wm-package salva in `properties`.
- **wm-package**: `config/wm-geohub-import.php` mappa `description`, `excerpt` (con
  `DataTransformer::jsonToArray`), `from`, `to` e `out_source_feature_id` dentro `properties`,
  copiando il valore salvato. `GeohubImportService::fetchData()` legge solo la riga dell'elemento:
  `out_source_features` non viene mai letta.
- Un reimport sostituisce l'intero `properties` del record (`GeohubImportService`, ramo di
  aggiornamento con `fill()`), e salva senza eventi (`persistQuietly()`): l'import non aggiorna
  l'indice di ricerca, dove `EcTrack::toSearchableArray()` porta `from` e `to`.
- Nei test dell'import (`tests/Feature/Import/`) la connessione `geohub` punta al database locale
  (`SharesGeohubConnectionWithLocal`); nessun test né trait simula `out_source_features`.

## Requisiti

- <a id="r1"></a>**R1** — Importando un POI che ha `out_source_feature_id`, se `excerpt` o
  `description` è vuoto secondo la regola di [R3](#r3) e i `tags` dei dati collegati hanno quel
  campo, su Maphub `properties` contiene il valore dei `tags`.
- <a id="r2"></a>**R2** — Importando una traccia che ha `out_source_feature_id`, se `excerpt`,
  `description`, `from` o `to` è vuoto secondo la regola di [R3](#r3) e i `tags` dei dati
  collegati hanno quel campo, su Maphub `properties` contiene il valore dei `tags`. Sull'`excerpt`
  preso dai `tags` i tag HTML sono tolti in ogni lingua, come fa Geohub sulle tracce
  (`EcTrack.php:305`); sui POI no, come su Geohub.
- <a id="r3"></a>**R3** — Un campo è vuoto con la stessa regola di Geohub: null, stringa vuota,
  array vuoto, oppure array la cui prima lingua è vuota. In quel caso il campo viene sostituito per
  intero dal valore dei `tags`, anche se altre lingue avevano un testo.
- <a id="r4"></a>**R4** — Un campo non vuoto resta quello salvato su Geohub; un elemento senza
  `out_source_feature_id`, con dati collegati inesistenti o senza quel campo nei `tags`, si importa
  come prima.

## Rischi

- **L'indice di ricerca non si aggiorna con l'import.** Il ticket segnala `from`/`to` mancanti
  anche nella ricerca; l'import salva senza eventi e non reindicizza. Dopo il reimport la ricerca
  mostra partenza e arrivo solo se l'indice viene rigenerato: va detto a chi lancia il reimport.
- **Il reimport cancella le correzioni manuali** fatte su Maphub dev ai campi in `properties`. È il
  motivo per cui il reimport si fa una volta sola, dopo oc:8678, oc:8679 e oc:8680.
- **Il controllo del vuoto va fatto sul dato grezzo.** `DataTransformer::jsonToArray()` toglie le
  lingue vuote: dopo il transformer `{"it":"","en":"Hello"}` diventa `{"en":"Hello"}` e non
  risulterebbe più vuoto, mentre per Geohub lo è. Un test copre questo caso.
- **Lo schema simulato nei test può non corrispondere a quello reale** di `out_source_features`:
  per questo la verifica comprende una prova a mano in locale su un elemento vero.

## Out of scope

- Gli altri 14 campi che Geohub ricava dai dati collegati sulle tracce (`distance`, `ascent`,
  `descent`, `ele_min`, `ele_max`, `ele_from`, `ele_to`, `duration_forward`, `duration_backward`,
  `ref`, `difficulty`, `cai_scale`, `audio`, `related_url`): eventuale ticket a parte.
- Il reimport di Itinera Romanica PLUS su Maphub dev e la rigenerazione dell'indice di ricerca: un
  unico passaggio quando oc:8678, oc:8679 e oc:8680 sono pronti; chi lo lancia si decide allora.
- In maphub solo il bump del submodule, nella stessa PR del ticket.

## Moduli toccati

Previsti, tutti in wm-package:

- `src/Services/Import/GeohubImportService.php` — lettura dei dati collegati e ripiego sui campi vuoti
- `config/wm-geohub-import.php` — eventuale elenco dei campi con ripiego per ec_poi ed ec_track
- `tests/Concerns/` — trait che simula `out_source_features`
- `tests/Feature/Import/` — test di [R1](#r1)–[R4](#r4)
