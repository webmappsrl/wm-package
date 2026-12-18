# Segnalazioni degli utenti

> Ticket: oc:9129

Le segnalazioni sono i messaggi che un utente invia da un form dell'App: un testo, un contatto, a
volte un contenuto (un sentiero, un POI) e degli allegati. Il package le salva e le mostra in Nova, in sola lettura.
Questa pagina serve a chi monta il package in uno shard e a chi chiama l'API dal frontend o dal
sito WordPress.

## Cosa sono e dove stanno

Stanno nel package base, non in un dominio opzionale: l'interruttore è per App.

| Pezzo | Dove |
|---|---|
| Tabella | `reports` (`app_id`, `reportable_type`, `reportable_id`, `user_id`, `form_id`, `form_schema`, `data`) |
| Modello | `Wm\WmPackage\Models\Report` (media library, collection `default`) |
| Resource Nova | `Wm\WmPackage\Nova\Report` (uriKey `reports`) |
| Rotta | `POST api/app/{app}/reports`, nome `reports.store` |
| Codice | `ReportController`, `StoreReportRequest`, `Services/Report/ReportService`, `Services/Report/ReportFormRules`, `Services/Report/ReportableFilter`, `Rules/ReportFormSchema`, `ReportUserObserver`, `ReportPolicy`, `ReportAppFilter`, `ReportEcTrackFilter`, `ReportFormFilter` |
| Relazioni | `reports()` su `App` e `User`; `reports()` polimorfica (trait `HasReports`) su `EcTrack` e `EcPoi`; `reportable()` (MorphTo) su `Report` |

`form_schema` è una copia del solo form usato per validare quella segnalazione: se lo schema
dell'App cambia dopo, le segnalazioni già salvate non cambiano. Se si cancella l'App, le sue
segnalazioni vanno con lei.

### Il contenuto segnalato

Il riferimento al contenuto è polimorfico: `reportable_type` (il `getMorphClass()` del modello, per
le tracce `App\Models\EcTrack`) e `reportable_id`, con un indice composto e **senza FK**, perché
una FK non può puntare a più tabelle. Quando il contenuto viene cancellato, il trait `HasReports`
del modello azzera i due campi delle sue segnalazioni con un solo UPDATE all'evento `deleted`: la
segnalazione resta. Il boot del trait gira anche per le sottoclassi dello shard
(`App\Models\EcTrack`). Se si cancella l'utente, `user_id` va a null per la FK.

I modelli che una segnalazione può riferire stanno in `config('wm-package.reports.reportable_models')`,
una mappa alias → classe:

| Alias | Modello |
|---|---|
| `ec_track` | `null` di default, che `Report::reportableModels()` sostituisce con `config('wm-package.ec_track_model')`: salvataggio, validazione e filtro Nova leggono la stessa classe anche se `ec_track_model` cambia a runtime |
| `ec_poi` | `Wm\WmPackage\Models\EcPoi` (stessa tabella e stesso tipo polimorfico della sottoclasse di uno shard) |

Il client non manda mai un nome di classe: lo schema sceglie il modello con l'alias. Lo schema
rifiuta un alias la cui classe non esiste o non è un modello Eloquent (`Report::reportableModelFor()`):
l'errore arriva a chi salva il form in Nova, non all'utente che invia la segnalazione. Un modello
aggiunto alla mappa deve usare il trait `HasReports`, altrimenti alla sua cancellazione il
riferimento resta appeso.

### Migrazioni da pubblicare

Due stub della root, quindi obbligatori per ogni consumer:

- `zz_2026_12_11_000001_create_reports_table.php.stub` crea la tabella, con un indice su
  `lower(data->>'email')` per l'aggancio degli utenti;
- `zz_2026_12_11_000002_add_report_form_to_apps_table.php.stub` aggiunge `apps.report_form`
  (text, nullable).

Dopo il bump del package si segue [migration-wm-package.md](../howto/migration-wm-package.md):
`publish-missing-migrations --dry-run`, poi `publish-missing-migrations` se esce 1, poi `migrate`.
Gli stub controllano `hasTable` e `hasColumn`, quindi si possono rilanciare.

## Accenderle su un'App

1. Nel tab `frontend` della Resource `App`: booleano **Reports enabled**
   (`properties->reports_enabled`, default spento).
2. Nel tab `acquisition_form`: campo **Report form** (colonna `report_form`), un JSON validato da
   `ReportFormSchema`. Vuoto = nessun form.

Lo schema è un array di form, come gli acquisition form:

```json
[
  {
    "id": "segnalazione",
    "label": {"it": "Segnala un problema", "en": "Report a problem"},
    "fields": [
      {"name": "email", "type": "email", "required": true, "label": {"it": "La tua email"}},
      {"name": "sentiero", "type": "reportable", "model": "ec_track", "label": {"it": "Sentiero"}},
      {"name": "tipo", "type": "select", "label": {"it": "Tipo"},
       "values": [{"value": "frana", "label": {"it": "Frana"}}]},
      {"name": "messaggio", "type": "textarea", "required": true, "label": {"it": "Messaggio"}},
      {"name": "foto", "type": "file", "label": {"it": "Foto"}},
      {"name": "privacy", "type": "checkbox", "required": true,
       "label": {"it": "Ho letto l'informativa sulla privacy"},
       "url": {"it": "https://example.org/privacy", "en": "https://example.org/en/privacy"}}
    ]
  }
]
```

Ogni form ha `id` (stringa) e `fields` (lista). La `label` è un oggetto tradotto per lingua:
`ReportFormSchema` non la controlla, la usa Nova per mostrare le etichette (lingua corrente, poi
italiano, poi la prima disponibile). Ogni campo ha `name` e `type`. I tipi ammessi sono sette:

| Tipo | Valore inviato | Regole di validazione |
|---|---|---|
| `text` | stringa | `string`, massimo 255 caratteri |
| `textarea` | stringa | `string`, massimo 10000 caratteri |
| `email` | stringa | `email` |
| `select` | uno dei `value` di `values` | `in` sui `value`; `values` obbligatorio: una lista non vuota di oggetti con la chiave `value` scalare (`["frana"]` è rifiutato al salvataggio in Nova) |
| `reportable` | id di un record del modello indicato da `model` | `integer`, esiste nella tabella del modello (es. `ec_tracks`, `ec_pois`), con `app_id` uguale a quello dell'App se la tabella ha `app_id`; `model` obbligatorio, un alias di `reportable_models`; con `filter`, il record deve avere uno dei termini (vedi «Il filtro di un campo `reportable`») |
| `file` | uno o più file | vedi «Allegati» |
| `checkbox` | la spunta: `1`, `true`, `on`, `yes` (spuntato) o `0`, `false`, `off`, `no`, oppure niente (non spuntato) | con `required: true` è `accepted`: senza spunta 422; senza `required` accetta solo i valori elencati. Salvato sempre come booleano |

`required: true` rende il campo obbligatorio, altrimenti è `nullable`. Un nome di campo fuori dallo
schema in `data` o `files` viene rifiutato (`OnlyAllowedKeys`).

Il `name` di un campo diventa una chiave della richiesta (`data[<name>]`, `files[<name>][]`): può
contenere solo lettere, cifre, `-` e `_`, e non può ripetersi nello stesso form. Altrimenti il
Report form non si salva.

**Regola del campo `email`.** È l'unico campo che la segnalazione tratta in modo speciale: serve a
legarla a un utente. Per questo `type: email` è ammesso solo se `name: email`, e `name: email` solo
se `type: email`; altrimenti il Report form non si salva.

**Il campo `checkbox`.** Serve per esempio al consenso privacy: con `required: true` la
segnalazione senza spunta viene rifiutata con 422. La chiave facoltativa `url`, ammessa solo sui
campi `checkbox`, è il link alla pagina da leggere: una stringa o un oggetto lingua → stringa,
ogni valore un URL valido con schema `http` o `https` (`javascript:`, `mailto:` e simili sono
rifiutati); altrimenti il Report form non si salva. Il valore viene salvato in
`data` **sempre come booleano**, anche quando il campo non è arrivato (false): il contenuto dice
così se l'utente ha spuntato o no, ed è la prova del consenso dato. In Nova il contenuto mostra
«Sì» o «No».

**Regola del campo `reportable`.** Un form ne ha **al massimo uno**, così la segnalazione riferisce
un solo contenuto (form diversi possono riferire modelli diversi). La chiave `model` è obbligatoria
e deve essere un alias di `reportable_models`; è ammessa solo sui campi `reportable`. Il valore
inviato è l'id; vuoto o assente, la segnalazione ha `reportable_type` e `reportable_id` null.

### Il filtro di un campo `reportable`

La chiave facoltativa `filter`, ammessa solo sui campi `reportable`, limita i contenuti sceglibili
a quelli che hanno certi termini di una tassonomia:

```json
{"name": "track", "type": "reportable", "model": "ec_track",
 "filter": {"taxonomy": "route-type", "terms": ["route-type-trail"]}}
{"name": "track", "type": "reportable", "model": "ec_track",
 "filter": {"taxonomy": "activities", "terms": ["hiking", "trekking"]}}
```

`filter` è un oggetto con **solo** `taxonomy` (stringa) e `terms` (lista non vuota di stringhe,
gli `identifier` dei termini). `taxonomy` si risolve così (`Services/Report/ReportableFilter`):

1. se è una `key` di `config('wm-package.legacy_taxonomies')` (oggi `activities` e `poi_types`), è
   la tassonomia storica: i termini sono le righe del suo `model` (`taxonomy_activities`,
   `taxonomy_poi_types`) e la relazione è quella dichiarata nella sua `relation`
   (`taxonomyActivities()`, `taxonomyPoiTypes()`). Se la voce ha `models`, il modello del campo
   deve esserci, come per i campi Nova: `poi_types` vale solo per `ec_poi`;
2. altrimenti è una famiglia di `taxonomy_terms` (riga radice, `parent_id` null, con
   quell'`identifier`): la relazione è `taxonomyTerms()` e i `terms` devono essere figli diretti
   della famiglia (la gerarchia è a due livelli). Un termine di un'altra famiglia, o la famiglia
   stessa, è rifiutato.

Il Report form non si salva se `taxonomy` non si risolve, se è insieme una chiave storica e una
famiglia (ambiguo), se il modello del campo non ha la relazione, o se un termine non appartiene
alla tassonomia: il messaggio, nelle cinque lingue, nomina il campo e i termini sbagliati.
Lo schema verifica solo che la famiglia esista: non controlla che sia accesa sull'App né che il suo
ambito `models` sul pivot con l'App comprenda il modello del campo. Una famiglia spenta, o accesa
solo per i POI su un campo `ec_track`, passa il salvataggio e poi fa rifiutare ogni invio, perché
nessun contenuto ha quei termini.

All'invio il contenuto scelto deve avere **almeno uno** dei `terms` (OR), altrimenti 422 sul campo
(`data.<name>`). Senza `filter` non cambia niente. Un campo vuoto resta ammesso, se non è
`required`. Se il filtro smette di risolversi dopo il salvataggio dello schema (config o
tassonomie cambiate), il campo non accetta più nessun valore, come un `model` che non porta più a
un modello.

La forma si discosta **di proposito** da `depends_on` delle tassonomie, che distingue
`{"taxonomy": …}` da `{"legacy": …}`: qui la chiave è sempre `taxonomy`, e chi scrive il form non
deve sapere dove vive la tassonomia. Il prezzo è un nome che potrebbe valere per entrambe le parti:
`poi_types` non può essere l'identifier di una famiglia (il trattino basso è fuori dal formato di
`TaxonomyTerm::TAXONOMY_IDENTIFIER_FORMAT`), `activities` sì, e in quel caso lo schema rifiuta il
filtro come ambiguo.

`filter` arriva così com'è in `APP.report_form` del `config.json`: l'App può usarlo per proporre
solo i contenuti ammessi.

### Il `config.json`

`AppConfigService` scrive sempre `OPTIONS.reports_enabled` (booleano, accanto a `ec_pdf_enabled`).
`APP.report_form` c'è solo se le segnalazioni sono accese e lo schema non è vuoto.

## L'API

`POST api/app/{app}/reports`, con `{app}` l'id dell'App. Richiesta `multipart/form-data`:

| Parte | Contenuto |
|---|---|
| `form_id` | l'`id` del form dello schema (obbligatorio) |
| `data[<name>]` | valore di ogni campo non file |
| `files[<name>][]` | uno o più file per ogni campo `file` |

```bash
curl -X POST "https://<shard>/api/app/<app_id>/reports" \
  -H "Authorization: Bearer <token>" \
  -F "form_id=segnalazione" \
  -F "data[email]=utente@example.org" \
  -F "data[messaggio]=Albero caduto sul sentiero" \
  -F "data[sentiero]=<id della EcTrack>" \
  -F "files[foto][]=@foto.jpg"
```

### Autenticazione

Il middleware `AuthenticateReportClient` accetta:

1. il token del client server come `Authorization: Bearer`: è il valore di
   `WM_REPORTS_CLIENT_TOKEN` (`config('wm-package.reports.client_token')`), confrontato con
   `hash_equals`. È pensato per il server WordPress, che verifica il CAPTCHA e poi chiama l'API.
   La richiesta non ha utente;
2. un JWT valido (guard `auth:api`): la richiesta ha l'utente del token. Il JWT funziona anche
   dove `WM_REPORTS_CLIENT_TOKEN` non è configurato (con il token vuoto il confronto non scatta
   mai).

Altrimenti 401.

### Risposte

| Codice | Quando |
|---|---|
| 201 | salvata; corpo `{"id": <id della segnalazione>}` |
| 401 | né token del client né JWT validi |
| 404 | App inesistente o id non numerico (`app/abc/reports`), App con le segnalazioni spente o `report_form` vuoto, oppure `form_id` non presente nello schema |
| 422 | `form_id` mancante su un'App con le segnalazioni accese (con le segnalazioni spente la risposta è 404 anche senza `form_id`), o dati e allegati che non rispettano lo schema |
| 429 | più di 30 richieste al minuto |

Il throttle è `throttle:30,1`, per IP e prima dell'autenticazione: tutte le richieste che passano
dal server WordPress condividono un solo contatore.

### Limiti dichiarabili da un campo `file`

Un campo `file` può dichiarare tre chiavi facoltative; senza, valgono i valori della config.

| Chiave | Valore | Effetto |
|---|---|---|
| `accept` | array non vuoto di estensioni minuscole, ciascuna in `allowed_extensions` | sostituisce l'elenco delle estensioni ammesse per quel campo (anche per il controllo `finfo`) |
| `max_files` | intero da 1 a `max_files` della config | numero massimo di file di quel campo |
| `max_size_kb` | intero da 1 a `max_file_kb` della config | peso massimo di ogni file di quel campo |

La config resta il tetto: uno schema non può allargarla, e un valore fuori tetto o un'estensione
non ammessa fa rifiutare il Report form in Nova. Le tre chiavi sono ammesse solo sui campi `file`.
Il limite totale di file per segnalazione (`max_files` della config) resta invariato. Le chiavi
escono da sole in `APP.report_form` del `config.json`.

### Allegati

Valori in `config('wm-package.reports')`:

- estensioni: `jpg`, `jpeg`, `png`, `gif`, `webp`, `heic`, `pdf`, `gpx`, `kml`
  (`allowed_extensions`);
- peso massimo di un file: 20480 KB (`max_file_kb`);
- al massimo 5 file per segnalazione, in tutti i campi `file` (`max_files`): il limite somma i
  file di tutti i campi, oltre è 422 su `files`.

La validazione usa `extensions:` e non `mimes:`: `mimes` deduce il tipo dal contenuto e
scarterebbe `gpx` e `kml`, che risultano XML generico. In più ogni file viene letto con `finfo` sul
contenuto reale: sono rifiutati `text/html`, `image/svg+xml` e `application/x-*`, e un file con
estensione immagine deve contenere un'immagine (per `heic` è tollerato
`application/octet-stream`, che `finfo` a volte risponde).

Il file salvato prende **nome e content type dall'estensione validata**, mai da quelli del client:
il nome è il nome originale ripulito (`Str::slug`, al massimo 100 caratteri) più l'estensione; il
content type viene da `ReportService::CONTENT_TYPES`. Il campo di provenienza resta nella custom
property `field` del media. Se il salvataggio fallisce a metà, la transazione toglie le righe e il
service toglie dal disco i file già scritti.

## L'utente

- Con il **JWT** la segnalazione ha `user_id` dell'utente del token.
- Con il **token del client** il service cerca l'utente con la stessa email del campo `email`,
  senza distinzione di maiuscole; se non c'è, `user_id` resta null.
- L'email viene salvata **in minuscolo** e senza spazi ai bordi.
- **Aggancio automatico:** quando nasce un utente, `ReportUserObserver::created` lega a lui tutte
  le segnalazioni senza utente con la sua email (`ReportService::linkUsersByEmail`).

## In Nova

- **Menu.** La Resource la registra il package (`Nova::resources`): gli shard non devono
  dichiararla. La voce viene iniettata oggi nella sezione di menu `UGC`: se lo shard ha una sua
  `MenuSection::make('UGC', ...)` il package la riempie, con la voce in coda, dopo POI e tracce
  (`injectMenuSectionItems(..., append: true)`); altrimenti ne aggiunge una. Non è detto che resti
  lì. La voce si vede solo a chi `ReportPolicy` concede `viewAny`.
- **Sola lettura.** `ReportPolicy` nega a tutti `create`, `update`, `restore` e `forceDelete`,
  Administrator compreso.
- **Cancellazione.** Solo l'Administrator. Nova cancella dal modello, quindi il media library
  toglie anche i file degli allegati.
- **Detail view.** Mostra il contenuto leggibile (etichetta e valore di ogni campo dello schema,
  con il link al contenuto segnalato e agli allegati), gli allegati, i dati inviati e lo schema
  usato, come JSON. Il campo «Reported content» mostra tipo (etichetta della Resource) e nome del
  contenuto con il link alla scheda, o un trattino se il riferimento è stato azzerato. Non è un
  `MorphTo` di Nova: il tipo salvato si risolve con la `morphMap` nel modello del package, che su uno
  shard non ha una Resource registrata.
- La Resource del link è `App\Nova\<Classe>` se esiste, altrimenti `Wm\WmPackage\Nova\<Classe>`.
- **Filtri** nell'index: `ReportAppFilter` (per App) e `ReportEcTrackFilter` (per sentiero, con le
  sole EcTrack che hanno almeno una segnalazione: `reportable_type` uguale al tipo della traccia e
  `reportable_id`). Non c'è un filtro per POI.
- **Form.** Un `report_form` può avere più form (sentieri, itinerari, cammini): il campo «Form»
  mostra la `label` tradotta del form presa dall'istantanea `form_schema` della segnalazione (lingua
  corrente, poi italiano, poi la prima), o il `form_id` se la label manca. Il filtro
  `ReportFormFilter` offre i `form_id` delle segnalazioni che l'utente può vedere, con la label
  della segnalazione più recente di ogni form (se due form hanno la stessa label, si aggiunge il
  `form_id` fra parentesi), e filtra su `form_id`. Dopo un cambio di label il filtro mostra quella
  nuova anche per le segnalazioni vecchie, mentre la colonna mostra per ogni riga la label della sua
  istantanea. **Colonna nell'index e filtro compaiono solo
  con almeno due `form_id` distinti** fra le segnalazioni visibili all'utente: con uno solo non
  distinguono niente. Il conteggio si fa una volta per richiesta (memorizzato negli attributi
  della richiesta), non per riga. Nella detail view il campo c'è sempre: non costa niente e dice da
  quale form arriva la segnalazione anche quando oggi ce n'è uno solo.
- **Liste nelle detail view** della Resource utente (`AbstractUserResource`, campo `HasMany`
  «Reports») e di `EcTrack` ed `EcPoi` (campo `MorphMany`, collassata di default).

### Chi vede cosa

La regola dipende dall'interruttore `reports_enabled` delle App, letto in `properties` con
`where('properties->reports_enabled', true)`:

| Ruolo | Vede |
|---|---|
| Administrator | le segnalazioni di ogni App, ma solo se almeno un'App ha le segnalazioni accese: altrimenti la Resource non compare (niente voce di menu, niente index) |
| Editor | solo se ha almeno un'App sua (`apps.user_id`) con le segnalazioni accese, e solo le segnalazioni di quelle App |
| Validator e altri ruoli | niente: non c'è niente da validare e le segnalazioni contengono dati personali |

`ReportPolicy::readableAppIds()` è l'unico punto della regola: lo usano `viewAny` e `view`,
l'`indexQuery` della Resource (quindi anche le liste nelle detail view di utente e sentiero) e le
opzioni dei tre filtri.

## Privacy

- Gli allegati stanno sul **disco di default dei media** (`wmfe`, pubblico), come le foto degli
  UGC. È un punto aperto, da chiarire: va deciso se debbano stare su un disco privato.
- Sono **esclusi dalla rotta pubblica** `GET media/{media}` (`MediaController::show`): per i media
  di una `Report` risponde 404, come per le istanze del Catasto.
- `media.user_id` è sempre null: la FK `media.user_id` cancella in cascata, e un autore sul media
  porterebbe via gli allegati (lasciando i file orfani nel bucket) alla cancellazione di
  quell'utente. L'autore si legge da `reports.user_id`.

## Trappole

- **Un `TRUNCATE` o un DELETE in SQL dei contenuti non tocca `reports`**: il riferimento è senza FK
  e l'azzeramento lo fa il trait `HasReports` all'evento Eloquent `deleted`, che SQL diretto non
  scatena. Le segnalazioni restano con un `reportable_id` che non punta più a niente, o peggio a un
  contenuto nuovo con lo stesso id dopo un `RESTART IDENTITY`. Chi svuota le tabelle dei contenuti
  deve decidere cosa fare delle segnalazioni: su forestas il reset notturno le svuota con
  `TRUNCATE TABLE reports RESTART IDENTITY`, dopo aver cancellato i loro allegati (le righe `media`
  sono polimorfiche e il `TRUNCATE` non le toglierebbe).
- **Senza le due migrazioni le segnalazioni restano spente in silenzio, non si rompe altro**: il
  trait `HasReports` (evento `deleted` di `EcTrack`, sottoclassi comprese, e `EcPoi`) e
  `ReportUserObserver` (creazione di un utente) toccano `reports` solo se la tabella esiste
  (`Report::tableExists()`); la Resource Nova dell'App mostra il campo «Report form» solo se
  esiste la colonna `apps.report_form` (`Report::formColumnExists()`). Uno shard che aggiorna il
  package senza pubblicare e lanciare gli stub `zz_2026_12_11_000001_create_reports_table` e
  `zz_2026_12_11_000002_add_report_form_to_apps_table` può quindi registrare utenti, cancellare
  tracce e POI e salvare le App. L'esito del controllo è memorizzato per processo: un worker
  avviato prima della migrazione la vede solo dopo il riavvio (al deploy i worker ripartono).
  Le migrazioni restano obbligatorie per ogni consumer: la Resource «Reports» nel menu interroga
  la tabella senza controllo.
- **L'observer è registrato sia su `Wm\WmPackage\Models\User` sia sul modello di
  `config('auth.providers.users.model')`**, se è una sottoclasse diversa: un evento Eloquent porta
  il nome della classe istanziata, e il signup dell'App (`POST api/auth/signup`), `AuthController` e
  l'import da GeoHub creano il modello del package, mentre Nova crea quello dello shard (forestas:
  `App\Models\User`). Se le due classi coincidono, anche tramite `class_alias`, la registrazione è
  una sola; l'observer è comunque idempotente, perché lega solo le segnalazioni ancora senza utente.
- **Una Resource `App\Nova\Report` nello shard avrebbe lo stesso uriKey `reports`** di quella del
  package: se lo shard ha una `App\Nova\Report`, il package non registra la propria né la voce di
  menu (`packageRegistersReportResource()`), e tocca allo shard registrarla e metterla nel menu.
  Per le relazioni, invece, la Resource usa `App\Nova\App`, `App\Nova\<Classe>` del contenuto
  segnalato e `App\Nova\User` se esistono (`shardResource()`).
- **`MediaController::destroy` non controlla davvero il proprietario** (bug preesistente, ticket a
  parte): un utente autenticato potrebbe cancellare anche gli allegati delle segnalazioni.
