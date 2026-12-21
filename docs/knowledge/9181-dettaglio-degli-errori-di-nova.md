> Ticket: oc:9181

# Dettaglio degli errori di Nova

Quando un salvataggio o un'Action di Nova non riesce, Nova mostra solo un toast fisso («There was a
problem submitting the form.», «There was a problem executing the action.»), lo stesso per un 422 e
per una richiesta senza risposta; su un 500 ne mostra anche un secondo con il `message` del server,
che senza debug è «Server Error». Il package aggiunge accanto un riquadro che resta
finché non si chiude e dice cosa non va, e risponde ai 500 con un codice che si ritrova nel log.

## Cosa vede l'utente

Il riquadro «Dettaglio dell'errore», in basso a destra, con un'icona di errore e un'icona di
chiusura (una x):

- **422** (create, update, attach, update degli attached, Action): l'elenco dei messaggi di
  validazione, al massimo otto righe più «…e altri N». Un errore dentro un Flexible porta davanti
  il campo e il blocco: «Blocchi Dettaglio › blocco 2: Il campo items è obbligatorio.». È il caso
  che senza il riquadro non si trova: la chiave d'errore di un sotto-campo è
  `<chiave del gruppo>__<attributo>`, e Nova colora un Tab solo se la chiave coincide con
  l'`attribute` di un suo campo
  (`fields/Form/TabsPanel.vue`).
- **500**: «Errore del server. Codice di riferimento: 6584e936» se il server ha mandato il codice,
  altrimenti «Errore del server (500). Riprova tra poco.».
- **Nessuna risposta**, **413**, **429** e gli altri status: una frase leggibile.
- **401, 403, 409, 419**: niente, li gestisce già Nova (login, pagina 403, modifica concorrente,
  sessione scaduta).

Il toast fisso di Nova resta: non si toglie senza patchare il vendor. Su un 500 quindi il codice
compare due volte, nel toast di Nova che sparisce e nel riquadro che resta.

## Ritrovare un errore dal codice

Con `APP_DEBUG` spento, un 500 su una richiesta `nova-api` risponde con il codice e lo scrive nel
contesto del log insieme all'eccezione:

```bash
grep 6584e936 storage/logs/*.log
```

Il codice c'è solo per le eccezioni che finiscono nel log: un `abort(500, '…')` o una risposta 500
costruita apposta tengono il proprio messaggio, perché Laravel non riporta le `HttpException` e il
codice non si ritroverebbe. Con `APP_DEBUG` acceso il codice non c'è: si vede l'eccezione.

## Come funziona

**Lo script** è `resources/js/nova-error-details.js`, registrato con `Nova::script` in
`WmPackageServiceProvider`, senza build. Sostituisce `Nova.request` con una funzione che avvolge
solo i `POST` verso `/nova-api/`, nelle due forme che Nova usa: `Nova.request().post(…)` dei form e
`Nova.request({ method: 'post', … })` delle Action. Login, two-factor e i tool su `/nova-vendor/`
non ci passano. Non è un interceptor di axios: l'interceptor di Nova lancia un `TypeError` quando la
risposta non arriva, e uno aggiunto dopo non saprebbe più URL e metodo.

**I testi** sono chiavi inglesi in `resources/lang/*.json`, elencate in `ErrorDetails::KEYS` e
passate al JavaScript con `Nova::translations()`: le traduzioni JSON del package non arrivano a
Nova da sole. Le chiavi dello script e quelle di `KEYS` vanno tenute allineate a mano.

**Il codice di riferimento** sta nel trait `Exceptions\ReferencesNovaServerErrors`. Lo usano due
handler, perché sulle rotte `nova-api` l'handler del package non risponde: a ogni `ServingNova`
`NovaApplicationServiceProvider::registerExceptionHandler()` lega `ExceptionHandler` a
`NovaExceptionHandler`. Il package registra in `register()` un `extend()` su `ExceptionHandler` che
sostituisce quello di Nova con `Exceptions\NovaHandler`, sottoclasse che ne tiene il
comportamento. Un extender resta valido dopo il `bind()` di Nova, e non dipende dall'ordine in cui
i provider registrano i listener di `ServingNova`.

Il codice entra nel contesto del log solo per le richieste `nova-api`: un worker di coda ha una
sola richiesta finta per tutta la vita del processo, e il codice sarebbe stato uguale per tutte
le eccezioni dei suoi job.

## Cosa controllare quando si aggiorna Nova

Lo script dipende da comportamenti interni di Nova che un aggiornamento può cambiare senza errori,
e allora il riquadro smette di comparire in silenzio:

- `Nova.request()` letto dall'oggetto globale a ogni chiamata, con un'istanza di axios nuova ogni
  volta;
- le due forme di chiamata di form e Action;
- il cambio di handler a ogni `ServingNova`.

Nessun test automatico copre lo script: dopo un aggiornamento si prova a mano un salvataggio con un
campo obbligatorio vuoto, un'Action con un campo obbligatorio vuoto e un 500 con `APP_DEBUG`
spento.

## Scartato

- **Un interceptor di axios** al posto del wrapper: non vede URL e metodo quando la risposta non
  arriva.
- **Una whitelist delle rotte** (update, attach, action…): si romperebbe al primo cambio di rotte
  di Nova; il filtro è `POST` più prefisso `/nova-api/`.
- **Una callback `renderable()`** per il codice sui 500: gira prima della conversione di
  validazione e autenticazione, e avrebbe trasformato in 500 anche i 422 e i 401.
- **Ribindare l'handler dentro `Nova::serving`**: il listener del package parte prima di quello
  del `NovaServiceProvider` dello shard, che lo sovrascriverebbe.
- **Il bottone azione di `toastedjs`** per chiudere il riquadro: accetta solo un testo; il
  riquadro è HTML proprio dentro il toast, con icone heroicons e stili inline, perché le classi
  Tailwind che Nova non usa vengono tolte dal purge.
