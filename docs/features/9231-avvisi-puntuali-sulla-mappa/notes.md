> Ticket: oc:9231
> Overview approvata il 2026-12-28 · impronta `513e58d4052cf144c6d95bc25aa5aaa2ae2b1514`

## Modifiche ai requisiti

### 2026-12-28 — il pulsante si chiama «Aggiungi EC POI»
- **Requisito:** [R1](overview.md#r1)
- **Effetto:** modificato
- **Decide:** dev
- **Perché:** il pulsante crea un `EcPoi`, e in Nova la risorsa si chiama così.
- **Testo nuovo:**
  > Nella detail view di una traccia, chi può creare POI nell'app di quella traccia vede sulla mappa il pulsante «Aggiungi EC POI»; chi non può non lo vede.

### 2026-12-28 — i colori dei POI si scelgono nel poi type
- **Requisito:** [R6](overview.md#r6)
- **Effetto:** modificato
- **Decide:** dev
- **Perché:** i POI con e senza icona avevano colori diversi, e il dev vuole poterli cambiare. «Un colore per i poi type» era fuori ambito: ora vale sulla mappa di Nova, non per app e sito.
- **Testo nuovo:**
  > Sulla mappa della traccia i POI collegati si vedono con l'icona del loro type; un POI senza type, senza icona o con un'icona che manca nel set resta un cerchio. Lo sfondo è il `color` nelle `properties` del type, poi `POI_MAP_COLOR` nel `.env` dello shard, poi l'arancione; il contorno è `borderColor`, o bianco. Se cambiano il type o i suoi colori, la mappa si aggiorna.

## Divergenze dal piano

- **Task 2 — icone di 20 pixel, contorno compreso, e non 24**; i colori vengono dal poi type e dal `.env`, non da
  un valore fisso, e valgono anche per i POI senza icona (dev, 2026-12-28).
- **Task 3 — chi vede il pulsante lo decide `EcPoiPolicy::createForTrack()` con `canEditApp()`**, lo stesso
  controllo con cui si modificano i contenuti dell'app, e non `ownsApp()`: con quello un Editor assegnato
  all'app non avrebbe visto il pulsante. Se lo shard ha una policy propria senza quel metodo, come Cammini
  d'Italia, valgono i suoi `create` sui POI e `update` sulla traccia.
- **Task 3 — il pulsante sta in `EcTrackMap`, non in `FeatureCollectionMap`**, ed è dentro la mappa, in alto a
  destra (dev, 2026-12-28). `EcTrackMap` estende il campo comune e lo usa solo `Nova\EcTrack`; nel campo comune
  restano lo slot `map-controls` e la prop `placementMode`, che da soli non mostrano nulla.
- **Task 3 — il pulsante si chiama «Aggiungi EC POI»**, ha un'icona e i colori dei comandi dello zoom, non il blu di
  Nova; le icone dei POI sulla mappa sono di 20 pixel, contorno compreso (dev, 2026-12-28).

## Bug trovati

Dalla review, corretti prima del primo commit:

- Il pulsante non compariva a chi non è Administrator negli shard con una `EcPoiPolicy` propria.
- Scegliendo un'altra app nel form, il POI si collegava comunque alla traccia di partenza.
- I colori di un type senza icona erano ignorati.

## Decisioni

- I colori dei POI sulla mappa della traccia stanno nelle `properties` del poi type, `color` e `borderColor`, e
  valgono solo in Nova. Senza `color` vale `POI_MAP_COLOR` nel `.env` dello shard, poi l'arancione; il contorno
  senza `borderColor` è bianco (dev, 2026-12-28). Scartata una variabile CSS.
  `color` è il nome che `webmapp-app` legge già nel type: per inviarlo basta aggiungerlo a
  `Taxonomy::getJson()`, ma prima va corretta l'icona che sparisce alla selezione.
- `pointZIndex`, facoltativo, è stato aggiunto dopo la prova in Nova: un punto importante può stare a pochi metri
  da un altro e restarne coperto. Chi non lo usa non vede differenze.
- Un POI aggiunto a una traccia con 45 POI accoda una sola catena di 3 job: nessuna deduplicazione in più.

## Follow-up

Nessuno.
