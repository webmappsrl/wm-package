> Ticket: oc:9158
> Stato: approvato il 2026-12-17

# Piano — wm-package

I nomi sono quelli concordati: tabella `assignables`, colonne `user_id`,
`assignable_type`, `assignable_id`, `role`; pivot model `Assignment`; contratto
`Assignable`; metodi `isAssignedTo($model)`, `assignedApps()`, `assignments()`,
`assignedUsers()`; unico valore del ruolo `editor`.

Tutti i file di questo piano stanno in **`wm-package`**. La parte di forestas è
nel piano dello shard.

## 1 — La tabella e il contratto dell'ambito

- Migrazione `assignables`: `user_id` con chiave esterna su `users` e
  `ON DELETE CASCADE`, `morphs('assignable')` (che crea l'indice sul lato
  ambito), `role` stringa, timestamps, unicità su
  `(user_id, assignable_type, assignable_id)`. Il ruolo resta **fuori** dalla
  chiave: qui è un livello di potere, non un fatto a sé come in `enteables`.
- Pivot model `Assignment`, con la costante del ruolo. Ogni scrittura passa da
  qui o dalle relazioni: mai `DB::table()`, mai il letterale `::class` — il tipo
  viene sempre da `getMorphClass()`, che per `App` restituisce `App\Models\App`
  come l'alias della `morphMap`.
- Contratto `Assignable` e registro dei tipi ammessi, con il controllo nel
  `saving` del pivot. Il package registra `App`; uno shard aggiunge i suoi. Il
  registro tiene anche i ruoli ammessi per tipo, altrimenti `role = 'editor'`
  su un ambito che non lo prevede è una riga valida che nessuna policy legge.
  `enforceMorphMap()` globale **no**: farebbe fallire ogni modello fuori mappa.
- Il valore `owner` non è fra i ruoli ammessi: la tabella non sa dire «uno solo
  per ambito», e un owner qui aprirebbe la domanda su quale dei due vince.
- Trait di pulizia con hook `deleted` sul modello-ambito, montato su `App`.
  Copre [R1](overview.md#r1).

## 2 — Il punto unico, e le due letture dell'ambito

- Su `User`: `assignments()`, `assignedApps()`, `isAssignedTo(Model $model)`.
  Nessun accessor generico esposto alle policy. `ownedAppIds()`/`ownsApp()`
  restano come sono ([R6](overview.md#r6)).
- Su `App`: `assignedUsers()`.
- Una classe per **contenitore**, con due soli metodi: «questo utente può
  toccare questo record?» e «come si filtra questa query». Per l'`App` il primo
  è il confronto su `app_id`, il secondo è un `whereIn`. La forma additiva sta
  qui dentro: `ownedAppIds()` unito agli id delle assegnazioni.
- Copre [R2](overview.md#r2).

## 3 — Policy e liste

- `EcTrackPolicy`, `EcPoiPolicy`, `LayerPolicy`: `view` e `update` delegano alla
  classe del contenitore. `create` **non si tocca** — la policy di creazione non
  riceve il record. `delete` resta all'owner.
- `AbstractEcResource::indexQuery()` e `Nova/Layer::indexQuery()`, oggi con
  corpo identico, delegano allo stesso metodo.
- Gli UGC **non si toccano**: `UgcTrackPolicy`, `UgcPoiPolicy`,
  `AbstractUgcResource` restano su `ownsApp()`.
- I due filtri `AppFilter` e `FormSchemaFilter` leggono `sku`, non `id`: vanno
  estesi alle app assegnate con la stessa chiave che usano oggi.
- Nessuna Resource riscrive l'espressione: chi deve sovrascrivere
  `authorizedTo*` chiama la classe del contenitore. È la regola che su
  camminiditalia è stata disattesa, con la stessa condizione ripetuta in sei
  punti.
- Copre [R3](overview.md#r3) e [R4](overview.md#r4).

## 4 — I contenuti creati restano nell'app

- Il contenuto creato da chi è **assegnato e non owner** nasce con l'`user_id`
  dell'owner dell'app, così le query di composizione continuano a trovarlo. La
  condizione è necessaria: senza, su camminiditalia una traccia creata da un
  `Validator` nascerebbe con l'`user_id` dell'`Administrator` e la policy locale
  gliela nasconderebbe.
- L'aggancio va in `static::creating()` dentro `booted()`, non in un observer:
  `EcTrack::observe` non scatta per le sottoclassi degli shard.
- Il campo «User» di `AbstractGeometryResource` diventa in sola lettura per chi
  non è owner, altrimenti l'interfaccia promette una scelta che il codice
  sovrascrive.
- L'alternativa — portare ad `app_id` le query di composizione — resta
  scartata qui: cambierebbe l'output di camminiditalia, che non l'ha chiesto.
- Copre [R12](overview.md#r12).

## 5 — Chi assegna

- Migrazione che crea il permesso dell'assegnazione e lo lega all'`Administrator`,
  sul modello dello stub di `access-nova`: `insertOrIgnore` del permesso, righe
  in `role_has_permissions` per nome di ruolo, e `forgetCachedPermissions()` in
  coda. Stessa voce in `seedDatabase()`, per gli shard che nascono da import.
- `AppPolicy`: `attachAnyUser`, `attachUser`, `detachUser`. `UserPolicy`:
  `attachAnyApp`, `attachApp`, `detachApp`. Entrambi i lati, `detach` compreso.
  Il controllo è `can()` o `checkPermissionTo()`, **mai** `hasPermissionTo()`.
- Il campo per assegnare va su `AbstractUserResource` e sulla Resource
  dell'ambito; l'elenco dei permessi assegnabili si estende con il permesso
  nuovo, altrimenti non è assegnabile da Nova e `syncPermissions()` cancella
  quelli diretti fuori lista.
- Test: un tipo registrato senza quei metodi fa fallire la suite.
- Copre [R7](overview.md#r7) e [R8](overview.md#r8).

## 6 — Le due Resource scoperte

- `AppPolicy`: `update` all'owner e a chi ha il permesso, `delete` al permesso,
  `viewAny` e `view` restano aperti — il campo «App» delle tracce li usa.
- `UserPolicy` standard registrata dal package: ciascuno vede e modifica sé
  stesso, salvo chi ha il permesso. I cinque permessi che la policy esistente
  presuppone oggi non esistono su forestas: nascono con la loro migrazione e
  assegnati, o la scheda utente sparisce a tutti. Il suo `emulate()` va
  riportato ai ruoli che esistono davvero.
- È l'unica parte che **toglie** un accesso: va provata su ogni shard prima del
  rilascio.
- Copre [R13](overview.md#r13).

## 7 — Catasto a permesso

- `TrailRegistryPolicy::allows()` passa da `hasAnyRole(['Administrator','Editor'])`
  al permesso; migrazione che lo crea e lo assegna a entrambi i ruoli, con la
  cache svuotata. Copre [R11](overview.md#r11).

## 8 — Il log visibile

- Trait `Actionable` sui modelli che lo ricevono — da elencare qui prima di
  cominciare, perché è ciò che rende [R9](overview.md#r9) dichiarabile.
- Sottoclasse di `ActionResource` con `authorizedToViewAny` ristretto agli
  `Administrator`, indicata in `nova.actions.resource`: senza, il log nasce
  visibile a chiunque entri in Nova su tutti gli shard.
- Nella scheda va detto che il log non vede le scritture fuori da Nova, o
  l'assenza di una riga verrà letta come «nessuno l'ha toccato».
- Copre [R9](overview.md#r9).

## 9 — Prove

- I test delle `Verifica` di ogni requisito, con quello di [R2](overview.md#r2)
  scritto su un modello di prova che il package non conosce: è l'unico che
  dimostra che il meccanismo è generico e non tarato sull'`App`.
- Un test che fissa la stringa salvata in `assignable_type` per l'`App`: è la
  difesa contro la mescolanza già vista in `enteables`.
- Con `assignables` vuota, la suite esistente passa senza modifiche
  ([R5](overview.md#r5)).
