<?php

namespace Wm\WmPackage\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageServiceProvider;
use Laravel\Nova\NovaCoreServiceProvider;
use Laravel\Nova\NovaServiceProvider;
use Maatwebsite\Excel\ExcelServiceProvider;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\TestCase as Orchestra;
use ReflectionMethod;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Spatie\Permission\PermissionServiceProvider;
use Tymon\JWTAuth\Providers\LaravelServiceProvider;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\WmPackageServiceProvider;

use function Orchestra\Testbench\artisan;

#[WithMigration]
class TestCase extends Orchestra
{
    use RefreshDatabase;

    /**
     * I dischi remoti del package sono finti per tutta la suite: nessun test deve scrivere
     * fuori, ed e' la regola in cima al CLAUDE.md. Lo stesso elenco sta anche nel beforeEach di
     * `tests/Pest.php`, che pero' vale solo per i test scritti in stile Pest: i test scritti
     * come classi PHPUnit non lo ricevono, e senza questo finivano a parlare con S3 vero
     * («Missing required client configuration options: region»).
     *
     * @var list<string>
     */
    protected const REMOTE_DISKS = ['wmfe', 'pois', 'conf', 'mapping', 'importer', 'backups', 'wmdumps', 'well_known_registry'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (static::REMOTE_DISKS as $disk) {
            Storage::fake($disk);
        }
    }

    protected function callPrivateMethod(object $object, string $method, array $args = []): mixed
    {
        $reflection = new ReflectionMethod($object, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($object, $args);
    }

    protected function getPackageProviders($app)
    {
        return [
            LaravelServiceProvider::class,
            WmPackageServiceProvider::class,
            ExcelServiceProvider::class,
            // Testbench does not auto-discover installed packages the way a full Laravel
            // app does: registering explicitly here (oc:8183) so `Image::make()`/`Image::
            // canvas()` (used by StoryShareImageService and, previously untested, by
            // MediaService) resolve in tests exactly like they already do in the real app.
            ImageServiceProvider::class,
            // Same reason: without this, `media-library.*` config (e.g. `file_namer`) is
            // never merged, so `addMedia()->toMediaCollection()` fails with
            // "Illuminate\Foundation\Application::originalFileName does not exist" —
            // `app(config('media-library.file_namer'))` resolves the container itself when
            // that config key is null and calls the missing method on it.
            MediaLibraryServiceProvider::class,
            // Stesso motivo: senza, `config('permission.models.role')`/`permission.models
            // .permission` restano null e `RolesAndPermissionsService::seedDatabase()` (Role/
            // Permission Spatie) fallisce con un TypeError sul costruttore di
            // PermissionRegistrar — le tabelle esistono già dalle migration, manca solo il
            // binding di config che il provider normalmente registra (oc:8543).
            PermissionServiceProvider::class,
            // Nova: senza, `app('nova')` non si risolve e i test che passano dalle sue Resource o
            // dalle sue Action falliscono con «Target class [nova] does not exist». Testbench non
            // scopre i package come fa un'applicazione vera: va dichiarato qui (oc:8183).
            NovaCoreServiceProvider::class,
            NovaServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        // set app key for testing routes
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('auth.guards.api', [
            'driver' => 'jwt',
            'provider' => 'users',
        ]);

        // Il lock del DEM (oc:8660) e i job con uniqueVia() usano lo store
        // `redis`: nei test Redis non c'e', e ogni EcTrack creata prende il
        // lock in createDataChain(). Uno store in memoria per test basta.
        $app['config']->set('cache.stores.redis.driver', 'array');

        // Un ruolo vale su un'app (oc:9209): la suite gira con i teams accesi, come ogni
        // shard. Spente, meta' dei test passerebbe senza dire niente sul modello vero.
        $app['config']->set('permission.teams', true);
        $app['config']->set('permission.column_names.team_foreign_key', 'app_id');
    }

    /**
     * Due app, per i test che devono distinguere «su quest'app» da «su un'altra» (oc:9209).
     *
     * Con una sola app il modello sembra funzionare anche quando non funziona: un ruolo
     * registrato sull'unica app risponde di si' a qualunque domanda, e la restrizione non
     * viene mai messa alla prova.
     *
     * `createQuietly` tiene fuori gli observer: `AppObserver` accoda job a ogni creazione, e
     * con `native_app_deep_link_enabled` scriverebbe sul registro SFTP condiviso, che e' un
     * effetto fuori dalla suite e non si annulla. Il flag e' falso di default
     * (`App::nativeAppDeepLinkEnabled()`), e qui non viene acceso.
     *
     * @return array{0: App, 1: App}
     */
    protected function twoApps(): array
    {
        return [
            App::factory()->createQuietly(),
            App::factory()->createQuietly(),
        ];
    }

    protected function defineDatabaseMigrations()
    {
        artisan($this, 'vendor:publish', ['--tag' => 'wm-package-migrations']);
    }
}
