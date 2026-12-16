> Ticket: oc:9141
> Stato: chiusa il 2026-12-16 · approvata il 2026-12-16

# finfo_file() su certe foto fa fallire la scrittura del GeoJSON e le miniature

## Cosa cambia

Le conversion di una foto JPEG il cui Exif fa fallire libmagic vanno a termine su ogni shard,
qualunque versione di `spatie/image` abbia risolto Composer. Prima di questo lavoro fallivano con un
`ErrorException` e la foto resta senza nessuna miniatura.

La parte del ticket sul GeoJSON delle tracce è solo nello shard forestas e non tocca il package.

## Perché

In `spatie/image` fino alla 3.9.9, `GdDriver::setExif()` chiama `finfo_file()` senza `@`. Su
certe foto valide (in produzione su forestas: una Xiaomi MI 9 e una Nikon D200) libmagic emette
un warning — `Failed identify data … name use count (50) exceeded` — che il gestore degli errori
di Laravel trasforma in `ErrorException`: `PerformConversionsJob` fallisce e la foto resta senza
conversion.

spatie/image 3.9.10 corregge il caso (#337), ma dalla 3.9.9 richiede PHP `^8.4`, mentre il
package dichiara `"php": ">8.1"` e ha consumer su PHP più vecchi: imporre la versione dal
`composer.json` del package romperebbe quegli shard e la CI del package (PHPStan su 8.2, test su
8.3 e 8.4). La correzione quindi deve funzionare con qualunque versione di `spatie/image`.

## Punto di partenza

- `composer.json`: `spatie/laravel-medialibrary` `^11.12`, che accetta `spatie/image` `^3.3.2`;
  `spatie/image` non è dichiarato.
- `config/wm-media-library.php` sovrascrive `media_model`, `disk_name`, `path_generator`,
  `queue_conversions_after_database_commit` e `max_file_size`; nessuna personalizzazione delle
  conversion.
- Le conversion passano tutte da `Spatie\MediaLibrary\Conversions\FileManipulator`, risolto dal
  container: `PerformConversionsJob::handle(FileManipulator $fileManipulator)`,
  `app(FileManipulator::class)` in `MediaCollections/Filesystem.php` e in `MediaObserver`.
- In `spatie/image` 3.9.4, quando `finfo_file()` restituisce `false`, `setExif()` esce senza
  leggere l'Exif (`! is_string($info)`): l'immagine si carica e si converte, senza rotazione
  automatica.

## Requisiti

- <a id="r1"></a>**R1** — Una foto JPEG il cui Exif fa fallire libmagic ottiene tutte le sue
  conversion, sia con `spatie/image` anteriore alla 3.9.10 sia con una successiva.
  - Verifica: [FinfoTolerantConversionsTest.php](../../../tests/Feature/Media/FinfoTolerantConversionsTest.php) › `generates every conversion of a photo whose exif breaks libmagic`
- <a id="r2"></a>**R2** — Solo quel warning viene ignorato, riconosciuto dal livello `E_WARNING` e
  dall'inizio del messaggio `finfo_file(): Failed identify data`. Ogni altro warning o errore
  durante le conversion viene inoltrato al gestore che c'era prima, quello di Laravel, e arriva
  come oggi: un warning diverso diventa ancora `ErrorException` e fa fallire la conversion.
  - Verifica: [FinfoTolerantConversionsTest.php](../../../tests/Feature/Media/FinfoTolerantConversionsTest.php) › `forwards other warnings to laravel`
- <a id="r3"></a>**R3** — Il gestore degli errori di PHP torna quello di prima al termine delle
  conversion, anche quando una conversion lancia un'eccezione.
  - Verifica: [FinfoTolerantConversionsTest.php](../../../tests/Feature/Media/FinfoTolerantConversionsTest.php) › `restores the previous error handler when a conversion throws`
- <a id="r4"></a>**R4** — La correzione vale per le conversion in coda (`PerformConversionsJob`) e
  per quelle sincrone (observer, `Filesystem`, comandi di medialibrary). Le responsive images
  (`GenerateResponsiveImagesJob`) ne restano fuori: né il package né forestas le usano.
  - Verifica: [FinfoTolerantConversionsTest.php](../../../tests/Feature/Media/FinfoTolerantConversionsTest.php) › `tolerates the warning in synchronous conversions`
- <a id="r5"></a>**R5** — Il package non aggiunge requisiti a `composer.json` e resta compatibile
  con PHP `>8.1`.
  - Verifica: [composer.json](../../../composer.json) › `"php": ">8.1"`
- <a id="r6"></a>**R6** — La pagina di conoscenza sui media spiega a uno shard come riconoscere le
  foto colpite prima della correzione, come trovarne gli id e come rigenerarle.
  - Verifica: [media-e-avatar.md](../../knowledge/media-e-avatar.md) › `Foto che non generano le miniature (finfo)`

## Rischi

Quelli rimasti aperti stanno nella pagina di conoscenza sui media, sezione «Foto che non generano
le miniature (finfo)», ai punti «Rotazione» e «Limiti della correzione»: la rotazione persa con
`spatie/image` anteriore alla 3.9.10, il filtro sul testo del messaggio, uno shard con un suo
`FileManipulator`, la firma di `performConversions()`. Il rischio di un test che non prova niente
è superato: con la riga di registrazione tolta i test falliscono su `GdDriver.php:592`, e dove
libmagic non riproduce il warning vengono saltati con il motivo.

## Out of scope

- La deduplicazione di `UpdateEcTrackAwsJob`, che per decisione del dev vive in forestas.
- Imporre una versione minima di `spatie/image` ai consumer.
- Rigenerare le conversion fallite sugli shard: è un'operazione di ciascuno shard, che
  [R6](#r6) documenta.
- Le responsive images.

## Moduli toccati

- `src/Support/MediaLibrary/FinfoTolerantFileManipulator.php`
- `src/WmPackageServiceProvider.php`
- `tests/Feature/Media/FinfoTolerantConversionsTest.php`
- `tests/fixtures/exif-fileinfo-limit.jpg`
- `docs/knowledge/media-e-avatar.md`
- `docs/features/9141-finfo-file-su-certe-foto-fa-fallire-la-scrittura-del-geojson-e-le-miniature/`
