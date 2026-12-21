<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Wm\WmPackage\Jobs\UpdateAppConfigJob;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\Layer;

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    // UpdateAppConfigJob::uniqueVia() hardcodes Cache::store('redis') per il suo lock
    // univoco; Bus::fake() non intercetta quell'acquisizione (gira in
    // PendingDispatch::shouldDispatch(), prima che il Dispatcher fake entri in gioco) —
    // senza questo redirect i test dipendono da una connessione Redis reale (oc:8564, review).
    config(['cache.stores.redis.driver' => 'array']);
});

function makeLayerForMediaObserverTest(): Layer
{
    App::factory()->createQuietly();

    return Layer::factory()->createQuietly();
}

function assertUpdateAppConfigJobDispatchedWithDelayFor(Layer $layer): void
{
    Bus::assertDispatched(UpdateAppConfigJob::class, function (UpdateAppConfigJob $job) use ($layer) {
        return $job->appId === $layer->app_id && $job->delay !== null;
    });
}

it('dispatches UpdateAppConfigJob with a delay when a logo media is added to a Layer', function () {
    Storage::fake('wmfe');
    $layer = makeLayerForMediaObserverTest();

    Bus::fake();

    $layer->addMedia(UploadedFile::fake()->image('logo.png', 512, 512))
        ->toMediaCollection('logo');

    assertUpdateAppConfigJobDispatchedWithDelayFor($layer);
});

it('dispatches UpdateAppConfigJob with a delay when a logo media is deleted from a Layer', function () {
    Storage::fake('wmfe');
    $layer = makeLayerForMediaObserverTest();

    $media = $layer->addMedia(UploadedFile::fake()->image('logo.png', 512, 512))
        ->toMediaCollection('logo');

    // L'aggiunta del media ha gia' dispatchato UpdateAppConfigJob, che e' ShouldBeUnique: il suo
    // lock resta preso e farebbe saltare il dispatch della cancellazione. Su ArrayStore il lock
    // non si libera con un flush, serve buttare via il driver (oc:8660).
    app('cache')->forgetDriver('redis');

    Bus::fake();

    $media->delete();

    assertUpdateAppConfigJobDispatchedWithDelayFor($layer);
});

it('dispatches UpdateAppConfigJob with a delay when a media is added to the default Layer collection', function () {
    Storage::fake('wmfe');
    $layer = makeLayerForMediaObserverTest();

    Bus::fake();

    $layer->addMedia(UploadedFile::fake()->image('cover.png', 512, 512))
        ->toMediaCollection('default');

    assertUpdateAppConfigJobDispatchedWithDelayFor($layer);
});

it('dispatches UpdateAppConfigJob with a delay when a media is deleted from the default Layer collection', function () {
    Storage::fake('wmfe');
    $layer = makeLayerForMediaObserverTest();

    $media = $layer->addMedia(UploadedFile::fake()->image('cover.png', 512, 512))
        ->toMediaCollection('default');

    // Vedi sopra: il lock di ShouldBeUnique preso dall'aggiunta va liberato.
    app('cache')->forgetDriver('redis');

    Bus::fake();

    $media->delete();

    assertUpdateAppConfigJobDispatchedWithDelayFor($layer);
});

it('does not dispatch UpdateAppConfigJob when a logo-named media is added to a non-Layer model', function () {
    Storage::fake('wmfe');
    App::factory()->createQuietly();
    $poi = EcPoi::factory()->createQuietly();

    Bus::fake();

    $poi->addMedia(UploadedFile::fake()->image('poi-logo.png', 512, 512))
        ->toMediaCollection('logo');

    Bus::assertNotDispatched(UpdateAppConfigJob::class);
});

// oc:9190: didascalia, autore e crediti scritti in Nova su una foto già caricata arrivano al config.json

it('dispatches UpdateAppConfigJob when the custom properties of a Layer media change', function () {
    Storage::fake('wmfe');
    $layer = makeLayerForMediaObserverTest();

    $media = $layer->addMedia(UploadedFile::fake()->image('cover.png', 512, 512))
        ->toMediaCollection('default');

    // Vedi sopra: il lock di ShouldBeUnique preso dall'aggiunta va liberato.
    app('cache')->forgetDriver('redis');

    Bus::fake();

    $media->setCustomProperty('author', 'Autore della foto');
    $media->save();

    assertUpdateAppConfigJobDispatchedWithDelayFor($layer);
});

it('does not dispatch UpdateAppConfigJob when a Layer media is saved without custom property changes', function () {
    Storage::fake('wmfe');
    $layer = makeLayerForMediaObserverTest();

    $media = $layer->addMedia(UploadedFile::fake()->image('cover.png', 512, 512))
        ->toMediaCollection('default');

    app('cache')->forgetDriver('redis');

    Bus::fake();

    // Come la generazione delle conversioni: cambia un'altra colonna
    $media->generated_conversions = ['thumbnail_400_200' => true];
    $media->save();

    Bus::assertNotDispatched(UpdateAppConfigJob::class);
});

it('does not load the model nor dispatch when the custom properties of a non-Layer media change', function () {
    Storage::fake('wmfe');
    App::factory()->createQuietly();
    $poi = EcPoi::factory()->createQuietly();

    $media = $poi->addMedia(UploadedFile::fake()->image('poi.png', 512, 512))
        ->toMediaCollection('default');
    $media = $media->fresh();

    Bus::fake();

    $media->setCustomProperty('credits', 'Crediti della foto');
    $media->save();

    Bus::assertNotDispatched(UpdateAppConfigJob::class);
    expect($media->relationLoaded('model'))->toBeFalse();
});
