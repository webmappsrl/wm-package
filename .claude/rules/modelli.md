---
paths:
  - "src/Models/**"
  - "src/Traits/**"
  - "src/Observers/**"
  - "src/Enums/**"
---

# Trappole: modelli e persistenza

Si applica quando tocchi modelli, trait, observer o enum del package.

- `HasPackageFactory` risolve la factory con `get_called_class()`: un modello figlio in un altro
  namespace (es. `App\Models\UgcPoi`) cerca la factory nel **proprio** namespace e `::factory()`
  non funziona. Va sovrascritto `newFactory()` nel figlio.
- `identifier` **non è in `$fillable`** di `TaxonomyWhere`: passarlo nell'array del costruttore lo
  scarta in silenzio e l'observer lo rigenera. Va assegnato dopo il costruttore, prima di
  `save()` (oc:8469).
- `$model->name` su un modello con Spatie `HasTranslations` restituisce **sempre** una stringa per
  la locale corrente, mai l'array: per tutte le traduzioni serve `getTranslations('name')`
  (oc:8241).
- `getTranslation('name', $locale)` può restituire stringa **vuota**, non `null`: serve una cascade
  `it → en → locale` con `empty()`, non un `??` (oc:7648).
- Mai `env()` diretto in un modello, sempre `config()`: con il config caching in produzione
  `env()` torna `null` (oc:8251).
- `env('X', 22)` restituisce una **stringa** appena la chiave è valorizzata in `.env` — il default
  int vale solo a chiave assente. Dove serve un `int`, il cast è esplicito (oc:8251).
- `env()` è risolto una volta all'avvio: nessun fallback pre-calcolato in un file di config se i
  test sovrascrivono a runtime con `config([...])` (oc:8464).
- `EcPoi` non ha il trait `Searchable`, a differenza di `EcTrack`: per reindicizzarlo si dispatcha
  `BuildAppPoisGeojsonJob`, non `->searchable()` (oc:8043).
- `scopeByWhereProperty()` fa early return **senza condizioni** quando `taxonomy_where` è vuoto:
  chi lo usa da solo ottiene tutti i modelli dell'app, non zero (oc:8140).
- Un consumer non può registrare un observer **prima** di quello del package: serve
  `Event::listen('eloquent.deleting: ...')` (oc:8180).
- Assegnare una **stringa** a un attributo Spatie `HasTranslations` la salva sotto la lingua di
  `app.locale`: con `app.locale = en` un nome italiano diventa `en`. Si passa sempre l'array per
  lingua (`['it' => $nome]`) (oc:8588).
- Assegnare `[]` a un attributo tradotto salva nella colonna il testo `"[]"`, non `"{}"`: chi
  legge la colonna in SQL deve trattare `NULL`, `''`, `'[]'` e `'{}'` come vuoti (oc:8588).
- Non mettere un oggetto in `name` (o in un altro campo già dichiarato testo) in
  `EcTrack::toSearchableArray()`: gli indici esistenti lo rifiutano e, con `scout.queue` a `false`, il
  salvataggio della traccia in Nova va in errore fino a `scout:import` — per un dato nuovo si
  aggiunge un campo, come `name_translations` (oc:8681).
- «Reindicizza Scout» (`ReindexAppScoutAction`) riscrive i documenti nell'indice esistente con
  `searchable()` e non applica un mapping cambiato: per cambiare il tipo di un campo serve
  `scout:import`, che crea un indice nuovo e sposta l'alias (oc:8681).
- `GeometryModel::getMorphClass()` salva il tipo come `App\Models\<Classe>`: dove lo shard non ha
  quella classe, un media su un model senza alias nella `morphMap` di `WmPackageServiceProvider` fa
  morire `MediaObserver::creating()` con «Class not found», un `Error` che il suo `catch (\Exception)`
  non prende. Fra le tassonomie l'alias c'è solo per `TaxonomyActivity`: per dare un media a un'altra
  aggiungi il suo, ma non dove uno shard ha una propria classe con quel nome (camminiditalia ha
  `App\Models\TaxonomyPoiType`) (oc:9080).
- `EcTrackObserver` ha `$afterCommit = true`: dentro una transazione, cioè in ogni salvataggio da
  Nova, anche `saving()` gira **dopo** il commit. Un attributo cambiato lì non arriva nel database
  (oggi succede a `properties.name` e `properties.searchable`), e un'eccezione lì arriva a dati già
  salvati e impedisce a `updated()` di accodare la pubblicazione. Ciò che va salvato si mette in
  `static::saving()` nel modello, come `EcTrack::refreshNotAccessibleUpdatedAt()`. Un test che salva
  fuori da una transazione non se ne accorge: usa `DB::transaction(fn () => $track->save())`
  (oc:8680).
- **Un ruolo e un permesso diretto si scrivono dai metodi di `User`, mai dalla relazione.**
  `roles()->sync()`, `->attach()`, `permissions()->attach()` scrivono in `model_has_roles` e
  `model_has_permissions` senza passare dal punto in cui si decide l'app, e la colonna `app_id`
  è obbligatoria: il risultato è un errore SQL, non un dato sbagliato in silenzio. Usa
  `assignRole`, `removeRole`, `syncRoles`, `givePermissionTo`, `revokePermissionTo`, che
  l'app la mettono (oc:9209). Lo stesso vale per chi legge: `hasRole()` e `can()` fuori da
  una richiesta HTTP rispondono «su almeno un'app», mentre per un record preciso serve
  `canEditApp($appId, $permission)`.
