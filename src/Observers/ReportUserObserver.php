<?php

namespace Wm\WmPackage\Observers;

use ReflectionClass;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Services\Report\ReportService;

/**
 * Lega alle segnalazioni anonime il nuovo utente con la stessa email (oc:9129).
 *
 * Idempotente: lega solo le segnalazioni ancora senza utente, quindi se l'evento
 * arrivasse due volte (observer registrato due volte) la seconda non cambia niente.
 */
class ReportUserObserver
{
    public function created(User $user): void
    {
        // shard senza la migrazione delle segnalazioni: la registrazione non deve fallire
        if (! Report::tableExists()) {
            return;
        }

        app(ReportService::class)->linkUsersByEmail($user);
    }

    /**
     * Registra l'observer sui modelli utente che possono essere creati.
     *
     * Un evento Eloquent porta il nome della classe istanziata: il signup dell'App
     * (`AppAuthController`), `AuthController` e l'import da GeoHub creano un
     * `Wm\WmPackage\Models\User`, Nova e lo shard la sottoclasse di
     * `auth.providers.users.model` (forestas: `App\Models\User`). Servono entrambe;
     * se coincidono (anche tramite `class_alias`) la registrazione è una sola.
     */
    public static function observeUserModels(): void
    {
        $models = [User::class];

        $configured = config('auth.providers.users.model');
        if (is_string($configured) && class_exists($configured) && is_a($configured, User::class, true)) {
            // il nome vero della classe: un alias di User non va registrato una seconda volta
            $models[] = (new ReflectionClass($configured))->getName();
        }

        foreach (array_unique($models) as $model) {
            $model::observe(static::class);
        }
    }
}
