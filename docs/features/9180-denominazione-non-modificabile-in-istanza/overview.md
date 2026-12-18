> Ticket: oc:9180
> Stato: chiusa il 2026-12-18 · approvata il 2026-12-18

# Denominazione non modificabile in istanza

## Cosa cambia

Nel form di edit della Resource Nova `TrailApplication`, un'istanza d'ufficio (`source = office`)
in istruttoria (`UnderReview`) mostra anche il campo **Denominazione** (`name`), oltre ai nove
valori manuali del tab DEM. Chi gestisce il Catasto (i ruoli che già oggi possono modificare i
valori manuali DEM) può correggerne il nome prima dell'approvazione. Le istanze arrivate dallo sportello (`source = api`) e quelle chiuse
restano come sono.

## Perché

Forestas crea le istanze d'ufficio dal form di creazione di Nova, che chiede Denominazione e
geometria. Se il nome è sbagliato, prima dell'approvazione non c'è modo di correggerlo: il bottone
di edit c'è, ma il form non contiene la Denominazione. Dopo l'approvazione invece il nome si
modifica, ma sull'EcTrack creata dall'istanza. La richiesta del cliente: «Nelle istanze inserite da
Forestas dovrebbe essere modificabile anche prima dell'approvazione».

Il nome non è stato escluso dal form per una scelta di dominio. Con oc:8571 il form di edit è stato
ristretto ai valori manuali per non esporre i campi `dem_data`, e il `name` modificabile compare
nelle note di quel lavoro solo come effetto collaterale da evitare
(`docs/features/8571-il-dichiarato-dal-sus-accanto-al-calcolato-dal-dem-sull-istanza/notes.md`). Il
divieto motivato riguarda la geometria, che può cambiare settore e prefisso del codice riservato:
il nome non tocca né l'uno né l'altro.

## Punto di partenza

- `src/TrailRegistry/Nova/TrailApplication.php`:
  - `authorizedToUpdate()` concede l'edit solo con il dominio acceso, ai ruoli di
    `TrailRegistryPolicy::allows()` e con stato `UnderReview`;
  - `fieldsForUpdate()` restituisce solo `manualDemFields()`, i nove Field
    `properties->manual_data->*`;
  - `Text::make(__('Designation'), 'name')` oggi compare solo in `fieldsForCreate()`, con
    `rules('required', 'max:255')`, e in `summaryFields()` (index e detail view);
  - `beforeCreate()` scrive `source = 'office'` sulle istanze nate in Nova.
- Le istanze `api` cambiano nome solo via `PatchApplicationController`, e solo in
  `UnderCompilation`.
- `TrailRegistryCode` legge il nome dell'istanza quando non c'è ancora un'EcTrack
  (`src/TrailRegistry/Models/TrailRegistryCode.php`); all'approvazione `TrailRegistryService` crea
  l'EcTrack con il `name` dell'istanza.
- Il test `il form di modifica contiene solo i nove valori manuali`
  (`tests/Feature/TrailRegistry/TrailApplicationDemTabTest.php`) fissa il form di edit attuale.
- Il Catasto Sentieri oggi è acceso solo su Forestas.

## Requisiti

- <a id="r1"></a>**R1** — Il form di edit di un'istanza `office` in `UnderReview` contiene la
  Denominazione, con il valore attuale e le stesse regole del form di creazione (obbligatoria,
  massimo 255 caratteri), insieme ai nove valori manuali DEM.
  - Verifica: [TrailApplicationDemTabTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationDemTabTest.php) › `il form di modifica di un istanza d ufficio contiene la denominazione e i nove valori manuali`
  - Verifica: a mano — dev, 2026-12-18: rinomina provata dal form di edit di un'istanza d'ufficio
- <a id="r2"></a>**R2** — Salvare il form di edit di un'istanza `office` cambia `name` e lascia
  identica la geometria; i valori manuali DEM si salvano come prima.
  - Verifica: [TrailRegistryAccessHttpTest.php](../../../tests/Feature/TrailRegistry/TrailRegistryAccessHttpTest.php) › `un Editor rinomina un istanza d ufficio in istruttoria e la geometria non cambia`
  - Verifica: [TrailRegistryAccessHttpTest.php](../../../tests/Feature/TrailRegistry/TrailRegistryAccessHttpTest.php) › `la denominazione di un istanza d ufficio e obbligatoria e lunga al massimo 255 caratteri`
- <a id="r3"></a>**R3** — Il form di edit di un'istanza `api` in `UnderReview` resta quello di
  oggi: solo i nove valori manuali DEM, nessuna Denominazione.
  - Verifica: [TrailApplicationDemTabTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationDemTabTest.php) › `il form di modifica di un istanza dello sportello contiene solo i nove valori manuali`
  - Verifica: [TrailRegistryAccessHttpTest.php](../../../tests/Feature/TrailRegistry/TrailRegistryAccessHttpTest.php) › `il nome di un istanza dello sportello non cambia dal form di Nova`
- <a id="r4"></a>**R4** — Le istanze approvate, respinte e annullate restano non modificabili da
  Nova, di qualunque `source`.
  - Verifica: [TrailRegistryAccessHttpTest.php](../../../tests/Feature/TrailRegistry/TrailRegistryAccessHttpTest.php) › `un Editor non puo modificare un istanza d ufficio approvata`
  - Verifica: [TrailApplicationDemTabTest.php](../../../tests/Feature/TrailRegistry/TrailApplicationDemTabTest.php) › `si modifica solo in istruttoria`
- <a id="r5"></a>**R5** — Dopo la modifica, il codice riservato nel registro mostra il nome nuovo, e
  all'approvazione l'EcTrack nasce con il nome nuovo.
  - Verifica: [ApproveTrailApplicationTest.php](../../../tests/Feature/TrailRegistry/ApproveTrailApplicationTest.php) › `dopo una rinomina il registro mostra il nome nuovo e l EcTrack nasce con quello`

## Rischi

- **La prova a mano su forestas.dev** lascia un'istanza che non si può cancellare
  (`authorizedToDelete()` è sempre `false`) e un codice riservato nel registro: si usa una
  Denominazione riconoscibile («TEST oc:9180») e alla fine l'istanza si respinge. Si fa dopo il
  merge del package: è nel «Follow-up» di [notes.md](notes.md#follow-up).

## Out of scope

- La geometria modificabile in istruttoria: tocca la riserva del codice e richiede un ticket a sé.
- Uno storico delle modifiche del nome (valore precedente, autore): oggi non esiste per nessun
  campo dell'istanza.
- Le API del canale, `PatchApplicationController` compreso.

## Moduli toccati

- wm-package: `src/TrailRegistry/Models/TrailApplication.php`
- wm-package: `src/TrailRegistry/Nova/TrailApplication.php`
- wm-package: `docs/resources/TrailRegistry.md`
- wm-package: `tests/Feature/TrailRegistry/TrailApplicationDemTabTest.php`,
  `tests/Feature/TrailRegistry/TrailRegistryAccessHttpTest.php`,
  `tests/Feature/TrailRegistry/ApproveTrailApplicationTest.php`
- wm-package: `docs/features/9180-denominazione-non-modificabile-in-istanza/`
- wm-package: `docs/knowledge/9180-denominazione-non-modificabile-in-istanza.md` e la sua riga in
  `CLAUDE.md`
- forestas: solo il puntatore del submodule `wm-package`, dopo il merge del package
