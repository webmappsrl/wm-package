> Ticket: oc:9129
> Overview approvata il 2026-12-11 · impronta `e3cd947d62d788430d7fa53a9cc35b03d2b7a183`

# Notes — Segnalazioni nel wm-package (da Sardegna Sentieri)

## Modifiche ai requisiti

- **[R9](overview.md#r9) — posizione nel menu e visibilità** (richiesta del dev, 2026-12-11).
  Effetto: la voce «Segnalazioni» va dopo POI e tracce UGC; la Resource non si vede affatto (menu,
  index, detail view) quando non c'è un'App che le ha accese; il gestore di un'App la vede solo se
  le segnalazioni sono accese su una sua App, e vede solo quelle delle sue App accese. Sostituisce
  il controllo su `hasUgcEnabled()` copiato da `UgcPoiPolicy`. Il Validator è escluso (decisione
  del dev: le segnalazioni non hanno niente da validare e contengono dati personali). Testo nuovo
  per intero:

  > In Nova le segnalazioni stanno nel menu UGC, dopo POI e tracce, in sola lettura: nessuna
  > creazione né modifica, nessuno stato di lavorazione. L'Administrator le vede solo se almeno
  > un'App ha le segnalazioni accese; il Validator non le vede; il gestore di un'App (Editor) le vede solo se sono
  > accese su una delle sue App, e solo quelle delle sue App con le segnalazioni accese. Solo
  > l'Administrator può cancellare una segnalazione, e la cancellazione porta via anche i suoi
  > allegati. Si filtrano per App e per sentiero, mostrano contenuto, schema usato, sentiero,
  > utente e allegati, e la detail view dell'utente elenca le sue segnalazioni.

- **[R1](overview.md#r1) — il booleano esce in `OPTIONS`, non in `APP`** (richiesta del dev, 2026-12-14).
  Effetto: i client leggono l'interruttore da `OPTIONS.reports_enabled`; lo schema resta in
  `APP.report_form`. Testo nuovo per intero:

  > Ogni App ha uno schema delle segnalazioni, nello stesso formato degli acquisition form, e un
  > booleano che accende le segnalazioni, nel tab `frontend` della Resource `App`, spento di default.
  > Il booleano compare nel `config.json` dell'App in `OPTIONS.reports_enabled`, sempre, vero o falso;
  > lo schema compare in `APP.report_form` solo quando il booleano è acceso.

- **[R4](overview.md#r4) — contenuto qualsiasi, checkbox e limiti per campo** (richieste del dev,
  2026-12-14). Effetto: il campo collegato non è più solo una EcTrack ma un contenuto del `model`
  dichiarato nello schema (alias della config), al massimo uno per form; si aggiunge il tipo
  `checkbox`, che con `required` rifiuta l'invio senza spunta. Testo nuovo per intero:

  > L'API valida il contenuto rispetto allo schema dell'App: campi obbligatori, valori delle select,
  > checkbox obbligatorie spuntate, contenuto collegato esistente fra quelli del `model` dichiarato e,
  > quando il modello ha `app_id`, della stessa App, allegati ammessi solo se lo schema ha un campo
  > file e nei limiti di [R7](overview.md#r7). Un contenuto non coerente riceve 422 con l'elenco dei campi
  > sbagliati e non viene salvato.

- **[R6](overview.md#r6) — relazione polimorfica** (richiesta del dev, 2026-12-14). Effetto: al posto
  di `ec_track_id` le colonne `reportable_type` e `reportable_id`, senza chiave esterna; il
  riferimento si azzera alla cancellazione del contenuto con il trait `HasReports`. Testo nuovo per
  intero:

  > Il contenuto scelto nel form, quando lo schema ha un campo `reportable` e la persona ne sceglie
  > uno, è anche una relazione polimorfica della segnalazione con quel contenuto (EcTrack o EcPoi):
  > dalla detail view della EcTrack e del EcPoi si vedono le loro segnalazioni, e in Nova si filtra
  > per sentiero. Se il contenuto viene cancellato dal modello, la segnalazione resta, senza
  > riferimento.

- **[R7](overview.md#r7) — limiti dichiarabili per campo** (decisione del dev, 2026-12-14). Effetto: un
  campo `file` può restringere estensioni, numero e peso dei file entro il tetto della config. Testo
  nuovo per intero:

  > Lo schema può avere un campo per gli allegati, facoltativo: file e foto inviati con la
  > segnalazione restano legati a lei e si aprono da Nova. Sono ammessi solo immagini (`jpg`, `jpeg`,
  > `png`, `gif`, `webp`, `heic`), `pdf`, `gpx` e `kml`, al massimo 20 MB per file e 5 file per
  > segnalazione. Un campo `file` può dichiarare `accept`, `max_files` e `max_size_kb` più stretti di
  > questi valori, mai più larghi. Gli allegati vanno sullo stesso disco delle foto degli UGC.

## Divergenze dal piano, task per task

- **Tutti i task — nomi.** Su richiesta del dev (2026-12-11) la funzionalità non si chiama «UGC
  report»: tabella `reports`, modello `Report`, Resource Nova `Report` (uriKey `reports`), rotta
  `POST api/app/{app}/reports` (`reports.store`), relazioni `reports()`, `ReportService`,
  `ReportUserObserver`, `ReportPolicy`, filtri `Report*Filter`, test in `tests/Feature/Report/`. Il
  piano usa ancora i nomi `UgcReport`/`ugc_reports`. La voce di menu resta per ora nella sezione
  `UGC` (non è detto che resti lì).
- **Task 3 — tipi degli allegati.** `extensions:` al posto di `mimes:`: `mimes` deduce il tipo dal
  contenuto e scarterebbe `gpx` e `kml`, che risultano XML generico. In più ogni file viene letto
  con `finfo`: rifiutati `text/html`, `image/svg+xml`, `application/x-*`, e le estensioni immagine
  devono contenere un'immagine. Tutti i consumer sono su Laravel ≥ 11, dove `extensions` esiste.
- **Task 4 — allegati.** Il file salvato prende nome e content type dall'estensione validata, mai
  da quelli del client. `media.user_id` resta sempre null (l'autore si legge da `reports.user_id`): l'observer dei
  media metteva il proprietario dell'App, che con la FK `ON DELETE CASCADE` avrebbe portato via gli
  allegati alla cancellazione di quell'utente. La rotta pubblica `GET media/{media}` risponde 404
  sugli allegati delle segnalazioni, come già per `TrailApplication`.

## Bug trovati

- **Preesistente, fuori dal ticket.** `MediaController::destroy` (rotta `media/delete/{media}`)
  ignora il valore restituito da `validateUser()` (`src/Http/Controllers/Controller.php:94-101`):
  il 403 non arriva mai, e qualunque utente autenticato può cancellare qualunque media, compresi
  gli allegati delle segnalazioni.

## Decisioni

### 2026-12-11 — Autenticazione: token di client server più `auth:api`
Il server WordPress verifica il CAPTCHA e chiama con il token; app e web app loggate con il JWT.
- **Scartato:** rotta aperta con throttle (il CAPTCHA di WordPress si aggirerebbe chiamando l'API
  direttamente); verifica del CAPTCHA in Laravel (chiavi da gestire per shard o per App, decisione
  del dev di restare su token e JWT).

### 2026-12-11 — Interruttore per App, non dominio opzionale
Booleano nel tab `frontend` dell'App; tabella nel package base.
- **Scartato:** dominio opzionale per shard (il dev vuole accendere le segnalazioni per App).

### 2026-12-11 — Email: campo a nome fisso `email` nello schema, solo `user_id` sulla tabella
- **Scartato:** colonna `email` copiata dal contenuto (non serve se il nome è fisso); relazione
  `hasMany` sull'email senza `user_id` (l'utente che cambia email perderebbe le segnalazioni).

### 2026-12-11 — Allegati sullo stesso disco delle foto UGC (bucket pubblico `wmfe`)
- **Scartato:** disco privato con URL temporanei, per ora: si segue la strada degli UGC e si
  chiede a Bonfanti (vedi Follow-up).

- **Campo `ec_track`: qualunque traccia dell'App** (dev, 2026-12-14). Lo schema non dichiara
  restrizioni per tassonomia o layer; il server valida solo che sia una EcTrack della stessa App,
  l'eventuale filtro (es. sentieri contro itinerari) lo fa il client. Scartata: restrizione nello
  schema, aggiungibile più avanti senza rompere gli schemi esistenti.

- **Campo `file`: `accept`, `max_files`, `max_size_kb` dichiarabili nello schema** (dev,
  2026-12-14), solo più stretti della config `wm-package.reports`, che resta il tetto: Nova rifiuta
  uno schema che lo supera, e all'invio vale comunque il minimo fra campo e config. Il controllo del
  contenuto confronta il MIME reale con le estensioni effettive del campo. Scartata: limiti solo
  nella config, che i client non vedono.

- **Segnalazione polimorfica** (2026-12-14, richiesta del dev). Al posto di `ec_track_id` le colonne
  `reportable_type` e `reportable_id`: una segnalazione può riferirsi a qualunque contenuto. Il campo
  dello schema diventa `type: "reportable"` con `model`, un alias della mappa
  `wm-package.reports.reportable_models` (`ec_track`, `ec_poi`): il client non manda mai un nome di
  classe. Ogni form ha al massimo un campo `reportable` (decisione del dev). Scartato: un campo con più
  modelli ammessi e il tipo scelto dal client. Senza FK, il riferimento si azzera alla cancellazione
  del contenuto con il trait `HasReports` ([R6](overview.md#r6)), e il reset di forestas svuota `reports` in modo esplicito.

- **`reports_enabled` nel `config.json` sta in `OPTIONS`, non in `APP`** (2026-12-14, richiesta del dev).
  `APP.report_form` resta in `APP`, accanto agli acquisition form. Il nome della chiave resta
  `reports_enabled`, in snake_case come `ec_pdf_enabled`.

- **Tipo di campo `checkbox`** (2026-12-14, decisione del dev). Serve al consenso alla privacy del form
  di Sardegna Sentieri: con `required: true` il server rifiuta l'invio senza spunta, e il consenso resta
  salvato nel contenuto della segnalazione insieme allo schema. Chiave facoltativa `url` per il link alla
  pagina della privacy. Scartato: lasciare la checkbox al solo client, che non lascia traccia del consenso.

- **Elenco dei contenuti per il campo `reportable`** (2026-12-14, decisione del dev). Nessuna rotta nuova
  nel package: i client riempiono la select con gli strumenti che hanno già (WordPress con l'indice
  Elasticsearch delle tracce). Scartato: una rotta `reportables/{model}` per App.

- **Chiave `filter` sul campo `reportable`** (2026-12-14, proposta di Rubens per il form del sito,
  approvata dal dev). `{"taxonomy": …, "terms": [...]}` limita i contenuti ammessi a quelli con almeno
  uno dei termini. `taxonomy` si risolve prima fra le tassonomie con tabella propria
  (`legacy_taxonomies`: `activities`, `poi_types`), poi fra le famiglie di `taxonomy_terms`. Si
  discosta di proposito da `depends_on`, che per le prime usa `legacy`: il dev vuole una sola chiave
  nel JSON. Scartato: le due forme di `depends_on`. Per l'app serviranno un componente per il tipo
  `reportable` (oggi `wm-form` gestisce solo text, textarea, select, selectNearLayer) e un filtro per
  famiglia nell'API di ricerca, che oggi filtra solo wheres, activities e layers: lavori a parte.
- **Due tabelle per segnalazioni e recensioni** (2026-12-14, decisione del dev su parere del
  consulente). Le recensioni avranno una tabella `reviews` propria, con un motore dei form comune da
  estrarre nel loro ticket: sono pubbliche e moderate, le segnalazioni private. Scartato: una tabella
  con il tipo.

## Follow-up

- Correggere `MediaController::destroy` (vedi «Bug trovati»): ticket a parte.
- Il throttle `30,1` della rotta conta per IP prima dell'autenticazione: tutte le segnalazioni che
  passano dal server WordPress condividono un solo contatore da 30 al minuto. Con i volumi di oggi
  (81 segnalazioni in tre anni su Drupal) non conta.

- Chiedere a Bonfanti se gli allegati delle segnalazioni debbano stare su un disco privato invece
  che nel bucket pubblico `wmfe`.
- Portare a Bonfanti il testo privacy del webform Drupal («nessun dato sarà conservato sui sistemi
  di Forestas») rispetto ai dati che ora restano su un server Webmapp.
- Recensioni (`valutazione_sentiero`, 524 su Drupal): secondo passo, tabella polimorfa o seconda
  tabella.
- Import delle 81 segnalazioni storiche dal Drupal: ticket a parte, `la_tua_email` → `email`, da
  conciliare con la regola sui dati personali di `webform_submission*` in forestas.
