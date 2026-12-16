<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\Conversions\Events\ConversionWillStartEvent;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Services\Models\MediaService;
use Wm\WmPackage\Support\MediaLibrary\FinfoTolerantFileManipulator;

uses(DatabaseTransactions::class);

function finfoFixturePhoto(): string
{
    return __DIR__.'/../../fixtures/exif-fileinfo-limit.jpg';
}

/** Emette il warning vero di finfo dentro performConversions(), senza `@`. */
function finfoProvokeWarning(): void
{
    Event::listen(ConversionWillStartEvent::class, fn () => finfo_file(finfo_open(FILEINFO_RAW), finfoFixturePhoto()));
}

function finfoCurrentErrorHandler(): ?callable
{
    $handler = set_error_handler(fn () => false);
    restore_error_handler();

    return $handler;
}

function finfoAddFixturePhotoToNewTrack(): Media
{
    App::factory()->createQuietly();
    $track = EcTrack::factory()->createQuietly();

    return $track->addMedia(finfoFixturePhoto())->preservingOriginal()->toMediaCollection('default');
}

beforeEach(function () {
    Storage::fake('wmfe');

    // Con il gestore di Laravel installato `@` impedisce a error_get_last() di
    // vedere il warning: lo si cattura con un gestore proprio.
    $message = '';
    set_error_handler(function (int $level, string $text) use (&$message): bool {
        $message = $text;

        return true;
    });
    finfo_file(finfo_open(FILEINFO_RAW), finfoFixturePhoto());
    restore_error_handler();

    if (! str_starts_with($message, FinfoTolerantFileManipulator::IGNORED_WARNING_PREFIX)) {
        $this->markTestSkipped('La libmagic di questo PHP non emette il warning su exif-fileinfo-limit.jpg');
    }
});

it('resolves the tolerant file manipulator from the container', function () {
    expect(app(FileManipulator::class))->toBeInstanceOf(FinfoTolerantFileManipulator::class);
});

it('generates every conversion of a photo whose exif breaks libmagic', function () {
    finfoProvokeWarning();

    $media = finfoAddFixturePhotoToNewTrack();

    expect(array_filter($media->fresh()->generated_conversions))
        ->toHaveCount(count(MediaService::make()->getThumbnailSizes()));
});

it('tolerates the warning in synchronous conversions', function () {
    $media = finfoAddFixturePhotoToNewTrack();
    // Il media ha già le conversion della coda: si azzerano, così l'asserzione finale è significativa.
    $media->generated_conversions = [];
    $media->save();
    $before = finfoCurrentErrorHandler();
    finfoProvokeWarning();

    expect(fn () => app(FileManipulator::class)->performConversions(ConversionCollection::createForMedia($media), $media))
        ->not->toThrow(Throwable::class);
    expect(array_filter($media->fresh()->generated_conversions))
        ->toHaveCount(count(MediaService::make()->getThumbnailSizes()))
        ->and(finfoCurrentErrorHandler())->toBe($before);
});

it('does not hand errors handled by laravel to the php standard handler', function () {
    $media = finfoAddFixturePhotoToNewTrack();
    $returned = null;
    Event::listen(ConversionWillStartEvent::class, function () use (&$returned) {
        $handler = set_error_handler(fn () => false);
        restore_error_handler();
        $returned = $handler(E_USER_DEPRECATED, 'x', __FILE__, __LINE__);
    });

    app(FileManipulator::class)->performConversions(ConversionCollection::createForMedia($media), $media);

    expect($returned)->toBeTrue();
});

it('forwards other warnings to laravel', function () {
    $media = finfoAddFixturePhotoToNewTrack();
    Event::listen(ConversionWillStartEvent::class, fn () => file_get_contents('/nonexistent-'.Str::random()));

    expect(fn () => app(FileManipulator::class)->performConversions(ConversionCollection::createForMedia($media), $media))
        ->toThrow(ErrorException::class, 'Failed to open stream');
});

it('restores the previous error handler when a conversion throws', function () {
    $media = finfoAddFixturePhotoToNewTrack();
    $before = finfoCurrentErrorHandler();
    Event::listen(ConversionWillStartEvent::class, fn () => throw new RuntimeException('boom'));

    expect(fn () => app(FileManipulator::class)->performConversions(ConversionCollection::createForMedia($media), $media))
        ->toThrow(RuntimeException::class);
    expect(finfoCurrentErrorHandler())->toBe($before);
});
