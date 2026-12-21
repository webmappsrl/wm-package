# Autorizzazione, ruoli e policy

Chi può fare cosa nel package, e dove il consumer deve completare il quadro.

## Stato attuale

### Un ruolo vale su un'app, non ovunque (oc:9209)

Dalla versione di oc:9209 un ruolo si assegna **per un'app**. La riga che lega persona e ruolo
vive sempre in `model_has_roles`, dove la funzione `teams` di `spatie/laravel-permission` aggiunge
la colonna `app_id`: non c'è una seconda tabella, e nessuna fonte che `can()` non veda. Lo shard
accende la funzione nel proprio `config/permission.php` (`'teams' => true`,
`column_names.team_foreign_key` = `app_id`); se config e schema non concordano il package lo dice
all'avvio con un messaggio che nomina il rimedio, e non blocca i comandi con cui lo si applica.

**Non tutti i ruoli restringono.** Un ruolo restringe se porta almeno un permesso `manage-*` e non
è fra quelli che `AuthorizesViaBypassRoles` esenta dalle policy: `Administrator` ha tutti i
permessi sui contenuti, ma le policy gli danno ogni cosa su ogni app senza guardare l'app, quindi
legarlo a una scriverebbe un limite che nessun codice applica. I ruoli che non restringono si
registrano su `App::ANY`, la costante `0`, che vale «qualsiasi app». Non è «nessun contesto»:
quello è `getPermissionsTeamId()` nullo, un'altra cosa.

**Dove l'app non si dice, si deduce — o ci si ferma.** `assignRole('EcEditor')` su uno shard con
una sola app la trova da sé: è il caso di forestas e camminiditalia, dove chiedere quale sarebbe un
passo in più verso l'unica risposta possibile. Dove le app sono più di una l'app si passa come
ultimo argomento (`assignRole('EcEditor', $appId)`); senza, la scrittura si ferma invece di
sceglierne una. Dove le app sono **zero** il ruolo si registra su `App::ANY`: quello stato
appartiene all'installazione, non all'autorizzazione, e il seeder di uno shard nuovo crea l'utente
con il suo ruolo prima dell'app.

**Le letture senza contesto rispondono «su almeno un'app».** Fuori da una richiesta HTTP non c'è
nessuna app corrente, e `hasRole()` o `can()` guarderebbero un contesto nullo: `User::roles()` e
`User::permissions()` sono sovrascritti per non filtrare quando il contesto non c'è, così un
comando artisan vede i ruoli della persona invece di non vederne nessuno. Per sapere se qualcuno
può toccare **quel** record c'è `canEditApp($appId, $permission)`, e per filtrare una lista
`editableAppIds($permission)`, che restituisce le app in cui la persona ha **quel permesso**, più
quelle di cui è owner. Il permesso conta: filtrare sulle app in cui si ha «un ruolo qualsiasi»
aprirebbe le liste anche a chi quel permesso non ce l'ha.

**Le scritture passano dai metodi del modello**, mai dalla relazione: `roles()->sync()` scriverebbe
sulla colonna obbligatoria senza passare dal punto in cui l'app si decide. Valgono per i ruoli
(`assignRole`, `removeRole`, `syncRoles`) e, con la stessa regola, per i permessi dati
direttamente (`givePermissionTo`, `revokePermissionTo`). Chi toglie, toglie su tutte le app: una
riga rimasta su un'altra app darebbe un potere che non si vede da nessuna parte.

Prima di oc:9209 l'ambito stava in una tabella `assignables` separata (oc:9158), con una colonna
`role` che non era un riferimento a niente: la migration la elimina.

### Le policy che il package registra

`WmPackageServiceProvider` registra `App::class → AppPolicy` e, da oc:8700, le policy del Catasto
Sentieri: `TrailApplicationPolicy`, `TrailRegistryCodePolicy` e `TrailRegistryAnomalyPolicy`, su
una base comune `TrailRegistryPolicy` (dettagli in [TrailRegistry.md](../resources/TrailRegistry.md),
«Chi vede il Catasto»). Non registra policy di default per `Layer`, `EcTrack`, `EcPoi`, `UgcPoi`,
`UgcTrack`, e l'auto-registrazione (`Gate::guessPolicyNamesUsing()`) è stata scartata
deliberatamente: sovrascriverebbe tutte le policy applicative del consumer.

**Conseguenza**: un consumer che monta la Nova Resource `EcTrack` senza fare
`Gate::policy(EcTrack::class, EcTrackPolicy::class)` nel proprio `AppServiceProvider` lascia Nova
autorizzare chiunque. `EcTrackPolicy` esiste nel package ma va collegata a mano. In camminiditalia
è registrata dal commit consumer `4fe834e`; gli altri consumer restano da verificare (oc:8181).

### Asimmetria voluta fra le policy

`LayerPolicy` (consumer) blocca **tutti** i Validator su `update()`/`delete()`, anche sui propri
Layer: un Layer è configurazione di alto livello (home, whitelabel, API), riservata
all'Administrator. `EcTrackPolicy` (package) ed `EcPoiPolicy` (consumer) sono invece
ownership-based, perché EcTrack ed EcPoi sono il contenuto quotidiano.

Non è un'incoerenza da correggere: è scritto qui perché un ticket futuro sull'autorizzazione di
questi tre modelli non lo "aggiusti" per errore (oc:8181).

### Catasto Sentieri: solo Administrator ed Editor (oc:8700)

Il Catasto in Nova lo vedono e lo usano solo Administrator ed Editor. La regola sta in un punto
solo, `TrailRegistryPolicy::allows()`, che le Policy, le Action di `TrailApplication` e le Resource
del Catasto degli shard richiamano.

Serve una policy, non bastano gli `authorizedTo*()` di una Resource: senza policy
`authorizable()` è falso e Nova non controlla detail, modifica e download aperti per URL. Le Action
con `canRun()` saltano comunque Resource e policy, per questo la regola è ripetuta lì. Gli
endpoint `/nova-api/{resource}/search`, `/count` e `/filters` non applicano nessuna
autorizzazione: restano aperti per scelta
([note di oc:8700](../features/8700-resource-nova-filtrabile-per-le-righe-del-registro-catastale/notes.md)).

### Super-admin per email

`RolesAndPermissionsService` ospita `allows()`, `allowsUser()`, `allowsEmail()`, che leggono solo
`config('wm-package.super_admin_emails')`. Sono statici, senza stato interno, per coerenza col
pattern preesistente. Sono il punto unico di autorizzazione del package (oc:8006).

Convivono due soglie di privilegio per capacità comparabili — il ruolo Spatie per
`canImpersonate()`, l'allowlist email per `allowsUser()` — segnalato in review e non riconciliato
(oc:8231).

### Ruoli in Nova

- `RoleBooleanGroup` e `PermissionBooleanGroup` in `AbstractUserResource` usano `allowsUser()`
  come guard, con `fillUsing()` server-side: il guard non è solo visivo.
- Anti-self-demotion: `fillUsing` di `RoleBooleanGroup` reimpone il ruolo Administrator
  all'utente che sta modificando se stesso.
- `PermissionBooleanGroup` usa `dependsOn('roles')` per mostrare solo i permessi rilevanti.
- Il package **non** gestisce `hideFromIndex()`: ogni progetto lo fa con un override di
  `fields()` in `User.php` (oc:8072).

### Impersonation

- `canImpersonate()` compone `hasRole('Administrator') && Gate::check('viewNova')`, hardcoded:
  nessuna config per consumer.
- `canBeImpersonated()` è `$this->can('access-nova')`. Un Administrator può impersonare un altro
  Administrator, e il requisito di accesso a Nova è necessario: senza, il target non potrebbe mai
  chiamare "Stop impersonating", visto che ogni route `nova-api/*` richiede il gate `viewNova`.
- Nessun log né audit trail: rifiutato esplicitamente, non rimandato — se servirà va introdotto
  trasversalmente nel package.
- **Trappola Nova**: dalla pagina Detail il bottone "Impersonate" può produrre un falso redirect
  al login. Il backend risponde sempre 200; la causa è nel vendor
  (`layout.blade.php` stampa `<meta name="csrf-token">` una volta e
  `bootstrap/axios.js` lo legge una volta sola all'avvio della SPA, senza mai rinfrescarlo).
  Segnalato upstream e chiuso come "not planned"
  ([nova-issues#5773](https://github.com/laravel/nova-issues/issues/5773),
  [#6082](https://github.com/laravel/nova-issues/issues/6082)). Aggirato nascondendo il bottone
  in Detail: `AbstractUserResource::authorizedToImpersonate()` torna `false` se
  `$request->isResourceDetailRequest()`. Dall'Index il bug non si presenta. Il workaround non ha
  meccanismo di scadenza se Nova risolvesse il bug (oc:8231).
- `last_login_at` viene sporcato da ogni start/stop impersonation, via `UpdateLastLoginAt`
  (listener preesistente sullo stesso evento `Login`) — noto, non risolto (oc:8231).

### Login API

`POST /auth/login` e `/auth/signup` sono sotto `throttle:100,1` per IP. In Laravel 11+ il gruppo
di middleware `api` non porta più `throttle:api` per default e i consumer non compensano: senza
questo throttle il login resterebbe illimitato ovunque. Le altre route `auth:api` (`refresh`,
`me`, `user`, `delete`) non hanno throttle — richiedono già un token valido, non sono un vettore
di brute-force.

**Se un consumer inizia a ricevere 429 sul login dopo un bump del submodule, la causa è questa.**
Non sono gli utenti veri a mordere, ma gli script che rifanno login a ogni iterazione (oc:8333).

### Ruoli nel DB: da dove arrivano

Se un ruolo o permesso Spatie risulta nel DB e non è chiaro da dove venga, si guarda **prima** la
tabella `migrations` (`select * from migrations where migration like '%<nome>%'`): è quasi sempre
una migration stub del package (`database/migrations/zz_*` nel consumer).
`RolesAndPermissionsService::seedDatabase()` è chiamato da `GeohubImportService` **solo come
fallback dentro un `if (! $role)`**, quindi in un DB maturo non scatta quasi mai: non presumere
che sia un import a introdurre un ruolo nuovo (oc:8218, oc:8231).

`assignEditorRole()` segue lo stesso pattern `Role::where()` + fallback `seedDatabase()` di
`assignAdministratorRole`, ed è condizionale su `$user->roles->isEmpty()` per preservare i ruoli
configurati a mano. Il suo stub usa `insertOrIgnore` per non far scattare eventi Eloquent Spatie
dentro una transazione PostgreSQL (oc:8042).

**Quattro permessi possono non esistere affatto.** `validate source surveys`, `validate pois`,
`validate tracks` e `manage roles and permissions` li crea solo `seedDatabase()`: non hanno uno
stub, a differenza di `access-nova` (`zz_2026_07_06_000001_add_access_nova_permission`), e negli
shard che non importano da GeoHub non nascono mai. Per questo un controllo su un permesso si scrive
con `checkPermissionTo()`, che restituisce `false` se il permesso manca, e non con
`hasPermissionTo()`, che lancia `PermissionDoesNotExist`: in `RolePolicy::before()` e
`PermissionPolicy::before()` quell'eccezione mandava in 500 la dashboard Nova di ogni utente non
Administrator (oc:9071). I `can()` sono già al sicuro: il Gate di Spatie passa da
`checkPermissionTo()`. Senza le righe in tabella, quei permessi non compaiono fra le opzioni del
campo permessi della Resource User.

## Come ci siamo arrivati

- `SuperAdminService` è stata rimossa senza alias deprecato: breaking change da comunicare nel
  changelog prima di ogni rilascio (oc:8006).
- `UserPolicy::emulate()` è dead code (`hasRole('Admin')` invece di `'Administrator'`), verificato
  non referenziato da nessun consumer, lasciato com'è (oc:8231).
- Impersonare un Guest distruggeva la sessione dell'admin con un falso 200: Nova chiama
  `$guard->login($user)`, che spara un evento `Login` reale intercettato da
  `EnforceNovaAccessOnLogin` (oc:8161), e l'eccezione veniva inghiottita dal `rescue()` di Nova.
  Un primo fix aggiungeva un bypass `nova_impersonated_by` nel listener; è stato rimosso in review
  perché ridondante col requisito `access-nova` su `canBeImpersonated()`, che risolve alla radice.
  Il listener è tornato invariato allo stato di oc:8161 (oc:8231).
- Una config `impersonation.allowed_roles` (env `WM_IMPERSONATION_ALLOWED_ROLES`) è stata rimossa
  in review: solo Administrator, hardcoded (oc:8231).
- `EnforceNovaAccessOnLogin` contiene un bypass `app()->runningUnitTests()`, sempre `true` sotto
  Pest/PHPUnit dato `APP_ENV=testing`: un test di regressione sul login bloccato falliva per
  questo, ed è stato rimosso. Il bypass non è stato corretto (oc:8231).
- `visibleAppsFor()` in `ImportEcPoiFromOsm` conserva un ramo `hasRole('Administrator')` ormai
  irraggiungibile: scelta deliberata per minimizzare il diff, non dead code da pulire (oc:8239).
- Per il 500 della dashboard è stata scartata una migration che creasse i quattro permessi mancanti
  (stub nel package sul modello di `access-nova`, oppure solo nello shard): `checkPermissionTo()`
  basta, e nessun controllo dipende da quelle righe. Va ripresa se serve assegnare quei permessi
  dalla Resource User su uno shard senza import GeoHub (oc:9071).

## Cosa può fare l'Editor (oc:8162)

**Le tassonomie sono di sola lettura per chiunque non sia Administrator.** `TaxonomyTheme`,
`TaxonomyWhere`, `TaxonomyPoiType` e `TaxonomyActivity` si creano, modificano ed eliminano solo da
Administrator; Editor e Validator le vedono e basta.

`TaxonomyThemePolicy` e `TaxonomyWherePolicy` **non esistevano**: sono state create in quel ciclo. È
il punto da ricordare, perché in Nova l'assenza di una policy non significa «nessun accesso» ma il
suo contrario — nessuna restrizione, default-allow. Una risorsa senza policy è aperta, non chiusa.
