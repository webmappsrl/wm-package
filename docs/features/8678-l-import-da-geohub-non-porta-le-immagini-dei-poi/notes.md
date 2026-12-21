> Ticket: oc:8678
> Overview approvata il 2026-12-16 · impronta `c0a9149271b9a1d6ec38097b17adaa38ba034fa0`

# Notes — L'import da Geohub non porta le immagini dei POI

## Modifiche ai requisiti

### 2026-12-17 — La verifica su dev comprende i POI aperti da una traccia
- **Requisito:** [R5](overview.md#r5)
- **Effetto:** modificato
- **Decide:** dev
- **Perché:** emerso dalla review. L'import rigenera `pois.geojson` ma non il JSON delle tracce, da
  cui l'app legge i POI aperti da una traccia: senza ripubblicarle, lì le immagini non si vedono. Il
  nome di chi verifica è sostituito dal ruolo.
- **Scartato:** far ripubblicare le tracce all'import a fine batch. L'Action «Update Tracks on AWS»
  esiste già e il limite c'era prima di questo lavoro.
- **Testo nuovo:**
  > Dopo il nuovo import dell'app 28 su maphub dev e la ripubblicazione
  > delle sue tracce, ogni POI ha come copertina la stessa immagine di Geohub e, in galleria, tutte le
  > immagini che ha su Geohub, sia aperto dalla mappa sia aperto da una traccia; l'ordine della
  > galleria non si confronta, perché neanche Geohub ne ha uno. Lo lancia e lo verifica il revisore,
  > con i passi scritti nelle note dev del ticket.

### 2026-12-17 — Verifica su maphub dev da eseguire dopo il deploy
- **Requisito:** [R5](overview.md#r5)
- **Effetto:** non fatto
- **Decide:** dev
- **Perché:** si può eseguire solo dopo il merge, il bump in maphub e il deploy su dev. Quando è
  fatta si aggiunge una voce «fatto» e la riga `Verifica` nell'overview.

## Divergenze dal piano, task per task

### Task 4 — La selezione prende anche i media dei POI

2026-12-16. Oltre ai commenti di `GeohubImportService` previsti dal piano, è cambiato anche il
commento di `ImportAppJob::resolveEntityImportQuery()` sul caso `ec_media` («importiamo i media
associati ai track dell'app»), che dopo la correzione non era più vero. Solo commento, nessun
codice.

### Task 5 — Prova in locale (fa il dev)

2026-12-16. Due differenze dal piano:

- **Chi l'ha eseguita:** l'agente, su richiesta esplicita della dev («vai fai tu»), non la dev.
  L'esito è nella voce «Prova in locale (Task 5): esito» fra le Decisioni.
- **I numeri attesi:** il piano si aspettava per il POI 2366 «una copertina e 21 immagini» e per
  il 2365 «una copertina e un'immagine», cioè 22 e 2 media. Sono 21 e 1, ed è giusto: su Geohub la
  copertina di entrambi è anche nella loro galleria, e `EcMediaImportService::findEcMediaRelatedModels()`
  non aggiunge alla galleria un media che è già copertina dello stesso modello.

Le query che hanno prodotto i numeri, per ripeterle su dev cambiando l'id dell'app Maphub (in
locale 262) e, su Geohub, l'id del POI:

Maphub: media di un POI (totale e copertina):

```sql
SELECT p.properties->>'geohub_id', count(m.*), count(*) FILTER (WHERE m.order_column = 0)
FROM ec_pois p
LEFT JOIN media m ON m.model_type = 'App\Models\EcPoi' AND m.model_id = p.id
WHERE p.app_id = 262 AND p.properties->>'geohub_id' IN ('2365', '2366')
GROUP BY 1;
```

Maphub: POI dell'app con copertina, e media dei POI dell'app:

```sql
SELECT count(DISTINCT model_id) FILTER (WHERE order_column = 0), count(*)
FROM media
WHERE model_type = 'App\Models\EcPoi' AND model_id IN (SELECT id FROM ec_pois WHERE app_id = 262);
```

Maphub: modelli con due media dello stesso geohub_id (doppioni):

```sql
SELECT model_type, model_id, custom_properties->>'geohub_id', count(*)
FROM media GROUP BY 1, 2, 3 HAVING count(*) > 1;
```

Geohub: copertina e immagini distinte di un POI:

```sql
SELECT p.id, p.feature_image, count(mp.*) AS gallery,
       count(DISTINCT mp.ec_media_id) FILTER (WHERE mp.ec_media_id <> p.feature_image)
         + (p.feature_image IS NOT NULL)::int AS distinct_images
FROM ec_pois p LEFT JOIN ec_media_ec_poi mp ON mp.ec_poi_id = p.id
WHERE p.id IN (2365, 2366) GROUP BY p.id, p.feature_image;
```

Geohub: POI dell'utente dell'app con copertina (app 28: user_id 19839):

```sql
SELECT count(*) FILTER (WHERE feature_image IS NOT NULL), count(*) FROM ec_pois WHERE user_id = 19839;
```

## Bug trovati

### 2026-12-16 — `ImportAppJobFinalizeTest` fallisce già prima del lavoro
- Lanciato dallo shard (`docker exec php-maphub vendor/bin/pest wm-package/tests/Feature/Import/ImportAppJobFinalizeTest.php`),
  fallisce 5 test su 5 con «Target class [config] does not exist» e faker «Unknown format
  "company"», anche con `GeohubImportService.php` riportato alla versione di `develop`. Non dipende
  da questo lavoro; i test di `ImportAppJobConfigRefreshBatchesTest`, `ImportAppJobPropertiesMergeTest`,
  `ImportAppJobTilesTest` e `ImportAppJobWritesPropertiesTest` usano invece il `TestCase` del
  package e dallo shard non girano per costruzione.

## Decisioni

### 2026-12-16 — Branch da `origin/develop`, non dal puntatore di maphub
- Il branch del ticket in wm-package nasce da `origin/develop` (`5cf63054`), mentre maphub punta a
  `2b81228d`. I tre commit in mezzo (oc:9093, oc:9149, oc:9159) non toccano import, `tests/Concerns`
  né `phpunit.xml.dist`.
- **Scartato:** partire da `2b81228d`, perché la PR porterebbe conflitti con `develop`.

### 2026-12-16 — L'app 28 non è importata in locale
- In locale ci sono solo le app 148, 3, 2 e 1: la prova del Task 5 parte dall'import completo
  dell'app 28, poi il nuovo import con `--dependencies=ec_media`.

### 2026-12-16 — Prova in locale (Task 5): esito
- Ambiente: Geohub locale (copia con `ec_media` fino al 2025-08-26), maphub locale con il branch
  del ticket. Per far partire l'import è stato creato e avviato `minio-maphub` (non esisteva, e
  senza MinIO tracce e media non si salvano) ed è stata cancellata una cache delle route vecchia
  (`bootstrap/cache/routes-v7.php` dell'8 giugno), che mandava in errore la detail view della
  Resource `App`.
- Import completo dell'app 28 (in locale diventa l'app 262): batch `ec_media` di 908 job, 0
  falliti; media creati 907 su POI, 41 su tracce, 6 su layer. La selezione prima della correzione,
  calcolata sulla stessa copia il 15/12, era di 39 media.
- POI 2366: 21 media, 1 con `order_column = 0`; su Geohub copertina più 21 in galleria, con la
  copertina fra le 21, quindi 21 immagini distinte. POI 2365: 1 media, la copertina; su Geohub
  copertina e galleria sono la stessa immagine. POI con copertina: 122 su Maphub, 122 su Geohub.
- Nuovo import con `--dependencies=ec_media`: batch di 908 job, 0 falliti, 945 media aggiornati.
  Media dei POI dell'app 907 prima e dopo, media totali 982 prima e dopo, POI 2366 e 2365 invariati.
  Nessun modello ha due media con lo stesso `geohub_id` (l'unico gruppo doppio è l'App 2, con 8
  immagini caricate a mano ad aprile e maggio 2026, senza `geohub_id`).
- Verifica a mano di [R1](overview.md#r1) e [R4](overview.md#r4): eseguita dall'agente su richiesta
  della dev, conteggi controllabili sul database locale con le query della divergenza del Task 5.
- I POI dell'app 262 sono nati alle 13:55-13:56 (primo import, fermato senza MinIO) e i loro 907
  media alle 14:23-14:33: la prova copre quindi anche il caso di dev, POI già importati senza
  immagini che le ricevono; il secondo import copre i media già presenti, aggiornati senza doppioni.

### 2026-12-16 — Anche le tassonomie dei media dei POI entrano nell'import
- `GeohubImportService::getUsedTaxonomyGeohubIdsForApp()` (lo scoping delle tassonomie di
  oc:8094) usa `getEcMediaIdsForApp()` per sapere quali media dell'app considerare: dopo la
  correzione l'import di un'app porta anche le tassonomie agganciate ai media dei suoi POI.
- Impatto sul Geohub locale: 7 media di POI hanno un `taxonomy_theme` e non sono usati da nessuna
  traccia, su 2 utenti e 6 temi; per l'app 28 sono 0. È coerente con lo scopo di oc:8094 (importare
  le tassonomie usate da ciò che l'app importa), quindi non si cambia; alla chiusura va nei Rischi
  dell'overview.
- Emerso dalla review del 2026-12-16, prima del primo commit.

### 2026-12-17 — Correzioni della review sulla PR
- `getEcMediaIdsForApp()` legge id e copertina dei POI con una query sola invece di due: la selezione
  non cambia.
- Test nuovo sullo scoping delle tassonomie, `test_themes_used_by_the_ec_media_of_an_app_poi_are_included`:
  l'effetto descritto nella voce precedente non era coperto.
- Nella prova in locale i media aggiornati dal secondo import sono 945, mentre quelli collegati a POI
  e tracce erano 948 (907 + 41; i 6 sui layer non vengono da questa selezione). I 3 di differenza non
  sono spiegati. «0 falliti» non li esclude, perché `ImportEcMediaJob` cattura le eccezioni: nella
  verifica su dev va guardato anche il log `wm-package-failed-jobs`.

### 2026-12-17 — Seconda prova in locale, dalla situazione di dev
- Ambiente: database di maphub ripristinato dal dump di produzione del 2026-12-16, copia Geohub con
  contenuti fino al 2026-08-17. App 28 importata senza `ec_media` e tracce pubblicate, poi
  `--dependencies=ec_media`: si parte da 0 immagini sui POI, come su dev.
- Primo import, 908 media selezionati: 902 immagini su 907 sui POI e 39 su 41 sulle tracce. Le 7
  mancanti sono errori di rete e di accesso al disco su una macchina sovraccarica, scritti solo nel
  log dei job falliti. Rilanciando lo stesso comando sono arrivate tutte, senza doppioni.
- Confronto con Geohub dopo il secondo import: 907 coppie POI-immagine su 907, con la stessa
  copertina; 122 POI con copertina. Realizza [R4](overview.md#r4).
- `pois.geojson`: da 0 a 126 POI con immagini, rigenerato a fine batch dopo le conversioni in coda.
- JSON delle tracce: dopo l'import 0 POI collegati con immagini su 165; dopo averle ripubblicate con
  `UpdateEcTrackAwsJob`, il job dell'Action «Update Tracks on AWS», 135 su 165.

## Follow-up

### 2026-12-17 — Emersi dalla review, non corretti qui
- L'import non ripubblica il JSON delle tracce dopo i media: oggi serve l'Action a mano.
- `ImportEcMediaJob` non ritenta quando il POI non esiste ancora, come fa invece `ImportUgcMediaJob`:
  in un import da zero un'immagine può perdersi.
- La copertina dei layer (`layers.feature_image`) e la loro galleria restano fuori dalla selezione.
