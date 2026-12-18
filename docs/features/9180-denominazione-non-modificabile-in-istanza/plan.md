> Ticket: oc:9180
> Stato: seguito senza divergenze; il Task 4 si fa dopo il merge del package

# Denominazione modificabile sulle istanze d'ufficio — piano di implementazione

> **Per chi esegue:** sotto-skill `superpowers:executing-plans`. I passi usano le checkbox
> (`- [ ]`). **Nessun commit durante l'esecuzione**: le righe «Commit» sono il messaggio che userà
> il dev, non un comando da lanciare.

**Obiettivo:** nel form di edit Nova di un'istanza `office` in istruttoria compare la
Denominazione, modificabile con le regole del form di creazione.

**Architettura:** tutto nella Resource `TrailApplication` del package. `fieldsForUpdate()` mette
la Denominazione davanti ai valori manuali DEM solo quando `source` è `office`; il Field è
costruito da un metodo unico, condiviso con `fieldsForCreate()`, così le regole non si sdoppiano.
`authorizedToUpdate()` non cambia. Forestas riceve solo il nuovo puntatore del submodule.

**Stack:** Laravel, Nova 5, Pest, PostgreSQL + PostGIS.

**Spec:** [overview.md](overview.md)

## Vincoli globali

- PHP `>8.1`: niente `const` dentro un trait; la costante va sul modello.
- Le geometrie PostGIS non passano mai attraverso l'ORM: il form non deve contenere `geometry`.
- Identificatori in inglese; commenti, docblock e documentazione in italiano.
- Nessuna stringa nuova da tradurre: la chiave `Designation` esiste già in
  `resources/lang/{de,en,es,fr,it}.json`.
- I test girano da dentro il package (`cd wm-package && vendor/bin/pest …`, nel container
  `php-forestas`), contro il database `wm_package` di `phpunit.xml.dist`. Prima di lanciarli:
  `ls wm-package/phpunit.xml` deve rispondere «No such file» (un `phpunit.xml` locale
  scavalcherebbe le righe `DB_*`). Nessun test di questo piano crea un'App con
  `native_app_deep_link_enabled = true`.

## Focus della review

1. Un PUT di Nova che omette i valori manuali li azzera: i test di update mandano i valori
   esistenti, e il comportamento di Nova non cambia con questo lavoro.
2. Un'istanza `api` che riceve `name` nel PUT non deve cambiarlo: Nova riempie solo i Field del
   form, e un test lo fissa (Task 2).
3. Denominazione vuota o oltre i 255 caratteri: 422, non un salvataggio (Task 2).
4. Geometria identica dopo il salvataggio, confrontata con `ST_AsText` letto dal DB (Task 2).
5. Un'istanza `office` approvata resta 403 al PUT (Task 2).

---

### Task 1: Denominazione nel form di edit delle istanze `office`

Realizza [R1](overview.md#r1) e [R3](overview.md#r3).

**File:**
- Modifica: `src/TrailRegistry/Models/TrailApplication.php`
- Modifica: `src/TrailRegistry/Nova/TrailApplication.php`
- Modifica: `docs/resources/TrailRegistry.md` (righe sulla modifica dell'istanza, oggi «solo nei nove
  valori manuali del tab»)
- Test: `tests/Feature/TrailRegistry/TrailApplicationDemTabTest.php`

**Interfacce:**
- Produce: `TrailApplication::SOURCE_OFFICE = 'office'` (costante pubblica sul modello);
  `protected function designationField(): Text` sulla Resource.

- [ ] **Passo 1: scrivi i test che falliscono**

  Aggiungi un helper accanto a `resourceFor()`:
  `resourceForSource(string $source, TrailApplicationStatus $status = TrailApplicationStatus::UnderReview)`.

  Rinomina il test esistente in `il form di modifica di un istanza dello sportello contiene solo i
  nove valori manuali`, usando `resourceForSource('api')`. Le asserzioni restano quelle di oggi.

  Aggiungi:

  ```php
  it('il form di modifica di un istanza d ufficio contiene la denominazione e i nove valori manuali', function () {
      $fields = collect(resourceForSource('office')->fieldsForUpdate(NovaRequest::create('/')));
      $attributes = $fields->map(fn (Field $f) => $f->attribute);

      expect($attributes)->toHaveCount(10)
          ->and($attributes->first())->toBe('name')
          ->and($attributes->slice(1)->every(fn ($a) => str_starts_with($a, 'properties->manual_data->')))->toBeTrue()
          ->and($fields->first()->rules)->toBe(['required', 'max:255']);
  });
  ```

- [ ] **Passo 2: lancia i test e verifica che falliscano**

  `vendor/bin/pest tests/Feature/TrailRegistry/TrailApplicationDemTabTest.php`
  Atteso: FAIL sul test nuovo (9 Field invece di 10).

- [ ] **Passo 3: implementa**

  - Modello: `public const SOURCE_OFFICE = 'office';`, con un docblock che dica chi scrive quel
    valore.
  - Resource: `designationField(): Text` restituisce
    `Text::make(__('Designation'), 'name')->rules('required', 'max:255')`; `fieldsForCreate()` lo
    usa al posto della riga attuale.
  - `fieldsForUpdate()`: se `$this->resource->source === TrailApplicationModel::SOURCE_OFFICE`,
    restituisce `[$this->designationField(), ...$this->manualDemFields()]`, altrimenti solo
    `manualDemFields()`.
  - `beforeCreate()` scrive `TrailApplicationModel::SOURCE_OFFICE` invece del letterale.
  - Riscrivi il docblock di `authorizedToUpdate()` («solo nei valori manuali del tab DEM») e
    aggiungine uno a `fieldsForUpdate()`: Denominazione solo sulle istanze d'ufficio, perché il nome
    di un'istanza `api` lo consegna lo sportello; geometria mai, perché cambierebbe settore e
    prefisso del codice (oc:8571, oc:9180).
  - `docs/resources/TrailRegistry.md`: la frase «Si modifica solo in istruttoria, e solo nei nove
    valori manuali del tab» diventa: in istruttoria si modificano i nove valori manuali del tab e,
    sulle istanze d'ufficio, la Denominazione (oc:9180).

- [ ] **Passo 4: lancia i test e verifica che passino**

  `vendor/bin/pest tests/Feature/TrailRegistry/TrailApplicationDemTabTest.php tests/Feature/TrailRegistry/TrailApplicationCreateFormTest.php`
  Atteso: PASS, compreso «chiede all operatore solo denominazione e geometria».

- [ ] **Passo 5: commit (lo fa il dev)**

  `fix(oc:9180): denominazione modificabile in istruttoria sulle istanze d'ufficio`

### Task 2: Il salvataggio dal form vero di Nova

Realizza [R2](overview.md#r2), [R3](overview.md#r3) e [R4](overview.md#r4) sugli endpoint di
Nova, dove passano PUT, validazione e autorizzazione.

**File:**
- Test: `tests/Feature/TrailRegistry/TrailRegistryAccessHttpTest.php` (stesso impianto: ruoli,
  `creaActionEvents()`, `Nova::resources(...)`)

**Interfacce:**
- Consuma: `TrailApplication::SOURCE_OFFICE` (Task 1).

- [ ] **Passo 1: scrivi i test**

  Geometria impostata con SQL puro come in `ApproveTrailApplicationTest`
  (`MULTILINESTRING Z ((1 1 0, 2 2 0))`) e letta prima e dopo con
  `SELECT ST_AsText(geometry) AS wkt FROM trail_applications WHERE id = ?`.

  - `un Editor rinomina un istanza d ufficio in istruttoria e la geometria non cambia`: PUT con
    `name = 'Sentiero del Monte Linas'` e un valore manuale (es. `properties->manual_data->distance`
    = `12.5`) → 200; `name` aggiornato, `wkt` identico, valore manuale salvato.
  - `la denominazione di un istanza d ufficio e obbligatoria e lunga al massimo 255 caratteri`: PUT
    con `name = ''` e con `str_repeat('a', 256)` → 422 con errore su `name`; `name` invariato.
  - `il nome di un istanza dello sportello non cambia dal form di Nova`: istanza `api`, PUT con
    `name = 'Altro'` → 200, `name` invariato.
  - `un Editor non puo modificare un istanza d ufficio approvata`: `source = office`, stato
    `Approved` → 403.

- [ ] **Passo 2: lancia i test**

  `vendor/bin/pest tests/Feature/TrailRegistry/TrailRegistryAccessHttpTest.php`
  Atteso: PASS. Se il primo test fallisce sul `wkt`, fermati e segnalalo: è il rischio
  «geometria via Eloquent» della overview, e va portato al dev prima di qualunque correzione.

- [ ] **Passo 3: commit (lo fa il dev)**

  Nello stesso commit del Task 1.

### Task 3: Il nome nuovo arriva al registro e all'EcTrack

Realizza [R5](overview.md#r5). Nessun codice di produzione: il comportamento esiste già, il test
lo fissa per il caso della rinomina.

**File:**
- Test: `tests/Feature/TrailRegistry/ApproveTrailApplicationTest.php` (impianto esistente:
  `Bus::fake()`, settore `ZNUB5`, codice riservato in `beforeEach`)

- [ ] **Passo 1: scrivi il test**

  `dopo una rinomina il registro mostra il nome nuovo e l EcTrack nasce con quello`: cambia `name`
  dell'istanza in `'Sentiero del Monte Linas'` con `update()`; il codice riservato
  (`$this->code->refresh()`) ha `denomination` uguale al nome nuovo; approva con l'Action come gli
  altri test del file; l'EcTrack creata ha `getTranslation('name', 'it')` uguale al nome nuovo.

- [ ] **Passo 2: lancia il test**

  `vendor/bin/pest tests/Feature/TrailRegistry/ApproveTrailApplicationTest.php`
  Atteso: PASS.

- [ ] **Passo 3: analisi statica e cartella intera**

  `vendor/bin/pest tests/Feature/TrailRegistry` → PASS; `composer analyse` → nessun errore nuovo
  sui file toccati.

### Task 4: Puntatore in forestas e prova a mano su forestas.dev

Prepara la verifica a mano di [R1](overview.md#r1) e [R2](overview.md#r2).

- [ ] **Passo 1:** dopo il merge del package, il puntatore di `wm-package` in forestas va in un
  commit suo, nella stessa PR dello shard (`fix(oc:9180): aggiorna wm-package`).
- [ ] **Passo 2 (dev, dopo il deploy su dev):** su forestas.dev crea un'istanza «TEST oc:9180»,
  apri l'edit, verifica Denominazione e valori manuali, rinominala, controlla la mappa e il codice
  nel registro, poi respingila.
