<?php

namespace Wm\WmPackage\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autenticazione dell'invio delle segnalazioni (oc:9129): accetta il token del
 * client server configurato nello shard, oppure un utente con un JWT valido.
 * Il JWT vale anche dove il token del client non è configurato.
 */
class AuthenticateReportClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('wm-package.reports.client_token');
        $bearer = (string) $request->bearerToken();

        if ($expected !== '' && $bearer !== '' && hash_equals($expected, $bearer)) {
            // client server: nessun utente, senza interrogare la guard di default (sessione)
            $request->setUserResolver(fn () => null);

            return $next($request);
        }

        $user = auth('api')->user();
        if ($user) {
            // come il middleware `auth:api`: da qui in poi l'utente è quello del JWT
            auth()->shouldUse('api');
            $request->setUserResolver(fn () => $user);

            return $next($request);
        }

        abort(401, __('Invalid report credentials.'));
    }
}
