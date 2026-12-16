> Ticket: oc:9141
> Stato: seguito, con 2 divergenze annotate in notes.md

# Conversion tolleranti al warning di finfo — piano di implementazione (wm-package)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** le conversion di una foto il cui Exif fa fallire libmagic vanno a termine su ogni shard, con qualunque versione di `spatie/image`.

**Architecture:** una sottoclasse di `Spatie\MediaLibrary\Conversions\FileManipulator` sovrascrive solo `performConversions()`: per la durata della chiamata installa un gestore degli errori che ignora il warning `finfo_file(): Failed identify data` e inoltra tutto il resto al gestore precedente, poi lo ripristina in `finally`. Il package la registra nel container al posto di quella di medialibrary: il job in coda la riceve per injection, le conversion sincrone con `app(FileManipulator::class)`.

**Tech Stack:** Laravel 12, spatie/laravel-medialibrary 11.21.0, spatie/image 3.x (3.9.4 nello shard di sviluppo), Pest.

**Spec:** [overview.md](overview.md)

## Global Constraints

- Nessun requisito nuovo in `composer.json`; codice compatibile con PHP `>8.1` ([R5](overview.md#r5)): niente `const` nei trait, niente sintassi 8.2+.
- Warning ignorato: solo `E_WARNING` il cui messaggio inizia con `finfo_file(): Failed identify data` ([R2](overview.md#r2)).
- Ogni altro errore va al gestore precedente salvato, **mai** `return false` ([R2](overview.md#r2)).
- Responsive images fuori scope ([R4](overview.md#r4)).
- Identificatori in inglese, commenti e docblock in italiano.
- **Nessun commit, `git add` o push durante l'esecuzione**: i comandi git sotto sono istruzioni per il dev.
- **Test**: la suite del package usa il DB `wm_package` (`phpunit.xml.dist`); lanciarla da `wm-package/` dentro `php-forestas`, solo dopo aver verificato che quel DB esista. Mai `phpunit.xml` locale senza le righe `DB_*`.

## Review Focus

1. Un warning diverso dentro una conversion (GD, scrittura su disco) deve ancora far fallire la conversion — coperto dal test `forwards other warnings to laravel` (Task 1).
2. Un'eccezione in una conversion non deve lasciare installato il nostro gestore — test `restores the previous error handler when a conversion throws` (Task 1).
3. Con `spatie/image` ≥ 3.9.10 (`@finfo_file`) il gestore riceve comunque il warning: deve ignorarlo senza effetti — coperto dallo stesso filtro, nessun ramo dedicato.
4. Un ambiente dove la libmagic non emette il warning: il test deve risultare *skipped* con motivo, non verde — precondizione in `beforeEach` (Task 1).
5. Conversion sincrone (fuori dal job) — test `tolerates the warning in synchronous conversions` (Task 1).

---

### Task 1: `FinfoTolerantFileManipulator` e registrazione nel container

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-1-finfotolerantfilemanipulator-e-registrazione-nel-container)

Realizza [R1](overview.md#r1), [R2](overview.md#r2), [R3](overview.md#r3), [R4](overview.md#r4), [R5](overview.md#r5).

**Files:**
- Create: `src/Support/MediaLibrary/FinfoTolerantFileManipulator.php`
- Modify: `src/WmPackageServiceProvider.php` (`register()`, riga 78)
- Create: `tests/fixtures/exif-fileinfo-limit.jpg` — copiata da `spatie/image` tag `3.9.10`, `tests/TestSupport/testFiles/exif-fileinfo-limit.jpg` (licenza MIT; 1572 byte; `orientation=upper-right`)
- Test: `tests/Feature/Media/FinfoTolerantConversionsTest.php`

**Interfaces:**
- Produces: `Wm\WmPackage\Support\MediaLibrary\FinfoTolerantFileManipulator extends Spatie\MediaLibrary\Conversions\FileManipulator`
  - `public const IGNORED_WARNING_PREFIX = 'finfo_file(): Failed identify data';`
  - `public function performConversions(ConversionCollection $conversions, Media $media, bool $onlyMissing = false): self` — stessa firma di medialibrary 11.21.0 (`FileManipulator.php:45`)
- Binding: `$this->app->bind(FileManipulator::class, FinfoTolerantFileManipulator::class)` in `register()`.

- [ ] **Step 1: Copiare la foto di prova**

```bash
gh api 'repos/spatie/image/contents/tests/TestSupport/testFiles/exif-fileinfo-limit.jpg?ref=3.9.10' --jq .download_url | xargs curl -sL -o tests/fixtures/exif-fileinfo-limit.jpg
```
Atteso: file da 1572 byte.

- [ ] **Step 2: Scrivere i test (falliscono)**

`tests/Feature/Media/FinfoTolerantConversionsTest.php`, `uses(DatabaseTransactions::class)`, `Storage::fake('wmfe')`. Helper:
- `fixturePhoto(): string` → percorso di `tests/fixtures/exif-fileinfo-limit.jpg`;
- `provokeFinfoWarning(): void` → `Event::listen(ConversionWillStartEvent::class, fn () => finfo_file(finfo_open(FILEINFO_RAW), fixturePhoto()))` (senza `@`: è il warning vero, emesso dentro `performConversions()` qualunque sia la versione di spatie/image);
- `currentErrorHandler(): ?callable` → `set_error_handler(fn () => false)` + `restore_error_handler()`, restituisce il valore letto.

`beforeEach` con la precondizione: `@finfo_file(finfo_open(FILEINFO_RAW), fixturePhoto())`; se `error_get_last()['message']` non inizia con `IGNORED_WARNING_PREFIX`, `$this->markTestSkipped('La libmagic di questo PHP non emette il warning su exif-fileinfo-limit.jpg')`; poi `error_clear_last()`.

Test:
- `resolves the tolerant file manipulator from the container` → `expect(app(FileManipulator::class))->toBeInstanceOf(FinfoTolerantFileManipulator::class)`.
- `generates every conversion of a photo whose exif breaks libmagic` → `provokeFinfoWarning()`; `EcTrack` da factory (`createQuietly`, `App` da factory come in `MediaFileRemovalTest`) e `addMedia(fixturePhoto())->preservingOriginal()->toMediaCollection('default')` (coda `sync`: passa dal `PerformConversionsJob`); `expect(array_filter($media->fresh()->generated_conversions))->toHaveCount(count(MediaService::make()->getThumbnailSizes()))`.
- `tolerates the warning in synchronous conversions` → media come sopra, poi `provokeFinfoWarning()` e `app(FileManipulator::class)->performConversions(ConversionCollection::createForMedia($media), $media)` non lancia.
- `forwards other warnings to laravel` → listener su `ConversionWillStartEvent` che chiama `file_get_contents('/nonexistent-'.Str::random())`; `expect(fn () => app(FileManipulator::class)->performConversions(...))->toThrow(ErrorException::class, 'Failed to open stream')`.
- `restores the previous error handler when a conversion throws` → `$before = currentErrorHandler()`; listener che lancia `RuntimeException`; `performConversions()` lancia `RuntimeException`; `expect(currentErrorHandler())->toBe($before)`.

- [ ] **Step 3: Lanciare i test e vederli fallire**

Run: `docker exec php-forestas bash -c "cd wm-package && vendor/bin/pest tests/Feature/Media/FinfoTolerantConversionsTest.php"`
Atteso: FAIL (classe inesistente; `ErrorException: finfo_file(): Failed identify data` negli altri).

- [ ] **Step 4: Implementare la classe e il binding**

Gestore: legge `$previous = set_error_handler(...)`; nella closure (`int $level, string $message, string $file = '', int $line = 0): bool`) restituisce `true` se `$level === E_WARNING && str_starts_with($message, self::IGNORED_WARNING_PREFIX)`, altrimenti restituisce `$previous !== null ? (bool) $previous($level, $message, $file, $line) : false`. `try { return parent::performConversions(...); } finally { restore_error_handler(); }`. Docblock in italiano: perché (oc:9141, spatie/image < 3.9.10 senza `@`, PHP 8.4 richiesto dalla correzione upstream), cosa succede alla rotazione con le versioni vecchie.

- [ ] **Step 5: Lanciare i test e vederli passare**

Run: come allo Step 3. Atteso: 5 PASS (o tutti SKIPPED con il motivo, se la libmagic non riproduce: in quel caso fermarsi e segnalarlo).

- [ ] **Step 6: Suite dei media e PHPStan**

Run: `docker exec php-forestas bash -c "cd wm-package && vendor/bin/pest tests/Feature/Media && vendor/bin/phpstan analyse"`
Atteso: verde, nessun errore nuovo.

- [ ] **Step 7: Commit (istruzione per il dev)**

```bash
git add src/Support/MediaLibrary/FinfoTolerantFileManipulator.php src/WmPackageServiceProvider.php tests/fixtures/exif-fileinfo-limit.jpg tests/Feature/Media/FinfoTolerantConversionsTest.php
git commit -m "fix(oc:9141): le conversion non falliscono piu' sul warning di finfo di certe foto"
```

### Task 2: procedura per le foto già colpite

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-2-procedura-per-le-foto-già-colpite)

Realizza [R6](overview.md#r6).

**Files:**
- Modify: `docs/knowledge/media-e-avatar.md` — nuova sottosezione in «Stato attuale»

- [ ] **Step 1: Scrivere la sottosezione** «Foto che non generano le miniature (finfo)»: sintomo (`ErrorException: finfo_file(): Failed identify data … name use count (50) exceeded` in `failed_jobs`, job `PerformConversionsJob`); cosa fa la correzione e cosa no (le foto già fallite restano senza conversion); come trovare gli id (payload dei `PerformConversionsJob` falliti con quel messaggio, oppure media immagine con `generated_conversions` vuoto); `php artisan media-library:regenerate --ids=<id,…>`; con spatie/image < 3.9.10 quelle foto non vengono ruotate dall'Exif. Riga `(oc:9141)`.

- [ ] **Step 2: Commit (istruzione per il dev)**

```bash
git add docs/knowledge/media-e-avatar.md
git commit -m "docs(oc:9141): come riconoscere e rigenerare le foto rimaste senza miniature"
```
