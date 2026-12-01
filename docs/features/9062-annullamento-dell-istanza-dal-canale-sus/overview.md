> Ticket: oc:9062
> Stato: chiusa il 2026-11-30 · approvata il 2026-11-30

# Annullamento dell'istanza dal canale SUS: la domanda si chiude e il numero torna libero

## Cosa cambia

Il dominio del Catasto Sentieri guadagna un quinto stato della domanda, `cancelled`, e
l'operazione che ce la porta. È una chiusura, non una modifica: la domanda passa a uno stato
terminale, il numero del registro che aveva prenotato torna disponibile per il suo settore, e da
quel momento non accetta più né modifiche né allegati né la conferma. Resta leggibile, come
traccia di quello che è successo.

Si chiude **solo una domanda in compilazione**. Dopo la conferma l'istanza è nello spazio di
Forestas, e da lì la decidono l'approvazione o il rigetto, che esistono già.

Insieme all'operazione è cambiata una cosa che già funzionava: la motivazione del rigetto,
`rejection_reason`, è diventata `closure_reason` e serve entrambi gli esiti. Una domanda chiusa ha un
motivo, e chi l'ha deciso lo dice già lo stato — `rejected` è Forestas, `cancelled` è il SUS —
quindi due colonne che non possono mai essere piene insieme sono una colonna sola con un nome
sbagliato.

## Perché

Quando una pratica si chiude sul SUS senza mai arrivare al Catasto — il richiedente ritira,
l'istruttore la dichiara non procedibile, l'istruttoria del SUS dà esito negativo — l'istanza
creata sul Catasto resta per sempre in compilazione, e con essa resta prenotato il numero del
registro. Il numero si prenota alla creazione, e finché quella riga è `reserved` è fuori dai
disponibili del suo settore: nessuno può liberarlo, perché nessuna delle operazioni esistenti
parte da `under_compilation`.

La richiesta è di Engineering. Nell'incontro tecnico del 19/11/2026 Alessio Piccioli ha risposto al
punto 3: «faremo un endpoint che chiama l'annullamento, tecnicamente non vorremmo fare un delete
cancel perché semplicemente lo mettiamo in uno Stato». Nella call di chiusura FORES_02 del
23/11/2026 Leonardo Vaglini ha descritto il caso — «Se la pratica sus è annullata, dichiarata non
procedibile o rigettata, la domanda al catasto resta in compilazione» — e Moreno Santucci lo ha
riassunto: «manca un endpoint lato catasto per annullare la domanda». Il documento dei quesiti
registra, al quesito 20, che «l'unico caso non coperto è l'annullamento di una domanda ancora in
compilazione».

Che il numero torni libero è stato detto esplicitamente, sempre il 19/11, da Piccioli:
«l'annullamento eventuale della domanda libera la prenotazione del numero di sentiero», mentre
l'identificatore interno della domanda «viene gestito in maniera completamente indipendente».

## Punto di partenza

Letto sul codice il 30/11/2026, branch `feature/sus-2026-seconda-revisione`.

**Il meccanismo da imitare è il rigetto**, `TrailRegistryService::reject()` (righe 1080-1108). In
una transazione rilegge la riga con `lockForUpdate()`, controlla che lo stato sia `UnderReview` e
altrimenti solleva `InvalidTrailApplicationTransitionException::forAction($locked->status,
'respingere')`, libera il codice attivo con `$this->release($code, 'application_rejected',
$userId)` **solo se quel codice c'è** — `activeCode` può essere `null`, e `release()` lo
pretende — poi aggiorna `status` e `rejection_reason`. L'annullamento ripete lo schema partendo da
`UnderCompilation`, controllo del `null` compreso.

**La ripetibilità è già risolta altrove**, in `TrailRegistryService::confirmCompilation()` (righe
929-973): se trova la domanda già nello stato di arrivo non solleva niente, restituisce `false` e
il controller lo traduce in `already_confirmed: true`. È la forma che l'annullamento deve copiare.

**Il rilascio del numero non va scritto**: `release()` (riga 596) porta il codice da `Reserved` o
`Assigned` a `Released` dentro una transazione e registra l'evento con la motivazione e l'utente.
Le motivazioni sono stringhe libere (colonna `string('reason', 64)` nello stub degli eventi,
nessun enum): oggi esistono `reserved_on_application`, `application_approved`, `number_replaced`,
`application_rejected`.

**Non esiste un modello delle transizioni ammesse per le domande.** `guardTransition()` vale solo
per i codici; ogni metodo del service controlla lo stato a mano e solleva
`InvalidTrailApplicationTransitionException::forAction()`. L'annullamento fa lo stesso: qui non si
introduce una macchina a stati.

**Lo stato nuovo tocca due posti che devono restare allineati.** L'enum
`src/TrailRegistry/Enums/TrailApplicationStatus.php` (righe 22-25) ha quattro casi e un `label()`
che è il punto unico da cui si pesca il testo mostrato all'operatore. E il vincolo SQL nello stub
della creazione della tabella (righe 90-92): `CHECK (status IN ('under_compilation',
'under_review', 'rejected', 'approved'))`. La modifica va nello stub, non in una migration
aggiuntiva.

**Le guardie esistenti rifiuteranno da sé**, perché sono scritte come «diverso da
`UnderCompilation`»: `PatchApplicationController` (riga 218) e `StoreAttachmentController` (riga
123). Quello che non va è cosa dicono: i testi parlano di una domanda «già trasmessa», falso su una
domanda annullata, che trasmessa non è mai stata. E non è una stringa da sostituire: la guardia
della patch non restituisce un testo ma un esito unico, `return ['closed', false]` per qualunque
stato diverso da `UnderCompilation`, che più avanti (riga 259) diventa il messaggio. Per
distinguere l'annullamento va fatto risalire lo stato fino alla risposta.

**In Nova le Action di decisione sono già limitate.** In `src/TrailRegistry/Nova/TrailApplication.php`
(righe 455-460) una closure `$onlyUnderReview` richiede `status === UnderReview` su
`ApproveTrailApplication` e `RejectTrailApplication`: una domanda `cancelled` le esclude senza che
si tocchi niente. Resta da aggiungere il colore dello stato nuovo e il campo della motivazione
rinominato.

**La motivazione del rigetto è usata in 73 punti** fra codice, test, traduzioni e documentazione:
`TrailRegistryService`, `Models/TrailApplication`, la Resource Nova, `RejectTrailApplication`,
`ShowApplicationController` (dove è una chiave del JSON, righe 233-234, esposta solo se lo stato è
`rejected`), lo stub, cinque file di lingua con l'etichetta «Rejection reason», cinque file di test
e `docs/resources/TrailRegistry.md`.

**Il riferimento della pratica non guarda lo stato**:
`StoreApplicationController::applicationByReference()` (riga 404) cerca per `reference` e basta, e
il suo docblock lo dichiara — «in qualunque stato sia la domanda trovata: in ogni caso la cosa
giusta da fare è non aprirne una seconda». Una creazione con il riferimento di una domanda
annullata riceve quindi `422` con l'`id` di quella domanda, e il consiglio di «riprendere da lì»
che la risposta porta non si può seguire.

## Requisiti

- <a id="r1"></a>**R1** — Il SUS chiude con una sola chiamata una domanda in compilazione: la
  domanda passa a uno stato terminale e non accetta più modifiche, allegati né la conferma.
  *Fonte:* Moreno Santucci, call del 23/11/2026 — «manca un endpoint lato catasto per annullare la
  domanda»; Alessio Piccioli, 19/11/2026 — «faremo un endpoint che chiama l'annullamento».
  - Verifica: [CancelApplicationEndpointTest.php](../../../tests/Feature/TrailRegistry/CancelApplicationEndpointTest.php) › `annulla una domanda in compilazione e dice com e andata`

- <a id="r2"></a>**R2** — Il numero del registro che quella domanda aveva prenotato torna
  disponibile per il suo settore, e resta traccia di quando è stato liberato e perché.
  *Fonte:* Alessio Piccioli, 19/11/2026 — «l'annullamento eventuale della domanda libera la
  prenotazione del numero di sentiero».
  - Verifica: [TrailApplicationCancellationTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationCancellationTest.php) › `annulla una domanda in compilazione e libera il suo numero`

- <a id="r3"></a>**R3** — Si chiude solo dalla compilazione: su una domanda già trasmessa,
  approvata o respinta la chiamata è rifiutata senza scrivere nulla, e il controllo regge a
  chiamate ravvicinate sulla stessa domanda.
  - Verifica: [TrailApplicationCancellationTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationCancellationTest.php) › `non annulla una domanda che non e in compilazione`, `fa vincere una sola di due chiusure ravvicinate`

- <a id="r4"></a>**R4** — Una seconda chiamata sulla stessa domanda non è un errore: chi ritenta
  dopo un timeout ottiene la stessa risposta della prima volta, con un campo che distingue i due
  casi.
  - Verifica: [CancelApplicationEndpointTest.php](../../../tests/Feature/TrailRegistry/CancelApplicationEndpointTest.php) › `alla seconda chiamata risponde 200 e dice che era gia annullata`

- <a id="r5"></a>**R5** — Una domanda che non è nata dal canale risponde come se non esistesse,
  indistinguibile da un identificatore sconosciuto.
  - Verifica: [CancelApplicationEndpointTest.php](../../../tests/Feature/TrailRegistry/CancelApplicationEndpointTest.php) › `risponde allo stesso modo su una domanda d ufficio e su un identificatore inesistente`

- <a id="r6"></a>**R6** — Chi rilegge la domanda ne vede lo stato nuovo; l'operatore Forestas lo
  vede in Nova insieme alla motivazione della chiusura, e su quella domanda non gli sono offerte né
  l'approvazione né il rigetto.
  - Verifica: [TrailRegistryNovaResourcesTest.php](../../../tests/Feature/TrailRegistry/TrailRegistryNovaResourcesTest.php) › `mostra la motivazione anche sulle istanze annullate dal canale`
  - Verifica: [TrailRegistryNovaResourcesTest.php](../../../tests/Feature/TrailRegistry/TrailRegistryNovaResourcesTest.php) › `non offre approvazione e respingimento su un istanza annullata`
  - Verifica: [ShowApplicationEndpointTest.php](../../../tests/Feature/TrailRegistry/ShowApplicationEndpointTest.php) › `restituisce lo stato annullato con la sua motivazione`

- <a id="r7"></a>**R7** — La motivazione della chiusura è **una sola**, con lo stesso nome nel
  database e in lettura, e serve sia il rigetto deciso da Forestas sia l'annullamento deciso dal
  SUS. Chi ha deciso lo dice lo stato, non il nome del campo. Resta obbligatoria sul rigetto, dove
  lo è oggi, ed è facoltativa sull'annullamento: una chiusura senza motivazione è valida.
  - Verifica: [TrailApplication.php](../../../src/TrailRegistry/Models/TrailApplication.php) › `closure_reason`
  - Verifica: [TrailApplicationCancellationTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationCancellationTest.php) › `accetta un annullamento senza motivazione`

- <a id="r8"></a>**R8** — Le chiamate che una domanda annullata rifiuta — modifica, allegati,
  conferma — dicono che la domanda è stata annullata, e non che è stata trasmessa o decisa.
  - Verifica: [CancelApplicationEndpointTest.php](../../../tests/Feature/TrailRegistry/CancelApplicationEndpointTest.php) › `dice che la domanda e annullata, non che e stata trasmessa, quando rifiuta una modifica`, `dice che la domanda e annullata quando rifiuta un allegato`, `dice che la domanda e annullata quando rifiuta la conferma`

- <a id="r9"></a>**R9** — Una creazione con il riferimento di una domanda annullata continua a non
  aprirne una seconda, ma la risposta dice che la domanda trovata è annullata, così chi chiama
  capisce perché non può riprendere da lì.
  - Verifica: [StoreApplicationTest.php](../../../tests/Feature/TrailRegistry/StoreApplicationTest.php) › `dice che la domanda trovata e annullata, quando lo e`

## Rischi

**Lo stub non tocca i database che la tabella ce l'hanno già: resta aperto su dev.forestas e UAT.**
In locale è stato risolto eseguendo l'`ALTER`; là no, e il gate `publish-missing-migrations` non
lo segnalerà, perché dopo questo lavoro il file pubblicato è di nuovo identico allo stub e il gate
confronta i file, non le colonne. Su un database non allineato l'annullamento è rifiutato dal
`CHECK` a ogni chiamata e ogni scrittura della motivazione fallisce, quindi smette di funzionare
anche il rigetto. Lo statement da eseguire sta nella sezione «Migration» di
[docs/resources/TrailRegistry.md](../../resources/TrailRegistry.md), che è dove lo cerca chi
aggiorna uno shard; il follow-up è nelle note.

```sql
ALTER TABLE trail_applications RENAME COLUMN rejection_reason TO closure_reason;
ALTER TABLE trail_applications DROP CONSTRAINT trail_applications_status_check;
ALTER TABLE trail_applications ADD CONSTRAINT trail_applications_status_check
  CHECK (status IN ('under_compilation','under_review','rejected','approved','cancelled'));
```

Durante il lavoro si è scoperto che la cosa è più larga di come era stata scritta: anche la copia
pubblicata della migration nello shard e il database di test andavano allineati. Il racconto è
nelle note dello shard.

**La rinomina ricade su ogni shard che monti il dominio.** `trail_registry` è un dominio opzionale:
qualunque altro shard che lo accendesse erediterebbe lo stesso disallineamento fra stub e database
al primo bump, e lo stesso `ALTER` da eseguire a mano.

**Il danno di un annullamento per sbaglio non è il numero, è il riferimento.** Il numero liberato
non ha fatto male a nessuno: `ShowApplicationController::approvedCode()` restituisce `null` finché
la domanda non è approvata, quindi il richiedente quel numero non l'ha mai ricevuto. Quello che
resta bloccato è il `reference`, che è `unique`: la domanda non si riapre e non si può ricreare con
lo stesso riferimento. Una chiusura sbagliata si recupera solo a mano sul database.

**Il riuso del riferimento resta una domanda aperta verso Engineering**, e va chiesta prima del
go-live: la scelta presa vale se il SUS, ripresentando una pratica ritirata, genera un riferimento
nuovo. Non è verificato, non esiste un rimedio applicativo perché il vincolo è nel database, e il
follow-up è nelle note.

Il rischio sul vincolo SQL che «ci si accorge tardi» non è più aperto: il `CHECK` è allargato e un
test rilegge la riga dal database dopo la chiusura
([TrailApplicationCancelledStatusTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationCancelledStatusTest.php)).
Quello sulla copertura della rinomina nemmeno: `rejection_reason` non compare più in nessun file
del package fuori dalle cartelle `docs/features/` dei lavori passati.

## Out of scope

**La stessa operazione dall'interfaccia di Forestas.** È una decisione del SUS; a Forestas restano
l'approvazione e il rigetto, che esistono già come Action Nova.

**La riapertura di una domanda annullata.** Lo stato è terminale e il numero è già tornato
disponibile.

**Un modello delle transizioni ammesse fra stati della domanda.** Oggi ogni metodo controlla lo
stato a mano, e questo lavoro segue la stessa forma invece di introdurne una nuova.

**La conservazione dei dati di una pratica annullata.** L'istanza resta intera: `api_data` con
e-mail, nome, codice fiscale e partita IVA del richiedente, il tracciato, i campi del modulo e gli
allegati su S3. Cambia solo lo stato. Vale anche quando il richiedente ha ritirato la domanda, ed è
voluto — la domanda resta come traccia — ma non è una decisione presa qui: Alessio Piccioli, il
19/11/2026, l'ha rimandata a Forestas («poi decidono lato forestas se tenere come archivio anche
sul catasto piuttosto che eliminarlo») e lì è rimasta.

## Moduli toccati

Toccati davvero, da `git diff --name-only` sul branch del ticket:

- `src/TrailRegistry/Enums/TrailApplicationStatus.php` — il caso `Cancelled` e la sua `label()`
- `src/TrailRegistry/TrailRegistryService.php` — `cancel()`, e `reject()` che scrive su `closure_reason`
- `src/TrailRegistry/Models/TrailApplication.php` — `$fillable` e il docblock delle proprietà
- `src/TrailRegistry/Database/Factories/TrailApplicationFactory.php` — lo state `cancelled()`
- `src/TrailRegistry/Nova/TrailApplication.php`, `src/TrailRegistry/Nova/Actions/RejectTrailApplication.php`
- `src/Http/Controllers/Api/TrailRegistry/CancelApplicationController.php` (nuovo) e i cinque esistenti: `Confirm`, `Patch`, `Show`, `Store`, `StoreAttachment`
- `src/Http/Requests/TrailRegistry/CancelApplicationRequest.php` (nuovo)
- `database/migrations/trail_registry/zz_2026_09_09_000001_create_trail_applications_table.php.stub`
- `resources/lang/{it,en,fr,de,es}.json` — l'etichetta rinominata, lo stato nuovo e cinque messaggi
- `docs/resources/TrailRegistry.md`
- `tests/Feature/TrailRegistry/` — tre file nuovi (`CancelApplicationEndpointTest`, `TrailApplicationCancellationTest`, `TrailApplicationCancelledStatusTest`) e sei aggiornati; `tests/Unit/TrailRegistry/TrailRegistryEnumsTest.php`

Non è stata toccata nessuna Action Nova nuova, perché non serviva: `$onlyUnderReview` già esclude
una domanda annullata dall'approvazione e dal rigetto.

Il lavoro sta sul branch `feature/oc-9062-annullamento-dell-istanza-dal-canale-sus`, aperto da
`feature/sus-2026-seconda-revisione`, con la PR verso quel branch e non verso `develop`.
