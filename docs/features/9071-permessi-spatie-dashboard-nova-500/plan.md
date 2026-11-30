> Ticket: oc:9071
> Stato: seguito senza divergenze (Task 4, il puntatore in forestas, dopo il merge di questa PR)

# Piano — checkPermissionTo() in RolePolicy e PermissionPolicy

Repo: `wm-package` (codice e test), `forestas` (solo puntatore del submodule). Branch
`feature/oc-9071-permessi-spatie-dashboard-nova-500` in entrambi.

## Task 1 — Test che riproduce il 500 (wm-package)

Realizza [R1](overview.md#r1) e [R2](overview.md#r2).

File nuovo: `tests/Unit/Policies/RoleAndPermissionPolicyTest.php`, sul modello di
`tests/Unit/Policies/TaxonomyTermPolicyTest.php` (`seedDatabase()` nel `beforeEach`, `Gate::forUser()`).

Casi, per entrambe le Resource (`Spatie\Permission\Models\Role`, `Spatie\Permission\Models\Permission`):

- permesso `manage roles and permissions` cancellato dalla tabella, poi
  `app(PermissionRegistrar::class)->forgetCachedPermissions()` (altrimenti la collezione in cache
  lo contiene ancora e il ramo dell'eccezione non viene esercitato): un Editor riceve `false` da
  `Gate::forUser($editor)->allows('viewAny', Role::class)`, senza eccezioni;
- Administrator: `true`;
- Editor con `givePermissionTo('manage roles and permissions')`: `true`;
- Editor senza il permesso, con il permesso esistente: `false`.

Il primo caso deve fallire prima del Task 2 con `PermissionDoesNotExist`.

## Task 2 — checkPermissionTo() nelle due policy (wm-package)

Realizza [R1](overview.md#r1).

In `src/Policies/RolePolicy.php` e `src/Policies/PermissionPolicy.php`, metodo `before()`:

```php
return $user->hasRole('Administrator') || $user->checkPermissionTo('manage roles and permissions');
```

Un commento in italiano sopra la riga: `checkPermissionTo()` perché il permesso lo crea solo
`seedDatabase()` e negli shard senza import GeoHub può mancare; `hasPermissionTo()` lancerebbe
`PermissionDoesNotExist` e Nova andrebbe in 500 (oc:9071).

## Task 3 — Verifiche

- Test del package: `vendor/bin/pest tests/Unit/Policies/RoleAndPermissionPolicyTest.php` dentro
  `php-forestas`, da `wm-package/` (DB `wm_package` da `phpunit.xml.dist`; il test non crea App,
  quindi niente registro SFTP).
- `composer analyse` del package e `vendor/bin/pint` solo sui file toccati.
- A mano in locale: il DB di forestas non ha ancora il permesso; con un utente Editor
  `GET /nova/dashboards/main` risponde 200 (prima 500).

## Task 4 — Puntatore in forestas

Dopo il merge della PR del package su `develop`: in forestas `git -C wm-package pull --ff-only`
su `develop` e commit del puntatore, in un commit a sé
(`chore(oc:9071): puntatore di wm-package con checkPermissionTo nelle policy`), PR verso `develop`.
Prima del bump, procedura `wm-package/docs/howto/migration-wm-package.md`: i 5 commit in arrivo
non contengono migration, quindi il gate deve restare verde.

Commit (testuali, li fa il dev): `fix(oc:9071): checkPermissionTo nelle policy di ruoli e permessi`.
