<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Wm\WmPackage\Models\EcTrack;

// L'observer tagliava l'excerpt a 255 byte con substr() (oc:8680): un testo più lungo arrivava
// troncato e, se il taglio cadeva dentro una lettera accentata, il salvataggio lanciava
// JsonEncodingException.

beforeEach(function () {
    Bus::fake();
    config([
        'scout.driver' => null,
        'wm-package.shard_name' => 'webmapp',
        'filesystems.disks.s3.region' => 'eu-west-1',
    ]);
    Storage::fake('s3');
});

function saveTrackExcerpt(array|string $excerpt, bool $inTransaction): array|string
{
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'properties' => ['ref' => 'A1']])->fresh();
    $track->properties = array_merge($track->properties, ['excerpt' => $excerpt]);

    // Nova salva dentro una transazione; con $afterCommit l'observer gira solo dopo il commit.
    $inTransaction ? DB::transaction(fn () => $track->save()) : $track->save();

    return $track->fresh()->properties['excerpt'];
}

dataset('modi di salvare', [
    'fuori da una transazione' => [false],
    'dentro una transazione, come Nova' => [true],
]);

it('salva per intero un excerpt più lungo di 255 byte', function (bool $inTransaction) {
    $excerpt = ['it' => str_repeat('Testo breve. ', 40), 'en' => str_repeat('Short text. ', 40)];

    expect(saveTrackExcerpt($excerpt, $inTransaction))->toEqual($excerpt);
})->with('modi di salvare');

it('salva un excerpt con una lettera accentata a cavallo del byte 255', function (bool $inTransaction) {
    $excerpt = ['it' => str_repeat('a', 254).'è fine del testo'];

    expect(saveTrackExcerpt($excerpt, $inTransaction))->toEqual($excerpt);
})->with('modi di salvare');
