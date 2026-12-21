> Ticket: oc:9209
> Stato: fatto

# Il ruolo di un utente si registra su un'app: i teams di spatie al posto di `assignables`

## Cosa cambia

Ogni assegnazione di un ruolo viene registrata su un'app: `model_has_roles` porta una colonna
`app_id`, e la riga dice «questo utente ha questo ruolo, e l'ha ricevuto **per quest'app**». È la
funzione `teams` di `spatie/laravel-permission`, dove il «team» è l'App.

La tabella `assignables`, il modello `Assignment`, il trait `AssignableModel`, il registro
`AssignableRegistry` e i campi Nova che li usavano **spariscono**: il loro contenuto — «questo
utente lavora su quest'app» — è dentro `model_has_roles`, insieme al ruolo.

**Come si leggono i ruoli non cambia.** `hasRole('Administrator')` e `can('access-nova')`
rispondono come prima, su ogni shard: «ha quel ruolo su almeno un'app». L'app entra nel discorso
solo in tre posti, e sempre perché il codice la nomina: `canEditApp($appId, …)`, il filtro delle
liste di Nova, e la **scrittura** di un ruolo.

Dove lo shard ha una sola app nessuno deve più scegliere niente: creando un utente con un ruolo,
l'app viene registrata da sola. Dove le app sono più di una, chi assegna un ruolo di contenuto
sceglie anche su quale app vale.

## Perché

Un utente lavora sui contenuti di un'app se ha il permesso (cosa sa fare) e l'app (dove). Finché
le due cose vivono in tabelle diverse esiste uno stato rotto: ruolo sì, app no — utente
configurato bene che entra in Nova e vede le liste vuote. Misurato su forestas il 21/12/2026, ed
è il difetto che ha aperto questo ticket.

Con il ruolo e l'app sulla stessa riga quello stato **non è rappresentabile**: non c'è
un'assegnazione senza la sua app. Il difetto non viene corretto, smette di essere possibile.

`assignables` era nata in oc:9158 per dare a spatie il terzo termine che gli manca. L'alternativa
di tenerla, trasformando la colonna `role` in una chiave esterna a `roles`, è stata valutata e
scartata: creerebbe una **seconda fonte** del «che ruolo ha», invisibile a `hasRole()` e `can()`.
Per farla contare bisognerebbe riscrivere la risoluzione ruolo → permessi passando da lì, cioè
rifare i teams a mano, e lo stato rotto resterebbe rappresentabile. Lo stesso terzo termine spatie
lo offre nativamente, e in oc:9158 l'avevo scartato con un argomento che non reggeva —
«`setPermissionsTeamId()` è uno stato globale, non decide riga per riga» — mentre il filtro riga
per riga serve comunque, con o senza `teams`.

## Punto di partenza

Verificato sul locale di forestas il 21/12/2026, con un prototipo funzionante.

- `spatie/laravel-permission` **7.2.3**, `teams` spento.
- `vendor/spatie/laravel-permission/src/Traits/HasRoles.php:72-73` — `roles()` applica **sempre**
  `wherePivot($teamsKey, getPermissionsTeamId())` quando i teams sono accesi; la condizione su
  `roles.app_id` si somma in AND. Un ruolo con `roles.app_id` null ha quindi una **definizione**
  condivisa fra le app, non un'assegnazione che vale ovunque.
- `HasRoles.php:156-163` — `assignRole` ricarica i ruoli e calcola `array_diff` con quelli
  correnti prima dell'`attach`: la lettura dentro una scrittura deve vedere la sola app su cui si
  sta scrivendo.
- `HasRoles.php:237` — `syncRoles` fa `roles()->detach()`.
- `vendor/spatie/laravel-permission/src/Traits/HasPermissions.php:100` — `model_has_permissions`
  è filtrata per team allo stesso modo dei ruoli.
- `vendor/spatie/laravel-permission/src/DefaultTeamResolver.php` — il contesto di default è
  `null`; il resolver è sostituibile da `config('permission.team_resolver')`
  (`PermissionRegistrar.php:57`).
- `vendor/spatie/laravel-permission/src/Models/Role.php:60-63` e `:156-158` — `Role::create()` e
  `findOrCreate()` scrivono `app_id = getPermissionsTeamId()` quando l'attributo manca.
- `vendor/spatie/laravel-permission/database/migrations/add_teams_fields.php.stub` — la migration
  generata da `permission:setup-teams` aggiunge la colonna con `->default('1')`, rifà la primary
  key di `model_has_roles` e `model_has_permissions` e la unique di `roles`; esce in silenzio se
  la config ha i teams spenti, il suo `down()` è vuoto e non mette nessuna chiave esterna su
  `app_id`.
- **78 controlli di ruolo o permesso in `src/`**, di cui **40 in `src/Policies/`**: con i teams
  accesi dipendono tutti dal contesto. Fra questi
  `src/Policies/Concerns/AuthorizesViaBypassRoles.php:34`,
  `src/WmPackageServiceProvider.php:930-983` (menu), `src/Models/User.php:393`
  (`canImpersonate`), `src/Nova/Concerns/ScopedToEditableApps.php:30`, che **esclude
  l'`Administrator` dal filtro** senza guardare l'app.
- Punti che **scrivono** ruoli fuori da una richiesta che possa impostare un contesto:
  `src/Http/Controllers/AuthController.php:244` (registrazione via API, che ha già l'app nel
  `referrer`: `:112-113, 167, 236`), `src/Services/Import/GeohubImportService.php:787, 803, 885`,
  più `:777` (`$user->roles->isNotEmpty()`).
- `src/Models/User.php:369-373` — `canEditApp($appId, $permission)`: il punto unico da cui passano
  `EcTrackPolicy::view()/update()` (righe 35, 56) ed `EcPoiPolicy` (35, 56).
- `src/Models/User.php:380-383` — `editableAppIds()` è oggi `ownedAppIds()` **più**
  `assignedAppIds()`: l'owner di un'app (`apps.user_id`) ci accede anche senza assegnazione.
- `src/Nova/AbstractUserResource.php:102-106` — il campo dei ruoli: `hasRole('Administrator')` e
  `syncRoles()` nel contesto corrente. `:107-117` — i permessi diretti sono già di sola lettura
  da oc:9158, non si scrivono più e compaiono solo dove righe residue esistono.
- `src/Models/User.php:310-316`, `src/Traits/AssignableModel.php`, `src/Models/Assignment.php`,
  `src/Support/AssignableRegistry.php`, `src/Nova/AbstractUserResource.php:126-133`,
  `src/Nova/App.php:109-115`, `src/Policies/UserPolicy.php:83-96` — il meccanismo `assignables`,
  nato in oc:9158 (`de3d52b7`, PR #377) e mergiato in `develop` il 21/12/2026.

### Cosa ha mostrato il prototipo

| Prova | Esito |
|---|---|
| Migration di setup su forestas | le 9 righe esistenti prendono `app_id = 1`, l'unica app: dato corretto senza intervento |
| Utente creato con il solo ruolo | `model_has_roles` riceve `(app_id 1, EcEditor, utente)` |
| `roles()` con contesto nullo, senza override | nessun ruolo, `can()` falso su tutto |
| `roles()` con contesto nullo, **con l'override** | utente con `EcEditor` su app 1 e `Validator` su app 2 → entrambi i ruoli, `can()` vero |
| Administrator con la riga solo sull'app 1, contesto forzato sull'app 2 | `hasRole('Administrator')` **falso**: è la prova che il contesto non va imposto alle letture |
| `assignRole` di un ruolo già posseduto su un'altra app, con contesto | la riga viene scritta: dentro una scrittura il contesto c'è, quindi l'override non è attivo e `array_diff` vede la sola app giusta |
| Creazione da Nova (`HasRoles.php:166-177`) | su un modello non ancora salvato l'attach è differito a `saved`, quando il contesto è già chiuso; `$teamPivot` è però catturato alla chiamata. Letto nel codice, da coprire con un test: è il percorso di [R2](#r2) |
| Lettura a contesto nullo di chi ha lo stesso ruolo su due app | `Validator, Validator, EcEditor`: la relazione restituisce duplicati |
| Controllo per record con query diretta | `true` su app 1, `false` su app 2, nessuno stato di processo toccato |
| Liste filtrate sulle app in cui l'utente ha **quel permesso** | `EcEditor`, `Editor`, `Administrator` → 757 tracce; `Sus` → 0 |
| Liste filtrate sulle app in cui l'utente ha **un ruolo qualsiasi** | `Sus` → 757 tracce: criterio sbagliato |

## Requisiti

- <a id="r1"></a>**R1** — Ogni assegnazione di un ruolo è registrata su un'app, e un'assegnazione
  di un ruolo di contenuto senza app non esiste. L'app registrata restringe **solo** i controlli
  che la nominano ([R5](#r5), [R7](#r7)); gli altri non la guardano.

  **Verifica**: migration lanciata sul database reale di forestas — le 9 righe esistenti sono
  tutte su un'app o su `App::ANY`, nessuna nulla, e la colonna è `NOT NULL` senza default. Le
  policy su una traccia dell'app 1 rispondono come prima del cambiamento per tutti e quattro i
  ruoli, `delete` dell'owner compreso.

- <a id="r13"></a>**R13** — Un ruolo che non restringe per app si registra dichiarandolo, con un
  valore che significa «non dato per un'app», e non occupando un'app a caso. Deve quindi essere
  possibile assegnarlo quando di app non ce n'è ancora nessuna: è il caso di uno shard che parte
  da zero, dove il primo amministratore nasce prima della prima app. Quel valore **non coincide
  mai con l'id di un'app reale**, è uno solo per tutto il package, e **vale sempre**, anche dove
  l'app è una sola: altrimenti uno shard con una app e uno con molte registrerebbero la stessa
  cosa in due modi diversi. **Anche un ruolo di contenuto, quando di app non ce n'è nessuna, si
  registra su quel valore**: quello stato appartiene all'installazione e non all'autorizzazione,
  e fermarsi lì impedirebbe al seeder di uno shard nuovo di creare l'utente che l'app la possiede
  (deciso durante il lavoro, vedi [notes.md](notes.md)).

  **Verifica**: su forestas, migration lanciata sul database reale — `Administrator` e `Sus` su
  `app_id = 0`, `Editor` ed `EcEditor` sull'app 1. Con due app, `assignRole('EcEditor')` senza
  app si ferma; con l'app indicata scrive. Con zero app, le suite dei due repo (2321 e 1047
  test) girano verdi, seeder compreso.
- <a id="r2"></a>**R2** — Dove lo shard ha una sola app, creare un utente e dargli un ruolo basta:
  l'app risulta registrata senza che nessuno la scelga, e l'utente vede subito i contenuti di
  quell'app.

  **Verifica**: su forestas (una sola app), il percorso esatto di Nova — `syncRoles` sul modello
  non ancora salvato, poi `save()` — produce `EcEditor (Sardegna Sentieri)`, `can('manage-ec-tracks')`
  vero e `editableAppIds` `[1]`, senza che nessuno abbia scelto l'app.

- <a id="r3"></a>**R3** — Dove le app sono più di una, chi assegna un ruolo di contenuto sceglie
  su quale app vale, in creazione e in modifica; assegnare un ruolo su un'app non tocca i ruoli
  che quell'utente ha sulle altre. Per i ruoli che non sono ristretti per app non si chiede di
  sceglierla, perché la scelta non avrebbe effetto; quali siano si ricava dai ruoli stessi, non da
  una lista scritta a mano che ogni shard dovrebbe aggiornare.

  **Verifica**: con due app il campo «App of the roles» compare (`authorizedToSee` vero; con una
  sola, falso) e porta le due app fra le opzioni. `assignRole('EcEditor', $secondaApp)` scrive sulla
  seconda senza toccare le righe della prima; `assignRole('Administrator')` nella stessa sessione
  non chiede l'app e va su `App::ANY`. Quali ruoli restringano si ricava dai permessi del ruolo
  (`roleRestrictsByApp()`), non da un elenco scritto a mano.

- <a id="r4"></a>**R4** — **Un controllo di ruolo o permesso che non nomina un'app risponde «su
  almeno un'app»**, ovunque: in una richiesta web, in un comando artisan, in un job, in un test.
  Nessuno dei controlli esistenti cambia risposta rispetto a prima, su nessuno shard, e vale anche
  per i permessi diretti residui, che restano visibili finché non vengono tolti.

  **Verifica**: fuori da una richiesta HTTP, i quattro ruoli di forestas rispondono come prima —
  `Administrator` ed `Editor` ed `EcEditor` hanno `access-nova` e `manage-ec-tracks`, `Sus` no. Le
  suite dei due repo girano verdi (2321 e 1047 test), e misurano quei controlli nei tre contesti:
  richiesta, comando, test.

- <a id="r5"></a>**R5** — Un controllo **su un'app precisa** si fa nominandola, e non dipende da
  nessuno stato impostato altrove nella richiesta. Chi ha il permesso lo esercita sulle app in cui
  ha un ruolo che lo porta e su quelle di cui è owner (`apps.user_id`), come prima: l'essere owner
  non sostituisce il permesso, si somma alle app in cui vale. I permessi diretti residui non
  contano per questa via.

  **Verifica**: `canEditApp(1, 'manage-ec-tracks')` è vero per `Editor` ed `EcEditor`, falso per
  `Sus`, e falso sull'app 2 per tutti; l'`Administrator` passa invece dal `before()` delle policy,
  come prima. `editableAppIds()` somma le app dei ruoli e quelle di `apps.user_id` senza che
  l'una sostituisca l'altra.

- <a id="r6"></a>**R6** — **Scrivere** un ruolo richiede l'app, e passa da metodi del package che
  la impongono: dove ce n'è una sola è quella, dove sono più di una e non è indicata l'operazione
  fallisce con un errore esplicito. Nessuna scrittura può toccare i ruoli di un'app diversa da
  quella su cui si sta scrivendo. Un ruolo si scrive e si toglie sempre nel proprio genere — sul
  valore di [R13](#r13) se non restringe, su un'app se è di contenuto — e togliere un ruolo lo
  toglie davvero: chi lo rimuove non deve ritrovarselo addosso perché una riga di genere diverso
  è rimasta indietro.

  **Verifica**: in sequenza sullo stesso utente — `assignRole('Administrator')` → `@0`;
  `assignRole('EcEditor')` → `@1`; `syncRoles(['Administrator','Editor'])` → `@0` e `@1` nella
  stessa chiamata, cioè due destinazioni diverse; `removeRole('Administrator')` lo toglie ovunque;
  `syncRoles([])` svuota. Vale anche per i permessi dati direttamente, che hanno la stessa colonna
  obbligatoria: `givePermissionTo` e `revokePermissionTo` passano dagli stessi metodi. Cercate in
  package e shard le scritture diritte sulla relazione: l'unica, in `AuthController`, è stata
  portata su `syncRoles`.

- <a id="r7"></a>**R7** — Le liste di Nova e le policy restringono ai contenuti delle app in cui
  l'utente ha **quel permesso**, non in cui ha un ruolo qualunque.

  **Verifica**: misurato sulle 757 tracce di forestas — `EcEditor`, `Editor` e `Administrator` le
  vedono, `Sus` ne vede **0**. Con il criterio sbagliato («un ruolo qualsiasi su quell'app») il
  `Sus` ne vedeva 757: è la differenza che il requisito chiede.

- <a id="r8"></a>**R8** — `assignables`, `Assignment`, `AssignableModel` e `AssignableRegistry`
  non esistono più, e nessuna schermata di Nova mostra un'assegnazione separata dal ruolo: chi
  amministra vede la coppia ruolo-app.

  **Verifica**: `src/Models/Assignment.php`, `src/Traits/AssignableModel.php` e
  `src/Support/AssignableRegistry.php` eliminati, la tabella `assignables` non esiste più nel
  database dopo la migration, e il riquadro «Assigned users» su App e la colonna «Assigned apps»
  sulla scheda utente sono sostituiti dalla colonna che mostra la coppia, per esempio
  `Editor (Sardegna Sentieri)`.

- <a id="r9"></a>**R9** — Uno shard il cui database e la cui configurazione non sono entrambi
  passati al nuovo modello lo dichiara con un errore che dice cosa lanciare, **senza impedire di
  lanciarlo**: i comandi di migration e di configurazione restano eseguibili, e il controllo non
  interroga lo schema a ogni richiesta.

  **Verifica**: spenta `permission.teams` con la colonna presente, l'applicazione si ferma
  all'avvio con il messaggio che nomina il rimedio; riaccesa, riparte. `migrate`,
  `vendor:publish`, `config:` e `cache:` restano eseguibili, ed è da lì che si esce. Il controllo
  tace quando la tabella non c'è ancora — database non migrato — e non gira sotto test, dove lo
  schema si rifà a ogni corsa.

- <a id="r10"></a>**R10** — Le definizioni dei ruoli restano condivise fra le app (`roles.app_id`
  sempre nullo): un ruolo nuovo non nasce legato a un'app per effetto del contesto in cui è stato
  creato.

  **Verifica**: su forestas tutti e sette i ruoli hanno `roles.app_id` nullo, e un ruolo creato
  con un contesto d'app attivo nasce anch'esso nullo.

- <a id="r11"></a>**R11** — Dove i ruoli di un utente vengono mostrati o contati, chi ha lo stesso
  ruolo su più app lo vede una volta sola.

  **Verifica**: un utente con `EcEditor` su due app ha due righe in `model_has_roles`, ma
  `$user->roles` ne mostra **uno solo**, e la colonna di Nova scrive `EcEditor (Seconda, Sardegna
  Sentieri)` — il ruolo una volta, le app accanto.

- <a id="r12"></a>**R12** — Il backfill non inventa e non cancella: deriva l'app da `apps.user_id`
  per i ruoli di contenuto, registra come non ristretti ([R13](#r13)) quelli che non lo sono, e
  sulle righe che non sa derivare si ferma elencandole, perché chi lancia la migration decida.

  **Verifica**: sul database reale di forestas il backfill ha derivato `Editor` ed `EcEditor`
  sull'app 1 e lasciato `Administrator` e `Sus` non ristretti, senza righe perse: `run()` controlla
  che ogni coppia utente-ruolo presente prima esista dopo, e solleva se non è così. Nessuna riga
  è risultata non derivabile; quelle che lo fossero vengono elencate invece di essere indovinate.

## Rischi

- **Imporre il contesto alle letture toglierebbe i poteri agli amministratori.** Un
  `Administrator` con la riga sull'app 1 e il contesto impostato sull'app 2 risulta senza quel
  ruolo: misurato. È il motivo per cui [R4](#r4) non ammette un contesto che valga per tutta la
  richiesta, e per cui non va introdotto un middleware che lo imposti. Se qualcuno lo aggiungesse
  in buona fede più avanti, il danno sarebbe immediato e diffuso.
- **Un contesto che ripiega da sé nasconde il caso multi-app.** Se il contesto venisse risolto
  automaticamente sull'unica app dello shard, su forestas non sarebbe mai nullo: le letture
  resterebbero filtrate e la regola di [R4](#r4) non verrebbe mai esercitata dai suoi test,
  mentre gli shard con più app girerebbero sull'altro percorso. Il ripiego sull'unica app deve
  quindi stare **nelle scritture** ([R6](#r6)), non nella risoluzione del contesto.
- **`syncRoles()` senza un'app staccherebbe i ruoli di ogni app.** Fa `roles()->detach()`
  (`HasRoles.php:237`), e con la lettura di [R4](#r4) quel detach prenderebbe tutto. È il punto in
  cui si può cancellare silenziosamente la configurazione di un'altra app, ed è la ragione per cui
  [R6](#r6) chiede che le scritture passino dai metodi del package. Resta scoperto chi scrive
  direttamente sulla relazione — `$user->roles()->sync()` o `->detach()` — che nessun override
  intercetta.
- **Il contesto mancante in scrittura è un errore SQL.** `assignRole` scrive
  `app_id = getPermissionsTeamId()` (`HasRoles.php:152-153`): con `null` su una colonna NOT NULL
  in primary key fallisce. I punti esposti sono `AuthController:244` — una registrazione via API
  che risponderebbe 500 — `GeohubImportService:787, 803, 885`, i seeder e le action degli shard.
- **`app_id = 1` di default è giusto solo dove l'app è una.** La migration dello stub lo mette a
  tutte le righe esistenti e **lascia il default sulla colonna per sempre**, così ogni insert
  futuro che dimentica l'app finisce sull'app 1 senza errori. Su uno shard con più app il backfill
  va derivato da `apps.user_id`, che copre per costruzione gli utenti creati dall'import GeoHub —
  `ImportAppJob.php:122-123` rende owner dell'app lo stesso utente a cui `assignEditorRole` dà
  `Editor`, e gli autori UGC prendono `Contributor`, che non porta permessi di contenuto. Resta
  fuori solo chi ha un ruolo di contenuto ed è stato creato a mano senza possedere un'app: su
  quelle righe la migration si ferma elencandole ([R12](#r12)), invece di indovinare o di
  cancellarle. Sono poche, il `down()` dello stub è vuoto, e un ruolo tolto in silenzio
  cancellerebbe l'unica traccia di un'intenzione — magari proprio quella che questo ticket rende
  finalmente realizzabile.
- **Registrare un ruolo che non restringe su un'app a caso direbbe il falso.** «Administrator
  sull'app 2» non limita niente, perché `ScopedToEditableApps.php:30` esclude quel ruolo dal
  filtro, ma suggerisce una restrizione che non c'è; e se quell'app venisse cancellata, con una
  chiave esterna a cascata l'amministratore perderebbe il ruolo. È il motivo di [R13](#r13), ed è
  anche la ragione per cui su `app_id` non va nessuna chiave esterna: il valore che significa
  «nessuna app» non corrisponde a nessuna riga di `apps`.
- **Con zero app non si sarebbe partiti.** `database/seeders/SardegnaSentieriSeeder.php` scriveva i ruoli
  alle righe 28 e 39 e crea l'app alla 42: con `app_id` NOT NULL dentro la primary key, su uno
  shard nuovo quelle due scritture falliscono e l'installazione si ferma. Il ruolo di contenuto
  (`Editor`, riga 28) resta comunque da spostare dopo la creazione dell'app, perché per quello
  [R13](#r13) non vale.
- **La migrazione tocca le tabelle di spatie su quattro shard con dati**: primary key di
  `model_has_roles` e `model_has_permissions`, unique di `roles`. Il `down()` dello stub è vuoto:
  prima di applicarla si fa un dump delle tre tabelle.
- **La config e lo schema possono divergere in silenzio.** I `teams` si accendono da
  `config/permission.php`, che sta nello shard; la migration dello stub, se la config è spenta,
  risulta applicata senza aver fatto nulla, e accendere i teams dopo non la rilancia. È il caso che
  [R9](#r9) deve rendere impossibile — stando attento a non impedire proprio il comando che
  rimedia.
- **Cambiare i permessi di un ruolo ne cambia il genere, e lascia indietro le sue righe.** Quali
  ruoli restringono si ricava dai loro permessi ([R3](#r3)): dare `manage-ec-tracks` a un ruolo
  che prima non restringeva trasforma tutte le sue assegnazioni in «ruolo di contenuto senza
  app», che è esattamente lo stato rotto che questo ticket chiude. Non va vietato con un vincolo
  — i permessi di un ruolo cambiano legittimamente — ma la stampa di controllo della migration
  deve poter essere rilanciata quando si vuole, per elencare le righe fuori genere.
- **Il valore di [R13](#r13) non è «nessun contesto».** Se fosse un numero come `0`, un controllo
  scritto come `if (! $teamId)` invece di `=== null` lo scambierebbe per contesto assente: la
  scrittura di un `Administrator` diventerebbe una lettura su tutte le app, e il `detach` che
  segue toglierebbe i ruoli di ognuna.
- **Un `Role::create()` o `findOrCreate()` chiamato con un contesto attivo nasce legato a
  quell'app** (`Role.php:60-63`), violando [R10](#r10) senza nessun segnale.
  `RolesAndPermissionsService.php:95-102` usa `firstOrCreate` del query builder e non ci passa —
  misurato a lavoro finito: tutti e sette i ruoli di forestas hanno `app_id` nullo, e un ruolo
  creato con un contesto attivo nasce anch'esso nullo. Resta una riga che chiunque riscriverebbe
  senza saperlo.

## Out of scope

- La tracciabilità delle modifiche (oc:9158) non viene toccata.
- I permessi per modello introdotti da oc:9158 (`manage-ec-tracks`, `manage-ec-pois`,
  `manage-layers`, `manage-feature-collections`, `view-taxonomies`) restano quelli, e non si
  scende all'operazione.
- I permessi diretti restano come li ha lasciati oc:9158: di sola lettura, residuo da togliere.
- L'allineamento degli altri shard (camminiditalia, maphub, osm2cai2) non è in questo ticket: i
  loro puntatori sono precedenti a oc:9158, e il passaggio lo faranno al bump, con il proprio
  backfill dove le app sono più di una.

## Moduli toccati

Previsti, nel package:

- `src/Models/User.php` — `roles()` e `permissions()` che senza contesto non filtrano per app
  ([R4](#r4)); `canEditApp()` ed `editableAppIds($permission)` come query dirette, con l'owner
  ([R5](#r5), [R7](#r7)); `assignRole()`, `syncRoles()` e `removeRole()` sovrascritti per imporre
  l'app ([R6](#r6)); via `assignedApps()` e `isAssignedTo()`
- `src/Nova/Concerns/ScopedToEditableApps.php` — filtro sul permesso della Resource
- `src/Nova/AbstractUserResource.php` — il campo dei ruoli che porta anche l'app dove le app sono
  più di una, senza toccare le altre e senza chiederla per i ruoli che non restringono; la colonna
  dell'index che mostra la coppia ruolo-app ([R8](#r8)); via il `MorphToMany` «Assigned apps»
- `src/Nova/App.php` — via il riquadro «Assigned users»
- `src/Http/Controllers/AuthController.php` — l'app dal `referrer` nella registrazione
- `src/Services/Import/GeohubImportService.php` — l'app dichiarata nelle tre `assignRole`
- `src/Policies/UserPolicy.php` — via `attachAnyApp`, `attachApp`, `detachApp`
- `src/Models/Assignment.php`, `src/Traits/AssignableModel.php`,
  `src/Support/AssignableRegistry.php` — eliminati
- `src/WmPackageServiceProvider.php` — via la registrazione del tipo, più il controllo di coerenza
  fra config e schema di [R9](#r9)
- `database/migrations/` — via la create di `assignables`; una migration del package che aggiunge
  `app_id` senza default, fa il backfill dichiarato e solo allora rifà le chiavi
- `tests/TestCase.php` e `tests/Feature/AssignmentTest.php` — i teams accesi nei test, un gruppo
  con due app perché il caso multi-app non resti senza copertura, i duplicati di [R11](#r11), il
  controllo all'avvio di [R9](#r9), le definizioni condivise di [R10](#r10) e il caso senza app di
  [R13](#r13)
- `.claude/rules/modelli.md` e `docs/knowledge/autorizzazione-e-ruoli.md` — la regola per chi
  arriva dopo: nessun contesto impostato per tutta la richiesta, nessuna scrittura diretta sulla
  relazione `roles()`
- `docs/howto/migration-wm-package.md` — cosa deve fare uno shard che bumpa, e cosa farsene
  dell'elenco di [R12](#r12)

La parte dello shard è in
[forestas docs/features/9209-assegnare-l-app-all-utente-mentre-lo-si-crea/overview.md](../../../../docs/features/9209-assegnare-l-app-all-utente-mentre-lo-si-crea/overview.md).
