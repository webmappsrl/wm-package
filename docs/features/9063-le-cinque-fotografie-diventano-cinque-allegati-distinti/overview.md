> Ticket: oc:9063
> Stato: approvata il 2026-11-30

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
foto». Giuseppe Bonfanti ha confermato il limite di oggi — «le foto non possono essere sostituite,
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

- <a id="r2"></a>**R2** — Le fotografie sono al massimo cinque per costruzione, non per una regola
  che qualcuno deve far rispettare: non esiste più un errore «hai superato il massimo», e il
  reinvio della stessa fotografia non è un caso da riconoscere.

- <a id="r3"></a>**R3** — La conferma pretende `photo_1` e accetta che le altre quattro manchino,
  esattamente come pretende la relazione e accetta che manchino le autorizzazioni.
  *Fonte:* Format istanza, campo 70 — «da una a cinque»; forma decisa dal dev il 30/11/2026.

- <a id="r4"></a>**R4** — Le fotografie non hanno nessun controllo che gli altri allegati non
  abbiano: niente confronto per contenuto, nessun messaggio d'errore dedicato. Due fotografie
  identiche su due collection diverse sono accettate, e il duplicato lo vede chi istruisce.

- <a id="r5"></a>**R5** — Chi legge l'istanza dal canale sa, per ciascuna delle cinque, se la
  fotografia c'è o manca.

- <a id="r6"></a>**R6** — L'istruttore vede in Nova le cinque fotografie come cinque voci
  numerate, così può chiedere al SUS di ricaricare *quella*; un posto vuoto dice «non trasmesso»,
  come già fanno gli altri allegati facoltativi.

- <a id="r7"></a>**R7** — I cinque nomi nascono in un elenco solo, e ogni altro elenco del model lo
  distende invece di riscriverli — compreso quello degli allegati che all'approvazione non passano
  sul sentiero pubblicato.

## Rischi

**Dimenticare una delle cinque in `COLLECTIONS_NOT_COPIED_ON_APPROVAL` non si annulla.** Quella
costante tiene fuori gli allegati dell'istruttoria dal sentiero pubblicato; una fotografia che vi
finisse diventerebbe un URL scaricabile, e `Media::copy()` duplica il file sul disco, quindi la
copia non si disfa scollegandola. Mitigazione: [R7](#r7) — l'elenco unico, che quella costante
distende.

**Le chiavi della risposta di lettura cambiano.** Chi sul SUS leggesse il conteggio delle fotografie
da `attachments.photos` non lo troverà più: la forma della risposta resta, le chiavi no.

**La factory creerebbe un PDF per ogni fotografia obbligatoria.** `complete()` cicla su
`requiredAttachments()` e crea `<collection>.pdf`: con `photo_1` fra gli obbligatori produce un
`photo_1.pdf`. Oggi fa già così per `photos`, quindi non è una regressione, ma ogni test che da lì
in poi tratta quel file come un'immagine troverebbe un PDF.

## Out of scope

**Una chiamata per cancellare un allegato**: non esiste per nessuno degli altri e non si introduce
qui. Una fotografia sbagliata si sostituisce rimandandola.

**Il divieto di caricare due fotografie identiche**: oggi è un effetto della difesa dai retry, non
una regola voluta, e con il file singolo cade. Ripristinarlo significherebbe rimettere alle
fotografie un controllo che nessun altro allegato ha.

**L'ordine delle fotografie come informazione**: `photo_1` … `photo_5` sono cinque posti distinti,
non una sequenza con un significato. Se un giorno servisse dire «questa è la copertina», sarà un
dato a sé.

**La migrazione delle fotografie già caricate**: stanno solo su UAT, che si azzera ogni notte.

**Gli altri allegati del canale**, che già si sostituiscono rimandandoli.

## Moduli toccati

Previsti, tutti in `wm-package`:

- `src/TrailRegistry/Models/TrailApplication.php` — le costanti delle cinque collection e il loro
  elenco unico, `SINGLE_FILE_COLLECTIONS`, `COLLECTIONS_NOT_COPIED_ON_APPROVAL`,
  `registerMediaCollections()` con il commento da riscrivere, `requiredAttachments()`, e la
  rimozione di `addPhoto()`
- `src/Http/Controllers/Api/TrailRegistry/StoreAttachmentController.php` — via `MAX_PHOTOS`,
  `storePhoto()` e l'esito `'limit'`; il docblock e l'annotazione che elencano le collection ammesse
- `src/Http/Requests/TrailRegistry/StoreAttachmentRequest.php` — `collections()`, che passa da
  cinque nomi a nove
- `src/Http/Controllers/Api/TrailRegistry/ConfirmApplicationController.php` — il docblock che
  Scramble pubblica (righe 40-41) elenca gli allegati che la conferma pretende, `photos` compreso
- `src/Http/Controllers/Api/TrailRegistry/ShowApplicationController.php` — il docblock del campo
  `attachments` (righe 143-145) elenca le collection e dice che le fotografie vanno da 0 a 5
- `src/TrailRegistry/Nova/TrailApplication.php` — la mappa collection → etichetta, che perde
  `PHOTOS_COLLECTION` e guadagna le cinque voci numerate
- `resources/lang/en.json`, `it.json`, `fr.json`, `de.json`, `es.json` — via il messaggio del
  limite, che è in tutte e cinque; dentro le etichette delle cinque fotografie, in tutte e cinque,
  come già è `"Photographs"`
- `src/TrailRegistry/Database/Factories/TrailApplicationFactory.php` — se il file creato per una
  collection fotografica deve essere un'immagine
- i test degli allegati — la sostituzione di una fotografia, la conferma che passa con la sola
  prima, la conferma che la segnala mancante, il rifiuto del vecchio nome di collection, e i test
  che oggi verificano il limite di cinque e la deduplicazione, che vanno tolti. I file:
  `StoreAttachmentTest.php`, `TrailApplicationMediaTest.php`, `ConfirmCompilationTest.php`,
  `ConfirmApplicationEndpointTest.php`, `ShowApplicationEndpointTest.php`,
  `TrailApplicationAttachmentFieldsTest.php` e `ApplicationMediaPrivacyTest.php`, che chiama
  `addPhoto()` alla riga 43

Il lavoro va sul branch del ticket, che nasce da `feature/sus-2026-seconda-revisione` e vi torna:
quel branch andrà in `develop` quando la famiglia di ticket del tag sarà completa.
