<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Un 500 su una richiesta di Nova porta un codice di riferimento, lo stesso
// scritto nel log, così la segnalazione del cliente si ritrova nei log (oc:9181).
//
// L'handler si prova direttamente, con la stessa sequenza del kernel HTTP
// (report, poi render): una rotta di prova sotto `nova-api/` verrebbe
// intercettata dalle rotte di Nova, che rispondono 401 prima di arrivarci.

beforeEach(function () {
    config(['app.debug' => false]);
    app()->setLocale('it');
});

function handleThroughKernelSequence(string $uri, Throwable $exception): array
{
    $request = Request::create($uri, 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
    app()->instance('request', $request);

    $handler = app(ExceptionHandler::class);
    $handler->report($exception);
    $response = $handler->render($request, $exception);

    return [$response->getStatusCode(), json_decode($response->getContent(), true)];
}

it('returns a readable message with a reference code on nova-api 500', function () {
    [$status, $body] = handleThroughKernelSequence('/nova-api/ec-tracks/1', new RuntimeException('boom'));

    expect($status)->toBe(500)
        ->and($body['error_reference'] ?? null)->toMatch('/^[a-f0-9]{8}$/')
        ->and($body['message'])->toContain($body['error_reference'])
        ->and($body['message'])->not->toContain('boom')
        ->and($body['message'])->not->toBe('Server Error');
});

it('writes the same reference code in the log context', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->context;
    });

    [, $body] = handleThroughKernelSequence('/nova-api/ec-tracks/1', new RuntimeException('boom'));

    expect(array_column($logged, 'error_reference'))->toContain($body['error_reference'] ?? 'missing');
});

it('leaves responses outside nova-api untouched', function () {
    [$status, $body] = handleThroughKernelSequence('/api/ec-tracks/1', new RuntimeException('boom'));

    expect($status)->toBe(500)
        ->and($body['message'])->toBe('Server Error')
        ->and($body)->not->toHaveKey('error_reference');
});

it('leaves http exceptions untouched', function () {
    [$status, $body] = handleThroughKernelSequence('/nova-api/ec-tracks/1', new NotFoundHttpException);

    expect($status)->toBe(404)
        ->and($body)->not->toHaveKey('error_reference');
});

it('keeps the detailed debug response when app.debug is on', function () {
    config(['app.debug' => true]);

    [$status, $body] = handleThroughKernelSequence('/nova-api/ec-tracks/1', new RuntimeException('boom'));

    expect($status)->toBe(500)
        ->and($body['message'])->toBe('boom');
});

it('leaves validation errors as 422', function () {
    $exception = ValidationException::withMessages(['name' => 'Il campo name è obbligatorio.']);

    [$status, $body] = handleThroughKernelSequence('/nova-api/ec-tracks/1', $exception);

    expect($status)->toBe(422)
        ->and($body['errors']['name'] ?? null)->toBe(['Il campo name è obbligatorio.'])
        ->and($body)->not->toHaveKey('error_reference');
});

it('leaves authentication errors as 401', function () {
    [$status, $body] = handleThroughKernelSequence('/nova-api/ec-tracks/1', new AuthenticationException);

    expect($status)->toBe(401)
        ->and($body)->not->toHaveKey('error_reference');
});
