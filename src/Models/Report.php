<?php

namespace Wm\WmPackage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Schema;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Wm\WmPackage\Traits\HasPackageFactory;

/**
 * Segnalazione inviata da un utente tramite il form dell'App (oc:9129).
 *
 * @property int $id
 * @property int $app_id
 * @property string|null $reportable_type tipo polimorfico del contenuto segnalato (`getMorphClass()`)
 * @property int|null $reportable_id
 * @property Model|null $reportable il contenuto segnalato, se esiste ancora
 * @property int|null $user_id
 * @property string $form_id
 * @property array $form_schema copia del form usato per validare la segnalazione
 * @property array $data contenuto inviato
 */
class Report extends Model implements HasMedia
{
    use HasPackageFactory, InteractsWithMedia;

    protected $guarded = [];

    protected $casts = [
        'form_schema' => 'array',
        'data' => 'array',
    ];

    /** Esito memorizzato di `tableExists()`: una sola query per processo. */
    private static ?bool $tableExists = null;

    /** Esito memorizzato di `formColumnExists()`: una sola query per processo. */
    private static ?bool $formColumnExists = null;

    /**
     * Se la tabella `reports` esiste. Uno shard che aggiorna il package senza lanciare lo stub
     * `zz_2026_12_11_000001_create_reports_table` non ce l'ha: chi tocca `reports` fuori dalle
     * segnalazioni (observer degli utenti, cancellazione di tracce e POI) lo controlla prima e
     * non fa niente, invece di andare in errore.
     *
     * L'esito resta per tutto il processo: un worker avviato prima della migrazione la vede
     * solo dopo il riavvio, come succede al deploy.
     */
    public static function tableExists(): bool
    {
        return self::$tableExists ??= Schema::hasTable('reports');
    }

    /**
     * Se la colonna `apps.report_form` esiste (stub `zz_2026_12_11_000002_add_report_form_to_apps_table`):
     * senza, la Resource Nova dell'App non mostra il campo, che al salvataggio scriverebbe una
     * colonna inesistente. Memorizzato per processo come `tableExists()`.
     */
    public static function formColumnExists(): bool
    {
        return self::$formColumnExists ??= Schema::hasColumn('apps', 'report_form');
    }

    /**
     * Dimentica gli esiti memorizzati di `tableExists()` e `formColumnExists()`: serve ai test
     * che tolgono o rimettono la tabella.
     */
    public static function flushSchemaCache(): void
    {
        self::$tableExists = null;
        self::$formColumnExists = null;
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Il contenuto segnalato: uno dei modelli di `wm-package.reports.reportable_models`.
     * Nessuna FK: se il contenuto viene cancellato, il trait HasReports azzera il riferimento.
     *
     * @return MorphTo<Model, $this>
     */
    public function reportable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * La classe del modello che un alias di `reportable_models` indica, o null se
     * l'alias non c'è: il client manda solo alias, mai nomi di classe.
     *
     * @return class-string<Model>|null
     */
    public static function reportableModelFor(mixed $alias): ?string
    {
        if (! is_string($alias)) {
            return null;
        }

        $class = static::reportableModels()[$alias] ?? null;

        return is_string($class) && is_subclass_of($class, Model::class) ? $class : null;
    }

    /**
     * La mappa alias → classe dei modelli che una segnalazione può riferire.
     * `ec_track` a null (il default) vale `ec_track_model`: salvataggio, validazione e
     * filtro Nova leggono così la stessa classe, anche se `ec_track_model` cambia a runtime.
     *
     * @return array<string, string>
     */
    public static function reportableModels(): array
    {
        $models = (array) config('wm-package.reports.reportable_models', []);

        if (array_key_exists('ec_track', $models) && $models['ec_track'] === null) {
            $models['ec_track'] = config('wm-package.ec_track_model', EcTrack::class);
        }

        return $models;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Collection `default`, come gli UGC: stesso disco di default dei media.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('default');
    }
}
