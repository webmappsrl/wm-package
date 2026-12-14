> Ticket: oc:9093
> Stato: in approvazione

# Cancellare un media lascia su disco le sue conversioni — Piano

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development
> (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use
> checkbox (`- [ ]`) syntax for tracking.

**Goal:** `$media->delete()` toglie dal bucket tutti i file del media, conversioni comprese, e
non solo l'originale.

**Architecture:** `WmfePathGenerator` costruisce i path con uno slash iniziale, ereditato da
`StorageService::getShardBasePath()`. Spatie confronta i path che il generator produce con quelli
che `Storage::allFiles()` restituisce, e questi ultimi non hanno lo slash: l'`array_intersect` è
sempre vuoto e le conversioni non vengono mai cancellate. Si toglie lo slash nel solo path
generator dei media. Lo storage non se ne accorge — in scrittura lo toglie già
`PathPrefixer::prefixPath`, nell'URL lo toglie `concatPathToUrl` — quindi file esistenti e URL
pubblici non cambiano.

**Tech Stack:** PHP 8.4, Laravel 12, `spatie/laravel-medialibrary`, Flysystem S3 su MinIO, Pest.

**Spec:** [overview.md](overview.md)

## Global Constraints

- Commit con scope `fix(oc:9093): …`, messaggi in italiano.
- Identificatori in inglese, commenti e docblock in italiano.
- PHP minimo del package: `>8.1` — niente costanti nei trait.
- Nessun commit durante l'esecuzione: il primo lo fa il dev.

## Review Focus

- Un media il cui `conversions_disk` è diverso dal `disk`: `DefaultFileRemover` ripete la pulizia
  sui due dischi, entrambi passano dallo stesso generator.
- Un media senza conversioni generate: la cartella deve sparire lo stesso.
- Un media il cui `file_name` contiene caratteri codificati (`%20`, accenti): il confronto
  dell'originale avviene sul basename e non deve rompersi.
- Le responsive images, che usano `getPathForResponsiveImages()` e hanno lo stesso difetto.
- Un path generator chiamato per un media con `app_id` nullo, dove il prefisso è `/<shard>/`
  senza id dell'app.

---

### Task 1: Il path dei media non comincia con lo slash

**Files:**
- Modify: `src/Support/PathGenerator/WmfePathGenerator.php`
- Test: `tests/Feature/Media/MediaFileRemovalTest.php` (create)

**Interfaces:**
- Consumes: `StorageService::getShardBasePath(?int $appId)`, che continua a restituire il
  prefisso con lo slash iniziale e non va toccato: lo usano altri 13 call site.
- Produces: `WmfePathGenerator::getBasePath()` restituisce `"<shard>/<app_id>/media/<id>/"`,
  senza slash iniziale. Lo usano `getPath()`, `getPathForConversions()` e
  `getPathForResponsiveImages()` della classe base.

- [ ] **Step 1: Write the failing test**

```php
it('cancella anche le conversioni quando il media viene cancellato', function () {
    Storage::fake('wmfe');

    $track = EcTrack::factory()->create();
    $media = $track->addMedia(UploadedFile::fake()->image('foto.jpg'))
        ->toMediaCollection('default', 'wmfe');

    $disk = Storage::disk('wmfe');
    $disk->put($media->getPathRelativeToRoot('thumbnail_150_150'), 'conversione');

    $directory = rtrim(PathGeneratorFactory::create($media)->getPath($media), '/');
    expect($disk->allFiles($directory))->toHaveCount(2);

    $media->delete();

    expect($disk->allFiles($directory))->toBeEmpty();
});

it('il path del media non comincia con lo slash', function () {
    $track = EcTrack::factory()->create();
    $media = $track->addMedia(UploadedFile::fake()->image('foto.jpg'))
        ->toMediaCollection('default', 'wmfe');

    expect($media->getPathRelativeToRoot())->not->toStartWith('/')
        ->and($media->getPathRelativeToRoot())->toStartWith(config('wm-package.shard_name').'/');
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker exec php-forestas bash -c "cd /var/www/html/forestas/wm-package && vendor/bin/pest tests/Feature/Media/MediaFileRemovalTest.php"`
Expected: FAIL — il primo test trova ancora la conversione nella cartella, il secondo trova il path che comincia con `/`.

- [ ] **Step 3: Togliere lo slash iniziale in `WmfePathGenerator::getBasePath()`**

Il metodo continua a comporre `$shardPrefix.'media/'.parent::getBasePath($media)`; il prefisso
va ripulito con `ltrim($shardPrefix, '/')`. Non toccare `StorageService::getShardBasePath()`:
gli altri suoi usi funzionano e non c'entrano con questo difetto. Nel docblock del metodo
spiegare perché lo slash non ci deve essere, citando il confronto di `DefaultFileRemover`.

- [ ] **Step 4: Run test to verify it passes**

Run: lo stesso comando dello Step 2
Expected: PASS, entrambi i test.

- [ ] **Step 5: Verificare che gli URL non siano cambiati**

Run: `docker exec php-forestas bash -c "cd /var/www/html/forestas/wm-package && vendor/bin/pest tests/Feature/Media"`
Expected: PASS — i test dei credits e degli avatar passano dagli stessi URL.

- [ ] **Step 6: Commit** (lo fa il dev, non l'implementatore)

```bash
git add tests/Feature/Media/MediaFileRemovalTest.php src/Support/PathGenerator/WmfePathGenerator.php
git commit -m "fix(oc:9093): il path dei media senza slash iniziale, così la cancellazione porta via le conversioni"
```
