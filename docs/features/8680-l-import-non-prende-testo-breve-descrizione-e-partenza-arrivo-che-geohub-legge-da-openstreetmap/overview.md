> Ticket: oc:8680
> Stato: chiusa il 2026-12-16 · approvata il 2026-12-16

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
  - Verifica: [GeohubImportOutSourceFallbackTest.php](../../../tests/Feature/Import/GeohubImportOutSourceFallbackTest.php) › `test_fills_the_poi_excerpt_and_description_from_the_out_source_tags_when_empty`, `test_keeps_html_in_the_poi_excerpt_taken_from_the_tags`
  - Verifica: a mano — agente su richiesta della dev, 2026-12-16: import locale dei POI Geohub 2499 e 2373 dalla copia del database Geohub ([notes.md](notes.md#2026-12-16--prova-a-mano-in-locale-task-6))
- <a id="r2"></a>**R2** — Importando una traccia che ha `out_source_feature_id`, se `excerpt`,
  `description`, `from` o `to` è vuoto secondo la regola di [R3](#r3) e i `tags` dei dati
  collegati hanno quel campo, su Maphub `properties` contiene il valore dei `tags`. Sull'`excerpt`
  preso dai `tags` i tag HTML sono tolti in ogni lingua, come fa Geohub sulle tracce
  (`EcTrack.php:305`); sui POI no, come su Geohub.
  - Verifica: [GeohubImportOutSourceFallbackTest.php](../../../tests/Feature/Import/GeohubImportOutSourceFallbackTest.php) › `test_fills_the_track_excerpt_description_from_and_to_from_the_out_source_tags_when_empty`, `test_fetch_data_applies_the_fallback_to_a_geohub_track`, `test_strips_html_from_the_track_excerpt_taken_from_the_tags`, `test_the_track_excerpt_taken_from_the_tags_reaches_properties_through_the_transformer`
  - Verifica: a mano — agente su richiesta della dev, 2026-12-16: import locale della traccia Geohub 31722 dalla copia del database Geohub ([notes.md](notes.md#2026-12-16--prova-a-mano-in-locale-task-6))
- <a id="r3"></a>**R3** — Un campo è vuoto con la stessa regola di Geohub: null, stringa vuota,
  array vuoto, oppure array la cui prima lingua è vuota. In quel caso il campo viene sostituito per
  intero dal valore dei `tags`, anche se altre lingue avevano un testo.
  - Verifica: [GeohubImportOutSourceFallbackTest.php](../../../tests/Feature/Import/GeohubImportOutSourceFallbackTest.php) › `test_treats_a_field_whose_first_language_is_empty_as_empty`, `test_treats_null_empty_string_and_a_null_only_language_as_empty`
- <a id="r4"></a>**R4** — Un campo non vuoto resta quello salvato su Geohub; un elemento senza
  `out_source_feature_id`, con dati collegati inesistenti o senza quel campo nei `tags`, si importa
  come prima.
  - Verifica: [GeohubImportOutSourceFallbackTest.php](../../../tests/Feature/Import/GeohubImportOutSourceFallbackTest.php) › `test_keeps_a_field_that_is_not_empty`, `test_leaves_the_row_unchanged_without_out_source_feature_id`, `test_leaves_the_row_unchanged_when_the_out_source_feature_does_not_exist`, `test_leaves_the_field_unchanged_when_the_tags_do_not_have_it`, `test_does_nothing_for_an_entity_without_out_source_fallback`

## Rischi

Superati: il controllo del vuoto si fa sul dato grezzo, prima di `DataTransformer::jsonToArray()`
([R3](#r3), test sulla prima lingua vuota). Lo schema simulato dei test non è stato confrontato
colonna per colonna con quello vero: la prova a mano ha però letto la tabella vera
`out_source_features` di Geohub, con `tags` salvato come stringa JSON per lingua, la stessa forma
che simula il trait, e il ripiego ha funzionato.

Ancora aperti, spostati nelle note dev del ticket oc:8680 per chi lancerà il reimport:

- **L'indice di ricerca non si aggiorna con l'import**: dopo il reimport va rigenerato, altrimenti
  la ricerca resta senza partenza e arrivo.
- **Il reimport cancella le correzioni manuali** fatte su Maphub dev ai campi in `properties`: per
  questo si fa una volta sola, dopo oc:8678, oc:8679 e oc:8680.

## Out of scope

- Gli altri 14 campi che Geohub ricava dai dati collegati sulle tracce (`distance`, `ascent`,
  `descent`, `ele_min`, `ele_max`, `ele_from`, `ele_to`, `duration_forward`, `duration_backward`,
  `ref`, `difficulty`, `cai_scale`, `audio`, `related_url`): eventuale ticket a parte.
- Il reimport di Itinera Romanica PLUS su Maphub dev e la rigenerazione dell'indice di ricerca: un
  unico passaggio quando oc:8678, oc:8679 e oc:8680 sono pronti; chi lo lancia si decide allora.
- In maphub solo il bump del submodule, nella stessa PR del ticket.

## Moduli toccati

Tutti in wm-package:

- `src/Services/Import/GeohubImportService.php` — `applyOutSourceFallback()`, `isReallyEmpty()`,
  `getModelKeyForTable()` e la chiamata in `fetchData()`
- `config/wm-geohub-import.php` — chiave `out_source_fallback` su `ec_poi` ed `ec_track`
- `phpunit.xml.dist` — `<exclude>` del test nuovo, che usa `Tests\TestCase` dello shard
- `tests/Concerns/SimulatesGeohubOutSourceSchema.php` — tabella `out_source_features` simulata
- `tests/Feature/Import/GeohubImportOutSourceFallbackTest.php` — test di [R1](#r1)–[R4](#r4)
- `docs/features/8680-…/` — overview, piano, note
- `docs/knowledge/import-geohub-e-taxonomy.md` — sezione sui campi vuoti presi dai dati collegati
