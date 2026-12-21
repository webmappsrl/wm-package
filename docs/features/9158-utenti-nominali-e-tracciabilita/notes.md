> Ticket: oc:9158

# Note di lavorazione — wm-package

## Impronta dell'overview approvata

Approvata il 2026-12-17, 13 requisiti ([R1](overview.md#r1)–[R13](overview.md#r13)).
Finché il dev non fa il primo commit, la versione approvata non ha ancora un commit a cui
ancorarsi: da lì in poi il confronto si fa con
`git log --diff-filter=A --format=%H -1 -- docs/features/9158-utenti-nominali-e-tracciabilita/overview.md`.

## Modifiche ai requisiti

### 2026-12-21 — la verifica del requisito primo punta al test che la dimostra

- **Requisito:** [R1](overview.md#r1)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Un utente può essere associato a uno o più ambiti, con un ruolo per ciascuno. L'associazione
  > vive in una tabella del package, e l'ambito è **polimorfico**: qualunque modello con una
  > tabella può essere registrato come ambito, anche se vive in uno shard e il package non lo
  > conosce. È il motivo per cui non c'è una foreign key sull'ambito: una chiave esterna
  > vincolerebbe la tabella ai soli modelli noti al momento della migration, cioè a quelli del
  > package. In questo rilascio il ruolo sul legame ha un solo valore, quello dell'editor: è una
  > stringa propria della tabella, non un ruolo di `spatie/laravel-permission`, e non si somma
  > né si confronta con quelli.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-21 — la verifica del requisito secondo punta al test che la dimostra

- **Requisito:** [R2](overview.md#r2)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Essere associati a un ambito dà due cose diverse a seconda di che cosa sia l'ambito, e il
  > package le offre entrambe: **l'ambito come oggetto** — si modifica il record stesso, e la
  > regola non dipende da quale modello sia: vale per qualunque ambito registrato, senza codice
  > specifico; **l'ambito come contenitore** — si modificano i contenuti, che sono altri record,
  > e lì la strada dall'ambito al contenuto è propria di ogni tipo (per l'`App` è la colonna
  > `app_id`, per un `Layer` sarebbe la tabella `layerables`). Per ogni contenitore si scrive
  > una classe con due metodi: se un utente può toccare un record, e come si filtra la lista.
  > Una volta per contenitore, non per utente né per ruolo. Si verifica così: il package espone
  > un unico punto che risponde «questo utente è associato a questo record?» per qualunque
  > modello registrato, e un test lo prova con un modello che il package non conosce.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-19 — i contenuti chiedono il permesso del proprio modello, e i layer non sono contenuto

- **Requisito:** [R3](overview.md#r3)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Per l'`App` come contenitore, l'associazione aggiunge l'accesso ai contenuti editoriali —
  > tracce e POI — a chi non ne è owner: **vederli e modificarli**, se ha anche il permesso di
  > quel modello (`manage-ec-tracks`, `manage-ec-pois`). I **layer** non sono contenuto ma
  > struttura dell'app, e restano a chi la possiede. `create` non entra nel nuovo criterio e
  > resta come oggi: la policy di creazione non riceve il record, quindi non sa di quale app si
  > tratti — `EcTrackPolicy::create()` è `! hasRole('Guest')`
  > (`src/Policies/EcTrackPolicy.php:42-45`), e `LayerPolicy::create()` nega a chi è `Editor`
  > (`LayerPolicy.php:41-48`). Che il contenuto creato finisca nell'app giusta è compito di
  > [R12](overview.md#r12), non dell'associazione. `delete` resta all'owner, perché `ownsApp()` oggi regge
  > anche quella ability (`EcTrackPolicy.php:66`) e in produzione i dati sono permanenti. Non
  > toglie niente a nessuno: le policy mettono in OR il controllo di oggi (`ownsApp()`) e quello
  > nuovo, e i permessi nascono assegnati ai ruoli che già lavoravano sugli EC, così chi passa
  > adesso continua a passare. **Gli UGC restano fuori**: il `Validator` continua a vederli e a
  > moderarli su tutte le app, come oggi (`bypassRoles()` di `UgcTrackPolicy`, `UgcPoiPolicy`,
  > `MediaPolicy`, e l'esclusione in `AbstractUgcResource`). La moderazione delle segnalazioni
  > degli utenti è trasversale per natura, e su camminiditalia il `Validator` è il ruolo
  > operativo: cambiarlo sarebbe una ripercussione su uno shard che non l'ha chiesto.

L'associazione da sola non basta più: serve anche il permesso del modello — `manage-ec-tracks`
per le tracce, `manage-ec-pois` per i POI — perché il ruolo dica qualcosa di quello che la persona
sa fare. Parole del dev: *«insieme abbiamo deciso che il ruolo ecEditor può operare sugli ec»*.
I layer sono usciti dall'elenco dei contenuti con la richiesta *«al momento togliere layer e
featurecollection dalla visibilità di un ecEditor»*: sono struttura dell'app, e li governa chi la
possiede ([R15](overview.md#r15)).

### 2026-12-21 — la verifica del requisito quarto punta al test che la dimostra

- **Requisito:** [R4](overview.md#r4)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Nelle liste di Nova un utente vede i contenuti delle app di cui è owner **e** di quelle di
  > cui è editor, tutti insieme anche quando sono più di una, senza selezionare un contesto.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-21 — la verifica del requisito quinto punta al test che la dimostra

- **Requisito:** [R5](overview.md#r5)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Sui **contenuti editoriali** ([R3](overview.md#r3), [R4](overview.md#r4)) nessuno shard cambia comportamento al
  > rilascio: a tabella delle associazioni vuota i test di policy e di `indexQuery` esistenti
  > passano senza modifiche, e nessuna migrazione di **dati** è necessaria. Fanno eccezione,
  > dichiarata: [R11](overview.md#r11) e [R13](overview.md#r13), che non valgono finché la loro migrazione dei
  > permessi non è stata eseguita sullo shard, e [R13](overview.md#r13), che è l'unica parte del lavoro che
  > **toglie** un accesso oggi aperto a tutti.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-21 — l'etichetta «Owner» non è stata cambiata

- **Requisito:** [R6](overview.md#r6)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > `apps.user_id` cambia nome in Nova, non nel codice: l'etichetta del campo passa da «Author»
  > a «Owner», mentre la colonna e la relazione `author()` non si rinominano. Resta l'**owner**
  > dell'app, uno solo, con il diritto di modificarla. `ownsApp()` resta come è scritto oggi e
  > continua a comporre i contenuti dell'app. Gli **editor** dell'app sono una cosa nuova e
  > possono essere molti: stanno nella tabella delle associazioni, e non sostituiscono l'owner.
  > L'owner **non** si duplica nella tabella: sono due cose distinte, «uno» e «molti», e la
  > tabella non sa esprimere «uno solo per ambito».

### 2026-12-21 — l'etichetta «Owner» resta da cambiare

- **Requisito:** [R6](overview.md#r6)
- **Effetto:** non fatto
- **Decide:** dev

Il resto di [R6](overview.md#r6) vale — l'owner resta uno solo, gli editor stanno nella tabella —
ma il campo in Nova si chiama ancora «Author». Nessuno l'ha chiesta durante il lavoro e la
rinomina si vede su tutti e quattro gli shard: si fa quando serve a qualcuno.

### 2026-12-21 — la verifica del requisito settimo punta al test che la dimostra

- **Requisito:** [R7](overview.md#r7)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Associare o togliere un utente da un ambito è a sua volta autorizzato. Ogni ambito
  > registrato dichiara i metodi di policy che Nova interroga per le associazioni: senza di essi
  > Nova autorizza chiunque (`Authorizable.php:277-279`, `299-301`), e un qualunque utente di
  > Nova potrebbe aggiungersi come editor di qualunque app. Quei metodi controllano un
  > **permesso**, non un ruolo, e il permesso è uno solo per tutti gli ambiti: chi può assegnare
  > un ambito può assegnarsi qualunque ambito, quindi è già un potere amministrativo e dividerlo
  > per tipo non aggiunge niente. I metodi esistono su **entrambi i lati** da cui Nova espone
  > l'associazione — la scheda dell'ambito e quella dell'utente — e comprendono `detach`: Nova
  > interroga la policy della Resource da cui si parte, quindi coprirne uno solo lascia aperto
  > l'altro — Nova autorizza quando il metodo manca: `Authorizable.php:277-279` e `299-301` per
  > attach, `322-324` per detach. Si verifica con un test che da ciascun lato un utente senza
  > permesso riceva un diniego su attach e su detach.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-21 — la verifica del requisito ottavo punta al test che la dimostra

- **Requisito:** [R8](overview.md#r8)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Il permesso di [R7](overview.md#r7) nasce assegnato all'`Administrator` nello stesso rilascio, su tutti
  > gli shard, e compare fra quelli che si possono assegnare da Nova. Senza l'assegnazione
  > nessuno potrebbe più associare editor, perché `AppPolicy` non ha un bypass per
  > l'`Administrator`; senza l'estensione della lista del campo «Permissions» il permesso
  > esisterebbe ma non sarebbe assegnabile dall'interfaccia.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-19 — il log si apre con un permesso, e lo ha anche l'Editor

- **Requisito:** [R9](overview.md#r9)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Nella detail view delle Resource si vede chi ha modificato il record e cosa è cambiato,
  > comprese le modifiche registrate prima di questo lavoro. Il log lo apre il permesso
  > `view-action-log`, che nasce assegnato ad `Administrator` ed `Editor` su ogni shard: non lo
  > vede chi lavora sui contenuti senza possederli. Senza di esso, al rilascio il log
  > comparirebbe a chiunque entri in Nova su tutti e quattro gli shard, perché la Resource del
  > log di Nova autorizza `viewAny` a tutti.

Il requisito approvato lo riservava agli `Administrator` chiamandolo «il default del package»:
quel default non esisteva, la Resource del log elencava dei ruoli scritti a mano. Il dev:
*«l'admin e l'editor in qualsiasi shard devono vedere i log di tracciabilità»* e *«in più il
permesso vive nel package come i ruoli»*.

### 2026-12-21 — la verifica del requisito decimo punta al test che la dimostra

- **Requisito:** [R10](overview.md#r10)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > I ruoli globali di `spatie/laravel-permission` restano come sono. La funzione `teams` non
  > viene accesa e le sue tabelle non vengono modificate.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-21 — la verifica del requisito undicesimo punta al test che la dimostra

- **Requisito:** [R11](overview.md#r11)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > L'accesso al Catasto Sentieri è governato da un **permesso**, non dal ruolo:
  > `TrailRegistryPolicy::allows()` smette di chiamare `hasAnyRole(['Administrator',
  > 'Editor'])`. Il permesso è assegnato ad `Administrator` ed `Editor` nello stesso rilascio,
  > così chi vede il Catasto oggi continua a vederlo. Chi non deve vederlo riceve un ruolo che
  > non porta il permesso: spatie somma i permessi e non conosce il diniego individuale, quindi
  > un permesso dato al ruolo non si toglie al singolo utente.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-21 — la verifica del requisito dodicesimo punta al test che la dimostra

- **Requisito:** [R12](overview.md#r12)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Una traccia, un POI o un layer creati da un **editor** dell'app compaiono nei contenuti
  > dell'app esattamente come quelli creati dall'owner: `config.json`, API pubbliche
  > `taxonomy/{name}/{term}`, geojson, classificazioni. Oggi non sarebbe così: il campo «User»
  > di Nova ha come default `auth()->id()` (`src/Nova/AbstractGeometryResource.php:66-68`) e
  > `EcTrack`/`EcPoi` non hanno un observer di autore, mentre i contenuti dell'app si compongono
  > con `where('user_id', $app->user_id)` (`src/Models/App.php:329`, `347`, `544-569`,
  > `AppConfigService.php:421`, `AppController.php:489` e `523`,
  > `AppElbrusTaxonomyController.php:105`, `AppClassificationService.php:120`). Un contenuto
  > creato da un editor sparirebbe dall'app senza alcun errore, restando visibile in Nova. Come
  > si ottiene — il contenuto nasce con l'`user_id` dell'owner, oppure le query passano ad
  > `app_id` — si decide nel piano.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-21 — la verifica del requisito tredicesimo punta al test che la dimostra

- **Requisito:** [R13](overview.md#r13)
- **Effetto:** modificato
- **Decide:** dev
- **Testo nuovo:**
  > Le Resource `User` e `App` di Nova smettono di essere raggiungibili da chi non deve. Oggi
  > non hanno una policy che le protegga: `AppPolicy` autorizza `viewAny`, `view`, `update` e
  > `delete` a chiunque (`src/Policies/AppPolicy.php:26-45`), `src/Policies/UserPolicy.php`
  > esiste ma non è registrata da nessuna parte, e il menu si limita a nascondere le voci, il
  > che toglie il link ma non chiude l'indirizzo. Con un solo account condiviso non contava; con
  > utenti nominali significa che ognuno di loro può cambiare email e password di chiunque — i
  > ruoli sono protetti dalla whitelist `super_admin_emails`, le credenziali no — e modificare o
  > cancellare l'app. Il package fornisce la policy standard, gli shard la estendono in
  > override, come già si fa per le Resource. Le regole si scrivono con i **permessi**, e i
  > permessi nascono assegnati ai ruoli nella stessa migration, sul modello di
  > `zz_2026_07_06_000001_add_access_nova_permission.php.stub`: senza l'assegnazione la policy
  > risponde `false` a tutti e le due schede spariscono ovunque, `Administrator` compresi. La
  > `UserPolicy` esistente non è montabile così com'è — si appoggia a cinque permessi
  > (`view_user`, `view_self_user`, `create_user`, `edit_user`, `delete_user`) che su forestas
  > non esistono, e il suo `emulate()` controlla `hasRole('Admin')`, ruolo che non esiste. La
  > regola standard: fra gli utenti ciascuno vede e modifica solo sé stesso, salvo chi ha il
  > permesso; per le app, `update` all'owner e a chi ha il permesso, `delete` a chi ha il
  > permesso, mentre `viewAny` e `view` restano aperti perché il campo «App» delle tracce li
  > usa. L'owner va salvato: su osm2cai2 ci sono tre app con tre owner diversi, e sono `Editor`,
  > non `Administrator`. I permessi nascono assegnati all'`Administrator`; uno shard che oggi fa
  > gestire utenti o app ad altri ruoli li aggiunge in override.

Il requisito non cambia: alla chiusura la riga `Verifica` passa dalla descrizione a mano al
test, o al simbolo del codice, che lo dimostra.

### 2026-12-21 — i permessi diventano uno per modello

- **Requisito:** [R14](overview.md#r14)
- **Effetto:** aggiunto
- **Decide:** dev
- **Testo nuovo:**
  > I permessi sono **uno per modello**: `manage-ec-tracks`, `manage-ec-pois`, `manage-layers`,
  > `manage-feature-collections` e `view-taxonomies`. Un permesso si spezza quando esiste un
  > ruolo che ne vuole solo metà, ed è il caso dell'`EcEditor`. Il permesso dice **cosa**, l'app
  > dice **dove**: `User::canEditApp()` riceve il permesso come argomento, e le policy gli
  > passano quello del proprio modello.

Nasce dalla richiesta sulla visibilità dei layer e dalla regola che il dev ne ha ricavato: *«se
il ruolo è un contenitore di permessi i permessi devono essere capillari se no non concludiamo
nulla»*. Un consulente esterno ha confermato la linea sulla documentazione di spatie, e il
criterio per fermarsi: si spezza un permesso quando esiste un ruolo che ne vuole solo metà.

### 2026-12-21 — layer, feature collection e tassonomie hanno una policy

- **Requisito:** [R15](overview.md#r15)
- **Effetto:** aggiunto
- **Decide:** dev
- **Testo nuovo:**
  > Layer, feature collection e tassonomie hanno una policy registrata. Esistevano nel package
  > ma non le registrava nessuno, quindi Nova le apriva a chiunque entrasse: un utente assegnato
  > a un'app poteva crearne e cancellarne i layer. Ora le governa chi possiede l'app
  > (`manage-layers`, `manage-feature-collections`, in AND con l'app propria) e, per le
  > tassonomie, che valgono per tutto lo shard e non hanno un'app, `view-taxonomies` in lettura,
  > con la scrittura ferma all'`Administrator`.

Scoperto applicando la richiesta: per quei modelli nessuna policy era registrata, benché nel
package esistessero, quindi Nova li apriva a chiunque entrasse. È anche un bug chiuso, non solo
un requisito nuovo.

## Divergenze dal piano

- **Passo 2** — il piano prevedeva «una classe per contenitore, con due soli metodi». Non l'ho
  scritta: per l'`App` il contenitore si esprime già con due metodi su `User`
  (`canEditApp()` per il singolo record, `editableAppIds()` per le liste), e una classe in mezzo
  sarebbe stata un'indirezione senza niente dentro. La garanzia che il piano voleva — un punto
  unico, nessuna espressione ripetuta — resta: policy e `indexQuery()` chiamano quei due metodi e
  non fanno query sulla tabella. Se un giorno un ambito non-App avrà regole sue, la classe si
  introduce allora, con un caso vero da cui prendere la forma.

## Bug trovati

- **Il registro degli ambiti spegneva due observer dell'`App`** ([R1](overview.md#r1)).
  `AssignableRegistry::register()` ricavava il tipo con `(new $model)->getMorphClass()`, e la
  registrazione avviene nel `register()` del service provider: istanziare lì l'`App` la fa bootare
  prima che l'applicazione sia pronta, il suo `boot()` aggancia `AppObserver` a un dispatcher che
  viene poi sostituito, e da quel momento l'observer non riceve più niente. In concreto, salvare
  un'App non rigenerava più né il geojson dei POI né gli output delle località. Due test del
  package lo hanno preso (`AppObserverPoiSearchablesTest`,
  `TaxonomyWhereDisplayOptionTest`); a mano non si sarebbe visto, perché il salvataggio riesce e
  il dato smette di aggiornarsi in silenzio. Il tipo si ricava ora dalla `morphMap` senza
  istanziare nulla, e il valore in tabella non cambia (`App\Models\App`).

  Le due facce della stessa trappola — questa e la pulizia qui sotto — dicono la stessa cosa: nel
  boot di un service provider non si istanziano modelli, e non ci si appoggia a listener
  registrati nel boot di un modello.

- **La pulizia delle assegnazioni non avveniva mai** ([R1](overview.md#r1)). Il trait
  `AssignableModel` registrava l'hook in `bootAssignableModel()`, e il trait risultava montato, il
  metodo presente, il boot eseguito: ma al `delete` dell'ambito la riga in `assignables` restava.
  Un listener `deleted` registrato *dentro un test* scattava, quello registrato al boot del modello
  no — i listener legati al boot si perdono quando l'applicazione ricrea il dispatcher degli
  eventi. Trovato dal test, non dalle prove a mano: in Nova l'ambito non si cancella quasi mai, e
  le righe sarebbero rimaste orfane in silenzio. La pulizia è ora un listener
  `Event::listen('eloquent.deleted: *', …)` del `WmPackageServiceProvider`, registrato a ogni
  avvio, che si regola su `AssignableRegistry`; nel trait resta la sola relazione.

- **Il filtro delle liste esisteva in due copie**, con lo stesso corpo: `AbstractEcResource` e
  `Nova\Layer`. Avevo cambiato solo la prima, e in Nova i Layer sparivano dalla lista di un
  utente che però poteva aprirli — l'ha visto il dev provando. Le due copie sono ora un trait
  solo, `Nova\Concerns\ScopedToEditableApps`. `AbstractUgcResource` ha la stessa forma e resta
  volutamente su `ownedAppIds()`: gli UGC sono fuori da questo lavoro.

- Lo stub `zz_2026_07_06_000001_add_access_nova_permission.php.stub` **non chiama**
  `forgetCachedPermissions()` dopo aver scritto in `role_has_permissions`: spatie tiene i permessi
  in cache, quindi dopo quella migrazione il permesso nuovo può non vedersi fino allo svuotamento
  successivo. Vale per le migrazioni di permesso previste dai passi 5, 6 e 7, che infatti lo
  chiamano. Lo stub esistente non l'ho toccato: è fuori dallo scope e si applica una volta sola
  su un database nuovo.

## Decisioni

- **Sistemato in corsa un test rosso che non c'entra con questo lavoro** (manutenzione dentro la
  PR, senza una PR a sé). `PackageResourceSaveTest > it salva il tipo percorso anche sulla scheda
  di un POI` falliva dal 23/11/2026: salvare un POI accoda due job che con `QUEUE_CONNECTION=sync`
  girano dentro la richiesta e chiamano osmfeatures e il DEM, e da quando `Tests\TestCase` di
  forestas chiama `Http::preventStrayRequests()` (oc:9001) quelle chiamate falliscono. Prima di
  quella data il test passava perché le faceva davvero, su internet. Aggiunto un `Http::fake()`
  nel `beforeEach` del file. Nessuna CI lo eseguiva, ed è per questo che è rimasto rosso un mese.

- **La tabella ha i timestamps**, a differenza degli altri pivot del package
  (`taxonomy_termables` dichiara `public $timestamps = false`). Un'assegnazione è un diritto dato
  a una persona: da quando vale fa parte della tracciabilità che il ticket chiede.
- **Il ruolo resta fuori dalla chiave di unicità**, al contrario di `enteables`: lì un ente può
  essere insieme gestore e manutentore dello stesso sentiero, perché sono fatti distinti; qui il
  ruolo è un livello di potere, e due righe per la stessa coppia aprirebbero la domanda su quale
  vince.
- **`delete` non passa all'assegnazione**: resta su `ownsApp()` in tutte e tre le policy. Editare
  e cancellare non sono la stessa cosa, e in produzione i dati sono permanenti.

- **Il passo 4 del piano è stato scritto e poi tolto.** Il piano lo dava per necessario: un
  contenuto creato da un assegnato doveva nascere con l'`user_id` dell'owner, o sarebbe sparito
  dai contenuti dell'app. **La premessa era sbagliata, ed era mia.** Le query
  `EcTrack::where('user_id', $this->user_id)` stanno in tre metodi di `App.php`:
  `getGeojson()` e `getMostViewedPoiGeojson()`, che nel package non ha chiamanti nessuno dei due,
  e `listTracksByTerm()`, usato solo da `AppElbrusTaxonomyController` (le rotte legacy della
  vecchia app Elbrus, fuori interesse). I contenuti veri l'app li prende per `app_id`: provato su
  forestas, una traccia con `user_id` del tecnico attaccata a un layer viene restituita dall'API
  del layer (52 tracce prima, 53 dopo). Tolti il trait `InheritsAppOwnerOnCreate` e il campo
  «User» in sola lettura che lo accompagnava.
- **Resta scoperto un punto solo, fuori da `App.php`**: `AppConfigService:421`
  (`collect_taxonomies_from_tracks`) raccoglie le tassonomie **dalle tracce dell'owner** per
  popolare i filtri del `config.json`. Una tassonomia che esiste solo su tracce create da un
  tecnico non comparirebbe fra i filtri dell'app. Da decidere.

- **Due punti passati da `user_id` ad `app_id`**, decisi col dev il 17/12:
  `AppConfigService:421` (`collect_taxonomies_from_tracks`, i filtri per tassonomia del
  `config.json`) e `AppClassificationService` (`getRankedUsersNearPoisQuery`, i POI dell'app nella
  classifica). Le sette query di `App.php` **non** sono state toccate: due metodi senza chiamanti
  e uno delle rotte Elbrus legacy, che non interessano.
  Non toccato nemmeno `LayerService:558`, che scrive `user_id` su un layer creato dal sistema:
  è un'attribuzione, non un criterio di appartenenza.
  Confronto fra i due criteri, fatto sui database locali: forestas e maphub identici,
  osm2cai2 +4 POI (3 senza autore, 1 di `roberto.salza@gmail.com`), camminiditalia +655 tracce
  e +679 POI — là i cammini sono curati dai singoli gestori con il proprio account, e il criterio
  per autore li lasciava fuori. In nessuno dei quattro si perde qualcosa.

- **Il permesso si chiama `manage-assignments`**, in kebab come `access-nova`, che è il più
  recente; i permessi più vecchi del seed hanno invece il nome con gli spazi
  («manage roles and permissions»). Nasce assegnato al solo `Administrator`.
- **Il campo «Permissions» di Nova non va esteso**: `PermissionBooleanGroup` elenca da sé tutti
  i permessi in tabella, quindi quello nuovo compare senza registrarlo altrove — il piano
  prevedeva un passaggio che non serve.

- **La UserPolicy è stata riscritta, non solo registrata.** Quella esistente chiedeva cinque
  permessi che in questi shard non esistono (`view_user`, `view_self_user`, `create_user`,
  `edit_user`, `delete_user`) e il suo `emulate()` cercava un ruolo `Admin`, che non c'è: si
  chiama `Administrator`, quindi quel metodo rispondeva sempre `false`. Ora la regola è una:
  ciascuno vede e modifica sé stesso, per gli altri serve il permesso. `view_self_user` non
  esiste più come idea — «sé stesso» non ha bisogno di un permesso — e i quattro rimasti nascono
  con la loro migrazione, assegnati all'`Administrator`.
- **`AppPolicy` rispondeva `true` a chiunque** su `view`, `update`, `delete`, `restore` e
  `forceDelete`. Ora `update` è dell'owner o di chi ha `manage-assignments`; le tre di
  cancellazione sono `false` e restano agli amministratori via `before()`; `viewAny` e `view`
  restano aperti, perché il campo «App» delle tracce li usa.

- **Il log esisteva già, mancava solo mostrarlo.** Nova scrive in `action_events` a ogni
  creazione e salvataggio da form, senza bisogno di niente: su forestas c'erano 113 righe,
  fra cui 22 modifiche a tracce e 18 a POI, con autore e data. Il trait `Actionable` serve alla
  relazione, non alla scrittura — `ResolvesFields:262` mostra il riquadro nella detail view solo
  se il modello ce l'ha. Montato su `EcTrack` ed `EcPoi`, deciso col dev: Layer e App li tocca
  quasi solo un amministratore.
- **Il log è ristretto agli `Administrator`** con `Wm\WmPackage\Nova\ActionResource`, indicata
  in `config/nova.php` (`actions.resource`). Senza, il log nasce visibile a chiunque entri in
  Nova: la Resource di Nova non restringe nulla. I ruoli ammessi stanno in un metodo
  ridefinibile, così uno shard può allargarli senza toccare il package.

- **Aggiunto «Cosa è cambiato» alla Resource del log**, chiesto dal dev e non previsto
  dall'overview. Nova mostra già «Original» e «Changes» intere, ma su una traccia il campo che
  cambia è quasi sempre `properties`, un JSON unico: le due tabelle diventano un muro in cui la
  differenza non si trova. Il campo nuovo apre il JSON e mostra le sole chiavi diverse, come
  `prima → dopo`. Tre cose imparate provandolo sui dati veri, tutte nei commenti del codice:
  il confronto va fatto sulla forma mostrata e non sul valore PHP (lo stesso numero arriva dalle
  due colonne come intero e come stringa, e `160 → 160` risultava una modifica); i due lati vanno
  percorsi insieme e non appiattiti separatamente (dove un valore passa da lista a stringa, le
  chiavi divergono e la stessa modifica compare due volte); e due lati entrambi vuoti non fanno
  una riga, perché un salvataggio riscrive `properties` per intero e aggiunge le chiavi che il
  form conosce (`{"de":null}`, `[]`).

## Follow-up

- Il registro degli ambiti rifiuta le scritture che passano dal pivot, ma non quelle fatte con
  `DB::table('assignables')->insert()`. È la stessa porta da cui sono entrate le righe con il
  tipo sbagliato in `enteables`: se un giorno un import dovesse scrivere qui, deve passare dalle
  relazioni.
- **`AppConfigService:731`**: `$app_user_id = $this->app->user_id;` è assegnata e mai usata.
  Codice morto, lasciato dov'è: non è di questo ticket.
- **`AppClassificationService`**: la stessa query filtra `ugc_media.app_id = $app->app_id`, ma
  `App` non ha una colonna `app_id` — quel confronto gira su un valore vuoto. È un difetto di
  un'altra feature (la classifica degli utenti vicino ai POI), non di questa: segnalato, non
  corretto qui.
- **Un `Administrator` può cancellare sé stesso**: `UserPolicy::delete()` lo esclude, ma il
  `before()` di `AuthorizesViaBypassRoles` passa prima del metodo. Vale per ogni policy del
  package e non è una regressione di questo lavoro: segnalato, non corretto qui.
- **Il log non ha pulizia**: `action_events` cresce senza limite, e nessuno la pota. Non è un
  problema oggi (113 righe), ma su uno shard con anni di lavoro lo diventa.
