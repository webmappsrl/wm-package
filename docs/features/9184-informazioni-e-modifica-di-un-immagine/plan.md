> Ticket: oc:9184
> Stato: seguito, con 2 divergenze annotate in notes.md

# Ritaglio delle foto in Nova — piano (wm-package)

> **Per chi esegue:** sub-skill richiesta `superpowers:subagent-driven-development` o
> `superpowers:executing-plans`. I passi usano le checkbox (`- [ ]`).
> **Nessun commit durante l'esecuzione**: i passi «Commit» sono istruzioni testuali per la
> chiusura. Il primo commit lo fa il dev.

**Obiettivo:** una classe `Images` del package che fa funzionare le forbici, conserva i dati
della foto ritagliata e avvisa che l'originale si perde. La usano i campi foto del package.

**Architettura:** `Wm\WmPackage\Nova\Fields\Images` estende
`Ebess\AdvancedNovaMediaLibrary\Fields\Images` e sovrascrive tre punti del pacchetto:
- `getConversionUrls()`: aggiunge il parametro all'URL `__original__`;
- `serializeMedia()` e `customPropertiesFields()`: fanno girare l'`id` della foto in un campo
  `Hidden` che il JS rimanda per la foto ritagliata;
- `fillAttributeFromRequest()`: avvolge il callback del pacchetto per ricopiare le proprietà
  della foto sostituita.

**Stack:** Laravel 12, Nova 5, `ebess/advanced-nova-media-library` 5.1, Spatie Media Library,
Pest.

**Spec:** [overview.md](overview.md)

## Vincoli globali

- PHP del package `>8.1`: niente `const` nei trait; le costanti stanno sulla classe.
- Traduzioni in `resources/lang/{de,en,es,fr,it}.json`, chiave in inglese.
- Sui campi media mai `->rules()`, solo `->singleMediaRules()` (`.claude/rules/nova.md`).
- I test con `Tests\TestCase` girano dallo shard (`docker exec php-forestas vendor/bin/pest
  wm-package/tests/...`) e vanno aggiunti agli `<exclude>` di `phpunit.xml.dist`.
- **Prima di lanciare un test da forestas** si verifica l'isolamento: `.env.testing` esiste e
  punta a `forestas_testing`, e il database `forestas_testing` esiste
  (`forestas/.claude/rules/test.md`). Se non è verificabile, non si lancia e si chiede al dev.
- Identificatori in inglese. Commenti e docblock in italiano.

## Punti da presidiare in review

1. **Copia con «Add Existing Media»**: una foto copiata non deve ereditare le proprietà della foto
   sorgente. `MediaResource` non porta `source_media_id`, quindi la copia resta com'è oggi. Test
   nel Task 2.
2. **`source_media_id` di un media di un altro modello o di un'altra collection**, per esempio un
   valore forzato nella richiesta: le proprietà non si copiano. Lo snapshot contiene solo i media
   del modello e della collection del campo. Test nel Task 2.
3. **Salvataggio senza ritaglio**: dopo il save nessun media della collection conserva
   `source_media_id`, perché anche il ramo «media esistenti» del pacchetto lo scrive. Test nel
   Task 2.
4. **URL dell'originale con una query string già presente**: si aggiunge con `&`. Test nel Task 1.
5. **Ritaglio di una foto non in prima posizione**: la foto nuova resta nella stessa posizione
   della galleria. Test nel Task 2.

---

### Task 1: URL dell'originale con il parametro — [R1](overview.md#r1), [R2](overview.md#r2), [R3](overview.md#r3)

**File:**
- Crea: `src/Nova/Fields/Images.php`
- Test: `tests/Feature/Nova/CroppableImagesTest.php` (con `Tests\TestCase`, `DatabaseTransactions`,
  `Storage::fake('wmfe')`, `Bus::fake()`, `config(['cache.stores.redis.driver' => 'array'])`,
  `App::factory()->createQuietly()`, come in `tests/Feature/TaxonomyTermImageTest.php`)
- Modifica: `phpunit.xml.dist` (exclude del test)

**Interfacce prodotte:**
- `final class Images extends \Ebess\AdvancedNovaMediaLibrary\Fields\Images` in
  `Wm\WmPackage\Nova\Fields`
- `public const ORIGINAL_URL_QUERY = 'wm-crop=1';`
- `public function getConversionUrls(Media $media): array`, dove `Media` è
  `Spatie\MediaLibrary\MediaCollections\Models\Media`

- [ ] **Passo 1: test che falliscono**
  - `it('adds the crop query to the original url only')`: con un media su una `TaxonomyTerm`,
    `getConversionUrls($media)['__original__'] === $media->getFullUrl().'?wm-crop=1'`, e
    `form`, `indexView`, `detailView`, `preview` uguali a quelli di
    `(new \Ebess\...\Images('Image', 'default'))->getConversionUrls($media)`.
  - `it('appends the crop query with an ampersand when the url already has one')`: con un media
    il cui `getFullUrl()` restituisce un URL con `?v=1` (sottoclasse anonima del model Media, o
    mock di `getFullUrl`), `__original__` finisce con `?v=1&wm-crop=1`.
  - `it('leaves temporary urls untouched')`: `getTemporaryConversionUrls()` non è ridefinito
    (`(new ReflectionMethod(Images::class, 'getTemporaryConversionUrls'))->getDeclaringClass()`
    non è `Images` del package).
- [ ] **Passo 2:** lancia `docker exec php-forestas vendor/bin/pest wm-package/tests/Feature/Nova/CroppableImagesTest.php`, dopo il controllo dell'isolamento. Atteso: FAIL, classe inesistente.
- [ ] **Passo 3:** implementa la classe e `getConversionUrls()`: `parent::getConversionUrls()`,
  poi `__original__` con il parametro. Docblock in italiano con il perché (cache del browser e CORS
  di S3, oc:9184).
- [ ] **Passo 4:** rilancia. Atteso: PASS.
- [ ] **Passo 5 (alla chiusura):** `git add src/Nova/Fields/Images.php tests/Feature/Nova/CroppableImagesTest.php phpunit.xml.dist` — `fix(oc:9184): URL dell'originale con parametro per il ritaglio`

### Task 2: la foto ritagliata conserva i dati — [R5](overview.md#r5)

**File:**
- Modifica: `src/Nova/Fields/Images.php`
- Test: `tests/Feature/Nova/CroppableImagesTest.php`

**Interfacce:**
- Consuma: la classe del Task 1.
- Produce:
  - `public const SOURCE_MEDIA_ID = 'source_media_id';`
  - `public function serializeMedia(Media $media): array`: aggiunge
    `custom_properties[SOURCE_MEDIA_ID] = $media->getKey()`;
  - `public function customPropertiesFields(array $customPropertiesFields): self`: chiama il
    parent con i campi ricevuti più
    `Laravel\Nova\Fields\Hidden::make(self::SOURCE_MEDIA_ID, self::SOURCE_MEDIA_ID)`;
  - nel costruttore, `$this->customPropertiesFields([])`, così anche un campo senza didascalia ha
    il campo nascosto;
  - `protected function fillAttributeFromRequest(NovaRequest $request, $requestAttribute, $model, $attribute)`:
    prende il callback del parent e restituisce una closure. La closure:
    1. salva lo snapshot `id => custom_properties` di `$model->getMedia($attribute)`;
    2. esegue il callback del parent;
    3. per ogni media della collection con `source_media_id` presente nello snapshot, imposta
       `custom_properties` = snapshot della foto vecchia senza le chiavi dei
       `customPropertiesFields`, più le proprietà del media nuovo senza `source_media_id`, e
       salva con `save()`, perché la card dei sentieri correlati osserva `custom_properties`;
    4. a ogni altro media della collection che ha `source_media_id` lo toglie con
       `saveQuietly()`.

  Prima di leggere i media dopo il callback, ricarica la relazione (`$model->load('media')`).

La richiesta di test segue il formato del pacchetto: `__media__[default][<indice>]` (id o
`UploadedFile`) e `__media-custom-properties__[default][<indice>][<attributo>]`. Il campo si
esegue con `$callback = $field->fill($request, $model); $callback();`.

- [ ] **Passo 1: test che falliscono**
  - `it('sends the media id to the form with the custom properties')`: `serializeMedia($media)['custom_properties']['source_media_id'] === $media->id`, e fra i `customPropertiesFields` c'è un `Hidden` con attributo `source_media_id`, anche dopo `->customPropertiesFields(ImageCredits::fields())`.
  - `it('keeps the custom properties of the photo a crop replaces')`: foto A con `['sardegnasentieri_import' => true, 'sardegnasentieri_source_url' => 'https://x/a.jpg', 'caption' => 'Vecchia', 'author' => 'Rossi']`. Richiesta con `UploadedFile::fake()->image('a.jpg')` all'indice 0 e custom properties `['caption' => 'Nuova', 'author' => 'Rossi', 'credits' => '', 'source_media_id' => A->id]`. Dopo il fill: A non esiste più; il media nuovo ha `sardegnasentieri_import` true, lo stesso `sardegnasentieri_source_url`, `caption` 'Nuova' e nessuna chiave `source_media_id`.
  - `it('keeps the position of a cropped photo')`: foto A, B, C. B ritagliata all'indice 1. La nuova è seconda in `getMedia('default')`.
  - `it('ignores a source media id of another model')`: `source_media_id` di un media di un'altra `TaxonomyTerm`. Il media nuovo ha solo le proprietà del form, e il media dell'altro modello resta intatto.
  - `it('leaves no source media id after a save without crops')`: due foto esistenti rimandate con il proprio `source_media_id`. Dopo il fill nessuna delle due ha la chiave.
  - `it('does not copy properties to a photo added from existing media')`: richiesta con l'id di un media di un altro modello nel ramo «existing» del pacchetto, senza `source_media_id`. La copia non ha le chiavi del sorgente oltre a quelle del form.
- [ ] **Passo 2:** lancia il file. Atteso: FAIL.
- [ ] **Passo 3:** implementa i quattro punti dell'interfaccia.
- [ ] **Passo 4:** rilancia. Atteso: PASS.
- [ ] **Passo 5 (alla chiusura):** `fix(oc:9184): la foto ritagliata conserva le custom properties di quella che sostituisce`

### Task 3: avviso sotto il campo — [R6](overview.md#r6)

**File:**
- Modifica: `src/Nova/Fields/Images.php`, `resources/lang/{de,en,es,fr,it}.json`
- Test: `tests/Feature/Nova/CroppableImagesTest.php`

**Interfacce prodotte:** `public const CROP_WARNING = 'Cropping or rotating a photo replaces it: the original is deleted and cannot be recovered.';`. Nel costruttore: `$this->help(__(self::CROP_WARNING))`.

Testi delle voci:
- it: «Ritagliare o ruotare una foto la sostituisce: l'originale viene eliminato e non si può recuperare.»
- en: uguale alla chiave
- de: «Das Zuschneiden oder Drehen eines Fotos ersetzt es: Das Original wird gelöscht und kann nicht wiederhergestellt werden.»
- fr: «Recadrer ou faire pivoter une photo la remplace : l'original est supprimé et ne peut pas être récupéré.»
- es: «Recortar o girar una foto la reemplaza: el original se elimina y no se puede recuperar.»

- [ ] **Passo 1: test che fallisce** — `it('warns that a crop deletes the original')`: con `app()->setLocale('it')`, `(new Images('Image', 'default'))->helpText` è il testo italiano; la chiave è presente in tutti e cinque i JSON.
- [ ] **Passo 2:** lancia. Atteso: FAIL.
- [ ] **Passo 3:** implementa il testo e le cinque voci.
- [ ] **Passo 4:** rilancia. Atteso: PASS.
- [ ] **Passo 5 (alla chiusura):** `fix(oc:9184): avviso sotto il campo foto: il ritaglio elimina l'originale`

### Task 4: i campi del package usano la classe — [R4](overview.md#r4), [R7](overview.md#r7)

**File:**
- Modifica:
  - `src/Nova/AbstractEcResource.php:54`, `src/Nova/AbstractUgcResource.php:77`,
    `src/Nova/Layer.php:194`, `src/Nova/TaxonomyTerm.php:148`, `src/Nova/TaxonomyActivity.php:37`:
    import di `Wm\WmPackage\Nova\Fields\Images` al posto di quello di `ebess`;
  - `src/Nova/Layer.php:195`, cioè il «Logo», e i sette campi `Images` di `src/Nova/App.php`
    (home_images, icon, splash, icon_small, my_paths, my_downloads, share_frame): restano su
    `ebess` e ricevono `->croppable(false)`. Nel `Layer` le due classi convivono: si importa
    quella di `ebess` con un alias, `use Ebess\...\Images as EbessImages;`.
- Test: `tests/Feature/Nova/CroppableImagesTest.php`

- [ ] **Passo 1: test che falliscono**
  - `it('uses the croppable images field on the package photo fields')`: dai `fields()` di una Resource `EcPoi`, di `Layer`, di `TaxonomyTerm` e di `TaxonomyActivity`, il campo con attributo `default` è un'istanza di `Wm\WmPackage\Nova\Fields\Images`. Per le Resource che costruiscono i campi in metodi protetti, si usa `ReflectionMethod` come in `tests/Unit/Nova/AppOpenQrFieldTest.php`.
  - `it('removes the scissors from app images and the layer logo')`: il campo `logo` del `Layer` e i campi `Images` di `App` hanno `croppable === false` (`$field->meta['croppable']` o la proprietà del pacchetto).
- [ ] **Passo 2:** lancia. Atteso: FAIL.
- [ ] **Passo 3:** cambia gli import e aggiungi `croppable(false)`.
- [ ] **Passo 4:** rilancia il file, poi i test esistenti che toccano quelle Resource: `docker exec php-forestas vendor/bin/pest wm-package/tests/Feature/TaxonomyTermImageTest.php wm-package/tests/Feature/TaxonomyActivityImageConfigRefreshTest.php`. Atteso: PASS.
- [ ] **Passo 5:** `composer format` limitato ai file toccati, poi `git status`: si scarta ogni file fuori dal lavoro.
- [ ] **Passo 6 (alla chiusura):** `fix(oc:9184): i campi foto del package usano Images con il ritaglio corretto, niente forbici su App e logo`
