<?php

namespace Wm\WmPackage\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    use ReferencesNovaServerErrors;

    public function register(): void
    {
        parent::register();
        $this->reportable(function (Throwable $e) {

            if (app()->bound('sentry') && $this->shouldReport($e) && $this->isWmPackageException($e)) {
                app('sentry')->captureException($e);
            }
        });
    }

    public function render($request, Throwable $e)
    {
        return $this->withErrorReference($request, $e, parent::render($request, $e));
    }

    private function isWmPackageException(Throwable $exception)
    {
        return str_contains($exception->getTraceAsString(), 'Wm\\WmPackage\\');
    }
}
