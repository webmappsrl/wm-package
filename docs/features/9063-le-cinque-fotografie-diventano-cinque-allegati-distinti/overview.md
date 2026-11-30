> Ticket: oc:9063
> Stato: chiusa il 2026-11-30 · approvata il 2026-11-30

# Le cinque fotografie diventano cinque allegati distinti, e si sostituiscono come tutti gli altri

## Cosa cambia

La collection unica delle fotografie si divide in **cinque collection distinte, `photo_1` …
`photo_5`, ciascuna a file singolo**, trattate come tutti gli altri allegati del canale.

La sostituzione viene gratis e senza inventare niente: su una collection a file singolo il reinvio
dello stesso allegato rimpiazza quello che c'era, esattamente come già accade per la relazione, la
tabella dati, le autorizzazioni e il piano di manutenzione. Per cambiare la terza fotografia il SUS
la rimanda su `photo_3`.

**Solo `photo_1` è obbligatoria**, le altre quattro facoltative: è la regola del Format al campo
70, «da una a cinque», tradotta nella forma che il canale già usa per ogni altro allegato — una
collection obbligatoria è obbligatoria di per sé, senza regole di gruppo.

Spariscono i tre meccanismi che esistevano solo per difendere la collection condivisa: la
deduplicazione per contenuto, il conteggio del limite di cinque e l'errore della sesta fotografia.
Con cinque posti distinti il limite è un fatto della struttura, e il reinvio è innocuo per
costruzione.

**Per Engineering cambia il nome della collection** nelle chiamate delle fotografie, e lo cambiano
mentre stanno comunque riscrivendo il resto dell'integrazione.

Questa forma è stata scelta scartandone altre due, e vale la pena sapere perché, perché sono le
prime che vengono in mente: esporre al SUS l'identificativo del singolo file e un endpoint per
cancellarlo introdurrebbe una `DELETE` che sugli altri allegati non esiste, cioè un'asimmetria nel
canale; esporre delle posizioni dentro la collection obbligherebbe a tenerle stabili nel tempo e a
documentare una forma ibrida, metà collection e metà elenco ordinato.

## Perché

Il caso è concreto e l'ha portato Engineering nella call di chiusura FORES_02 del 23/11/2026.
Moreno Santucci: «immagina che l'operatore in fase di compilazione della domanda carica 5 foto e
una di queste 5 è sbiadita, per esempio non si vede e l'istruttore chiede di ricaricare quella
foto». Giuseppe Bonfanti ha confermato il limite di allora — «le foto non possono essere sostituite,
possono essere solo aggiunte. Al momento, almeno» — e, poco dopo, che è l'unico allegato a
comportarsi così: «al momento tutti gli allegati single Choice se lo ricarichi lui cambia. L'unica
cosa che non è stata fatta al momento è sulle foto».

La strada è la sua, detta nella stessa call: «siccome le foto sono N devo splittare facendo un
endpoint per ogni foto oppure per». La trascrizione si interrompe lì, quindi la forma esatta non è
mai stata messa a verbale: le cinque collection sono la scelta fatta dopo, non una decisione presa
in call.

Il motivo tecnico per cui le fotografie si comportano diversamente da ogni altro allegato è scritto
nel codice: sono l'unica collection a non essere a file singolo, perché il campo 70 ne ammette da
una a cinque. Da quella scelta discende tutto il resto — la deduplicazione per hash, il conteggio
del limite, il caso di errore della sesta fotografia — ed è tutta roba che con cinque collection
distinte non serve più.

## Punto di partenza

Letto sul codice il 30/11/2026, branch `feature/sus-2026-seconda-revisione`.

**Le collection nascono in `TrailApplication::registerMediaCollections()`** (righe 170-184): le
altre nel ciclo `foreach (self::SINGLE_FILE_COLLECTIONS as $collection) {
$this->addMediaCollection($collection)->singleFile(); }`, mentre le fotografie a parte, con
`$this->addMediaCollection(self::PHOTOS_COLLECTION);` e il commento che spiega l'eccezione: «La
documentazione fotografica (campo 70) ne ammette da una a cinque, quindi niente `singleFile()`: dai
reinvii si difende deduplicando sul contenuto con `UgcMediaHashService`, e il limite di cinque si
conta dopo la deduplicazione».

**`PHOTOS_COLLECTION` compare in quattro elenchi del model**, non in uno solo: `SINGLE_FILE_COLLECTIONS`
(riga 114, dove *non* c'è), `COLLECTIONS_NOT_COPIED_ON_APPROVAL` (riga 102, gli allegati che
all'approvazione non passano sul sentiero pubblicato), `requiredAttachments()` e la mappa delle
etichette della Resource Nova. Più l'annotazione `@var 'report'|…|'photos'|…` scritta a mano in
`StoreAttachmentController:206`.

**Quello che esiste solo per difendere la collection condivisa**: `addPhoto()` (righe 186-219),
che calcola lo sha256 con `UgcMediaHashService`, cerca con `findByContent()` una fotografia con lo
stesso contenuto e, se la trova, non aggiunge nulla; in `StoreAttachmentController` la costante
`MAX_PHOTOS = 5`, il metodo `storePhoto()` e l'esito `'limit'` che diventa il `422` «The application
already has the maximum of :max different photos» (`resources/lang/en.json:667`).
**`UgcMediaHashService` resta dov'è**: lo usano anche `UgcController` (righe 159, 167) e
`UgcDuplicatesService` (riga 144).

**Le collection che il canale accetta** le dichiara `StoreAttachmentRequest::collections()` (righe
33-45): prende `SINGLE_FILE_COLLECTIONS`, ne toglie il tracciato e aggiunge le fotografie. La regola
di validazione è `Rule::in(static::collections())` (riga 50), quindi una collection sconosciuta è un
`422` con il testo generico della chiave `in` dello shard.

**La lettura non va toccata**: `ShowApplicationController::attachmentCounts()` (righe 270-279) cicla
su `StoreAttachmentRequest::collections()` e non nomina nessuna collection a mano. Le chiavi della
risposta seguono quell'elenco da sé.

**L'obbligatorietà** passa da `TrailApplication::requiredAttachments()`, filtrata in
`missingForConfirmation()` (righe 302-305) e restituita da `ConfirmApplicationController` (righe
96-106) come `missing.attachments` dentro un `422`.

**Nova** mostra gli allegati in sola lettura: `TrailRegistry/Nova/TrailApplication.php:262-281`
costruisce un campo per collection da una mappa collection → etichetta, e `renderAttachments()`
scrive «Not provided» in grigio quando la collection è vuota, di proposito.

**La factory ricava gli allegati dagli obbligatori**:
`TrailRegistry/Database/Factories/TrailApplicationFactory.php::complete()` cicla su
`requiredAttachments()` e crea per ciascuno un file `<collection>.pdf`.

**I test che toccano la materia** sono `StoreAttachmentTest`, `TrailApplicationMediaTest`,
`ConfirmCompilationTest`, `ConfirmApplicationEndpointTest`, `ShowApplicationEndpointTest`,
`TrailApplicationAttachmentFieldsTest`, `ApplicationMediaPrivacyTest` e `PatchApplicationRequestTest`.

**Nessuna migrazione dei dati.** Le istanze con fotografie nella vecchia collection stanno solo su
UAT, che il reset notturno azzera, e una produzione non esiste.

## Requisiti

- <a id="r1"></a>**R1** — Il SUS sostituisce una singola fotografia già caricata rimandandola sulla
  sua collection, senza toccare le altre quattro e senza cancellare nulla.
  *Fonte:* Moreno Santucci, call del 23/11/2026 — «l'operatore carica 5 foto e una di queste 5 è
  sbiadita, e l'istruttore chiede di ricaricare quella foto».
  - Verifica: [StoreAttachmentTest.php](../../../tests/Feature/TrailRegistry/StoreAttachmentTest.php) › `sostituisce la fotografia rimandata sulla stessa collection`, `non tocca le altre fotografie quando ne sostituisce una`

- <a id="r2"></a>**R2** — Le fotografie sono al massimo cinque per costruzione, non per una regola
  che qualcuno deve far rispettare: non esiste più un errore «hai superato il massimo», e il
  reinvio della stessa fotografia non è un caso da riconoscere.
  - Verifica: [TrailApplicationMediaTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationMediaTest.php) › `registra le dieci collection dell istanza`, `tiene un solo file in ogni collection dell istanza`

- <a id="r3"></a>**R3** — La conferma pretende `photo_1` e accetta che le altre quattro manchino,
  esattamente come pretende la relazione e accetta che manchino le autorizzazioni.
  *Fonte:* Format istanza, campo 70 — «da una a cinque»; forma decisa dal dev il 30/11/2026.
  - Verifica: [ConfirmApplicationEndpointTest.php](../../../tests/Feature/TrailRegistry/ConfirmApplicationEndpointTest.php) › `conferma con la sola prima fotografia`, `non conferma se manca la prima fotografia, anche con le altre caricate`

- <a id="r4"></a>**R4** — Le fotografie non hanno nessun controllo che gli altri allegati non
  abbiano: niente confronto per contenuto, nessun messaggio d'errore dedicato. Due fotografie
  identiche su due collection diverse sono accettate, e il duplicato lo vede chi istruisce.
  - Verifica: [StoreAttachmentTest.php](../../../tests/Feature/TrailRegistry/StoreAttachmentTest.php) › `accetta la stessa fotografia su due collection diverse`, `rifiuta il vecchio nome della collection delle fotografie`

- <a id="r5"></a>**R5** — Chi legge l'istanza dal canale sa, per ciascuna delle cinque, se la
  fotografia c'è o manca.
  - Verifica: [ShowApplicationEndpointTest.php](../../../tests/Feature/TrailRegistry/ShowApplicationEndpointTest.php) › `conta gli allegati caricati per collection, con zero dove mancano`

- <a id="r6"></a>**R6** — L'istruttore vede in Nova le cinque fotografie come cinque voci
  numerate, così può chiedere al SUS di ricaricare *quella*; un posto vuoto dice «non trasmesso»,
  come già fanno gli altri allegati facoltativi.
  - Verifica: [TrailApplicationAttachmentFieldsTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationAttachmentFieldsTest.php) › `tiene ogni fotografia nel suo posto, e dice quali mancano`, `mette le cinque fotografie in ordine, dopo i documenti`

- <a id="r7"></a>**R7** — I cinque nomi nascono in un elenco solo, e ogni altro elenco del model lo
  distende invece di riscriverli — compreso quello degli allegati che all'approvazione non passano
  sul sentiero pubblicato.
  - Verifica: [TrailApplication.php](../../../src/TrailRegistry/Models/TrailApplication.php) › `PHOTO_COLLECTIONS`
  - Verifica: [TrailApplicationMediaTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationMediaTest.php) › `tiene fuori dal sentiero pubblicato ogni allegato dell istruttoria`

## Rischi

Nessuno resta aperto alla chiusura. I tre che l'overview approvata elencava sono stati superati
durante il lavoro:

- **Dimenticare una fotografia in `COLLECTIONS_NOT_COPIED_ON_APPROVAL`**, l'unico irreversibile: la
  costante distende `PHOTO_COLLECTIONS` invece di ripetere i nomi, e il test «tiene fuori dal
  sentiero pubblicato ogni allegato dell istruttoria» fallisce se una collection registrata non è
  nell'elenco. Non è più una convenzione da ricordare.
- **Le chiavi della risposta di lettura cambiano**: è avvenuto, e la pagina delle API lo dice nel
  paragrafo «La `collection` `photos` non esiste più», insieme al resto del contratto nuovo.
- **La factory creerebbe un PDF per `photo_1`**: `complete()` ora mette un'immagine nelle collection
  fotografiche e un PDF nelle altre.

Resta aperto un **follow-up** che questo lavoro non ha introdotto e non risolve: il file cancellato
da una sostituzione non torna se la transazione fallisce. Sta in
[notes.md](notes.md#il-file-vecchio-cancellato-non-torna-se-la-transazione-fallisce), con il
percorso verificato.

## Out of scope

**Una chiamata per cancellare un allegato**: non esiste per nessuno degli altri e non si introduce
qui. Una fotografia sbagliata si sostituisce rimandandola.

**Il divieto di caricare due fotografie identiche**: era un effetto della difesa dai retry, non
una regola voluta, e con il file singolo cade. Ripristinarlo significherebbe rimettere alle
fotografie un controllo che nessun altro allegato ha.

**L'ordine delle fotografie come informazione**: `photo_1` … `photo_5` sono cinque posti distinti,
non una sequenza con un significato. Se un giorno servisse dire «questa è la copertina», sarà un
dato a sé.

**La migrazione delle fotografie già caricate**: stanno solo su UAT, che si azzera ogni notte.

**Gli altri allegati del canale**, che già si sostituiscono rimandandoli.

## Moduli toccati

Quelli toccati davvero, da `git diff --name-only` sul branch del ticket. Tutti in `wm-package`:

- `src/TrailRegistry/Models/TrailApplication.php` — le cinque costanti e l'elenco
  `PHOTO_COLLECTIONS`, `SINGLE_FILE_COLLECTIONS` e `COLLECTIONS_NOT_COPIED_ON_APPROVAL` che lo
  distendono, `registerMediaCollections()` senza l'eccezione, `requiredAttachments()` con
  `PHOTO_1_COLLECTION`, e `addPhoto()` rimosso
- `src/Http/Controllers/Api/TrailRegistry/StoreAttachmentController.php` — via `MAX_PHOTOS`,
  `storePhoto()` e l'esito `'limit'`; docblock, `BodyParameter`, `Response(422)` e tipi della
  risposta aggiornati
- `src/Http/Controllers/Api/TrailRegistry/ConfirmApplicationController.php` — il docblock degli
  allegati che la conferma pretende
- `src/Http/Controllers/Api/TrailRegistry/ShowApplicationController.php` — il docblock del campo
  `attachments`
- `src/Http/Requests/TrailRegistry/StoreAttachmentRequest.php` — `collections()`, nove nomi
- `src/TrailRegistry/Nova/TrailApplication.php` — le cinque voci numerate al posto di «Photographs»
- `src/TrailRegistry/Database/Factories/TrailApplicationFactory.php` — un'immagine nelle collection
  fotografiche
- `resources/lang/en.json`, `it.json`, `fr.json`, `de.json`, `es.json` — via `"Photographs"` e il
  messaggio del limite, dentro `"Photograph :number"`
- `docs/knowledge/operazioni-del-fascicolo-e-canale-dell-ente.md` — la pagina del canale: le
  cinque collection in «Come funziona oggi», il motivo della forma in «Perché così», la galleria
  superata e le due alternative scartate in «Come ci siamo arrivati»
- `tests/Feature/TrailRegistry/` — `StoreAttachmentTest.php`, `TrailApplicationMediaTest.php`,
  `TrailApplicationAttachmentFieldsTest.php`, `ShowApplicationEndpointTest.php`,
  `ConfirmApplicationEndpointTest.php`, `ConfirmCompilationTest.php`,
  `PatchApplicationRequestTest.php`, `ApplicationMediaPrivacyTest.php`

Nello shard sono stati toccati `config/scramble.php` e
`resources/views/vendor/scramble/docs.blade.php`: li documenta l'overview di forestas.

Il lavoro sta sul branch `feature/oc-9063-le-cinque-fotografie-diventano-cinque-allegati-distinti`,
nato da `feature/sus-2026-seconda-revisione`, dove torna con la PR.
