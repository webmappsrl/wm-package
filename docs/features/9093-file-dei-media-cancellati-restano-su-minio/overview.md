> Ticket: oc:9093
> Stato: in approvazione

# Cancellare un media lascia su disco le sue conversioni

## Cosa cambia

Cancellare un media porta via dal disco tutti i suoi file, conversioni comprese, e non solo
l'originale. Oggi le 12 thumbnail di ogni media cancellato restano sul bucket per sempre, insieme
alla cartella che le contiene.

La modifica vale per ogni shard che monta il package: il difetto non dipende da chi cancella il
media né da come è stato creato.

## Perché

Su Forestas l'accumulo ha riempito il disco di UAT fino al 91%, mandando Elasticsearch in stato
`red` e facendo fallire il salvataggio delle tracce in Nova (oc:9093). Lì il moltiplicatore era
l'import da Sardegna Sentieri, che cancella e ricrea migliaia di media a notte, e la sua parte si
corregge nello shard. Ma il difetto è del package e si manifesta ovunque, anche senza import: un
logo di layer sostituito in Nova, l'icona di un termine cambiata, un allegato di un'istanza del
Catasto Sentieri cancellato lasciano i loro file esattamente allo stesso modo.

## Punto di partenza

`WmfePathGenerator::getBasePath()`
([src/Support/PathGenerator/WmfePathGenerator.php](../../../src/Support/PathGenerator/WmfePathGenerator.php))
antepone al path il prefisso dello shard, che `StorageService::getShardBasePath()`
([src/Services/StorageService.php:641](../../../src/Services/StorageService.php)) costruisce
**aprendolo con uno slash**: `/forestas/1/`. I path dei media risultano quindi
`/forestas/1/media/75310/` e `$media->getPathRelativeToRoot('thumbnail_150_150')` restituisce
`/forestas/1/media/75310/conversions/....jpg`.

`Storage::allFiles()` restituisce invece i path **senza** slash iniziale: lo toglie il
`PathPrefixer` di Flysystem, su MinIO come su disco locale. In
`DefaultFileRemover::removeFromConversionsDirectory()` (Spatie) le due liste vengono confrontate
con `array_intersect`: non coincidono mai, l'intersezione è vuota, nessuna conversione viene
cancellata. Subito dopo, `if (! allFiles($directory)) deleteDirectory($directory)` non scatta,
perché la cartella non è vuota. Lo stesso vale per `removeFromResponsiveImagesDirectory()`.

Il file originale invece sparisce, perché `removeFromMediaDirectory()` confronta solo il basename
(`Str::afterLast($path, '/')`), che lo slash non tocca. È il motivo per cui il difetto non si era
mai notato: la foto scompare davvero, restano le sue miniature.

Lo slash iniziale **non arriva mai allo storage**: in scrittura lo toglie
`PathPrefixer::prefixPath`, nell'URL lo toglie `concatPathToUrl` con un `ltrim`. Verificato su
MinIO: scrivendo `/forestas/__prova/a.txt` la chiave nel bucket è `forestas/__prova/a.txt` e l'URL
esce senza doppio slash. Esiste solo dentro PHP, dove rompe quel confronto.

Non esistono oggi test su `WmfePathGenerator` né sul percorso di cancellazione dei media.

## Requisiti

- <a id="r1"></a>**R1** — Cancellare un media toglie dal disco tutti i suoi file: l'originale, le
  conversioni, le responsive images, e la cartella che li conteneva.
- <a id="r2"></a>**R2** — I file già scritti restano raggiungibili e gli URL pubblici dei media non
  cambiano: la correzione non sposta nulla sul bucket e non invalida i link già in giro.

## Rischi

- **La cancellazione diventa più costosa**: ogni `$media->delete()` passa da un oggetto a tredici
  più la directory. Nessun dato dice che MinIO sia così lento da far sforare i job che cancellano
  media in massa, ma è il punto da guardare se un job di import comincia a sforare il timeout.
- **Un errore qui non si ripara tornando indietro**: i file cancellati non tornano e le
  conversioni perse non si rigenerano da sole, perché non esiste un command che le rifaccia.
  La correzione va quindi provata con un test che cancella davvero su un disco finto.
- **Gli altri shard hanno lo stesso arretrato** e restano senza strumento per toglierlo: il
  command di pulizia vive in Forestas. Il difetto smette di crescere ovunque, i file già lasciati
  restano finché qualcuno non li toglie.

## Out of scope

- **La pulizia dei file già rimasti sul bucket**: la fa un command nello shard, perché l'arretrato
  è un dato di ciascun ambiente e non del package — vedi
  [forestas/docs/features/9093-file-dei-media-cancellati-restano-su-minio/](../../../../docs/features/9093-file-dei-media-cancellati-restano-su-minio/overview.md).
- **Lo slash iniziale di `getShardBasePath()` negli altri suoi usi** (config.json, tracks, pbf,
  layers, elevation charts, files dei modelli): sono 13 call site che oggi funzionano, e toccarli
  non serve a questo difetto.

## Moduli toccati

Previsti, tutti in questo repo:

- `src/Support/PathGenerator/WmfePathGenerator.php` — il path senza slash iniziale
- `tests/Feature/Media/` — il test che prova la cancellazione dei file
