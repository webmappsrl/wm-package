> Ticket: oc:9184
> Overview approvata il 2026-12-21 · impronta `db2c27125c8b13c53a40facdd4cdc64de28b9827`

# Notes — Ritaglio delle foto in Nova

## Modifiche ai requisiti

### 2026-12-21 — [R5](overview.md#r5) vale solo per i campi con didascalia, autore e crediti
- **Requisito:** [R5](overview.md#r5)
- **Effetto:** modificato
- **Decide:** dev, dopo la review del 21/12/2026
- **Perché:** il campo nascosto che porta l'id faceva comparire la matita, con un form vuoto, sulle
  foto UGC e sulle immagini delle tassonomie, su tutti gli shard.
- **Scartato:** tenere il campo nascosto ovunque, perché la matita vuota è una regressione visibile
  e sulle UGC conservare le proprietà serve solo all'impronta `sha256`.
- **Testo nuovo:**
  > In un campo foto del package che ha didascalia, autore e crediti, una foto salvata da un
  > ritaglio conserva tutte le `custom_properties` della foto che sostituisce, e la sua posizione
  > nella galleria. Didascalia, autore e crediti sono quelli inviati dal form. La chiave tecnica con
  > cui la foto ritagliata si ricollega a quella vecchia non resta salvata su nessun media. Sui campi
  > senza didascalia, autore e crediti (foto UGC, immagini di `TaxonomyTerm` e `TaxonomyActivity`) il
  > ritaglio non conserva le altre proprietà e la matita non compare.

## Divergenze dal piano, task per task

- **Task 3 — `help()` ridefinito nella classe.** Il piano metteva l'avviso con `->help()` nel
  costruttore. La review finale ha visto che `TaxonomyTerm` e `TaxonomyActivity` chiamano un
  proprio `->help()` dopo, che lo sostituiva: [R6](overview.md#r6) non valeva lì. `help()` ora
  accoda l'avviso al testo della Resource (`<br>`); test
  `keeps the crop warning after a help text set by the resource`.
- **Task 4 — alias negli import.** Su richiesta del dev, dove compaiono entrambe le classi si
  scrive `EbessImages` per quella di `ebess` e `WmImages` per quella del package; la classe resta
  `Wm\WmPackage\Nova\Fields\Images`.
- **Test esistenti aggiornati:** `ImageCreditsTest` e `TaxonomyActivityImageTest` si aspettavano
  i soli tre campi della foto e il solo help della Resource.

## Bug trovati

- **Review del 21/12/2026: due regressioni del campo nascosto, corrette.**
  - Il form rimandava `source_media_id` per ogni foto e il pacchetto lo salvava con `save()`:
    a ogni salvataggio, anche senza ritaglio, partivano gli observer dei media
    (`RelatedTrackMediaObserver` di forestas con le riscritture AWS dei sentieri correlati,
    `LayerMediaObserver` con `UpdateAppConfigJob`). Ora gli id si tolgono dalla richiesta prima
    del pacchetto e si accoppiano alle foto per posizione (`Media::setOrder()` usa lo stesso
    indice); se il numero di foto salvate non torna, non si ricopia niente. Test
    `does not save the other photos when the form is saved`. Verificato anche in Chrome sulla
    traccia locale 759: dopo il ritaglio le altre cinque foto hanno lo stesso `updated_at`.
  - Il campo nascosto faceva comparire la matita, con un form vuoto, sui campi senza
    didascalia: foto UGC, `TaxonomyTerm`, `TaxonomyActivity`. Ora il campo nascosto c'è solo dove
    ci sono altri campi della foto (decisione del dev). Test
    `does not add the hidden field to fields without photo properties`.

- **La suite del package da dentro il package ha 21 fallimenti estranei al ticket**: 20 per
  `Outl1ne\MultiselectField\Multiselect` assente dal `vendor` del package (`App.php`,
  Catasto Sentieri) e uno in `ApproveTrailApplicationFieldsTest`, che non usa campi `Images`.
  Rilevati il 21/12/2026, non corretti qui.

## Decisioni

Le decisioni sul perimetro (solo parametro, dati sì e originale no, niente forbici su `App` e
logo, osm2cai2 escluso) sono nelle note dello shard che ha aperto il lavoro:
`forestas/docs/features/9184-informazioni-e-modifica-di-un-immagine/notes.md`.

## Follow-up

- **Il ritaglio non conserva le proprietà dove il campo non ha didascalia, autore e crediti**
  (foto UGC, immagini di `TaxonomyTerm` e `TaxonomyActivity`): lì non c'è il campo nascosto, per
  non mostrare una matita vuota. Sulle UGC si perde l'impronta `sha256`. Scelta del dev del
  21/12/2026; [R5](overview.md#r5) va letto così alla chiusura.
- **Il JS di `ebess` è parte del contratto**: la copia di `custom_properties` sulla foto
  ritagliata (`Gallery.vue`) e l'ordine per indice (`Media::setOrder()`). A ogni aggiornamento di
  `ebess` va ripetuta la prova nel browser.

- **osm2cai2 ha cinque campi foto propri** con `Images` di `ebess`
  (`UgcCommonFieldsTrait`, `HikingRoute`, `SiPoi`): restano con le forbici rotte finché non adottano
  `Wm\WmPackage\Nova\Fields\Images` (decisione del dev, 21/12/2026: per ora nulla).
