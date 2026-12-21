# Cosa si modifica di un'istanza del Catasto in Nova

## Come funziona oggi

La Resource `TrailApplication` è descritta in
[docs/resources/TrailRegistry.md](../resources/TrailRegistry.md). Qui c'è solo cosa si modifica
dal form di edit, e perché.

- L'edit è aperto solo in istruttoria (`UnderReview`), a dominio acceso e ai ruoli di
  `TrailRegistryPolicy::allows()` (`authorizedToUpdate()`). Approvata, respinta o annullata,
  l'istanza è uno storico.
- `fieldsForUpdate()` contiene i nove valori manuali del tab DEM e, solo sulle istanze d'ufficio
  (`source = TrailApplication::SOURCE_OFFICE`), la Denominazione (`name`). Il Field della
  Denominazione è lo stesso del form di creazione (`designationField()`, `required|max:255`).
- La geometria non è mai nel form.
- Il nome di un'istanza dello sportello (`source = 'api'`) lo cambia solo il canale, con
  `PatchApplicationController`, e solo in `UnderCompilation`. Da Nova non si corregge.
- Il nome corretto si vede subito nel registro dei codici, che legge il nome dell'istanza finché
  non c'è un'EcTrack, e all'approvazione passa all'EcTrack. Dopo l'approvazione il nome si
  modifica sull'EcTrack.
- Non c'è uno storico: dopo una modifica il nome precedente e l'autore non restano da nessuna
  parte.

## Perché così

- **La Denominazione si modifica solo sulle istanze d'ufficio** (oc:9180): un'istanza `office`
  l'ha scritta l'operatore in Nova, e prima dell'approvazione non c'era modo di correggerne il
  nome. Il nome di un'istanza `api` fa parte della pratica dello sportello, come `reference`:
  correggerlo da Nova farebbe divergere i due fascicoli. Un'istanza `api` con il nome sbagliato in
  istruttoria si corregge dopo l'approvazione, sull'EcTrack.
- **La geometria resta fuori** (oc:8571, confermato in oc:9180): cambiarla può spostare l'istanza
  in un altro settore e quindi cambiare il prefisso del codice già riservato. Se servirà, è un
  lavoro a sé sulla riserva del codice.
- **Niente storico del nome** (oc:9180): non esiste per nessun campo dell'istanza, e introdurlo per
  correggere un nome sarebbe un'infrastruttura nuova.

## Come ci siamo arrivati

- **Form di edit con i soli valori manuali DEM** (oc:8571, superato da oc:9180): il form era stato
  ristretto ai nove Field `properties->manual_data->*` per non esporre i campi `dem_data`. Il nome
  era rimasto fuori come effetto collaterale, non per una scelta di dominio, e Forestas non poteva
  correggere la Denominazione delle istanze che aveva inserito.
