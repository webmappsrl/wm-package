> Ticket: oc:9129

# Segnalazioni nel wm-package — piano di implementazione

> **Per chi esegue:** usare `superpowers:subagent-driven-development` o `superpowers:executing-plans`,
> task per task. **Nessun commit durante l'esecuzione**: le righe «Commit» sono istruzioni per la
> chiusura, il primo commit lo fa il dev.

**Obiettivo:** il package riceve, valida, conserva e mostra in Nova le segnalazioni degli utenti,
con uno schema per App.

> ⚠️ I nomi `UgcReport`/`ugc_reports` di questo piano sono diventati `Report`/`reports`: vedi
> `notes.md`, «Divergenze dal piano».

**Architettura:** un modello nuovo `UgcReport` (tabella `ugc_reports`) nel package base, legato ad
App, EcTrack e User, con lo schema usato copiato su ogni riga. Lo schema sta in una colonna nuova
dell'App, `report_form`, nello stesso formato degli acquisition form; il booleano in
`properties->reports_enabled`. Un servizio traduce lo schema in regole del validator di Laravel;
un'API con middleware «token di client server oppure `auth:api`» salva la segnalazione; un
observer sul modello utente fa il legame dinamico per email.

**Stack:** Laravel 12, Nova 5, PostgreSQL, spatie/laravel-medialibrary, Pest.

**Spec:** [overview.md](overview.md)

## Vincoli globali

- PHP minimo `>8.1`: niente `const` nei trait.
- Identificatori in inglese; commenti e docblock in italiano.
- Traduzioni in `resources/lang/{it,en,de,es,fr}.json`, chiave in inglese.
- Migrazioni come stub nella root di `database/migrations/` con prefisso
  `zz_2026_12_11_00000N_`: sono obbligatorie per ogni consumer ([R10](overview.md#r10)).
- Allegati: estensioni `jpg, jpeg, png, gif, webp, heic, pdf, gpx, kml`, 20 MB per file, 5 file
  per segnalazione ([R7](overview.md#r7)), valori di default in `config/wm-package.php`.
- Test sul DB `wm_package` (`phpunit.xml.dist`): non creare un `phpunit.xml` locale. I test si
  lanciano da `wm-package/` dentro `php-forestas`:
  `docker exec php-forestas bash -c "cd /var/www/html/forestas/wm-package && vendor/bin/pest --filter=<nome>"`.

## Formato dello schema

Lo stesso degli acquisition form: un array di form, ognuno con `id`, `label` tradotta e `fields`.
Tipi di campo ammessi nelle segnalazioni: `text`, `textarea`, `email`, `select`, `ec_track`,
`file`. `ec_track` è la select dei sentieri dell'App (il client la riempie lui, il valore è l'id
della EcTrack); `file` accetta gli allegati. Esempio, quello che avrà forestas:

```json
[{ "id": "report", "label": {"it": "Segnalazione", "en": "Report"},
   "fields": [
     {"name": "ec_track", "type": "ec_track", "required": false, "label": {"it": "Nome del sentiero"}},
     {"name": "municipality", "type": "text", "required": false, "label": {"it": "Comune o zona di provenienza"}},
     {"name": "nickname", "type": "text", "required": false, "label": {"it": "Il tuo nome o nickname"}},
     {"name": "email", "type": "email", "required": false, "label": {"it": "La tua email"}},
     {"name": "description", "type": "textarea", "required": false, "label": {"it": "La tua segnalazione"}},
     {"name": "files", "type": "file", "required": false, "label": {"it": "File"}}
   ] }]
```

## Contratto dell'API

`POST api/app/{app}/ugc-reports`, multipart:

- `form_id` (string, obbligatorio): l'`id` di un form di `report_form`;
- `data[<name>]` per ogni campo non `file`;
- `files[<name>][]` per ogni campo `file`.

Risposte: `201 {"id": <id>}`; `401` senza credenziali valide; `404` App con le segnalazioni spente
o senza schema, o `form_id` sconosciuto; `422` con gli errori per campo (`data.<name>`,
`files.<name>.<n>`); `429` oltre il throttle `throttle:30,1`.

## Review Focus

1. Un utente con JWT valido su uno shard senza `WM_REPORTS_CLIENT_TOKEN` deve poter inviare: test
   nel Task 4.
2. Una chiave di `data` che lo schema non prevede viene rifiutata, non salvata in silenzio: test
   nel Task 3.
3. Un id di EcTrack di un'altra App viene rifiutato: test nel Task 3.
4. L'email con maiuscole («Mario@X.it») si lega all'utente `mario@x.it`: test nel Task 5.
5. Un'App il cui schema cambia dopo l'invio mostra la segnalazione con lo schema vecchio: test nel
   Task 4.

---

### Task 1: Tabella, modello e colonna dell'App

Realizza la struttura di [R5](overview.md#r5), [R6](overview.md#r6), [R10](overview.md#r10).

**Files:**
- Create: `database/migrations/zz_2026_12_11_000001_create_ugc_reports_table.php.stub`
- Create: `database/migrations/zz_2026_12_11_000002_add_report_form_to_apps_table.php.stub`
- Create: `src/Models/UgcReport.php`
- Create: `database/factories/UgcReportFactory.php` (dove stanno le altre factory del package)
- Modify: `src/Models/App.php`, `src/Models/EcTrack.php`, `src/Models/User.php` (relazioni)
- Test: `tests/Feature/UgcReport/UgcReportModelTest.php`

**Interfaces:**
- Produces: tabella `ugc_reports` con `id`, `app_id` (FK `apps`, `cascadeOnDelete`),
  `ec_track_id` nullable (FK `ec_tracks`, `nullOnDelete`), `user_id` nullable (FK `users`,
  `nullOnDelete`), `form_id` string, `form_schema` jsonb (il form usato, non l'array intero),
  `data` jsonb, timestamps; indice su `lower(data->>'email')` (con `DB::statement`), indici su
  `app_id`, `ec_track_id`, `user_id`.
- Produces: colonna `apps.report_form` text nullable.
- Produces: `UgcReport` con `$casts` `form_schema`/`data` → `array`, `implements HasMedia`, collection
  `default` come gli UGC (stesso disco), relazioni `app()`, `ecTrack()`, `user()`;
  `App::ugcReports()`, `EcTrack::ugcReports()`, `User::ugcReports()` (`HasMany`).

- [ ] **Step 1:** test `it keeps the report when its ec track is deleted` (cancella la EcTrack,
  la segnalazione esiste con `ec_track_id` null) e `it stores data and form schema as arrays`.
- [ ] **Step 2:** lanciarli, devono fallire (tabella assente).
- [ ] **Step 3:** scrivere i due stub e il modello. Verificare che `TestCase` carichi gli stub
  nuovi come gli altri (`#[WithMigration]`).
- [ ] **Step 4:** test verdi.
- [ ] **Step 5:** commit `feat(oc:9129): tabella e modello delle segnalazioni`.

### Task 2: Schema e interruttore sull'App

Realizza [R1](overview.md#r1) e [R2](overview.md#r2).

**Files:**
- Create: `src/Rules/ReportFormSchema.php` (`ValidationRule`)
- Modify: `src/Nova/App.php` (`app_tab()` e `acquisition_form_tab()`)
- Modify: `src/Services/Models/App/AppConfigService.php` (blocco `APP`, accanto agli acquisition form)
- Modify: `resources/lang/*.json`
- Test: `tests/Unit/Rules/ReportFormSchemaTest.php`, `tests/Feature/AppConfigReportsTest.php`

**Interfaces:**
- Produces: `App::reportsEnabled(): bool` (`properties['reports_enabled'] ?? false`) e
  `App::reportForm(string $formId): ?array` (il form con quell'`id`, o null).
- Produces: nel `config.json` `APP.reports_enabled` (sempre, bool) e `APP.report_form` (array
  decodificato, solo se il booleano è acceso e lo schema non è vuoto).

- [ ] **Step 1:** test della regola: rifiuta un campo `type: email` con `name` diverso da `email`;
  rifiuta un campo `name: email` con `type` diverso da `email`; rifiuta un `type` fuori dai sei
  ammessi; rifiuta una `select` senza `values`; accetta lo schema d'esempio del piano e uno schema
  senza campo email.
- [ ] **Step 2:** test del `config.json`: App con booleano spento → `reports_enabled: false` e
  nessuna `report_form`; acceso con schema → entrambe.
- [ ] **Step 3:** lanciarli, devono fallire.
- [ ] **Step 4:** implementare. Nel tab `frontend`:
  `Boolean::make(__('Reports enabled'), 'properties->reports_enabled')->default(false)->hideFromIndex()`;
  nel tab `acquisition_form`: `Code::make(__('Report form'), 'report_form')->language('json')->rules('nullable', 'json', new ReportFormSchema)`.
  Messaggi della regola tradotti.
- [ ] **Step 5:** test verdi.
- [ ] **Step 6:** commit `feat(oc:9129): schema delle segnalazioni sull'App`.

### Task 3: Regole di validazione dallo schema

Realizza [R4](overview.md#r4) e i limiti di [R7](overview.md#r7).

**Files:**
- Create: `src/Services/UgcReport/ReportFormRules.php`
- Modify: `config/wm-package.php` (sezione `reports`)
- Test: `tests/Unit/UgcReport/ReportFormRulesTest.php` (o Feature, se servono EcTrack nel DB)

**Interfaces:**
- Produces: `ReportFormRules::for(App $app, array $form): array` → regole Laravel per `data.*` e
  `files.*`.
- Produces: config `wm-package.reports` = `client_token` (`env('WM_REPORTS_CLIENT_TOKEN')`),
  `allowed_extensions` (lista del piano), `max_file_kb` 20480, `max_files` 5.

Regole per tipo: `text` → `string|max:255`; `textarea` → `string|max:10000`; `email` →
`email`; `select` → `Rule::in` dei `values.*.value`; `ec_track` → `integer` più `Rule::exists`
su `ec_tracks` con `app_id` dell'App; `file` → `files.<name>` `array|max:<max_files>`, ogni
elemento `file|mimes:<allowed>|max:<max_file_kb>`. `required: true` → `required`, altrimenti
`nullable`. `data` accetta solo le chiavi dei campi non file (regola `OnlyAllowedKeys` del package).

- [ ] **Step 1:** test: campo obbligatorio mancante → errore; valore di select fuori elenco →
  errore; `ec_track` di un'altra App → errore; chiave di `data` non prevista → errore; `.svg`
  → errore; 6 file → errore; file da 21 MB → errore; contenuto valido → nessun errore.
- [ ] **Step 2:** lanciarli, devono fallire.
- [ ] **Step 3:** implementare.
- [ ] **Step 4:** test verdi.
- [ ] **Step 5:** commit `feat(oc:9129): validazione delle segnalazioni dallo schema`.

### Task 4: API di invio

Realizza [R3](overview.md#r3), [R5](overview.md#r5), [R7](overview.md#r7) e il legame al salvataggio di [R8](overview.md#r8).

**Files:**
- Create: `src/Http/Middleware/AuthenticateReportClient.php`
- Create: `src/Http/Requests/StoreUgcReportRequest.php`
- Create: `src/Http/Controllers/Api/UgcReportController.php`
- Create: `src/Services/UgcReport/UgcReportService.php`
- Modify: `routes/api.php`
- Test: `tests/Feature/UgcReport/StoreUgcReportTest.php`

**Interfaces:**
- Consumes: `App::reportsEnabled()`, `App::reportForm()`, `ReportFormRules::for()`.
- Produces: `UgcReportService::store(App $app, array $form, array $data, array $files, ?User $user): UgcReport`
  e `UgcReportService::linkUsersByEmail(User $user): int` (usato dal Task 5).

Il middleware accetta la richiesta se il Bearer coincide (`hash_equals`) con `client_token` non
vuoto, altrimenti se `auth('api')->user()` esiste (e lo mette sulla request); altrimenti 401.
`store()` normalizza `data['email']` in minuscolo, scrive `form_schema` = il form usato,
`ec_track_id` dal campo `ec_track`, `user_id` = utente autenticato oppure l'utente con
`lower(email)` uguale; aggiunge i file alla collection `default`.

- [ ] **Step 1:** test: con il token → 201 e riga salvata; con JWT su shard senza token → 201 e
  `user_id` dell'autenticato; senza credenziali → 401; token sbagliato senza JWT → 401; App con
  booleano spento → 404; `form_id` sconosciuto → 404; email di un utente esistente → `user_id`
  scritto; email sconosciuta → `user_id` null e nessun utente creato; dopo aver cambiato
  `report_form` dell'App la segnalazione conserva il `form_schema` vecchio; due file allegati →
  due media sulla segnalazione (dischi finti, come da `TestCase`).
- [ ] **Step 2:** lanciarli, devono fallire.
- [ ] **Step 3:** implementare; rotta
  `Route::middleware(['throttle:30,1', AuthenticateReportClient::class])->post('app/{app}/ugc-reports', [UgcReportController::class, 'store'])->name('ugc_reports.store')`.
- [ ] **Step 4:** test verdi.
- [ ] **Step 5:** commit `feat(oc:9129): API di invio delle segnalazioni`.

### Task 5: Legame dinamico con l'utente

Realizza la parte «utente nato dopo» di [R8](overview.md#r8).

**Files:**
- Create: `src/Observers/UgcReportUserObserver.php`
- Modify: `src/WmPackageServiceProvider.php` (registrazione)
- Test: `tests/Feature/UgcReport/LinkReportsToNewUserTest.php`

**Interfaces:**
- Consumes: `UgcReportService::linkUsersByEmail(User $user): int`.

L'observer ascolta `created` sul modello utente configurato
(`config('auth.providers.users.model')`), non solo sulla classe del package: gli shard usano una
sottoclasse (forestas: `App\Models\User extends Wm\WmPackage\Models\User`) e gli eventi Eloquent
partono col nome della sottoclasse. Aggiorna solo le righe con `user_id` null.

- [ ] **Step 1:** test: segnalazione con `Mario@X.it` senza utente, poi si crea l'utente
  `mario@x.it` → la segnalazione ha il suo `user_id`; una segnalazione già legata a un altro utente
  non cambia.
- [ ] **Step 2:** lanciarlo, deve fallire.
- [ ] **Step 3:** implementare e registrare.
- [ ] **Step 4:** test verde.
- [ ] **Step 5:** commit `feat(oc:9129): legame delle segnalazioni agli utenti registrati dopo`.

### Task 6: Nova

Realizza [R6](overview.md#r6) e [R9](overview.md#r9).

**Files:**
- Create: `src/Nova/UgcReport.php`, `src/Policies/UgcReportPolicy.php`
- Create: `src/Nova/Filters/UgcReportAppFilter.php`, `src/Nova/Filters/UgcReportEcTrackFilter.php`
- Modify: `src/Nova/AbstractUserResource.php` (`HasMany` accanto a «UGC POIs»)
- Modify: `src/Nova/EcTrack.php` (`HasMany`)
- Modify: `src/WmPackageServiceProvider.php` (policy accanto a `AppPolicy`; voce nella sezione
  `UGC` con `injectMenuSectionItems()`, come `Tools`)
- Modify: `resources/lang/*.json`
- Test: `tests/Feature/Nova/UgcReportResourceTest.php`

Campi: App, sentiero, utente (`BelongsTo`, nullable), email (da `data`), `data` e `form_schema`
in sola lettura (`Code` JSON), allegati (`Files`/`Images` sulla collection `default`), data.
Policy: `viewAny`/`view` come gli UGC, `create`/`update` sempre false, `delete` solo
`Administrator`. La cancellazione passa dal modello, così il media library toglie i file.

- [ ] **Step 1:** test: la policy nega `create` e `update` anche all'Administrator; `delete`
  permessa all'Administrator e negata all'Editor; cancellando la segnalazione i suoi media spariscono.
- [ ] **Step 2:** lanciarli, devono fallire.
- [ ] **Step 3:** implementare.
- [ ] **Step 4:** test verdi; prova a mano su forestas: menu UGC, detail view di una EcTrack e di
  un utente con segnalazioni.
- [ ] **Step 5:** commit `feat(oc:9129): segnalazioni in Nova`.

### Task 7: Documentazione d'uso

**Files:**
- Create: `docs/resources/UgcReports.md`: formato dello schema e tipi, contratto dell'API, token
  (`WM_REPORTS_CLIENT_TOKEN`), migrazioni da pubblicare al bump, limiti degli allegati.
- Modify: `CLAUDE.md` (elenco di `docs/resources/`).

- [ ] **Step 1:** scrivere la pagina.
- [ ] **Step 2:** `composer lint` (Pint solo sui file del lavoro: controllare `git status`).
- [ ] **Step 3:** commit `docs(oc:9129): documentazione delle segnalazioni`.
