# Aggiungere un POI dalla mappa di una traccia

## Come funziona oggi

Il campo, le sue proprietà e l'endpoint delle icone sono descritti nel
[README di FeatureCollectionMap](../../src/Nova/Fields/FeatureCollectionMap/README.md). Qui i vincoli.

- **«Aggiungi EC POI» sta in `EcTrackMap`**, che estende `FeatureCollectionMap` e lo usa solo `Nova\EcTrack`. Le
  altre mappe non ce l'hanno.
- **Chi lo vede** lo decide `EcPoiPolicy::createForTrack()`: serve il permesso sui POI nell'app della traccia. Uno
  shard con una `EcPoiPolicy` propria, senza quel metodo, usa i suoi `create` sui POI e `update` sulla traccia.
- **Il POI si collega alla traccia di partenza** dopo il commit, così il JSON della traccia ha già il type. Non si
  collega se nel form si sceglie un'altra app. Si spegne con `wm-package.attach_new_poi_to_source_track`, come fa
  Forestas, che collega per vicinanza.
- **Colori dei POI sulla mappa della traccia:** `color` e `borderColor` nelle `properties` del poi type, poi
  `POI_MAP_COLOR` nel `.env` (solo sfondo), poi arancione con contorno bianco. Solo esadecimali. Valgono solo in
  Nova: `Taxonomy::getJson()` toglie le `properties`, quindi app e sito non li ricevono.
- **Un'icona nuova in `resources/defaults/icons.json` non arriva agli shard esistenti:** Nova legge il set dallo
  storage dello shard, che va aggiornato a parte.

## Perché così

- **La pagina di creazione e non un popup** (oc:9231): riusa campi, permessi e validazioni di `EcPoi`.
- **I colori nel type e non sul POI** (oc:9231): si scelgono una volta per tutti i POI di quel type.
- **Colori non inviati all'app** (oc:9231): `webmapp-app` accetta un elenco chiuso di colori, e sulla mappa della
  traccia un'icona non arancione sparisce quando il POI è selezionato. Va corretto prima lì.
- **I disegni fuori dal GeoJSON** (oc:9231): la mappa lo riscarica ogni 2 secondi, e una traccia arriva a 45 POI.

## Come ci siamo arrivati

- **Pulsante dentro `FeatureCollectionMap`** (oc:9231, superata): il campo è comune a layer, aree, enti e UGC. Gli
  restano lo slot `map-controls` e la prop `placementMode`, che da soli non mostrano nulla.
