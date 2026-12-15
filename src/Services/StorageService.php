<?php

namespace Wm\WmPackage\Services;

use Exception;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Wm\WmPackage\Enums\WmfeTrackVersion;

class StorageService extends BaseService
{
    /**
     * Scrive il JSON del dettaglio di una traccia nella versione di formato chiesta (oc:8997).
     */
    public function storeTrack(int $trackId, $contents, WmfeTrackVersion $version): string|false
    {
        $path = $this->getTrackPath($trackId, $version);

        return $this->getRemoteWfeDisk()->put($path, $contents) ? $path : false;
    }

    public function storeIcons(string $contents): string|false
    {
        $path = $this->getIconsPath();

        return $this->getRemoteWfeDisk()->put($path, $contents) ? $path : false;
    }

    public function storeAppIcons(int $appId, string $contents): string|false
    {
        $path = $this->getAppIconsPath($appId);

        return $this->getRemoteWfeDisk()->put($path, $contents) ? $path : false;
    }

    /**
     * Il JSON del dettaglio di una traccia nella versione senza numero: è quella che
     * `GET /api/ec/track/{id}` serve, e chi chiama non ha modo di chiederne un'altra (oc:8997).
     */
    public function getTrackGeojson(int $trackId, int $appId): ?string
    {
        return $this->getRemoteWfeDisk()->get($this->getTrackPath($trackId, WmfeTrackVersion::Legacy));
    }

    public function storePBF(int $appId, string $z, string $x, string $y, $pbfContent): string|false
    {
        $path = $this->getShardBasePath($appId)."pbf/{$z}/{$x}/{$y}.pbf";

        return $this->getRemoteWfeDisk()->put($path, $pbfContent) ? $path : false;
    }

    public function storeAppConfig(int $appId, string $contents): string|false
    {
        $path = $this->getAppConfigPath($appId);
        $a = $this->getRemoteWfeDisk()->put($path, $contents);
        $b = $this->getLocalAppConfigDisk()->put($path, $contents);

        return $a && $b ? $path : false;
    }

    /**
     * Cancella il JSON di una traccia in **tutte** le versioni conosciute, non solo in quelle che
     * lo shard sta scrivendo: una versione uscita dalla scrittura ha comunque i suoi file su S3, e
     * un file che resta è il dettaglio pubblico di un contenuto che non esiste più (oc:8997).
     */
    public function deleteTrack(int $trackId): bool
    {
        $deleted = true;

        foreach (WmfeTrackVersion::cases() as $version) {
            $path = $this->getTrackPath($trackId, $version);

            if ($this->getRemoteWfeDisk()->exists($path)) {
                $deleted = $this->getRemoteWfeDisk()->delete($path) && $deleted;
            }
        }

        return $deleted;
    }

    public function getAppConfigJson(int $appId): ?string
    {
        $path = $this->getAppConfigPath($appId);

        return $this->getRemoteWfeDisk()->get($path) ?? $this->getLocalAppConfigDisk()->get($path);
    }

    public function storePois(int $appId, string $contents): string|false
    {
        $path = $this->getPoisPath($appId);
        $a = $this->getRemoteWfeDisk()->put($path, $contents);
        $b = $this->getLocalPoisDisk()->put($path, $contents);

        return $a && $b ? $path : false;
    }

    public function getPoisGeojson(int $appId): ?string
    {
        $path = $this->getPoisPath($appId);

        return $this->getRemoteWfeDisk()->get($path) ?? $this->getLocalPoisDisk()->get($path);
    }

    public function storeAppQrCode(int $appId, string $svg): string|false
    {
        $path = $this->getShardBasePath($appId).'qrcode/webapp-qrcode.svg';

        return $this->getPublicDisk()->put($path, $svg) ? $path : false;
    }

    /**
     * Upload an existing image to the s3 bucket
     * Copied (and updated) from geomixer
     *
     * @param  string  $imagePath  the path of the image to upload
     * @return string the uploaded image url
     *
     * @throws Exception
     */
    // public function storeEcMediaImage(string $imagePath): string
    // {
    //     if (! file_exists($imagePath)) {
    //         throw new Exception("The image $imagePath does not exists");
    //     }

    //     $filename = pathinfo($imagePath)['filename'].'.'.pathinfo($imagePath)['extension'];

    //     $path = 'EcMedia/'.$filename;

    //     $disk = $this->getEcMediaDisk();
    //     $disk->put($path, file_get_contents($imagePath));

    //     return $disk->url($path);
    // }

    // public function storeLocalEcMediaImage(EcMedia $ecMedia): bool
    // {
    //     return $this->getPublicDisk()->put($ecMedia->path, file_get_contents($ecMedia->url));
    // }

    // public function getLocalEcMediaImagePath(EcMedia $ecMedia): string
    // {
    //     return $this->getPublicDisk()->path($ecMedia->path);
    // }

    // public function getLocalImageUrl(string $relativePath): string|false
    // {
    //     if (! $this->getPublicDisk()->exists($relativePath)) {
    //         return false;
    //     }

    //     return $this->getPublicDisk()->url($relativePath);
    // }

    // public function deleteLocalEcMediaImage(EcMedia $ecMedia): bool
    // {
    //     return $this->getPublicDisk()->delete($ecMedia->path);
    // }

    /**
     * Upload an already resized image to the s3 bucket
     *
     * @param  string  $imagePath  the resized image
     * @param  int  $width  the image width
     * @param  int  $height  the image height
     * @return string the uploaded image url
     *
     * @throws Exception
     */
    // public function storeEcMediaImageResize(string $imagePath, int $width, int $height): string
    // {

    //     if (! file_exists($imagePath)) {
    //         throw new Exception("The image $imagePath does not exists");
    //     }

    //     $filename = basename($imagePath);
    //     if ($width == 0) {
    //         $cloudPath = 'EcMedia/Resize/x'.$height.DIRECTORY_SEPARATOR.$filename;
    //     } elseif ($height == 0) {
    //         $cloudPath = 'EcMedia/Resize/'.$width.'x'.DIRECTORY_SEPARATOR.$filename;
    //     } else {
    //         $cloudPath = 'EcMedia/Resize/'.$width.'x'.$height.DIRECTORY_SEPARATOR.$filename;
    //     }

    //     $this->getEcMediaDisk()->put($cloudPath, file_get_contents($imagePath));

    //     return $this->getEcMediaDisk()->url($cloudPath);
    // }

    public function storeFeatureCollection(int $appId, int $featureCollectionId, string $contents): string|false
    {
        try {
            $path = $this->getShardBasePath($appId)."feature-collection/{$featureCollectionId}.geojson";

            $success = $this->getRemoteWfeDisk()->put($path, $contents);

            if ($success) {
                return $path;
            }

            return false;
        } catch (Exception $e) {
            Log::error('Failed to store feature collection: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Store a model file on wmfe disk under /{shard}/{appId}/files/{model-type}/{id}/{filename}.{ext}.
     */
    public function storeFile(Model $model, string $filename, UploadedFile $file): string
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $path = $this->buildFilePath($model, $filename, $ext);
        $disk = $this->getRemoteWfeDisk();

        // Replace atomically by removing the existing target first.
        if ($disk->exists($path)) {
            $disk->delete($path);
        }

        // Store file using put() to ensure path is created
        $disk->put($path, file_get_contents($file->getRealPath()), $this->remoteWriteOptions());

        // Return direct S3 URL (filename is last segment: accessibility.pdf)
        return $disk->url($path);
    }

    /**
     * Salva un contenuto generato (es. la scheda PDF) nella cartella dei file del modello su wmfe,
     * come `storeFile`, e restituisce l'URL.
     *
     * Il contenuto si scrive prima su una chiave temporanea nella stessa cartella e poi si sposta
     * sul nome finale: chi scarica il file non vede mai un 404 fra la cancellazione del vecchio e
     * la scrittura del nuovo.
     */
    public function storeFileContents(Model $model, string $filename, string $ext, string $contents, ?string $downloadName = null): string
    {
        $path = $this->buildFilePath($model, $filename, $ext);
        $tmpPath = $path.'.tmp-'.Str::uuid();
        $disk = $this->getRemoteWfeDisk();

        // Il nome con cui il file si scarica sta nell'intestazione dell'oggetto, non nella chiave: la
        // chiave resta stabile anche se il nome cambia. Lo spostamento su S3 è una copia che conserva
        // i metadati (MetadataDirective COPY di Flysystem).
        $options = $this->remoteWriteOptions();
        $disposition = self::contentDisposition($downloadName, $ext);
        if ($disposition !== null) {
            $options['ContentDisposition'] = $disposition;
        }

        // Il disco wmfe non ha `throw => true`: put() e move() segnalano l'errore restituendo false.
        if ($disk->put($tmpPath, $contents, $options) === false) {
            throw new RuntimeException("Scrittura su wmfe non riuscita: {$tmpPath}");
        }

        try {
            $moved = $disk->move($tmpPath, $path);
        } catch (Exception $e) {
            $this->deleteQuietly($disk, $tmpPath);
            throw $e;
        }
        if ($moved === false) {
            $this->deleteQuietly($disk, $tmpPath);
            throw new RuntimeException("Spostamento su wmfe non riuscito: {$tmpPath} -> {$path}");
        }

        return $disk->url($path);
    }

    /**
     * `Content-Disposition: inline` con il nome con cui il file si scarica (oc:8982). Il nome si riduce
     * a ASCII senza virgolette né barre, che l'intestazione non ammette; null se resta vuoto.
     */
    public static function contentDisposition(?string $name, string $ext): ?string
    {
        $name = trim((string) preg_replace('/[^\x20-\x7E]|[%"\/\\\\]/', '', Str::ascii((string) $name)));
        if ($name === '') {
            return null;
        }

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, Str::limit($name, 150, '').'.'.$ext);
    }

    /**
     * Cancella una chiave ignorando gli errori: si usa per ripulire un temporaneo mentre si sta
     * già segnalando un altro errore.
     */
    private function deleteQuietly(Filesystem $disk, string $path): void
    {
        try {
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        } catch (Exception $e) {
            Log::warning("Temporaneo non cancellato su wmfe: {$path}: ".$e->getMessage());
        }
    }

    /**
     * Data di ultima modifica (timestamp unix) di un file del modello su wmfe, null se manca.
     */
    public function getFileLastModified(Model $model, string $filename, string $ext): ?int
    {
        $path = $this->buildFilePath($model, $filename, $ext);
        $disk = $this->getRemoteWfeDisk();

        return $disk->exists($path) ? $disk->lastModified($path) : null;
    }

    /**
     * Stream di lettura di un file del modello su wmfe, null se manca. Chi lo riceve lo chiude.
     *
     * @return resource|null
     */
    public function getFileStream(Model $model, string $filename, string $ext)
    {
        $path = $this->buildFilePath($model, $filename, $ext);
        $disk = $this->getRemoteWfeDisk();

        $stream = $disk->exists($path) ? $disk->readStream($path) : null;

        return is_resource($stream) ? $stream : null;
    }

    /**
     * URL pubblico di un file del modello su wmfe (senza controllare che esista).
     */
    public function getFileUrl(Model $model, string $filename, string $ext): string
    {
        return $this->getRemoteWfeDisk()->url($this->buildFilePath($model, $filename, $ext));
    }

    /**
     * Nomi (basename) dei file presenti nella cartella dei file del modello su wmfe.
     *
     * @return list<string>
     */
    public function listModelFiles(Model $model): array
    {
        return array_values(array_map(
            'basename',
            $this->getRemoteWfeDisk()->files($this->buildModelFilesDirectory($model))
        ));
    }

    /**
     * Delete a model file from wmfe disk by base filename (all extensions).
     */
    public function deleteFile(Model $model, string $filename): void
    {
        $disk = $this->getRemoteWfeDisk();
        $directory = $this->buildModelFilesDirectory($model);
        $files = $disk->files($directory);

        foreach ($files as $file) {
            if (Str::startsWith(basename($file), $filename.'.')) {
                $disk->delete($file);
            }
        }
    }

    /**
     * Delete all files in the model directory.
     */
    public function deleteModelFiles(Model $model): void
    {
        $disk = $this->getRemoteWfeDisk();
        $directory = $this->buildModelFilesDirectory($model);

        if ($disk->exists($directory)) {
            $disk->deleteDirectory($directory);
        }
    }

    /**
     * Store layer feature collection in AWS
     *
     * @param  int|null  $appId  The app ID
     * @param  int  $layerId  The layer ID
     * @param  string  $contents  The feature collection contents
     * @return string|false The stored path or false on failure
     */
    public function storeLayerFeatureCollection(?int $appId, int $layerId, string $contents): string|false
    {
        try {
            $path = $this->getShardBasePath($appId)."layers/{$layerId}.geojson";

            $success = $this->getRemoteWfeDisk()->put($path, $contents);

            if ($success) {
                return $this->getRemoteWfeDisk()->url($path);
            }

            return false;
        } catch (Exception $e) {
            \Log::error('Failed to store layer feature collection: '.$e->getMessage());
            throw $e;
        }
    }

    public function storeLocalElevationChartImage(int $id, array $geojson): array
    {
        $localDisk = $this->getLocalDisk();
        $localGeojsonPath = $this->getTempGeojsonForElevationChartGeneration($id);

        if (! $localDisk->exists('elevation_charts')) {
            $localDisk->makeDirectory('elevation_charts');
        }
        if (! $localDisk->exists('geojson')) {
            $localDisk->makeDirectory('geojson');
        }

        $localDestRelativePath = $this->getElevationChartLocalPath($id);

        $localDisk->put($localGeojsonPath, json_encode($geojson));

        $src = $localDisk->path($localGeojsonPath);
        $dest = $localDisk->path($localDestRelativePath);

        return ['src' => $src, 'dest' => $dest];
    }

    public function deleteLocalTempGeojsonForElavationChartImageGeneration(int $id): bool
    {
        return $this->getLocalDisk()->delete($this->getTempGeojsonForElevationChartGeneration($id));
    }

    public function storeRemoteElevationChartImage(int $id): string|false
    {
        $remoteDestRelativePath = $this->getElevationChartRemotePath($id);
        $remoteOldDestRelativePath = $this->getElevationChartRemoteOldPath($id);
        $localDestRelativePath = $this->getElevationChartLocalPath($id);

        $mediaDisk = $this->getMediaDisk();
        if ($mediaDisk->exists($remoteDestRelativePath)) {
            if ($mediaDisk->exists($remoteOldDestRelativePath)) {
                $mediaDisk->delete($remoteOldDestRelativePath);
            }
            $mediaDisk->move($remoteDestRelativePath, $remoteOldDestRelativePath);
        }
        try {
            $mediaDisk->writeStream($remoteDestRelativePath, $this->getLocalDisk()->readStream($localDestRelativePath));
        } catch (Exception $e) {
            Log::warning('The elevation chart image could not be written');
            if ($mediaDisk->exists($remoteOldDestRelativePath)) {
                $mediaDisk->move($remoteOldDestRelativePath, $remoteDestRelativePath);
            }
        }

        if ($mediaDisk->exists($remoteOldDestRelativePath)) {
            $mediaDisk->delete($remoteOldDestRelativePath);
        }

        return $mediaDisk->path($remoteDestRelativePath);
    }

    //
    // PATHS
    // TODO: move all paths here
    //

    private function getElevationChartLocalPath(int $id): string
    {
        return "elevation_charts/{$id}.svg";
    }

    private function getTempGeojsonForElevationChartGeneration(int $id): string
    {
        return "geojson/{$id}.geojson";
    }

    private function getElevationChartRemotePath(int $id): string
    {
        return $this->getShardBasePath()."elevation_charts/ec_tracks/{$id}.svg";
    }

    private function getElevationChartRemoteOldPath(int $id): string
    {
        return $this->getShardBasePath()."elevation_charts/ec_tracks/{$id}_old.svg";
    }

    private function getPoisPath(int $appId): string
    {
        return $this->getShardBasePath($appId).'pois.geojson';
    }

    private function getTrackPath(int $trackId, WmfeTrackVersion $version): string
    {
        return $this->getShardBasePath().'tracks/'.$version->pathPrefix()."{$trackId}.json";
    }

    private function getIconsPath(): string
    {
        return $this->getShardBasePath().'json/icons.json';
    }

    private function getAppIconsPath(int $appId): string
    {
        return $this->getShardBasePath($appId).'icons.json';
    }

    private function getAppConfigPath(int $appId): string
    {
        return $this->getShardBasePath($appId).'config.json';
    }

    public function getAppConfigUrl(int $appId): string
    {
        return $this->getRemoteWfeDisk()->url($this->getAppConfigPath($appId));
    }

    public function getAppIconsUrl(int $appId): string
    {
        return $this->getRemoteWfeDisk()->url($this->getAppIconsPath($appId));
    }

    public function getGlobalIconsUrl(): string
    {
        return $this->getRemoteWfeDisk()->url($this->getIconsPath());
    }

    public function getAppPoisUrl(int $appId): string
    {
        return $this->getRemoteWfeDisk()->url($this->getShardBasePath($appId).'pois.geojson');
    }

    //
    // PUBLIC GETTERS
    //

    private function buildModelFilesDirectory(Model $model): string
    {
        $type = Str::kebab(class_basename($model));
        $id = $model->getKey();

        return $this->getShardBasePath((int) $model->app_id)."files/{$type}/{$id}";
    }

    private function buildFilePath(Model $model, string $filename, string $ext): string
    {
        return $this->buildModelFilesDirectory($model)."/{$filename}.{$ext}";
    }

    public function getPublicPath(string $path): string
    {
        return $this->getPublicDisk()->path($path);
    }

    public function getMediaDisk(): Filesystem
    {
        return $this->getDisk('wmfe');
    }

    public function getPublicDisk(): Filesystem
    {
        return $this->getDisk('public');
    }

    public function getWmDumpsDisk(): Filesystem
    {
        return $this->getDisk('wmdumps');
    }

    public function getLocalDisk(): Filesystem
    {
        return $this->getDisk('local');
    }

    public function getBackupsDisk(): Filesystem
    {
        return $this->getDisk('backups');
    }

    //
    // PRIVATE GETTERS
    //

    private function getLocalPoisDisk(): Filesystem
    {
        return $this->getDisk('pois');
    }

    private function getRemoteWfeDisk(): Filesystem
    {
        return $this->getDisk('wmfe');
    }

    /**
     * Le opzioni con cui si scrive su wmfe.
     *
     * La visibilita' si chiede solo se il disco la dichiara. Un bucket S3 con «Bucket owner
     * enforced» — il default dei bucket creati di recente — rifiuta le ACL con
     * `AccessControlListNotSupported` e la scrittura fallisce del tutto: li' i file sono pubblici
     * per la policy del bucket, non per l'ACL dell'oggetto. Uno shard che ha bisogno dell'ACL,
     * per esempio su MinIO, la chiede con `AWS_VISIBILITY=public` nel proprio `.env`.
     *
     * @return array<string, string>
     */
    private function remoteWriteOptions(): array
    {
        $visibility = config('filesystems.disks.wmfe.visibility');

        return is_string($visibility) && $visibility !== '' ? ['visibility' => $visibility] : [];
    }

    private function getLocalAppConfigDisk(): Filesystem
    {
        return $this->getDisk('conf');
    }

    private function getDisk($disk): Filesystem
    {
        try {
            return Storage::disk($disk);
        } catch (Exception $e) {
            \Log::error("Failed to get disk {$disk}: ".$e->getMessage());
            throw $e;
        }
    }

    /**
     * Il nome dello shard, che entra in ogni percorso su wmfe.
     *
     * Senza, non si scrive niente. Il bucket `wmfe` e' scritto fisso nella configurazione del
     * package (`config/wm-filesystems.php`) e nessuno shard lo sovrascrive: tutti scrivono nello
     * stesso secchio, e l'unica cosa che tiene separati i loro file e' proprio questo prefisso.
     * Uno shard che lo perdesse scriverebbe dentro i file di un altro cliente, con le stesse
     * chiavi — `<app-id>/config.json`, `tracks/<id>.json` — e `deleteModelFiles()` glieli
     * cancellerebbe. Meglio fermarsi dicendo cosa configurare.
     *
     * Il valore di riserva di `config()` qui non serve a niente: la chiave esiste sempre e vale
     * `null` quando ne' `SHARD_NAME` ne' `APP_NAME` sono dichiarati.
     *
     * @throws RuntimeException
     */
    private function getShardName(): string
    {
        $name = config('wm-package.shard_name');

        if (! is_string($name) || trim($name) === '') {
            throw new RuntimeException(
                'Il nome dello shard non e\' configurato: dichiara SHARD_NAME (o APP_NAME) nel .env. '
                .'Senza, i file finirebbero nel prefisso di un altro shard sullo stesso bucket.'
            );
        }

        return $name;
    }

    public function getShardBasePath(?int $appId = null)
    {
        $basePath = '/'.$this->getShardName().'/';
        if (is_int($appId)) {
            $basePath .= $appId.'/';
        }

        return $basePath;
    }
}
