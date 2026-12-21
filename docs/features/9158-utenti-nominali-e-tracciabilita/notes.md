> Ticket: oc:9158

# Note di lavorazione — wm-package

## Impronta dell'overview approvata

Approvata il 2026-12-17, 13 requisiti ([R1](overview.md#r1)–[R13](overview.md#r13)).
Finché il dev non fa il primo commit, la versione approvata non ha ancora un commit a cui
ancorarsi: da lì in poi il confronto si fa con
`git log --diff-filter=A --format=%H -1 -- docs/features/9158-utenti-nominali-e-tracciabilita/overview.md`.

## Modifiche ai requisiti

Nessuna finora.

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
