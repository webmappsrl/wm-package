<?php

namespace Wm\WmPackage\Traits;

use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Wm\WmPackage\Models\Assignment;
use Wm\WmPackage\Models\User;

/**
 * Da montare su ogni modello che può fare da ambito di un'assegnazione (oc:9158).
 *
 * Porta la relazione verso gli utenti assegnati. La pulizia delle righe quando l'ambito viene
 * cancellato NON sta qui: è un listener del service provider
 * (`WmPackageServiceProvider::listenForAssignableDeletions()`), perché un hook registrato nel
 * boot del modello si perde quando l'applicazione ricrea il dispatcher degli eventi — succede
 * a ogni test, e il test di pulizia falliva mentre tutto il resto passava.
 *
 * Il trait non basta da solo: il modello va anche dichiarato in `AssignableRegistry`, che è ciò
 * che il pivot controlla in scrittura e ciò su cui la pulizia si regola.
 */
trait AssignableModel
{
    /**
     * Gli utenti assegnati a questo ambito, con il ruolo di ciascuno.
     *
     * Non comprende l'owner, che non ha una riga qui: per l'`App` l'owner è `apps.user_id`.
     */
    public function assignedUsers(): MorphToMany
    {
        return $this->morphToMany(User::class, 'assignable', 'assignables')
            ->using(Assignment::class)
            ->withPivot('role')
            ->withTimestamps();
    }
}
