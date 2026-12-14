<?php

namespace Wm\WmPackage\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Wm\WmPackage\Models\Report;

/**
 * Le segnalazioni che riferiscono il modello (oc:9129, R6).
 *
 * Il riferimento è polimorfico e senza FK: quando il modello viene cancellato,
 * le sue segnalazioni restano e perdono solo il riferimento (`reportable_type`
 * e `reportable_id` a null), con un solo UPDATE. Il boot del trait gira per
 * ogni classe che lo usa, sottoclassi dello shard comprese
 * (`App\Models\EcTrack`): l'evento scatta su qualunque istanza. Senza la
 * tabella `reports` (migrazione non ancora lanciata) l'evento non fa niente.
 */
trait HasReports
{
    public static function bootHasReports(): void
    {
        static::deleted(function (Model $model): void {
            // shard senza la migrazione delle segnalazioni: non c'è niente da azzerare
            if (! Report::tableExists()) {
                return;
            }

            Report::query()
                ->where('reportable_type', $model->getMorphClass())
                ->where('reportable_id', $model->getKey())
                ->update(['reportable_type' => null, 'reportable_id' => null]);
        });
    }

    /**
     * @return MorphMany<Report, $this>
     */
    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }
}
