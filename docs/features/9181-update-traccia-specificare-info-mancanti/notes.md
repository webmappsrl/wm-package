> Ticket: oc:9181
> Overview approvata il 2026-12-21 · impronta `524a164cfcb72d4a86a8cd0fd54ce599bd4be644`

# Notes — Update traccia: specificare info mancanti

## Modifiche ai requisiti

Nessuna, per ora.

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

## Bug trovati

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

## Follow-up

- La notes di oc:8247 dice che il messaggio non si può personalizzare senza patchare il vendor:
  vale per il toast fisso, non per un messaggio aggiunto. Da riportare nella trappola di
  `.claude/rules/nova.md` alla chiusura.
