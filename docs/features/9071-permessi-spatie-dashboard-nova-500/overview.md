> Ticket: oc:9071
> Stato: chiusa il 2026-11-30 · approvata il 2026-11-30

# Permessi Spatie creati solo da seedDatabase(): la dashboard Nova va in 500 per gli utenti non Administrator

## Cosa cambia

`RolePolicy` e `PermissionPolicy` smettono di lanciare un'eccezione quando il permesso
`manage roles and permissions` non esiste nella tabella `permissions`: il controllo restituisce
`false` e Nova si apre normalmente anche per gli utenti che non sono Administrator.

## Perché

Su forestas (dev e UAT) un utente Editor, dopo il login, riceveva un 500 su
`/nova/dashboards/main` (oc:9070). Il permesso lo crea solo
`RolesAndPermissionsService::seedDatabase()`, che negli shard senza import GeoHub non parte mai.
Su dev e UAT è stato aggiunto a mano il 30/11; un ambiente nuovo, o un database ricaricato da un
dump, ripresenterebbe l'errore. Il problema vale per ogni shard che monta il package.

## Punto di partenza

- `src/Policies/RolePolicy.php` e `src/Policies/PermissionPolicy.php`, metodo `before()`:
  `return $user->hasRole('Administrator') || $user->hasPermissionTo('manage roles and permissions');`.
  `hasPermissionTo()` lancia `Spatie\Permission\Exceptions\PermissionDoesNotExist` se il permesso
  non è in tabella; `checkPermissionTo()` (presente sia nella 6.25.0 del package sia nella 7.2.3 di
  forestas) cattura l'eccezione e restituisce `false`.
- Sono gli unici due `hasPermissionTo()` diretti del package: i `can()` passano dal Gate, che
  Spatie registra già con `checkPermissionTo()`.
- Nessun test copre oggi le due policy.

## Requisiti

- <a id="r1"></a>**R1** — Un utente senza ruolo Administrator, su un database in cui il permesso `manage roles and permissions` non esiste, ottiene `false` dalle autorizzazioni di `RolePolicy` e `PermissionPolicy` senza eccezioni: la dashboard Nova non va più in 500.
  - Verifica: [RoleAndPermissionPolicyTest.php](../../../tests/Unit/Policies/RoleAndPermissionPolicyTest.php) › `denies a non-Administrator without throwing when the permission does not exist`
  - Verifica: a mano — dev, 2026-11-30: in locale, su forestas con il permesso assente dal DB, `/nova/dashboards/main` si apre con l'utente Editor che prima riceveva il 500
- <a id="r2"></a>**R2** — Il comportamento previsto non cambia: un Administrator è autorizzato, un utente che ha il permesso `manage roles and permissions` è autorizzato, un utente che non lo ha (con il permesso esistente in tabella) non lo è.
  - Verifica: [RoleAndPermissionPolicyTest.php](../../../tests/Unit/Policies/RoleAndPermissionPolicyTest.php) › `allows an Administrator`, `allows a user with the manage roles and permissions permission`, `denies a user without the permission when the permission exists`

## Rischi

- Forestas riceve la correzione solo aggiornando il puntatore del submodule, registrato in forestas
  a `a5889288`, 5 commit behind la base di questo branch (`01e135b8`, `origin/develop` al
  2026-11-30): il bump porterà anche quei commit (oc:8958, oc:8982, oc:9040, oc:9050), nessuno dei
  quali contiene migration. Resta aperto fino al Task 4 del piano, il bump in forestas.

## Out of scope

- Una migration (stub del package o solo in forestas) che crei i permessi mancanti: senza di
  essa `manage roles and permissions` e `validate %` non sono assegnabili dalla Resource User,
  ma nessun controllo ne dipende.
- Il gate `publish-missing-migrations`, che cerca nella tabella `roles` anche i nomi dei permessi
  degli stub con `insertOrIgnore`.

## Moduli toccati

- `src/Policies/RolePolicy.php`
- `src/Policies/PermissionPolicy.php`
- `tests/Unit/Policies/RoleAndPermissionPolicyTest.php`
- `docs/features/9071-permessi-spatie-dashboard-nova-500/` (`overview.md`, `plan.md`, `notes.md`)
- `docs/knowledge/autorizzazione-e-ruoli.md`
- in forestas: il puntatore del submodule `wm-package`, dopo il merge di questa PR
