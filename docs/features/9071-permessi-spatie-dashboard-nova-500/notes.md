> Ticket: oc:9071
> Overview approvata il 2026-11-30 · impronta `e085306752f0b0504d0347db8ccc44d024082ad4`

# Notes — checkPermissionTo() in RolePolicy e PermissionPolicy

## Modifiche ai requisiti

Nessuna.

## Divergenze dal piano, task per task

Nessuna.

## Bug trovati

## Decisioni

- **2026-11-30 — Branch del package dal puntatore attuale (`a5889288`), non da `origin/develop`.**
  Il dev ha scelto di non fare il pull del submodule a inizio lavoro; la modifica è di due righe e
  non tocca file cambiati dai 5 commit in arrivo.
  *Scartato:* partire da `origin/develop`, che avrebbe cambiato il codice del package montato in
  forestas prima del bump previsto nel Task 4.
- **2026-11-30 — Il branch del package riparte da `origin/develop` (`01e135b8`).** Supera la voce
  precedente: lo ha chiesto il dev, perché la PR va verso `develop`. Le modifiche non committate sono
  state portate sul nuovo punto di partenza senza conflitti: i 5 commit in più non toccano
  `src/Policies/` né `tests/Unit/Policies/`. In forestas il package montato è quindi già quello di
  `origin/develop` più la correzione.
- **2026-11-30 — Nessuna migration per i permessi mancanti.** Il dev ha scelto di correggere solo
  le policy: `checkPermissionTo()` basta a togliere il 500, e nessun controllo dipende dalle righe
  in `permissions`.
  *Scartato:* stub `zz_*_add_missing_permissions` nel package sul modello di `access-nova`
  (rende i permessi assegnabili dalla Resource User, non serve a risolvere il ticket); migration
  solo in forestas (copre un solo shard).

- **2026-11-30 — Bypass del blocco PHPStan, confermato dal dev sotto la sua responsabilità.**
  Errori PHPStan `class.notFound` su `App\Models\User` nelle due policy: il package analizzato da
  solo non vede il model dello shard. Erano già presenti con `hasPermissionTo()` sulle stesse righe
  e su tutte le firme dei metodi; la modifica non ne introduce di nuovi (analisi completa del
  package: 1025 errori, di cui 20 nelle due policy, tutti `class.notFound`).

## Follow-up

- `.claude/rules/test.md` dice che i test del package non girano in nessuna CI e che la CI fallisce
  a «Install dependencies» (dato del 06/10/2026): al 30/11 `run-tests.yml` parte su ogni PR verso
  `develop`/`main` e gli ultimi 8 run sono `success` (27/11: 9 skipped, 2096 passed). La regola va
  aggiornata.

- Il gate `publish-missing-migrations` cerca nella tabella `roles` anche i nomi dei permessi degli
  stub con `insertOrIgnore` (`InteractsWithWmPackageMigrationStubs::extractRoleExpectations()`).
