> Ticket: oc:9085
> Stato: chiusa il 2026-12-02 · approvata il 2026-12-01

# Mappa di sfondo vettoriale (wm-tiles) selezionabile nelle app — backend

Questa è la parte di `wm-package`. Il frontend è descritto nelle overview con lo stesso slug in
`map-core`, `webmapp-app` e `wm-webapp`.

## Cosa cambia

Fra le mappe di sfondo che un'App può scegliere in Nova compare una quarta mappa, la vettoriale
prodotta da `wm-tiles`, accanto a Webmapp, Mute e Satellite. Nessuna App la riceve in automatico:
la si seleziona nel `Multiselect` «Tiles» della Resource `App`. Ogni mappa dichiara se è raster o
vettoriale, e il `config.json` porta quell'informazione al frontend in modo che le versioni
dell'app già installate, che non la conoscono, mostrino una mappa raster invece di una mappa vuota.
Lo story share, che disegna la mappa lato server, ignora le mappe vettoriali.

## Perché

La mappa vettoriale di `wm-tiles` (copre già tutta l'Italia) entra nella release 4 insieme allo stack
aggiornato di oc:9073. È una funzionalità che si vende, quindi la sceglie l'App e non si accende da
sola; per ora si accende solo sull'app di test di Maphub.

*Fonte:* scrum del 2026-12-01 ore 08:23 — Giuseppe Bonfanti: «nel Joab un nuovo una nuova mappa come
abbiamo il satellitare, il web map web vettoriale», «è una feature che si vende e quindi non deve
essere automatica», «Di base mettilo sull'app di test del Map».

## Punto di partenza

- Le mappe sono righe della tabella `tiles` (model `Tile`, Resource Nova `Tile`), collegate alle App
  dalla pivot `app_tile`. Le colonne sono `attribution`, `label`, `icon`, `server_xyz`, `link`: niente
  dice se una mappa è raster o vettoriale (`database/migrations/zz_2026_04_23_120000_create_tiles_table.php.stub`).
- Le tre mappe di default — `webmapp`, `mute`, `satellite` — nascono con `updateOrInsert` dentro lo
  stesso stub che crea la tabella. Gli shard l'hanno già pubblicato e lanciato (in `maphub`:
  `2026_05_28_072345_zz_2026_04_23_120000_create_tiles_table.php`), quindi una riga aggiunta lì non
  arriverebbe a nessuno.
- La Resource Nova `Tile` valida `server_xyz` solo con `required|max:255`, e l'help parla di un
  template `{z}/{x}/{y}`. `TileObserver` rilancia `UpdateAppConfigJob` sulle App collegate a ogni
  salvataggio.
- `AppConfigService` pubblica ogni mappa in `MAP.tiles` (`{attribution: server_xyz}`) e in
  `MAP.controls.tiles` (`name`, `label`, `icon`, `url`, `link`, `type: 'button'`). Le app già
  installate trasformano ogni `url` in un XYZ raster, e il loro download offline prende `MAP.tiles[0]`
  come template.
- `MapRenderService` (story share) prende la prima mappa dell'App e sostituisce `{z}/{x}/{y}` in
  `server_xyz`; il ripiego quando l'App non ne ha è `AppTiles::webmapp`.
- La stampa PDF usa già `wm-tiles` con lo stile fisso `webmapp` e non legge `server_xyz`.

## Requisiti

- <a id="r1"></a>**R1** — Ogni mappa della tabella `tiles` dichiara se è raster o vettoriale. Le mappe esistenti, e ogni mappa creata senza indicarlo, sono raster.
  - Verifica: a mano — Claude con il dev, 2026-12-01: in `maphub` locale `migrate` aggiunge `source_type` con default `raster`, le righe esistenti risultano raster; [Tile.php](../../../src/Models/Tile.php) › `$attributes` dà `raster` a una mappa creata senza tipo
- <a id="r2"></a>**R2** — Esiste una mappa «Vector tile» (label `it` e `en` «Vector tile»), di tipo vettoriale, con `server_xyz` uguale a `https://tiles.maphub.it/style-openlayers.json`. Arriva anche agli shard che hanno già migrato la tabella `tiles`, e non viene associata a nessuna App.
  - Verifica: a mano — Claude con il dev, 2026-12-01 e 2026-12-02: in `maphub` locale, su una tabella `tiles` già migrata, la migration pubblicata con `publish-missing-migrations` crea la riga `webmapp_vector` senza righe in `app_tile`, e un secondo `migrate` risponde «Nothing to migrate»; la label «Vector tile» è nello stub dal 2026-12-02 e nel database locale (aggiornata con `tinker`), e il `config.json` dell'App 1 mostra «Vector tile»
- <a id="r3"></a>**R3** — Nella Resource Nova `Tile` il tipo si vede e si sceglie, e l'help di `server_xyz` spiega che per una mappa vettoriale il valore è l'URL dello style JSON (eventuale `?set=` compreso). Il salvataggio rifiuta le combinazioni che darebbero una mappa vuota: una raster senza `{z}`, `{x}` e `{y}` nell'URL, una vettoriale che li contiene. Una variante per cliente si crea come riga nuova, senza toccare il codice.
  - Verifica: a mano — Claude con il dev, 2026-12-01: il dev ha scelto la mappa vettoriale per l'App 1 dalla Resource Nova in locale; la validazione di `server_xyz` provata con sei casi in `tinker` (raster con e senza segnaposto, `{-y}`, vettoriale con e senza segnaposto) — vedi «Bug trovati» in [notes.md](notes.md#bug-trovati)
- <a id="r4"></a>**R4** — Il `config.json` porta in `MAP.controls.tiles` il tipo di ogni mappa nella chiave `source_type` (`raster` o `vector`). Per una mappa vettoriale l'URL dello style va nella chiave `style_url`, mentre `url` e il valore in `MAP.tiles` contengono la raster di ripiego `AppTiles::webmapp`: un'app che non conosce le chiavi nuove mostra e scarica quella. Per le mappe raster le chiavi di oggi non cambiano.
  - Verifica: a mano — Claude, 2026-12-01: script `tinker` in transazione con rollback, vettoriale prima mappa dell'App 1 — `url` e `MAP.tiles` = raster Webmapp, `source_type: vector`, `style_url` = style, raster identiche a prima più `source_type: raster` (vedi Task 3 in [notes.md](notes.md#task-3-configjson-retrocompatibile))
- <a id="r5"></a>**R5** — Lo story share usa come sfondo la prima mappa **raster** dell'App; se l'App ha solo mappe vettoriali, usa il ripiego `AppTiles::webmapp`. Non fallisce più quando la prima mappa è vettoriale.
  - Verifica: a mano — Claude, 2026-12-01: stesso script, `resolveTileUrlTemplate` restituisce il template Webmapp con la vettoriale prima mappa e con la vettoriale unica mappa (vedi Task 4 in [notes.md](notes.md#task-4-story-share-senza-vettoriali))

## Rischi

- **App già installate.** Il `config.json` è uno solo per webapp, app nuove e app 3.x già sui
  telefoni, che trattano ogni `url` come un XYZ raster. Risolto da [R4](#r4): per loro una mappa
  vettoriale è la raster Webmapp, in vista e nel download offline.
- **Righe non arrivate agli shard.** Uno shard che non lancia la nuova migration non ha né la
  colonna né la riga, e la Resource `Tile` andrebbe in errore. Mitigazione: migration nuova e
  pubblicata con `wm-package:publish-missing-migrations`, segnalata nel bump dello shard come
  ogni migration del package.
- **`tiles.maphub.it` non raggiungibile.** Lo sfondo vettoriale dipende da quel server. Il
  frontend ripiega sulla raster di [R4](#r4) quando lo style non si carica (requisiti di `map-core`).

## Out of scope

- Disegnare lo story share con la mappa vettoriale (servizio di stampa di `wm-tiles`): oggi la si salta.
- Scegliere per App i gruppi di livelli di `wm-tiles` (`?set=`): la mappa vettoriale è una sola con
  tutti i gruppi; le varianti si fanno come righe nuove in `tiles`.
- Associare la mappa vettoriale all'app di test di Maphub: lo fa il dev a mano, non il codice.

## Moduli toccati

Tutti in `wm-package`:

- `database/migrations/zz_2026_12_01_000001_add_source_type_to_tiles_table.php.stub` — colonna del tipo e riga «Vector tile»
- `src/Models/Tile.php`
- `src/Nova/Tile.php`, `src/Nova/App.php` (riscrittura del `config.json` dopo il `sync()` delle mappe)
- `src/Services/Models/App/AppConfigService.php`
- `src/Services/Models/StoryShare/MapRenderService.php`
- `resources/lang/en.json`, `resources/lang/it.json`
