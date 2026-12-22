> Ticket: oc:9181
> Stato: seguito, con 1 divergenza annotata in notes.md

# Dettaglio degli errori di Nova — piano di implementazione

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** quando un `POST` di Nova verso `/nova-api/` fallisce, mostrare un messaggio persistente
che dice cosa non va; sui 500 dare un codice di riferimento che si ritrova nel log.

**Architecture:** lato server l'handler di eccezioni del package
(`src/Exceptions/Handler.php`, già quello effettivo negli shard: verificato in forestas) mette un
codice nel contesto del log e, per i 500 di `nova-api/*` senza debug, risponde con un `message`
tradotto che lo contiene. Lato client uno script senza build, registrato con `Nova::script`,
sostituisce `Nova.request` con un wrapper che, solo per i `POST` verso `/nova-api/`, aggancia
alla promise la lettura dell'errore e mostra un toast che resta aperto.

**Tech Stack:** Laravel (`^10` dichiarato dal package), Nova 5, `whitecube/nova-flexible-content`,
JavaScript senza build, Pest con il `TestCase` del package (Testbench).

**Spec:** [overview.md](overview.md)

## Global Constraints

- Nessuna patch al vendor di Nova ([R5](overview.md#r5)).
- Niente che esista solo da Laravel 11 (niente facade `Context`): il package dichiara `^10`.
- Chiavi di traduzione in inglese, voce in `resources/lang/{it,en,fr,es,de}.json`
  ([R6](overview.md#r6)); i file PHP di traduzione non si toccano.
- Identificatori in inglese; commenti e documentazione in italiano.
- Il wrapper non lancia mai eccezioni proprie e restituisce sempre ciò che restituisce
  l'originale: ogni errore interno allo script si cattura e si scarta.
- Il testo che arriva dal server si inserisce nel toast come testo, mai come HTML.
- Nessun commit durante l'esecuzione: i passi «Commit» sono istruzioni testuali per il dev.

## Review Focus

1. Salvataggio senza rete (DevTools offline): messaggio «nessuna risposta», nessun errore in
   console dallo script.
2. Action di download (`responseType: 'blob'`) con un campo obbligatorio vuoto: elenco degli
   errori, non un elenco vuoto.
3. Messaggio di validazione con `<b>` o `<script>` nel testo: mostrato come testo.
4. Più di 8 errori in un salvataggio: ne mostra 8 e «…e altri N».
5. Pagine con tool custom su `/nova-vendor/` (es. `LayerFeatures`, `OrderList`) e login: nessun
   messaggio in più.

Le cinque voci sono nella checklist del Task 4.

## File

- Modify: `src/Exceptions/Handler.php` — codice di riferimento e risposta ai 500 (Task 1)
- Create: `src/Nova/ErrorDetails.php` — elenco delle chiavi e traduzioni per lo script (Task 2)
- Modify: `src/WmPackageServiceProvider.php` — `Nova::script` e `Nova::translations` (Task 2, 4)
- Modify: `resources/lang/{it,en,fr,es,de}.json` — testi nuovi (Task 2)
- Create: `resources/js/nova-error-details.js` — wrapper e toast (Task 3, 4)
- Test: `tests/Feature/Nova/NovaServerErrorReferenceTest.php`, `tests/Feature/Nova/NovaErrorDetailsTranslationsTest.php`

---

### Task 1: codice di riferimento sui 500 di Nova

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-1-codice-di-riferimento-sui-500-di-nova)

Realizza [R8](overview.md#r8).

**Files:**
- Modify: `src/Exceptions/Handler.php`
- Test: `tests/Feature/Nova/NovaServerErrorReferenceTest.php`

**Interfaces:**
- Produces: risposta JSON `{"message": string, "error_reference": string}` con status 500 per
  le richieste `nova-api/*` quando `app.debug` è falso; chiave `error_reference` nel contesto di
  ogni log di eccezione riportata. Il Task 3 legge `error_reference`.

- [ ] **Step 1: test che falliscono.** Nel test si registra una rotta `Route::post('nova-api/test-error', fn () => throw new RuntimeException('boom'))`.
  - `it returns a readable message with a reference code on nova-api 500`: con `app.debug=false`
    e `app.locale=it`, `postJson` → status 500, `error_reference` corrisponde a `/^[a-f0-9]{8}$/`,
    `message` contiene il codice e non contiene `boom`.
  - `it writes the same reference code in the log context`: con `Log::spy()` (o un canale
    `array`), il contesto dell'errore riportato ha `error_reference` uguale a quello della
    risposta.
  - `it leaves responses outside nova-api untouched`: rotta `api/test-error` → `message` è
    `Server Error`, nessun `error_reference`.
  - `it leaves http exceptions untouched`: `abort(404)` su `nova-api/…` → 404 come prima.
- [ ] **Step 2:** `docker exec php-forestas bash -c "cd wm-package && vendor/bin/pest tests/Feature/Nova/NovaServerErrorReferenceTest.php"` → FAIL.
- [ ] **Step 3: implementazione in `Handler`.**
  - `private function errorReference(): string` — un codice per richiesta: generato con
    `bin2hex(random_bytes(4))` alla prima chiamata e conservato negli attributi della richiesta
    (`request()->attributes`, chiave `wm_error_reference`), così log e risposta coincidono.
  - `protected function context(): array` — `array_merge(parent::context(), ['error_reference' => $this->errorReference()])`.
  - in `register()`, `$this->renderable(function (Throwable $e, Request $request) { … })` che
    torna `null` (lascia fare a Laravel) se la richiesta non è `nova-api/*`, se `app.debug` è
    vero o se `$this->isHttpException($e)`; altrimenti risponde
    `response()->json(['message' => __('Server error. Reference code: :code', ['code' => $ref]), 'error_reference' => $ref], 500)`.
    Le `ValidationException` e le altre gestite da Laravel non passano da qui: verificarlo con il
    test del 404 e lasciando intatto il 422.
- [ ] **Step 4:** stesso comando → PASS.
- [ ] **Step 5: Commit** (istruzione per il dev): `feat(oc:9181): codice di riferimento sui 500 delle richieste Nova`.

### Task 2: testi e traduzioni per lo script

Realizza [R6](overview.md#r6) e prepara i testi di [R1](overview.md#r1)–[R3](overview.md#r3),
[R8](overview.md#r8)–[R10](overview.md#r10).

**Files:**
- Create: `src/Nova/ErrorDetails.php`
- Modify: `resources/lang/{it,en,fr,es,de}.json`, `src/WmPackageServiceProvider.php`
- Test: `tests/Feature/Nova/NovaErrorDetailsTranslationsTest.php`

**Interfaces:**
- Produces: `Wm\WmPackage\Nova\ErrorDetails::KEYS` (array di stringhe) e
  `ErrorDetails::translations(): array<string, string>` (chiave → `__(chiave)`), passata a
  `Nova::translations()` dentro `Nova::serving`. Lo script del Task 3 usa esattamente queste
  chiavi.
- Chiavi (testo inglese = chiave; `:status`, `:count`, `:code`, `:field`, `:position` sono
  segnaposto che lo script sostituisce):
  `Details of the error`, `Close`, `Server error. Reference code: :code`,
  `Server error (:status). Please try again shortly.`,
  `No response from the server: check your connection and try again.`,
  `The uploaded file is too large.`, `Too many requests: wait a moment and try again.`,
  `The request failed (:status).`, `…and :count more`, `block :position`.
  `Server error. Reference code: :code` è usata anche dal Task 1.

- [ ] **Step 1: test che falliscono.**
  - `every error details key has an entry in every package locale`: per ognuna delle 5 lingue,
    il JSON contiene tutte le `ErrorDetails::KEYS`, con voce non vuota.
  - `italian entries are translated`: in `it.json` nessuna voce è uguale alla chiave.
  - `translations follow the current locale`: con `app()->setLocale('it')`,
    `ErrorDetails::translations()['Close'] === 'Chiudi'`.
- [ ] **Step 2:** `docker exec php-forestas bash -c "cd wm-package && vendor/bin/pest tests/Feature/Nova/NovaErrorDetailsTranslationsTest.php"` → FAIL.
- [ ] **Step 3:** classe, voci nelle 5 lingue, e in `Nova::serving` del provider
  `Nova::translations(ErrorDetails::translations());`.
- [ ] **Step 4:** stesso comando → PASS.
- [ ] **Step 5: Commit** (istruzione per il dev): `feat(oc:9181): testi del dettaglio degli errori di Nova`.

### Task 3: script `nova-error-details.js`

Realizza [R1](overview.md#r1)–[R5](overview.md#r5), [R9](overview.md#r9), [R10](overview.md#r10).

**Files:**
- Create: `resources/js/nova-error-details.js`
- Modify: `src/WmPackageServiceProvider.php` — `Nova::script('wm-nova-error-details', __DIR__.'/../resources/js/nova-error-details.js')` accanto a `wm-nova-overrides`

**Interfaces:**
- Consumes: `error_reference` (Task 1), chiavi di `ErrorDetails::KEYS` (Task 2) lette da
  `Nova.config('translations')`.
- Produces: nessuna API pubblica; tutto dentro un `Nova.booting(() => { … })`.

Funzioni dello script, tutte interne:

- `translate(key, replacements)` — `Nova.config('translations')[key] ?? key`, poi sostituisce
  `:name`.
- `isTracked(method, url)` — vero solo se il metodo è `post` (minuscolo o maiuscolo) e il path
  dell'URL, risolto con `new URL(url, location.origin)`, inizia con `/nova-api/`.
- `wrapRequest(originalRequest)` — torna una funzione `(options) =>` che:
  - con `options` (forma delle Action): chiama l'originale; se `isTracked(options.method, options.url)`
    aggancia `handleFailure` con `.catch(e => { handleFailure(e); throw e })` e restituisce la
    promise;
  - senza `options` (forma dei form): prende l'istanza dall'originale, sostituisce solo il suo
    `post` con una funzione che chiama il `post` originale e, se `isTracked('post', url)`,
    aggancia `handleFailure` allo stesso modo; restituisce l'istanza.
  - La promise rifiutata resta rifiutata con lo stesso errore: Nova continua a fare quello che
    fa oggi.
- `handleFailure(error)` — tutto dentro `try/catch` che scarta ogni eccezione propria; ignora
  `axios`-cancel (`error.__CANCEL__` o `error.name === 'CanceledError'`); poi:
  - nessuna `error.response` → messaggio «No response from the server…»;
  - 422 → `readErrors(error.response.data)` → `formatErrors()` → elenco;
  - 403, 409, 419 → niente (li gestisce Nova);
  - 413 → «The uploaded file is too large.»; 429 → «Too many requests…»;
  - ≥ 500 con `error_reference` → «Server error. Reference code: :code»; ≥ 500 senza →
    «Server error (:status)…»;
  - ogni altro → «The request failed (:status).»
- `readErrors(data)` — `async`: se `data instanceof Blob` lo legge con `data.text()` e
  `JSON.parse` dentro `try`; torna `data.errors` o `{}`.
- `formatErrors(errors)` — una riga per messaggio, al massimo 8 righe più `…and :count more`.
  Per una chiave che contiene `__` (`FlexibleAttribute::GROUP_SEPARATOR`) prende la parte prima
  come id del gruppo: `document.getElementById(groupKey)`; se esiste, ricava la posizione del
  gruppo fra i fratelli con lo stesso genitore e l'etichetta del campo Flexible dal `label` del
  field che lo contiene, e antepone «<etichetta> › block :position: ». Se l'elemento non c'è o
  l'etichetta non si trova, la riga è il messaggio del server così com'è.
- `showDetails(lines)` — `Nova.$toasted.show(element, { type: 'error', duration: null, action: { text: translate('Close'), onClick: (e, toast) => toast.goAway(0) } })`,
  dove `element` è costruito con `document.createElement` e `textContent` (intestazione
  `Details of the error` e una riga per voce). Verificare al primo uso che `toastedjs` accetti un
  `HTMLElement`; se non lo accetta, passare una stringa costruita con i testi già sottoposti a
  escape (`&`, `<`, `>`, `"`, `'`).

In fondo: `Nova.request = wrapRequest(Nova.request.bind(Nova));`.

- [ ] **Step 1:** scrivere lo script e registrarlo.
- [ ] **Step 2:** `node --check resources/js/nova-error-details.js` → nessun errore di sintassi.
- [ ] **Step 3:** nel browser, su forestas in locale, aprire la edit di una EcTrack e da
  console verificare che `Nova.request.toString()` non sia più quello nativo e che un salvataggio
  valido funzioni come prima (nessun toast in più, nessun errore in console).
- [ ] **Step 4: Commit** (istruzione per il dev): `feat(oc:9181): dettaglio degli errori nei salvataggi e nelle Action di Nova`.

### Task 4: verifica a mano nel browser

Verifica [R1](overview.md#r1)–[R5](overview.md#r5), [R9](overview.md#r9), [R10](overview.md#r10)
e la Review Focus. Su forestas in locale, dopo `php artisan optimize:clear` e ricarica forzata
del browser. Ogni voce si annota in `notes.md` con l'esito.

- [ ] 422 sull'update di una EcTrack svuotando la geometria → elenco con «Geometry».
- [ ] 422 in un Flexible: un Info Box senza voci nei Detail Blocks → riga
  «Detail Blocks › blocco N: …»; con l'elemento del gruppo assente (rimosso dal DOM da console)
  → testo del server.
- [ ] 422 su create e su attach di una Resource qualsiasi.
- [ ] 422 su un'Action con un campo obbligatorio, e su un'Action di download, se ne esiste una con
  campi (Review Focus 2).
- [ ] 500: un'eccezione provocata in locale con `APP_DEBUG=false` → toast del server con il
  codice, toast fisso, messaggio persistente con lo stesso codice; il codice si ritrova in
  `storage/logs`.
- [ ] Nessuna risposta: DevTools offline → «No response…», nessun errore dello script in console
  (Review Focus 1).
- [ ] 413: upload di un file oltre il limite del web server locale → frase dedicata.
- [ ] Messaggio con markup (regola custom temporanea in locale, poi tolta) → mostrato come testo
  (Review Focus 3).
- [ ] Più di 8 errori → 8 righe e «…e altri N» (Review Focus 4).
- [ ] Il messaggio resta aperto finché non si preme «Chiudi».
- [ ] Login sbagliato, tool su `/nova-vendor/`, GET di liste e dettagli → nessun messaggio in più
  (Review Focus 5).
- [ ] Interfaccia in inglese (utente con locale `en`) → testi in inglese.

### Task 5: bump in forestas

- [ ] Dopo il merge del package: puntatore di `wm-package` in un commit suo, nella PR di forestas
  per oc:9181.
