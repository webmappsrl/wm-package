<?php

namespace Wm\WmPackage\Services\Import;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Log\Logger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use stdClass;
use Wm\WmPackage\Jobs\Import\BaseImportJob;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Models\Tile;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Observers\AbstractObserver;
use Wm\WmPackage\Services\RolesAndPermissionsService;
use Wm\WmPackage\Services\StorageService;

/**
 * Service for importing data from Geohub to the local database
 *
 * This service handles the import process for various entity types
 * from the Geohub database to the local application database.
 */
class GeohubImportService
{
    /**
     * NOTA: quest'ordine è rispettato solo da importAll() (comando CLI sequenziale). Il path di
     * produzione reale, ImportAppJob::queueEntityImport(), dispatcha un Bus::batch() indipendente
     * per ciascuna dipendenza senza alcun chaining .then() tra i batch — questa costante NON è
     * una garanzia d'ordine per gli import triggerati da ImportAppJob (vedi oc:8094).
     *
     * The order in which models should be imported to maintain dependencies
     */
    protected const MODEL_IMPORT_ORDER = [
        'app',
        'taxonomy_activity',
        'taxonomy_theme',
        'taxonomy_poi_types',
        'ec_poi',
        'ec_track',
        'layer',
        'ec_media',
    ];

    /**
     * The literal Geohub-side morphable_type strings for App/EcTrack/EcPoi/EcMedia/Layer, as
     * used in the taxonomy_*ables pivot tables. Deliberately NOT derived from
     * import_mapping.*.relations.morphable_models: that config maps a DIFFERENT concept (local
     * class names, for resolving locally-imported records) and is itself inconsistent across
     * taxonomy types for media (some use key 'media' => the generic Media model, others
     * 'ec_media' => EcMedia — a pre-existing config quirk, out of scope to normalize here).
     * These 5 constants are the actual literal strings Geohub writes into the pivot tables
     * (verified directly against Geohub data) — the single source of truth reused by
     * getUsedTaxonomyGeohubIdsForApp() below and by ImportEcPoiJob's child-side pivot sync
     * (see oc:8094).
     */
    public const GEOHUB_MORPHABLE_TYPES = [
        'app' => 'App\\Models\\App',
        'ec_track' => 'App\\Models\\EcTrack',
        'ec_poi' => 'App\\Models\\EcPoi',
        'ec_media' => 'App\\Models\\EcMedia',
        'layer' => 'App\\Models\\Layer',
    ];

    /**
     * The database connection to Geohub
     */
    protected Connection $dbConnection;

    /**
     * Logger instance for recording import operations
     */
    protected Logger $logger;

    /**
     * Configuration for import models
     */
    protected array $importMapping;

    /**
     * Initialize the import service
     */
    public function __construct()
    {
        $this->dbConnection = DB::connection('geohub');
        $this->logger = Log::channel('wm-package-failed-jobs');
        $this->importMapping = config('wm-geohub-import.import_mapping', []);
    }

    /**
     * Get the database connection to Geohub
     */
    public function getDbConnection(): Connection
    {
        return $this->dbConnection;
    }

    // ------------------------------------------------------------------
    // Public Import Methods
    // ------------------------------------------------------------------

    /**
     * Import all entities from Geohub
     */
    public function importAll(): void
    {
        $this->logger->info('Starting full import from geohub');

        // Import in the correct order to maintain dependencies. Import one batch at a time for each model type.
        foreach (self::MODEL_IMPORT_ORDER as $model) {
            $this->importAllByModel($model);
        }

        $this->logger->info('Completed full import from geohub');
    }

    /**
     * Import all entities of a specific model type
     *
     * @param  string  $modelKey  The model type to import
     * @param  array  $data  Additional data to pass to the jobs
     */
    public function importAllByModel(string $modelKey, array $data = []): void
    {
        $this->validateModelExists($modelKey);

        $this->logger->info("Starting import of all {$modelKey}s");

        $geohubModelIds = $this->getGeohubIdsToImport($modelKey, null);

        $jobs = $this->createJobsForIds($modelKey, $geohubModelIds, $data);

        $batch = Bus::batch($jobs)
            ->name("Import {$modelKey}s from geohub")
            ->allowFailures()
            ->dispatch();

        $this->logger->info("Dispatched batch {$batch->id} with ".count($jobs)." jobs for {$modelKey}s");
    }

    /**
     * Import a single entity from Geohub
     *
     * @param  string  $modelKey  The model type to import
     * @param  int  $id  The ID of the entity to import
     * @param  array  $data  Additional data to pass to the job
     */
    public function importSingle(string $modelKey, int $id, array $data = []): void
    {
        $this->validateModelExists($modelKey);

        $this->logger->info("Starting import of {$modelKey} with ID {$id}");

        $job = $this->createJob($modelKey, $id, $data);

        dispatch($job);

        $this->logger->info("Dispatched job for {$modelKey} with ID {$id}");
    }

    // ------------------------------------------------------------------
    // Data Fetching and Processing Methods
    // ------------------------------------------------------------------

    /**
     * Fetch data from Geohub for a specific entity
     *
     * @param  int  $entityId  The ID of the entity to fetch
     * @param  string  $tableName  The table name to fetch from
     * @return array|null The fetched data as an array
     *
     * @throws \Exception If the entity is not found
     */
    public function fetchData(int $entityId, string $tableName): ?array
    {
        // handle media table
        if ($tableName === 'media') {
            $tableName = 'ec_media';
        }

        $element = $this->dbConnection
            ->table($tableName)
            ->where('id', $entityId)
            ->first();

        $data = (array) $element;

        // handle translatable attributes
        $this->handleTranslatableAttributes($this->getModelInstance($tableName), $data);

        if (! $element) {
            $this->logger->warning("{$tableName} with ID {$entityId} not found in geohub");
            throw new \Exception("{$tableName} with ID {$entityId} not found in geohub");
        }

        return $this->applyOutSourceFallback($data, $this->getModelKeyForTable($tableName));
    }

    /**
     * Ripiego sui dati collegati di Geohub (oc:8680).
     *
     * Geohub, quando mostra un POI o una traccia con out_source_feature_id, sostituisce i campi
     * "davvero vuoti" con il valore dei tags della riga di out_source_features collegata
     * (EcPoi::setOutSourceValue(), EcTrack::setOutSourceValue()); sull'excerpt delle tracce toglie
     * poi l'HTML (EcTrack::getJson()). Qui si fa lo stesso sul dato grezzo, prima dei transformer:
     * DataTransformer::jsonToArray() toglie le lingue vuote, e dopo di lui {"it":"","en":"…"} non
     * risulterebbe più vuoto, mentre per Geohub lo è.
     *
     * Si accende per entità con la chiave 'out_source_fallback' del mapping
     * (config/wm-geohub-import.php): 'fields' sono i campi da completare, 'strip_tags' quelli da
     * cui togliere l'HTML quando il valore viene dai tags. Senza la chiave la riga resta com'è.
     *
     * @param  array  $data  La riga Geohub, come la restituisce fetchData()
     * @param  string  $modelKey  La chiave del mapping (es. ec_poi, ec_track)
     * @return array La riga, con i campi vuoti completati dai tags
     */
    public function applyOutSourceFallback(array $data, string $modelKey): array
    {
        $fallback = $this->importMapping[$modelKey]['out_source_fallback'] ?? null;
        if (! is_array($fallback) || empty($data['out_source_feature_id'])) {
            return $data;
        }

        $outSourceFeature = $this->dbConnection
            ->table('out_source_features')
            ->where('id', $data['out_source_feature_id'])
            ->first(['tags']);
        if (! $outSourceFeature) {
            return $data;
        }

        $tags = is_string($outSourceFeature->tags)
            ? json_decode($outSourceFeature->tags, true)
            : (array) $outSourceFeature->tags;
        if (! is_array($tags)) {
            return $data;
        }

        $stripTags = $fallback['strip_tags'] ?? [];
        foreach ($fallback['fields'] ?? [] as $field) {
            if (! $this->isEmptyOnGeohub($data[$field] ?? null) || ! isset($tags[$field])) {
                continue;
            }

            $value = $tags[$field];
            if (in_array($field, $stripTags, true)) {
                $value = is_array($value)
                    ? array_map(fn ($text) => is_string($text) ? strip_tags($text) : $text, $value)
                    : (is_string($value) ? strip_tags($value) : $value);
            }

            $data[$field] = $value;
        }

        return $data;
    }

    /**
     * Il campo è vuoto per Geohub? La regola è quella dell'helper isReallyEmpty(), uguale a Geohub
     * EcTrack::isReallyEmpty() / EcPoi::isReallyEmpty(). Le stringhe JSON (i campi multilingua che
     * handleTranslatableAttributes() non decodifica) si decodificano prima.
     */
    private function isEmptyOnGeohub(mixed $value): bool
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return isReallyEmpty(is_array($decoded) ? $decoded : $value);
    }

    /**
     * Import the transformed data into the database
     *
     * @param  array  $transformedData  The data to import
     * @param  string  $modelKey  The model key
     * @param  string  $modelName  The model class name
     * @param  int  $entityId  The ID of the entity to import
     * @return Model The imported model
     *
     * @throws \Exception If import fails
     */
    public function importData(array $transformedData, string $modelKey, string $modelName, int $entityId): Model
    {
        try {
            if (! class_exists($modelName)) {
                throw new \RuntimeException("App model class {$modelName} not found or not configured");
            }

            $identifier = $this->getIdentifier($modelKey, $entityId);

            // Find existing model or create new one
            $model = $modelName::where($identifier)->first();

            if ($model) {
                // Update existing model
                $model->fill($transformedData);
            } else {
                // Create new model
                $model = new $modelName($transformedData);
            }

            $this->persistQuietly($model);

            $this->logger->info("{$modelName} with ID {$entityId} imported successfully. Local ID: {$model->id} {$model->name}");

            return $model;
        } catch (\Exception $e) {
            $this->logger->error("Error importing {$modelName} with ID {$entityId}: ".$e->getMessage());
            throw $e;
        }
    }

    /**
     * Import UGC data with update-if-newer semantics: create the record if it doesn't exist
     * yet; if it does, update it only when Geohub's updated_at is more recent than the
     * geohub_synced_at timestamp stored locally at the last import. Otherwise leave the
     * local record untouched.
     *
     * Differs from importData() (used by EC/Layer/Taxonomy), which always overwrites the
     * local record on every reimport, and from the discarded create-only approach previously
     * considered for UGC content.
     *
     * @param  array  $transformedData  The data to persist, without geohub_synced_at (added here)
     * @param  string|null  $geohubUpdatedAt  Raw updated_at value from Geohub for this record
     */
    public function importUgcData(array $transformedData, string $modelKey, string $modelName, int $entityId, ?string $geohubUpdatedAt): Model
    {
        if (! class_exists($modelName)) {
            throw new \RuntimeException("Model class {$modelName} not found or not configured");
        }

        $identifier = $this->getIdentifier($modelKey, $entityId);
        $model = $modelName::where($identifier)->first();

        if ($model) {
            $lastSyncedAt = $model->properties['geohub_synced_at'] ?? null;

            if ($geohubUpdatedAt && $lastSyncedAt && ! Carbon::parse($geohubUpdatedAt)->gt(Carbon::parse($lastSyncedAt))) {
                $this->logger->info("{$modelName} with geohub ID {$entityId} not updated: not modified on Geohub since last sync.");

                return $model;
            }
        }

        $transformedData['properties']['geohub_synced_at'] = now()->toIso8601String();

        if ($model) {
            $model->fill($transformedData);
        } else {
            $model = new $modelName($transformedData);
        }

        $this->persistQuietly($model);

        $this->logger->info("{$modelName} with geohub ID {$entityId} imported/updated successfully. Local ID: {$model->id}");

        return $model;
    }

    /**
     * Salva un modello senza eventi Eloquent, per non far partire gli observer durante l'import
     * da Geohub (per esempio la rigenerazione dei PBF): il dispatcher degli eventi è spento
     * intorno a saveQuietly(), così non scatta nemmeno altro in ascolto sugli eventi del modello.
     *
     * Gli observer restano spenti, ma la regola su `properties.name` di AbstractObserver::saving()
     * si applica comunque: senza, i modelli importati restano senza nome nei dati letti dall'app
     * (oc:8677).
     */
    private function persistQuietly(Model $model): void
    {
        AbstractObserver::syncNameIntoProperties($model);

        $model::unsetEventDispatcher();
        $model->saveQuietly();
        $model::setEventDispatcher(app('events'));
    }

    public function getModelInstance(string $tableName): Model
    {
        $modelClass = $this->importMapping[$this->getModelKeyForTable($tableName)]['namespace'];

        return new $modelClass;
    }

    /**
     * La chiave del mapping (es. ec_track) della tabella Geohub.
     *
     * @throws \InvalidArgumentException Se la tabella non è mappata
     */
    private function getModelKeyForTable(string $tableName): string
    {
        $modelKey = collect($this->importMapping)
            ->search(fn (array $mapping) => ($mapping['geohub_table'] ?? null) === $tableName);

        if ($modelKey === false) {
            throw new \InvalidArgumentException("No model mapping found for table: {$tableName}");
        }

        return $modelKey;
    }

    // ------------------------------------------------------------------
    // Helper Methods
    // ------------------------------------------------------------------

    /**
     * Create a job instance for the given model and ID
     *
     * @param  string  $modelKey  The model key
     * @param  int  $id  The ID of the entity
     * @param  array  $data  Additional data to pass to the job
     * @return BaseImportJob The job instance
     */
    public function createJob(string $modelKey, int $geohubModelId, array $data = []): BaseImportJob
    {
        $jobClass = $this->importMapping[$modelKey]['job'];

        return new $jobClass($geohubModelId, $data);
    }

    /**
     * Create multiple jobs for a list of IDs
     *
     * @param  string  $modelKey  The model key
     * @param  array  $ids  The IDs to create jobs for
     * @param  array  $data  Additional data to pass to the jobs
     * @return array Array of job instances
     */
    protected function createJobsForIds(string $modelKey, array $geohubModelIds, array $data = []): array
    {
        $jobs = [];
        foreach ($geohubModelIds as $geohubModelId) {
            $jobs[] = $this->createJob($modelKey, $geohubModelId, $data);
        }

        return $jobs;
    }

    /**
     * Validate that the given model exists in the import models configuration
     *
     * @param  string  $model  The model to validate
     *
     * @throws \InvalidArgumentException If the model is not supported
     */
    protected function validateModelExists(string $model): void
    {
        if (! array_key_exists($model, $this->importMapping)) {
            throw new \InvalidArgumentException("Unsupported model: {$model}");
        }
    }

    /**
     * Get the IDs of entities to import for a specific model
     *
     * @param  string  $model  The model type
     * @param  ?array  $wheres  The where conditions to apply
     * @param  ?array  $data  Additional data (e.g., app_user_id for ec_media)
     * @return array The IDs to import
     *
     * @throws \InvalidArgumentException If the model is not supported
     */
    public function getGeohubIdsToImport(string $modelKey, ?array $wheres, ?array $data = null): array
    {
        $this->logger->info("🔍 getGeohubIdsToImport called for model: {$modelKey}, wheres: ".json_encode($wheres).', data: '.json_encode($data));

        $connection = $this->dbConnection->table($this->importMapping[$modelKey]['geohub_table']);

        if (! $wheres) {
            // Caso speciale per ec_media: importiamo solo i media associati a track e POI dell'app
            if ($modelKey === 'ec_media' && isset($data['app_user_id'])) {
                $this->logger->info("🔍 Calling getEcMediaIdsForApp with app_user_id: {$data['app_user_id']}");

                return $this->getEcMediaIdsForApp($data['app_user_id']);
            }

            return $connection->pluck('id')->toArray();
        }

        foreach ($wheres as $column => $value) {
            if (is_array($value)) {
                $connection->whereIn($column, $value);
            } else {
                $connection->where($column, $value);
            }
        }

        return $connection->pluck('id')->toArray();
    }

    /**
     * Get the IDs of ec_media associated with tracks and pois of the current app:
     * feature_image of the tracks (of the app user or in the app layers) and gallery of the ones
     * that have a feature_image, feature_image and gallery of the pois of the app user (oc:8678).
     *
     * @param  int  $appUserId  The user ID of the app
     * @return array The IDs of ec_media to import
     */
    private function getEcMediaIdsForApp(int $appUserId): array
    {
        // Prima trova l'app nel database geohub per ottenere l'user_id corretto
        $app = $this->dbConnection->table('apps')->where('user_id', $appUserId)->first();
        if (! $app) {
            $this->logger->info("App not found for user {$appUserId} in geohub database");

            return [];
        }

        $this->logger->info("Found app {$app->id} with geohub user_id: {$appUserId}");

        // Trova tutti i track dell'app corrente (sia quelli dell'user dell'app che quelli associati all'app)
        $appTracks = $this->dbConnection->table('ec_tracks')
            ->where('user_id', $appUserId)
            ->whereNotNull('feature_image')
            ->pluck('feature_image')
            ->toArray();

        // Trova anche i track associati all'app tramite la tabella di relazione
        $appTracksViaRelation = $this->dbConnection->table('ec_track_layer')
            ->join('layers', 'ec_track_layer.layer_id', '=', 'layers.id')
            ->where('layers.app_id', $app->id)
            ->join('ec_tracks', 'ec_track_layer.ec_track_id', '=', 'ec_tracks.id')
            ->whereNotNull('ec_tracks.feature_image')
            ->pluck('ec_tracks.feature_image')
            ->toArray();

        // Combina i due array
        $allAppTracks = array_unique(array_merge($appTracks, $appTracksViaRelation));

        // Senza tracce con copertina le query sui media delle tracce restituiscono liste vuote,
        // ma i media dei POI vanno cercati comunque (oc:8678): niente ritorno anticipato.
        if (empty($allAppTracks)) {
            $this->logger->info("No tracks with feature_image found for app user {$appUserId}");
        }

        // Trova tutti i media associati a questi track (feature_image)
        $mediaIds = $this->dbConnection->table('ec_media')
            ->whereIn('id', $allAppTracks)
            ->pluck('id')
            ->toArray();

        // Trova anche i media associati tramite la tabella di relazione ec_media_ec_track
        $mediaViaRelation = $this->dbConnection->table('ec_media_ec_track')
            ->whereIn('ec_track_id', $this->getTrackIdsFromMediaIds($allAppTracks))
            ->pluck('ec_media_id')
            ->toArray();

        // Trova anche i media che sono feature_image dei track associati all'app
        // (indipendentemente dal loro user_id)
        $trackIds = $this->dbConnection->table('ec_track_layer')
            ->join('layers', 'ec_track_layer.layer_id', '=', 'layers.id')
            ->where('layers.app_id', $app->id)
            ->pluck('ec_track_layer.ec_track_id')
            ->toArray();

        $featureImageMedia = $this->dbConnection->table('ec_tracks')
            ->whereIn('id', $trackIds)
            ->whereNotNull('feature_image')
            ->pluck('feature_image')
            ->toArray();

        // Copertina e galleria dei POI dell'app (oc:8678), con lo stesso criterio con cui
        // ImportAppJob sceglie i POI da importare: user_id dell'utente dell'app
        $appPois = $this->dbConnection->table('ec_pois')
            ->where('user_id', $appUserId)
            ->get(['id', 'feature_image']);

        $poiFeatureImages = $appPois->whereNotNull('feature_image')
            ->pluck('feature_image')
            ->toArray();

        $poiGalleryMedia = $this->dbConnection->table('ec_media_ec_poi')
            ->whereIn('ec_poi_id', $appPois->pluck('id')->toArray())
            ->pluck('ec_media_id')
            ->toArray();

        // Combina tutti i media
        $allMediaIds = array_values(array_unique(array_merge(
            $mediaIds,
            $mediaViaRelation,
            $featureImageMedia,
            $poiFeatureImages,
            $poiGalleryMedia
        )));

        $this->logger->info('Found '.count($allMediaIds)." ec_media associated with app tracks and pois (geohub user_id: {$appUserId})");

        return $allMediaIds;
    }

    /**
     * Get app ID from user ID
     */
    private function getAppIdFromUserId(int $userId): ?int
    {
        $app = $this->dbConnection->table('apps')->where('user_id', $userId)->first();

        return $app ? $app->id : null;
    }

    /**
     * Get track IDs from media IDs (feature_image)
     */
    private function getTrackIdsFromMediaIds(array $mediaIds): array
    {
        return $this->dbConnection->table('ec_tracks')
            ->whereIn('feature_image', $mediaIds)
            ->pluck('id')
            ->toArray();
    }

    /**
     * Get the identifier for the updateOrCreate method.
     *
     * @param  string  $modelKey  The model key
     * @param  int  $entityId  The ID of the entity to import
     * @return array The identifier
     */
    protected function getIdentifier(string $modelKey, int $entityId): array
    {
        return [
            $this->importMapping[$modelKey]['identifier'] ?? 'properties->geohub_id' => $entityId,
        ];
    }

    /**
     * Helper method to apply a transformer to a value.
     *
     * @param  mixed  $value  The value to transform
     * @param  array  $transformer  The transformer configuration
     * @return mixed The transformed value
     *
     * @throws \RuntimeException If the transformer class or method is not found
     */
    protected function applyTransformer(mixed $value, array $transformer): mixed
    {
        if (empty($transformer) || ! isset($transformer[0]) || ! isset($transformer[1])) {
            return $value;
        }

        $className = $transformer[0];
        $methodName = $transformer[1];

        if (! class_exists($className)) {
            throw new \RuntimeException("Transformer class {$className} not found");
        }

        $instance = new $className;

        if (! method_exists($instance, $methodName)) {
            throw new \RuntimeException("Method {$methodName} not found in transformer class {$className}");
        }

        return $instance->$methodName($value);
    }

    /**
     * Geohub's users.properties is jsonb, but arrives here as a raw JSON string — Laravel's
     * query builder never decodes jsonb columns, it hands back exactly what PDO returns. If
     * that raw string is passed straight to User::create(), the User model's own `array`
     * cast re-encodes it on save (json_encode of an already-JSON string), producing a
     * JSON-encoded string nested inside the column instead of the object itself — found
     * running a real import and hitting it live in AppAuthController::filterUserPrivacyByAppId(),
     * which expects an array and gets "Cannot access offset of type string on string".
     * Decoding here (once, before Eloquent ever sees it) avoids the double-encoding.
     */
    private function decodeJsonbProperties(array &$transformedData): void
    {
        if (isset($transformedData['properties']) && is_string($transformedData['properties'])) {
            $transformedData['properties'] = json_decode($transformedData['properties'], true) ?? [];
        }
    }

    /**
     * Check if a user exists in the local database and create it if it doesn't
     *
     * @param  int  $userId  The ID of the user to check
     * @return User The user object
     */
    public function checkUserExistence(int $userId): User
    {
        $geohubUser = $this->dbConnection->table('users')->where('id', $userId)->first();
        $shardUser = User::where('email', $geohubUser->email)->first();

        if (! $shardUser) {
            // make a diff between geohubUser and User model
            // Exclude app_id: same column name on both sides, incompatible meaning (Geohub:
            // SKU string; Maphub: integer FK) — see checkUgcUserExistence() for the full
            // explanation. Applies here too since this path also runs unconditionally for
            // every app import, not just when UGC dependencies are requested.
            $diff = array_diff(array_keys((array) $geohubUser), Schema::getColumnListing('users'));
            $transformedData = array_diff_key((array) $geohubUser, array_flip($diff), array_flip(['app_id']));
            $this->decodeJsonbProperties($transformedData);
            $shardUser = User::create($transformedData);
        }

        // Il ruolo Editor non si assegna qui (oc:9209): vale per i contenuti di un'app, e
        // l'app di questo import non esiste ancora — la crea il job subito dopo, con questo
        // utente come owner. Lo assegna ImportAppJob::processDependencies(), che gira quando
        // l'app c'è e sa quale.
        return $shardUser;
    }

    /**
     * Trova il Tile per attribution, o lo crea se manca.
     *
     * MAI aggiornare un Tile esistente: `tiles` è globale, e TileObserver::saved() dispatcha
     * UpdateAppConfigJob per OGNI app collegata al tile. Un update durante l'import di una
     * app riscriverebbe il config di app non correlate. La creazione è sicura (apps() vuota).
     *
     * `label` è json NOT NULL con HasTranslations: va scritta come array di traduzioni, mai
     * come stringa nuda.
     *
     * Il match ignora server_xyz: se un Tile locale omonimo punta altrove, l'app viene
     * agganciata a quel basemap. Limite noto, vedi overview → Rischi.
     */
    public function resolveTile(string $attribution, string $serverXyz): Tile
    {
        $tile = Tile::where('attribution', $attribution)->first();

        if ($tile) {
            return $tile;
        }

        $this->logger->info("Tile '{$attribution}' assente in locale: creato dall'import Geohub con label grezza e senza icona", [
            'attribution' => $attribution,
            'server_xyz' => $serverXyz,
        ]);

        try {
            // DB::transaction(), non un create() nudo: su Postgres, una violazione di
            // constraint dentro una transazione già aperta (es. il job gira dentro una
            // transazione, o nei test con DatabaseTransactions) manda l'INTERA transazione in
            // stato "aborted" — ogni query successiva fallisce finché non c'è un ROLLBACK,
            // compresa la rilettura di recupero nel catch sotto. Wrappare qui crea una
            // SAVEPOINT (Laravel la usa automaticamente per una transazione annidata): un
            // fallimento la rilascia da sola, lasciando la transazione esterna utilizzabile.
            // Verificato dal vivo: senza questo, il test di regressione falliva con "current
            // transaction is aborted" proprio sulla query di recupero, non sulla create().
            return DB::transaction(fn () => Tile::create([
                'attribution' => $attribution,
                'label' => ['it' => $attribution, 'en' => $attribution],
                'server_xyz' => $serverXyz,
                'icon' => null,
                'link' => null,
            ]));
        } catch (QueryException $e) {
            // 'attribution' è unique a DB: due import concorrenti (app diverse, stesso basemap
            // mancante) possono superare entrambi il check "non esiste" sopra e collidere qui.
            // Non è una vera race applicativa da risolvere con un lock — basta rileggere la
            // riga che l'altro processo ha appena creato, invece di far fallire l'intero job.
            $tile = Tile::where('attribution', $attribution)->first();

            if (! $tile) {
                throw $e;
            }

            return $tile;
        }
    }

    /**
     * Assign the Editor role to the user if they have no roles yet.
     *
     * @param  User  $user  The user to assign the role to
     */
    /**
     * @param  int|null  $appId  L'app per cui vale il ruolo. Senza, vale l'unica app dello shard;
     *                           dove sono più di una la scrittura si ferma invece di sceglierne una.
     */
    public function assignEditorRole(User $user, ?int $appId = null): void
    {
        if ($user->roles->isNotEmpty()) {
            return;
        }

        $role = Role::where('name', 'Editor')->first();
        if (! $role) {
            RolesAndPermissionsService::seedDatabase();
            $role = Role::where('name', 'Editor')->first();
        }

        $user->assignRole($role->name, ...array_filter([$appId]));
    }

    /**
     * Assign the Administrator role to the user
     *
     * @param  User  $user  The user to assign the role to
     */
    protected function assignAdministratorRole(User $user): void
    {
        $role = Role::where('name', 'Administrator')->first();
        if (! $role) {
            RolesAndPermissionsService::seedDatabase();
            $role = Role::where('name', 'Administrator')->first();
        }

        $user->assignRole($role);
    }

    /**
     * Check if a UGC author exists in the local database and create it if it doesn't.
     *
     * Differs from checkUserExistence(): assigns the Contributor role instead of Editor,
     * since UGC authors are end users, not app owners.
     *
     * @param  int  $userId  The ID of the GeoHub user to check
     * @return User The user object
     */
    public function checkUgcUserExistence(int $userId): User
    {
        $geohubUser = $this->dbConnection->table('users')->where('id', $userId)->first();

        if (! $geohubUser || empty($geohubUser->email)) {
            // Without a real email we can't reliably dedupe by it below: two different
            // Geohub users who both happen to have a null/empty email would otherwise
            // silently collapse into the same local account the second time this runs.
            throw new \RuntimeException("Geohub user {$userId} not found or has no email — cannot map UGC author.");
        }

        $shardUser = User::where('email', $geohubUser->email)->first();

        if (! $shardUser) {
            // Exclude app_id from the copy: on Geohub it's a per-user SKU string (which app
            // they signed up on), on Maphub it's an integer FK — same column name, unrelated
            // meaning. Copying it verbatim fails the insert with a type error (found running
            // the real e2e import) and poisons the enclosing transaction for every later query.
            $diff = array_diff(array_keys((array) $geohubUser), Schema::getColumnListing('users'));
            $transformedData = array_diff_key((array) $geohubUser, array_flip($diff), array_flip(['app_id']));
            $this->decodeJsonbProperties($transformedData);

            try {
                $shardUser = User::create($transformedData);
            } catch (QueryException $e) {
                // SQLSTATE 23505 = unique_violation (Postgres) — portable across Laravel
                // versions, unlike UniqueConstraintViolationException (11+ only), which
                // wm-package's own composer.json range (^10 || ^11 || ^12 || ^13) doesn't
                // guarantee for every consumer.
                if ($e->getCode() !== '23505') {
                    throw $e;
                }

                // A concurrent UGC import job for the same author (different POI/track,
                // same batch on Horizon) may have created this user between the lookup
                // above and this create — reload it instead of failing this job. But the
                // violation could also be on a different unique column (e.g. fiscal_code):
                // only treat this as recovered if the email reload actually finds someone,
                // otherwise this isn't the race we expect and the real error is rethrown.
                $shardUser = User::where('email', $geohubUser->email)->first();

                if (! $shardUser) {
                    throw $e;
                }
            }
        }

        $this->assignContributorRole($shardUser);

        return $shardUser;
    }

    /**
     * Assign the Contributor role to the user if they have no roles yet.
     *
     * @param  User  $user  The user to assign the role to
     */
    protected function assignContributorRole(User $user): void
    {
        if ($user->roles->isNotEmpty()) {
            return;
        }

        $role = Role::where('name', 'Contributor')->first();
        if (! $role) {
            RolesAndPermissionsService::seedDatabase();
            $role = Role::where('name', 'Contributor')->first();
        }

        try {
            $user->assignRole($role);
        } catch (QueryException $e) {
            // SQLSTATE 23505 = unique_violation (Postgres). A concurrent UGC import job for
            // the same author (different POI/track, same batch on Horizon) may attach this
            // role between the isNotEmpty() check above and this attach() — model_has_roles
            // has a composite primary key on (role_id, model_id, model_type), so the second
            // attach() violates it. Not an error if the role ended up assigned anyway;
            // otherwise this isn't the race we expect and the real error is rethrown.
            if ($e->getCode() !== '23505' || $user->fresh()->roles->isEmpty()) {
                throw $e;
            }
        }
    }

    /**
     * Transform data fields using mapping configuration
     *
     * @param  array  $data  The data to transform
     * @param  array  $fieldMapping  The field mapping configuration
     * @return array The transformed data
     */
    protected function transformMappedFields(array $data, array $fieldMapping): array
    {
        $transformed = [];

        foreach ($fieldMapping as $target => $source) {
            if (is_array($source) && isset($source['field']) && isset($source['transformer'])) {
                $value = $data[$source['field']] ?? null;
                $transformed[$target] = $this->applyTransformer($value, $source['transformer']);
            } elseif (is_string($source)) {
                $transformed[$target] = $data[$source] ?? null;
            }
        }

        return $transformed;
    }

    /**
     * Transform the fields of the data using mapping configuration
     *
     * @param  array  $data  The data to transform
     * @param  string  $modelKey  The model key
     * @return array The transformed data
     */
    public function transformFields(array $data, string $modelKey): array
    {
        return $this->transformMappedFields(
            $data,
            $this->importMapping[$modelKey]['fields'] ?? []
        );
    }

    /**
     * Transform the properties of the data
     *
     * @param  array  $data  The data to transform
     * @param  string  $modelKey  The model key
     * @return array The transformed data
     */
    public function transformProperties(array $data, string $modelKey): array
    {
        $transformedProperties = [];

        // Opt-in (see ugc_poi/ugc_track): merge a whole Geohub jsonb column flat into the
        // local properties, instead of (or in addition to) cherry-picking individual fields
        // via 'mapping' below. Geohub shapes this column differently per app (custom UGC
        // acquisition forms), so a fixed field-by-field mapping can't anticipate everything
        // it might contain — merging it verbatim avoids silently dropping whatever a given
        // app's form asks for.
        if (isset($this->importMapping[$modelKey]['properties']['merge_raw_field'])) {
            $rawField = $this->importMapping[$modelKey]['properties']['merge_raw_field'];
            $transformedProperties = app(DataTransformer::class)->jsonToArray($data[$rawField] ?? null);
        }

        if (isset($this->importMapping[$modelKey]['properties']['mapping'])) {
            $transformedProperties = array_merge(
                $transformedProperties,
                $this->transformMappedFields($data, $this->importMapping[$modelKey]['properties']['mapping'])
            );
        }

        // Add standard properties (always win over both the raw merge and 'mapping' above,
        // so nothing Geohub's own payload happens to contain can shadow our own bookkeeping)
        $transformedProperties['geohub_id'] = $data['id'] ?? null;
        $transformedProperties['geohub_synced_at'] = Carbon::now()->toIso8601String();

        return $transformedProperties;
    }

    /**
     * Associate ec_pois with the given model
     *
     * @param  string  $modelKey  The model key
     * @param  int  $modelId  The ID of the model
     * @return array The IDs of the associated ec_pois
     */
    /**
     * Get associated EcPoi IDs with order information
     *
     * @param  string  $modelKey  The model key
     * @param  int  $modelId  The ID of the model
     * @return array The IDs of the associated ec_pois with order values
     */
    public function getAssociatedEcPoisIDs(string $modelKey, int $modelId): array
    {
        $ecPoiRelation = $this->importMapping[$modelKey]['relations']['ec_pois'];
        $pivotData = $this->dbConnection->table($ecPoiRelation['pivot_table'])
            ->where($ecPoiRelation['foreign_key'], $modelId)
            ->select('ec_poi_id', 'order')
            ->get();

        $ecPoiGeohubIds = $pivotData->pluck('ec_poi_id')->toArray();
        $orderMapping = $pivotData->pluck('order', 'ec_poi_id')->toArray();

        $ecPois = EcPoi::whereIn('properties->geohub_id', $ecPoiGeohubIds)->get();

        $result = [];
        foreach ($ecPois as $ecPoi) {
            $geohubId = $ecPoi->properties['geohub_id'];
            $result[$ecPoi->id] = $orderMapping[$geohubId] ?? 0;
        }

        return $result;
    }

    /**
     * Get the records to import for a taxonomy morphable model
     *
     * @param  string  $modelKey  The model key
     * @param  int  $modelId  The ID of the model
     * @return Collection The records to import
     */
    public function getTaxonomyMorphableRecords(string $modelKey, int $modelId): Collection
    {
        $relations = $this->importMapping[$modelKey]['relations'];
        $morphableTable = $relations['morphable_table'];
        $foreignKey = $relations['foreign_key'];
        $morphableIdKey = $relations['morphable_id'];
        $morphableTypeKey = $relations['morphable_type'];
        $morphableModels = $relations['morphable_models'];
        $pivotColumns = $relations['pivot_columns'] ?? [];

        $morphableRecords = $this->dbConnection->table($morphableTable)
            ->where($foreignKey, $modelId)
            ->get();

        if ($morphableRecords->isEmpty()) {
            return collect();
        }

        // Group records by model type for batch queries
        $groupedRecords = $morphableRecords->groupBy($morphableTypeKey);
        $results = collect();

        foreach ($groupedRecords as $modelType => $records) {
            $modelName = Str::snake(class_basename($modelType));

            if (! isset($morphableModels[$modelName])) {
                continue;
            }

            $modelClass = $morphableModels[$modelName];
            $morphableIds = $records->pluck($morphableIdKey)->toArray();
            $geohubIdColumn = str_contains($modelName, 'media') ? 'custom_properties->geohub_id' : 'properties->geohub_id';

            // Una tassonomia diffusa su Geohub (es. un'attività comune) può essere associata a
            // decine di migliaia di entità in tutto Geohub, non solo nell'app che si sta
            // importando: $morphableIds arriva da una query globale sulla pivot table Geohub,
            // senza alcun filtro per app. Un whereIn() unico su tutti quegli id supera il
            // limite di bind parameter di PDO/PostgreSQL (65535) e fa fallire l'intero job. Si
            // suddivide in blocchi da 5000 id, ben sotto il limite, e si uniscono i risultati.
            $models = collect();
            foreach (array_chunk($morphableIds, 5000) as $morphableIdsChunk) {
                $models = $models->merge($modelClass::whereIn($geohubIdColumn, $morphableIdsChunk)->get());
            }

            // Map records to their corresponding models
            foreach ($records as $record) {
                $morphableId = $record->{$morphableIdKey};
                $model = $models->first(function ($m) use ($morphableId, $modelName) {
                    $geohubId = $modelName === 'ec_media'
                        ? $m->custom_properties['geohub_id'] ?? null
                        : $m->properties['geohub_id'] ?? null;

                    return $geohubId == $morphableId;
                });

                if ($model && ! empty($pivotColumns)) {
                    $model->pivot_data = $this->extractPivotData($record, $pivotColumns);
                }

                if ($model) {
                    $results->push($model);
                }
            }
        }

        return $results;
    }

    /**
     * Get the taxonomy records (resolved locally) associated on Geohub with a single morphable
     * record, given the morphable's own geohub_id. Symmetric to getTaxonomyMorphableRecords():
     * that method starts from a local taxonomy and finds its morphable children (used by the
     * dedicated taxonomy import jobs); this one starts from a single child already known to
     * exist locally and finds its taxonomies — used to sync taxonomy pivots from inside the
     * child's own import job (e.g. ImportEcPoiJob), right after the child model exists, for
     * morphables whose Geohub row has no embedded taxonomy column (e.g. ec_pois).
     *
     * @param  string  $taxonomyModelKey  The taxonomy model key (e.g. 'taxonomy_theme')
     * @param  string  $morphableType  The literal Geohub morphable type string (e.g. 'App\Models\EcPoi')
     * @param  int  $morphableGeohubId  The Geohub id of the child record
     * @return Collection The locally resolved taxonomy models, each with ->pivot_data set when
     *                    the relation config declares pivot_columns
     */
    public function getTaxonomyRecordsForMorphable(string $taxonomyModelKey, string $morphableType, int $morphableGeohubId): Collection
    {
        [$morphableTable, $foreignKey, $morphableIdKey, $morphableTypeKey] = $this->getTaxonomyRelationsConfig($taxonomyModelKey);
        $pivotColumns = $this->importMapping[$taxonomyModelKey]['relations']['pivot_columns'] ?? [];

        $pivotRecords = $this->dbConnection->table($morphableTable)
            ->where($morphableTypeKey, $morphableType)
            ->where($morphableIdKey, $morphableGeohubId)
            ->get();

        if ($pivotRecords->isEmpty()) {
            return collect();
        }

        $taxonomyModelClass = $this->importMapping[$taxonomyModelKey]['namespace'];
        $taxonomyGeohubIds = $pivotRecords->pluck($foreignKey)->unique()->values();

        $taxonomies = $taxonomyModelClass::whereIn('properties->geohub_id', $taxonomyGeohubIds)
            ->get()
            ->keyBy(fn ($taxonomy) => $taxonomy->properties['geohub_id'] ?? null);

        $results = collect();

        foreach ($pivotRecords as $pivotRecord) {
            $taxonomy = $taxonomies->get($pivotRecord->{$foreignKey});

            if (! $taxonomy) {
                $this->logger->warning("[child_side_sync] Taxonomy not yet imported locally: {$taxonomyModelKey} geohub_id={$pivotRecord->{$foreignKey}} (morphable_type={$morphableType}, morphable_geohub_id={$morphableGeohubId})");

                continue;
            }

            if (! empty($pivotColumns)) {
                $taxonomy->pivot_data = $this->extractPivotData($pivotRecord, $pivotColumns);
            }

            $results->push($taxonomy);
        }

        return $results;
    }

    /**
     * Extract the 4 relation-config keys shared by every "child-side" taxonomy pivot lookup
     * (morphable_table, foreign_key, morphable_id, morphable_type) from import_mapping, in a
     * fixed order for list() destructuring. Used by getTaxonomyRecordsForMorphable() and
     * getUsedTaxonomyGeohubIdsForApp() (see oc:8094) — not by the pre-existing
     * getTaxonomyMorphableRecords() above, left untouched.
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function getTaxonomyRelationsConfig(string $taxonomyModelKey): array
    {
        $relations = $this->importMapping[$taxonomyModelKey]['relations'];

        return [
            $relations['morphable_table'],
            $relations['foreign_key'],
            $relations['morphable_id'],
            $relations['morphable_type'],
        ];
    }

    /**
     * Get the Geohub taxonomy ids (of the given type) actually referenced by this app — by the
     * App itself, or by any EcTrack/EcPoi/EcMedia/Layer belonging to it. Used to scope the
     * dedicated taxonomy import job (see oc:8094) instead of importing every taxonomy row on
     * Geohub regardless of whether this app uses it. Covers all 5 morphable types the taxonomy
     * pivots support — not just EcTrack/EcPoi (the only two with a child-side sync channel) —
     * so EcMedia/Layer/App (which have no such channel and rely solely on the dedicated job)
     * are not starved of taxonomy master records they need.
     *
     * @param  string  $taxonomyModelKey  The taxonomy model key (e.g. 'taxonomy_theme')
     * @param  int  $appGeohubId  The Geohub id of the app being imported
     * @param  int|null  $appUserId  The Geohub user_id owning the app (null skips the
     *                               EcTrack/EcPoi/EcMedia checks, App/Layer are still checked)
     * @return array<int> The Geohub taxonomy ids actually used by this app
     */
    public function getUsedTaxonomyGeohubIdsForApp(string $taxonomyModelKey, int $appGeohubId, ?int $appUserId): array
    {
        [$morphableTable, $foreignKey, $morphableIdKey, $morphableTypeKey] = $this->getTaxonomyRelationsConfig($taxonomyModelKey);

        $morphableIdsByType = [
            self::GEOHUB_MORPHABLE_TYPES['app'] => [$appGeohubId],
            self::GEOHUB_MORPHABLE_TYPES['ec_track'] => $appUserId !== null
                ? $this->dbConnection->table('ec_tracks')->where('user_id', $appUserId)->pluck('id')->toArray()
                : [],
            self::GEOHUB_MORPHABLE_TYPES['ec_poi'] => $appUserId !== null
                ? $this->dbConnection->table('ec_pois')->where('user_id', $appUserId)->pluck('id')->toArray()
                : [],
            self::GEOHUB_MORPHABLE_TYPES['ec_media'] => $appUserId !== null
                ? $this->getEcMediaIdsForApp($appUserId)
                : [],
            self::GEOHUB_MORPHABLE_TYPES['layer'] => $this->dbConnection->table('layers')->where('app_id', $appGeohubId)->pluck('id')->toArray(),
        ];

        // Ogni tipo genera sempre la propria clausola OR, anche con un id-set vuoto:
        // whereIn($col, []) valuta correttamente "nessuna corrispondenza" (comportamento Laravel
        // verificato), quindi anche nel caso limite di tutti e 5 i set vuoti la query ritorna
        // zero righe — non serve un array_filter()/empty() precedente per evitare una query
        // inutile, e filtrare a monte rischierebbe una WHERE senza alcuna condizione (closure
        // vuota) se TUTTI i tipi venissero rimossi, che restituirebbe ogni riga della pivot
        // invece di zero.
        $query = $this->dbConnection->table($morphableTable);
        $query->where(function ($outer) use ($morphableIdsByType, $morphableTypeKey, $morphableIdKey) {
            foreach ($morphableIdsByType as $type => $ids) {
                $outer->orWhere(function ($inner) use ($type, $ids, $morphableTypeKey, $morphableIdKey) {
                    $inner->where($morphableTypeKey, $type)->whereIn($morphableIdKey, $ids);
                });
            }
        });

        return $query->pluck($foreignKey)->unique()->values()->all();
    }

    /**
     * Associate layers with taxonomy activities based on relationships in the Geohub database
     *
     * @param  string  $taxonomyKey  The taxonomy key (e.g. 'taxonomy_activity')
     * @param  Model  $model  The layer model to associate taxonomies with
     */
    public function associateLayersWithTaxonomy(string $taxonomyKey, Model $model): void
    {
        $config = $this->getRelationConfig('layer', $taxonomyKey);
        $relationTable = $config['pivot_table'];
        $foreignKey = $config['foreign_key'];
        $morphableTypeKey = $config['morphable_type']['key'];
        $morphableTypeValue = $config['morphable_type']['value'];
        $pivotColumns = $config['pivot_columns'] ?? [];

        $taxonomyRelations = $this->dbConnection->table($relationTable)
            ->where($foreignKey, $model->properties['geohub_id'])
            ->where($morphableTypeKey, $morphableTypeValue)
            ->get();

        foreach ($taxonomyRelations as $relation) {
            $pivotData = $this->extractPivotData($relation, $pivotColumns);
            $relationExists = $model->taxonomyActivities()
                ->where('properties->geohub_id', $relation->taxonomy_activity_id)
                ->exists();

            if (! $relationExists) {
                $taxonomyActivity = TaxonomyActivity::where('properties->geohub_id', $relation->taxonomy_activity_id)->first();
                if ($taxonomyActivity) {
                    $model->taxonomyActivities()->attach($taxonomyActivity->id, $pivotData);
                }
            } else {
                $model->taxonomyActivities()->updateExistingPivot($model->id, $pivotData);
            }
        }
    }

    public function associateLayersWithMedia(Model $model): void
    {
        Log::info("🖼️ ASSOCIATE LAYERS WITH MEDIA - Layer ID: {$model->id}, Geohub ID: {$model->properties['geohub_id']}");

        // 1. Controlla se il layer ha già una feature_image associata nel database Geohub
        $layerFeatureImage = $this->dbConnection->table('layers')
            ->where('id', $model->properties['geohub_id'])
            ->whereNotNull('feature_image')
            ->first();

        if ($layerFeatureImage && $layerFeatureImage->feature_image) {
            Log::info("✅ Layer already has feature_image in Geohub: {$layerFeatureImage->feature_image}");

            return;
        }

        // 2. Se non ha feature_image, controlla taxonomy_activity con feature_image
        $featureImageMedia = $this->getFeatureImageFromTaxonomy($model, 'taxonomy_activity');

        // 3. Se nemmeno taxonomy_activity ha feature_image, controlla taxonomy_theme
        if (! $featureImageMedia) {
            $featureImageMedia = $this->getFeatureImageFromTaxonomy($model, 'taxonomy_theme');
        }
    }

    /**
     * Get feature image from taxonomy associated with the layer
     */
    private function getFeatureImageFromTaxonomy(Model $model, string $taxonomyKey): ?object
    {
        Log::info("🔍 Checking {$taxonomyKey} for feature_image");

        $taxonomyConfig = $this->getRelationConfig('layer', $taxonomyKey);
        $relationTable = $taxonomyConfig['pivot_table'];
        $primaryKey = $taxonomyConfig['key'];
        $foreignKey = $taxonomyConfig['foreign_key'];
        $morphableTypeKey = $taxonomyConfig['morphable_type']['key'];
        $morphableTypeValue = $taxonomyConfig['morphable_type']['value'];

        // Ottieni le relazioni taxonomy per questo layer
        $taxonomyRelations = $this->dbConnection->table($relationTable)
            ->where($foreignKey, $model->properties['geohub_id'])
            ->where($morphableTypeKey, $morphableTypeValue)
            ->get();

        foreach ($taxonomyRelations as $relation) {
            // Ottieni il nome della tabella e della colonna ID dalla configurazione
            $taxonomyTable = Str::plural($taxonomyKey);

            // Cerca taxonomy con feature_image nel database Geohub
            $taxonomy = $this->dbConnection->table($taxonomyTable)
                ->where('id', $relation->{$primaryKey})
                ->whereNotNull('feature_image')
                ->first();

            if ($taxonomy && $taxonomy->feature_image) {
                $ecMedia = $this->dbConnection->table('ec_media')
                    ->where('id', $taxonomy->feature_image)
                    ->first();

                if ($ecMedia && $ecMedia->url) {
                    return $this->addMediaFromUrlToLayer($model, $ecMedia);
                }
            }
        }

        return null;
    }

    /**
     * Add media from URL to layer using Spatie Media Library
     */
    private function addMediaFromUrlToLayer(Model $model, object $ecMedia): ?object
    {
        try {
            // Usa addMediaFromUrl di Spatie per aggiungere il media direttamente al layer
            $media = $model->addMediaFromUrl($ecMedia->url)
                ->usingName($ecMedia->name ?? 'Feature Image')
                ->withCustomProperties([
                    'geohub_id' => $ecMedia->id,
                ])
                ->toMediaCollection('default');

            Log::info("✅ Added media from URL to layer: {$media->id}");

            return $media;
        } catch (\Exception $e) {
            Log::error("❌ Failed to add media from URL {$ecMedia->url}: ".$e->getMessage());

            return null;
        }
    }

    /**
     * Associate layers with ec_track through taxonomy
     *
     * @param  string  $taxonomyKey  The taxonomy key (e.g. 'taxonomy_theme')
     * @param  Model  $model  The layer model to associate with ec_track
     */
    public function associateLayersWithEcTrack(string $taxonomyKey, Model $model): void
    {
        $this->logger->info("🔍 ASSOCIATE LAYERS WITH EC TRACK - Layer ID: {$model->id}, Geohub ID: {$model->properties['geohub_id']}, Taxonomy: {$taxonomyKey}");

        $config = $this->getRelationConfig('layer', $taxonomyKey);
        $relationTable = $config['pivot_table'];
        $key = $config['key'];
        $foreignKey = $config['foreign_key'];
        $morphableTypeKey = $config['morphable_type']['key'];
        $morphableTypeValue = $config['morphable_type']['value'];

        $this->logger->info("📊 Using relation table: {$relationTable}, key: {$key}, foreignKey: {$foreignKey}");

        $layerTaxonomyRelations = $this->dbConnection->table($relationTable)
            ->where($foreignKey, $model->properties['geohub_id'])
            ->where($morphableTypeKey, $morphableTypeValue)
            ->get();

        $this->logger->info('📋 Layer taxonomy relations found: '.$layerTaxonomyRelations->count());

        $totalTracksAssigned = 0;
        $totalTracksAlreadyAssigned = 0;
        $totalTracksNotFound = 0;

        foreach ($layerTaxonomyRelations as $relation) {
            $this->logger->info("🔗 Processing taxonomy relation: {$relation->{$key}}");

            $trackTaxonomyRelations = $this->dbConnection->table($relationTable)
                ->where($key, $relation->{$key})
                ->where($morphableTypeKey, 'App\\Models\\EcTrack')
                ->get();

            $this->logger->info("📋 Track taxonomy relations for {$relation->{$key}}: ".$trackTaxonomyRelations->count());

            foreach ($trackTaxonomyRelations as $trackRelation) {
                $ecTrackModelClass = config('wm-package.ec_track_model', 'App\Models\EcTrack');
                $ecTrack = $ecTrackModelClass::where('properties->geohub_id', $trackRelation->{$foreignKey})->first();

                if ($ecTrack) {
                    if ($this->attachEcModelToLayer($model, 'ecTracks', $ecTrack, $ecTrackModelClass)) {
                        $totalTracksAssigned++;
                        $this->logger->info("✅ Track assigned: Geohub ID {$trackRelation->{$foreignKey}} -> Local ID {$ecTrack->id}");
                    } else {
                        $totalTracksAlreadyAssigned++;
                        $this->logger->info("⚠️ Track already assigned: Geohub ID {$trackRelation->{$foreignKey}} -> Local ID {$ecTrack->id}");
                    }
                } else {
                    $totalTracksNotFound++;
                    $this->logger->warning("❌ Track not found locally: Geohub ID {$trackRelation->{$foreignKey}}");
                }
            }
        }

        $this->logger->info("📊 ASSOCIATION SUMMARY for Layer {$model->id} (Taxonomy: {$taxonomyKey}):");
        $this->logger->info("   • Tracks assigned: {$totalTracksAssigned}");
        $this->logger->info("   • Tracks already assigned: {$totalTracksAlreadyAssigned}");
        $this->logger->info("   • Tracks not found locally: {$totalTracksNotFound}");
        $this->logger->info('   • Final layer track count: '.$model->ecTracks()->count());
    }

    public function associateLayersWithEcPoi(Model $model): void
    {
        $geohubLayerId = $model->properties['geohub_id'];
        $this->logger->info("🔍 ASSOCIATE LAYERS WITH EC POI - Layer ID: {$model->id}, Geohub ID: {$geohubLayerId}");

        // Collect EcPoi geohub IDs from all three taxonomy mechanisms
        $geohubPoiIds = collect();
        $mechanisms = ['taxonomy_theme', 'taxonomy_where', 'taxonomy_poi_types'];

        foreach ($mechanisms as $configKey) {
            $config = $this->getRelationConfig('layer', $configKey);
            $table = $config['pivot_table'];
            $taxonomyIdCol = $config['key'];
            $morphableIdCol = $config['foreign_key'];
            $morphableTypeCol = $config['morphable_type']['key'];
            $layerTypeValue = $config['morphable_type']['value'];

            $layerTaxonomyIds = $this->dbConnection->table($table)
                ->where($morphableIdCol, $geohubLayerId)
                ->where($morphableTypeCol, $layerTypeValue)
                ->pluck($taxonomyIdCol);

            if ($layerTaxonomyIds->isEmpty()) {
                $this->logger->info("  [{$configKey}] No associations for layer {$geohubLayerId}");

                continue;
            }

            $poiIds = $this->dbConnection->table($table)
                ->whereIn($taxonomyIdCol, $layerTaxonomyIds)
                ->where($morphableTypeCol, 'App\\Models\\EcPoi')
                ->pluck($morphableIdCol);

            $this->logger->info("  [{$configKey}] {$layerTaxonomyIds->count()} term(s) → {$poiIds->count()} EcPoi ID(s)");
            $geohubPoiIds = $geohubPoiIds->merge($poiIds);
        }

        $geohubPoiIds = $geohubPoiIds->unique()->values();

        if ($geohubPoiIds->isEmpty()) {
            $this->logger->warning("⚠️ No EcPoi associations found for Layer {$model->id} (Geohub ID: {$geohubLayerId})");

            return;
        }

        $this->logger->info("📋 {$geohubPoiIds->count()} unique EcPoi geohub ID(s) to process");

        $totalAssigned = 0;
        $totalAlreadyAssigned = 0;
        $totalNotFound = 0;

        foreach ($geohubPoiIds as $geohubPoiId) {
            $ecPoi = EcPoi::where('properties->geohub_id', $geohubPoiId)->first();

            if (! $ecPoi) {
                $totalNotFound++;
                $this->logger->warning("❌ EcPoi not found locally: Geohub ID {$geohubPoiId}");

                continue;
            }

            if ($this->attachEcModelToLayer($model, 'ecPois', $ecPoi, 'App\\Models\\EcPoi')) {
                $totalAssigned++;
                $this->logger->info("✅ EcPoi assigned: Geohub ID {$geohubPoiId} → Local ID {$ecPoi->id}");
            } else {
                $totalAlreadyAssigned++;
            }
        }

        $this->logger->info("📊 SUMMARY for Layer {$model->id}: assigned={$totalAssigned}, already={$totalAlreadyAssigned}, not_found={$totalNotFound}, total=".$model->ecPois()->count());
    }

    /**
     * Attach a local EcTrack/EcPoi model to a layer via the given morph relation,
     * unless the association already exists. Returns true if a new attach happened.
     */
    private function attachEcModelToLayer(Model $layer, string $relationMethod, Model $ecModel, string $morphableTypeClass): bool
    {
        $alreadyExists = $layer->{$relationMethod}()
            ->where('layerable_type', $morphableTypeClass)
            ->where('layerable_id', $ecModel->id)
            ->exists();

        if ($alreadyExists) {
            return false;
        }

        $layer->{$relationMethod}()->attach($ecModel->id, ['created_at' => now(), 'updated_at' => now()]);

        return true;
    }

    public function handleOverlayLayers(Model $model): void
    {
        $config = $this->getRelationConfig('layer', 'overlay_layers');

        // Get all overlay layers from the database connection
        $overlayLayers = $this->dbConnection
            ->table('overlay_layers')
            ->select('*')
            ->get();

        foreach ($overlayLayers as $overlayLayer) {
            $association = $this->dbConnection
                ->table($config['pivot_table'])
                ->where($config['key'], $model->properties['geohub_id'])
                ->where($config['foreign_key'], $overlayLayer->id)
                ->where($config['morphable_type']['key'], $config['morphable_type']['value'])
                ->first();

            if ($association) {
                $this->mergeLayerWithOverlayLayer($model, $overlayLayer);
            } else {
                // TODO: If no association is found, create a new layer from the overlay layer. !IMPORTANT: handle the missing geometry in overlay_layers
                // $this->createNewLayerFromOverlayLayer($model, $overlayLayer);
            }
        }
    }

    protected function handleTranslatableAttributes(Model $model, array &$data): void
    {
        // Check if the model has the getTranslatableAttributes method
        if (! method_exists($model, 'getTranslatableAttributes')) {
            return;
        }

        $translatableAttributes = $model->getTranslatableAttributes();

        if (empty($translatableAttributes)) {
            return;
        }

        foreach ($translatableAttributes as $attribute) {
            if (isset($data[$attribute]) && is_string($data[$attribute])) {
                $decoded = json_decode($data[$attribute], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $data[$attribute] = $decoded;
                }
            }
        }
    }

    protected function mergeLayerWithOverlayLayer(Model $model, stdClass $overlayLayer): void
    {
        $updateData = [];

        if (! empty($overlayLayer->feature_collection)) {
            $featureCollection = $overlayLayer->feature_collection;

            // If the path is an external url, keep it as is
            if (filter_var($featureCollection, FILTER_VALIDATE_URL)) {
                $updateData['feature_collection'] = $featureCollection;
            }
            // Otherwise we need to download and upload to AWS
            else {
                $fileUrl = config('wm-package.clients.geohub.host').'/storage/'.$featureCollection;
                $fileContent = $this->downloadFileContent($fileUrl);

                if ($fileContent !== false) {
                    $this->storeFeatureCollectionOnAws($model, $fileContent);
                }
            }
        }

        if (! empty($overlayLayer->configuration)) {
            $updateData['configuration'] = $overlayLayer->configuration;
        }

        // Update the layer with the merged data if there's anything to update
        if (! empty($updateData)) {
            $model->update($updateData);
            Log::info("Layer {$model->id} updated with overlay layer {$overlayLayer->id} data");
        }
    }

    /**
     * Download a file from Geohub
     *
     * @param  string  $url  The URL of the file to download
     * @return string|false The file content or false if the file doesn't exist
     */
    protected function downloadFileContent(string $url): string|false
    {
        $contents = @file_get_contents($url);

        return $contents !== false ? $contents : false;
    }

    /**
     * Store a feature collection on AWS
     *
     * @param  Model  $model  The model to store the feature collection for
     * @param  string  $fileContent  The file content to store
     */
    protected function storeFeatureCollectionOnAws(Model $model, string $fileContent): void
    {
        $appId = $model->app_id ?? null;

        $storageService = StorageService::make();

        try {
            $path = $storageService->storeLayerFeatureCollection(
                $appId,
                $model->id,
                $fileContent
            );
        } catch (\Exception $e) {
            $this->logger->error('Error storing layer feature collection: '.$e->getMessage());
        }

        if ($path) {
            $model->feature_collection = $path;
            $model->save();
        }
    }

    /**
     * Extract pivot data from a relation object
     *
     * @param  object  $relation  The relation object
     * @param  array  $pivotColumns  The pivot columns to extract
     * @return array The extracted pivot data
     */
    protected function extractPivotData(object $relation, array $pivotColumns): array
    {
        $pivotData = [];
        foreach ($pivotColumns as $column) {
            if (property_exists($relation, $column)) {
                $pivotData[$column] = $relation->{$column};
            }
        }

        return $pivotData;
    }

    /**
     * Get configuration for a relation from import mapping
     *
     * @param  string  $modelKey  The model key
     * @param  string  $relationKey  The relation key
     * @return array The relation configuration
     */
    protected function getRelationConfig(string $modelKey, string $relationKey): array
    {
        return $this->importMapping[$modelKey]['relations'][$relationKey];
    }

    /**
     * Controlla se una coda specifica è vuota
     * Verifica sia Redis che Horizon per assicurarsi che non ci siano job in attesa o in esecuzione
     *
     * @param  string  $queueName  Nome della coda da controllare
     * @return bool True se la coda è vuota, false altrimenti
     */
    public function isQueueEmpty(string $queueName): bool
    {
        try {
            $appName = config('app.name', 'wm-package');
            $redis = Redis::connection();

            $queueKeyPrefix = "{$appName}_database_queues:{$queueName}";
            $horizonPrefix = "{$appName}_horizon:";

            $checkQueues = function () use ($redis, $queueKeyPrefix, $horizonPrefix, $queueName) {
                // Code Redis: attesa, delayed, reserved
                $pendingSize = (int) $redis->llen($queueKeyPrefix);
                $delayedSize = (int) $redis->zcard($queueKeyPrefix.':delayed');
                $reservedSize = (int) $redis->zcard($queueKeyPrefix.':reserved');

                if (($pendingSize + $delayedSize + $reservedSize) > 0) {
                    Log::info("Coda '{$queueName}' non vuota (pending={$pendingSize}, delayed={$delayedSize}, reserved={$reservedSize})");

                    return false;
                }

                // Horizon processing (job in esecuzione)
                $processingSize = (int) $redis->zcard($horizonPrefix.'processing');
                if ($processingSize > 0) {
                    $processingData = $redis->zrange($horizonPrefix.'processing', 0, -1);
                    foreach ($processingData as $jobData) {
                        $job = json_decode($jobData, true);
                        if (isset($job['queue']) && $job['queue'] === $queueName) {
                            Log::info("Coda '{$queueName}' ha job in processing su Horizon");

                            return false;
                        }
                    }
                }

                return true;
            };

            // Primo controllo
            if (! $checkQueues()) {
                return false;
            }

            // Breve attesa e secondo controllo per mitigare race conditions
            usleep(1500000); // 1.5 secondi

            if (! $checkQueues()) {
                return false;
            }

            Log::info("Coda '{$queueName}' è vuota (doppio check)");

            return true;
        } catch (\Exception $e) {
            Log::error("Errore nel controllo della coda '{$queueName}': ".$e->getMessage());

            // In caso di errore, assumiamo che la coda non sia vuota per sicurezza
            return false;
        }
    }
}
