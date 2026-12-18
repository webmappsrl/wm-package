<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\Media;

/**
 * Ricerca delle foto (oc:9190): ogni parola del testo nel nome, nel nome del file o nella didascalia,
 * senza distinguere maiuscole e minuscole, dal più recente. La usa «scegli un file esistente» dei campi
 * immagine (MediaController di ebess) e la pagina «Media» di Nova.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    // UpdateAppConfigJob e gli altri job unici tengono il lock su Redis: nei test basta l'array
    config(['cache.stores.redis.driver' => 'array']);
    Storage::fake('wmfe');
    Storage::fake('public');
    config(['wm-media-library.disk_name' => 'public', 'media-library.disk_name' => 'public']);
});

function searchPoi(): EcPoi
{
    return EcPoi::factory()->createQuietly(['app_id' => App::factory()->createQuietly()->id, 'properties' => []]);
}

function searchPhoto(EcPoi $poi, string $fileName, array $customProperties = [], ?string $name = null): Media
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $media = $poi->addMediaFromString($png)->usingFileName($fileName)
        ->usingName($name ?? pathinfo($fileName, PATHINFO_FILENAME))
        ->withCustomProperties($customProperties)
        ->toMediaCollection('default');

    return Media::query()->findOrFail($media->id);
}

/** Id trovati da search(), solo fra le foto del test. */
function searchIds(string $text, array $photos): array
{
    $ids = collect($photos)->pluck('id')->all();

    return Media::search($text)->whereIn('id', $ids)->pluck('id')->all();
}

it('trova i nomi importati con _20 cercando le parole, con qualsiasi maiuscola', function () {
    $poi = searchPoi();
    $photo = searchPhoto($poi, 'Nuraghe_20Muschiu.jpg');
    $other = searchPhoto($poi, 'Monte_20Corrasi.jpg');

    expect(searchIds('nuraghe muschiu', [$photo, $other]))->toBe([$photo->id])
        ->and(searchIds('MUSCHIU', [$photo, $other]))->toBe([$photo->id]);
});

it('vuole ogni parola, in nome, nome del file o didascalia', function () {
    $poi = searchPoi();
    $photo = searchPhoto($poi, 'IMG_0042.jpg', ['caption' => 'Il Monte Corrasi da Oliena'], 'Panorama');

    expect(searchIds('panorama corrasi', [$photo]))->toBe([$photo->id])
        ->and(searchIds('img_0042 oliena', [$photo]))->toBe([$photo->id])
        ->and(searchIds('corrasi gennargentu', [$photo]))->toBe([]);
});

it('trova le parole accentate nella didascalia, testo o per lingua', function () {
    $poi = searchPoi();
    // PHP salva le lettere accentate come \u00e0 nel JSON delle custom properties
    $text = searchPhoto($poi, 'a.jpg', ['caption' => 'Flumendosa presso località Gruppa']);
    $languages = searchPhoto($poi, 'b.jpg', ['caption' => ['it' => 'Ponte di località Nuluttu', 'en' => 'Bridge at Nuluttu']]);

    expect(searchIds('località', [$text, $languages]))->toEqualCanonicalizing([$text->id, $languages->id])
        ->and(searchIds('bridge', [$text, $languages]))->toBe([$languages->id])
        // Le chiavi delle lingue non sono parole della didascalia
        ->and(searchIds('en', [$languages]))->toBe([]);
});

it('tiene i jolly % e _ del LIKE di prima', function () {
    $poi = searchPoi();
    $photo = searchPhoto($poi, 'Nuraghe_20Muschiu.jpg');

    expect(searchIds('nur%chiu', [$photo]))->toBe([$photo->id])
        ->and(searchIds('nuraghe_20', [$photo]))->toBe([$photo->id]);
});

it('trova ogni foto che trovava la ricerca di prima', function () {
    $poi = searchPoi();
    $photos = [
        searchPhoto($poi, 'Nuraghe_20Muschiu.jpg'),
        searchPhoto($poi, 'Monte Corrasi.jpg', ['caption' => 'Supramonte']),
        searchPhoto($poi, 'IMG_1.jpg', [], 'Codula di Luna'),
        searchPhoto($poi, 'sentiero-602E.jpeg', ['caption' => ['it' => 'Bono']]),
    ];
    $ids = collect($photos)->pluck('id')->all();

    foreach (['Muschiu', 'Monte Corrasi', 'a di L', '602E', 'IMG_', 'ura', '_20M', 'jpeg'] as $text) {
        $before = Media::query()->whereIn('id', $ids)
            ->where(fn ($query) => $query->where('name', 'LIKE', '%'.$text.'%')->orWhere('file_name', 'LIKE', '%'.$text.'%'))
            ->pluck('id')->all();

        expect($before)->not->toBe([], "il testo «{$text}» deve trovare qualcosa con la ricerca di prima")
            ->and(array_diff($before, searchIds($text, $photos)))->toBe([], "«{$text}»");
    }
});

it('mette prima le foto più recenti', function () {
    $poi = searchPoi();
    $old = searchPhoto($poi, 'nuraghe-vecchio.jpg');
    $new = searchPhoto($poi, 'nuraghe-nuovo.jpg');
    Media::query()->whereKey($old->id)->update(['created_at' => Carbon::parse('2026-01-01')]);
    Media::query()->whereKey($new->id)->update(['created_at' => Carbon::parse('2026-06-01')]);

    expect(searchIds('nuraghe', [$old, $new]))->toBe([$new->id, $old->id]);
});

it('risponde a «scegli un file esistente» con search(), senza le collection nascoste', function () {
    config(['nova-media-library.enable-existing-media' => true, 'nova-media-library.hide-media-collections' => ['logo']]);
    $poi = searchPoi();
    $photo = searchPhoto($poi, 'Nuraghe_20Muschiu.jpg');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $hidden = $poi->addMediaFromString($png)->usingFileName('Nuraghe_20Muschiu-logo.png')->toMediaCollection('logo');

    $ids = collect($this->getJson('/nova-vendor/ebess/advanced-nova-media-library/media?search_text=nuraghe%20muschiu&per_page=100')
        ->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toContain($photo->id)->not->toContain($hidden->id);
});
