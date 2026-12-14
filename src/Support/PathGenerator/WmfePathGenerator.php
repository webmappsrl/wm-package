<?php

namespace Wm\WmPackage\Support\PathGenerator;

use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\DefaultPathGenerator;
use Spatie\MediaLibrary\Support\PathGenerator\PathGenerator;
use Wm\WmPackage\Services\StorageService;

class WmfePathGenerator extends DefaultPathGenerator implements PathGenerator
{
    /**
     * Percorso del media, relativo alla root dello storage.
     *
     * Il prefisso dello shard arriva con uno slash iniziale, e qui va tolto.
     * Spatie, per cancellare le conversioni, interseca i percorsi di
     * `Storage::allFiles()` con quelli che questo generator produce: i primi
     * non hanno lo slash, perche' Flysystem lo toglie in scrittura
     * (`PathPrefixer::prefixPath`), quindi con lo slash l'intersezione e'
     * sempre vuota e le conversioni restano sul bucket per sempre (oc:9093).
     * Per lo storage i due percorsi sono lo stesso oggetto: togliere lo slash
     * non cambia ne' le chiavi gia' scritte ne' gli URL pubblici.
     */
    protected function getBasePath(Media $media): string
    {
        $storageService = StorageService::make();

        $shardPrefix = ltrim($storageService->getShardBasePath($media->app_id), '/');

        return $shardPrefix.'media/'.parent::getBasePath($media);
    }
}
