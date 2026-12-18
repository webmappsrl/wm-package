<?php

namespace Wm\WmPackage\Tests\Feature\Import;

require_once __DIR__.'/../../Concerns/SharesGeohubConnectionWithLocal.php';
require_once __DIR__.'/../../Concerns/SimulatesGeohubMediaSchema.php';
require_once __DIR__.'/../../Concerns/DisablesForeignKeyConstraints.php';

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\Layer;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Services\Import\GeohubImportService;
use Wm\WmPackage\Tests\Concerns\DisablesForeignKeyConstraints;
use Wm\WmPackage\Tests\Concerns\SharesGeohubConnectionWithLocal;
use Wm\WmPackage\Tests\Concerns\SimulatesGeohubMediaSchema;

/**
 * Selezione dei media da importare per un'app Geohub (oc:8678): oltre a copertina e galleria
 * delle tracce, anche copertina e galleria dei POI dell'utente dell'app.
 *
 * Le tabelle Geohub sono simulate sul database locale (SimulatesGeohubMediaSchema) e lette
 * tramite la connessione "geohub", che condivide il PDO di quella di default.
 */
class GeohubImportServiceEcMediaIdsForAppTest extends TestCase
{
    use DatabaseTransactions, DisablesForeignKeyConstraints, SharesGeohubConnectionWithLocal, SimulatesGeohubMediaSchema;

    private GeohubImportService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shareGeohubConnectionWithLocal();
        $this->disableForeignKeyConstraints();
        $this->simulateGeohubMediaSchema();

        $this->service = app(GeohubImportService::class);
    }

    protected function tearDown(): void
    {
        $this->restoreForeignKeyConstraints();

        parent::tearDown();
    }

    public function test_cover_and_gallery_of_the_app_pois_are_selected(): void
    {
        [$appUser, $app] = $this->createAppWithUser();

        $poi = EcPoi::factory()->createQuietly(['user_id' => $appUser->id]);
        $poiCover = $this->createMedia();
        $poiGallery = [$this->createMedia(), $this->createMedia()];
        $this->setPoiCover($poi, $poiCover);
        $this->addToPoiGallery($poi, $poiGallery);

        $trackCover = $this->createMedia();
        $this->createTrackWithCover($appUser, $trackCover);

        $result = $this->selectMedia($app, $appUser);

        $this->assertEqualsCanonicalizing([$poiCover, ...$poiGallery, $trackCover], $result);
    }

    public function test_poi_media_are_selected_when_no_track_has_a_cover(): void
    {
        [$appUser, $app] = $this->createAppWithUser();

        EcTrack::factory()->createQuietly(['user_id' => $appUser->id, 'osmid' => null]);

        $poi = EcPoi::factory()->createQuietly(['user_id' => $appUser->id]);
        $poiCover = $this->createMedia();
        $poiGallery = [$this->createMedia()];
        $this->setPoiCover($poi, $poiCover);
        $this->addToPoiGallery($poi, $poiGallery);

        $result = $this->selectMedia($app, $appUser);

        $this->assertEqualsCanonicalizing([$poiCover, ...$poiGallery], $result);
    }

    public function test_media_of_pois_of_other_users_are_not_selected(): void
    {
        [$appUser, $app] = $this->createAppWithUser();

        $otherUser = User::factory()->create();
        $otherPoi = EcPoi::factory()->createQuietly(['user_id' => $otherUser->id]);
        $this->setPoiCover($otherPoi, $this->createMedia());
        $this->addToPoiGallery($otherPoi, [$this->createMedia()]);

        $result = $this->selectMedia($app, $appUser);

        $this->assertEqualsCanonicalizing([], $result);
    }

    public function test_track_media_are_still_selected(): void
    {
        [$appUser, $app] = $this->createAppWithUser();

        $trackCover = $this->createMedia();
        $track = $this->createTrackWithCover($appUser, $trackCover);
        $trackGallery = $this->createMedia();
        DB::table('ec_media_ec_track')->insert(['ec_media_id' => $trackGallery, 'ec_track_id' => $track->id]);

        // Traccia di un altro utente, presente in un layer dell'app: la sua copertina entra.
        $otherUser = User::factory()->create();
        $layerTrackCover = $this->createMedia();
        $layerTrack = $this->createTrackWithCover($otherUser, $layerTrackCover);
        $layer = Layer::factory()->createQuietly(['app_id' => $app->id]);
        DB::table('ec_track_layer')->insert(['ec_track_id' => $layerTrack->id, 'layer_id' => $layer->id]);

        $result = $this->selectMedia($app, $appUser);

        $this->assertEqualsCanonicalizing([$trackCover, $trackGallery, $layerTrackCover], $result);
    }

    public function test_a_media_used_by_a_track_and_a_poi_is_selected_once(): void
    {
        [$appUser, $app] = $this->createAppWithUser();

        $sharedMedia = $this->createMedia();
        $this->createTrackWithCover($appUser, $sharedMedia);
        $poi = EcPoi::factory()->createQuietly(['user_id' => $appUser->id]);
        $this->setPoiCover($poi, $sharedMedia);

        $result = $this->selectMedia($app, $appUser);

        $this->assertSame([$sharedMedia], array_values($result));
    }

    /**
     * @return array{0: User, 1: App}
     */
    private function createAppWithUser(): array
    {
        $appUser = User::factory()->create();
        $app = App::factory()->createQuietly(['user_id' => $appUser->id]);

        return [$appUser, $app];
    }

    private function selectMedia(App $app, User $appUser): array
    {
        return $this->service->getGeohubIdsToImport('ec_media', null, [
            'app_id' => $app->id,
            'app_user_id' => $appUser->id,
        ]);
    }

    private function createMedia(): int
    {
        return DB::table('ec_media')->insertGetId([
            'name' => json_encode(['it' => 'Test Media']),
            'url' => 'https://example.test/media.jpg',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTrackWithCover(User $user, int $mediaId): EcTrack
    {
        return EcTrack::factory()->createQuietly([
            'user_id' => $user->id,
            'osmid' => null,
            'feature_image' => $mediaId,
        ]);
    }

    private function setPoiCover(EcPoi $poi, int $mediaId): void
    {
        // La colonna esiste solo nello schema simulato: si scrive senza passare dal modello.
        DB::table('ec_pois')->where('id', $poi->id)->update(['feature_image' => $mediaId]);
    }

    /**
     * @param  array<int, int>  $mediaIds
     */
    private function addToPoiGallery(EcPoi $poi, array $mediaIds): void
    {
        foreach ($mediaIds as $mediaId) {
            DB::table('ec_media_ec_poi')->insert(['ec_media_id' => $mediaId, 'ec_poi_id' => $poi->id]);
        }
    }
}
