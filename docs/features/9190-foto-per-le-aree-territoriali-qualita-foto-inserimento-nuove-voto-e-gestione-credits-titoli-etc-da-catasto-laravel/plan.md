> Ticket: oc:9190
> Stato: seguito con divergenze (vedi notes.md) · approvato il 2026-12-18

# Piano — Foto delle aree territoriali: crediti in Nova e ricerca delle foto

Repo `wm-package`, branch `feature/oc-9190-9195-foto-aree-e-risultati-di-ricerca` da
`origin/develop`. Test e comandi nel container `php-forestas`, da `wm-package/`, sul database di
test del package (`phpunit.xml.dist`, `DB_DATABASE=wm_package`).

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#tutti-i-task--test-con-il-testcase-dello-shard)

## Task 1 — Campi dei crediti sulla foto del Layer

Realizza [R1](overview.md#r1).

- `src/Nova/Layer.php`: `Images::make(__('Image'), 'default')` con
  `->customPropertiesFields(ImageCredits::fields())`, come `AbstractEcResource`.
- Test: il campo `Image` della Resource Layer ha i tre campi `caption`, `author`, `credits`.

## Task 2 — `config.json` rigenerato quando cambiano i crediti della foto di un layer

Realizza [R2](overview.md#r2).

- `src/Observers/LayerMediaObserver.php`: `updated(Media $media)` che esce se
  `! $media->wasChanged('custom_properties')`, poi se `model_type` (risolto con la morph map) non è
  un `Layer`, e solo dopo carica il modello e accoda `UpdateAppConfigJob` come `created` e
  `deleted`.
- Test in `tests/Feature/LayerMediaObserverTest.php`, con `Bus::fake()`:
  - crediti cambiati sulla foto di un layer → un job per l'app del layer;
  - salvataggio di un'altra colonna (`generated_conversions`) → nessun job;
  - crediti cambiati sulla foto di un `EcPoi` → nessun job, e `model` non caricato
    (`relationLoaded('model')` falso).

## Task 3 — Ricerca della libreria: `search()` sul Media

Realizza [R3](overview.md#r3).

- `src/Models/Media.php`:
  - `scopeMatchingText(Builder $query, string $text)`: il testo diviso sugli spazi, parole vuote
    scartate; per ogni parola un `where` con `name`, `file_name` e didascalia in `ILIKE '%parola%'`
    (jolly `%` e `_` lasciati come oggi). La didascalia: `custom_properties->>'caption'` quando è un
    testo, il suo JSON come `jsonb` quando è un oggetto con le lingue, così le lettere accentate
    salvate come `\u00e0` si trovano anche lì.
  - `public static function search(string $text): Builder`: `matchingText($text)->latest()`.
- Test in `tests/Feature/Media/MediaSearchTest.php`:
  - «nuraghe muschiu» trova `Nuraghe_20Muschiu.jpg`; «MUSCHIU» lo trova;
  - una parola nel nome e una nella didascalia trovano la foto; una parola che non c'è la esclude;
  - una didascalia accentata, testo e oggetto con le lingue, si trova con la parola accentata;
  - «nur%chiu» trova come la ricerca di oggi;
  - ogni foto che trova `LIKE '%testo%'` su nome o nome del file la trova anche `search()`;
  - ordine dal più recente.
- Test della rotta di «scegli un file esistente» (`MediaController` di ebess, con
  `enable-existing-media` acceso nel test): risultati di `search()`, collection nascoste escluse.
- Misura con `EXPLAIN ANALYZE` della query finale sul database di produzione di forestas, in sola
  lettura, da riportare nelle note.

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-3--didascalia-letta-sempre-come-jsonb)

## Task 4 — Pagina «Media» di Nova: ricerca e crediti

Realizza [R4](overview.md#r4).

- `src/Nova/Fields/ImageCredits.php`: `resourceFields()`, gli stessi tre campi sugli attributi
  `custom_properties->caption`, `custom_properties->author`, `custom_properties->credits`, per una
  Resource che ha il media come modello. Un solo elenco di chiavi ed etichette per i due usi.
- `src/Nova/Media.php`:
  - `applySearch()`: testo numerico → `id` uguale oppure `matchingText()`; altrimenti
    `matchingText()`;
  - `ImageCredits::resourceFields()` nei campi.
- Test: la ricerca della Resource trova per id e per parole; salvare i tre campi scrive le custom
  properties e lascia le altre chiavi della foto.

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-4--applysearch-con-il-builder-di-nova)

## Task 5 — Verifica dell'Editor sui crediti di sentieri e POI

Realizza [R5](overview.md#r5).

- Nello shard forestas locale, con Playwright: un utente Editor dell'app apre la modifica di un POI e
  di un sentiero, apre la matita sulla foto, scrive i crediti e salva; i crediti sono nel database.
- Se non ci riesce: si segue la catena (policy, campo, ruolo) fino alla causa, che entra in questo
  lavoro con un task in più.

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-5--verifica-delleditor)

## Task 6 — Documentazione e controlli

- `docs/knowledge/media-e-avatar.md`, sezione dei crediti: Layer, pagina «Media», ricerca della
  libreria.
- `CHANGELOG.md`.

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-6--changelog)
- `vendor/bin/pint` sui soli file toccati, `composer analyse`, test del package.
