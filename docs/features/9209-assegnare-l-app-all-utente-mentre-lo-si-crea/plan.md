> Ticket: oc:9209
> Stato: fatto

# Piano — package

I requisiti sono in [overview.md](overview.md). La parte di forestas è in
[forestas plan.md](../../../../docs/features/9209-assegnare-l-app-all-utente-mentre-lo-si-crea/plan.md),
e si applica dopo: questa modifica attraversa i due repo e si merge prima qui.

L'ordine dei task non è arbitrario:

- i **task 0, 1, 2 e 3** sono un blocco solo. Il setup dei test lo apre e la misura dei rossi lo
  chiude: accendere i teams nel `TestCase` prima della migration darebbe una suite tutta rossa —
  la config guarderebbe colonne che non esistono — e la misura dei rossi ha bisogno degli override
  del task 3. In mezzo, finché schema, lettura e scrittura non sono tutti e tre al nuovo modello,
  i permessi rispondono male;
- i **task 4, 5, 7 e 9** sono il secondo blocco: il task 4 toglie `assignedApps()`, che
  `AbstractUserResource.php:49` carica in `$with`, e cambia la firma di `editableAppIds()`, di cui
  `ScopedToEditableApps.php:34` è l'unico chiamante esterno. Fra 4 e 5 le liste di Nova andrebbero
  in errore, fra 4 e 9 l'index degli utenti. In alternativa il parametro del permesso resta
  opzionale fino al task 5.

Le migration già esistenti non sono un ostacolo: nessuna usa metodi di spatie che dipendono dai
teams, quindi un `migrate:fresh` con la config accesa non si rompe prima della migration nuova.

## 0. Il terreno dei test

Prima di toccare il codice: `tests/TestCase.php` accende i teams, e nasce un setup con **due
app**. Su una sola app il modello sembra funzionare anche quando non funziona, e metà delle
verifiche di questo piano non distinguerebbero nulla.

Qui si misura anche quanto costa il resto: `assignRole` e `syncRoles` compaiono **194 volte in 83
file di test** fra package e shard, e molte di quelle chiamate girano senza app o con due. Montati
gli override del task 3, la suite va lanciata una volta in background con l'output su file, per
contare i rossi invece di indovinarli.

**Conta la causa, non il numero.** Un rosso **in scrittura** — un ruolo di contenuto assegnato
senza app, o con due app senza indicarla — è lavoro meccanico, che un helper del `TestCase`
risolve anche se i file sono cinquanta. Un rosso **in lettura** — un test esistente a cui
`hasRole`, `can` o una lista rispondono diversamente da prima — ne basta uno per fermarsi:
smentirebbe [R4](overview.md#r4), «nessun controllo esistente cambia risposta», che è l'ipotesi su
cui poggia tutto il resto.

E nessun ripiego «solo nei test» per far tornare verdi le scritture: se una chiamata ha bisogno
di un'app, è il codice di produzione che deve dirlo.

Un'App con `native_app_deep_link_enabled = true` richiede `Bus` e il disco `well_known_registry`
fakati: scrive sul registro SFTP condiviso, ed è un effetto che non si annulla.

## 1. Migration: `app_id` sulle tabelle di spatie

Una migration del package, non lo stub di `permission:setup-teams` — che mette un default sulla
colonna e lo lascia lì per sempre, ed esce in silenzio se la config ha i teams spenti.

- Aggiunge `app_id` **nullable e senza default** a `model_has_roles` e `model_has_permissions`, e
  a `roles`. **Non** alla tabella `permissions`: lo schema dei teams non la tocca
  (`create_permission_tables.php.stub:27-32`).
- Fa il backfill: `apps.user_id` per i ruoli di contenuto — e dove c'è una sola app, quella;
  il valore «non dato per un'app» ([R13](overview.md#r13)) per quelli che non restringono,
  **sempre**, anche su uno shard con una sola app.
- È un **INSERT, non solo un UPDATE**: un `Editor` owner di tre app diventa tre righe.
- Se restano righe senza app, **si ferma elencandole**, con email e ruolo
  ([R12](overview.md#r12)). Non cancella e non indovina.
- Gira **in transazione**, così quando si ferma il database è com'era e la si può rilanciare dopo
  aver sistemato le righe.
- Controlla il proprio lavoro prima di chiudere: ogni coppia utente-ruolo presente all'inizio
  esiste almeno una volta alla fine, altrimenti eccezione.
- Offre una **modalità di sola stampa**, che mostra riga → app senza scrivere: chi la lancia su un
  altro shard non lo fa al buio. Deve restare rilanciabile anche dopo, come controllo: quando i
  permessi di un ruolo cambiano, le sue righe possono finire fuori genere, e questo è il modo di
  accorgersene.
- Solo allora mette la colonna NOT NULL, rifà le primary key di `model_has_roles` e
  `model_has_permissions` e la unique di `roles`.
- Nessuna chiave esterna su `app_id`: il valore che significa «nessuna app» non corrisponde a
  nessuna riga di `apps`, e una cascata toglierebbe il ruolo a chi ce l'ha registrato.
- `down()` non ricostruisce i dati: lo dichiara, e il howto dice di fare un dump prima.
- **Toglie `assignables`** con un `dropIfExists`: ogni shard lancia comunque questa migration, e
  così non ne serve una in più (la create di quella tabella è protetta da `Schema::hasTable`,
  quindi modificarla non basta dove è già girata).

Il backfill va scritto in una classe richiamabile, non solo dentro la migration: altrimenti non è
verificabile, perché la suite crea lo schema su tabelle vuote e il backfill non verrebbe mai
esercitato.

**Verifica:** partendo da righe scritte nello schema vecchio, le derivabili finiscono sull'app
giusta, i ruoli che non restringono sul valore di [R13](overview.md#r13), e la migration si ferma
su quelle che non sa derivare, nominandole. Più: la colonna non ha default, e la primary key è
quella nuova.

## 2. `User`: la lettura senza app

`src/Models/User.php` — `roles()` e `permissions()` sovrascritte: con il contesto nullo non
applicano il filtro per app, così un controllo che non nomina un'app risponde «su almeno un'app»
([R4](overview.md#r4)). Con un contesto impostato si comportano come spatie.

Dove i ruoli si mostrano o si contano, il risultato è distinto ([R11](overview.md#r11)): a
contesto nullo chi ha lo stesso ruolo su due app oggi lo riceve due volte.

**Verifica:** un `Administrator` registrato su una sola app resta `Administrator`; chi ha
`EcEditor` sull'app 1 e `Validator` sull'app 2 li ha entrambi; la colonna dell'index e il campo
dei ruoli mostrano ogni ruolo una volta sola; e la lettura per ruolo passata da
`whereHas('roles')` — `scopeRole`, che `app/Nova/Traits/FiltersUsersByRoleTrait.php:13` usa —
risponde come prima.

## 3. `User`: la scrittura con l'app

⚠️ Fatto diversamente: anche i permessi dati direttamente passano da un override — vedi «Divergenze dal piano» in [notes.md](notes.md).

`assignRole()`, `syncRoles()` e `removeRole()` sovrascritte ([R6](overview.md#r6)): impongono
l'app, dentro una closure che la imposta e la ripristina in `finally`.

Per un ruolo che non restringe l'app non si cerca: si scrive sul valore di
[R13](overview.md#r13), sempre, anche quando lo shard ne ha una sola. Per un ruolo di contenuto,
se l'app non è indicata si prende l'unica dello shard; dove sono più di una, si fallisce con un
errore che dice cosa manca; con zero app si fallisce comunque.

Togliere un ruolo lo toglie nel suo genere, e porta via anche le righe di genere diverso rimaste
indietro: altrimenti chi lo rimuove in Nova lo vede sparire e l'utente ce l'ha ancora.

`syncRoles()` in particolare non deve toccare i ruoli delle altre app: senza questo, con la
lettura del task 2, il suo `detach()` le staccherebbe tutte.

Niente resolver con ripiego: il contesto resta quello di spatie, sempre nullo di suo. Un ripiego
nel resolver farebbe sì che su uno shard con una sola app il contesto non sia mai nullo, e la
regola del task 2 non verrebbe mai esercitata lì.

Tre cose da fare bene, perché un errore qui toglie ruoli senza dare errori:

- **Il contesto si confronta con `=== null`, mai come valore falso.** Se il valore di
  [R13](overview.md#r13) fosse `0`, un `if (! $teamId)` lo scambierebbe per «nessun contesto»: la
  scrittura di un `Administrator` diventerebbe una lettura su tutte le app, e il `detach` che
  segue le svuoterebbe.
- **Gli override rientrano l'uno nell'altro.** `syncRoles` di spatie chiama `assignRole`
  (`HasRoles.php:242`) e, con gli eventi accesi, `removeRole` (`:232-235`): la closure interna
  deve ripristinare il **valore precedente**, non azzerare, e riusare un contesto già attivo
  invece di sovrascriverlo.
- **`syncRoles` fa prima il detach e poi l'attach.** Se l'attach fallisce l'utente resta senza
  ruoli — e se è l'amministratore che sta modificando se stesso
  (`AbstractUserResource.php:102-106`) si chiude fuori da Nova. Va in transazione.
- **Un invariante nei test:** dopo ogni scrittura su un'app, le righe delle altre app di quello
  stesso utente sono identiche a prima.

**Verifica:** `assignRole` su un'app non tocca le altre; `syncRoles` neppure, nemmeno quando
rientra in sé stesso; con zero app un ruolo che non restringe si scrive ([R13](overview.md#r13)) e
uno di contenuto fallisce; su multi-app senza app indicata l'errore arriva prima della scrittura.

## 4. `User`: i controlli che nominano l'app

- `canEditApp($appId, $permission)` — query diretta su `model_has_roles` join
  `role_has_permissions`, senza toccare il contesto: Nova chiama la policy per ogni riga, e uno
  stato di processo lasciato lì condizionerebbe i `canSee` successivi.
- `editableAppIds($permission)` — le app in cui l'utente ha un ruolo che porta **quel** permesso,
  più quelle di cui è owner ([R5](overview.md#r5)). Senza il permesso nel criterio, chiunque abbia
  un ruolo qualsiasi vedrebbe tutto: misurato, un `Sus` vedeva 757 tracce.
- I permessi diretti residui non contano per questa via.
- Via `assignedApps()` e `isAssignedTo()`.

**Verifica:** con due app, un `EcEditor` registrato sull'app 1 vede i contenuti dell'app 1 e
**non** quelli dell'app 2; un `Sus` nessuno; l'owner continua ad accedere alla propria.
L'`Administrator` non serve a verificare la query, perché passa dal bypass dei ruoli.

## 5. `ScopedToEditableApps`: il filtro delle liste

`src/Nova/Concerns/ScopedToEditableApps.php` — il filtro passa il permesso della Resource a
`editableAppIds()` ([R7](overview.md#r7)). Resta l'esclusione dei ruoli che non restringono.

Quel permesso oggi non esiste da nessuna parte: non c'è una corrispondenza Resource → permesso. Va
dichiarata sulla Resource, per tutte quelle che usano il trait — tracce, POI, Layer.

**Verifica:** con due app, la lista delle tracce di un `EcEditor` dell'app 1 contiene solo le sue;
una Resource che non dichiara il permesso lo segnala invece di non filtrare.

## 6. Il controllo di coerenza all'avvio

⚠️ Fatto diversamente: il controllo tace anche quando la tabella non c'è e sotto test — vedi [notes.md](notes.md).

`src/WmPackageServiceProvider.php` — se la config e lo schema non sono entrambi al nuovo modello,
lo shard lo dichiara con un errore che dice cosa lanciare ([R9](overview.md#r9)).

Due vincoli: **non deve impedire di lanciare il rimedio** — i comandi di migration e di
configurazione restano eseguibili — e non interroga lo schema a ogni richiesta.

**Verifica:** con la config spenta e le colonne presenti lo shard lo dice, e con la config accesa
e le colonne assenti anche; `php artisan migrate` e `config:clear` girano in entrambi i casi; e il
numero di query di una richiesta non cresce.

## 7. Nova: la scheda dell'utente

`src/Nova/AbstractUserResource.php`:

- Il campo dei ruoli porta anche l'app dove le app sono più di una, in creazione e in modifica
  ([R3](overview.md#r3)); spuntare un ruolo per un'app non tocca gli altri.
- Per i ruoli che non restringono per app non si chiede di sceglierla, perché la scelta non
  avrebbe effetto: `ScopedToEditableApps` li esclude dal filtro comunque. Quali siano si ricava
  dai permessi del ruolo, non da una lista scritta a mano.
- La colonna dell'index mostra la coppia ruolo-app al posto di «Assigned apps»
  ([R8](overview.md#r8)).
- Via il `MorphToMany` «Assigned apps» con la sua `Select` «Role».

`src/Nova/App.php` — via il riquadro «Assigned users».

**Verifica:** è un test del package, con due app e una richiesta Nova di creazione — in locale su
forestas il caso multi-app non esiste. Con una sola app non compare nessuna scelta e l'utente vede
subito i contenuti; con due la scelta c'è e vale solo per l'app scelta.

Qui va verificato il percorso che [R2](overview.md#r2) descrive e che non ho mai provato: su un
modello non ancora salvato l'attach è differito a `saved` (`HasRoles.php:166-177`), quando la
closure del task 3 è già chiusa. `$teamPivot` è catturato alla chiamata, quindi dovrebbe finire
sull'app giusta — ma è il percorso del ticket, e va dimostrato, non dedotto.

## 8. I punti che scrivono ruoli fuori da una richiesta

⚠️ Fatto diversamente: l'`Editor` dell'import si assegna nel job, non nel service — vedi «Divergenze dal piano» in [notes.md](notes.md).

- `src/Http/Controllers/AuthController.php:244` — l'app dal `referrer`, che la registrazione ha
  già (`:112-113, 167, 236`).
- `src/Services/Import/GeohubImportService.php:787, 803, 885` — l'app dichiarata. È lo stesso
  utente che `ImportAppJob.php:122-123` rende owner dell'app importata.

**Verifica:** una registrazione via API su uno shard con più app crea l'utente, non risponde 500,
e il ruolo finisce sull'app del `referrer`; le tre `assignRole` dell'import GeoHub scrivono
sull'app importata.

## 9. Rimozione di `assignables`

`src/Models/Assignment.php`, `src/Traits/AssignableModel.php`,
`src/Support/AssignableRegistry.php` eliminati; via la registrazione del tipo nel service
provider; `src/Policies/UserPolicy.php:83-96` perde `attachAnyApp`, `attachApp` e `detachApp`; lo
stub di migration perde la create della tabella ([R8](overview.md#r8)).

`AssignableRegistry::register()` era API pubblica del package: la sua scomparsa va nel howto.

## 10. Test

- La creazione da Nova: su un modello non ancora salvato l'attach è differito a `saved`
  (`HasRoles.php:166-177`), quando il contesto è già chiuso. `$teamPivot` è catturato alla
  chiamata, quindi dovrebbe finire sull'app giusta — letto nel codice, mai provato, ed è il
  percorso di [R2](overview.md#r2).
- Un gruppo con **due app**: su una sola app il modello sembra funzionare anche quando non
  funziona.
- `syncRoles` che non stacca i ruoli delle altre app.
- Il controllo all'avvio, e che `migrate` giri lo stesso.
- I duplicati di [R11](overview.md#r11).
- Le definizioni dei ruoli restano condivise ([R10](overview.md#r10)): dopo
  `RolesAndPermissionsService::seedDatabase()` e dopo una scrittura con un contesto attivo, ogni
  riga di `roles` ha `app_id` nullo.
- Il caso senza app di [R13](overview.md#r13).
- `tests/Feature/AssignmentTest.php` sostituito.

Più i rossi contati al task 0, fra le 194 chiamate esistenti.

## 11. Documentazione

`docs/howto/migration-wm-package.md` — cosa deve fare uno shard che bumpa: il dump prima della
migration, la modalità di sola stampa, l'elenco di [R12](overview.md#r12) e cosa farsene, la
config da pubblicare, la scomparsa di `AssignableRegistry::register()`.

E la regola per chi arriva dopo, in `.claude/rules/modelli.md` e in
`docs/knowledge/autorizzazione-e-ruoli.md`: **nessun contesto impostato per tutta la richiesta** —
toglierebbe i poteri agli amministratori, ed è l'errore che si fa in buona fede — e **nessuna
scrittura diretta sulla relazione** (`$user->roles()->sync()`), che nessun override intercetta.
Il howto si legge al bump; queste due si leggono scrivendo codice, che è quando servono.
