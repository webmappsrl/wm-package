> Ticket: oc:9181
> Stato: chiusa il 2026-12-21 · approvata il 2026-12-21

# Update traccia: specificare info mancanti

## Cosa cambia

Quando un salvataggio o un'Action in Nova non riesce, l'utente vede, oltre al toast generico di
Nova, un messaggio che resta aperto finché non lo chiude e che dice cosa non va: l'elenco dei
messaggi di validazione per un 422 (anche quelli dentro un Flexible, con il campo e il blocco),
un errore del server con un codice di riferimento che si ritrova nel log, una richiesta rimasta
senza risposta, o un altro status con una frase leggibile. Vale per ogni Resource e ogni Action,
in ogni shard che monta il package.

## Perché

Il 17/12/2026 un operatore di Forestas, aggiornando una traccia, ha ricevuto solo
«There was a problem submitting the form.» senza capire cosa mancasse. Il problema non è il
singolo campo né la singola Resource: un errore così generico non permette a chi compila di
capire dove sta sbagliando, e non permette a noi di capire, dalla sua segnalazione, dov'è il
problema. Per questo il lavoro sta nel package, dove vale per tutte le Resource e tutti gli shard.

## Punto di partenza

- Il toast è fisso nel vendor: `vendor/laravel/nova/resources/js/mixins/HandlesFormRequest.js`
  mostra «There was a problem submitting the form.» per un 422, per un 500 e quando la risposta
  non arriva. Le Action mostrano «There was a problem executing the action.» per ogni 4xx
  (`composables/useActions.js`).
- Su un 500 Nova mostra in più il `message` della risposta (`bootstrap/axios.js`,
  `composables/useInteractsWithErrors.js`), che senza debug Laravel scrive sempre `Server Error`
  (`Illuminate/Foundation/Exceptions/Handler.php`). Nei log non c'è nulla che colleghi la
  segnalazione del cliente alla riga dell'eccezione, se non data e ora.
- I toast di Nova durano 6 secondi (`nova.js`, `duration: 6000`); la libreria permette un toast
  che resta finché non lo si chiude, come quello della sessione scaduta.
- Nel 422 Nova riceve già `errors` (chiave → messaggi), ma lo usa solo per il testo rosso sotto
  il campo e per colorare il Tab, e il Tab si colora solo se la chiave coincide esattamente con
  l'`attribute` di un suo campo (`fields/Form/TabsPanel.vue`).
- Per i campi di primo livello Nova mette già il nome del campo nei messaggi
  (`PerformsValidation.php`, `getValidationAttributeNames`). Per i sotto-campi di un Flexible
  `whitecube/nova-flexible-content` restituisce la chiave `<gruppo>__<attributo>` e mette nel
  testo il nome dell'attributo, non l'etichetta (`Http/TransformsFlexibleErrors.php`): per un
  Info Box senza voci il messaggio è «Il campo items è obbligatorio.», senza dire quale blocco.
- I form inviano il salvataggio con `Nova.request().post(…)` (`views/Update.vue`,
  `components/CreateForm.vue`, `views/Attach.vue`, `views/UpdateAttached.vue`), le Action con
  `Nova.request({ method: 'post', … })` (`composables/useActions.js`). `Nova.request()` è letto
  dall'oggetto globale a ogni chiamata e crea ogni volta un'istanza nuova di axios.
- Il package registra già uno script di override senza build:
  `resources/js/nova.js`, con `Nova::script('wm-nova-overrides', …)` in
  `WmPackageServiceProvider`.
- In oc:8247 si era concluso che il messaggio non si può personalizzare senza patchare il vendor
  (`docs/features/8247-validazione-dimensioni-icon-splash-upload/notes.md`): vero per il toast
  esistente, non per un messaggio aggiunto accanto.

## Requisiti

- <a id="r1"></a>**R1** — Un `POST` di Nova verso `/nova-api/` che riceve un 422 (create, update, attach, update degli attached) mostra, accanto al toast di Nova, l'elenco dei messaggi di validazione restituiti dal server, compresi quelli su chiavi che non corrispondono a nessun campo visibile. Un errore dentro un Flexible indica il campo e la posizione del blocco («Detail Blocks › blocco 2: …») quando si ricavano dal form aperto, altrimenti il testo del server così com'è.
  - Verifica: a mano — dev e Claude, 2026-12-21: update della EcTrack 776 in locale con App vuoto e due «Box Informativo» senza elementi; il riquadro elenca «Il campo App è obbligatorio.» e «Blocchi Dettaglio › blocco 1» e «blocco 2: Il campo items è obbligatorio.», niente salvato
- <a id="r2"></a>**R2** — Un'Action che riceve un 422 mostra lo stesso elenco.
  - Verifica: a mano — dev e Claude, 2026-12-21: Action «Scarica Tracce» (risposta `blob`) sulla EcTrack 776 con il formato vuoto; il riquadro dice «Il campo Formato è obbligatorio.», l'Action non parte
- <a id="r3"></a>**R3** — Sulle stesse richieste di [R1](#r1) e [R2](#r2), un 500 e una richiesta senza risposta mostrano un messaggio che distingue «errore del server» da «nessuna risposta», senza dettagli tecnici.
  - Verifica: a mano — dev e Claude, 2026-12-21: 500 vero in locale (attach di un POI con id `abc`, errore SQL in lettura) con il riquadro «Errore del server (500). Riprova tra poco.»; la mancata risposta solo simulata, con una richiesta verso `localhost:1`
- <a id="r4"></a>**R4** — Login, conferma della password, two-factor e ogni richiesta che non sia un `POST` verso `/nova-api/` (comprese quelle dei tool e dei campi custom su `/nova-vendor/`) restano come prima: nessun messaggio aggiunto.
  - Verifica: [resources/js/nova-error-details.js](../../../resources/js/nova-error-details.js) › `isTracked`
- <a id="r5"></a>**R5** — Il comportamento sta nel package, vale per tutte le Resource e tutti gli shard che lo montano, e non patcha il vendor di Nova.
  - Verifica: [src/WmPackageServiceProvider.php](../../../src/WmPackageServiceProvider.php) › `wm-nova-error-details`
- <a id="r6"></a>**R6** — I testi nuovi hanno la chiave in inglese e la voce in tutte le lingue del package (it, en, fr, es, de), e compaiono tradotti nella lingua dell'operatore.
  - Verifica: [NovaErrorDetailsTranslationsTest.php](../../../tests/Feature/Nova/NovaErrorDetailsTranslationsTest.php) › `has an entry for every error details key in every package locale`
- <a id="r8"></a>**R8** — Un 500 su una richiesta di Nova, dovuto a un'eccezione che finisce nel log, risponde con un `message` leggibile e tradotto che contiene un codice di riferimento; lo stesso codice è scritto nel log insieme all'eccezione, e il messaggio di [R3](#r3) lo mostra. Un 500 costruito di proposito con un proprio messaggio lo tiene.
  - Verifica: [NovaServerErrorReferenceTest.php](../../../tests/Feature/Nova/NovaServerErrorReferenceTest.php) › `keeps the reference code after Nova swaps the exception handler`
- <a id="r9"></a>**R9** — Il messaggio aggiunto resta visibile finché l'utente non lo chiude.
  - Verifica: a mano — dev e Claude, 2026-12-21: il riquadro resta dopo che il toast di Nova sparisce, e si chiude solo con un clic sull'icona ✕
- <a id="r10"></a>**R10** — Sulle stesse richieste di [R1](#r1) e [R2](#r2), gli status non coperti da [R1](#r1)–[R3](#r3) e non già gestiti da Nova (401, 403, 409, 419) mostrano una frase leggibile con lo status; il 413 ha una frase dedicata («il file caricato è troppo grande»).
  - Verifica: a mano — Claude, 2026-12-21: 413, 429, 504 e 400 simulati in Nova con un adapter axios finto, ciascuno con la sua frase; 409 senza riquadro
- <a id="r11"></a>**R11** — Un campo che Nova mostra come obbligatorio, e che il database non accetta vuoto, è validato dal server: lasciato vuoto dà un 422 con il suo messaggio e non un 500. La geometria di EcTrack ed EcPoi è obbligatoria in creazione; il nome dell'App e il `mode` della FeatureCollection sempre; il nome del Layer in almeno una lingua.
  - Verifica: [RequiredFieldsValidationTest.php](../../../tests/Feature/Nova/RequiredFieldsValidationTest.php) › `asks for the geometry when creating an ec track without it`

## Rischi

Superati durante il lavoro: la mancata risposta (si avvolge la chiamata, non si aggiunge un
interceptor), le Action con `responseType: 'blob'`, le traduzioni per il JavaScript di Nova
(`Nova::translations()`), Laravel 10 (nessuna facade `Context`), l'elenco troppo lungo (al massimo
otto righe).

Ancora aperti, ripresi nella pagina di conoscenza
`docs/knowledge/9181-dettaglio-degli-errori-di-nova.md`:

- **Il patch di `Nova.request` vale per tutto ciò che gira in Nova**: interviene solo sui `POST`
  verso `/nova-api/` ([R4](#r4)), e un suo errore non deve mai toccare la richiesta.
- **Dipendenza da un comportamento interno di Nova** (`Nova.request()` letto a ogni chiamata, le
  due forme di chiamata di form e Action, il cambio di handler a ogni `ServingNova`): un
  aggiornamento di Nova può cambiarlo senza errori. Lo copre la prova a mano nel browser.
- **Su un 500 il codice compare due volte**, nel toast di Nova che sparisce e nel riquadro che
  resta: voluto, perché il toast di Nova non si toglie senza patchare il vendor.
- **Un rollback costa un bump in ogni shard**, come ogni modifica del package; non ci sono
  migrazioni né API da riportare indietro.

## Out of scope

- Togliere o sostituire il toast fisso di Nova.
- Portare l'utente al campo in errore (aprire il Tab, scorrere la pagina, aprire un Panel chiuso).
- Validazione lato client prima del salvataggio.
- Mostrare il dettaglio tecnico di un 500.
- Correggere la causa dell'errore visto dal cliente il 17/12: se la si trova durante il lavoro,
  va in un ticket a parte.

## Moduli toccati

Tutti in `wm-package`:

- `resources/js/nova-error-details.js` — wrapper di `Nova.request` e riquadro con il dettaglio
- `src/Exceptions/ReferencesNovaServerErrors.php` — codice di riferimento sui 500 e nel log
- `src/Exceptions/Handler.php` — usa il trait
- `src/Exceptions/NovaHandler.php` — handler di Nova con il trait
- `src/Nova/ErrorDetails.php` — chiavi dei testi passate a Nova
- `src/Nova/Traits/MultiLinestringResourceTrait.php`, `src/Nova/Traits/PointResourceTrait.php`,
  `src/Nova/App.php`, `src/Nova/FeatureCollection.php`, `src/Nova/Layer.php` — regole sui campi
  obbligatori
- `src/Rules/AtLeastOneTranslation.php` — campo traducibile valorizzato in almeno una lingua
- `src/WmPackageServiceProvider.php` — script, traduzioni per Nova, sostituzione dell'handler di
  Nova
- `resources/lang/{it,en,fr,es,de}.json` — testi nuovi
- `tests/Feature/Nova/NovaServerErrorReferenceTest.php`,
  `tests/Feature/Nova/NovaErrorDetailsTranslationsTest.php`,
  `tests/Feature/Nova/RequiredFieldsValidationTest.php` (con il suo `<exclude>` in
  `phpunit.xml.dist`)
- `docs/features/9181-update-traccia-specificare-info-mancanti/` — overview, piano, note

In forestas solo il bump del puntatore di `wm-package`.
