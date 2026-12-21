<?php

namespace Wm\WmPackage\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * Attributo della richiesta che conserva il codice di riferimento, così il log e la
     * risposta usano lo stesso valore anche se vengono chiesti in momenti diversi (oc:9181).
     */
    private const ERROR_REFERENCE_ATTRIBUTE = 'wm_error_reference';

    public function register(): void
    {
        parent::register();
        $this->reportable(function (Throwable $e) {

            if (app()->bound('sentry') && $this->shouldReport($e) && $this->isWmPackageException($e)) {
                app('sentry')->captureException($e);
            }
        });
    }

    /**
     * Un 500 su una richiesta di Nova risponde con un messaggio leggibile e un codice che si
     * ritrova nel log: il toast di Nova da solo non dice nulla né all'utente né a noi (oc:9181).
     *
     * Si decide sullo status della risposta già costruita da Laravel, non sul tipo di
     * eccezione: una callback `renderable()` gira prima della conversione di validazione e
     * autenticazione, e avrebbe trasformato in 500 anche i 422 e i 401.
     */
    public function render($request, Throwable $e)
    {
        $response = parent::render($request, $e);

        if (
            $response->getStatusCode() !== 500
            || ! $response instanceof JsonResponse
            || ! $request->is('nova-api/*')
            || config('app.debug')
        ) {
            return $response;
        }

        $reference = $this->errorReference();

        return new JsonResponse([
            'message' => __('Server error. Reference code: :code', ['code' => $reference]),
            'error_reference' => $reference,
        ], 500);
    }

    /**
     * Aggiunge il codice di riferimento al contesto di ogni log di eccezione. `context()`
     * esiste anche in Laravel 10, che il package dichiara: niente facade `Context`.
     */
    protected function context(): array
    {
        return array_merge(parent::context(), ['error_reference' => $this->errorReference()]);
    }

    /**
     * Un codice per richiesta, generato alla prima chiamata.
     */
    private function errorReference(): string
    {
        $request = app()->bound('request') ? app('request') : null;

        if ($request === null) {
            return bin2hex(random_bytes(4));
        }

        if (! $request->attributes->has(self::ERROR_REFERENCE_ATTRIBUTE)) {
            $request->attributes->set(self::ERROR_REFERENCE_ATTRIBUTE, bin2hex(random_bytes(4)));
        }

        return $request->attributes->get(self::ERROR_REFERENCE_ATTRIBUTE);
    }

    private function isWmPackageException(Throwable $exception)
    {
        return str_contains($exception->getTraceAsString(), 'Wm\\WmPackage\\');
    }
}
