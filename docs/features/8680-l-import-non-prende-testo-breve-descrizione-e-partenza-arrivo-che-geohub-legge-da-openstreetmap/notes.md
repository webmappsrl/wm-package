> Ticket: oc:8680
> Overview approvata il 2026-12-16 · impronta `9f39728c6e0ba28005a6a43bdc45d81dcdec07bb`

# Notes — L'import non prende testo breve, descrizione e partenza/arrivo che Geohub legge da OpenStreetMap

## Modifiche ai requisiti

Nessuna.

## Divergenze dal piano, task per task

### Task 3 — Test, scritti prima dell'implementazione
- Il test usa `Tests\TestCase` dello shard, come gli altri test dell'import con
  `SharesGeohubConnectionWithLocal`: per la regola di `.claude/rules/test.md` è stato aggiunto agli
  `<exclude>` di `phpunit.xml.dist`, che il piano non prevedeva. Conseguenza: il test non gira nella
  CI del package né in quella di maphub, che lancia solo i propri `tests/`; si lancia a mano dallo
  shard. È lo stesso stato degli altri test esclusi.
- Dopo la review formale (2026-12-16) è stato aggiunto un tredicesimo test,
  `test_fetch_data_applies_the_fallback_to_a_geohub_track`: i 12 del piano chiamano
  `applyOutSourceFallback()` direttamente, e nessun test passava da `fetchData()` (grep su
  `wm-package/tests`: le sole chiamate a `fetchData` sono mock in `ImportUgcTrackJobTest` e
  `ImportUgcMediaJobTest`). Prova che il test copre il collegamento: tolta la chiamata in
  `fetchData()`, il test fallisce (1 failed); ripristinata, passa.

### Task 5 — Controlli
PHPStan è stato lanciato da maphub sul solo `GeohubImportService.php`, non su tutto il package
(`composer analyse`): il package non ha `vendor/` in locale, e il file è l'unico con codice di
produzione toccato. Gli esiti sono in «Decisioni».

### Task 6 — Prova a mano in locale (la fa la dev)
La prova l'ha lanciata l'agente, su richiesta esplicita della dev («lanciali tu»), non la dev.
L'esito è in «Decisioni».

## Bug trovati

Nessuno.

## Decisioni

### 2026-12-16 — Solo i 4 campi del ticket
- **Decide:** dev
- **Perché:** il ticket nomina `excerpt`, `description`, `from`, `to`.
- **Scartato:** l'elenco completo di Geohub (18 campi sulle tracce): resta fuori scope, eventuale
  ticket a parte.

### 2026-12-16 — Reimport unico dopo oc:8678, oc:8679 e oc:8680
- **Decide:** dev
- **Perché:** ogni reimport sostituisce `properties` e cancella le correzioni manuali; un passaggio
  solo è meno rischioso.
- **Scartato:** un reimport per ticket.

### 2026-12-16 — Branch di wm-package da `origin/develop`
- **Decide:** dev
- **Perché:** oc:8678 (PR #373) tocca zone diverse di `GeohubImportService`; i due ticket si
  mergiano in qualunque ordine.
- **Scartato:** branch sopra oc:8678, che porterebbe nella PR commit non suoi.

### 2026-12-16 — Notebook delle call non disponibile
L'agente delle trascrizioni non ha trovato la cartella delle call sotto Google Meet: il dialogo si è
fatto senza le call.

### 2026-12-16 — `strip_tags` solo sull'excerpt preso dai `tags`
- **Decide:** agente, nel perimetro di [R2](overview.md#r2)
- **Perché:** Geohub (`EcTrack::getJson()`, righe 303-307) toglie l'HTML dall'excerpt di **ogni**
  traccia, anche quando l'excerpt è salvato su Geohub e non viene dai `tags`. [R2](overview.md#r2)
  lo chiede solo per l'excerpt preso dai `tags`, e l'implementazione fa solo quello: un excerpt
  salvato con HTML arriva su Maphub com'è, come già prima di questo ticket.
- **Scartato:** togliere l'HTML da ogni excerpt di traccia, che cambierebbe anche excerpt non
  toccati dal ticket.

### 2026-12-16 — Test dell'import con il `TestCase` del package non lanciabili in locale
`vendor/bin/pest wm-package/tests/Feature/Import/` dal container `php-maphub`: 32 test falliscono con
`Target class [config] does not exist`. Sono i file Pest che usano `Wm\WmPackage\Tests\TestCase`,
che girano solo dentro il package, dove manca `vendor/`. Non toccano il codice di questo lavoro; li
esegue la CI di wm-package sulla PR. I 12 test nuovi e gli altri 5 file con `Tests\TestCase` passano.

### 2026-12-16 — PHPStan
`vendor/bin/phpstan analyse wm-package/src/Services/Import/GeohubImportService.php` da maphub: 32
rilievi, tutti su righe fuori dal codice aggiunto (`applyOutSourceFallback()`, `isReallyEmpty()`,
`getModelKeyForTable()` e la chiamata in `fetchData()`, righe 207-270 e 274-309). Debito
preesistente del file.

**Bypass del blocco PHPStan** — 2026-12-16T17:23 (Europe/Rome), confermato dalla dev, che se ne
assume la responsabilità. Motivazione: «32 rilievi PHPStan su `GeohubImportService.php`, tutti su
righe preesistenti fuori dal codice aggiunto da oc:8680; nessun rilievo nuovo.»

### 2026-12-16 — Prova a mano in locale (Task 6)
Lanciata dall'agente su richiesta della dev, con `postgres_geohub` avviato per l'occasione e Horizon
riavviato, sulla copia locale del database Geohub:
- traccia Geohub 31722 (locale 97), su Geohub `from`/`to` null ed `excerpt` `{"it":""}`: dopo
  `wm:import-from-geohub ec_track 31722 --skip-dependencies` `from` = «San Lorenzo a Vaccoli»,
  `to` = «Lucca», `excerpt` in it/en/fr senza tag HTML ([R2](overview.md#r2));
- POI Geohub 2499 Villa d'Orri (locale 289), su Geohub `description` `{"it":""}`: `description` in
  it/en/fr presa dai `tags` ([R1](overview.md#r1)); `excerpt` resta vuoto perché anche nei `tags`
  è `{"it":"","en":"","fr":""}`, come su Geohub;
- POI Geohub 2373 Sant'Andrea di Levanto (locale 434): `excerpt` in it/en/fr preso dai `tags`, con
  l'HTML (`<p>…</p>`) come su Geohub ([R1](overview.md#r1)).

### 2026-12-16 — Primo commit fatto dall'agente
- **Decide:** dev
- **Perché:** la dev aveva già rivisto e approvato il diff («va bene così») e ha chiesto
  esplicitamente all'agente di lanciare il commit.
- **Scartato:** il commit lanciato dalla dev, come vuole il workflow.

## Follow-up

- Geohub toglie l'HTML da ogni excerpt di traccia, non solo da quelli presi dai `tags`: se il
  collaudo di confronto trova excerpt salvati con HTML, è un ticket a parte.

- Gli altri 14 campi che Geohub ricava dai dati collegati sulle tracce.
- Reimport di Itinera Romanica PLUS su Maphub dev e rigenerazione dell'indice di ricerca, dopo i
  tre ticket.

## Review del 2026-12-17 (dopo la chiusura)

Correzioni fatte sulla PR dopo la seconda review, su richiesta del dev. Requisiti
[R1](overview.md#r1)–[R4](overview.md#r4) invariati.

- **Limite di 255 byte sull'excerpt delle tracce tolto** (`src/Observers/EcTrackObserver.php`, file
  non previsto nei «Moduli toccati»). `substr()` tagliava a byte: con gli excerpt presi dai `tags`,
  più lunghi, un taglio dentro una lettera accentata lanciava `JsonEncodingException`. Salvando da
  Nova i dati arrivavano nel database, ma l'utente vedeva un errore e `UpdateEcTrackAwsJob` non
  partiva; fuori da una transazione il testo si salvava troncato. Il limite non serviva: `excerpt`
  sta in `properties`, che è jsonb. Vale per tutti gli shard che usano l'observer. Test:
  `tests/Unit/Observers/EcTrackObserverExcerptTest.php`, nella suite `package` (gira in CI).
- **`GeohubImportService`**: la regola del vuoto usa l'helper `isReallyEmpty()` di `src/helpers.php`
  invece di una copia; `getModelKeyForTable()` è l'unica ricerca del mapping per tabella e lancia
  l'eccezione che prima lanciava `getModelInstance()`.
- **Test**: aggiunto `test_fetch_data_applies_the_fallback_to_a_geohub_poi` (14 test in tutto), che
  fallisce se si toglie `out_source_fallback` da `ec_poi`. Il file è ora anche nella suite `shard` di
  `phpunit.xml.dist`.
- **Correzione a queste note** (Task 3): non è vero che nessun test passava da `fetchData()`.
  `ImportUgcPoiJobTest` e `ImportUgcTrackJobTest` usano il service vero; è vero solo che nessuno ci
  passava per `ec_tracks` ed `ec_pois`.
- **Da aggiungere ai «Rischi» dell'overview**: dopo il reimport non basta rigenerare l'indice di
  ricerca, va lanciata anche l'Action «Update Tracks on AWS», perché l'import non riscrive il JSON
  delle tracce già pubblicato.
- **Merge di `develop`** nel branch (oc:8678): unico conflitto in `phpunit.xml.dist`, tenute le righe
  di entrambi i ticket.
- **Prova a mano in locale**, agente su richiesta del dev, 2026-12-17: database di maphub riportato
  al dump di produzione del 16/12, poi `wm:import-from-geohub app 28` con tutte le dipendenze, dalla
  copia locale di Geohub (dati al 17/08/2026). Confronto di `excerpt`, `description`, `from` e `to`
  su 57 tracce e 209 POI: nessuna differenza da Geohub. Dai `tags` arrivano 73 excerpt di POI, 18 di
  tracce, 3 descrizioni di POI, partenza e arrivo di 3 tracce, i numeri del ticket
  ([R1](overview.md#r1), [R2](overview.md#r2)). Le tracce Geohub 31712 e 31719, che prima davano
  errore, si salvano in transazione con l'excerpt intero. Dopo pubblicazione e reindicizzazione i
  testi si vedono nella webapp e la ricerca trova partenza e arrivo.
- **Follow-up, fuori da questo ticket**: per lo stesso `$afterCommit`, salvando una traccia da Nova
  `properties.name` e `properties.searchable` non si aggiornano nel database. Difetto preesistente,
  verificato con un test temporaneo: fuori da una transazione si salvano, dentro no.
