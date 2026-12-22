> Ticket: oc:9181
> Overview approvata il 2026-12-21 · impronta `524a164cfcb72d4a86a8cd0fd54ce599bd4be644`

# Notes — Update traccia: specificare info mancanti

## Modifiche ai requisiti

### 2026-12-21 — Il codice di riferimento solo sui 500 che finiscono nel log
- **Requisito:** [R8](overview.md#r8)
- **Effetto:** modificato
- **Decide:** dev, approvando la correzione proposta dopo la review di `wm-review-ticket`
- **Perché:** un 500 costruito di proposito (`abort(500, '…')`, una risposta pronta) non finisce
  nel log, perché Laravel non riporta le `HttpException`: mostrare un codice che nel log non c'è
  manda a cercare il nulla, e si perderebbe il messaggio scritto apposta.
- **Scartato:** sostituire ogni 500 di nova-api, come diceva il testo approvato.
- **Testo nuovo:**
  > Un 500 su una richiesta di Nova, dovuto a un'eccezione che finisce nel log, risponde con un `message` leggibile e tradotto che contiene un codice di riferimento; lo stesso codice è scritto nel log insieme all'eccezione, e il messaggio di [R3](overview.md#r3) lo mostra. Un 500 costruito di proposito con un proprio messaggio lo tiene.

### 2026-12-21 — Anche il 401 resta a Nova
- **Requisito:** [R10](overview.md#r10)
- **Effetto:** modificato
- **Decide:** dev, approvando la correzione proposta dopo la review di `wm-review-ticket`
- **Perché:** su un 401 Nova manda già al login (`bootstrap/axios.js`) e poi rifiuta comunque la
  promise: con il 401 fra gli status coperti il riquadro diceva «La richiesta non è riuscita
  (401)» mentre la pagina cambiava.
- **Testo nuovo:**
  > Sulle stesse richieste di [R1](overview.md#r1) e [R2](overview.md#r2), gli status non coperti da [R1](overview.md#r1)–[R3](overview.md#r3) e non già gestiti da Nova (401, 403, 409, 419) mostrano una frase leggibile con lo status; il 413 ha una frase dedicata («il file caricato è troppo grande»).

### 2026-12-22 — I campi che Nova mostra come obbligatori sono validati dal server
- **Requisito:** [R11](overview.md#r11)
- **Effetto:** aggiunto
- **Decide:** dev, dopo aver visto un 500 creando una traccia senza geometria
- **Perché:** `->required()` di Nova disegna solo l'asterisco e non aggiunge nessuna regola. Un
  test sul DB di test ha confermato cinque casi: EcTrack ed EcPoi creati senza geometria, App
  aggiornata senza nome e FeatureCollection creata senza `mode` danno 500 (NOT NULL); un Layer
  creato senza nome si salva (201). Il riquadro di [R1](overview.md#r1) non può dire cosa manca
  se il server non lo valida.
- **Scartato:** `->rules('required')` sulla geometria, che bloccherebbe ogni update che non tocca
  la mappa; il nome del Layer obbligatorio in una lingua fissa o nella lingua di ripiego dello
  shard, che dove `APP_FALLBACK_LOCALE` manca vale `en` e bloccherebbe gli update dei layer scritti
  solo in italiano.
- **Testo nuovo:**
  > Un campo che Nova mostra come obbligatorio, e che il database non accetta vuoto, è validato dal server: lasciato vuoto dà un 422 con il suo messaggio e non un 500. La geometria di EcTrack ed EcPoi è obbligatoria in creazione; il nome dell'App e il `mode` della FeatureCollection sempre; il nome del Layer in almeno una lingua.

## Divergenze dal piano, task per task

### Task 1: codice di riferimento sui 500 di Nova

*2026-12-21.* Il piano prevedeva una callback `renderable()` che escludeva le `HttpException`.
Un test aggiunto durante il lavoro ha mostrato che in Laravel le callback `renderable()` girano
**prima** della conversione di `ValidationException` e `AuthenticationException`: con quella
callback ogni 422 e ogni 401 di Nova sarebbe diventato un 500, bloccando tutti i salvataggi con
un dato mancante. Al suo posto `Handler::render()` chiama `parent::render()` e sostituisce la
risposta solo se è un `JsonResponse` con status 500. Due test in più: `leaves validation errors
as 422`, `leaves authentication errors as 401`.

I test chiamano l'handler direttamente (report, poi render) invece di una rotta di prova: una
rotta sotto `nova-api/` viene intercettata dalle rotte di Nova, che rispondono 401.

- **Scartato:** elencare le eccezioni da escludere nella callback (`ValidationException`,
  `AuthenticationException`, `HttpResponseException`…): un'eccezione nuova gestita da Laravel o
  da uno shard sarebbe diventata un 500 senza che nessun test lo segnalasse.

*2026-12-21, dopo la review di `wm-review-ticket`.* La logica di `render()` e `context()` è
passata nel trait `ReferencesNovaServerErrors`, usato da `Handler` e dalla classe nuova
`NovaHandler`, che estende `NovaExceptionHandler`. `WmPackageServiceProvider::register()`
sostituisce l'handler di Nova con `NovaHandler` tramite `extend()`. Il motivo sta in «Bug
trovati». Insieme, tre ritocchi emersi dalla stessa review:

- il codice si aggiunge solo se l'eccezione va nel log (`shouldReport()`): un `abort(500, '…')`
  tiene il suo messaggio, perché un codice che nel log non c'è manda a cercare il nulla;
- il codice entra nel contesto del log solo sulle richieste `nova-api/*`: in un worker di coda la
  richiesta finta è una sola per tutto il processo, e il codice sarebbe stato uguale per tutte le
  eccezioni dei job;
- nello script il 401 si aggiunge agli status già gestiti da Nova, e il codice di un 500 si
  legge anche dal Blob delle Action.

Decide: il dev («best practice» sulla correzione nello stesso ciclo). Test in più:
`keeps the reference code after Nova swaps the exception handler`, `leaves an intentional
abort(500) with its own message untouched`, `does not add a reference code to logs outside
nova-api requests`, tutti visti fallire prima della correzione.

- **Scartato:** ribindare l'handler dentro `Nova::serving`: i listener di `ServingNova` girano
  nell'ordine di registrazione dei provider, e quello del package parte prima di quello di
  `NovaServiceProvider` dello shard, che lo sovrascriverebbe. Un extender invece resta valido
  anche dopo il `bind()` di Nova, che toglie solo `instances` e `aliases`.

## Bug trovati

### 2026-12-21 — Sulle rotte nova-api risponde l'handler di Nova
Trovato dalla review di `wm-review-ticket`. A ogni richiesta `nova-api` il middleware
`DispatchServingNovaEvent` lancia `ServingNova`, e `NovaApplicationServiceProvider` fa
`app()->bind(ExceptionHandler::class, NovaExceptionHandler::class)`. Da lì l'handler del package
non risponde più, quindi il codice di riferimento ([R8](overview.md#r8)) non sarebbe mai arrivato
né al cliente né al log. I test passavano lo stesso perché chiamavano l'handler senza passare da
`ServingNova`. Dopo la correzione, nell'app di forestas, dopo `ServingNova` l'handler è
`Wm\WmPackage\Exceptions\NovaHandler`, e un'eccezione su `nova-api` risponde
`{"message":"Errore del server. Codice di riferimento: …","error_reference":"…"}` (verificato con
tinker, `app.debug` spento solo per quella chiamata).

### 2026-12-21 — Probabile causa del caso del cliente
Un «Box Informativo» aggiunto nei Blocchi Dettaglio e lasciato senza elementi fa fallire
l'update di una EcTrack con `<id del gruppo>__items: Il campo items è obbligatorio.`, e Nova non
lo mostra in nessun Tab (verificato in locale sulla traccia 776, senza salvare). Non è un bug
della regola: il box senza elementi non ha senso. Con questo lavoro il messaggio dice
«Blocchi Dettaglio › blocco N: Il campo items è obbligatorio.».

### 2026-12-21 — DB locale senza le migration di oc:9158
Il primo salvataggio reale in locale ha risposto 500 (`relation "assignables" does not exist`):
mancavano le due migration di oc:9158 appena entrate in `develop`. Lanciate con il via del dev.

## Decisioni

### 2026-12-21 — Analisi fatta sui branch di oc:9184
- **Decide:** dev
- **Perché:** l'analisi è partita con forestas e `wm-package` su
  `feature/oc-9184-informazioni-e-modifica-di-un-immagine`, con modifiche di oc:9184 non
  committate; il lavoro si sposta su `develop` prima dell'implementazione.

### 2026-12-21 — Tag non proposti
- **Decide:** dev
- **Perché:** il dev ha chiesto di saltare la proposta dei tag; il ticket resta con `26Q4` e
  `altro_forestas`.

### 2026-12-21 — Il caso specifico del cliente non è un requisito
- **Decide:** dev
- **Perché:** il ticket riguarda il modo in cui Nova segnala gli errori, per ogni Resource; la
  causa dell'errore visto il 17/12 su EcTrack, se emerge, va in un ticket a parte.
- **Scartato:** un requisito che riproduce e corregge il caso del cliente su EcTrack (il settimo della prima stesura, tolto
  durante la challenge prima dell'approvazione del piano): legava il lavoro a una Resource sola.

### 2026-12-21 — Wrapper di `Nova.request` invece di un interceptor
- **Decide:** dev, su proposta dell'agente
- **Perché:** l'interceptor di Nova lancia un `TypeError` quando la risposta non arriva, e un
  interceptor aggiunto dopo non sa più URL e metodo; `Nova.request()` crea un'istanza nuova a ogni
  chiamata.
- **Scartato:** interceptor di risposta; whitelist delle rotte di Nova (si romperebbe in silenzio
  a ogni cambio di rotta), al suo posto la regola «`POST` verso `/nova-api/`».

### 2026-12-21 — Verifica a mano nel browser (Task 4), stato
Fatto in locale, forestas su `develop` + il branch, interfaccia in italiano:
- 422 reale sull'update di EcTrack (campo `app` tolto dalla richiesta per garantire il 422, due
  Box Informativi vuoti): elenco con «Il campo App è obbligatorio.» e «Blocchi Dettaglio ›
  blocco 1/2: Il campo items è obbligatorio.»; chiavi reali `<id del gruppo>__items`.
- 422 reale sul create di EcTrack (FormData vuoto): elenco con App e User.
- 500 reale con `APP_DEBUG` acceso: «Errore del server (500)…», senza codice, come previsto.
- Simulati con un `adapter` di axios: 422 di un'Action e di un'Action con Blob, markup mostrato
  come testo, più di 8 errori («…e altri 3»), 500 con codice, 504, 413, 429, 400, mancata
  risposta; 409, GET e `/nova-vendor/` senza messaggio.
- «Chiudi» chiude il messaggio; il toast fisso di Nova sparisce da solo.

Restano per il dev: 500 reale con `APP_DEBUG=false` e codice ritrovato in `storage/logs`, 422
reale su un'Action con campi, upload oltre il limite (413 reale), interfaccia in inglese, login
sbagliato.

### 2026-12-21 — Icona di chiusura al posto di «Chiudi»
Il bottone azione di `toastedjs` accetta solo un testo, quindi il riquadro è costruito come HTML
proprio dentro il toast: un'icona di errore a sinistra e un bottone con l'icona ✕ a destra, tutte e
due SVG heroicons come quelle di Nova, con stili inline perché le classi Tailwind che Nova non usa
vengono tolte dal purge. Il titolo resta in grassetto e le righe d'errore hanno un peso normale. Il
bottone ha come `aria-label` la voce `Close` delle traduzioni di Nova, quindi il package non la
aggiunge più: prima la registrava in `Nova::translations()` e traduceva anche i bottoni «Close» di
Nova (`PreviewResourceModal`, `NotificationCenter`). Decide: il dev, dopo averlo visto nel browser.

## Follow-up

- La notes di oc:8247 dice che il messaggio non si può personalizzare senza patchare il vendor:
  vale per il toast fisso, non per un messaggio aggiunto. Da riportare nella trappola di
  `.claude/rules/nova.md` alla chiusura.
  *2026-12-21:* fatto alla chiusura, insieme a una voce sul cambio di handler a ogni
  `ServingNova` e alla pagina `docs/knowledge/9181-dettaglio-degli-errori-di-nova.md`.
- Nessun test automatico copre lo script: un aggiornamento di Nova che cambia `Nova.request` o le
  forme di chiamata di form e Action lo spegnerebbe in silenzio. La prova a mano da rifare è
  nella pagina di conoscenza.
- `->required()` senza regola potrebbe esserci in Resource degli shard: in forestas `app/Nova` non
  ce ne sono (verificato il 2026-12-22), negli altri shard non è stato controllato.
