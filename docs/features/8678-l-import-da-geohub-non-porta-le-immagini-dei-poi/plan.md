> Ticket: oc:8678
> Stato: seguito, con 2 divergenze annotate in notes.md

# Piano — L'import da Geohub non porta le immagini dei POI

Requisiti in [overview.md](overview.md). Il codice va in **wm-package**; in **maphub** c'è solo il
bump del submodule, dopo il merge in wm-package. Nessun commit durante l'esecuzione: i messaggi
di commit qui sotto sono istruzioni per la chiusura, il primo commit lo fa il dev.

## Task 1 — Branch

- wm-package: `git fetch` e `git checkout -b feature/oc-8678-l-import-da-geohub-non-porta-le-immagini-dei-poi origin/develop`.
  Oggi il submodule è in detached HEAD su `2b81228d`, 2 commit behind `origin/develop`; i due
  commit mancanti non toccano l'import. La cartella `docs/features/8678-…` è non tracciata e
  passa al branch nuovo così com'è.
- maphub: lo stesso nome di branch si crea solo al Task 7, per il bump.

## Task 2 — Le tabelle Geohub dei POI nell'impianto dei test

File: `wm-package/tests/Concerns/SimulatesGeohubMediaSchema.php`.

Stesso schema già usato per le tracce, dentro `simulateGeohubMediaSchema()`:

- se manca, aggiunge la colonna `feature_image` (`unsignedBigInteger`, nullable) a `ec_pois`;
- se manca, crea `ec_media_ec_poi` con `id`, `ec_media_id`, `ec_poi_id`.

Aggiornare il docblock del trait: simula anche la parte dei POI. Tutto avviene dentro la
transazione del test, quindi `DatabaseTransactions` lo annulla.

## Task 3 — Test della selezione (prima del codice, devono fallire)

File nuovo: `wm-package/tests/Feature/Import/GeohubImportServiceEcMediaIdsForAppTest.php`.

Impianto copiato da `GeohubImportServiceUsedTaxonomyGeohubIdsForAppTest`: `Tests\TestCase`,
`DatabaseTransactions`, `DisablesForeignKeyConstraints`, `SharesGeohubConnectionWithLocal`,
`SimulatesGeohubMediaSchema`. La selezione si chiama dall'ingresso pubblico, come fa
`ImportAppJob`:

```php
$this->service->getGeohubIdsToImport('ec_media', null, ['app_id' => $app->id, 'app_user_id' => $appUser->id]);
```

`getEcMediaIdsForApp()` cerca l'app in `apps` per `user_id`: ogni test crea
`App::factory()->createQuietly(['user_id' => $appUser->id])`. I media sono righe di `ec_media`
inserite con `DB::table()`; la copertina di un POI si scrive con
`DB::table('ec_pois')->where('id', $poi->id)->update(['feature_image' => $mediaId])`, perché la
colonna esiste solo nello schema simulato. Le tracce si creano con `'osmid' => null`.

Test:

- `test_cover_and_gallery_of_the_app_pois_are_selected` — un POI dell'utente dell'app con
  copertina e due immagini in galleria, più una traccia dell'utente con copertina: risultano i
  tre media del POI e quello della traccia. Realizza [R1](overview.md#r1).
- `test_poi_media_are_selected_when_no_track_has_a_cover` — nessuna traccia con copertina, un
  POI con copertina e galleria: risultano i media del POI. Realizza [R2](overview.md#r2).
- `test_media_of_pois_of_other_users_are_not_selected` — POI di un altro utente con copertina e
  galleria: i suoi media non risultano. Realizza [R1](overview.md#r1).
- `test_track_media_are_still_selected` — copertina e galleria (`ec_media_ec_track`) di una
  traccia dell'utente, copertina di una traccia in un layer dell'app: risultano tutti, come
  prima. Realizza [R3](overview.md#r3).
- `test_a_media_used_by_a_track_and_a_poi_is_selected_once` — lo stesso media è copertina di
  una traccia e di un POI: compare una volta sola.

Il test usa `Tests\TestCase`, quindi in `wm-package/phpunit.xml.dist` va aggiunto, in ordine
alfabetico, sia agli `<exclude>` della testsuite `package` sia ai `<file>` della testsuite `shard`.

Lancio, dal container di maphub:

```bash
docker exec php-maphub vendor/bin/pest wm-package/tests/Feature/Import/GeohubImportServiceEcMediaIdsForAppTest.php
```

Esito atteso prima del Task 4: falliscono i test su [R1](overview.md#r1) e [R2](overview.md#r2), passano gli altri.

## Task 4 — La selezione prende anche i media dei POI

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-4--la-selezione-prende-anche-i-media-dei-poi)

File: `wm-package/src/Services/Import/GeohubImportService.php`, metodo `getEcMediaIdsForApp()`.

- Togliere il ritorno anticipato `if (empty($allAppTracks)) { … return []; }`: con nessuna
  traccia con copertina le query delle tracce restituiscono già liste vuote
  (`whereIn` su lista vuota), quindi i media delle tracce non cambiano ([R3](overview.md#r3)),
  ma i POI vengono considerati ([R2](overview.md#r2)). Resta il log informativo.
- Aggiungere i media dei POI dell'utente dell'app ([R1](overview.md#r1)), con lo stesso criterio
  con cui `ImportAppJob` sceglie i POI (`user_id`):

  ```php
  $appPoiIds = $this->dbConnection->table('ec_pois')
      ->where('user_id', $appUserId)
      ->pluck('id')
      ->toArray();

  $poiFeatureImages = $this->dbConnection->table('ec_pois')
      ->whereIn('id', $appPoiIds)
      ->whereNotNull('feature_image')
      ->pluck('feature_image')
      ->toArray();

  $poiGalleryMedia = $this->dbConnection->table('ec_media_ec_poi')
      ->whereIn('ec_poi_id', $appPoiIds)
      ->pluck('ec_media_id')
      ->toArray();
  ```

- Unire tutto con `array_values(array_unique(array_merge(…)))` e aggiornare il log finale
  («associated with app tracks and pois»), il docblock del metodo e il commento in
  `getGeohubIdsToImport()` che oggi dice «solo i media associati ai track dell'app».

Rilanciare il test del Task 3: tutti verdi. Rilanciare anche
`wm-package/tests/Feature/GeohubImportServiceUsedTaxonomyGeohubIdsForAppTest.php`, che usa la
stessa selezione e lo stesso trait.

Formattazione solo sui file toccati, mai `composer format` senza scope:

```bash
docker exec php-maphub vendor/bin/pint wm-package/src/Services/Import/GeohubImportService.php wm-package/tests/Concerns/SimulatesGeohubMediaSchema.php wm-package/tests/Feature/Import/GeohubImportServiceEcMediaIdsForAppTest.php
```

Commit, alla chiusura: `fix(oc:8678): l'import da Geohub porta anche copertina e galleria dei POI`.

## Task 5 — Prova in locale (fa il dev)

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-5--prova-in-locale-fa-il-dev)

Realizza la verifica a mano di [R1](overview.md#r1) e [R4](overview.md#r4) sul database Geohub
locale (copia del 2025-08-26, quindi i numeri non sono quelli del collaudo).

1. Avviare `postgres_geohub` e controllare che risponda su `localhost:5432`.
2. Riavviare Horizon (`horizon-maphub`): un worker già avviato gira con la classe vecchia.
3. Se l'app 28 non è ancora importata in locale, importarla per intero
   (`php artisan wm:import-from-geohub app 28`), poi aspettare la fine dei batch. Se c'è già,
   saltare al punto 4.
4. Lanciare `php artisan wm:import-from-geohub app 28 --dependencies=ec_media` e aspettare la
   fine del batch.
5. Controllare sul database locale di maphub che il POI con `properties->geohub_id = 2366` abbia
   una copertina (`order_column = 0`) e 21 immagini nella collection `default`, e il POI 2365 una
   copertina e un'immagine.
6. Rilanciare il comando del punto 4 e ricontare: nessun media in più sugli stessi POI.

L'esito va in `notes.md`, con data, così [R4](overview.md#r4) può avere la sua riga `Verifica` a mano.

## Task 6 — Note per il revisore

Alla chiusura, nelle note dev del ticket (`prepend`), il comando del nuovo import su maphub dev
dopo il bump e il deploy, `php artisan wm:import-from-geohub app 28 --dependencies=ec_media`, e
cosa verificare ([R5](overview.md#r5)): copertina uguale a Geohub e tutte le immagini della
galleria, ordine escluso.

## Task 7 — Bump in maphub (dopo il merge in wm-package)

Dopo il merge della PR di wm-package in `develop`:

- maphub: `git checkout -b feature/oc-8678-l-import-da-geohub-non-porta-le-immagini-dei-poi`,
  submodule su `origin/develop` di wm-package;
- `php artisan wm-package:publish-missing-migrations --dry-run`: il lavoro non porta migration,
  ma il bump può portare quelle dei commit intermedi;
- commit del solo puntatore: `chore(oc:8678): bump wm-package con i media dei POI nell'import da Geohub`;
- PR verso `develop` di maphub.
