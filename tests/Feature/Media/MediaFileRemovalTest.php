<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcTrack;

uses(DatabaseTransactions::class);

function addMediaToNewTrack(string $fileName = 'foto.jpg'): Media
{
    App::factory()->createQuietly();
    $track = EcTrack::factory()->createQuietly();

    return $track->addMedia(UploadedFile::fake()->image($fileName))
        ->toMediaCollection('default');
}

it('cancella anche le conversioni quando il media viene cancellato', function () {
    Storage::fake('wmfe');

    $media = addMediaToNewTrack();
    $disk = Storage::disk('wmfe');

    // L'originale piu' le dodici thumbnail registrate da GeometryModel: il
    // numero esatto non conta, conta che dopo la cancellazione non resti
    // niente.
    $directory = rtrim(PathGeneratorFactory::create($media)->getPath($media), '/');
    expect(count($disk->allFiles($directory)))->toBeGreaterThan(1);

    $media->delete();

    expect($disk->allFiles($directory))->toBeEmpty();
});

it('il path del media non comincia con lo slash', function () {
    Storage::fake('wmfe');

    $media = addMediaToNewTrack();

    expect($media->getPathRelativeToRoot())->not->toStartWith('/')
        ->and($media->getPathRelativeToRoot())->toStartWith(config('wm-package.shard_name').'/');
});
