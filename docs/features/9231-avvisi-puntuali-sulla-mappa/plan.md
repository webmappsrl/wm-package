> Ticket: oc:9231
> Stato: seguito, con 4 divergenze annotate in notes.md

# Aggiungere un POI dalla mappa di una traccia — piano

> **Per chi esegue:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development oppure superpowers:executing-plans, un task alla volta.

**Goal:** dalla mappa di una traccia in Nova si crea un POI nel punto cliccato, e i POI si vedono con la loro icona.

**Architecture:** il pulsante porta al form standard di `EcPoi` con `viaResource`, `viaResourceId`, `lon` e `lat` nella query string, **senza** `viaRelationship`: così Nova non fa l'attach dentro la transazione. Il collegamento lo fa `afterCreate`, dopo il commit, quando il type è già salvato. Le icone arrivano al componente da un endpoint a parte, non dentro ogni POI.

**Tech Stack:** Laravel Nova 5, Vue 3, OpenLayers 9, vitest, Pest.

**Spec:** [overview.md](overview.md)

## Global Constraints

- **Nessun commit durante l'esecuzione**: i messaggi in fondo ai task sono testo per il dev.
- Test PHP solo sul database `wm_package`, dopo averne verificato l'isolamento. I file di test nuovi entrano da soli nella testsuite di `phpunit.xml.dist`.
- Test JavaScript: `npm test` in `src/Nova/Fields/FeatureCollectionMap`. La logica sta in file `.mjs` puri, come `map-fit/utils.mjs`.
- Pulsante e icone non cambiano layer, aree, UGC, Catasto ed enti, che usano lo stesso campo.
- Testi con `__()` e chiave inglese, tradotti in `de`, `en`, `es`, `fr`, `it`.

## Review Focus

- Doppio clic con la modalità attiva: si apre un solo form (Task 3).
- `lon`/`lat` non numerici o fuori intervallo nella URL: form vuoto, nessun errore (Task 4).
- `viaResourceId` di una traccia che non esiste o di un'altra app: nessun collegamento, nessun 500 (Task 4, 5).
- «Crea e aggiungi un altro»: il secondo form non ha il punto del primo (Task 4).
- Icona presente sul type ma assente dal set dello shard: cerchio, nessun errore (Task 2).

---

### Task 1: `txn-warning` nel set di partenza

Requisiti: [R7](overview.md#r7).

**Files:** Modify `resources/defaults/icons.json`; Test `tests/Unit/DefaultIconsTest.php`

- [ ] **Step 1:** test `default icon set contains txn-warning`: la voce esiste una volta sola, ha almeno un path, e il numero delle altre icone resta 592.
- [ ] **Step 2:** eseguirlo: fallisce.
- [ ] **Step 3:** aggiungere la voce nel formato delle vicine. Il disegno è quello di GeoHub: tre path (triangolo, asta, punto) su griglia 1024, senza cerchio di sfondo, che `AppIconsService` aggiunge da sé.
- [ ] **Step 4:** il test passa.

Commit: `feat(oc:9231): icona txn-warning nel set di partenza`

### Task 2: POI con la loro icona sulla mappa della traccia

> ⚠️ Realizzato in modo diverso: icone di 20 pixel e colori presi dal poi type o dal `.env`. Vedi [notes.md](notes.md#divergenze-dal-piano).

Requisiti: [R6](overview.md#r6).

**Files:**
- Modify `src/Models/EcTrack.php` (`getFeatureCollectionMap()`), `src/Nova/Fields/FeatureCollectionMap/routes/api.php`, `FeatureCollectionMap.vue`, `DetailField.vue`
- Create `src/Nova/Fields/FeatureCollectionMap/resources/js/point-icons/utils.mjs` e `utils.test.mjs`
- Test `tests/Feature/Nova/EcTrackMapPointIconsTest.php`

**Interfaces — Produces:**
- proprietà delle feature POI: `pointIcon: string|null` (nome) e `pointIconColor: string` (default `darkorange`). Uno shard le può cambiare ridefinendo `getFeatureCollectionMap()`.
- `GET /nova-vendor/feature-collection-map/point-icons?names=a,b` → `{ "a": "<svg…>" }`; i nomi sconosciuti mancano.
- `pointIconDataUri(svg: string, color: string): string`, `missingIconNames(features, cache): string[]`, `geojsonHash(data): string`

- [ ] **Step 1:** test PHP: un POI con type `txn-olive-tree` esce con `pointIcon = 'txn-olive-tree'`; senza type esce `null`; l'endpoint restituisce solo i nomi che esistono; senza utente Nova risponde come le altre rotte del campo.
- [ ] **Step 2:** test JS: `geojsonHash` cambia se cambia `pointIcon` di un POI a parità di id; `missingIconNames` non ripete i nomi già in cache; `pointIconDataUri` codifica il colore `#ff0000`.
- [ ] **Step 3:** eseguirli: falliscono.
- [ ] **Step 4:** implementare. `getFeatureCollectionMap()` carica `taxonomyPoiTypes` insieme ai POI. L'endpoint usa `IconSvgService::getSvgMapByName()` ed è dichiarato prima di `/{model}/{id}`. Il componente chiede solo i nomi mancanti, li tiene in cache e ridisegna. Icona di 24 px su cerchio colorato; senza SVG resta il `CircleStyle` attuale. Il polling di `DetailField` usa `geojsonHash`.
- [ ] **Step 5:** i test passano; tooltip e clic su un POI funzionano come prima.

Commit: `feat(oc:9231): icona del type per i POI sulla mappa della traccia`

### Task 3: pulsante «Aggiungi POI»

> ⚠️ Realizzato in modo diverso: il permesso passa da `canEditApp()` e il pulsante sta in `EcTrackMap`, dentro la mappa. Vedi [notes.md](notes.md#divergenze-dal-piano).

Requisiti: [R1](overview.md#r1), [R2](overview.md#r2), [R8](overview.md#r8), [R9](overview.md#r9).

**Files:**
- Modify `src/Nova/Fields/FeatureCollectionMap/src/FeatureCollectionMap.php`, `src/Policies/EcPoiPolicy.php`, `src/Nova/EcTrack.php`, `FeatureCollectionMap.vue`, `DetailField.vue`
- Create `resources/js/poi-placement/utils.mjs` e `utils.test.mjs` nel campo
- Test `tests/Feature/Nova/AddPoiFromTrackMapTest.php`

**Interfaces — Produces:**
- `EcPoiPolicy::createForTrack(User $user, EcTrack $track): bool` = `create()` e `$user->ownsApp($track->app_id)`; gli Administrator passano da `before()`.
- `FeatureCollectionMap::addPointAction(?string $createUrl): static`: con `null` il pulsante non c'è.
- `buildCreateUrl(createUrl: string, { lon, lat }): string`, coordinate con 6 decimali.
- prop `placementMode: Boolean` di `FeatureCollectionMap.vue`.

- [ ] **Step 1:** test PHP: chi ha `manage-ec-pois` e l'app della traccia riceve l'URL nel meta del campo; chi ha il permesso ma un'altra app no; chi non ha il permesso no; il campo di `Layer` non ha mai il meta.
- [ ] **Step 2:** test JS di `buildCreateUrl`: contiene `viaResource`, `viaResourceId`, `lon`, `lat` e non `viaRelationship`.
- [ ] **Step 3:** eseguirli: falliscono.
- [ ] **Step 4:** implementare. Con `placementMode` attivo `handleClick` emette `map-click` prima di cercare le feature sotto il pixel. In `DetailField` il pulsante è un `<button>` con testo e `aria-pressed`; attivo, mostra «Click the point on the map. Press Esc to cancel», cursore a croce, e sospende polling e ricariche. Esc si ascolta su `window` solo mentre è attivo. Il primo clic spegne la modalità e chiama `Nova.visit()`.
- [ ] **Step 5:** i test passano.

Commit: `feat(oc:9231): pulsante Aggiungi POI sulla mappa della traccia`

### Task 4: form già compilato con punto, traccia e app

Requisiti: [R2](overview.md#r2), [R3](overview.md#r3), [R5](overview.md#r5).

**Files:**
- Modify `src/Nova/AbstractGeometryResource.php`, `src/Nova/EcPoi.php`, `src/Nova/Traits/PointResourceTrait.php`, `FeatureCollectionMap.php`, `FormField.vue`, `poi-placement/utils.mjs`
- Test `tests/Feature/Nova/CreatePoiFromTrackFormTest.php`, `poi-placement/utils.test.mjs`

**Interfaces — Produces:**
- `EcPoi::sourceTrack(NovaRequest $request): ?EcTrack` (statico): la traccia di `viaResource`/`viaResourceId` se la Resource è di tracce, il record esiste e `createForTrack` lo permette; altrimenti `null`.
- `AbstractGeometryResource::defaultAppId(NovaRequest $request): ?int`, con la regola attuale; `EcPoi` risponde prima con l'app di `sourceTrack()`.
- `FeatureCollectionMap::contextGeojsonUrl(?string $url): static`
- `readPointFromQuery(search: string): {lon, lat}|null`, `mergeContext(pointFeature|null, contextFeatures): FeatureCollection`

- [ ] **Step 1:** test PHP sui campi di creazione: con la traccia di partenza l'App è quella della traccia e c'è l'URL di contesto; senza, i campi sono uguali a prima; con una traccia inesistente o di un'altra app non permessa, uguali a prima.
- [ ] **Step 2:** test JS: `readPointFromQuery` dà `null` con valori assenti, non numerici o fuori intervallo; `mergeContext` tiene solo le linee, con `context: true`, e mette il punto per ultimo; con punto `null` la traccia resta.
- [ ] **Step 3:** eseguirli: falliscono.
- [ ] **Step 4:** implementare. `FormField` tiene il contesto separato dal punto e ricompone il disegno a ogni cambio, anche con coordinate non valide. Letto il punto, toglie `lon` e `lat` dalla URL con `history.replaceState`, conservando `history.state`. Con il contesto usa `placementMode`, e dopo un clic non reinquadra; dopo il caricamento di un file sì. Il salvataggio invia solo il punto.
- [ ] **Step 5:** i test passano.

Commit: `feat(oc:9231): form del POI compilato con punto, traccia e app`

### Task 5: collegamento alla traccia di partenza

Requisiti: [R4](overview.md#r4).

**Files:** Modify `config/wm-package.php`, `src/Nova/EcPoi.php`; Test `tests/Feature/Nova/AttachPoiToSourceTrackTest.php`

**Interfaces — Consumes:** `EcPoi::sourceTrack()`. **Produces:** config `wm-package.attach_new_poi_to_source_track`, default `true`.

- [ ] **Step 1:** test con una vera richiesta di creazione di Nova: il POI è collegato una volta sola alla traccia; la catena della traccia è accodata dopo il commit, con il type già salvato; con la config a `false` nessun collegamento; con una traccia non permessa nessun collegamento e il POI nasce lo stesso.
- [ ] **Step 2:** eseguirlo: fallisce.
- [ ] **Step 3:** implementare in `afterCreate()`, chiamando il padre: `DB::afterCommit()` con `syncWithoutDetaching()` su `ecPois()` della traccia.
- [ ] **Step 4:** il test passa. Contare i job accodati aggiungendo un POI a una traccia che ne ha 45 e scrivere il numero in `notes.md`: è il rischio «Molti job» dell'overview.

Commit: `feat(oc:9231): il POI creato dalla mappa si collega alla traccia`

### Task 6: traduzioni, build e documentazione

Requisiti: [R9](overview.md#r9), [R10](overview.md#r10).

**Files:** Modify `resources/lang/{de,en,es,fr,it}.json`, `dist/` del campo, `README.md` del campo

- [ ] **Step 1:** test `new map texts are translated in every package language` sulle chiavi introdotte; fallisce, si aggiungono le voci, passa.
- [ ] **Step 2:** `npm run prod` nel campo, poi verificare che `dist/js/field.js` contenga `placementMode` e che non cambino altri file di `dist/`.
- [ ] **Step 3:** README: `addPointAction()`, `contextGeojsonUrl()`, `pointIcon`, `pointIconColor`, la config del collegamento.
- [ ] **Step 4:** suite del package, vitest, PHPStan e Pint.
- [ ] **Step 5:** prova nel browser: clic sulla linea, clic su un altro POI, Esc, uso da tastiera, spostamento del punto; poi le mappe di layer, area, UGC ed ente, che devono essere uguali a prima.

Commit: `feat(oc:9231): traduzioni, build e documentazione del campo mappa`
