<?php

namespace Wm\WmPackage\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Translatable\HasTranslations;
use Wm\WmPackage\Jobs\UpdateAppConfigJob;
use Wm\WmPackage\Services\Models\MediaService;

/**
 * Termine di classificazione del modello unico (oc:8910). Senza parent_id è una tassonomia,
 * con parent_id è un termine di quella tassonomia.
 */
class TaxonomyTerm extends Model implements HasMedia
{
    use HasFactory, HasTranslations, InteractsWithMedia;

    /**
     * Formato dell'identifier di una tassonomia: kebab-case (minuscole, cifre, trattini) più i due
     * punti dell'import (`sardegnasentieri:tid:123`). Vale solo per le tassonomie, perché il loro
     * identifier è la chiave sotto cui termsForSearch() raggruppa i termini nell'indice, e un
     * punto in una chiave Elasticsearch la espande in oggetti annidati. Per un termine
     * l'identifier è un valore: lì un punto non rompe niente e non si impone nulla.
     * `\z` e non `$`: in PCRE il `$` accetta anche un a capo finale.
     */
    public const TAXONOMY_IDENTIFIER_FORMAT = '/^[a-z0-9]+(?:[-:][a-z0-9]+)*\z/';

    /**
     * Identifier che una tassonomia non può avere: sono le chiavi con cui le tassonomie storiche
     * (tabelle proprie) entrano in `properties.taxonomies` e in `LABELS.taxonomies`, accanto a quelle
     * di questa tabella, indicizzate per identifier. Una tassonomia con lo stesso identifier
     * prenderebbe il posto della storica (oc:8959). Sono le chiavi di
     * `DetailTaxonomiesService::LEGACY_TAXONOMIES`, ripetute qui perché un'espressione costante non
     * può chiamare `array_keys()`: un test verifica che coincidano.
     *
     * @var list<string>
     */
    public const RESERVED_TAXONOMY_IDENTIFIERS = ['activity', 'theme', 'poi-type', 'where'];

    public array $translatable = ['name', 'description', 'excerpt'];

    protected $fillable = [
        'parent_id',
        'is_system',
        'identifier',
        'name',
        'description',
        'excerpt',
        'icon',
        'sort_order',
        'single_choice',
        'properties',
    ];

    protected $casts = [
        'properties' => 'array',
        'single_choice' => 'boolean',
        'is_system' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        // Le etichette delle tassonomie stanno nel config.json delle app che le accendono
        // (`LABELS` del config.json, oc:8959): rinominare una tassonomia, cambiarne il
        // tab o l'ordine, o cancellarla, lo deve riscrivere. Un termine non c'entra: il suo nome è
        // nel dettaglio della traccia. Accendere o spegnere una tassonomia passa dal salvataggio
        // dell'App, e lì il config.json lo riscrive ReindexAppContentsJob.
        static::saved(function (self $term) {
            if ($term->parent_id === null && $term->wasChanged(['identifier', 'name', 'properties', 'sort_order'])) {
                self::rebuildAppConfigs($term->apps()->pluck('apps.id')->all());
            }
        });

        // Le app si leggono prima che il pivot sparisca con la tassonomia, il job si accoda dopo:
        // fuori da una transazione afterCommit() esegue subito, e da `deleting` il job leggerebbe
        // la tassonomia ancora presente.
        static::deleting(function (self $term) {
            if ($term->parent_id === null) {
                $term->loadMissing('apps');
            }
        });

        static::deleted(function (self $term) {
            if ($term->parent_id === null && $term->relationLoaded('apps')) {
                self::rebuildAppConfigs($term->apps->modelKeys());
            }
        });

        static::saving(function (self $term) {
            if ($term->parent_id === null
                // Senza identifier ci pensa il NOT NULL del database.
                && $term->identifier !== null
                && ($term->isDirty('identifier') || ! $term->exists || $term->isDirty('parent_id'))
                && ! preg_match(self::TAXONOMY_IDENTIFIER_FORMAT, (string) $term->identifier)) {
                throw new InvalidArgumentException(
                    "L'identifier di una tassonomia deve essere in kebab-case (minuscole, cifre, trattini, due punti): \"{$term->identifier}\"."
                );
            }

            if ($term->parent_id === null
                && ($term->isDirty('identifier') || ! $term->exists || $term->isDirty('parent_id'))
                && in_array($term->identifier, self::RESERVED_TAXONOMY_IDENTIFIERS, true)) {
                throw new InvalidArgumentException(
                    "L'identifier \"{$term->identifier}\" è riservato alle tassonomie storiche nel dettaglio delle tracce (oc:8959)."
                );
            }

            if (! $term->isDirty('parent_id')) {
                return;
            }

            // Un termine già collegato a qualcosa non può restare senza padre: diventerebbe una
            // tassonomia, e le sue relazioni resterebbero con la copia di una tassonomia che per
            // lui non vale più — invisibili ai filtri, che raggruppano proprio per quella copia.
            // È la stessa corruzione che la chiave esterna impedisce in cancellazione, raggiunta
            // però con un salvataggio (oc:8910).
            if ($term->parent_id === null && $term->exists && $term->getOriginal('parent_id') !== null
                && DB::table('taxonomy_termables')->where('taxonomy_term_id', $term->getKey())->exists()) {
                throw new InvalidArgumentException(
                    "Il termine {$term->getKey()} è collegato a dei contenuti: non può restare senza tassonomia."
                );
            }

            // La gerarchia è a due livelli: il padre deve essere una tassonomia, altrimenti
            // parent_id sulla relazione smette di significare «la tassonomia».
            if ($term->parent_id === null) {
                return;
            }

            if ($term->exists && (int) $term->parent_id === (int) $term->getKey()) {
                throw new InvalidArgumentException('Un termine non può essere padre di sé stesso.');
            }

            if (self::query()->whereKey($term->parent_id)->whereNotNull('parent_id')->exists()) {
                throw new InvalidArgumentException(
                    "Il termine {$term->parent_id} non è una tassonomia: la gerarchia è a due livelli."
                );
            }

            // Una tassonomia che ha già figli non può diventare figlia: i suoi figli sarebbero nipoti.
            if ($term->exists && self::query()->where('parent_id', $term->getKey())->exists()) {
                throw new InvalidArgumentException(
                    "Il termine {$term->getKey()} è una tassonomia con figli: non può avere un padre."
                );
            }
        });

        // La copia della tassonomia sulle relazioni (taxonomy_termables.parent_id) si scrive alla nascita
        // della relazione: se il termine cambia tassonomia va riscritta, altrimenti un filtro per tassonomia
        // sulla sola tabella delle relazioni restituisce i contenuti della tassonomia vecchia. Update
        // diretto e non per modelli, perché le relazioni possono essere molte: per questo non scatta
        // l'observer della relazione e i contenuti non vengono reindicizzati (serve un reindex).
        static::updated(function (self $term) {
            if ($term->wasChanged('parent_id')) {
                DB::table('taxonomy_termables')
                    ->where('taxonomy_term_id', $term->getKey())
                    ->update(['parent_id' => $term->parent_id]);
            }
        });
    }

    /**
     * @return BelongsTo<TaxonomyTerm, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<TaxonomyTerm, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id');
    }

    public function scopeTaxonomies(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    public function isTaxonomy(): bool
    {
        return $this->parent_id === null;
    }

    /**
     * Accoda la riscrittura del config.json delle app, dopo il commit: dentro un salvataggio Nova
     * il job potrebbe girare prima e leggere il nome di prima.
     *
     * @param  array<int, int|string>  $appIds
     */
    private static function rebuildAppConfigs(array $appIds): void
    {
        foreach (array_unique(array_map('intval', $appIds)) as $appId) {
            UpdateAppConfigJob::dispatch($appId)->afterCommit();
        }
    }

    /**
     * Le app in cui questa tassonomia è accesa (oc:8910).
     *
     * Una riga del pivot vuol dire acceso: non esiste uno stato «spento» scritto da qualche
     * parte, si toglie la riga. La relazione vive sulla tassonomia; un termine la eredita dalla sua.
     *
     * @return BelongsToMany<App, $this>
     */
    public function apps(): BelongsToMany
    {
        return $this->belongsToMany(App::class, 'app_taxonomy_term');
    }

    /**
     * Le tassonomie accese in un'app.
     *
     * Senza app (un contenuto che non è ancora stato salvato, un comando fuori contesto) non si
     * filtra niente: nascondere tutto in creazione farebbe sparire i campi mentre si compila.
     *
     * @param  Builder<TaxonomyTerm>  $query
     * @return Builder<TaxonomyTerm>
     */
    public function scopeForApp(Builder $query, ?int $appId): Builder
    {
        if ($appId === null) {
            return $query;
        }

        return $query->whereHas('apps', fn (Builder $apps) => $apps->where('apps.id', $appId));
    }

    /**
     * Le tassonomie accese in un'app e valide per un certo contenuto (oc:8910).
     *
     * L'accensione dice *dove* una tassonomia esiste, l'ambito *a cosa* si applica, e l'ambito
     * sta sul pivot perché la stessa tassonomia, condivisa fra app, può valere sui sentieri di
     * una e sui POI di un'altra. `models` nullo o vuoto vuol dire tutti i contenuti.
     *
     * @param  string  $model  Il nome breve del modello: `EcTrack`, `EcPoi`.
     */
    public function scopeForAppAndModel(Builder $query, ?int $appId, string $model): Builder
    {
        $covers = fn (Builder $apps) => $apps->where(function (Builder $scope) use ($model) {
            // `models` nullo o vuoto vuol dire tutti i contenuti.
            $scope->whereNull('app_taxonomy_term.models')
                ->orWhereRaw("app_taxonomy_term.models = '[]'::jsonb")
                ->orWhereRaw('app_taxonomy_term.models @> ?', [json_encode([$model])]);
        });

        // Un contenuto appena aperto in creazione non ha ancora un'app: lì non si guarda quale,
        // ma l'ambito vale lo stesso, altrimenti su un EC Poi nuovo comparirebbero tassonomie
        // accese per le sole EC Track. Una tassonomia che nessuna app accende resta visibile:
        // il form di un'app nuova non deve nascere vuoto.
        if ($appId === null) {
            return $query->where(fn (Builder $q) => $q->whereDoesntHave('apps')->orWhereHas('apps', $covers));
        }

        return $query->whereHas('apps', fn (Builder $apps) => $covers($apps->where('apps.id', $appId)));
    }

    public function ecTracks(): MorphToMany
    {
        // Il modello della traccia è quello configurato dallo shard (come in TaxonomyWhere e Layer).
        return $this->morphedByMany(
            config('wm-package.ec_track_model', EcTrack::class),
            'termable',
            'taxonomy_termables'
        );
    }

    /**
     * Una tassonomia, o un suo termine, ha un'immagine sola: caricarne una nuova sostituisce la
     * precedente, e il carosello della home non deve scegliere fra più foto (oc:9080).
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('default')->singleFile();
    }

    /**
     * `TaxonomyTerm` non deriva da `GeometryModel`, che registra le thumbnail per tutti i modelli
     * geometrici: le stesse conversion vanno dichiarate qui, con i nomi di `MediaService` perché
     * sono quelli che il resolver della home e il listener della conversion cercano (oc:9080).
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        $mediaService = MediaService::make();

        foreach ($mediaService->getThumbnailSizes() as $size) {
            $this
                ->addMediaConversion(
                    $mediaService->getMediaConversionNameByWidthAndHeight($size['width'], $size['height'])
                )
                ->fit(Fit::Crop, $size['width'], $size['height'])
                ->performOnCollections('default')
                ->queued();
        }
    }

    public function ecPois(): MorphToMany
    {
        return $this->morphedByMany(EcPoi::class, 'termable', 'taxonomy_termables');
    }
}
