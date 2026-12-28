# wm-package — Note per Claude

## Regola che precede tutte le altre: un test può scrivere fuori da qui

**Un test che crea un'App con `native_app_deep_link_enabled = true` deve fakare `Bus` e il disco
`well_known_registry`**, altrimenti scrive per davvero sul registro SFTP condiviso: è un effetto
verso l'esterno che nessuno può annullare, ed è già successo (oc:8251).

Il database invece è al sicuro da entrambi i lati, e non serve disciplina per quello:
`phpunit.xml.dist` del package punta a `DB_DATABASE=wm_package`, e ogni shard punta al proprio DB
di test. Se un giorno crei un `phpunit.xml` locale nel package, ricordati che ha la precedenza sul
`.dist`: senza le righe `DB_*` la protezione sparisce. È già successo su uno shard, quando quelle
righe erano commentate, e il dev ha dovuto fare un restore del database di sviluppo (oc:8182).

## Cos'è questo repo

Package Laravel/Nova (`wm/wm-package`) condiviso dai progetti Webmapp, montato dai consumer come
repository locale via Composer. Fornisce modelli EC
e UGC, risorse e campi Nova, import da GeoHub/OSM, analytics PostHog e i domini opzionali.

`composer.json` dichiara PHP `>8.1`, `laravel/framework` `^10 || ^11 || ^12 || ^13`,
`laravel/nova` `^5.0`. Il DB è PostgreSQL con PostGIS. Il package non ha un ambiente proprio: si
sviluppa dentro il Docker dello shard in cui il submodule è montato. Quale sia lo shard corrente
lo dice `SHARD_NAME` nel suo `.env` (`config/wm-package.php`, fallback su `APP_NAME`).

**Il package è usato da più consumer con branch diversi.** Prima di dare per scontato che una
funzionalità esista ovunque, controlla: alcuni fix vivono solo su un branch cliente.

## Comandi

Tutto gira **dentro il container PHP dello shard** in cui il submodule è montato, da `wm-package/`.
Lo shard è quello di `SHARD_NAME`; il nome del suo container non si ricava dalla variabile (ogni
shard lo chiama a modo suo) e sta nel `CLAUDE.md` dello shard.

| Cosa | Comando |
|---|---|
| Entrare nel container | `docker exec -it <container-php-dello-shard> bash` |
| Test (vedi la regola in cima) | `composer test` → `vendor/bin/pest` |
| Test con coverage | `composer test-coverage` |
| PHPStan | `composer analyse` |
| Formattazione (Pint) | `composer format` — riformatta **tutto** il repo, vedi regole |
| Pint + PHPStan insieme | `composer lint` |
| Allineare le migration di un consumer | `php artisan wm-package:publish-missing-migrations --dry-run` |
| Ricompilare un campo Nova custom | `npm run prod` **dentro la cartella del campo** (`src/Nova/Fields/<Nome>/`), mai dalla root |

## Regole del repo

- **Una modifica che attraversa package e consumer si merge prima qui.** Il consumer poi bumpa il
  puntatore del submodule e applica la propria parte nello stesso commit. L'ordine invertito rompe
  cose che non sembrano collegate: su uno shard un `canSee()` che chiamava un metodo non ancora
  presente nel package ha tolto il menu Nova a tutti gli utenti di un ruolo. La regola speculare,
  vista dal lato dello shard, va nel `CLAUDE.md` di quello shard.

- **PHP minimo `>8.1`: mai `const` dentro un trait.** Le costanti nei trait esistono solo da 8.2 —
  su un consumer a 8.1 è un Fatal Error al primo autoload, non un bug silenzioso. Vanno sulla
  classe, che il trait referenzia con `self::`.
- **Le geometrie PostGIS passano sempre da SQL puro**, mai attraverso l'ORM: risalvare un modello
  geometrico via Eloquent fa transitare la geometria e la corrompe.
- **`composer format` (Pint) senza scope riformatta l'intero repo.** Controlla sempre
  `git status` dopo, e scarta i file fuori dal lavoro in corso.
- **Le traduzioni del package stanno in `resources/lang/*.json`**, non in `lang/`: scritte altrove
  vengono silenziosamente ignorate. I file PHP di traduzione (`validation.php`) stanno invece in
  `resources/lang-php/{locale}/`: messi in `resources/lang/` fanno vincere le voci JSON del package
  su quelle dello shard (oc:8773).
- **Ogni nuovo campo Nova custom con build CSS porta il proprio `postcss.config.js`**
  (`module.exports = {}`), altrimenti `npm run prod` risale alla root del consumer e fallisce con
  `ERR_REQUIRE_ESM`. Il `dist` è versionato: ricompilalo dalla sorgente e verifica che il diff non
  contenga prop spurie.
- **Prima di ogni bump del package nei consumer esegui la procedura migration**:
  [docs/howto/migration-wm-package.md](docs/howto/migration-wm-package.md). Gli stub della root
  sono obbligatori per ogni consumer; `vendor:publish` non pubblica quelli dei domini opzionali.
- **Se manca un endpoint o un helper, si estende il package**, non si costruisce un aggiramento
  nel consumer: il codice è nato per loro.
- **Documentazione, commenti e messaggi di commit in italiano**; i termini tecnici restano in
  inglese. Nomi di file, slug e identificatori seguono la stessa regola.

## Trappole

Ogni gruppo si carica da solo quando tocchi i file che lo riguardano — non pesa sulle
sessioni che lavorano altrove. Le due trappole con effetti irreversibili stanno invece in cima a
questo file, perché vanno lette sempre.

| Soggetto | Quando si applica | Regola |
|---|---|---|
| Modelli e persistenza | Tocchi modelli, trait, observer o enum del package | [.claude/rules/modelli.md](.claude/rules/modelli.md) |
| Nova | Tocchi Resource, campi, action o card Nova del package, o i suoi handler di eccezioni | [.claude/rules/nova.md](.claude/rules/nova.md) |
| Job, code e import | Tocchi job, comandi artisan, import o servizi del package | [.claude/rules/job-e-import.md](.claude/rules/job-e-import.md) |
| Test | Scrivi o modifichi un test del package | [.claude/rules/test.md](.claude/rules/test.md) |
| Build e frontend | Tocchi la build di un campo o di una card Nova custom (ogni cartella ha il proprio `webpack.mix.js` e `package.json`) | [.claude/rules/build.md](.claude/rules/build.md) |

## Conoscenza

| Argomento | Cosa copre | Pagina |
|---|---|---|
| Analytics PostHog | filtro shard, coerenza KPI/classifica, limiti di HogQL | [docs/knowledge/analytics-posthog.md](docs/knowledge/analytics-posthog.md) |
| Import GeoHub, OSM e tassonomie | le tre sorgenti, identifier, campi JSON, campi vuoti presi dai dati collegati di Geohub, quali media arrivano, cosa rilanciare dopo un reimport, pivot, transazioni | [docs/knowledge/import-geohub-e-taxonomy.md](docs/knowledge/import-geohub-e-taxonomy.md) |
| Campi Flexible e Translatable | `config_home`/`config_detail`, embed nel WYSIWYG | [docs/knowledge/campi-flexible-e-translatable.md](docs/knowledge/campi-flexible-e-translatable.md) |
| Autorizzazione e ruoli | ruolo per app (colonna `app_id` di spatie, chi restringe e chi no, letture senza contesto), policy, super-admin, impersonation, throttle login | [docs/knowledge/autorizzazione-e-ruoli.md](docs/knowledge/autorizzazione-e-ruoli.md) |
| App e `config.json` | theme, story share, preferiti, asset, filtro dei tipi di POI, immagine delle tassonomie nei caroselli della home e layout generati per famiglia | [docs/knowledge/configurazione-app-e-config-json.md](docs/knowledge/configurazione-app-e-config-json.md) |
| Link e QR code verso l'app | deep link su Track/Poi e well-known registry, link unico `/app/{id}/open` che porta allo store, all'app o alla webapp a seconda del dispositivo, perché niente Apache né universal link su iOS | [docs/knowledge/link-e-qr-code-verso-l-app.md](docs/knowledge/link-e-qr-code-verso-l-app.md) |
| Media, upload e avatar | validazione dei campi media, conversion avatar, didascalia/autore/credits delle foto (`ImageCredits`) | [docs/knowledge/media-e-avatar.md](docs/knowledge/media-e-avatar.md) |
| Layer e associazione contenuti | modalità auto/manuale, `poi_mode`, pivot `layerables` | [docs/knowledge/layer-e-associazione-contenuti.md](docs/knowledge/layer-e-associazione-contenuti.md) |
| Campi Nova custom e build | toolchain, Tailwind, componenti condivisi, `dist` | [docs/knowledge/campi-nova-custom-e-build.md](docs/knowledge/campi-nova-custom-e-build.md) |
| Domini opzionali | interruttore, stub, risorse Nova, Catasto Sentieri | [docs/knowledge/domini-opzionali.md](docs/knowledge/domini-opzionali.md) |
| Numerazione dei sentieri | come nasce il numero di un sentiero, perché quel criterio, cosa è stato scartato | [docs/knowledge/numerazione-dei-sentieri.md](docs/knowledge/numerazione-dei-sentieri.md) |
| Testare il package | i due `TestCase`, factory, isolamento verso l'esterno | [docs/knowledge/testare-il-package.md](docs/knowledge/testare-il-package.md) |
| Dati DEM e valori manuali | le quattro sorgenti, la precedenza, il DEM su sentiero e istanza, le unità | [docs/knowledge/dati-dem-e-valori-manuali.md](docs/knowledge/dati-dem-e-valori-manuali.md) |
| Località mostrate (`taxonomy_where`) | formato salvato, opzione "Località mostrate" per App, filtro in uscita, riallineamento, nomi delle where nelle 5 lingue | [docs/knowledge/localita-mostrate-taxonomy-where.md](docs/knowledge/localita-mostrate-taxonomy-where.md) |
| Mappa del Catasto Sentieri | cosa disegna il PHP e cosa il Vue, segnavia, profilo, ricarica dopo un'Action | [docs/knowledge/mappa-del-catasto-sentieri.md](docs/knowledge/mappa-del-catasto-sentieri.md) |
| Nome delle tracce nella ricerca | `name` italiano nell'indice per l'ordinamento, `name_translations` per la lingua, sostituzione nell'API, perché non `name` come oggetto | [docs/knowledge/nome-delle-tracce-nella-ricerca.md](docs/knowledge/nome-delle-tracce-nella-ricerca.md) |
| Chiavi di traduzione | chiave in inglese e testo italiano nella voce, voci condivise fra shard, cosa Nova traduce da sé | [docs/knowledge/8672-chiavi-di-traduzione-in-inglese-nel-catasto-sentieri-wm-package-e-in-forestas.md](docs/knowledge/8672-chiavi-di-traduzione-in-inglese-nel-catasto-sentieri-wm-package-e-in-forestas.md) |
| Pulizia GPS delle tracce UGC | quali punti si scartano (accuracy e distanza dal percorso), dove gira la pulizia, command per le tracce esistenti, perché niente filtro sui salti | [docs/knowledge/8719-pulizia-automatica-dei-punti-gps-errati-nelle-tracce-ugc.md](docs/knowledge/8719-pulizia-automatica-dei-punti-gps-errati-nelle-tracce-ugc.md) |
| Dati tecnici delle tracce UGC | `properties.stats`: distanza, dislivello e quote dal DEM, tempo totale ed effettivo, velocità media e massima sui punti tenuti; specifica che l'app replica e casi condivisi | [docs/knowledge/dati-tecnici-delle-tracce-ugc.md](docs/knowledge/dati-tecnici-delle-tracce-ugc.md) |
| Corrispondenza UGC track ↔ EC track | segmenti delle EC track percorsi da ogni UGC track, layer ricavati, parametri per App, quando si ricalcola, limite sui tratti dritti lunghi, perché niente `layer_id` sulle UGC track | [docs/knowledge/8773-associazione-delle-ugctrack-a-piu-cammini-tappe-invece-che-a-un-solo-layer.md](docs/knowledge/8773-associazione-delle-ugctrack-a-piu-cammini-tappe-invece-che-a-un-solo-layer.md) |
| Origine di una traccia UGC | registrata o importata: i tre indizi in cascata, chi li scrive, chi la usa, perché `distanceFilter` non vale più | [docs/knowledge/origine-delle-tracce-ugc.md](docs/knowledge/origine-delle-tracce-ugc.md) |
| Mappa della UGC track | traccia a misura fissa, solo tappe toccate, più larghe dove la traccia passa, segmenti alternati da lontano, tooltip con tutte le linee | [docs/knowledge/8776-mappa-della-ugc-track-in-nova-tracce-e-tappe-sovrapposte-leggibili.md](docs/knowledge/8776-mappa-della-ugc-track-in-nova-tracce-e-tappe-sovrapposte-leggibili.md) |
| Duplicati UGC e retry dell'app | store che aggiorna per uuid, foto deduplicate per sha256, command `wm:fix-duplicated-ugc` e archivio | [docs/knowledge/duplicati-ugc-e-retry-dell-app.md](docs/knowledge/duplicati-ugc-e-retry-dell-app.md) |
| Ricerca dei POI nell'app | `name` e `searchable` in `pois.geojson`, «POI Search In», quando si rigenera il file, perché come Geohub | [docs/knowledge/8677-nel-file-dei-poi-mancano-nome-e-testo-per-la-ricerca.md](docs/knowledge/8677-nel-file-dei-poi-mancano-nome-e-testo-per-la-ricerca.md) |
| Tassonomie al bump di uno shard | tre migration obbligatorie (senza, la scheda Layer va in errore), sezione «Filtri» al posto di «Activities», OR dentro una tassonomia e AND fra tassonomie, cosa controllare prima sul proprio repo | [docs/knowledge/8910-tassonomie-cosa-controllare-al-bump-dello-shard.md](docs/knowledge/8910-tassonomie-cosa-controllare-al-bump-dello-shard.md) |
| Bottone «Copia codice web component» | snippet `wm-layer-map` su Layer e EcTrack (con `track-id`), service condiviso, flag unico per l'App, select dei layer, punto di estensione `webComponentLayers()` per gli shard | [docs/knowledge/8944-copia-codice-web-component-sulla-detail-view-della-ectrack.md](docs/knowledge/8944-copia-codice-web-component-sulla-detail-view-della-ectrack.md) |
| Tassonomie nel dettaglio delle tracce e nei POI | `properties.taxonomies` di tracce e `pois.geojson`: fonti, tab come in Nova, zone filtrate, chiavi deprecate, nomi e tab in `LABELS` del `config.json`, quando si rigenerano file e config, identifier riservati | [docs/knowledge/tassonomie-nel-dettaglio-di-tracce-e-poi.md](docs/knowledge/tassonomie-nel-dettaglio-di-tracce-e-poi.md) |
| Aggiornare wm-package su osm2cai2 | cosa cambia per osm2cai2 al bump del submodule e cosa controllare prima del command dei duplicati | [docs/knowledge/aggiornare-wm-package-su-osm2cai2.md](docs/knowledge/aggiornare-wm-package-su-osm2cai2.md) |
| Versioni del JSON della traccia su wmfe | i due path e cosa contengono, `WMFE_TRACK_VERSIONS` e cosa succede se manca, come si aggiunge una versione nuova, perché la serializzazione passa dalla Resource | [docs/knowledge/8997-versioni-del-json-della-traccia-su-wmfe.md](docs/knowledge/8997-versioni-del-json-della-traccia-su-wmfe.md) |
| Operazioni del fascicolo e canale dell'ente | il package offre aprire, allegare, chiudere e leggere una domanda e lo shard monta il canale (rotte, client, middleware); perché lo schema dei campi è ridefinibile e perché il nome dello sportello non compare mai | [docs/knowledge/operazioni-del-fascicolo-e-canale-dell-ente.md](docs/knowledge/operazioni-del-fascicolo-e-canale-dell-ente.md) |
| Accendere una famiglia di tassonomia | come si accende sulle app senza staccare le altre: la regola dei `$ids` di `syncTaxonomiesForModel()` e i due errori opposti, uno dei quali stacca dodici famiglie | [docs/knowledge/installare-una-famiglia-di-tassonomia.md](docs/knowledge/installare-una-famiglia-di-tassonomia.md) |
| Data di non accessibilità su EcTrack | quando `EcTrack` scrive `not_accessible_updated_at`, `static::saving` per le sottoclassi, i percorsi che non la scrivono (saveQuietly, GeoHub, upload Excel di default) | [docs/knowledge/8981-data-di-non-accessibilita-su-ectrack.md](docs/knowledge/8981-data-di-non-accessibilita-su-ectrack.md) |
| Catene di job delle EcTrack | cosa accodano le catene di creazione, aggiornamento, DEM e inversione, la pubblicazione di ripiego quando un job fallisce, perché l'elevation chart è fuori dal flusso | [docs/knowledge/9050-modifiche-alle-tappe-salvate-in-nova-non-visibili-in-app.md](docs/knowledge/9050-modifiche-alle-tappe-salvate-in-nova-non-visibili-in-app.md) |
| Cosa si modifica di un'istanza in Nova | form di edit della `TrailApplication` in istruttoria: valori manuali DEM, Denominazione solo sulle istanze d'ufficio, geometria mai, nome delle istanze dello sportello solo dal canale, niente storico | [docs/knowledge/9180-denominazione-non-modificabile-in-istanza.md](docs/knowledge/9180-denominazione-non-modificabile-in-istanza.md) |
| Dettaglio degli errori di Nova | riquadro con i messaggi di un 422 (anche dentro un Flexible) e del 500 accanto al toast fisso, codice di riferimento nel log, perché due handler, cosa controllare quando si aggiorna Nova | [docs/knowledge/9181-dettaglio-degli-errori-di-nova.md](docs/knowledge/9181-dettaglio-degli-errori-di-nova.md) |
| Aggiungere un POI dalla mappa della traccia | pulsante di `EcTrackMap` e chi lo vede, collegamento alla traccia di partenza e come si spegne, colori dei POI dal poi type o da `POI_MAP_COLOR` (solo in Nova), icone nuove che non arrivano agli shard esistenti | [docs/knowledge/9231-avvisi-puntuali-sulla-mappa.md](docs/knowledge/9231-avvisi-puntuali-sulla-mappa.md) |

## Procedure

Per allineare le migration in un consumer:
[docs/howto/migration-wm-package.md](docs/howto/migration-wm-package.md).

Per attivare il Catasto Sentieri su uno shard: [docs/howto/attivare-catasto-sentieri.md](docs/howto/attivare-catasto-sentieri.md).

## Lavori senza una pagina dedicata

| Lavoro | Ticket | In breve |
|---|---|---|
| `withoutInternalConfigKeys()` — esclusione generica di chiavi interne da config.json/`layer()` | oc:8463 | Nuovo helper globale (`src/helpers.php`) + config `internal_attribute_keys` (vuota di default, popolata dal consumer, mai dal pacchetto): rimuove da un array `properties->attributes` le chiavi che un consumer dichiara riservate a uso interno, senza che wm-package ne conosca il significato. Applicato in due canali con nesting diverso: `AppConfigService::config_section_map()` (`$item['attributes']`, appiattito) e `AppController::layer()` (`$json['properties']['attributes']`, annidato). `docs/features/8463-routeshape-discontinuo-come-lineare/` |

## Convenzioni e documentazione

- `docs/resources/` — documentazione d'uso delle feature: `Analytics.md`, `TaxonomyWhere.md`,
  `TrailRegistry.md`, `OptionalDomains.md`, `Print.md` (stampa PDF delle schede: opzione dell'App, servizio
  mappe, cosa deve avere uno shard prima di accenderla).
- `docs/knowledge/` — perché funziona così e cosa è già stato provato, per argomento.
- `docs/howto/` — le procedure operative. I tre `docs/*_SETUP.md` (Mailpit, MinIO, Kibana) sono
  procedure di setup dell'ambiente: stessa natura, nome diverso per ragioni storiche.
- `docs/features/<slug>/` — la cartella di ogni lavoro: `overview.md`, `plan.md`, `notes.md`. È un
  diario, non una fotografia del risultato: **un fatto preso da lì non entra altrove senza essere
  verificato nel codice**. Durante il lavoro l'overview non si tocca e le decisioni si annotano in
  `notes.md`; alla chiusura `wm-plan` aggiorna l'overview copiando quelle voci. Dopo la chiusura
  non si riscrive più niente: si annota in fondo.

I ticket vivono su Orchestrator, formato `oc:<numero>`. Ogni documento in `docs/features/` inizia
con `> Ticket: oc:<ID>`; lo scope dei commit è `feat(oc:<ID>): …` / `fix(oc:<ID>): …`.
