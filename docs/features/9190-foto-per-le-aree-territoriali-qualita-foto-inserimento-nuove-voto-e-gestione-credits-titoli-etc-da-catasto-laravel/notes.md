> Ticket: oc:9190
> Overview approvata il 2026-12-18 · impronta `deb9c2c76f01664f1356c0310399631f4e1276ab`

# Notes — Foto delle aree territoriali: crediti in Nova e ricerca delle foto

## Modifiche ai requisiti

Nessuna.

## Divergenze dal piano, task per task

### Tutti i task — test con il `TestCase` dello shard
- **Piano:** test sul database del package (`DB_DATABASE=wm_package`).
- **Fatto:** i test nuovi usano `Tests\TestCase` e girano dallo shard, sul suo database di test
  (`forestas_testing`); sono negli `<exclude>` della testsuite del package e nella testsuite dello
  shard di `phpunit.xml.dist`.
- **Perché:** dal container di forestas `wm-package/vendor` non esiste, e i test con il
  `TestCase` del package non partono (`ImageCreditsTest`: 4 falliti con 0 asserzioni).

### Task 3 — Didascalia letta sempre come `jsonb`
- **Piano:** `custom_properties->>'caption'` per un testo, `jsonb` per un oggetto con le lingue.
- **Fatto:** una sola espressione su `(custom_properties->'caption')::jsonb`, che sceglie con
  `jsonb_typeof()`: un testo con `#>> '{}'`, un oggetto con i soli valori (`jsonb_each_text`).
- **Perché:** stesso risultato per il testo, e le chiavi delle lingue («it», «en») non entrano nel
  testo cercato: il test lo controlla.
- **Misura** (prevista dal piano), `EXPLAIN ANALYZE` in sola lettura il 18/12/2026, per query: forestas
  produzione (5.620 media) 26-28 ms con una o tre parole; anche camminiditalia produzione (4.705)
  8-12 ms e osm2cai2 UAT (14.912) 45-51 ms. Sono i tempi del codice finale: quelli del rischio «Ricerca
  più lenta» dell'overview (forestas fino a 20-25 ms, osm2cai 44 ms) erano la misura fatta prima
  dell'espressione sulla didascalia; il caso peggiore resta sotto i 90 ms dell'overview. Le didascalie sono tutte testo o assenti in ogni shard
  raggiungibile (forestas 5.274 testo e 346 assenti; maphub, camminiditalia e osm2cai2 tutte
  assenti).

### Task 4 — `applySearch()` con il `Builder` di Nova
- **Fatto:** la firma usa `Illuminate\Contracts\Database\Eloquent\Builder`, come
  `Laravel\Nova\Resource::applySearch()`; con il `Builder` di Eloquent la classe non si carica
  (errore fatale di firma incompatibile), e il test l'ha preso al primo giro.

### Task 5 — Verifica dell'Editor
- **Fatto:** con Playwright nello shard locale, come l'Editor proprietario dell'app (password
  temporanea, poi rimesso l'hash originale): matita sulla foto, autore scritto, «Update EC Poi» /
  «Update EC Track» con risposta 200, autore nel database per il POI 1 e il sentiero 1. Crediti
  delle foto riportati ai valori di prima. Lo stesso Editor sul Layer (sola lettura, da tinker):
  `update` permesso, risorsa nel menu, campo immagini con i tre campi.
- **Layer nel browser**, stessa prova: matita sulla foto dei layer 1, 50 (Supramontes) e 12 (Coros),
  didascalia, autore e crediti scritti, «Update Layer» con risposta 200; il `config.json` locale
  rigenerato da Horizon una trentina di secondi dopo porta i valori in `MAP.layers[].media[].custom_properties`
  (osservatore del Task 2), e il sito WordPress locale collegato allo shard locale li mostra (note di
  `wp-package` e `wp-forestas`). I crediti di prova restano nel database locale per la verifica del dev.
- **Da sapere:** salvando la risorsa la libreria risalva tutte le foto del campo, e un campo vuoto
  passa da `""` a `null`: succede a ogni salvataggio da Nova, non è di questo lavoro.

### Task 6 — CHANGELOG
- **Piano:** voce in `CHANGELOG.md`.
- **Fatto:** nessuna modifica: il file lo scrive release-please dai commit
  (`release-please-config.json`), e la voce nascerà dal messaggio del commit `feat(oc:9190)`.

## Bug trovati

Nessuno.

## Decisioni

### 2026-12-18 — Tutto in oc:9190
- **Decide:** dev
- **Perché:** campi in Nova, ricerca e sito sono le richieste tecniche dello stesso messaggio del
  cliente; foto mancanti, piccole o ripetute sono dati e vanno nella risposta al cliente.

### 2026-12-18 — Ricerca per parole, senza maiuscole, anche nella didascalia
- **Decide:** dev
- **Perché:** la redazione cerca le foto come le vede; i nomi importati hanno `_20` al posto degli
  spazi, e cercare ogni parola li trova senza toccare i dati.
- **Scartato:** solo senza maiuscole su nome e nome del file: «nuraghe muschiu» non troverebbe
  ancora `Nuraghe_20Muschiu`.

### 2026-12-18 — Anche la pagina «Media» di Nova
- **Decide:** dev
- **Perché:** la «library» del cliente può essere «scegli un file esistente» o la pagina «Media»,
  dove oggi didascalia, autore e crediti non si possono scrivere; la ricerca e i campi sono gli
  stessi, e si coprono tutte e due le letture.

### 2026-12-18 — Jolly `%` e `_` e ricerca per id come oggi
- **Decide:** dev, dopo il challenge
- **Perché:** con i jolly e l'id la nuova ricerca trova sempre tutto quello che trova la ricerca di
  oggi, negli altri shard come su forestas.
- **Scartato:** `%` e `_` come caratteri normali: «nur%chiu» non troverebbe più `Nuraghe_20Muschiu`.

### 2026-12-18 — Un branch per oc:9190, oc:9195 e il timer di oc:9135
- **Decide:** dev
- **Perché:** ticket urgenti del cliente, rilasciati insieme; un commit per ticket.

## Informazioni per altri ticket

### oc:9183 — «Add Existing Media» che non trova «Miali»
- **La prima richiesta è risolta da [R3](overview.md#r3).** In produzione (sola lettura, 18/12/2026)
  la ricerca della libreria fa un `LIKE` su nome e nome del file: «Miali» trova 9 foto, «miali» 0,
  «Santu Miali» 0, perché nei nomi gli spazi sono `_20`. Con `Media::search()`, in locale:
  «Miali» e «miali» 10 (la decima dalla didascalia), «santu miali» 3, «S. Miali» 7.
- **La seconda, almeno un'immagine obbligatoria sulla traccia, non si fa**: decisione del dev del
  18/12/2026.

## Follow-up

- `tests/Feature/Nova/PackageResourceSaveTest.php`, «salva il tipo percorso anche sulla scheda di un
  POI», fallisce dallo shard forestas anche senza le modifiche di questo lavoro: chiama
  `osmfeatures.maphub.it` senza un `Http::fake()` (`StrayRequestException`). Fuori da oc:9190.
