> Ticket: oc:9184
> Stato: chiusa il 2026-12-21 · approvata il 2026-12-21

# Informazioni e modifica di un'immagine — ritaglio delle foto in Nova

## Cosa cambia

Le forbici dei campi foto del package aprono il cropper con la foto, invece di una finestra vuota.
L'indirizzo che il cropper carica, cioè l'originale, ha un parametro in più nella query string. Il
browser lo tratta quindi come un file diverso da quello che il form ha già scaricato come
miniatura.

Una foto ritagliata conserva i dati di quella che sostituisce: chiavi dell'import, titolo,
posizione nella galleria. Sotto il campo un testo avvisa che il ritaglio elimina l'originale. Sui
campi immagine di `App` e sul logo dei layer le forbici spariscono.

## Perché

Il cliente di forestas (oc:9184) clicca le forbici su una foto e non succede niente. Riprodotto in
Nova locale il 21/12/2026, in Chrome, con l'originale di produzione della foto 302553:

- il campo `Images` non ha `conversionOnForm`, quindi la miniatura del form è l'originale
  (`HandlesConversionsTrait::getConversionUrls()`, chiave `form`), caricato con un `<img>` senza
  `crossorigin`;
- S3 aggiunge `Access-Control-Allow-Origin` solo alle richieste con l'header `Origin`: la copia
  in cache del browser non ha l'header;
- il cropper (`Cropper.vue`, `vue-advanced-cropper`) ricarica lo stesso URL con
  `crossOrigin="anonymous"`. Il browser usa la copia in cache, il controllo CORS fallisce e
  l'immagine ha `naturalWidth` 0: la modale si apre con l'area del ritaglio alta 0 px.

Controprova sulla stessa pagina: stesso URL con `crossOrigin` → errore; stesso URL con un parametro
in più → caricato (4000 px).

Le forbici sono attive su ogni shard. Il pacchetto le accende di default: `Images::__construct`
legge `nova-media-library.default-croppable`, che vale `true`. Gli shard che tengono le foto su S3
hanno lo stesso difetto, per esempio maphub sullo stesso bucket `wmfe`: per questo la correzione
sta nel package.

Correggere le forbici apre un percorso che finora nessuno usava, perché non funzionava. Salvare un
ritaglio non modifica la foto: il cropper crea un file nuovo, senza `id` (`Cropper.vue`, `onSave()`).
Il pacchetto cancella il media vecchio con il suo file (`Media.php`, `removeDeletedMedia()`) e
ne crea uno nuovo con le sole `customPropertiesFields` del form
(`HandlesCustomPropertiesTrait::fillMediaCustomPropertiesFromRequest()`). Su forestas una foto
importata perderebbe le chiavi con cui l'import la riconosce, e al primo import ne nascerebbe un
doppione.

## Punto di partenza

- Tutti i campi foto del package usano `Ebess\AdvancedNovaMediaLibrary\Fields\Images`
  direttamente: `AbstractEcResource`, `AbstractUgcResource`, `Layer` («Image» e «Logo»),
  `TaxonomyTerm`, `TaxonomyActivity`, `App` (home, icone, splash e le altre immagini).
- `getConversionUrls()` restituisce lo stesso `getFullUrl()` per `__original__` e, senza
  conversion configurate, anche per `form`, `indexView`, `detailView` e `preview`.
- `__media_urls__` si aggiunge dopo `serializeMedia()` (`Media.php`, `array_merge`):
  `serializeMediaUsing()` non può cambiarlo.
- Al ritaglio il JS del pacchetto copia sulla foto nuova le `custom_properties` di quella vecchia
  (`Gallery.vue`, `onCroppedImage()`), ma il form rimanda al server solo i
  `customPropertiesFields`.

## Requisiti

- <a id="r1"></a>**R1** — In un campo foto del package, l'URL `__original__` di una foto salvata
  porta un parametro di query in più rispetto a `getFullUrl()`, che resta l'indirizzo dello stesso
  file. Il ritaglio di una foto salvata mostra la foto anche quando il browser ha già in cache
  l'originale, scaricato come miniatura del form.
  - Verifica: [CroppableImagesTest.php](../../../tests/Feature/Nova/CroppableImagesTest.php) › `adds the crop query to the original url only`
  - Verifica: a mano — dev e agente, 2026-12-21: ritaglio in Chrome sulla traccia locale 759, con la foto visibile nel cropper
- <a id="r2"></a>**R2** — Gli altri URL della foto (`form`, `indexView`, `detailView`, `preview`)
  restano identici a quelli di oggi: miniature, dettaglio e lente non cambiano.
  - Verifica: [CroppableImagesTest.php](../../../tests/Feature/Nova/CroppableImagesTest.php) › `adds the crop query to the original url only`
- <a id="r3"></a>**R3** — Gli URL temporanei firmati (`getTemporaryConversionUrls()`, campi con
  `temporary()`) non cambiano: un parametro in più ne invaliderebbe la firma.
  - Verifica: [CroppableImagesTest.php](../../../tests/Feature/Nova/CroppableImagesTest.php) › `leaves temporary urls untouched`
- <a id="r4"></a>**R4** — La correzione sta in una classe del package che estende `Images` di
  `ebess`. La usano i campi foto del package: `AbstractEcResource`, `AbstractUgcResource`,
  `Layer` («Image»), `TaxonomyTerm` e `TaxonomyActivity`. Uno shard con campi foto propri, costruiti
  con `Images` di `ebess`, è coperto solo se adotta la classe.
  - Verifica: [CroppableImagesTest.php](../../../tests/Feature/Nova/CroppableImagesTest.php) › `uses the croppable images field on the package photo fields`
- <a id="r5"></a>**R5** — In un campo foto del package che ha didascalia, autore e crediti, una foto salvata da un
  ritaglio conserva tutte le `custom_properties` della foto che sostituisce, e la sua posizione
  nella galleria. Didascalia, autore e crediti sono quelli inviati dal form. La chiave tecnica con
  cui la foto ritagliata si ricollega a quella vecchia non resta salvata su nessun media. Sui campi
  senza didascalia, autore e crediti (foto UGC, immagini di `TaxonomyTerm` e `TaxonomyActivity`) il
  ritaglio non conserva le altre proprietà e la matita non compare.
  - Verifica: [CroppableImagesTest.php](../../../tests/Feature/Nova/CroppableImagesTest.php) › `keeps the custom properties of the photo a crop replaces`
  - Verifica: [CroppableImagesTest.php](../../../tests/Feature/Nova/CroppableImagesTest.php) › `does not add the hidden field to fields without photo properties`
- <a id="r6"></a>**R6** — Sotto ogni campo foto che usa la classe, nel form, un testo avvisa che
  ritagliare o ruotare una foto la sostituisce ed elimina l'originale. Il testo è tradotto in
  tutte le lingue del package.
  - Verifica: [CroppableImagesTest.php](../../../tests/Feature/Nova/CroppableImagesTest.php) › `warns that a crop deletes the original`
  - Verifica: [CroppableImagesTest.php](../../../tests/Feature/Nova/CroppableImagesTest.php) › `keeps the crop warning after a help text set by the resource`
- <a id="r7"></a>**R7** — I campi immagine di `App` e il logo dei layer non hanno le forbici.
  - Verifica: [CroppableImagesTest.php](../../../tests/Feature/Nova/CroppableImagesTest.php) › `removes the scissors from app images and the layer logo`

## Rischi

Quelli ancora aperti sono ripresi in `docs/knowledge/media-e-avatar.md`, dove li ritrova chi tocca
i campi foto.

- **Il ritaglio elimina l'originale.** È il comportamento del pacchetto e resta: l'originale non si
  archivia. Il redattore è avvisato dal testo sotto il campo ([R6](#r6)). Decisione del dev
  (21/12/2026): i file originali li ha anche il cliente.
- **Foto scelta con «Add Existing Media» e non ancora salvata.** I suoi URL arrivano
  dall'API del pacchetto (`MediaController`, `MediaResource`), non dal campo: il ritaglio prima
  del salvataggio resta vuoto. Dopo il salvataggio la foto è riletta dal campo e si ritaglia.
  Decisione del dev (21/12/2026): non si copre, si ritaglia dopo aver salvato.
- **Il ritaglio cambia l'indirizzo della foto.** Il media nuovo ha un `id` nuovo. Succede lo stesso
  quando si cancella una foto e se ne carica un'altra.
- **Aggiornamento di `ebess`** (`^5.0`). La classe si appoggia su `getConversionUrls()`, sul campo
  nascosto in `customPropertiesFields`, sulla copia delle `custom_properties` fatta dal JS e
  sull'ordine delle foto per indice della richiesta. Se una versione futura cambia uno di questi
  punti, va riallineata: i test PHP non vedono il JS.
- **Ordine di rilascio.** Gli shard che adottano la classe ne dipendono: si mergia prima il package,
  poi lo shard aggiorna il puntatore.

## Out of scope

- La miniatura del form da una conversion (`conversionOnForm`): il form continua a scaricare
  l'originale (decisione del dev, 21/12/2026).
- Archiviare l'originale o ripristinarlo da Nova (decisione del dev, 21/12/2026).
- Il ritaglio di una foto scelta con «Add Existing Media» prima del salvataggio (vedi «Rischi»).
- I campi foto propri di osm2cai2 (`UgcCommonFieldsTrait`, `HikingRoute`, `SiPoi`): per ora restano
  com'è (decisione del dev, 21/12/2026).
- L'errore in console `this.$refs.updateButton` di `Cropper.vue`, che non blocca l'apertura.
- La configurazione del bucket (`Vary: Origin`).

## Moduli toccati

- `src/Nova/Fields/Images.php` (nuovo)
- `src/Nova/AbstractEcResource.php`, `src/Nova/AbstractUgcResource.php`, `src/Nova/Layer.php`,
  `src/Nova/TaxonomyTerm.php`, `src/Nova/TaxonomyActivity.php`, `src/Nova/App.php`
- `resources/lang/de.json`, `en.json`, `es.json`, `fr.json`, `it.json`
- `phpunit.xml.dist`
- `tests/Feature/Nova/CroppableImagesTest.php` (nuovo), `tests/Feature/Media/ImageCreditsTest.php`,
  `tests/Feature/TaxonomyActivityImageTest.php`
- `docs/features/9184-informazioni-e-modifica-di-un-immagine/`
