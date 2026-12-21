> Ticket: oc:9190
> Stato: chiusa il 2026-12-18 · approvata il 2026-12-18

# Foto delle aree territoriali: crediti in Nova e ricerca delle foto

Parte del package. Il sito (card delle aree, pulsante «Credits foto») è in `wp-package` e
`wp-forestas`, con lo stesso slug.

## Cosa cambia

- In Nova la foto di un Layer ha didascalia, autore e crediti, come le foto di sentieri e POI.
- Didascalia, autore e crediti scritti sulla foto di un layer arrivano al `config.json` dell'app da
  soli, anche quando la foto era già caricata.
- La ricerca delle foto non distingue maiuscole e minuscole e cerca parola per parola in nome, nome
  del file e didascalia, in tutti e due i posti dove la redazione cerca una foto: «scegli un file
  esistente» dei campi immagine e la pagina «Media» di Nova.
- Nella pagina «Media» di Nova si correggono didascalia, autore e crediti di ogni foto.

## Perché

Il cliente segnala che in Nova, sostituendo la foto di un'area, non vengono chiesti titolo, autore e
crediti, «il che mi fa temere che non compariranno neppure lato frontend», e che le foto di POI e
sentieri «non sono tutte reperibili nella library», dove non può modificare titolo, autore e
crediti. Il 18/12 il dev ha deciso di fare tutto in oc:9190: ricerca senza maiuscole e minuscole,
parola per parola e anche nella didascalia, sia in «scegli un file esistente» sia nella pagina
«Media», e crediti modificabili anche nella pagina «Media».

## Punto di partenza

- `src/Nova/Layer.php`: `Images::make(__('Image'), 'default')` senza `customPropertiesFields()`.
  Sentieri e POI hanno `ImageCredits::fields()` (Caption, Author, Credits, chiavi `caption`,
  `author`, `credits` delle custom properties) in `src/Nova/AbstractEcResource.php` e, su forestas,
  in `app/Nova/Concerns/HasForestasMediaFields.php`.
- `src/Observers/LayerMediaObserver.php` accoda `UpdateAppConfigJob` (dopo 10 secondi) solo quando
  un media di un Layer nasce o si cancella: una foto modificata non rigenera il `config.json`. La
  libreria ebess salva didascalia, autore e crediti con un `save()` sul media
  (`HandlesCustomPropertiesTrait`). `UpdateAppConfigJob` è già unico per app fino a quando parte
  (`ShouldBeUniqueUntilProcessing`).
- `AppConfigService` mette nel `config.json` i `media` del layer, con `custom_properties`, e
  `feature_image`, la miniatura 400×200.
- Il `MediaController` della libreria ebess, che risponde a «scegli un file esistente», usa
  `search()` del modello Media se c'è; altrimenti cerca `LIKE '%testo%'` su `name` e `file_name`,
  che su Postgres distingue maiuscole e minuscole, e ordina dal più recente. `src/Models/Media.php`
  non ha `search()`. Su forestas 4.337 foto su 5.043 hanno nomi importati come `Nuraghe_20Muschiu`
  (misura del 17/12): «Nuraghe Muschiu» non trova niente.
- La Resource Nova `src/Nova/Media.php` (pagina «Media», nel menu Admin di forestas solo per gli
  Administrator) cerca per `id` e `name` e mostra solo campi tecnici: niente didascalia, autore e
  crediti.

## Requisiti

- <a id="r1"></a>**R1** — In Nova la foto di un Layer si corregge con didascalia, autore e crediti,
  con gli stessi campi delle foto di sentieri e POI.
  - Verifica: [ImageCreditsNovaFieldsTest.php](../../../tests/Feature/Nova/ImageCreditsNovaFieldsTest.php) › `chiede didascalia, autore e crediti sulla foto di un Layer`
- <a id="r2"></a>**R2** — Didascalia, autore e crediti scritti sulla foto di un layer, anche già
  caricata, arrivano in `media[0].custom_properties` del `config.json` dell'app senza altri passi.
  Un salvataggio che non cambia le custom properties, o di una foto che non è di un layer, non
  rigenera il `config.json` e non carica il modello della foto.
  - Verifica: [LayerMediaObserverTest.php](../../../tests/Feature/LayerMediaObserverTest.php) › `dispatches UpdateAppConfigJob when the custom properties of a Layer media change`
  - Verifica: [LayerMediaObserverTest.php](../../../tests/Feature/LayerMediaObserverTest.php) › `does not dispatch UpdateAppConfigJob when a Layer media is saved without custom property changes`
  - Verifica: [LayerMediaObserverTest.php](../../../tests/Feature/LayerMediaObserverTest.php) › `does not load the model nor dispatch when the custom properties of a non-Layer media change`
  - Verifica: a mano — agente, 2026-12-18: «Update Layer» nel browser sui layer 1, 50 e 12 dello shard locale, e il
    `config.json` rigenerato da Horizon porta i valori in `MAP.layers[].media[].custom_properties` (notes.md, Task 5)
- <a id="r3"></a>**R3** — La ricerca di «scegli un file esistente» non distingue maiuscole e
  minuscole e trova i file che hanno ogni parola del testo nel nome, nel nome del file o nella
  didascalia, scritta come testo o per lingua: «nuraghe muschiu» trova `Nuraghe_20Muschiu`. `%` e
  `_` restano jolly come nella ricerca di oggi. I risultati vanno dal più recente. Senza testo
  l'elenco è quello di oggi, e le collection nascoste restano nascoste. Ogni file che la ricerca di
  oggi trova, la nuova lo trova ancora.
  - Verifica: [MediaSearchTest.php](../../../tests/Feature/Media/MediaSearchTest.php) › `trova i nomi importati con _20 cercando le parole, con qualsiasi maiuscola`
  - Verifica: [MediaSearchTest.php](../../../tests/Feature/Media/MediaSearchTest.php) › `vuole ogni parola, in nome, nome del file o didascalia`
  - Verifica: [MediaSearchTest.php](../../../tests/Feature/Media/MediaSearchTest.php) › `trova le parole accentate nella didascalia, testo o per lingua`
  - Verifica: [MediaSearchTest.php](../../../tests/Feature/Media/MediaSearchTest.php) › `tiene i jolly % e _ del LIKE di prima`
  - Verifica: [MediaSearchTest.php](../../../tests/Feature/Media/MediaSearchTest.php) › `trova ogni foto che trovava la ricerca di prima`
  - Verifica: [MediaSearchTest.php](../../../tests/Feature/Media/MediaSearchTest.php) › `mette prima le foto più recenti`
  - Verifica: [MediaSearchTest.php](../../../tests/Feature/Media/MediaSearchTest.php) › `risponde a «scegli un file esistente» con search(), senza le collection nascoste`
- <a id="r4"></a>**R4** — La pagina «Media» di Nova cerca con la stessa regola di [R3](#r3), e per
  id come oggi, e permette di correggere didascalia, autore e crediti di ogni foto, con gli stessi
  campi di [R1](#r1).
  - Verifica: [ImageCreditsNovaFieldsTest.php](../../../tests/Feature/Nova/ImageCreditsNovaFieldsTest.php) › `mostra didascalia, autore e crediti nella pagina «Media»`
  - Verifica: [ImageCreditsNovaFieldsTest.php](../../../tests/Feature/Nova/ImageCreditsNovaFieldsTest.php) › `salva i crediti dalla pagina «Media» senza toccare le altre custom properties`
  - Verifica: [ImageCreditsNovaFieldsTest.php](../../../tests/Feature/Nova/ImageCreditsNovaFieldsTest.php) › `cerca nella pagina «Media» per parole e per id`
- <a id="r5"></a>**R5** — Un utente con ruolo Editor modifica didascalia, autore e crediti delle foto
  di sentieri e POI della sua app (verifica nello shard forestas, dove il cliente dice di non
  riuscirci). Se non ci riesce, la causa entra in questo lavoro.
  - Verifica: a mano — agente, 2026-12-18: Playwright nello shard locale come l'Editor proprietario dell'app, autore
    scritto sulle foto del POI 1 e del sentiero 1 con «Update EC Poi» e «Update EC Track» (risposta 200) e salvato nel
    database (notes.md, Task 5)

## Rischi

- **La ricerca cambia anche negli altri shard, al loro prossimo aggiornamento del package.**
  «Scegli un file esistente» oggi è accesa solo su forestas: `enable-existing-media` è spenta su
  maphub e cammini (produzione), su osm2cai (UAT) e nei branch `main` e `develop` di mpt2 (controllo
  del 18/12). La pagina «Media» invece cambia in tutti gli shard. Gli shard vedono più risultati,
  mai meno: la ricerca di oggi trova un file quando nome o nome del file contengono il testo intero,
  con le stesse maiuscole, e un file così contiene anche ogni parola del testo. La nuova cerca ogni
  parola senza maiuscole e anche nella didascalia, e tiene i jolly `%` e `_` e la ricerca per id.
- **Ricerca più lenta.** Come quella di oggi legge la tabella intera, perché un testo con `%` davanti
  non usa indici, e in più confronta tre campi per ogni parola. Misura del 18/12 con
  `EXPLAIN ANALYZE`, per query (ogni ricerca ne fa due, conteggio e pagina): forestas in produzione,
  5.620 foto, da 2 a 20-25 ms; cammini in produzione, 4.705 foto, da 3 a 8-12 ms; osm2cai su UAT,
  14.912 foto (copia del 24/10/2025), da 6-11 a 44 ms; maphub in produzione, 15 foto, sotto 0,1 ms.
  Il caso peggiore misurato è circa 90 ms per una ricerca.
- **Rigenerazioni del `config.json` in più.** Ogni foto di un layer con le custom properties
  cambiate accoda un `UpdateAppConfigJob`; il job è unico per app, quindi più salvataggi di fila ne
  lasciano uno in attesa.

## Out of scope

- Aree senza foto, foto da sostituire con file più grandi e foto ripetute fra le aree catastali:
  sono dati, e vanno nella risposta al cliente.
- Le copie dello stesso file in più contenuti, che la libreria crea a ogni scelta di un file
  esistente.
- L'import di dev e UAT che riscrive la foto dell'area con quella di Geohub (oc:9105): in produzione
  l'import non c'è.

## Moduli toccati

`wm-package`:

- `src/Nova/Layer.php` — campi di didascalia, autore e crediti sulla foto;
- `src/Observers/LayerMediaObserver.php` — rigenerazione anche quando cambiano le custom properties
  della foto;
- `src/Models/Media.php` — `search()` per la libreria, e la regola di ricerca riusata dalla pagina
  «Media»;
- `src/Nova/Media.php` — ricerca e campi di didascalia, autore e crediti;
- test in `tests/Feature` (observer, ricerca, campi del Layer e della pagina «Media»), CHANGELOG;
- `docs/knowledge/media-e-avatar.md` — campi della foto sul Layer e ricerca delle foto.

Ordine di rilascio: questo package per primo; `wp-package` e `wp-forestas` leggono i crediti dal
`config.json` e funzionano anche prima, con i crediti vuoti.
