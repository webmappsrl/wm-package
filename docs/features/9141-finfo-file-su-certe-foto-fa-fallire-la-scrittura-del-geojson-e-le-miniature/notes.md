> Ticket: oc:9141
> Overview approvata il 2026-12-16 · impronta `cc946f0ab25cb1353cdc03fd1439d07e46936ca2`

# Notes — finfo_file() su certe foto fa fallire la scrittura del GeoJSON e le miniature

## Modifiche ai requisiti

## Divergenze dal piano, task per task

### Task 1: `FinfoTolerantFileManipulator` e registrazione nel container

- **Precondizione del test.** Il piano diceva `@finfo_file()` più `error_get_last()`: sotto il
  gestore di Laravel, attivo nei test, `error_get_last()` resta `null` e tutti i test venivano
  saltati. La precondizione installa invece un gestore temporaneo che cattura il messaggio, e
  salta con il motivo se il warning non arriva.
- **`return $this` invece di `return parent::performConversions(...)`.** PHPStan segnalava il tipo
  di ritorno del padre; la firma resta quella di medialibrary 11.21.0.
- **Il passo «vederli fallire» non è stato eseguito dal subagent.** Lo ha fatto la sessione
  principale il 16/12: senza la riga `bind()` i 5 test falliscono con l'`ErrorException` vera di
  `GdDriver.php:592` (spatie/image 3.9.4 nel `vendor` del package), con la riga passano.

### Task 2: procedura per le foto già colpite

- **Il comando di rigenerazione porta `--force`**: `media-library:regenerate` usa `ConfirmableTrait`,
  e in produzione, lanciato senza terminale, si annulla senza rigenerare niente (rilievo della
  review finale).
- **Una frase del sintomo corretta**: il subagente aveva scritto che il file su wmfe «non viene
  scritto affatto», dedotto dal titolo del ticket. Il file viene scritto, con gli URL delle
  miniature che rispondono 404.

## Bug trovati

## Decisioni

## Follow-up
