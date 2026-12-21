<?php

namespace Wm\WmPackage\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Codice di riferimento sui 500 delle richieste nova-api (oc:9181), condiviso dai due handler
 * che possono gestirle: quello del package e quello che Nova lega a ogni `ServingNova`.
 *
 * Chi usa il trait chiama `withErrorReference()` dal proprio `render()`; `context()` è già
 * quello del trait. `context()` esiste anche in Laravel 10, che il package dichiara: niente
 * facade `Context`.
 */
trait ReferencesNovaServerErrors
{
    /**
     * Un 500 su una richiesta di Nova risponde con un messaggio leggibile e un codice che si
     * ritrova nel log.
     *
     * Si decide sulla risposta già costruita, non sul tipo di eccezione: una callback
     * `renderable()` gira prima della conversione di validazione e autenticazione, e avrebbe
     * trasformato in 500 anche i 422 e i 401. Un'eccezione che non va nel log (un
     * `abort(500, '…')`, una risposta costruita apposta) tiene il suo messaggio: il codice
     * mostrato deve esistere nel log.
     */
    protected function withErrorReference($request, Throwable $e, Response $response): Response
    {
        if (
            $response->getStatusCode() !== 500
            || ! $response instanceof JsonResponse
            || ! $this->isNovaApiRequest($request)
            || config('app.debug')
            || ! $this->shouldReport($e)
        ) {
            return $response;
        }

        $reference = $this->errorReference($request);

        return new JsonResponse([
            'message' => __('Server error. Reference code: :code', ['code' => $reference]),
            'error_reference' => $reference,
        ], 500);
    }

    /**
     * Il codice entra nel log solo per le richieste nova-api: un worker di coda ha una sola
     * richiesta finta per tutta la vita del processo, e il codice sarebbe uguale per tutte le
     * eccezioni dei suoi job.
     */
    protected function context(): array
    {
        $request = app()->bound('request') ? app('request') : null;

        if (! $this->isNovaApiRequest($request)) {
            return parent::context();
        }

        return array_merge(parent::context(), ['error_reference' => $this->errorReference($request)]);
    }

    /**
     * Un codice per richiesta, generato alla prima chiamata e conservato negli attributi della
     * richiesta, così il log e la risposta usano lo stesso valore.
     */
    private function errorReference(Request $request): string
    {
        if (! $request->attributes->has('wm_error_reference')) {
            $request->attributes->set('wm_error_reference', bin2hex(random_bytes(4)));
        }

        return $request->attributes->get('wm_error_reference');
    }

    private function isNovaApiRequest($request): bool
    {
        return $request instanceof Request && $request->is('nova-api/*');
    }
}
