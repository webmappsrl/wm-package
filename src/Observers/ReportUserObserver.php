<?php

namespace Wm\WmPackage\Observers;

use Wm\WmPackage\Models\User;
use Wm\WmPackage\Services\Report\ReportService;

/**
 * Lega alle segnalazioni anonime il nuovo utente con la stessa email (oc:9129).
 */
class ReportUserObserver
{
    public function created(User $user): void
    {
        app(ReportService::class)->linkUsersByEmail($user);
    }
}
