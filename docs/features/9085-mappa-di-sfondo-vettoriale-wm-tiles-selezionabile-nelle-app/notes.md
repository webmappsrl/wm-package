> Ticket: oc:9085
> Overview approvata il 2026-12-01 · impronta `441c63277946a1b96b9e1b5e50901b88c5e0cfbf`

# Notes — Mappa di sfondo vettoriale (wm-tiles) selezionabile nelle app — backend

## Modifiche ai requisiti

### 2026-12-02 — La mappa si chiama «Vector tile»

- **Requisito:** [R2](overview.md#r2)
- **Effetto:** modificato
- **Decide:** dev, su indicazione di Giuseppe Bonfanti nello scrum del 2026-12-02 (nome provvisorio; quello definitivo è ancora da decidere). Dettaglio in «Decisioni».
- **Testo nuovo:**
  > Esiste una mappa «Vector tile» (label `it` e `en` «Vector tile»), di tipo vettoriale, con `server_xyz` uguale a `https://tiles.maphub.it/style-openlayers.json`. Arriva anche agli shard che hanno già migrato la tabella `tiles`, e non viene associata a nessuna App.

## Divergenze dal piano, task per task

### Task 3: `config.json` retrocompatibile

La verifica a mano non è passata dall'associazione della mappa all'app di test in Nova, ma da uno
script `tinker` dentro una transazione chiusa con rollback: associa `webmapp_vector` come prima
mappa all'App 1 di `maphub`, legge la sezione `MAP` e lo story share, poi annulla tutto. Così il
database di sviluppo non porta associazioni che il dev non ha deciso (2026-12-01).
Esito: `url` e `MAP.tiles` della vettoriale = `https://api.webmapp.it/tiles/{z}/{x}/{y}.png`,
`source_type: vector`, `style_url` = style; le raster identiche a prima a parte `source_type: raster`.

- **Scartato:** associare la mappa da Nova e toglierla dopo — lascia una traccia nei `config.json`
  generati e nella pivot se la pulizia non avviene.

### Task 4: story share senza vettoriali

Verificato con lo stesso script del Task 3, non generando uno story share: con la vettoriale prima
mappa e con la vettoriale come unica mappa, `resolveTileUrlTemplate` restituisce il template Webmapp.

### Task 5: chiusura lato package

PHPStan segnalava `Access to an undefined property Tile::$source_type` sul nuovo `isVector()`: al
model `Tile` è stato aggiunto un docblock `@property` per le colonne (non previsto dal piano).

## Bug trovati

- **2026-12-01 — un cambio di mappe in Nova non arrivava al `config.json` (preesistente).** Trovato
  dal dev provando in locale: selezionata solo «Webmapp vettoriale» sull'App 1, il DB aveva la nuova
  pivot ma il `config.json` su MinIO, scritto nello stesso istante del salvataggio, aveva ancora le
  mappe vecchie. `AppObserver::saved` rigenera il config prima del listener `saved` che il campo
  «Tiles» di `src/Nova/App.php` registra per fare il `sync()` della pivot. Ora quel listener, dopo il
  `sync()`, riscrive il config con `AppConfigService::writeAppConfigOnAws()`. Il config dell'App 1
  locale è stato rigenerato a mano dopo la correzione.
  - **Scartato:** spostare il `sync()` prima del salvataggio — il campo non ha un punto in cui l'App
    esiste già con l'id e prima che l'observer scatti, per un'App nuova.

- **2026-12-01 — la validazione rifiutava i template TMS.** La review del branch ha notato che
  la regola sulle raster chiedeva `{y}` alla lettera e rifiutava `{-y}` (schema TMS), che OpenLayers
  accetta: una `Tile` così, per esempio importata da Geohub senza validazione, non si poteva più
  salvare in Nova nemmeno per cambiarne l'etichetta. Ora `{-y}` vale come `{y}`, ed è contato anche
  fra i segnaposto che una vettoriale non deve avere. Verificato con sei casi in `tinker`.

## Decisioni

- **2026-12-01 — migration nuova invece della riga nello stub esistente.** Gli shard hanno già
  lanciato `zz_2026_04_23_120000_create_tiles_table`; la colonna e la riga arrivano con
  `zz_2026_12_01_000001_add_source_type_to_tiles_table`, idempotente (`hasColumn`,
  `updateOrInsert`; un secondo `migrate` risponde «Nothing to migrate»).
  - **Scartato:** aggiungere la riga allo stub di creazione — non arriverebbe a nessuno shard.
- **2026-12-01 — `source_type` anche sulle raster.** Ogni bottone di `MAP.controls.tiles` porta
  `source_type`, così il frontend nuovo non deve dedurre il tipo dall'assenza della chiave.
- **2026-12-01 — prova in `maphub`.** `publish-missing-migrations` ha pubblicato in `maphub`
  `database/migrations/2026_12_01_143649_zz_2026_12_01_000001_add_source_type_to_tiles_table.php`
  (non tracciato, servirà al bump dello shard), e `migrate` ha lanciato anche le tre migration delle
  tassonomie già committate in `maphub` `main` e non ancora applicate al database locale.
- **2026-12-01 — PHPStan.** Il run completo del package nel container di `maphub` non parte
  (Larastan non avvia Laravel: manca `vendor/orchestra/testbench-core/laravel/bootstrap/cache/services.php`).
  Lanciato sui quattro file PHP toccati: nessun errore sulle righe cambiate; restano 13 errori
  preesistenti in `AppConfigService.php`, su righe non toccate.

### 2026-12-02 — La mappa si chiama «Vector tile»

Nello scrum del 2 dicembre Giuseppe ha chiesto di non chiamarla «Webmapp vettoriale» e ha proposto
«Vector tile», rimandando il nome definitivo. La label (`it` e `en`) della riga `webmapp_vector`
nella migration è ora «Vector tile». La migration non è ancora in `develop`: chi l'ha già lanciata
in locale ha la label vecchia, da cambiare in Nova o rilanciando la migration.

## Follow-up

Dalla review del branch, rilievi minori lasciati al dev:

- La migration riporta ai default una riga `webmapp_vector` già esistente (`updateOrInsert`), e
  scrivendo con `DB::table` non fa partire `TileObserver`. Conta solo se qualcuno l'ha creata a mano
  prima di lanciare la migration.
- `server_xyz` resta `string(255)`: uno style con un `?set=` lungo potrebbe non starci.
- Su uno shard aggiornato senza lanciare la migration, story share e Resource `Tile` vanno in errore
  SQL sulla colonna mancante: nel bump dello shard `migrate` va lanciato prima del deploy.

- `TileObserver` ascolta solo `saved`: cancellare una `Tile` la toglie dalle App (FK
  `cascadeOnDelete` su `app_tile`) senza rigenerare i loro `config.json`. Difetto preesistente,
  emerso nella challenge.
- Il controllo degli identificatori del plugin `wm-skills` ha segnalato «mappe» nel docblock di
  `MapRenderService::resolveTileUrlTemplate`: è un commento, quindi un falso positivo del controllo.
