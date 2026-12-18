> Ticket: oc:9129
> Stato: approvata il 2026-12-11

# Segnalazioni nel wm-package (da Sardegna Sentieri)

## Cosa cambia

Il package riceve e conserva le segnalazioni degli utenti: un testo libero sul sentiero, con i
campi che ogni App decide nel proprio schema, eventuali allegati e, se c'è, il legame con
l'utente Laravel che l'ha scritta. Ogni App accende le segnalazioni con un booleano e ne definisce
lo schema, che i client leggono dal `config.json`. Un client server con token, o un utente
autenticato, invia la segnalazione a un'API che la valida rispetto allo schema dell'App e la
salva insieme a una copia dello schema usato. In Nova le segnalazioni si leggono sotto UGC, dalla
detail view dell'utente e da quella della EcTrack.

## Perché

Il Drupal di Sardegna Sentieri, su Acquia, verrà spento; oggi raccoglie le segnalazioni con un
webform e le mostra solo nella sua dashboard. Allo scrum del 2026-12-11 Bonfanti ha deciso di
portare la funzionalità nel wm-package e non nello shard, perché serve anche a Maphub e alla web
app: «Quindi la risposta esatta è che va nel WM package». Il sito WordPress (parte di Garofalo,
fuori da questo ticket) mostrerà il form leggendo lo schema da Laravel, così un cambio dello schema
non richiede codice su WordPress. Si parte dalle segnalazioni; le recensioni vengono dopo.

## Punto di partenza

- Nel package e nello shard non esiste nessun modello, tabella, rotta o Resource per le
  segnalazioni. Gli «avvisi» di forestas sono un'altra cosa: il flag `properties->not_accessible`
  delle EcTrack.
- Gli schemi dei form UGC sono colonne dell'App, `poi_acquisition_form` e `track_acquisition_form`
  (Resource `App`, tab `acquisition_form`), in un formato Webmapp: un array di form con `id`,
  `label` tradotta e `fields` (`name`, `type`, `required`, `label`, `values`…). Non è lo standard
  JSON Schema. Finiscono nel `config.json` sotto `APP` (`AppConfigService`).
- Un UGC salva solo i valori del form in `properties.form`, con l'`id` del form, senza lo schema
  (`GeometryModel`). Il contenuto non viene validato contro lo schema e nel `composer.json` non c'è
  una libreria JSON Schema: se lo schema cambia, i dati vecchi non gli corrispondono più.
- Gli UGC hanno `user_id` obbligatorio e stanno dietro `auth:api`; le sole rotte pubbliche del
  package sono login e signup. `EnsureExportToken` è il precedente di un token di client server
  letto dalla config dello shard (403 se non configurato, 401 se sbagliato).
- Il tab `frontend` della Resource `App` (`app_tab()`) contiene booleani salvati in `properties`,
  per esempio `properties->show_favorites`.
- Il webform `segnalazione` del Drupal ha 81 submission (dal 2023-03-22 al 2026-12-08) e questi
  campi, tutti facoltativi: sentiero (select dei nodi `sentiero`), comune o zona di provenienza,
  nome o nickname, email, testo della segnalazione, file multipli. Nessuna posizione GPS.

## Requisiti

- <a id="r1"></a>**R1** — Ogni App ha uno schema delle segnalazioni, nello stesso formato degli
  acquisition form, e un booleano che accende le segnalazioni, nel tab `frontend` della Resource
  `App`, spento di default. Il booleano compare nel `config.json` dell'App sotto `APP`; lo schema
  compare lì solo quando il booleano è acceso.
- <a id="r2"></a>**R2** — Il salvataggio dello schema in Nova rifiuta, con un messaggio chiaro, uno
  schema in cui un campo di tipo `email` non si chiama `email`, o un campo `email` non è di tipo
  `email`. Il campo email resta facoltativo: uno schema può non averlo.
- <a id="r3"></a>**R3** — Un'API riceve una segnalazione per un'App. Accetta due modi di
  autenticazione: il token di client server configurato nello shard, o un utente autenticato con
  `auth:api`; un utente con un JWT valido è accettato anche se lo shard non ha configurato il
  token. Se nessuno dei due vale risponde 401. La rotta ha un throttle. Un'App con le segnalazioni
  spente o senza schema non accetta segnalazioni.
- <a id="r4"></a>**R4** — L'API valida il contenuto rispetto allo schema dell'App: campi
  obbligatori, valori delle select, sentiero esistente fra le EcTrack della stessa App, allegati
  ammessi solo se lo schema ha un campo file e nei limiti di [R7](#r7). Un contenuto non coerente riceve 422 con l'elenco dei campi sbagliati e
  non viene salvato.
- <a id="r5"></a>**R5** — Ogni segnalazione salva il contenuto e una copia dello schema con cui è
  stata validata. Un cambio successivo dello schema dell'App non modifica né invalida le
  segnalazioni già salvate.
- <a id="r6"></a>**R6** — Il sentiero scelto nel form, quando lo schema ha la select dei sentieri e
  la persona ne sceglie uno, è anche una relazione della segnalazione con la EcTrack: dalla detail
  view della EcTrack si vedono le sue segnalazioni, e in Nova si filtra per sentiero. Se la
  EcTrack viene cancellata, la segnalazione resta, senza sentiero.
- <a id="r7"></a>**R7** — Lo schema può avere un campo per gli allegati, facoltativo: file e foto
  inviati con la segnalazione restano legati a lei e si aprono da Nova. Sono ammessi solo immagini
  (`jpg`, `jpeg`, `png`, `gif`, `webp`, `heic`), `pdf`, `gpx` e `kml`, al massimo 20 MB per file e
  5 file per segnalazione. Gli allegati vanno sullo stesso disco delle foto degli UGC.
- <a id="r8"></a>**R8** — Legame con l'utente: se la segnalazione arriva con `auth:api` è
  dell'utente autenticato; altrimenti, se il campo `email` corrisponde (senza distinzione di
  maiuscole) a un utente esistente, è di quell'utente. Se nessun utente corrisponde la segnalazione
  resta senza utente, e nessun utente viene creato. Quando poi un utente nasce con quella email, da
  qualunque percorso passi dal modello `User` (signup, Nova, import), le sue segnalazioni senza
  utente gli vengono associate.
- <a id="r9"></a>**R9** — In Nova le segnalazioni stanno nel menu UGC, in sola lettura: nessuna
  creazione né modifica, nessuno stato di lavorazione. Solo l'Administrator può cancellare una
  segnalazione, e la cancellazione porta via anche i suoi allegati. Si filtrano per App e per
  sentiero, mostrano contenuto, schema usato, sentiero, utente e allegati, e la detail view
  dell'utente elenca le sue segnalazioni.
- <a id="r10"></a>**R10** — Le segnalazioni stanno nel package base, non in un dominio opzionale:
  la migrazione è uno stub della root, che ogni consumer pubblica al bump, e la tabella esiste su
  tutti gli shard. L'interruttore è solo per App ([R1](#r1)).

## Rischi

- **Ogni consumer deve pubblicare la migrazione al bump** ([R10](#r10)): uno shard che aggiorna il
  package senza pubblicarla ha la Resource nel menu e una tabella che non esiste. Mitigazione: la
  procedura `docs/howto/migration-wm-package.md` e il gate `publish-missing-migrations` in CI
  degli shard che lo hanno.
- **Lo schema è scritto a mano in Nova**: un nome sbagliato del campo email romperebbe il legame
  con l'utente senza errori. Mitigazione: [R2](#r2).
- **Dati personali in una tabella nuova**: email, nome e allegati di chi scrive. Il testo privacy
  del webform Drupal dice che nessun dato sarà conservato sui sistemi di Forestas; con questo
  lavoro i dati restano su un server Webmapp. Da segnalare a Bonfanti, non lo risolve il codice.
  La cancellazione dell'Administrator ([R9](#r9)) è il percorso per una richiesta di rimozione.
- **Allegati nel bucket pubblico**: come le foto degli UGC, gli allegati vanno sul disco di
  default dei media, `wmfe`, il bucket del frontend. Si segue la strada degli UGC; se gli allegati
  delle segnalazioni debbano stare su un disco privato va chiesto a Bonfanti.
- **Il ramo `auth:api` non ha CAPTCHA**: chi si registra ottiene un JWT e può inviare segnalazioni.
  Mitigazione: il throttle della rotta ([R3](#r3)) e i limiti sugli allegati ([R7](#r7)).

## Out of scope

- Le recensioni (`valutazione_sentiero` sul Drupal): secondo passo, con una tabella polimorfa o una
  seconda tabella, da decidere allora.
- La parte WordPress: il form, il CAPTCHA e la sua verifica, la chiamata all'API.
- L'import delle 81 segnalazioni storiche dal Drupal: ticket a parte, che dovrà mappare
  `la_tua_email` su `email` e fare i conti con la regola sui dati personali del webform.
- Stati di lavorazione, notifiche email e risposte a chi ha scritto.
- Una history degli schemi, e lo spostamento degli acquisition form UGC in una tabella propria.
- La posizione geografica della segnalazione.

## Moduli toccati

Previsti, tutti in `wm-package/`:

- migrazione stub della root per la tabella delle segnalazioni;
- modello della segnalazione, con relazioni verso App, EcTrack, User e media;
- colonna dello schema sull'App, booleano in `properties`, `AppConfigService` per il `config.json`;
- validazione dello schema delle segnalazioni nella Resource `App`;
- rotta API, controller, FormRequest con le regole costruite dallo schema, middleware del token;
- listener sulla creazione dell'utente;
- Resource Nova della segnalazione nel menu UGC, campi sulle Resource `User` ed `EcTrack`;
- `config/wm-package.php` per il token, `resources/lang/*.json` per le etichette;
- test in `tests/Feature/`.
