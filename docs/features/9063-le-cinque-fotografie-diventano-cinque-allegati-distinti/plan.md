> Ticket: oc:9063
> Stato: seguito, con 2 divergenze annotate in notes.md

# Le cinque fotografie diventano cinque allegati distinti — piano (wm-package)

> **Per chi esegue:** i task si fanno in ordine, uno per volta, con il ciclo test-first. I commit
> indicati nei task sono **istruzioni testuali, non azioni da eseguire**: durante l'esecuzione non
> si committa. Il primo commit lo fa il dev alla chiusura.

**Obiettivo:** dividere la collection `photos` dell'istanza di accatastamento in cinque collection
a file singolo `photo_1` … `photo_5`, così che una fotografia si sostituisca rimandandola, come
ogni altro allegato del canale.

**Approccio:** nessun meccanismo nuovo. Le cinque collection entrano in `SINGLE_FILE_COLLECTIONS`,
e da lì la sostituzione, l'elenco delle collection ammesse dalla Request e le chiavi della lettura
si aggiornano da sé. Si tolgono i tre pezzi che esistevano solo per la collection condivisa.

**Specifica:** [overview.md](overview.md). Lo shard ha il suo piano:
[forestas/docs/features/9063-le-cinque-fotografie-diventano-cinque-allegati-distinti/plan.md](../../../../docs/features/9063-le-cinque-fotografie-diventano-cinque-allegati-distinti/plan.md).

## Vincoli globali

- **`UgcMediaHashService`, `UgcController` e `UgcDuplicatesService` non si aprono.** Di
  deduplicazione si toglie solo `TrailApplication::addPhoto()` e
  `StoreAttachmentController::storePhoto()`, che stanno nel dominio Catasto.
- **I cinque nomi si scrivono una volta sola**, in `PHOTO_COLLECTIONS`. Ogni altro elenco lo
  distende con `...self::PHOTO_COLLECTIONS`. Mai cinque nomi a mano: è la mitigazione di
  [R7](overview.md#r7) e dell'unico rischio irreversibile del lavoro.
- **Le traduzioni vanno in tutti e cinque i file** `resources/lang/{en,it,fr,de,es}.json`. Una
  chiave scritta altrove viene ignorata in silenzio.
- **Identificatori in inglese**, sempre. Commenti, docblock, nomi dei test e documentazione in
  italiano, come il resto del dominio.
- **Nessun commit durante l'esecuzione**, in nessun task, nemmeno alla fine di uno.
- I test girano nel container dello shard: `docker exec -it php-forestas bash`, poi da
  `wm-package/` `vendor/bin/pest --filter=<nome>`. Prima di lanciare la suite vale la regola di
  isolamento del DB in `.claude/rules/test.md`.

## A cosa guardare in review

- Una collection fotografica che non finisce in `COLLECTIONS_NOT_COPIED_ON_APPROVAL`: il Task 1 la
  pina con un test, perché l'errore non darebbe nessun segnale e la copia non si disfa.
- Una chiamata con il vecchio `photos`: deve essere rifiutata, non silenziosamente accettata in una
  collection non registrata.
- La conferma di un'istanza con una fotografia su `photo_3` e `photo_1` vuota: deve essere
  rifiutata, ed è il caso limite della decisione presa su [R3](overview.md#r3).
- Le etichette Nova in una lingua diversa dall'inglese: se manca la chiave, Nova mostra la chiave.
- Un test che usa `addPhoto()`: il metodo non esiste più, e sono quattro i file che lo chiamano.

---

### Task 1: Le cinque collection nascono nel model

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-1-le-cinque-collection-nascono-nel-model)

**Requisiti:** [R2](overview.md#r2), [R3](overview.md#r3), [R7](overview.md#r7)

**File** (repo `wm-package`):
- Modifica: `src/TrailRegistry/Models/TrailApplication.php` — costanti (righe 75-120),
  `registerMediaCollections()` (170-184), `addPhoto()` (186-219, da togliere),
  `requiredAttachments()`
- Test: `tests/Feature/TrailRegistry/TrailApplicationMediaTest.php`

**Interfacce prodotte:** `TrailApplication::PHOTO_1_COLLECTION` … `PHOTO_5_COLLECTION` (stringhe
`'photo_1'` … `'photo_5'`), `TrailApplication::PHOTO_COLLECTIONS` (list delle cinque, in ordine).
`PHOTOS_COLLECTION` e `addPhoto()` non esistono più.

- [ ] **Step 1: riscrivi i test di `TrailApplicationMediaTest.php`**

I tre test della deduplicazione — «non aggiunge due volte la stessa foto reinviata», «aggiunge una
fotografia che non c era», «scrive l hash della foto, cosi che il confronto dopo non riapra il
file» — si cancellano: verificano un comportamento che [R4](overview.md#r4) toglie.

«registra le sei collection dell istanza» diventa «registra le dieci collection dell istanza», e
«tiene un solo file nelle collection documentali, piu di uno nella galleria» diventa:

```php
it('tiene un solo file in ogni collection dell istanza', function () {
    // ogni collection registrata, fotografie comprese, sostituisce invece di sommare
});
```

Più il test che pina il rischio irreversibile:

```php
it('tiene fuori dal sentiero pubblicato ogni allegato dell istruttoria', function () {
    $registered = collect((new TrailApplication)->getRegisteredMediaCollections())
        ->pluck('name')
        ->reject(fn (string $name) => $name === TrailApplication::ORIGINAL_GEOMETRY_COLLECTION);

    expect($registered->diff(TrailApplication::COLLECTIONS_NOT_COPIED_ON_APPROVAL))->toBeEmpty();
});
```

- [ ] **Step 2: lancia i test e verifica che falliscano**

`vendor/bin/pest --filter=TrailApplicationMediaTest` — attesi errori su `PHOTO_COLLECTIONS` non
definita.

- [ ] **Step 3: scrivi le costanti**

Al posto di `PHOTOS_COLLECTION`: cinque costanti `PHOTO_1_COLLECTION = 'photo_1'` …
`PHOTO_5_COLLECTION = 'photo_5'`, più `PHOTO_COLLECTIONS` che le elenca in ordine. Il docblock
dice che i cinque posti vengono dal campo 70 del Format e che l'elenco è l'unico punto in cui i
nomi si scrivono.

`SINGLE_FILE_COLLECTIONS` e `COLLECTIONS_NOT_COPIED_ON_APPROVAL` aggiungono
`...self::PHOTO_COLLECTIONS`.

- [ ] **Step 4: togli l'eccezione da `registerMediaCollections()`**

Via la riga `$this->addMediaCollection(self::PHOTOS_COLLECTION);` e il commento che la spiegava:
il ciclo su `SINGLE_FILE_COLLECTIONS` ora le registra tutte.

- [ ] **Step 5: `requiredAttachments()` prende `PHOTO_1_COLLECTION`**

Al posto di `PHOTOS_COLLECTION`. Le altre quattro non entrano: sono facoltative.

- [ ] **Step 6: cancella `addPhoto()`**

Il metodo e il suo docblock, righe 186-219. `UgcMediaHashService` non si tocca: resta importato
solo se altri punti del file lo usano, altrimenti via anche l'`use`.

- [ ] **Step 7: lancia i test e verifica che passino**

`vendor/bin/pest --filter=TrailApplicationMediaTest` — atteso PASS.

- [ ] **Step 8: commit** (istruzione, non da eseguire)

`feat(oc:9063): le fotografie dell istanza diventano cinque collection a file singolo`

---

### Task 2: Il canale carica e sostituisce le fotografie come gli altri allegati

**Requisiti:** [R1](overview.md#r1), [R2](overview.md#r2), [R4](overview.md#r4)

**File** (repo `wm-package`):
- Modifica: `src/Http/Requests/TrailRegistry/StoreAttachmentRequest.php:33-45`
- Modifica: `src/Http/Controllers/Api/TrailRegistry/StoreAttachmentController.php` — `MAX_PHOTOS`
  (37), la riga `'limit'` del `match` (147), l'`if` sulle fotografie (128-130), `storePhoto()`
  (154-187), l'annotazione dei valori ammessi (206) e il docblock delle collection
- Test: `tests/Feature/TrailRegistry/StoreAttachmentTest.php`

**Interfacce consumate:** `PHOTO_COLLECTIONS` dal Task 1.
**Interfacce prodotte:** `StoreAttachmentRequest::collections()` restituisce nove nomi — i quattro
documenti più le cinque fotografie.

- [ ] **Step 1: riscrivi i test di `StoreAttachmentTest.php`**

Si cancellano i tre test del limite e della deduplicazione: «non conta due volte la stessa
fotografia rimandata dopo un timeout», «accetta cinque fotografie distinte e rifiuta la sesta»,
«lascia passare il rinvio della quinta fotografia quando il limite e raggiunto».

Si aggiungono:

```php
it('sostituisce la fotografia rimandata sulla stessa collection', function () {
    postAttachment($application, ['collection' => 'photo_3', 'file' => distinctPhoto('sbiadita')])->assertCreated();
    postAttachment($application, ['collection' => 'photo_3', 'file' => distinctPhoto('buona')])
        ->assertCreated()->assertExactJson(['collection' => 'photo_3', 'count' => 1]);

    expect($application->fresh()->getMedia('photo_3'))->toHaveCount(1);
});

it('non tocca le altre fotografie quando ne sostituisce una', function () {
    // photo_1 e photo_2 caricate, poi photo_2 rimandata: photo_1 resta quella di prima
});

it('accetta la stessa fotografia su due collection diverse', function () {
    // stesso contenuto su photo_1 e photo_4: due file, due collection, nessun errore
});

it('rifiuta il vecchio nome della collection delle fotografie', function () {
    postAttachment($application, ['collection' => 'photos', 'file' => distinctPhoto('vecchia')])
        ->assertStatus(422)->assertJsonValidationErrors('collection');
});
```

Nei test esistenti che usano `'photos'` — «rifiuta la fotografia se la domanda e stata trasmessa
dopo il controllo iniziale», riga 231 — il nome diventa `'photo_1'`.

- [ ] **Step 2: lancia i test e verifica che falliscano**

`vendor/bin/pest --filter=StoreAttachmentTest` — atteso `422` su `photo_3`, che la Request non
ammette ancora.

- [ ] **Step 3: `collections()` restituisce i nove nomi**

Togli l'aggiunta esplicita di `PHOTOS_COLLECTION`: le fotografie ora arrivano da
`SINGLE_FILE_COLLECTIONS`, quindi basta la differenza con `ORIGINAL_GEOMETRY_COLLECTION`. Aggiorna
il docblock del metodo.

- [ ] **Step 4: togli il ramo speciale dal controller**

Via l'`if` che manda le fotografie a `storePhoto()`, via `storePhoto()` e il suo docblock, via
`MAX_PHOTOS` e la riga `'limit'` del `match`. Le fotografie cadono nel ramo comune, quello con il
commento «Collection a file singolo: un reinvio sostituisce, non affianca». L'`use` di
`UgcMediaHashService` sparisce dal file; **il servizio no**.

- [ ] **Step 5: aggiorna il docblock e l'annotazione delle collection ammesse**

Il docblock della chiamata, che Scramble pubblica, elenca i valori di `collection` con il numero di
campo del Format: le cinque fotografie sono il campo 70, la prima obbligatoria. Anche
l'annotazione `@var` alla riga 206 passa da `'photos'` ai cinque nomi.

- [ ] **Step 6: lancia i test e verifica che passino**

`vendor/bin/pest --filter=StoreAttachmentTest` — atteso PASS.

- [ ] **Step 7: commit** (istruzione, non da eseguire)

`feat(oc:9063): il canale accetta le cinque fotografie e le sostituisce al reinvio`

---

### Task 3: La lettura e la conferma parlano delle cinque fotografie

> ⚠️ L'implementazione ha deviato da questo task: [notes.md](notes.md#task-3-la-lettura-e-la-conferma-parlano-delle-cinque-fotografie)

**Requisiti:** [R3](overview.md#r3), [R5](overview.md#r5)

**File** (repo `wm-package`):
- Modifica: `src/Http/Controllers/Api/TrailRegistry/ShowApplicationController.php:143-145` (solo il
  docblock del campo `attachments`)
- Modifica: `src/Http/Controllers/Api/TrailRegistry/ConfirmApplicationController.php:40-41` (solo
  il docblock degli allegati richiesti)
- Modifica: `src/TrailRegistry/Database/Factories/TrailApplicationFactory.php:45-59`
- Test: `tests/Feature/TrailRegistry/ShowApplicationEndpointTest.php`,
  `ConfirmApplicationEndpointTest.php`, `ConfirmCompilationTest.php`,
  `ApplicationMediaPrivacyTest.php`

**Interfacce consumate:** `PHOTO_COLLECTIONS`, `PHOTO_1_COLLECTION` dal Task 1;
`collections()` a nove nomi dal Task 2.

Il codice di `attachmentCounts()` e di `missingForConfirmation()` **non si tocca**: ciclano già
sugli elenchi, e seguono il Task 1 da sé. Qui si aggiornano i test, i due docblock e la factory.

- [ ] **Step 1: riscrivi i test della lettura e della conferma**

In `ShowApplicationEndpointTest` le due righe che chiamano `addPhoto()` (151-152) diventano
caricamenti su `photo_1` e `photo_2`, e l'asserzione sui conteggi elenca le nove chiavi, con le
fotografie a 0 o 1. In `ApplicationMediaPrivacyTest:43` stessa sostituzione.

In `ConfirmApplicationEndpointTest` e `ConfirmCompilationTest` i test che separano campi e allegati
mancanti usano `photo_1`, più:

```php
it('non conferma se manca la prima fotografia, anche con le altre caricate', function () {
    // photo_2 e photo_3 presenti, photo_1 no: 422 con missing.attachments che contiene photo_1
});

it('conferma con la sola prima fotografia', function () {
    // photo_1 presente, le altre quattro vuote: la conferma passa
});
```

- [ ] **Step 2: lancia i test e verifica che falliscano**

`vendor/bin/pest --filter="ShowApplicationEndpointTest|ConfirmApplicationEndpointTest|ConfirmCompilationTest|ApplicationMediaPrivacyTest"`

- [ ] **Step 3: la factory crea un'immagine per le collection fotografiche**

In `complete()`, il file creato per una collection che sta in `PHOTO_COLLECTIONS` è un'immagine
(`UploadedFile::fake()->image(...)`), non il `<collection>.pdf` di oggi. Gli altri allegati
restano PDF.

- [ ] **Step 4: aggiorna i due docblock che Scramble pubblica**

In `ShowApplicationController` l'elenco delle collection e la frase «Le fotografie vanno da 0 a 5,
gli altri da 0 a 1», che ora vale 0 o 1 per tutte. In `ConfirmApplicationController` l'elenco degli
allegati che la conferma pretende: `photo_1` al posto di `photos`, con le altre quattro nominate
come facoltative insieme ad `authorizations`.

- [ ] **Step 5: lancia i test e verifica che passino**

Stesso comando dello Step 2 — atteso PASS.

- [ ] **Step 6: commit** (istruzione, non da eseguire)

`feat(oc:9063): lettura e conferma dicono quali delle cinque fotografie ci sono`

---

### Task 4: Nova mostra cinque voci numerate, in tutte le lingue

**Requisiti:** [R6](overview.md#r6)

**File** (repo `wm-package`):
- Modifica: `src/TrailRegistry/Nova/TrailApplication.php:262-281`
- Modifica: `resources/lang/en.json`, `it.json`, `fr.json`, `de.json`, `es.json`
- Test: `tests/Feature/TrailRegistry/TrailApplicationAttachmentFieldsTest.php`

**Interfacce consumate:** `PHOTO_COLLECTIONS` dal Task 1.

- [ ] **Step 1: scrivi il test delle nove voci**

In `TrailApplicationAttachmentFieldsTest`, al posto della voce unica delle fotografie: la detail
view ha nove campi di allegato, i cinque fotografici nell'ordine `photo_1` … `photo_5`, e una
collection fotografica vuota rende «non trasmesso» come le altre.

- [ ] **Step 2: lancia il test e verifica che fallisca**

`vendor/bin/pest --filter=TrailApplicationAttachmentFieldsTest`

- [ ] **Step 3: la mappa delle etichette cicla sulle cinque fotografie**

In `attachmentFields()`, dopo i quattro documenti, le cinque fotografie si aggiungono ciclando su
`PHOTO_COLLECTIONS` con l'indice: l'etichetta è `__('Photograph :number', ['number' => $n])`. Non
scrivere cinque chiavi diverse.

- [ ] **Step 4: le traduzioni, in tutti e cinque i file**

Aggiungi `"Photograph :number"` in `en.json`, `it.json` («Fotografia :number»), `fr.json`,
`de.json`, `es.json`, accanto a dove oggi sta `"Photographs"`. Togli `"Photographs"` e
`"The application already has the maximum of :max different photos"` da tutti e cinque.

- [ ] **Step 5: lancia il test e verifica che passi**

Atteso PASS.

- [ ] **Step 6: lancia la suite del dominio**

`vendor/bin/pest --filter=TrailRegistry` — nessun test rosso. È il momento in cui si vedono i
richiami residui a `addPhoto()` o a `PHOTOS_COLLECTION`.

- [ ] **Step 7: commit** (istruzione, non da eseguire)

`feat(oc:9063): Nova mostra le cinque fotografie come voci numerate`

---

## Da annotare in `notes.md`, non da risolvere qui

Su una collection a file singolo, Spatie cancella il file precedente (`clearMediaCollectionExcept()`
→ `$media->delete()`) dentro la transazione di `StoreAttachmentController`, e
`discardStoredFile()` (righe 233-251) sa rimuovere solo il file nuovo: se la transazione fallisce
dopo la scrittura, il database rimette la riga del vecchio allegato ma il suo file non torna, e
l'istanza resta con un allegato che risponde 404 e che i controlli contano come presente. È un
difetto preesistente di tutti e nove gli allegati; questo lavoro ne aumenta la frequenza perché
rende la sostituzione il modo normale di correggere una fotografia. Va nei follow-up.
