> Ticket: oc:9080
> Stato: seguito, con 3 divergenze annotate in notes.md; Task 6 (messa in opera) da fare dopo il
> deploy. Riaperto il 2026-12-02 con i task 7-12, chiusi; i requisiti aggiunti sono in
> «Modifiche ai requisiti» di [notes.md](notes.md)

# Immagine delle attività nei caroselli della home — piano di implementazione

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** una `TaxonomyActivity` ha un'immagine facoltativa, e gli elementi dei caroselli delle
attività della home dell'app senza `Image URL` escono nel `config.json` con la sua thumbnail
400×200.

**Architecture:** l'immagine sta nella collection `default` del model, resa `singleFile()`.
L'URL non si salva in `config_home`: lo aggiunge `AppConfigService::config_section_home()` quando
scrive il `config.json`, tramite una classe dedicata. Un listener della fine conversion di Spatie e
un observer della cancellazione del media riscrivono il `config.json` delle app che usano
l'attività.

**Tech Stack:** Laravel 12, Nova 5, spatie/laravel-medialibrary, ebess/advanced-nova-media-library,
Pest.

**Spec:** [overview.md](overview.md)

## Global Constraints

- **Nessun commit, `git add` o `git push` durante l'esecuzione**: le righe «Commit» dei task sono
  istruzioni testuali per il dev. Il primo commit lo fa il dev alla chiusura.
- **Non modificare `overview.md`**: ogni cambiamento a un requisito va in `notes.md`, sezione
  «Modifiche ai requisiti».
- **Identificatori in inglese**; commenti, docblock e messaggi in italiano.
- **Tutto in `wm-package`, nessuna migrazione** ([R8](overview.md#r8)).
- **Le chiavi del `config.json` non cambiano** ([R6](overview.md#r6)).
- **Nome della conversion**: `MediaService::make()->getMediaConversionNameByWidthAndHeight(400, 200)`
  (oggi `thumbnail_400_200`), URL con `MediaService::make()->getThumbnailUrl($media)`. Mai il nome
  scritto a mano.
- **Riconoscere un media di un'attività senza query**: `Relation::getMorphedModel($media->model_type)
  ?? $media->model_type`, poi `is_a(…, TaxonomyActivity::class, true)`. Mai `$media->model` prima di
  quel controllo: l'observer gira su ogni media del package (import, UGC).
- **Testi traducibili**: chiave in inglese, voce in `resources/lang/{de,en,es,fr,it}.json` di
  `wm-package` (mai in `lang/`).
- **I test dichiarano `Tests\TestCase`** e girano dallo shard:
  `docker exec php-forestas vendor/bin/pest wm-package/tests/<percorso>`. Prima di lanciarli:
  container `php-forestas` acceso, `.env.testing` presente (si crea da `.env.testing-example`, vedi
  `docs/howto/setup-progetto.md` di forestas) e puntato a `forestas_testing`, database
  `forestas_testing` esistente. Se l'isolamento non è verificabile, non si lanciano e si chiede al
  dev. Nel `beforeEach`: `config(['cache.stores.redis.driver' => 'array'])` e
  `Storage::fake('wmfe')`.

## Review Focus

- **Un `config_home` non valido in un'App** (stringa non JSON, `HOME` assente, `items` non array):
  né il `config.json` né il salvataggio di un media devono rompersi. Test nel Task 2 e nel Task 4.
- **Un'attività cancellata ma ancora citata in un elemento** (`res` senza riga in
  `taxonomy_activities`): `image_url` resta com'è. Test nel Task 2.
- **Un elemento con `res` che non è una stringa** (`null`, numero): si salta. Test nel Task 2.
- **La conversion completata di un media non di un'attività** (Layer, EcPoi, UGC): nessuna query su
  `apps`, nessun job. Test nel Task 4.
- **Un'App con più caroselli delle attività** che citano la stessa attività: un solo
  `UpdateAppConfigJob` per App. Test nel Task 4.

---

### Task 1: Immagine sulla `TaxonomyActivity` ([R1](overview.md#r1), [R7](overview.md#r7))

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-1-immagine-sulla-taxonomyactivity)

**Files:**
- Modify: `src/Models/TaxonomyActivity.php`
- Modify: `src/Nova/TaxonomyActivity.php`
- Modify: `resources/lang/{de,en,es,fr,it}.json`
- Test: `tests/Feature/TaxonomyActivityImageTest.php`

**Interfaces:**
- Produces: `TaxonomyActivity::registerMediaCollections(): void` con la collection `default`
  `singleFile()`. Il field Nova `Images::make(__('Image'), 'default')` sulla Resource.

- [x] **Step 1: test che falliscono**

```php
uses(Tests\TestCase::class, DatabaseTransactions::class);
// beforeEach: config redis array, Storage::fake('wmfe'), Bus::fake(), App::factory()->createQuietly()

it('keeps a single image on an activity: a new upload replaces the previous one', function () {
    $activity = TaxonomyActivity::create(['identifier' => 'hiking', 'name' => ['it' => 'Escursionismo']]);
    $activity->addMedia(UploadedFile::fake()->image('a.jpg', 800, 600))->toMediaCollection('default');
    $activity->addMedia(UploadedFile::fake()->image('b.jpg', 800, 600))->toMediaCollection('default');

    expect($activity->fresh()->getMedia('default'))->toHaveCount(1)
        ->and($activity->fresh()->getFirstMedia('default')->file_name)->toBe('b.jpg');
});

it('shows a single-image field on the default collection in the TaxonomyActivity resource', function () {
    $field = collect((new TaxonomyActivityResource(new TaxonomyActivity))->fields(NovaRequest::create('/')))
        ->first(fn ($f) => $f instanceof Images && $f->attribute === 'default');

    expect($field)->not->toBeNull()
        ->and($field->meta['multiple'] ?? null)->toBeFalse()
        ->and($field->helpText)->toBe(__('Used in the activity carousels of the app home when an item has no Image URL. One image only: a new upload replaces the current one.'));
});
```

- [x] **Step 2: lanciarli e vederli fallire** — `docker exec php-forestas vendor/bin/pest wm-package/tests/Feature/TaxonomyActivityImageTest.php`. Atteso: il primo trova 2 media, il secondo non trova il field.

- [x] **Step 3: implementazione**
  - In `src/Models/TaxonomyActivity.php`: `registerMediaCollections(): void` che registra solo
    `$this->addMediaCollection('default')->singleFile();`. Le conversion restano quelle di
    `GeometryModel`.
  - In `src/Nova/TaxonomyActivity.php`, dopo `...parent::fields($request)`:
    `Images::make(__('Image'), 'default')->help(__('<testo del test>'))`. Niente `->rules()`: vedi
    `docs/knowledge/media-e-avatar.md`.
  - Voce nuova nei 5 file di lingua. Italiano: «Usata nei caroselli delle attività della home
    dell'app quando un elemento non ha un Image URL. Un'immagine sola: caricarne una nuova
    sostituisce quella attuale.»

- [x] **Step 4: lanciarli e vederli passare** — stesso comando. Atteso: 2 passed.

- [x] **Step 5: commit (istruzione per il dev)** — `feat(oc:9080): immagine singola sulle attività, caricabile da Nova`

---

### Task 2: L'immagine dell'attività negli elementi del carosello ([R2](overview.md#r2), [R3](overview.md#r3), [R6](overview.md#r6))

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-2-limmagine-dellattività-negli-elementi-del-carosello)

**Files:**
- Create: `src/Services/Models/App/HomeActivityImageResolver.php`
- Modify: `src/Services/Models/App/AppConfigService.php` (`config_section_home()`)
- Test: `tests/Feature/AppConfigHomeActivityImageTest.php`

**Interfaces:**
- Consumes: la collection `default` singola del Task 1.
- Produces:
  - `HomeActivityImageResolver::resolve(array $home): array` — riceve il `config_home`
    decodificato (con la chiave `HOME`) e lo restituisce con `image_url` riempito negli elementi
    dei box `box_type: "horizontal_scroll"` + `item_type: "activities"` che hanno `image_url`
    vuoto o di soli spazi. Tutto il resto identico.
  - `HomeActivityImageResolver::activityIdentifiers(array $home): array<int, string>` — gli `res`
    stringa degli elementi di quei box, senza doppioni. Lo usa il Task 4.

- [x] **Step 1: test che falliscono.** Helper del file: un'App con `config_home` impostato a mano
  (`forceFill(['config_home' => json_encode($home)])->saveQuietly()`), letto con
  `(new AppConfigService($app->fresh()))->config()['HOME']`. Un'attività `hiking` con un media
  nella collection `default`; la thumbnail si segna come generata con
  `$media->markAsConversionGenerated('thumbnail_400_200')->save()`.

```php
it('uses the activity thumbnail when the item image_url is empty')
    // image_url === MediaService::make()->getThumbnailUrl($media)
it('keeps the manual image_url when it is filled in')
    // image_url === 'https://example.com/manual.jpg'
it('treats a whitespace-only image_url as empty')
    // '   ' → URL della thumbnail
it('leaves image_url empty when the activity has no image')
it('leaves image_url empty while the thumbnail is not generated yet')
it('leaves image_url empty when the activity in res no longer exists')
it('skips items whose res is not a string')
it('does not touch poi_types items')
    // un box item_type "poi_types" con image_url '' resta ''
it('keeps the horizontal_scroll box keys unchanged')
    // array_keys del box e di ogni elemento identici a quelli di config_home
it('returns config_home unchanged when HOME or items have an unexpected shape')
    // HOME assente; items non array; config_home non JSON → nessuna eccezione
```

- [x] **Step 2: lanciarli e vederli fallire** — `docker exec php-forestas vendor/bin/pest wm-package/tests/Feature/AppConfigHomeActivityImageTest.php`. Atteso: falliscono i test sull'URL della thumbnail; passano quelli in cui l'output resta uguale all'input.

- [x] **Step 3: implementazione**
  - `HomeActivityImageResolver`: una sola query, `TaxonomyActivity::query()->whereIn('identifier',
    $identifiers)->with('media')->get()->keyBy('identifier')`. Per ogni elemento con
    `trim((string) $item['image_url']) === ''`: se l'attività ha il primo media di `default` e
    `hasGeneratedConversion(<nome della conversion>)`, `image_url` = URL della thumbnail,
    altrimenti `''`. Elementi con `res` non stringa o box con forma inattesa: invariati.
  - `config_section_home()`: dopo la decodifica di `config_home`, se `$data` è un array,
    `$data = (new HomeActivityImageResolver)->resolve($data);`. Il ramo senza `config_home` (box
    dei layer) non cambia.

- [x] **Step 4: lanciarli e vederli passare** — stesso comando. Atteso: 10 passed. Rilanciare anche `wm-package/tests/Feature/Nova/AppConfigHomeHorizontalScrollTest.php` e `wm-package/tests/Feature/AppConfigTaxonomyLabelsTest.php` (quest'ultimo usa il `TestCase` del package: se dallo shard non parte, annotarlo in `notes.md` e non forzarlo).

- [x] **Step 5: commit (istruzione per il dev)** — `feat(oc:9080): nel config.json gli elementi del carosello delle attività senza Image URL prendono l'immagine dell'attività`

---

### Task 3: Help di `Image URL` e `config_home` senza l'URL dell'attività ([R4](overview.md#r4), [R7](overview.md#r7))

**Files:**
- Modify: `src/Nova/Flexible/ConfigHome/HorizontalScrollItemRepeatable.php:88-90`
- Modify: `resources/lang/{de,en,es,fr,it}.json`
- Test: `tests/Feature/Nova/AppConfigHomeHorizontalScrollTest.php`

**Interfaces:**
- Consumes: Task 1 (immagine sull'attività), Task 2 (resolver).

- [x] **Step 1: test che falliscono**, nel file esistente, con gli helper che già usa
  (`horizontalScrollActivitiesGroup()`, `horizontalScrollItemBlock()`):

```php
it('stores an empty image_url in config_home when the activity has an image', function () {
    // attività hiking con media e thumbnail generata; gruppo salvato con image_url ''
    // → in apps.config_home l'elemento ha image_url ''
    // → in AppConfigService::config() l'elemento ha l'URL della thumbnail
});

it('explains in the Image URL help what happens when it is left empty', function () {
    // il field image_url di HorizontalScrollItemRepeatable ha come help
    // __('If left empty: an activity uses the image uploaded on the activity, a POI type item stays without an image. If filled in, this URL is used.')
});
```

- [x] **Step 2: lanciarli e vederli fallire** — `docker exec php-forestas vendor/bin/pest wm-package/tests/Feature/Nova/AppConfigHomeHorizontalScrollTest.php`. Atteso: fallisce il test dell'help; quello di `config_home` deve già passare grazie al Task 2 (se fallisce, il resolver di Nova scrive l'URL e va annotato come divergenza).

- [x] **Step 3: implementazione** — sostituire l'help di `Image URL` con la chiave nuova.
  Italiano: «Se resta vuoto: per un'attività si usa l'immagine caricata sull'attività, per un tipo
  di POI l'elemento resta senza immagine. Se lo compili, vince questo URL.» La chiave vecchia
  («Optional in Nova; include in config when you have a card image URL.») la usa solo questo
  field: si toglie da `en.json` e `it.json`, gli unici due file che l'hanno.

- [x] **Step 4: lanciarli e vederli passare** — stesso comando. Atteso: tutto il file passa.

- [x] **Step 5: commit (istruzione per il dev)** — `feat(oc:9080): l'help di Image URL dice cosa succede quando resta vuoto`

---

### Task 4: Riscrittura del `config.json` quando cambia l'immagine di un'attività ([R5](overview.md#r5))

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-4-riscrittura-del-configjson-quando-cambia-limmagine-di-unattività)

**Files:**
- Create: `src/Services/Models/App/ActivityImageConfigRefresher.php`
- Create: `src/Listeners/RefreshAppConfigOnActivityThumbnail.php`
- Create: `src/Observers/TaxonomyActivityMediaObserver.php`
- Modify: `src/Providers/EventServiceProvider.php` (`$listen`)
- Modify: `src/Models/Media.php` (`booted()`)
- Test: `tests/Feature/TaxonomyActivityImageConfigRefreshTest.php`

**Interfaces:**
- Consumes: `HomeActivityImageResolver::activityIdentifiers()` (Task 2).
- Produces:
  - `ActivityImageConfigRefresher::isActivityMedia(Media $media): bool` — il controllo di
    «Global Constraints», senza query.
  - `ActivityImageConfigRefresher::appIdsUsingActivity(string $identifier): array<int, int>` —
    App con `config_home` non vuoto, decodificato in PHP (niente cast SQL a `jsonb`); un
    `config_home` non decodificabile si salta.
  - `ActivityImageConfigRefresher::refresh(Media $media): void` — se `isActivityMedia()`, carica
    l'attività e accoda `UpdateAppConfigJob::dispatch($appId)` per ogni App, una volta per App.
  - `RefreshAppConfigOnActivityThumbnail::handle(ConversionHasBeenCompletedEvent $event): void` —
    solo se `$event->conversion->getName()` è il nome della conversion 400×200.
  - `TaxonomyActivityMediaObserver::deleted(Media $media): void`.

- [x] **Step 1: test che falliscono.** L'evento si scatena a mano:
  `event(new ConversionHasBeenCompletedEvent($media, Conversion::create('thumbnail_400_200')))`.
  Tra un dispatch e l'altro dello stesso job: `app('cache')->forgetDriver('redis')`.

```php
it('dispatches UpdateAppConfigJob for each app using the activity when its 400x200 thumbnail is completed')
it('dispatches one job per app when an app has the activity in two carousels')
it('does not dispatch for apps whose carousels do not use the activity')
it('does not dispatch for other conversions of the activity image')        // thumbnail_150_150
it('does not dispatch and does not query apps for media of other models')   // media di un Layer; DB::listen conta 0 query su apps
it('dispatches UpdateAppConfigJob when the activity image is deleted')
it('skips apps whose config_home is not valid JSON')
```

- [x] **Step 2: lanciarli e vederli fallire** — `docker exec php-forestas vendor/bin/pest wm-package/tests/Feature/TaxonomyActivityImageConfigRefreshTest.php`. Atteso: falliscono quelli che si aspettano il job.

- [x] **Step 3: implementazione** — le classi dell'Interfaces; il listener in `$listen` di
  `EventServiceProvider`; `Media::observe(TaxonomyActivityMediaObserver::class)` in
  `Media::booted()`, accanto a `LayerMediaObserver`. Niente ritardo sul dispatch. Ogni errore
  si scrive nel log e non si rilancia, come in `LayerMediaObserver`.

- [x] **Step 4: lanciarli e vederli passare** — stesso comando. Atteso: 7 passed. Rilanciare anche `wm-package/tests/Feature/LayerMediaObserverTest.php`.

- [x] **Step 5: commit (istruzione per il dev)** — `feat(oc:9080): il config.json si riscrive quando la thumbnail dell'attività è pronta o l'immagine viene tolta`

---

### Task 5: Controlli finali ([R8](overview.md#r8))

- [x] **Step 1** — `git diff --stat develop -- database/` vuoto: nessuna migrazione.
- [x] **Step 2** — Pint solo sui file toccati: `docker exec php-forestas vendor/bin/pint <file>`; poi `git status` e nessun file fuori dal lavoro.
- [x] **Step 3** — PHPStan del package (lo lancia la sessione principale nel review-gate).
- [x] **Step 4** — tutti i test dei Task 1-4 insieme, più `LayerMediaObserverTest.php`.

---

### Task 6: Messa in opera su dev e UAT (dopo merge e deploy)

La fa un `Administrator`, su ogni ambiente. Non è codice: chiude il ticket con dati veri.

- [ ] **Step 1** — in `notes.md` ci sono già i 7 URL di oggi (sezione «Messa in opera»).
- [ ] **Step 2** — su ogni attività del carosello (`hiking`, `mtb`, `accessible-trails`,
  `educational-trails`, `trekking`, `nordic-walking`, `horse`) caricare il file che usa oggi il
  suo elemento.
- [ ] **Step 3** — nella Resource `App`, `Config Home`, svuotare i 7 `Image URL` e salvare.
- [ ] **Step 4** — nel `config.json` pubblicato
  (`https://forestas.uat.maphub.it/wmfe/forestasuat/1/config.json` su UAT, l'equivalente su dev)
  i 7 elementi hanno l'URL `…/conversions/…-thumbnail_400_200.jpg` e ogni URL risponde 200.
- [ ] **Step 5** — riaprire `Config Home`: i 7 `Image URL` sono vuoti.

---

> I task da 7 a 11 nascono dalla riapertura del 2026-12-02: estendono alle tassonomie di
> `taxonomy_terms` quello che i task 1-5 hanno fatto per `TaxonomyActivity`. I requisiti sono
> [R9](overview.md#r9), [R10](overview.md#r10), [R11](overview.md#r11) e [R12](overview.md#r12),
> definiti in «Modifiche ai requisiti» di [notes.md](notes.md).

### Task 7: Immagine sul `TaxonomyTerm` ([R9](overview.md#r9))

`TaxonomyTerm` estende `Illuminate\Database\Eloquent\Model`, non `GeometryModel`: niente
`HasMedia`, niente conversion. Il precedente da imitare è `User` (`src/Models/User.php:333-347`),
che dichiara collection e conversion da sé.

- [x] **Step 1** — `src/Models/TaxonomyTerm.php`: `implements HasMedia`, `use InteractsWithMedia`,
  `registerMediaCollections()` con `addMediaCollection('default')->singleFile()`.
- [x] **Step 2** — `registerMediaConversions()` sul modello: la 400×200 che `GeometryModel`
  registra ciclando su `config('wm-package.services.image.thumbnail_sizes')`. Stesso nome
  (`MediaService::thumbnailConversionName()`), `performOnCollections('default')`, `queued()`.
- [x] **Step 3** — `src/Nova/TaxonomyTerm.php`: field immagine accanto a `IconSelect`, senza
  `canSee` — compare su famiglie e termini — e `hideFromIndex()`, come `icon`.
  **Mai `->rules()` su un campo media**: blocca ogni salvataggio del form (oc:8247).
- [x] **Step 4** — verificare cosa scrive `MediaObserver::creating()` su un media di un
  `TaxonomyTerm`: la tabella non ha `app_id` né `geometry`, quindi vale il ripiego di
  `setDefaultValues()` già osservato sulle attività. Se il comportamento è lo stesso, annotarlo
  in `notes.md`; se muore, risolverlo qui.
- [x] **Step 5** — `getMorphClass()` di `TaxonomyTerm` è quello di Laravel, non quello di
  `GeometryModel`: scrive il nome reale della classe, quindi **non serve** un alias nella
  `morphMap`. Verificarlo creando un media e leggendo `media.model_type`.
- [x] **Step 6** — test: l'immagine si carica, ne resta una sola, la conversion 400×200 è
  dichiarata; su una famiglia e su un termine.

---

### Task 8: Un layout `horizontal_scroll` per ogni famiglia ([R10](overview.md#r10))

- [x] **Step 1** — `src/Nova/App.php`, dove oggi si registrano i tre layout
  (righe 940-942): ciclare sulle famiglie accese sull'app
  (`TaxonomyTerm::taxonomies()->forApp(...)`) e aggiungere un layout per ciascuna.
- [x] **Step 2** — chiave del layout: derivata dall'identifier della famiglia. **La chiave finisce
  dentro `config_home`**: decidere e annotare cosa succede a un box salvato se quella famiglia
  viene rinominata o cancellata, perché Flexible non saprebbe più ricostruirlo.
- [x] **Step 3** — sulla create la Resource `App` non ha ancora un id: verificare che il ciclo non
  rompa il form di creazione (nessuna famiglia accesa, nessun layout, nessun errore).
- [x] **Step 4** — riusare `HorizontalScrollItemRepeatable` passandogli le options dei soli
  termini di quella famiglia, come oggi riceve quelle delle attività o dei tipi di POI.
- [x] **Step 5** — nome della voce nel menu: il nome tradotto della famiglia.
- [x] **Step 6** — test: con 14 famiglie accese il menu offre 14 layout in più; gli items di
  `itinerary-type` sono i suoi 8 termini e nessun altro.

---

### Task 9: L'immagine del termine nel `config.json` ([R11](overview.md#r11))

- [x] **Step 1** — generalizzare `HomeActivityImageResolver`: oggi le costanti `BOX_TYPE` e
  `ITEM_TYPE` fissano `horizontal_scroll` + `activities` (righe 23-25). Serve risolvere il modello
  a partire da `item_type`: `activities` resta `TaxonomyActivity`, un identifier di famiglia porta
  ai termini di quella famiglia.
- [x] **Step 2** — il box esce con `item_type` uguale all'identifier della famiglia; `res` è
  l'identifier del termine.
- [x] **Step 3** — `Image URL` vuoto → thumbnail 400×200 del termine; compilato → vince quello.
  L'URL ricavato non si salva in `config_home` ([R4](overview.md#r4)).
- [x] **Step 4** — i due valori riservati dei caroselli (`activities`, `poi_types`) non sono in
  `TaxonomyTerm::RESERVED_TAXONOMY_IDENTIFIERS`, che protegge `activity`, `theme`, `poi-type`,
  `where`: valutare se aggiungerli, così una famiglia non può chiamarsi come un `item_type` fisso.
- [x] **Step 5** — test: box di `itinerary-type` con un termine con immagine e uno senza; il box
  delle attività continua a comportarsi come prima.

---

### Task 10: Il `config.json` segue l'immagine del termine ([R12](overview.md#r12))

- [x] **Step 1** — generalizzare `ActivityImageConfigRefresher` e
  `RefreshAppConfigOnActivityThumbnail` ai termini: oggi `isActivityMedia()` riconosce solo
  `TaxonomyActivity`.
- [x] **Step 2** — trovare le app che usano quel termine in un carosello, leggendo `config_home`
  come fa oggi per le attività.
- [x] **Step 3** — osservare anche la cancellazione del media, come
  `TaxonomyActivityMediaObserver`.
- [x] **Step 4** — test: conversion completata → il `config.json` si riscrive; immagine tolta →
  l'elemento torna senza URL.

---

### Task 11: Feedback a chi costruisce il carosello ([R13](overview.md#r13), [R7](overview.md#r7))

- [x] **Step 1** — nella select dell'`Elemento`, segnalare nell'etichetta le tassonomie senza
  immagine. Le options sono già costruite in PHP da `taxonomyLabel()` di
  `HorizontalScrollItemRepeatable`: nessun JavaScript.
- [x] **Step 2** — anteprima di sola lettura sulla detail view della Resource `App`: per ogni
  elemento del box, la miniatura che finirà nel `config.json` (immagine della tassonomia, oppure
  `Image URL` se compilato) e un posto vuoto dove manca. Campo `->onlyOnDetail()->asHtml()`,
  nessun campo Nova custom e nessuna build npm.
- [x] **Step 3** — **sanificare con `e()` l'URL reso nell'anteprima**: `image_url` è scritto a
  mano e il contenuto finisce nella pagina come HTML. Stessa ragione della trappola sull'`help()`
  reso con `v-html` (oc:8543).
- [x] **Step 4** — `horizontalScrollItemsRepeater()` non chiama `->showOnDetail()`, quindi oggi
  «Items» non compare sulla detail view: applicare la correzione già annotata nel suo docblock,
  come fatto sul box Poi/Traccia.
- [x] **Step 5** — riscrivere l'help di `Image URL` perché valga anche per i termini, e scrivere
  quello del field immagine di `TaxonomyTerm`. Tutti i testi in de, en, es, fr, it.
- [x] **Step 6** — test: un elemento la cui tassonomia non ha immagine è segnalato nella select;
  l'anteprima mostra la miniatura del termine, rispetta l'`Image URL` compilato, e un
  `image_url` con dentro markup esce sanificato.

---

### Task 12: Controlli finali dei task 7-11

- [x] **Step 1** — nessuna migrazione: `git diff --stat develop -- database/` vuoto.
- [x] **Step 2** — Pint sui soli file toccati.
- [x] **Step 3** — PHPStan del package (`has_phpstan_ci: true`): gate prima della PR.
- [x] **Step 4** — ogni testo nuovo tradotto in tutte e 5 le lingue di `resources/lang/*.json`.
- [x] **Step 5** — test dei task 7-11 insieme a quelli dei task 1-4, per verificare che le
  attività non siano regredite.
