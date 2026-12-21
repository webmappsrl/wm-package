> Ticket: oc:9158
> Stato: approvata il 2026-12-17
> Stato: chiusa il 2026-12-21
>
> Le differenze fra questo testo e la versione approvata sono spiegate una per una in
> [notes.md](notes.md), sezione «Modifiche ai requisiti».

# Accesso ai contenuti per ambito, e log delle modifiche visibile

## Cosa cambia

Un utente può essere associato a uno o più **ambiti**, con un **ruolo** per
ciascuno. L'ambito è un modello qualsiasi che il package o uno shard registra
come tale: oggi l'`App` nel package e l'`Ente` in forestas, domani altri senza
che la struttura cambi.

L'associazione **aggiunge** diritti, non li sposta: `apps.user_id` continua a
fare esattamente quello che fa oggi, e le policy mettono in OR il controllo di
adesso e quello nuovo.

In più, il log che Nova già scrive a ogni salvataggio diventa visibile nella
detail view delle Resource, così si può sapere chi ha modificato cosa.

## Perché

Il limite di oggi è che `apps.user_id` è una colonna sola: un'app ha un
proprietario e basta, e solo lui può modificarne i contenuti. Chiunque altro,
quale che sia il suo ruolo, riceve `false`.

Questo blocca tre casi reali:

- **forestas** deve dare accesso a sette tecnici sulla stessa app (oc:9158);
- **osm2cai** ha un utente che lavora come editor su tre app diverse e deve
  vederle insieme;
- **camminiditalia** ha dovuto scrivere un override locale di cinque policy
  perché lì nessun gestore possiede l'app (oc:8181, oc:8587).

E dove un ambito diverso dall'app serviva davvero, gli shard se lo sono
costruito per conto proprio: osm2cai2 ha tre tabelle utente↔ambito scritte a
mano — `province_user`, `area_user`, `sector_user` — più `getSectors()` che ne
fa l'unione. Non è un caso isolato, è la stessa mancanza che si ripresenta.

Sul log: aprire gli accessi a più persone senza sapere chi ha modificato cosa
crea il problema che l'apertura stessa dovrebbe evitare — una segnalazione di
«è stato cambiato questo» a cui nessuno può rispondere. Per questo le due parti
si rilasciano insieme e non in due tempi.

## Punto di partenza

- `EcTrackPolicy::update()` oggi è `return $user->ownsApp($ecTrack->app_id);`
  (`src/Policies/EcTrackPolicy.php:52-56`). Il ruolo non viene guardato: su
  `EcTrack`, `Editor` e `Validator` sono indistinguibili.
- `ownsApp()` → `ownedAppIds()` → `$this->apps->pluck('id')`, con
  `apps(): HasMany` su `apps.user_id` (`src/Models/User.php:88-91`, `284-295`).
- Lo stesso criterio alimenta `EcPoiPolicy`, `UgcTrackPolicy`, `UgcPoiPolicy`,
  `LayerPolicy`, i filtri `AbstractEcResource.php:42`,
  `AbstractUgcResource.php:47`, `Nova/Layer.php:65`, e i due filtri Nova
  `AppFilter.php:61` e `FormSchemaFilter.php:57`.
- `apps.user_id` fa però anche un secondo mestiere, che con i permessi non
  c'entra: comporre i contenuti dell'app, con sei query della forma
  `EcTrack::where('user_id', $this->user_id)` (`src/Models/App.php:329`, `347`,
  `544-569`). La relazione si chiama già `author()` (`App.php:88-91`).
- `AppPolicy::update()` e `::view()` sono `return true` per chiunque
  (`src/Policies/AppPolicy.php:31-39`), e `AppPolicy` non ha né `before()` né il
  trait di bypass: l'`Administrator` non passa per il fatto di essere tale.
- Quando una policy non dichiara un metodo di associazione **Nova autorizza**
  (`vendor/laravel/nova/src/Authorizable.php:277-279` e `299-301` per attach,
  `322-324` per detach); lo stesso quando la Resource non ha nessuna policy
  registrata (`268-270`).
- Il campo «Permissions» della scheda utente è in sola lettura per chi non è
  nella whitelist `super_admin_emails`, ed elenca solo
  `manage roles and permissions` e i `validate %`
  (`src/Nova/AbstractUserResource.php:100-103`, `127-141`).
- Il log esiste già: `ResourceUpdateController.php:45-49` di Nova chiama
  `forResourceUpdate()` a **ogni** salvataggio dal form, e `ActionEvent.php:116-125`
  salva `user_id`, `name`, `original` e `changes`. In forestas ci sono 112 righe
  in `action_events` dal 07/04/2026. Nessun modello usa però il trait
  `Actionable`, quindi quel log non compare da nessuna parte.
- `spatie/laravel-permission` 7.2.3 governa i ruoli globali. La sua funzione
  `teams` è spenta (`'teams' => false`) e resta tale.

## Requisiti

- <a id="r1"></a>**R1** — Un utente può essere associato a uno o più ambiti, con
  un ruolo per ciascuno. L'associazione vive in una tabella del package, e
  l'ambito è **polimorfico**: qualunque modello con una tabella può essere
  registrato come ambito, anche se vive in uno shard e il package non lo
  conosce. È il motivo per cui non c'è una foreign key sull'ambito: una chiave
  esterna vincolerebbe la tabella ai soli modelli noti al momento della
  migration, cioè a quelli del package. In questo rilascio il ruolo sul legame
  ha un solo valore, quello dell'editor: è una stringa propria della tabella,
  non un ruolo di `spatie/laravel-permission`, e non si somma né si confronta
  con quelli.
  - **Verifica:** [database/migrations/zz_2026_12_17_000001_assignments_roles_and_permissions.php.stub](../../../database/migrations/zz_2026_12_17_000001_assignments_roles_and_permissions.php.stub) › `createAssignablesTable`
- <a id="r2"></a>**R2** — Essere associati a un ambito dà due cose diverse a
  seconda di che cosa sia l'ambito, e il package le offre entrambe:
  **l'ambito come oggetto** — si modifica il record stesso, e la regola non
  dipende da quale modello sia: vale per qualunque ambito registrato, senza
  codice specifico; **l'ambito come contenitore** — si modificano i contenuti,
  che sono altri record, e lì la strada dall'ambito al contenuto è propria di
  ogni tipo (per l'`App` è la colonna `app_id`, per un `Layer` sarebbe la
  tabella `layerables`). Per ogni contenitore si scrive una classe con due
  metodi: se un utente può toccare un record, e come si filtra la lista. Una
  volta per contenitore, non per utente né per ruolo. Si verifica così: il
  package espone un unico punto che risponde «questo utente è associato a questo
  record?» per qualunque modello registrato, e un test lo prova con un modello
  che il package non conosce.
  - **Verifica:** [tests/Feature/AssignmentTest.php](../../../tests/Feature/AssignmentTest.php) › `test_il_meccanismo_vale_anche_per_un_modello_che_il_package_non_conosce`
- <a id="r3"></a>**R3** — Per l'`App` come contenitore, l'associazione aggiunge
  l'accesso ai contenuti editoriali — tracce e POI — a chi non ne è owner:
  **vederli e modificarli**, se ha anche il permesso di quel modello
  (`manage-ec-tracks`, `manage-ec-pois`). I **layer** non sono contenuto ma
  struttura dell'app, e restano a chi la possiede. `create` non entra nel nuovo criterio e resta come
  oggi: la policy di creazione non riceve il record, quindi non sa di quale app
  si tratti — `EcTrackPolicy::create()` è `! hasRole('Guest')`
  (`src/Policies/EcTrackPolicy.php:42-45`), e `LayerPolicy::create()` nega a chi
  è `Editor` (`LayerPolicy.php:41-48`). Che il contenuto creato finisca nell'app
  giusta è compito di [R12](#r12), non dell'associazione. `delete` resta
  all'owner, perché `ownsApp()` oggi regge anche quella ability
  (`EcTrackPolicy.php:66`) e in produzione i dati sono permanenti.
  Non toglie niente a nessuno: le policy mettono in OR il controllo di oggi
  (`ownsApp()`) e quello nuovo, e i permessi nascono assegnati ai ruoli che già
  lavoravano sugli EC, così chi passa adesso continua a passare.
  **Gli UGC restano fuori**: il `Validator` continua a vederli e a moderarli su
  tutte le app, come oggi (`bypassRoles()` di `UgcTrackPolicy`, `UgcPoiPolicy`,
  `MediaPolicy`, e l'esclusione in `AbstractUgcResource`). La moderazione delle
  segnalazioni degli utenti è trasversale per natura, e su camminiditalia il
  `Validator` è il ruolo operativo: cambiarlo sarebbe una ripercussione su uno
  shard che non l'ha chiesto.
  - **Verifica:** [tests/Feature/AssignmentTest.php](../../../tests/Feature/AssignmentTest.php) › `test_l_assegnato_vede_e_modifica_ma_non_cancella`
- <a id="r4"></a>**R4** — Nelle liste di Nova un utente vede i contenuti delle
  app di cui è owner **e** di quelle di cui è editor, tutti insieme anche
  quando sono più di una, senza selezionare un contesto.
  - **Verifica:** [tests/Feature/AssignmentTest.php](../../../tests/Feature/AssignmentTest.php) › `test_le_app_lavorabili_sono_possedute_piu_assegnate`
- <a id="r5"></a>**R5** — Sui **contenuti editoriali** ([R3](#r3), [R4](#r4))
  nessuno shard cambia comportamento al rilascio: a tabella delle associazioni
  vuota i test di policy e di `indexQuery` esistenti passano senza modifiche, e
  nessuna migrazione di **dati** è necessaria. Fanno eccezione, dichiarata:
  [R11](#r11) e [R13](#r13), che non valgono finché la loro migrazione dei
  permessi non è stata eseguita sullo shard, e [R13](#r13), che è l'unica parte
  del lavoro che **toglie** un accesso oggi aperto a tutti.
  - **Verifica:** [tests/Feature/AssignmentTest.php](../../../tests/Feature/AssignmentTest.php) › `test_l_owner_resta_come_prima`
- <a id="r6"></a>**R6** — `apps.user_id` cambia nome in Nova, non nel codice:
  l'etichetta del campo passa da «Author» a «Owner», mentre la colonna e la
  relazione `author()` non si rinominano. Resta l'**owner** dell'app, uno solo,
  con il diritto di modificarla. `ownsApp()`
  resta come è scritto oggi e continua a comporre i contenuti dell'app. Gli
  **editor** dell'app sono una cosa nuova e possono essere molti: stanno nella
  tabella delle associazioni, e non sostituiscono l'owner. L'owner **non** si
  duplica nella tabella: sono due cose distinte, «uno» e «molti», e la tabella
  non sa esprimere «uno solo per ambito».
  - **Non fatto:** l'etichetta del campo è rimasta «Author» (`src/Nova/App.php:235`). Era la parte minore del requisito, non l'ha chiesta nessuno durante il lavoro, e rinominarla tocca ogni shard: si fa quando serve.
- <a id="r7"></a>**R7** — Associare o togliere un utente da un ambito è a sua
  volta autorizzato. Ogni ambito registrato dichiara i metodi di policy che Nova
  interroga per le associazioni: senza di essi Nova autorizza chiunque
  (`Authorizable.php:277-279`, `299-301`), e un qualunque utente di Nova
  potrebbe aggiungersi come editor di qualunque app. Quei metodi controllano un
  **permesso**, non un ruolo, e il permesso è uno solo per tutti gli ambiti:
  chi può assegnare un ambito può assegnarsi qualunque ambito, quindi è già un
  potere amministrativo e dividerlo per tipo non aggiunge niente. I metodi
  esistono su **entrambi i lati** da cui Nova espone l'associazione — la scheda
  dell'ambito e quella dell'utente — e comprendono `detach`: Nova interroga la
  policy della Resource da cui si parte, quindi coprirne uno solo lascia aperto
  l'altro — Nova autorizza quando il metodo manca: `Authorizable.php:277-279`
  e `299-301` per attach, `322-324` per detach. Si verifica con un test che da
  ciascun lato un utente senza permesso riceva un diniego su attach e su detach.
  - **Verifica:** [tests/Feature/AssignmentTest.php](../../../tests/Feature/AssignmentTest.php) › `test_assegnare_richiede_il_permesso`
- <a id="r8"></a>**R8** — Il permesso di [R7](#r7) nasce assegnato
  all'`Administrator` nello stesso rilascio, su tutti gli shard, e compare fra
  quelli che si possono assegnare da Nova. Senza l'assegnazione nessuno
  potrebbe più associare editor, perché `AppPolicy` non ha un bypass per
  l'`Administrator`; senza l'estensione della lista del campo «Permissions»
  il permesso esisterebbe ma non sarebbe assegnabile dall'interfaccia.
  - **Verifica:** [database/migrations/zz_2026_12_17_000001_assignments_roles_and_permissions.php.stub](../../../database/migrations/zz_2026_12_17_000001_assignments_roles_and_permissions.php.stub) › `seedRolesAndPermissions`
- <a id="r9"></a>**R9** — Nella detail view delle Resource si vede chi ha
  modificato il record e cosa è cambiato, comprese le modifiche registrate
  prima di questo lavoro. Il log lo apre il permesso `view-action-log`, che
  nasce assegnato ad `Administrator` ed `Editor` su ogni shard: non lo vede chi
  lavora sui contenuti senza possederli. Senza di esso, al
  rilascio il log comparirebbe a chiunque entri in Nova su tutti e quattro gli
  shard, perché la Resource del log di Nova autorizza `viewAny` a tutti.
  - **Verifica:** [tests/Feature/UserAndAppPolicyTest.php](../../../tests/Feature/UserAndAppPolicyTest.php) › `test_il_log_e_riservato_a_chi_ha_il_permesso`
- <a id="r10"></a>**R10** — I ruoli globali di `spatie/laravel-permission`
  restano come sono. La funzione `teams` non viene accesa e le sue tabelle non
  vengono modificate.
  - **Verifica:** a mano — Giuseppe Bonfanti, 2026-12-21: `grep -rl 'teams' database/migrations/` non trova nessuna migration del lavoro che accenda i teams di spatie o tocchi le sue tabelle, e la suite del package gira con `'teams' => false`
- <a id="r11"></a>**R11** — L'accesso al Catasto Sentieri è governato da un
  **permesso**, non dal ruolo: `TrailRegistryPolicy::allows()` smette di
  chiamare `hasAnyRole(['Administrator', 'Editor'])`. Il permesso è assegnato ad
  `Administrator` ed `Editor` nello stesso rilascio, così chi vede il Catasto
  oggi continua a vederlo. Chi non deve vederlo riceve un ruolo che non porta
  il permesso: spatie somma i permessi e non conosce il diniego individuale,
  quindi un permesso dato al ruolo non si toglie al singolo utente.
  - **Verifica:** [tests/Feature/UserAndAppPolicyTest.php](../../../tests/Feature/UserAndAppPolicyTest.php) › `test_il_catasto_segue_il_permesso`
- <a id="r12"></a>**R12** — Una traccia, un POI o un layer creati da un **editor**
  dell'app compaiono nei contenuti dell'app esattamente come quelli creati
  dall'owner: `config.json`, API pubbliche `taxonomy/{name}/{term}`, geojson,
  classificazioni. Oggi non sarebbe così: il campo «User» di Nova ha come
  default `auth()->id()` (`src/Nova/AbstractGeometryResource.php:66-68`) e
  `EcTrack`/`EcPoi` non hanno un observer di autore, mentre i contenuti
  dell'app si compongono con `where('user_id', $app->user_id)`
  (`src/Models/App.php:329`, `347`, `544-569`, `AppConfigService.php:421`,
  `AppController.php:489` e `523`, `AppElbrusTaxonomyController.php:105`,
  `AppClassificationService.php:120`). Un contenuto creato da un editor
  sparirebbe dall'app senza alcun errore, restando visibile in Nova. Come si
  ottiene — il contenuto nasce con l'`user_id` dell'owner, oppure le query
  passano ad `app_id` — si decide nel piano.
  - **Verifica:** [src/Services/Models/App/AppConfigService.php](../../../src/Services/Models/App/AppConfigService.php) › `collect_taxonomies_from_tracks`
- <a id="r13"></a>**R13** — Le Resource `User` e `App` di Nova smettono di
  essere raggiungibili da chi non deve. Oggi non hanno una policy che le
  protegga: `AppPolicy` autorizza `viewAny`, `view`, `update` e `delete` a
  chiunque (`src/Policies/AppPolicy.php:26-45`), `src/Policies/UserPolicy.php`
  esiste ma non è registrata da nessuna parte, e il menu si limita a nascondere
  le voci, il che toglie il link ma non chiude l'indirizzo. Con un solo account
  condiviso non contava; con utenti nominali significa che ognuno di loro può
  cambiare email e password di chiunque — i ruoli sono protetti dalla whitelist
  `super_admin_emails`, le credenziali no — e modificare o cancellare l'app. Il
  package fornisce la policy standard, gli shard la estendono in override,
  come già si fa per le Resource. Le regole si scrivono con i **permessi**, e i
  permessi nascono assegnati ai ruoli nella stessa migration, sul modello di
  `zz_2026_07_06_000001_add_access_nova_permission.php.stub`: senza
  l'assegnazione la policy risponde `false` a tutti e le due schede spariscono
  ovunque, `Administrator` compresi. La `UserPolicy` esistente non è montabile
  così com'è — si appoggia a cinque permessi (`view_user`, `view_self_user`,
  `create_user`, `edit_user`, `delete_user`) che su forestas non esistono, e il
  suo `emulate()` controlla `hasRole('Admin')`, ruolo che non esiste. La regola
  standard: fra gli utenti ciascuno vede e modifica solo sé stesso, salvo chi ha
  il permesso; per le app, `update` all'owner e a chi ha il permesso, `delete` a
  chi ha il permesso, mentre `viewAny` e `view` restano aperti perché il campo
  «App» delle tracce li usa. L'owner va salvato: su osm2cai2 ci sono tre app con
  tre owner diversi, e sono `Editor`, non `Administrator`. I permessi nascono
  assegnati all'`Administrator`; uno shard che oggi fa gestire utenti o app ad
  altri ruoli li aggiunge in override.

  - **Verifica:** [tests/Feature/UserAndAppPolicyTest.php](../../../tests/Feature/UserAndAppPolicyTest.php) › `test_senza_permesso_non_si_tocca_la_scheda_di_un_altro`
- <a id="r14"></a>**R14** — I permessi sono **uno per modello**:
  `manage-ec-tracks`, `manage-ec-pois`, `manage-layers`,
  `manage-feature-collections` e `view-taxonomies`. Un permesso si spezza quando
  esiste un ruolo che ne vuole solo metà, ed è il caso dell'`EcEditor`. Il
  permesso dice **cosa**, l'app dice **dove**: `User::canEditApp()` riceve il
  permesso come argomento, e le policy gli passano quello del proprio modello.
  - **Verifica:** [src/Services/RolesAndPermissionsService.php](../../../src/Services/RolesAndPermissionsService.php) › `MANAGE_EC_TRACKS`
- <a id="r15"></a>**R15** — Layer, feature collection e tassonomie hanno una
  policy registrata. Esistevano nel package ma non le registrava nessuno,
  quindi Nova le apriva a chiunque entrasse: un utente assegnato a un'app
  poteva crearne e cancellarne i layer. Ora le governa chi possiede l'app
  (`manage-layers`, `manage-feature-collections`, in AND con l'app propria) e,
  per le tassonomie, che valgono per tutto lo shard e non hanno un'app,
  `view-taxonomies` in lettura, con la scrittura ferma all'`Administrator`.
  - **Verifica:** forestas tests/Feature/Nova/AppStructureVisibilityTest.php › `il tecnico non vede e non tocca i layer, nemmeno della sua app`

## Rischi

- **Il meccanismo è provato su due forme, non su una.** L'`App` è un
  contenitore, l'`Ente` di forestas è un oggetto: sono i due casi di
  [R2](#r2), e nascono insieme. Una struttura generica provata su un caso solo
  è un'ipotesi; il rischio che resta è il terzo caso — un contenitore diverso
  dall'app, come il `Layer` — che nessuno ha ancora scritto.
- **Senza foreign key sull'ambito, le righe possono restare orfane.** È il
  prezzo noto del polimorfismo: se qualcuno cancella un ambito, le righe che lo
  nominano sopravvivono. Serve un hook di pulizia su ogni modello registrato
  come ambito: `AppObserver` oggi non ha un hook di cancellazione, ha `saving`
  (`src/Observers/AppObserver.php:24`) e `created` (riga 40).
- **Il tipo dell'ambito può essere scritto in due forme.** `Relation::morphMap()`
  nel package (`WmPackageServiceProvider.php:636-648`) **non** è
  `enforceMorphMap()`, e in `enteables` di forestas convivono già 1311 righe con
  l'alias e 35 con la classe reale, perché l'import scrive con `DB::table()` e
  il letterale `::class`. Su questa tabella il tipo deve venire sempre da
  `getMorphClass()`, e la lettura non deve mai confrontare un letterale.
- **`apps.user_id` fa due mestieri.** Il lavoro ne tocca solo l'etichetta, ma
  le query di composizione continuano a leggerla, in `App.php` e in altri
  quattro file. È il rischio
  che [R12](#r12) chiude: un errore qui non dà un errore di permessi, svuota i
  contenuti di un'app, e l'effetto si vede sulle API pubbliche e nel
  `config.json`, non in Nova.
- **Il log `action_events` non ha pulizia.** Cresce senza limite, e contiene
  `original` e `changes` di ogni salvataggio: chi lo legge lo dice [R9](#r9),
  ogni quanto si pota resta da decidere.
- **[R13](#r13) toglie, non aggiunge.** È l'unica parte del lavoro che
  sottrae un privilegio: oggi, su tutti e quattro gli shard, chiunque entri in
  Nova raggiunge le schede degli utenti e delle app. Chiuderle è giusto, ma va
  verificato shard per shard, perché camminiditalia, osm2cai e maphub non
  hanno chiesto niente e se ne accorgeranno.
- **Il permesso si controlla con `can()` o `checkPermissionTo()`**, mai con
  `hasPermissionTo()`, che solleva un'eccezione se il permesso non esiste e
  manda Nova in errore 500 — trappola già annotata in
  `src/Policies/RolePolicy.php:28` (oc:9071). La migration che crea un permesso
  deve inoltre svuotare la cache di spatie, altrimenti dopo il deploy il
  permesso può non essere visto finché la cache non scade.
- **Il salvataggio della scheda utente può cancellare un permesso diretto.** Il
  campo «Permissions» fa `syncPermissions()` dei soli valori che elenca
  (`src/Nova/AbstractUserResource.php:127-141`): un permesso assegnato a mano a
  una persona e non presente in quella lista sparisce al primo salvataggio da
  parte di un super admin. È un motivo in più per tenere i permessi sui ruoli.
- **Il log non vede le scritture fuori da Nova** — import, job, API, e le
  Action con `$withoutActionEvents = true`. In produzione gli shard non
  importano da soli, quindi il buco è piccolo, ma esiste e va detto nella
  scheda, altrimenti l'assenza di una riga viene letta come «nessuno l'ha
  toccato».

## Out of scope

- `owen-it/laravel-auditing` o un audit log proprio che veda anche le scritture
  fuori da Nova.
- Il `Layer` come ambito contenitore, cioè un utente che amministra più cammini
  su camminiditalia. La struttura lo regge, ma prima servono due decisioni di
  prodotto che nessuno ha preso: se basti uno dei layer di una traccia o
  servano tutti, e in quale layer nasca una traccia nuova. Su forestas una
  traccia che ha dei layer ne ha almeno due, e si arriva a nove.
- La potatura di `action_events`.
- La rimozione degli override locali di camminiditalia e osm2cai.

## Moduli toccati

Previsti, in `wm-package`:

- migrazione nuova per la tabella delle associazioni (nessuna migrazione dati:
  la tabella nasce vuota);
- il registro dei tipi di ambito e il contratto che un ambito deve soddisfare;
- `src/Models/User.php` — la relazione e i metodi che affiancano
  `ownedAppIds()`/`ownsApp()`;
- `src/Models/App.php` — la relazione inversa e l'hook di pulizia;
- `src/Policies/` — `EcTrackPolicy`, `EcPoiPolicy`, `LayerPolicy`, più i metodi
  di associazione su `AppPolicy`;
- `src/Nova/AbstractEcResource.php`, `Nova/Layer.php`,
  `Nova/Filters/AppFilter.php`, `Nova/Filters/FormSchemaFilter.php`;
- `src/Nova/AbstractUserResource.php` — il campo per assegnare gli ambiti e la
  lista dei permessi assegnabili;
- i punti di composizione dei contenuti toccati da [R12](#r12):
  `src/Services/Models/App/AppConfigService.php`,
  `src/Services/Models/App/AppClassificationService.php`,
  `src/Http/Controllers/Api/AppController.php`,
  `src/Http/Controllers/Api/AppElbrusTaxonomyController.php`;
- `src/TrailRegistry/Policies/TrailRegistryPolicy.php` e la migrazione del
  permesso di [R11](#r11);
- la migrazione che crea il permesso di [R8](#r8) e lo lega all'`Administrator`,
  più la voce in `seedDatabase()` per gli shard che nascono da import GeoHub;
- `src/Policies/AppPolicy.php` e `src/Policies/UserPolicy.php` di [R13](#r13),
  con la migrazione dei loro permessi;
- i modelli che ricevono il trait `Actionable`, la sottoclasse di
  `ActionResource` che restringe la visibilità del log, e la voce
  `nova.actions.resource` di `config/nova.php` che la indica — quest'ultima è
  un file dello shard, non del package.
