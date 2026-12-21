> Ticket: oc:9209

# Note di lavorazione — package

## Decisioni

**Le create delle tabelle di spatie non si toccano; la colonna la porta una migration nuova.**
Il package ha stub propri per `roles`, `model_has_roles` e `model_has_permissions`, e la
tentazione era di aggiungere `app_id` lì, così un database nuovo nascerebbe già giusto. È
sbagliato: in produzione quelle migration sono già girate, quindi una create modificata non
cambia niente dove il dato esiste, e due database arrivati allo stesso punto per strade diverse —
`migrate:fresh` contro `migrate` — finirebbero con schemi diversi. La colonna, il backfill e le
chiavi stanno tutti in una migration nuova (21/12/2026, su indicazione del dev).

La regola del repo «niente migration aggiuntive, si modifica la create» vale per le migration
**introdotte dalla branch stessa**: se durante questa feature la migration nuova va corretta, si
corregge quella invece di affiancarne un'altra.

## Divergenze dal piano

Nessuna finora.

## Bug trovati

Nessuno finora.

## Follow-up

Nessuno finora.

## Modifiche ai requisiti

- **[R13](#r13) — zero app: il ruolo si registra, non si ferma.** Il requisito diceva che un
  ruolo che non restringe si registra con `App::ANY`, e che un ruolo di contenuto senza app
  indicata si ferma quando le app sono più di una. Non diceva niente del caso in cui le app
  siano **zero**, e il primo codice lo trattava come il caso «più di una»: si fermava. La suite
  ha mostrato che non è un caso di laboratorio — 54 test rossi con la stessa causa, e lo stesso
  ordine nel seeder di forestas, dove `Editor` si assegnava quattordici righe prima che l'app
  esistesse. Con zero app il ruolo si registra ora su `App::ANY`: lo stato «nessuna app»
  appartiene all'installazione, non all'autorizzazione, e quando l'app arriva il ruolo vale su
  di essa perché è l'unica. Il prezzo, accettato: se quello shard arriverà a due app, quella
  riga continuerà a non restringere.

## Divergenze dal piano

- **Task 8 — l'`Editor` dell'import si assegna nel job, non nel service.** Il piano diceva di
  passare l'app a `GeohubImportService::assignEditorRole()`. Al momento in cui `checkUserExistence()`
  la chiama l'app non esiste ancora: la crea il job subito dopo, con quell'utente come owner.
  L'assegnazione è stata spostata in `ImportAppJob::processDependencies()`, che gira a modello
  salvato e quindi conosce l'app. `assignEditorRole()` ha preso un secondo parametro.

- **Task 9 — anche i permessi diretti passano da un override.** Il piano copriva `assignRole`,
  `removeRole` e `syncRoles`. `model_has_permissions` ha la stessa colonna obbligatoria, e
  `givePermissionTo()` la lasciava nulla: due test rossi. Aggiunti `givePermissionTo()`,
  `revokePermissionTo()` e `appIdForPermission()`, simmetrici a quelli dei ruoli.

## Bug trovati

- **L'`Administrator` finiva legato all'app 1.** Il criterio «ruolo di contenuto = ha almeno un
  permesso `manage-*`» lo classificava come tale, perché quei permessi ce li ha tutti. Ma
  `AuthorizesViaBypassRoles` gli dà ogni cosa su ogni app senza guardare l'app: legarlo a una
  avrebbe scritto un limite che nessun codice applica. Corretto in
  `RolesPerAppBackfillService::contentRoleIds()` e in `User::roleRestrictsByApp()`, che ora
  escludono i ruoli di bypass. Trovato rilanciando la migration sul dato vero, non dai test.

- **`AuthController` scriveva sulla relazione.** La registrazione via API faceva
  `$user->roles()->sync([$role->id])`, che nessun override intercetta: con la colonna
  obbligatoria sarebbe stato un errore SQL in faccia a chi si registra. Ora usa `syncRoles()`.
  È l'unico punto del genere: cercato in tutto il package e nello shard.

## Decisioni

- `PermissionRegistrar::getRoles()` non esiste in spatie 7.2.3: i ruoli si risolvono dal
  modello restituito da `getRoleClass()`.

- La create di `assignables` resta nella migration di oc:9158, che è già girata: la tabella la
  toglie `dropIfExists` nella migration nuova.
