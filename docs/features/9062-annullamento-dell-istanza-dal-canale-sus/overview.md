> Ticket: oc:9062
> Stato: approvata il 2026-11-30

# Annullamento dell'istanza dal canale SUS: la domanda si chiude e il numero torna libero

## Cosa cambia

Il dominio del Catasto Sentieri guadagna un quinto stato della domanda, `cancelled`, e
l'operazione che ce la porta. È una chiusura, non una modifica: la domanda passa a uno stato
terminale, il numero del registro che aveva prenotato torna disponibile per il suo settore, e da
quel momento non accetta più né modifiche né allegati né la conferma. Resta leggibile, come
traccia di quello che è successo.

Si chiude **solo una domanda in compilazione**. Dopo la conferma l'istanza è nello spazio di
Forestas, e da lì la decidono l'approvazione o il rigetto, che esistono già.

Insieme all'operazione cambia una cosa che oggi funziona: la motivazione del rigetto,
`rejection_reason`, diventa `closure_reason` e serve entrambi gli esiti. Una domanda chiusa ha un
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

- <a id="r2"></a>**R2** — Il numero del registro che quella domanda aveva prenotato torna
  disponibile per il suo settore, e resta traccia di quando è stato liberato e perché.
  *Fonte:* Alessio Piccioli, 19/11/2026 — «l'annullamento eventuale della domanda libera la
  prenotazione del numero di sentiero».

- <a id="r3"></a>**R3** — Si chiude solo dalla compilazione: su una domanda già trasmessa,
  approvata o respinta la chiamata è rifiutata senza scrivere nulla, e il controllo regge a
  chiamate ravvicinate sulla stessa domanda.

- <a id="r4"></a>**R4** — Una seconda chiamata sulla stessa domanda non è un errore: chi ritenta
  dopo un timeout ottiene la stessa risposta della prima volta, con un campo che distingue i due
  casi.

- <a id="r5"></a>**R5** — Una domanda che non è nata dal canale risponde come se non esistesse,
  indistinguibile da un identificatore sconosciuto.

- <a id="r6"></a>**R6** — Chi rilegge la domanda ne vede lo stato nuovo; l'operatore Forestas lo
  vede in Nova insieme alla motivazione della chiusura, e su quella domanda non gli sono offerte né
  l'approvazione né il rigetto.

- <a id="r7"></a>**R7** — La motivazione della chiusura è **una sola**, con lo stesso nome nel
  database e in lettura, e serve sia il rigetto deciso da Forestas sia l'annullamento deciso dal
  SUS. Chi ha deciso lo dice lo stato, non il nome del campo. Resta obbligatoria sul rigetto, dove
  lo è oggi, ed è facoltativa sull'annullamento: una chiusura senza motivazione è valida.

- <a id="r8"></a>**R8** — Le chiamate che una domanda annullata rifiuta — modifica, allegati,
  conferma — dicono che la domanda è stata annullata, e non che è stata trasmessa o decisa.

- <a id="r9"></a>**R9** — Una creazione con il riferimento di una domanda annullata continua a non
  aprirne una seconda, ma la risposta dice che la domanda trovata è annullata, così chi chiama
  capisce perché non può riprendere da lì.

## Rischi

**Lo stub non tocca i database che la tabella ce l'hanno già, e questo è il rischio principale.**
Lo stub comincia con `if (Schema::hasTable('trail_applications')) { return; }`, e forestas ha una
copia pubblicata identica: modificarlo e lanciare `migrate` non cambia niente su locale,
dev.forestas e UAT. Verificato sul database locale il 30/11/2026: la colonna è ancora
`rejection_reason` e il `CHECK` ammette quattro valori. È già successo nello stesso punto, con
questa stessa colonna — `docs/knowledge/gate-pubblicazione-migrazioni.md` dello shard lo scrive
(oc:8567) — e il gate `publish-missing-migrations` non lo intercetta, perché in CI il database
parte vuoto. Stavolta però non si aggiunge una colonna, si rinomina: su un database non allineato
l'annullamento è rifiutato dal `CHECK` a ogni chiamata e ogni scrittura della motivazione fallisce,
quindi smette di funzionare anche il rigetto, che oggi funziona. In lettura non si rompe niente,
perché Eloquent su un attributo assente restituisce `null`.

Mitigazione: l'allineamento si fa **a mano**, come la procedura già stabilita, e lo statement è
questo:

```sql
ALTER TABLE trail_applications RENAME COLUMN rejection_reason TO closure_reason;
ALTER TABLE trail_applications DROP CONSTRAINT trail_applications_status_check;
ALTER TABLE trail_applications ADD CONSTRAINT trail_applications_status_check
  CHECK (status IN ('under_compilation','under_review','rejected','approved','cancelled'));
```

Va eseguito su ogni database che ha già la tabella. I test non lo coprono e non possono: girano su
un database migrato da zero, dove lo stub gira per intero.

**Il vincolo SQL è il punto in cui ci si accorge tardi.** Se l'enum cresce e il `CHECK` no, lo
stato nuovo passa la validazione PHP e viene rifiutato dal database: un errore che compare solo
alla prima chiamata vera, non nei test che non toccano quella colonna. Nessun automatismo lo vede —
il gate legge le colonne dichiarate negli stub, non i `DB::statement` che aggiungono i constraint.

**La rinomina della motivazione tocca codice che oggi funziona.** Settantatré occorrenze, fra cui
cinque file di lingua e una chiave esposta nell'API. Il rischio non è tecnico ma di copertura: una
occorrenza dimenticata in un file di lingua non rompe niente e si vede solo a schermo, mesi dopo.
Mitigazione: la rinomina si fa in un passo solo e si verifica che `rejection_reason` non compaia
più in nessun file del package fuori dalle cartelle `docs/features/` dei lavori passati.

**La rinomina ricade su ogni shard che monti il dominio.** `trail_registry` è un dominio opzionale
del package: qualunque altro shard che lo accendesse erediterebbe lo stesso disallineamento fra
stub e database al primo bump, e lo stesso `ALTER` da eseguire a mano.

**Il danno di un annullamento per sbaglio non è il numero, è il riferimento.** Il numero liberato
non ha fatto male a nessuno: `ShowApplicationController::approvedCode()` restituisce `null` finché
la domanda non è approvata, quindi il richiedente quel numero non l'ha mai ricevuto. Quello che
resta bloccato è il `reference`, che è `unique` nello stub: la domanda non si riapre (stato
terminale) e non si può ricreare con lo stesso riferimento. Una chiusura sbagliata si recupera solo
a mano sul database. È la combinazione di due scelte prese entrambe qui, ed è la ragione per cui lo
stato di partenza si controlla sotto lock e non prima.

**Il riuso del riferimento resta una domanda aperta verso Engineering.** La scelta presa — il
riferimento resta legato alla domanda annullata — vale se il SUS, ripresentando una pratica
ritirata, genera un riferimento nuovo. Non è stato verificato, ed è un fatto del loro sistema: se
riusassero lo stesso riferimento resterebbero bloccati, e non esiste un rimedio applicativo, perché
il vincolo è nel database. Va chiesto prima del go-live.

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

Previsti:

- `src/TrailRegistry/Enums/TrailApplicationStatus.php` — il caso nuovo e la sua `label()`
- `database/migrations/trail_registry/zz_2026_09_09_000001_create_trail_applications_table.php.stub`
  — il vincolo `trail_applications_status_check` e la rinomina della colonna della motivazione
- `src/TrailRegistry/TrailRegistryService.php` — il metodo di annullamento, sul modello di
  `reject()` e `confirmCompilation()`, con la propria motivazione di rilascio
- `src/Http/Controllers/Api/TrailRegistry/` — il controller nuovo del canale, con gli attributi
  Scramble e l'esempio `curl`; i testi delle guardie in `PatchApplicationController` e
  `StoreAttachmentController`; la risposta del riferimento già usato in `StoreApplicationController`;
  lo stato nuovo e la chiave rinominata in `ShowApplicationController`
- `src/Http/Requests/TrailRegistry/` — la Request della chiamata nuova, che riusa
  `Concerns/AuthorizesApiChannelApplication`
- `src/TrailRegistry/Models/TrailApplication.php` — `$fillable` e il docblock delle proprietà
- `src/TrailRegistry/Nova/TrailApplication.php` e `Nova/Actions/RejectTrailApplication.php` — il
  campo rinominato e lo stato nuovo
- `resources/lang/{it,en,fr,de,es}.json` — l'etichetta della motivazione e i messaggi nuovi
- `database/factories/` — `TrailApplicationFactory`
- `tests/Feature/TrailRegistry/` — i test della chiusura, della ripetizione, dei rifiuti e della
  rinomina
- `docs/resources/TrailRegistry.md` — lo stato nuovo e la motivazione unica

Il lavoro va su un branch del ticket aperto da `feature/sus-2026-seconda-revisione`, con la PR
verso quel branch e non verso `develop`.
