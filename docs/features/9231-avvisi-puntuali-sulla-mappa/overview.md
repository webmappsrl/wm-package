> Ticket: oc:9231
> Stato: chiusa il 2026-12-28 · approvata il 2026-12-28

# Aggiungere un POI dalla mappa di una traccia

## Cosa cambia

Dalla mappa nella detail view di una traccia si può aggiungere un POI: si attiva il comando, si clicca
il punto e si apre il form di creazione del POI con la posizione già compilata e la traccia disegnata
sotto. Sulla stessa mappa i POI collegati si vedono con la loro icona.

## Perché

Per segnalare un problema su un sentiero bisogna vedere il sentiero. Finora il POI si creava su una
mappa vuota, cercando il punto a memoria o con le coordinate, e poi si tornava sulla traccia per
collegarlo. La richiesta nasce da Forestas, ma serve a tutti gli shard (call del 23/12/2026, 14:44).

## Punto di partenza

- `FeatureCollectionMap` disegna i POI della traccia come cerchi rossi, senza icona.
- Il componente emette già `map-click` quando si clicca un punto vuoto, ma il `DetailField` non lo
  ascolta. Il `FormField` ha già una modalità per posizionare un punto.
- Il form di creazione di Nova inoltra solo `viaResource`, `viaResourceId`, `viaRelationship` e
  `fromResourceId`, non parametri liberi.
- Il clic su una linea o su un POI non emette `map-click`: apre la feature cliccata.
- Il `DetailField` ricarica il GeoJSON ogni 2 secondi.
- `IconSelect` e `IconSvgService` leggono le icone da `<shard>/json/icons.json` sullo storage, non dal
  file del package.
- `icons.json` non contiene `txn-warning`, l'icona degli avvisi di GeoHub.

## Requisiti

- <a id="r1"></a>**R1** — Nella detail view di una traccia, chi può creare POI nell'app di quella traccia vede sulla mappa il pulsante «Aggiungi EC POI»; chi non può non lo vede.
  - Verifica: [AddPoiFromTrackMapTest.php](../../../tests/Feature/Nova/AddPoiFromTrackMapTest.php) › `offers the button to who manages the pois of the app of the track`
  - Verifica: [AddPoiFromTrackMapTest.php](../../../tests/Feature/Nova/AddPoiFromTrackMapTest.php) › `hides the button from who cannot manage pois`
- <a id="r2"></a>**R2** — Attivato il pulsante, il clic sulla mappa apre il form di creazione del POI con il punto cliccato e l'app della traccia già impostati. Vale ovunque si clicchi, anche sulla linea della traccia o su un altro POI.
  - Verifica: [CreatePoiFromTrackFormTest.php](../../../tests/Feature/Nova/CreatePoiFromTrackFormTest.php) › `starts from the app and the drawing of the track`
  - Verifica: [utils.test.mjs](../../../src/Nova/Fields/FeatureCollectionMap/resources/js/poi-placement/utils.test.mjs) › `adds the clicked point to the url of the creation form`
  - Verifica: a mano — agente, 2026-12-28: su Nova in locale, tracce 771 e 259: il clic sulla linea, anche doppio, apre il form con il punto
- <a id="r3"></a>**R3** — In quel form la traccia di partenza è disegnata sulla mappa, e il punto si può ancora spostare prima di salvare, anche sopra la linea. A ogni spostamento la traccia resta visibile e la mappa non cambia inquadratura.
  - Verifica: [utils.test.mjs](../../../src/Nova/Fields/FeatureCollectionMap/resources/js/poi-placement/utils.test.mjs) › `keeps only the lines as background and puts the point last`
  - Verifica: a mano — agente, 2026-12-28: su Nova in locale, tracce 771 e 259: spostando il punto, con un clic o con le coordinate, l'inquadratura resta ferma
- <a id="r4"></a>**R4** — Il POI creato in questo modo risulta collegato alla traccia di partenza, senza altri passaggi, e il JSON della traccia lo contiene con il suo type. Una configurazione, attiva di default, permette allo shard di disattivare questo collegamento.
  - Verifica: [AttachPoiToSourceTrackTest.php](../../../tests/Feature/Nova/AttachPoiToSourceTrackTest.php) › `links the poi only after the commit, when its type is already saved`
  - Verifica: [AttachPoiToSourceTrackTest.php](../../../tests/Feature/Nova/AttachPoiToSourceTrackTest.php) › `does not link when the shard turns it off`
- <a id="r5"></a>**R5** — Il form di creazione aperto dal menu dei POI resta com'è, e non ripropone mai un punto cliccato in precedenza.
  - Verifica: [CreatePoiFromTrackFormTest.php](../../../tests/Feature/Nova/CreatePoiFromTrackFormTest.php) › `is the usual form without a track`
  - Verifica: [utils.test.mjs](../../../src/Nova/Fields/FeatureCollectionMap/resources/js/poi-placement/utils.test.mjs) › `drops only the point`
- <a id="r6"></a>**R6** — Sulla mappa della traccia i POI collegati si vedono con l'icona del loro type; un POI senza type, senza icona o con un'icona che manca nel set resta un cerchio. Lo sfondo è il `color` nelle `properties` del type, poi `POI_MAP_COLOR` nel `.env` dello shard, poi l'arancione; il contorno è `borderColor`, o bianco. Se cambiano il type o i suoi colori, la mappa si aggiorna.
  - Verifica: [EcTrackMapPointIconsTest.php](../../../tests/Feature/Nova/EcTrackMapPointIconsTest.php) › `gives each poi the icon of its type`
  - Verifica: [EcTrackMapPointIconsTest.php](../../../tests/Feature/Nova/EcTrackMapPointIconsTest.php) › `uses the default color of the shard when the type has none`
  - Verifica: [utils.test.mjs](../../../src/Nova/Fields/FeatureCollectionMap/resources/js/point-icons/utils.test.mjs) › `changes when the icon of a poi changes and the ids do not`
- <a id="r7"></a>**R7** — `icons.json` contiene `txn-warning`, con lo stesso disegno di GeoHub. È il set di partenza: ogni shard aggiorna il proprio sullo storage.
  - Verifica: [DefaultIconsTest.php](../../../tests/Unit/DefaultIconsTest.php) › `contains txn-warning once, with its drawing`
- <a id="r8"></a>**R8** — [UX] Con il pulsante attivo una scritta dice di cliccare il punto, e si può annullare con lo stesso pulsante o con Esc. A pulsante spento un clic sulla mappa non crea nulla. Mentre è attivo la mappa non si ricarica da sola.
  - Verifica: a mano — agente, 2026-12-28: su Nova in locale, tracce 771 e 259: compaiono le istruzioni, ed Esc annulla
- <a id="r9"></a>**R9** — [UX] Il pulsante ha un testo visibile, non solo un'icona, e si usa anche da tastiera.
  - Verifica: [EcTrackMapDetailField.vue](../../../src/Nova/Fields/FeatureCollectionMap/resources/js/components/EcTrackMapDetailField.vue) › `<button`
- <a id="r10"></a>**R10** — I testi nuovi sono tradotti in tutte le lingue del package.
  - Verifica: [FeatureCollectionMapTranslationsTest.php](../../../tests/Unit/Nova/Fields/FeatureCollectionMapTranslationsTest.php) › `new map texts are translated in every package language`

## Rischi

- **Codice condiviso.** `FeatureCollectionMap` è usato anche da layer, aree e UGC: il pulsante sta in `EcTrackMap`,
  che usa solo la traccia, e le icone compaiono solo dove una feature porta `pointIcon`.
- **Asset compilati.** Il componente è distribuito in `dist/`: senza il build la modifica non arriva
  agli shard.
- **Peso delle icone.** Il GeoJSON si riscarica ogni 2 secondi e una traccia arriva a 45 POI: gli SVG
  si mandano una volta sola, non dentro ogni POI.
- **Molti job.** Collegare un POI rimette in ordine gli altri POI della traccia, e ogni riga cambiata
  può accodare un'altra rigenerazione. Misurato su una traccia con 45 POI: una sola catena di 3 job.
- **[UX] Punto da tastiera.** Il pulsante si usa da tastiera, il clic sulla mappa no: in alternativa
  si scrivono latitudine e longitudine nel form.
- **[UX] Dopo il salvataggio** Nova apre la detail view del POI: chi segnala più punti torna ogni volta
  alla traccia.
- **[UX] Molti POI vicini.** Le icone sono più grandi dei cerchi e possono sovrapporsi: i tooltip e il
  clic che apre il POI devono continuare a funzionare.

## Out of scope

- Collegamento automatico per vicinanza: è solo di Forestas.
- Popup di creazione sulla mappa: si usa il form esistente.
- I colori dei poi type su app e sito: valgono solo sulla mappa di Nova.

## Moduli toccati

- `src/Nova/Fields/FeatureCollectionMap/`: `src/{EcTrackMap,FeatureCollectionMap}.php`, `Routes/api.php`,
  `resources/js/` (componenti, `poi-placement/`, `point-icons/`), `README.md`, `dist/`
- `src/Nova/{EcPoi,EcTrack,AbstractGeometryResource}.php`,
  `src/Nova/Traits/{MultiLinestringResourceTrait,PointResourceTrait}.php`
- `src/Models/{EcTrack,TaxonomyPoiType}.php`, `src/Policies/EcPoiPolicy.php`
- `config/wm-package.php`, `resources/defaults/icons.json`, `resources/lang/*.json`
- `CLAUDE.md`, `docs/knowledge/9231-avvisi-puntuali-sulla-mappa.md`
