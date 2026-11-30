> Ticket: oc:9062
> Stato: seguito, con 2 divergenze annotate in notes.md

# Annullamento dell'istanza dal canale SUS — piano del package

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** dare al dominio del Catasto Sentieri uno stato terminale `cancelled` e l'operazione che
ci porta una domanda in compilazione, liberandone il numero del registro, e unificare la
motivazione di chiusura in un solo campo.

**Architecture:** il metodo nuovo del service copia la struttura di `reject()` (transazione, lock,
guardia sullo stato, `release()` del codice attivo) e la ripetibilità di `confirmCompilation()`
(stato di arrivo già raggiunto → `false` invece di eccezione). Il controller del canale segue la
forma di `ConfirmApplicationController`. Nessuna macchina a stati: le guardie restano scritte a
mano, come nel resto del dominio.

**Tech Stack:** PHP 8.4 nel container, Laravel 12, PostgreSQL + PostGIS, Nova 5.7.6, Pest,
Scramble per la documentazione delle API.

**Spec:** [overview.md](overview.md)

## Global Constraints

- PHP minimo dichiarato dal package: `>8.1` — mai `const` dentro un trait.
- Identificatori in inglese ovunque; commenti, docblock e documentazione in italiano.
- Le traduzioni del package stanno in `resources/lang/*.json`, non in `lang/`.
- Nessun commit durante l'esecuzione: i blocchi «Commit» sono istruzioni per il developer.
- Lo stato nuovo ha valore `'cancelled'`; la motivazione unificata si chiama `closure_reason`; la
  reason tecnica dell'evento di rilascio è `'application_cancelled'`.
- Branch: un branch del ticket aperto da `feature/sus-2026-seconda-revisione`, PR verso quel branch.
- I test di questa cartella girano **da dentro il package** (`tests/Pest.php` applica
  `Wm\WmPackage\Tests\TestCase` a tutta la directory), sul database `wm_package`:
  `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry`.

## Review Focus

1. **Domanda senza codice attivo** — `activeCode` è `null` (numero sostituito, domanda importata):
   l'annullamento deve riuscire lo stesso, non andare in errore su `release(null)`. Test in Task 3.
2. **Due annullamenti contemporanei** — il lock deve far vincere uno solo: esattamente una risposta
   con il flag a `false`. Test in Task 3.
3. **Lo stato finisce davvero nel database** — il `CHECK` è l'unico punto che i test con doppi non
   vedono: serve un test che rilegge la riga dal database dopo la chiusura. Test in Task 2.
4. **Motivazione fuori misura o del tipo sbagliato** sull'annullamento — facoltativa non vuol dire
   non validata: `nullable`, `string`, `max:2000` come sul rigetto. Test in Task 4.
5. **Domanda d'ufficio** (`source = 'office'`) — l'annullamento deve rispondere `404`, identico a un
   identificatore inesistente. Test in Task 4.

---

### Task 1: La motivazione di chiusura diventa una sola

Realizza [R7](overview.md#r7). Nessun comportamento cambia: è una rinomina, e la prova è che la
suite esistente resta verde.

**Files:**
- Modify: `database/migrations/trail_registry/zz_2026_09_09_000001_create_trail_applications_table.php.stub:65` (la colonna) e il commento sopra
- Modify: `src/TrailRegistry/Models/TrailApplication.php` (`$fillable`, docblock `@property`)
- Modify: `src/TrailRegistry/TrailRegistryService.php` (l'`update()` dentro `reject()`)
- Modify: `src/Http/Controllers/Api/TrailRegistry/ShowApplicationController.php:233` e i docblock che la nominano
- Modify: `src/TrailRegistry/Nova/TrailApplication.php:168`, `src/TrailRegistry/Nova/Actions/RejectTrailApplication.php`
- Modify: `resources/lang/{it,en,fr,de,es}.json` — la chiave «Rejection reason» diventa «Closure reason»
- Modify: `docs/resources/TrailRegistry.md`
- Test: `tests/Feature/TrailRegistry/TrailApplicationDecisionTest.php`, `ShowApplicationEndpointTest.php`, `ApproveTrailApplicationTest.php`, `TrailRegistryNovaResourcesTest.php`, `TrailRegistryAccessHttpTest.php`

**Interfaces:**
- Consumes: niente.
- Produces: la colonna e l'attributo `closure_reason`; la chiave `closure_reason` nella risposta
  della lettura; `reject(TrailApplication $application, string $reason, ?int $userId = null): void`
  invariata nella firma.

- [ ] **Step 1: rinominare in tutto il package**

Sostituire `rejection_reason` con `closure_reason` e l'etichetta `Rejection reason` con
`Closure reason` in tutti i file elencati, test compresi. Il testo italiano della voce diventa
«Motivazione della chiusura»; le altre quattro lingue seguono con la traduzione corrispondente.

Nel commento dello stub sopra la colonna, dire che il campo vale per entrambe le chiusure — il
rigetto deciso da Forestas e l'annullamento deciso dal canale — e che chi ha deciso lo dice lo
stato.

- [ ] **Step 2: verificare che non resti niente**

Run: `cd wm-package && grep -rn "rejection_reason\|Rejection reason" src tests database resources docs/resources`
Expected: nessun risultato.

- [ ] **Step 3: la suite del Catasto resta verde**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry`
Expected: PASS, nessun test nuovo e nessuno rosso.

- [ ] **Step 4: Commit**

```
feat(oc:9062): la motivazione di chiusura è una sola per rigetto e annullamento
```

---

### Task 2: Lo stato `cancelled`

Realizza la base di [R1](overview.md#r1): il valore esiste nell'enum, è ammesso dal database e ha
un'etichetta.

**Files:**
- Modify: `src/TrailRegistry/Enums/TrailApplicationStatus.php:25` (il caso) e `label()`
- Modify: `database/migrations/trail_registry/zz_2026_09_09_000001_create_trail_applications_table.php.stub:90-92` (il `CHECK`)
- Modify: `src/TrailRegistry/Database/Factories/TrailApplicationFactory.php` (lo state `cancelled()`)
- Modify: `resources/lang/{it,en,fr,de,es}.json` (la voce «Cancelled»)
- Test: `tests/Unit/TrailRegistry/TrailRegistryEnumsTest.php`, `tests/Feature/TrailRegistry/TrailApplicationStatusLabelTest.php`

**Interfaces:**
- Consumes: Task 1 (`closure_reason`).
- Produces: `TrailApplicationStatus::Cancelled` con valore `'cancelled'`;
  `TrailApplicationFactory::cancelled()`.

- [ ] **Step 1: scrivere i test che falliscono**

Nel test dell'enum, che il quinto caso esista e che la sua `label()` non sia la chiave grezza. E
il test che il database lo accetta — è il punto che nessun doppio copre:

```php
it('accepts the cancelled status in the database', function () {
    $application = TrailApplication::factory()->cancelled()->create();

    expect(DB::table('trail_applications')->where('id', $application->getKey())->value('status'))
        ->toBe('cancelled');
});
```

- [ ] **Step 2: verificare che falliscano**

Run: `cd wm-package && vendor/bin/pest tests/Unit/TrailRegistry tests/Feature/TrailRegistry/TrailApplicationStatusLabelTest.php`
Expected: FAIL — il caso dell'enum non esiste.

- [ ] **Step 3: aggiungere il caso, l'etichetta e il valore nel `CHECK`**

`case Cancelled = 'cancelled';` in coda ai quattro, il ramo corrispondente in `label()` con
`__('Cancelled')`, e `'cancelled'` dentro `trail_applications_status_check` nello stub. Nel
docblock dell'enum, che dichiara «Quattro valori», aggiornare il conto e dire cos'è il quinto: la
domanda chiusa dal canale prima della trasmissione.

Lo state della factory porta `status` a `Cancelled`.

- [ ] **Step 4: verificare che passino**

Run: `cd wm-package && vendor/bin/pest tests/Unit/TrailRegistry tests/Feature/TrailRegistry`
Expected: PASS.

- [ ] **Step 5: Commit**

```
feat(oc:9062): lo stato cancelled nell'enum e nel vincolo della tabella
```

---

### Task 3: L'annullamento nel service

Realizza [R1](overview.md#r1), [R2](overview.md#r2), [R3](overview.md#r3),
[R4](overview.md#r4).

**Files:**
- Modify: `src/TrailRegistry/TrailRegistryService.php` (metodo nuovo, accanto a `reject()`)
- Test: `tests/Feature/TrailRegistry/TrailApplicationCancellationTest.php` (nuovo)

**Interfaces:**
- Consumes: Task 2 (`TrailApplicationStatus::Cancelled`), Task 1 (`closure_reason`),
  `release(TrailRegistryCode $code, string $reason, ?int $userId = null): TrailRegistryCode`.
- Produces: `cancel(TrailApplication $application, ?string $closureReason = null, ?int $userId = null): bool`
  — `true` se l'ha chiusa questa chiamata, `false` se era già chiusa. Solleva
  `InvalidTrailApplicationTransitionException::forAction($status, 'annullare')` dagli altri stati.

- [ ] **Step 1: scrivere i test che falliscono**

```php
it('cancels an application under compilation and frees its number', function () { /* stato Cancelled, closure_reason salvata, codice Released con reason application_cancelled */ });
it('returns false when the application is already cancelled', function () { /* seconda chiamata: false, nessun evento nuovo sul codice */ });
it('refuses to cancel an application that is not under compilation', function () { /* under_review, approved, rejected: eccezione, stato invariato */ });
it('cancels an application that has no active code', function () { /* activeCode null: riesce, nessun errore */ });
it('lets only one of two concurrent cancellations win', function () { /* due chiamate, esattamente un true */ });
it('accepts a cancellation without a reason', function () { /* closure_reason resta null */ });
```

- [ ] **Step 2: verificare che falliscano**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry/TrailApplicationCancellationTest.php`
Expected: FAIL — il metodo non esiste.

- [ ] **Step 3: implementare `cancel()` in `TrailRegistryService`**

Dentro `DB::transaction()`: rileggere con `lockForUpdate()` (se la riga non c'è, `ModelNotFoundException`
come in `confirmCompilation()`); se lo stato è già `Cancelled` restituire `false` senza scrivere; se
non è `UnderCompilation` sollevare `InvalidTrailApplicationTransitionException::forAction($current, 'annullare')`;
liberare il codice attivo **solo se non è `null`**, con reason `'application_cancelled'`; aggiornare
`status` e `closure_reason`; restituire `true`. Allineare l'istanza in mano al chiamante come fa
`reject()` in coda al metodo.

- [ ] **Step 4: verificare che passino**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry`
Expected: PASS.

- [ ] **Step 5: Commit**

```
feat(oc:9062): il service chiude una domanda in compilazione e libera il numero
```

---

### Task 4: La chiamata del canale

Realizza [R1](overview.md#r1), [R4](overview.md#r4), [R5](overview.md#r5) dal lato HTTP.

**Files:**
- Create: `src/Http/Requests/TrailRegistry/CancelApplicationRequest.php`
- Create: `src/Http/Controllers/Api/TrailRegistry/CancelApplicationController.php`
- Test: `tests/Feature/TrailRegistry/CancelApplicationEndpointTest.php` (nuovo)

**Interfaces:**
- Consumes: Task 3 (`cancel()`), il trait `Concerns\AuthorizesApiChannelApplication`, il trait
  `ResolvesConfiguredApplication`.
- Produces: `CancelApplicationController::__invoke(CancelApplicationRequest $request, TrailApplication $application): JsonResponse`,
  che risponde `200` con `id`, `status` e `already_cancelled`.

- [ ] **Step 1: scrivere i test che falliscono**

Registrare la rotta al volo come fa `ConfirmApplicationEndpointTest` (le rotte vivono nello shard).

```php
it('cancels an application under compilation', function () { /* 200, status cancelled, already_cancelled false */ });
it('answers the same way when called twice', function () { /* 200, already_cancelled true */ });
it('refuses a reason longer than the limit', function () { /* 2001 caratteri: 422 */ });
it('refuses a reason that is not a string', function () { /* array: 422 */ });
it('conflicts on an application already submitted', function () { /* 409 */ });
it('hides an application that is not from this channel', function () { /* source office: 404, stesso corpo di un id inesistente */ });
```

- [ ] **Step 2: verificare che falliscano**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry/CancelApplicationEndpointTest.php`
Expected: FAIL — la classe non esiste.

- [ ] **Step 3: scrivere la Request**

`CancelApplicationRequest extends FormRequest`, con `use AuthorizesApiChannelApplication`. Ha un
`rules()` — a differenza di `ApiChannelApplicationRequest`, che non ce l'ha apposta — perché questa
chiamata un `422` può darlo: `'closure_reason' => ['nullable', 'string', 'max:2000']`.

Il campo in ingresso si chiama `closure_reason`, come la colonna e come il campo della rotta di
collaudo dello shard: un nome solo per lo stesso dato, in ogni direzione.

- [ ] **Step 4: scrivere il controller**

Sul modello di `ConfirmApplicationController`: attributo `#[Group(name: 'Applications', …)]`,
`use ResolvesConfiguredApplication`, costruttore con `TrailRegistryService`. Cattura
`InvalidTrailApplicationTransitionException` e risponde `409` con un messaggio tradotto che dice
che la domanda è già stata trasmessa o decisa e non si può più annullare.

Il docblock Scramble, in italiano, dice: che si annulla solo una domanda in compilazione; che il
numero del registro torna disponibile; che la chiamata è ripetibile e `already_cancelled` distingue
i due casi; che da `cancelled` non si torna indietro; che il riferimento della pratica resta legato
a questa domanda e una creazione con lo stesso riferimento continuerà a rispondere `422`; e
l'esempio `curl` come negli altri controller del canale. Gli attributi `#[Response]` per `404`,
`409` e `422` seguono la forma della conferma.

- [ ] **Step 5: verificare che passino**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry`
Expected: PASS.

- [ ] **Step 6: Commit**

```
feat(oc:9062): la chiamata di annullamento del canale SUS
```

---

### Task 5: Cosa dicono i rifiuti su una domanda annullata

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-5-cosa-dicono-i-rifiuti-su-una-domanda-annullata)

Realizza [R8](overview.md#r8).

**Files:**
- Modify: `src/Http/Controllers/Api/TrailRegistry/PatchApplicationController.php:218,259`
- Modify: `src/Http/Controllers/Api/TrailRegistry/StoreAttachmentController.php:123,146`
- Modify: `src/Http/Controllers/Api/TrailRegistry/ConfirmApplicationController.php` (il ramo `409`)
- Modify: `resources/lang/{it,en,fr,de,es}.json`
- Test: `tests/Feature/TrailRegistry/PatchApplicationTest.php`, `StoreAttachmentTest.php`, `ConfirmApplicationEndpointTest.php`

**Interfaces:**
- Consumes: Task 2, Task 3.
- Produces: niente di nuovo verso gli altri task.

- [ ] **Step 1: scrivere i test che falliscono**

Per ciascuna delle tre chiamate, su una domanda `cancelled`: `409` con un messaggio **diverso** da
quello che riceve una domanda `under_review`.

- [ ] **Step 2: verificare che falliscano**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry/PatchApplicationTest.php tests/Feature/TrailRegistry/StoreAttachmentTest.php tests/Feature/TrailRegistry/ConfirmApplicationEndpointTest.php`
Expected: FAIL — oggi il messaggio è lo stesso.

- [ ] **Step 3: far risalire lo stato fino alla risposta**

La guardia della patch restituisce oggi `['closed', false]` per qualunque stato diverso da
`UnderCompilation`, e quella degli allegati `'closed'`: va distinto il caso annullato, aggiungendo
un esito proprio (`'cancelled'`) accanto a `'closed'` e un ramo nel `match`/`if` che traduce
l'esito in risposta. La conferma distingue già nel suo `catch`: lì basta scegliere il messaggio in
base allo stato della domanda.

I tre messaggi nuovi dicono che la domanda è stata annullata e non accetta più, rispettivamente,
modifiche, allegati, la trasmissione. Vanno aggiunti nelle cinque lingue.

- [ ] **Step 4: verificare che passino**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry`
Expected: PASS.

- [ ] **Step 5: Commit**

```
feat(oc:9062): i rifiuti su una domanda annullata dicono che è annullata
```

---

### Task 6: Il riferimento di una domanda annullata

Realizza [R9](overview.md#r9).

**Files:**
- Modify: `src/Http/Controllers/Api/TrailRegistry/StoreApplicationController.php:423` (`referenceAlreadyUsed()`) e il docblock delle righe 67-80
- Modify: `resources/lang/{it,en,fr,de,es}.json`
- Test: `tests/Feature/TrailRegistry/StoreApplicationTest.php`

**Interfaces:**
- Consumes: Task 2.
- Produces: niente di nuovo.

- [ ] **Step 1: scrivere il test che fallisce**

```php
it('says the application found is cancelled when its reference is reused', function () { /* 422, id della domanda annullata, e un messaggio che dice che è annullata */ });
```

E che per una domanda **non** annullata il messaggio resti quello di oggi.

- [ ] **Step 2: verificare che fallisca**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry/StoreApplicationTest.php`
Expected: FAIL.

- [ ] **Step 3: distinguere il messaggio**

`referenceAlreadyUsed()` riceve già la domanda trovata: scegliere il testo in base al suo stato. Il
messaggio per la domanda annullata dice che esiste già una domanda con quel riferimento, che è
stata annullata, e che non si può riprendere da lì. Aggiornare il docblock della creazione, che
oggi dice solo «si richiama con lo stesso `reference` e si ottiene l'identificatore della domanda
nata, da cui si prosegue»: va detto che su una domanda annullata quel proseguimento non c'è.

- [ ] **Step 4: verificare che passi**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry`
Expected: PASS.

- [ ] **Step 5: Commit**

```
feat(oc:9062): il riferimento riusato dice che la domanda trovata è annullata
```

---

### Task 7: Nova e la lettura dello stato

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-7-nova-e-la-lettura-dello-stato)

Realizza [R6](overview.md#r6).

**Files:**
- Modify: `src/TrailRegistry/Nova/TrailApplication.php:168-171` (il `canSee` del campo della motivazione)
- Modify: `src/Http/Controllers/Api/TrailRegistry/ShowApplicationController.php:66-73,147-151,225-234`
- Modify: `docs/resources/TrailRegistry.md`
- Test: `tests/Feature/TrailRegistry/TrailRegistryNovaResourcesTest.php`, `ShowApplicationEndpointTest.php`

**Interfaces:**
- Consumes: Task 1, Task 2, Task 3.
- Produces: niente di nuovo.

- [ ] **Step 1: scrivere i test che falliscono**

Che su una domanda `cancelled` il campo della motivazione sia visibile in Nova; che le Action di
approvazione e rigetto **non** siano eseguibili (è già vero per via di `$onlyUnderReview`: il test
lo fissa perché resti vero); e che la lettura restituisca `status: 'cancelled'` con
`closure_reason` valorizzata.

- [ ] **Step 2: verificare che falliscano**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry/TrailRegistryNovaResourcesTest.php tests/Feature/TrailRegistry/ShowApplicationEndpointTest.php`
Expected: FAIL sul campo Nova, che oggi `canSee` solo su `Rejected`.

- [ ] **Step 3: allargare la visibilità e documentare lo stato**

Il `canSee` del campo passa da «stato uguale a `Rejected`» a «stato fra `Rejected` e `Cancelled`».
Nella lettura, `closure_reason` esce valorizzata negli stessi due stati e `null` altrove; il
docblock della sezione «Lo stato» e l'annotazione `@var` dei valori possibili accolgono
`cancelled`, dicendo che è terminale e deciso dal canale, non da Forestas.

- [ ] **Step 4: verificare che passino**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry`
Expected: PASS.

- [ ] **Step 5: Commit**

```
feat(oc:9062): lo stato annullato in Nova e nella lettura della domanda
```

---

### Task 8: Verifica finale del package

- [ ] **Step 1: la suite del Catasto**

Run: `cd wm-package && vendor/bin/pest tests/Feature/TrailRegistry tests/Unit/TrailRegistry`
Expected: PASS.

- [ ] **Step 2: PHPStan**

Run: `cd wm-package && composer analyse`
Expected: nessun errore nuovo rispetto alla baseline.

- [ ] **Step 3: formattazione, solo sui file toccati**

Run: `cd wm-package && vendor/bin/pint <i file di questo lavoro>`
Expected: nessuna modifica fuori dai file della feature — `composer format` senza scope
riformatterebbe l'intero repo.
