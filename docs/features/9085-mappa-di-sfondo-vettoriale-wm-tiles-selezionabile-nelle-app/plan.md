> Ticket: oc:9085
> Stato: seguito, con 3 divergenze annotate in notes.md · approvato il 2026-12-01

# Mappa di sfondo vettoriale — piano del backend (wm-package)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** la tabella `tiles` distingue raster e vettoriale, nasce la mappa «Webmapp vettoriale», il `config.json` la pubblica in forma retrocompatibile e lo story share la salta.

**Architecture:** una colonna `source_type` sulla tabella `tiles` con due valori costanti sul model; una migration nuova la aggiunge e inserisce la riga; `AppConfigService` traduce il tipo nelle chiavi `source_type`/`style_url` del `config.json`; `MapRenderService` filtra le raster.

**Tech Stack:** Laravel 12, Nova 5, PostgreSQL. Il package si prova dentro il Docker di `maphub`.

**Spec:** [overview.md](overview.md)

**Branch:** `feature/oc-9085-mappa-di-sfondo-vettoriale-wm-tiles-selezionabile-nelle-app`, creato da `origin/develop` di `wm-package` (il checkout attuale è un detached HEAD vecchio).

## Global Constraints

- Nessun commit durante l'esecuzione: i commit qui sotto sono testo, il primo commit lo fa il dev.
- Identificatori in inglese; commenti e documentazione in italiano.
- PHP minimo `>8.1`: niente `const` nei trait.
- Traduzioni del package in `resources/lang/*.json`.
- Nessun test automatico: il dev verifica a mano (decisione del 2026-12-01). Le verifiche sotto sono comandi da lanciare nel container di `maphub`.
- Dopo `composer format` controllare `git status` e scartare i file fuori dal lavoro.

## Review Focus

- Una `Tile` salvata senza `source_type` (righe vecchie, factory, seed): deve valere `raster`, mai `null`.
- `server_xyz` vettoriale con `?set=…`: deve arrivare intatto in `style_url`.
- App con **solo** la vettoriale: lo story share usa `AppTiles::webmapp`, `MAP.tiles` contiene la raster di ripiego.
- Shard con la migration già lanciata due volte (o la riga creata a mano): l'inserimento non deve duplicare né fallire.
- Una mappa raster: nel suo `config.json` le chiavi di oggi restano identiche, valori compresi; l'unica aggiunta è `source_type: 'raster'`.

---

### Task 1: colonna `source_type` e riga «Webmapp vettoriale»

Realizza [R1](overview.md#r1) e [R2](overview.md#r2).

**Files:**
- Create: `database/migrations/zz_2026_12_01_000001_add_source_type_to_tiles_table.php.stub`
- Modify: `src/Models/Tile.php`

**Interfaces:**
- Produces: `Tile::SOURCE_TYPE_RASTER = 'raster'`, `Tile::SOURCE_TYPE_VECTOR = 'vector'`, `Tile::isVector(): bool`; colonna `tiles.source_type` (string, not null, default `'raster'`).

- [ ] **Step 1: scrivi lo stub.** `up()`: `Schema::table('tiles', …)` aggiunge `source_type` string default `'raster'` se manca (`Schema::hasColumn`); poi `DB::table('tiles')->updateOrInsert(['attribution' => 'webmapp_vector'], [...])` con `label` `{"it":"Webmapp vettoriale","en":"Webmapp vector"}` (JSON_UNESCAPED_UNICODE), `icon` `tile-default`, `server_xyz` `https://tiles.maphub.it/style-openlayers.json`, `source_type` `vector`, `link` `https://webmapp.it/`, timestamp. Nessun inserimento in `app_tile`. `down()`: cancella la riga `webmapp_vector` e la colonna.
- [ ] **Step 2: model.** In `Tile` le due costanti, `source_type` in `$fillable`, `$attributes = ['source_type' => self::SOURCE_TYPE_RASTER]`, `isVector()`.
- [ ] **Step 3: verifica nello shard.** In `maphub` (container PHP): `php artisan wm-package:publish-missing-migrations --dry-run` mostra lo stub nuovo; senza `--dry-run`, poi `php artisan migrate`. Poi `php artisan tinker --execute="dump(\Wm\WmPackage\Models\Tile::pluck('source_type','attribution'))"` → `webmapp`, `mute`, `satellite` = `raster`, `webmapp_vector` = `vector`; `DB::table('app_tile')->whereIn('tile_id', Tile::where('attribution','webmapp_vector')->pluck('id'))->count()` = 0. Rilanciare `migrate` non cambia nulla.
- [ ] **Step 4: commit (testo).** `feat(oc:9085): tipo della mappa di sfondo e mappa Webmapp vettoriale`

### Task 2: Resource Nova `Tile`

Realizza [R3](overview.md#r3).

**Files:**
- Modify: `src/Nova/Tile.php`
- Modify: `resources/lang/it.json` (e le altre lingue del package che hanno le chiavi della Resource `Tile`)

**Interfaces:**
- Consumes: costanti di `Tile` (Task 1).

- [ ] **Step 1: campo tipo.** `Select::make(__('Source type'), 'source_type')` con opzioni `raster` → `__('Raster (XYZ)')`, `vector` → `__('Vector (style JSON)')`, default `raster`, `rules('required', 'in:raster,vector')`, visibile in index.
- [ ] **Step 2: validazione incrociata su `server_xyz`.** Oltre a `required|max:255`, una regola closure che legge `$request->input('source_type')`: se `raster` e l'URL non contiene tutti e tre `{z}`, `{x}`, `{y}` → errore `__('A raster tile needs {z}, {x} and {y} in the URL.')`; se `vector` e ne contiene almeno uno → errore `__('A vector tile needs the URL of a style JSON, not a tile template.')`. Help aggiornato: `__('Raster: URL template (e.g. https://example.com/{z}/{x}/{y}.png). Vector: URL of the style JSON (e.g. https://tiles.maphub.it/style-openlayers.json, ?set= included).')`.
- [ ] **Step 3: traduzioni.** Chiavi inglesi sopra, voci italiane in `it.json`; nelle altre lingue presenti nel package la voce in inglese se non c'è traduzione.
- [ ] **Step 4: verifica a mano.** In Nova su `maphub`: la riga «Webmapp vettoriale» mostra tipo Vector; creare una raster con `https://x/{z}/{x}.png` → errore; una vettoriale con `.../{z}/{x}/{y}.pbf` → errore; una vettoriale con `…style-openlayers.json?set=abc` → salvata.
- [ ] **Step 5: commit (testo).** `feat(oc:9085): tipo e validazione dell'URL nella Resource Tile`

### Task 3: `config.json` retrocompatibile

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-3-configjson-retrocompatibile)

Realizza [R4](overview.md#r4).

**Files:**
- Modify: `src/Services/Models/App/AppConfigService.php` (oggi righe ~360-363 per `MAP.tiles`, ~478-488 per `MAP.controls.tiles`)

**Interfaces:**
- Produces (contratto con `map-core`): in ogni voce `type: 'button'` di `MAP.controls.tiles` la chiave `source_type` (`'raster'|'vector'`); solo per le vettoriali anche `style_url` (= `server_xyz`) e `url` = `AppTiles::webmapp['url']`. In `MAP.tiles` il valore di una vettoriale è `AppTiles::webmapp['url']`.

- [ ] **Step 1: un metodo privato** `tileFallbackUrl(Tile $tile): string` che restituisce `server_xyz` per le raster e `AppTiles::webmapp['url']` per le vettoriali; usato in entrambi i punti.
- [ ] **Step 2: `MAP.controls.tiles`.** Aggiunge `source_type`; aggiunge `style_url` solo se `isVector()`. Le raster ricevono la sola chiave `source_type: 'raster'` in più (decisione: la chiave c'è sempre, così il frontend nuovo non deve indovinare).
- [ ] **Step 3: verifica a mano.** Associare temporaneamente `webmapp_vector` come seconda mappa all'app di test di Maphub da Nova, rigenerare il config (`UpdateAppConfigJob` parte dall'observer) e leggere il `config.json`: la voce vettoriale ha `url` = `https://api.webmapp.it/tiles/{z}/{x}/{y}.png`, `source_type` = `vector`, `style_url` = style; `MAP.tiles` ha la stessa raster per `webmapp_vector`; le altre voci hanno solo `source_type: 'raster'` in più. L'associazione resta all'app di test solo se il dev vuole accenderla lì.
- [ ] **Step 4: commit (testo).** `feat(oc:9085): config.json con source_type, style_url e raster di ripiego`

### Task 4: story share senza vettoriali

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-4-story-share-senza-vettoriali)

Realizza [R5](overview.md#r5).

**Files:**
- Modify: `src/Services/Models/StoryShare/MapRenderService.php` (`resolveTileUrlTemplate`, ~riga 246)

- [ ] **Step 1:** la query diventa `$app->tiles()->where('source_type', Tile::SOURCE_TYPE_RASTER)->orderBy('app_tile.sort_order')->first()`; il ripiego resta `AppTiles::webmapp['url']`. Aggiornare il docblock.
- [ ] **Step 2: verifica a mano.** Sull'app di test con la vettoriale **prima** mappa, generare uno story share: l'immagine ha come sfondo la prima raster (o Webmapp) e non c'è `RuntimeException` nel log.
- [ ] **Step 3: commit (testo).** `fix(oc:9085): lo story share salta le mappe vettoriali`

### Task 5: chiusura lato package

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-5-chiusura-lato-package)

- [ ] `composer lint` (Pint + PHPStan) nel container: nessun errore nuovo sui file toccati; `git status` senza file riformattati fuori dal lavoro.
- [ ] Annotare in `notes.md`, «Follow-up»: `TileObserver` non rigenera i config alla cancellazione di una `Tile` (difetto preesistente emerso nella challenge).
