<?php

namespace Wm\WmPackage\Models;

use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Wm\WmPackage\Support\AssignableRegistry;

/**
 * Assegnazione di un utente a un ambito, con un ruolo (oc:9158).
 *
 * Una riga dice «questo utente è editor di questo ambito»: non dice cosa sa fare in generale —
 * quello sono i permessi di spatie — e non dice quali contenuti può toccare, che ogni tipo di
 * ambito deriva a modo suo.
 *
 * L'owner di un ambito NON si scrive qui: resta la sua colonna (per l'App, `apps.user_id`).
 */
class Assignment extends MorphPivot
{
    /**
     * L'unico ruolo previsto da oc:9158. È una stringa di questa tabella, non un ruolo di
     * spatie/laravel-permission: minuscolo proprio per restare distinguibile a vista da `Editor`.
     */
    public const ROLE_EDITOR = 'editor';

    protected $table = 'assignables';

    public $incrementing = true;

    public $timestamps = true;

    protected static function booted(): void
    {
        static::saving(function (self $assignment) {
            // Il tipo dell'ambito non si scrive mai a mano e non si confronta mai con un
            // letterale `::class`: è così che in `enteables` sono finite 1311 righe con l'alias
            // e 35 con la classe reale, perché l'import scriveva con DB::table() e il letterale.
            // Qui si passa sempre di qui, e il registro rifiuta ciò che non è dichiarato.
            AssignableRegistry::ensureAllowed(
                (string) $assignment->assignable_type,
                (string) $assignment->role,
            );
        });
    }
}
