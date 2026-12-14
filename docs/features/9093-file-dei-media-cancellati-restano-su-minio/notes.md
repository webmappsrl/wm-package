> Ticket: oc:9093

# Note di lavorazione

**Impronta dell'overview approvata:** `ba57e807fe243f979ed9d156c142be4f4c4c4b49`

## Modifiche ai requisiti

Nessuna.

## Divergenze dal piano

Nessuna.

## Decisioni

- **Lo slash si toglie nel path generator dei media, non in `StorageService::getShardBasePath()`.**
  Quel metodo ha altri 13 call site che funzionano e non c'entrano con questo difetto.
- **La prova della causa è stata fatta su MinIO locale**: aggiunto un media a una EcTrack, creata
  a mano la thumbnail in `conversions/`, poi `$media->delete()`. L'originale è sparito, la
  conversione è rimasta, la riga `media` era cancellata. Verificato anche che togliere lo slash
  non cambia né le chiavi degli oggetti già scritti né gli URL pubblici: `PathPrefixer::prefixPath`
  lo toglie già in scrittura e `concatPathToUrl` lo toglie nell'URL.

## Bug trovati

- `DefaultFileRemover::removeFromConversionsDirectory()` fa `array_intersect` fra i path di
  `allFiles()`, senza slash iniziale, e `getPathRelativeToRoot($conversion)`, con lo slash:
  l'intersezione è sempre vuota. Stesso difetto in `removeFromResponsiveImagesDirectory()`.
  L'originale invece viene cancellato perché `removeFromMediaDirectory()` confronta il basename.

## Follow-up

- **Gli altri shard che montano il package hanno lo stesso accumulo di file orfani**, ma lo
  strumento per toglierli è stato scritto in forestas, dove serviva: se emerge altrove, va
  portato qui.
