<?php

namespace Wm\WmPackage\Http\Controllers\Api\TrailRegistry;

use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Wm\WmPackage\Http\Requests\TrailRegistry\CancelApplicationRequest;
use Wm\WmPackage\TrailRegistry\Exceptions\InvalidTrailApplicationTransitionException;
use Wm\WmPackage\TrailRegistry\Models\TrailApplication;
use Wm\WmPackage\TrailRegistry\TrailRegistryService;

/**
 * Annullamento della domanda: lo sportello chiude una pratica che non
 * arrivera' mai all'istruttoria.
 */
#[Group(
    name: 'Applications',
    description: 'Creazione e compilazione delle domande di accatastamento.',
    weight: 3,
)]
class CancelApplicationController extends Controller
{
    use ResolvesConfiguredApplication;

    public function __construct(protected TrailRegistryService $registry) {}

    /**
     * Annulla la domanda
     *
     * Chiude una domanda **ancora in compilazione**, quando la pratica si è
     * chiusa dalla parte di chi l'ha presentata: il richiedente l'ha ritirata,
     * è stata dichiarata non procedibile, oppure l'istruttoria dello sportello
     * ha dato esito negativo. `{application}` è l'`id` restituito dalla
     * creazione.
     *
     * Quello che succede alla domanda: passa allo stato `cancelled`, e **il
     * numero del registro che aveva prenotato torna disponibile** per il suo
     * settore. Da quel momento non accetta più modifiche, allegati né la
     * conferma, e resta leggibile con
     * `GET /trail-applications/{id}` come traccia di quello che è successo.
     *
     * **Da `cancelled` non si torna indietro.** Non c'è una riapertura: il
     * numero è già tornato disponibile e può essere stato preso da un'altra
     * domanda.
     *
     * ### Solo prima della trasmissione
     *
     * Dopo la conferma la domanda è nello spazio di Forestas, e da lì la
     * decidono l'approvazione o il rigetto: una chiamata su una domanda già
     * trasmessa, approvata o respinta risponde `409` e non scrive nulla. Se la
     * pratica si chiude dalla vostra parte **dopo** la trasmissione, la
     * chiusura la decide Forestas.
     *
     * ### Il riferimento della pratica resta occupato
     *
     * `reference` resta legato alla domanda annullata, perché è univoco. Una
     * creazione con quel riferimento continuerà a rispondere `422` con l'`id`
     * di questa domanda, su cui però non si può più fare niente: una pratica
     * nuova nasce con un riferimento nuovo.
     *
     * ### La chiamata è ripetibile
     *
     * Su una domanda già annullata risponde `200` come la prima volta, perché
     * chi ritenta dopo un timeout di rete non deve credere di non aver chiuso
     * niente. `already_cancelled` distingue i due casi: `false` se è stata
     * chiusa da questa chiamata, `true` se lo era già. Fra due chiamate
     * contemporanee sulla stessa domanda una sola riceve `false`, e la
     * motivazione che resta è quella della prima.
     *
     * ```
     * curl -X POST "$BASE_URL/trail-applications/$ID/cancel" \
     *   -H "Authorization: Bearer $TOKEN" \
     *   -H "Accept: application/json" \
     *   -H "Content-Type: application/json" \
     *   -d '{"closure_reason": "Ritirata dal richiedente"}'
     * ```
     */
    #[BodyParameter('closure_reason', description: 'Perché la pratica si è chiusa. **Facoltativo**: a differenza del rigetto deciso da Forestas, che deve dire al richiedente cosa correggere, qui la pratica è chiusa anche dalla vostra parte. Al massimo 2000 caratteri. È lo stesso campo che la lettura restituisce come `closure_reason`.', example: 'Ritirata dal richiedente')]
    #[Response(status: 404, description: 'Domanda non trovata: l\'identificatore non esiste, oppure la domanda non è nata da questo canale. I due casi ricevono la stessa risposta.')]
    #[Response(status: 409, description: 'La domanda è già stata trasmessa o decisa: da quel momento la chiusura la decide Forestas.', type: 'array{error: string}')]
    #[Response(status: 422, description: 'La motivazione non è valida: non è testo, o supera i 2000 caratteri.')]
    public function __invoke(CancelApplicationRequest $request, TrailApplication $application): JsonResponse
    {
        // La domanda nata d'ufficio e' gia' stata respinta come inesistente
        // da `CancelApplicationRequest::authorize()`.
        $application = $this->configuredApplication($application);

        try {
            $cancelledNow = $this->registry->cancel(
                $application,
                $request->input('closure_reason'),
                auth()->id(),
            );
        } catch (InvalidTrailApplicationTransitionException) {
            return response()->json([
                'error' => __('The application has already been submitted and can no longer be cancelled'),
            ], 409);
        }

        /**
         * Domanda annullata, da questa chiamata o da una precedente.
         */
        return response()->json([
            /**
             * L'identificatore della domanda.
             *
             * @var int
             */
            'id' => $application->getKey(),
            /**
             * Sempre `cancelled`: la domanda è chiusa e non cambierà più stato.
             *
             * @var 'cancelled'
             */
            'status' => $application->status->value,
            /**
             * `false` se la domanda è stata annullata da questa chiamata, `true` se lo era già da una
             * chiamata precedente. In entrambi i casi la domanda è chiusa e non c'è nulla da
             * ripetere: `true` è la risposta normale a un ritentativo dopo un timeout di rete.
             *
             * @var bool
             */
            'already_cancelled' => ! $cancelledNow,
        ]);
    }
}
