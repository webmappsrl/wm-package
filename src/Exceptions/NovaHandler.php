<?php

namespace Wm\WmPackage\Exceptions;

use Laravel\Nova\Exceptions\NovaExceptionHandler;
use Throwable;

/**
 * L'handler di Nova con il codice di riferimento sui 500 (oc:9181).
 *
 * A ogni `ServingNova` Nova lega `ExceptionHandler` al proprio `NovaExceptionHandler`
 * (`NovaApplicationServiceProvider::registerExceptionHandler()`), quindi sulle rotte nova-api
 * l'handler del package non risponde mai. `WmPackageServiceProvider` sostituisce quello di Nova
 * con questa classe, che ne tiene tutto il comportamento.
 */
class NovaHandler extends NovaExceptionHandler
{
    use ReferencesNovaServerErrors;

    public function render($request, Throwable $e)
    {
        return $this->withErrorReference($request, $e, parent::render($request, $e));
    }
}
