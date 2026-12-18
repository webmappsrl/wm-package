> Ticket: oc:8678
> Stato: chiusa il 2026-12-16 · approvata il 2026-12-16

# L'import da Geohub non porta le immagini dei POI

## Cosa cambia

Quando si importa un'app da Geohub, fra i media da importare entrano anche la copertina e la
galleria dei POI dell'app, non solo quelle delle tracce. Il nuovo import dei soli media
(`wm:import-from-geohub app <id> --dependencies=ec_media`) su un'app già importata collega ai POI
le immagini che mancavano, senza creare doppioni.

## Perché

Il collaudo dell'import di Itinera Romanica PLUS (Geohub 28 → maphub dev 3, 01/10/2026, tag
[COLLAUDO][ITINERA-ROMANICA-PLUS][2026]1) ha trovato i POI senza immagini: copertina mancante su 95
POI su 126 di quelli che su Geohub ce l'hanno, galleria incompleta su 124 POI su 125. Per esempio il
POI Geohub 2366 (Maphub 211) ha 21 immagini in galleria su Geohub e 0 su Maphub. Nell'app copertina
e galleria di un POI compaiono solo se sono nel file da cui l'app lo legge: `pois.geojson` se il POI
si apre dalla mappa, il JSON della traccia se si apre da una traccia. Quindi lì non si vedono.

Sul database Geohub locale (copia con `ec_media` aggiornati fino al 2025-08-26) la causa è
confermata: delle immagini dei POI dell'app arrivano solo quelle usate anche da una traccia. I
numeri delle gallerie coincidono con il collaudo (124 su 125); quelli delle copertine no (116
mancanti secondo la selezione contro 95 del collaudo), differenza che la copia vecchia non permette
di spiegare.

## Punto di partenza

- `ImportAppJob::resolveEntityImportQuery()` accoda la dipendenza `ec_media` senza condizioni, con
  `app_user_id`; i POI invece si importano filtrando gli `ec_pois` per `user_id` dell'utente
  dell'app (ramo `default`).
- `GeohubImportService::getGeohubIdsToImport()`, senza condizioni e con `app_user_id`, passa a
  `getEcMediaIdsForApp()`, che mette insieme tre gruppi: le copertine delle tracce dell'utente
  dell'app, le copertine delle tracce nei layer dell'app, e la galleria (pivot `ec_media_ec_track`)
  delle tracce con copertina. Non legge mai `ec_pois.feature_image` né la pivot `ec_media_ec_poi`.
- Se nessuna traccia dell'app ha una copertina, `getEcMediaIdsForApp()` esce subito restituendo una
  lista vuota.
- Per ogni media importato, `EcMediaImportService::findEcMediaRelatedModels()` cerca già dove è
  usato, POI compresi (`feature_image` e `ec_media_ec_poi`), e lo collega a ogni modello trovato.
  Per questo i pochi media dei POI che una traccia usa anche lei arrivano.
- `EcMediaImportService::processEcMediaImport()` aggiorna invece di riscaricare un media che sul
  modello esiste già con lo stesso `geohub_id`.
- Sulla selezione dei media non c'è nessun test. In `tests/Concerns/` esiste l'impianto per simulare
  le tabelle Geohub sul database locale (`SharesGeohubConnectionWithLocal`,
  `SimulatesGeohubMediaSchema`), ma `SimulatesGeohubMediaSchema` simula solo la parte delle tracce:
  non aggiunge `feature_image` a `ec_pois` e non crea `ec_media_ec_poi`.

## Requisiti

- <a id="r1"></a>**R1** — Importando un'app, fra i media selezionati ci sono la copertina e le
  immagini della galleria di ogni POI che l'import porta con l'app (gli `ec_pois` con `user_id`
  dell'utente dell'app).
  - Verifica: [GeohubImportServiceEcMediaIdsForAppTest.php](../../../tests/Feature/Import/GeohubImportServiceEcMediaIdsForAppTest.php) › `test_cover_and_gallery_of_the_app_pois_are_selected`
- <a id="r2"></a>**R2** — I media dei POI sono selezionati anche quando nessuna traccia dell'app ha
  una copertina.
  - Verifica: [GeohubImportServiceEcMediaIdsForAppTest.php](../../../tests/Feature/Import/GeohubImportServiceEcMediaIdsForAppTest.php) › `test_poi_media_are_selected_when_no_track_has_a_cover`
- <a id="r3"></a>**R3** — I media selezionati per le tracce restano gli stessi di prima.
  - Verifica: [GeohubImportServiceEcMediaIdsForAppTest.php](../../../tests/Feature/Import/GeohubImportServiceEcMediaIdsForAppTest.php) › `test_track_media_are_still_selected`
- <a id="r4"></a>**R4** — Un nuovo import con `--dependencies=ec_media` su un'app già importata
  collega ai POI copertina e galleria che mancavano, senza duplicare i media già presenti.
  - Verifica: a mano — agente su richiesta della dev, 2026-12-16: import in locale dell'app 28 su
    POI già importati senza immagini, poi `--dependencies=ec_media` rilanciato senza doppioni; esito
    e query in [notes.md](notes.md#task-5--prova-in-locale-fa-il-dev)
- <a id="r5"></a>**R5** — Dopo il nuovo import dell'app 28 su maphub dev e la ripubblicazione
  delle sue tracce, ogni POI ha come copertina la stessa immagine di Geohub e, in galleria, tutte le
  immagini che ha su Geohub, sia aperto dalla mappa sia aperto da una traccia; l'ordine della
  galleria non si confronta, perché neanche Geohub ne ha uno. Lo lancia e lo verifica il revisore,
  con i passi scritti nelle note dev del ticket.
  - Non fatto: [da eseguire dopo merge, bump e deploy](notes.md#2026-12-17--verifica-su-maphub-dev-da-eseguire-dopo-il-deploy)

## Rischi

- **Ordine fra il batch dei POI e quello dei media.** `ImportAppJob` mette in coda ogni dipendenza
  come `Bus::batch()` indipendente: in un import da zero il job di un media può girare prima che il
  suo POI esista. In quel caso il job scrive nel log l'errore «No related model found for EC
  Media» e il collegamento salta, ma il job risulta riuscito. Non si corregge qui. Mitigazione: su
  un'app già importata, come l'app 28, il nuovo import si fa con `--dependencies=ec_media`, quando i
  POI esistono già.
  Resta aperto: è nella pagina di conoscenza
  [import-geohub-e-taxonomy.md](../../knowledge/import-geohub-e-taxonomy.md).
- **Errori a vuoto su osm2cai2.** wm-package è montato anche da osm2cai2, e lo script
  `01-import-app-from-geohub.sh` di osm2cai2 importa `ec_media` senza `ec_poi`: dopo la correzione
  selezionerà anche i media dei POI, che non trovano nessun modello. Non salvano nulla, ma ognuno
  scrive un errore «No related model found for EC Media» nel log dei job falliti, dove può
  nascondere gli errori veri dei media delle tracce. La selezione non dipende dalla presenza di
  `ec_poi` fra le dipendenze, perché altrimenti il nuovo import con solo `ec_media` non
  funzionerebbe. Resta aperto: è nella pagina di conoscenza
  [import-geohub-e-taxonomy.md](../../knowledge/import-geohub-e-taxonomy.md).
- **Tassonomie in più nell'import.** `getUsedTaxonomyGeohubIdsForApp()` (lo scoping delle
  tassonomie di oc:8094) riusa `getEcMediaIdsForApp()`: l'import di un'app porta ora anche le
  tassonomie agganciate ai media dei suoi POI. Sul Geohub locale riguarda 7 media di 2 utenti e 6
  temi, per l'app 28 nessuno. È coerente con lo scopo di oc:8094; resta come comportamento
  descritto nella pagina di conoscenza.
- **POI aperti da una traccia.** A fine batch l'import rigenera solo `pois.geojson`. I POI aperti da
  una traccia vengono dal JSON della traccia su wmfe, che l'import non ripubblica: sulla copia Geohub
  locale 108 dei 122 POI dell'app 28 con copertina sono collegati a una traccia. Mitigazione: dopo
  il nuovo import si lancia l'Action «Update Tracks on AWS» sulla scheda dell'App. Resta aperto: è
  nella pagina di conoscenza
  [import-geohub-e-taxonomy.md](../../knowledge/import-geohub-e-taxonomy.md).
- **Il nuovo import riscrive anche l'App.** `--dependencies=ec_media` limita le dipendenze, non
  l'import dell'App: le colonne in comune con Geohub, compresa la home, tornano ai valori di Geohub,
  e sui media già importati si perdono didascalia, autore e credits scritti in Nova. È il
  comportamento di prima del lavoro. Mitigazione: prima del comando si controlla se l'App è stata
  modificata in Nova. Resta aperto: è nella pagina di conoscenza
  [import-geohub-e-taxonomy.md](../../knowledge/import-geohub-e-taxonomy.md).
- **Copertine che potrebbero mancare ancora.** La differenza fra 116 e 95 copertine non è spiegata.
  Se dopo il nuovo import su dev mancano ancora copertine, la causa è un'altra e va aperto un
  ticket con quei numeri. Resta aperto fino alla verifica di [R5](#r5): è nelle note dev del
  ticket oc:8678.

## Out of scope

- I media dei layer (`layers.feature_image` e pivot `ec_media_layer`), esclusi dalla selezione per
  la stessa causa: il collaudo non li ha misurati.
- L'ordine fra i batch dell'import di un'app (vedi Rischi).
- La galleria delle tracce senza copertina: `getTrackIdsFromMediaIds()` trova le tracce partendo
  dalle copertine, quindi una traccia senza copertina perde anche la galleria.
- Il nuovo import su maphub dev: lo fa il revisore, dopo il bump in maphub e il deploy.

## Moduli toccati

- `wm-package`:
  - `src/Services/Import/GeohubImportService.php` (`getEcMediaIdsForApp()`);
  - `src/Jobs/Import/ImportAppJob.php` (solo un commento);
  - `tests/Feature/Import/GeohubImportServiceEcMediaIdsForAppTest.php` (nuovo);
  - `tests/Feature/GeohubImportServiceUsedTaxonomyGeohubIdsForAppTest.php`;
  - `tests/Concerns/SimulatesGeohubMediaSchema.php`;
  - `phpunit.xml.dist`;
  - `CLAUDE.md` (la riga della pagina di conoscenza);
  - `docs/knowledge/import-geohub-e-taxonomy.md`;
  - `docs/features/8678-l-import-da-geohub-non-porta-le-immagini-dei-poi/`.
- `maphub`: solo il bump del submodule, dopo il merge in wm-package.
