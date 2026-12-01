<?php

namespace Wm\WmPackage\Http\Controllers\Api\TrailRegistry;

use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;
use Wm\WmPackage\Http\Requests\TrailRegistry\StoreAttachmentRequest;
use Wm\WmPackage\TrailRegistry\Enums\TrailApplicationStatus;
use Wm\WmPackage\TrailRegistry\Models\TrailApplication;

/**
 * Caricamento di un allegato su una domanda di accatastamento gia' creata.
 */
#[Group(
    name: 'Applications',
    description: 'Creazione e compilazione delle domande di accatastamento.',
    weight: 3,
)]
class StoreAttachmentController extends Controller
{
    use ResolvesConfiguredApplication;

    /**
     * Carica un allegato
     *
     * Aggiunge un allegato alla domanda creata con `POST /trail-applications`,
     * **uno per chiamata**, come `multipart/form-data`. `{application}` è l'`id`
     * restituito dalla creazione.
     *
     * «Campo N del format» rinvia alla colonna «N. campo» del foglio
     * «Format istanza accatastamento V» (il collegamento è nell'introduzione
     * di questa documentazione). `collection` dice dove va l'allegato:
     *
     * | `collection` | Campo del format | Note |
     * |---|---|---|
     * | `report` | 67 — *Relazione descrittiva* | obbligatoria |
     * | `trail_data_sheet` | 69 — *Tabella dati sentiero* | obbligatoria |
     * | `photo_1` … `photo_5` | 70 — *Documentazione fotografica* | cinque posti distinti; `photo_1` obbligatoria, gli altri quattro facoltativi |
     * | `authorizations` | 71 — *Eventuali autorizzazioni* | facoltativa |
     * | `maintenance_plan` | 72 — *Piano Manutenzione* | obbligatoria |
     *
     * Il campo 68 (*Traccia GPS/cartografia digitale*) non è fra queste: la
     * traccia viaggia nella chiamata di creazione, e qui è rifiutata.
     *
     * Ogni collection tiene un file solo, fotografie comprese: rimandare un
     * allegato sulla stessa `collection` sostituisce il precedente, quindi una
     * chiamata ripetuta dopo un timeout è innocua e una fotografia venuta male
     * si corregge rimandandola — per cambiare la terza, `collection=photo_3`.
     * Le fotografie non possono essere più di cinque perché i posti sono
     * cinque.
     *
     * Si carica finché la domanda è in compilazione: dopo la conferma risponde
     * `409`.
     *
     * ```
     * curl -X POST "$BASE_URL/trail-applications/$ID/attachments" \
     *   -H "Authorization: Bearer $TOKEN" \
     *   -H "Accept: application/json" \
     *   -F "collection=report" \
     *   -F "file=@relazione.pdf"
     * ```
     *
     * ### La traccia non si carica qui
     *
     * La traccia del sentiero (campo 68 del format, *Traccia GPS/cartografia
     * digitale*) è obbligatoria e **viaggia nella chiamata di creazione**, nel
     * parametro `geometry`, non con gli allegati: serve subito, perché la
     * creazione restituisce i dati tecnici calcolati dal tracciato. Per questo
     * questo endpoint non la accetta. Gli allegati che si caricano qui sono gli
     * altri, dal campo 67 al 72.
     */
    #[BodyParameter('collection', description: "Dove va l'allegato.\n\n| Identificativo | Documento | Campo del format |\n|---|---|---|\n| `report` | Relazione | 67 |\n| `trail_data_sheet` | Scheda dati del sentiero | 69 |\n| `photo_1` | Documentazione fotografica, prima fotografia | 70 |\n| `photo_2` | Documentazione fotografica, seconda fotografia | 70 |\n| `photo_3` | Documentazione fotografica, terza fotografia | 70 |\n| `photo_4` | Documentazione fotografica, quarta fotografia | 70 |\n| `photo_5` | Documentazione fotografica, quinta fotografia | 70 |\n| `authorizations` | Autorizzazioni | 71 |\n| `maintenance_plan` | Piano di manutenzione | 72 |\n\nLe cinque fotografie del campo 70 hanno una `collection` ciascuna, così ognuna si sostituisce per conto suo. `original_geometry`, cioè la traccia (campo 68), **non è ammessa**: il tracciato viaggia con la creazione e con la compilazione, non da qui. Un valore fuori da questa tabella è rifiutato con `422`.")]
    #[BodyParameter('file', description: 'Il documento. Un file per chiamata.')]
    #[Response(status: 404, description: 'Domanda non trovata: l\'identificatore non esiste, oppure la domanda non è nata da questo canale. I due casi ricevono la stessa risposta.')]
    #[Response(status: 409, description: "Il fascicolo è chiuso e non accetta più allegati, per uno di due motivi che l'`error` distingue: la domanda è già stata **trasmessa**, oppure è stata **annullata**. In entrambi i casi non si riapre, e una domanda nuova nasce con un riferimento nuovo.", type: 'array{error: string}')]
    #[Response(status: 422, description: 'Richiesta non valida: `collection` non ammessa oppure file mancante.', type: 'array{message: string, errors: array<string, string[]>}')]
    public function __invoke(StoreAttachmentRequest $request, TrailApplication $application): JsonResponse
    {
        // La domanda nata d'ufficio e' gia' stata respinta come inesistente
        // da `StoreAttachmentRequest::authorize()`, prima della validazione.
        $application = $this->configuredApplication($application);
        $collection = $request->validated('collection');
        $file = $request->file('file');

        // Il file su disco non partecipa al rollback: se la transazione
        // fallisce dopo che e' stato salvato, la riga del media sparisce ma il
        // file resterebbe, e nessuno lo ritroverebbe. Si tiene il media in
        // `$stored` e lo si toglie nel catch.
        $stored = null;

        try {
            $outcome = DB::transaction(function () use ($application, $collection, $file, &$stored) {
                // Lo stato si rilegge sotto lock: la conferma puo' girare in
                // parallelo (il canale fa piu' chiamate ravvicinate) e fra un
                // controllo fatto prima e la scrittura la domanda potrebbe
                // essere stata trasmessa, con l'allegato in un fascicolo
                // chiuso. Il lock e' lo stesso di `confirmCompilation()`.
                $locked = $application->newQuery()->whereKey($application->getKey())->lockForUpdate()->first();

                if ($locked === null) {
                    throw (new ModelNotFoundException)->setModel(TrailApplication::class, [$application->getKey()]);
                }

                // Dopo la trasmissione il fascicolo e' chiuso. Si distingue da
                // «inesistente»: la domanda e' del chiamante e lo stato e' un
                // fatto che puo' conoscere.
                if ($locked->status !== TrailApplicationStatus::UnderCompilation) {
                    // «Trasmessa» e' falso su una domanda annullata: due esiti
                    // distinti per due messaggi distinti (oc:9062).
                    return $locked->status === TrailApplicationStatus::Cancelled ? 'cancelled' : 'closed';
                }

                // Collection a file singolo: un reinvio sostituisce, non affianca.
                $stored = $application->addMedia($file->getRealPath())
                    ->preservingOriginal()
                    ->usingFileName($file->getClientOriginalName())
                    ->toMediaCollection($collection);

                return 'stored';
            });
        } catch (Throwable $e) {
            $this->discardStoredFile($stored);

            throw $e;
        }

        return match ($outcome) {
            'cancelled' => $this->failure(__('The application has been cancelled and no longer accepts attachments'), 409),
            'closed' => $this->failure(__('The application has already been submitted and no longer accepts attachments'), 409),
            default => $this->stored($application, $collection),
        };
    }

    protected function stored(TrailApplication $application, string $collection): JsonResponse
    {
        // Il conteggio si rilegge dal database: la relazione in memoria puo'
        // essere precedente all'ultima scrittura.
        $application->unsetRelation('media');

        /**
         * Allegato registrato.
         *
         * @status 201
         */
        return response()->json([
            /**
             * La collection in cui l'allegato è stato registrato, la stessa indicata nella chiamata.
             *
             * @var 'report'|'trail_data_sheet'|'authorizations'|'maintenance_plan'|'photo_1'|'photo_2'|'photo_3'|'photo_4'|'photo_5'
             */
            'collection' => $collection,
            /**
             * Quanti file ci sono ora nella collection: è sempre 1, perché un nuovo caricamento
             * sostituisce il precedente. Vale per i documenti come per le fotografie.
             *
             * @var int
             */
            'count' => $application->getMedia($collection)->count(),
        ], 201);
    }

    /**
     * Toglie dal disco il file salvato da una transazione andata in rollback.
     *
     * Lo toglie solo se la riga del media non esiste piu': `DB::transaction()`
     * esegue i callback `afterCommit` dopo il COMMIT vero, e se uno di essi
     * solleva l'eccezione arriva qui con l'allegato gia' committato. Cancellare
     * il file lascerebbe una riga che punta al nulla su una domanda valida. Se
     * la lettura stessa fallisce non si sa, e si lascia il file: un orfano e'
     * meno grave di un file tolto a una domanda esistente.
     *
     * Non solleva: chi chiama sta gia' propagando l'errore vero.
     */
    protected function discardStoredFile(?Media $media): void
    {
        if ($media === null) {
            return;
        }

        try {
            if ($media->newQuery()->whereKey($media->getKey())->exists()) {
                return;
            }

            app(Filesystem::class)->removeAllFiles($media);
        } catch (Throwable $e) {
            Log::warning('trail_registry: file dell\'allegato annullato non rimosso', [
                'media_id' => $media->getKey(),
                'disk' => $media->disk,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    protected function failure(string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $message], $status);
    }
}
