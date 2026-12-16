> Ticket: oc:8680
> Stato: seguito, con 3 divergenze annotate in notes.md

# Piano — L'import non prende testo breve, descrizione e partenza/arrivo che Geohub legge da OpenStreetMap

Requisiti in [overview.md](overview.md). Tutto il codice è in **wm-package**; in maphub solo il bump
del submodule, dopo il merge del package (regola «prima wm-package, poi maphub»).

**Commit:** nessun commit durante l'esecuzione. I messaggi qui sotto sono indicazioni per la
chiusura: il primo commit lo fa la dev, nella forma `fix(oc:8680): …`.

## Approccio

Il ripiego si fa in `GeohubImportService::fetchData()`, subito dopo `handleTranslatableAttributes()`
e prima di `transformData()`: lì il dato è ancora quello grezzo di Geohub, prima che
`DataTransformer::jsonToArray()` tolga le lingue vuote (rischio «controllo del vuoto sul dato
grezzo» dell'overview).

Il ripiego si accende **per entità, dalla config**, con una chiave nuova `out_source_fallback` nel
mapping di `ec_poi` ed `ec_track`. `fetchData()` è usato anche da UGC, media e app: senza la chiave
non cambia niente.

Due forme del dato grezzo da gestire:

- sui POI `excerpt` e `description` sono già decodificati in array da
  `handleTranslatableAttributes()`, perché `EcPoi::$translatable` li contiene al primo livello;
- sulle tracce `excerpt` e `description` restano stringhe JSON (`EcTrack::$translatable` ha solo
  `properties->excerpt`), `from` e `to` sono stringhe semplici.

## Task 0 — Branch

In `wm-package`, da `origin/develop` (decisione della dev):

```bash
cd wm-package
git fetch origin
git checkout -b feature/oc-8680-l-import-non-prende-testo-breve-descrizione-e-partenza-arrivo origin/develop
```

La cartella `docs/features/8680-…/` non è tracciata e passa sul branch nuovo con il checkout.
In maphub il branch `feature/oc-8680-…` nasce solo alla chiusura, per il bump.

## Task 1 — Config: quali campi e su quali entità

Realizza [R1](overview.md#r1) e [R2](overview.md#r2) (elenco dei campi).

`wm-package/config/wm-geohub-import.php`, nel mapping di `ec_poi`:

```php
'out_source_fallback' => [
    'fields' => ['description', 'excerpt'],
    'strip_tags' => [],
],
```

e in quello di `ec_track`:

```php
'out_source_fallback' => [
    'fields' => ['description', 'excerpt', 'from', 'to'],
    'strip_tags' => ['excerpt'],
],
```

Con un commento in italiano che rimanda a Geohub `EcPoi::setOutSourceValue()` /
`EcTrack::setOutSourceValue()` e `EcTrack.php:305` per `strip_tags`.

## Task 2 — Schema simulato di `out_source_features` per i test

Nuovo trait `wm-package/tests/Concerns/SimulatesGeohubOutSourceSchema.php`, sul modello di
`SimulatesGeohubMediaSchema`: crea, se non esiste, la tabella `out_source_features` con `id` e
`tags` (`json`, nullable). La crea dentro la transazione del test, quindi `DatabaseTransactions` la
toglie alla fine. Docblock in italiano che spiega perché non è una migration.

Il trait espone un helper `insertOutSourceFeature(array|string $tags): int` che salva `tags`
**come stringa JSON**, come nel database vero, così il test scopre un `json_decode` mancante.

## Task 3 — Test, scritti prima dell'implementazione

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-3--test-scritti-prima-dellimplementazione)

Nuovo file `wm-package/tests/Feature/Import/GeohubImportOutSourceFallbackTest.php`, con
`DatabaseTransactions`, `SharesGeohubConnectionWithLocal` e il trait del Task 2. Ogni test chiama
il metodo pubblico `GeohubImportService::applyOutSourceFallback(array $data, string $modelKey)` con
una riga Geohub costruita a mano, nelle due forme del dato grezzo descritte sopra.

| Test | Requisito |
|---|---|
| `fills the poi excerpt and description from the out source tags when empty` | [R1](overview.md#r1) |
| `fills the track excerpt, description, from and to from the out source tags when empty` | [R2](overview.md#r2) |
| `strips html from the track excerpt taken from the tags` | [R2](overview.md#r2) |
| `keeps html in the poi excerpt taken from the tags` | [R1](overview.md#r1) |
| `treats a field whose first language is empty as empty` (`{"it":"","en":"Hello"}` → sostituito) | [R3](overview.md#r3) |
| `treats null, empty string and a null-only language as empty` (`null`, `""`, `{"es":null}`) | [R3](overview.md#r3) |
| `keeps a field that is not empty` | [R4](overview.md#r4) |
| `leaves the row unchanged without out_source_feature_id` | [R4](overview.md#r4) |
| `leaves the row unchanged when the out source feature does not exist` | [R4](overview.md#r4) |
| `leaves the field unchanged when the tags do not have it` | [R4](overview.md#r4) |
| `does nothing for an entity without out_source_fallback` (per esempio `ugc_poi`) | [R4](overview.md#r4) |

Più un test che passa dal transformer, per [R1](overview.md#r1) e [R2](overview.md#r2) fino in
fondo: riga di una traccia con `excerpt = '{"it":""}'` e `tags.excerpt = {"it":"<p>Testo</p>"}` →
dopo `applyOutSourceFallback()` e `transformProperties($data, 'ec_track')`,
`properties.excerpt` è `['it' => 'Testo']`.

Si lanciano e devono fallire (il metodo non esiste):

```bash
docker exec -it php-maphub bash -c "cd wm-package && vendor/bin/pest tests/Feature/Import/GeohubImportOutSourceFallbackTest.php"
```

Se il `TestCase` da dichiarare non è chiaro, vale [docs/knowledge/testare-il-package.md](../../knowledge/testare-il-package.md)
(regola `.claude/rules/test.md`).

## Task 4 — Implementazione in `GeohubImportService`

Realizza [R1](overview.md#r1)–[R4](overview.md#r4).

`wm-package/src/Services/Import/GeohubImportService.php`:

1. **`applyOutSourceFallback(array $data, string $modelKey): array`**, pubblico:
   - legge `$this->importMapping[$modelKey]['out_source_fallback']`; se manca, o se
     `$data['out_source_feature_id']` è vuoto, restituisce `$data` com'è;
   - legge da `$this->dbConnection` la riga di `out_source_features` con quell'id, solo la colonna
     `tags`; se non c'è restituisce `$data` com'è;
   - decodifica `tags` (stringa JSON → array; se non è un array valido, `$data` com'è);
   - per ogni campo di `fields`: se `isReallyEmpty($data[$field] ?? null)` e `tags` ha quel campo,
     `$data[$field] = $tags[$field]`;
   - per ogni campo di `strip_tags` sostituito al passo prima: `strip_tags()` su ogni lingua, se è
     un array, o sul valore, se è una stringa.
2. **`isReallyEmpty(mixed $value): bool`**, privato, uguale a Geohub: se `$value` è una stringa
   JSON la decodifica prima; poi vuoto se null, `empty()`, array vuoto, oppure array il cui primo
   elemento è vuoto. Docblock con il rimando a Geohub `EcTrack::isReallyEmpty()`.
3. In **`fetchData()`**, dopo il controllo `if (! $element)`, la chiamata
   `$data = $this->applyOutSourceFallback($data, $this->getModelKeyForTable($tableName));`.
   Se un metodo che dalla tabella dà la chiave del mapping non esiste, si scrive privato, accanto a
   `getModelInstance()`, con la stessa ricerca `firstWhere('geohub_table', $tableName)`.

Un valore sostituito va nella forma che il resto della pipeline si aspetta: per i POI un array
(come dopo `handleTranslatableAttributes()`), per le tracce va bene l'array, perché
`DataTransformer::jsonToArray()` accetta sia array sia stringhe.

I test del Task 3 devono passare.

## Task 5 — Controlli

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-5--controlli)

```bash
docker exec -it php-maphub bash -c "cd wm-package && vendor/bin/pest tests/Feature/Import/"
docker exec -it php-maphub bash -c "cd wm-package && vendor/bin/phpstan analyse"
docker exec -it php-maphub bash -c "cd wm-package && vendor/bin/pint src/Services/Import/GeohubImportService.php config/wm-geohub-import.php tests/Concerns/SimulatesGeohubOutSourceSchema.php tests/Feature/Import/GeohubImportOutSourceFallbackTest.php"
```

Pint solo sui file del lavoro: `composer format` riformatta tutto il repo.

## Task 6 — Prova a mano in locale (la fa la dev)

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-6--prova-a-mano-in-locale-la-fa-la-dev)

Verifica di [R1](overview.md#r1) e [R2](overview.md#r2) su elementi veri. Serve che la connessione
`geohub` dello shard locale punti alla copia del database Geohub (come per la prova di oc:8678).
Horizon va riavviato prima, perché un worker già avviato usa il codice vecchio:

```bash
docker restart horizon-maphub
```

**Traccia 31722** (su Geohub «da San Lorenzo a Vaccoli a Lucca»):

```bash
docker exec -it php-maphub php artisan wm:import-from-geohub ec_track 31722 --skip-dependencies
docker exec -it php-maphub php artisan tinker --execute="\$t = Wm\WmPackage\Models\EcTrack::where('properties->geohub_id', 31722)->first(); dump(\$t->properties['from'] ?? null, \$t->properties['to'] ?? null, \$t->properties['excerpt'] ?? null);"
```

Atteso: `from` e `to` valorizzati, `excerpt` senza tag HTML.

**POI 2499** (Villa d'Orri, descrizione mancante):

```bash
docker exec -it php-maphub php artisan wm:import-from-geohub ec_poi 2499 --skip-dependencies
docker exec -it php-maphub php artisan tinker --execute="\$p = Wm\WmPackage\Models\EcPoi::where('properties->geohub_id', 2499)->first(); dump(\$p->properties['description'] ?? null, \$p->properties['excerpt'] ?? null);"
```

Atteso: `description` ed `excerpt` valorizzati con il testo dei `tags`.

Se il job è accodato invece che eseguito subito, si guarda l'esito in Horizon prima del `tinker`.
L'esito va in `notes.md` e diventa la riga `Verifica: a mano` di [R1](overview.md#r1) e
[R2](overview.md#r2).

## Task 7 — Chiusura

- PR di wm-package verso `develop`: `fix(oc:8680): l'import da Geohub prende testo breve,
  descrizione e partenza/arrivo dai dati collegati`.
- Dopo il merge: in maphub branch `feature/oc-8680-…`, bump di `wm-package` in un commit suo,
  `php artisan wm-package:publish-missing-migrations --dry-run` (atteso: nessuna migration), PR
  verso `develop`.
- Pagina di conoscenza: aggiornare
  [docs/knowledge/import-geohub-e-taxonomy.md](../../knowledge/import-geohub-e-taxonomy.md) con il
  ripiego su `out_source_features`.
- Note dev del ticket: il reimport unico dopo oc:8678, oc:8679 e oc:8680, e la rigenerazione
  dell'indice di ricerca dopo il reimport.
