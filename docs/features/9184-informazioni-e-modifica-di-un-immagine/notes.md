> Ticket: oc:9184
> Overview approvata il 2026-12-21 · impronta `db2c27125c8b13c53a40facdd4cdc64de28b9827`

# Notes — Ritaglio delle foto in Nova

## Modifiche ai requisiti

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

- **La suite del package da dentro il package ha 21 fallimenti estranei al ticket**: 20 per
  `Outl1ne\MultiselectField\Multiselect` assente dal `vendor` del package (`App.php`,
  Catasto Sentieri) e uno in `ApproveTrailApplicationFieldsTest`, che non usa campi `Images`.
  Rilevati il 21/12/2026, non corretti qui.

## Decisioni

Le decisioni sul perimetro (solo parametro, dati sì e originale no, niente forbici su `App` e
logo, osm2cai2 escluso) sono nelle note dello shard che ha aperto il lavoro:
`forestas/docs/features/9184-informazioni-e-modifica-di-un-immagine/notes.md`.

## Follow-up

- **Ogni salvataggio del form tocca per un attimo tutte le foto del campo.** Il campo nascosto
  scrive `source_media_id` con `save()` (lo fa il pacchetto), poi la chiave si toglie con
  `saveQuietly()`: a ogni salvataggio partono gli observer dei media (`LayerMediaObserver` accoda
  `UpdateAppConfigJob`, unico per app) e cambia `updated_at`. I dati restano giusti. Si eviterebbe
  leggendo gli id dalla richiesta prima del pacchetto e togliendoli, al prezzo di accoppiare le
  foto per posizione.
- **Sulle UGC la foto ritagliata eredita `sha256` dell'originale**: un retry dell'app con
  l'originale viene riconosciuto come già presente. Coerente con [R5](overview.md#r5), da sapere.

- **osm2cai2 ha cinque campi foto propri** con `Images` di `ebess`
  (`UgcCommonFieldsTrait`, `HikingRoute`, `SiPoi`): restano con le forbici rotte finché non adottano
  `Wm\WmPackage\Nova\Fields\Images` (decisione del dev, 21/12/2026: per ora nulla).
