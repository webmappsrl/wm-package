<?php

namespace Wm\WmPackage;

use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Nova\Exceptions\NovaExceptionHandler;
use Laravel\Nova\Menu\MenuGroup;
use Laravel\Nova\Menu\MenuItem;
use Laravel\Nova\Menu\MenuSection;
use Laravel\Nova\Nova;
use Laravel\Nova\Resource as NovaResource;
use Matchish\ScoutElasticSearch\ElasticSearch\HitsIteratorAggregate;
use Matchish\ScoutElasticSearch\ElasticSearchServiceProvider;
use ReflectionClass;
use Sentry\State\Scope;
use Spatie\Backup\Config\Config as BackupConfig;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Symfony\Component\Finder\Finder;
use Tymon\JWTAuth\Providers\LaravelServiceProvider;
use Wm\WmPackage\Commands\PrintCleanupCommand;
use Wm\WmPackage\Commands\WmBackfillGravatarAvatarsCommand;
use Wm\WmPackage\Commands\WmBackupCommand;
use Wm\WmPackage\Commands\WmBuildAppPoisGeojsonCommand;
use Wm\WmPackage\Commands\WmCleanUgcTrackGeometryCommand;
use Wm\WmPackage\Commands\WmDownloadDbBackupCommand;
use Wm\WmPackage\Commands\WmFixDuplicatedUgcCommand;
use Wm\WmPackage\Commands\WmGenerateIconsCommand;
use Wm\WmPackage\Commands\WmGeneratePBFCommand;
use Wm\WmPackage\Commands\WmImportEcPoiFromOsmCommand;
use Wm\WmPackage\Commands\WmImportFromGeohubCommand;
use Wm\WmPackage\Commands\WmMakeTaxonomyResourceCommand;
use Wm\WmPackage\Commands\WmMatchUgcTracksCommand;
use Wm\WmPackage\Commands\WmPackageCommand;
use Wm\WmPackage\Commands\WmPackagePublishMigrationCommand;
use Wm\WmPackage\Commands\WmPackagePublishMissingMigrationsCommand;
use Wm\WmPackage\Commands\WmRestoreDbCommand;
use Wm\WmPackage\Commands\WmResyncTaxonomyWhereCommand;
use Wm\WmPackage\Commands\WmSyncUgcTaxonomyWhereCommand;
use Wm\WmPackage\ElasticSearch\HitsIteratorAggregate as ElasticSearchHitsIteratorAggregate;
use Wm\WmPackage\Http\Controllers\Nova\AnalyticsController;
use Wm\WmPackage\Http\Controllers\Nova\GeohubWhereSelectionController;
use Wm\WmPackage\Jobs\Import\ImportEcMediaJob;
use Wm\WmPackage\Jobs\Import\ImportUgcMediaJob;
use Wm\WmPackage\Models\App as AppModel;
use Wm\WmPackage\Nova\Cards\ApiLinksCard\CardServiceProvider;
use Wm\WmPackage\Nova\Cards\LayerAnalytics\CardServiceProvider as LayerAnalyticsCardServiceProvider;
use Wm\WmPackage\Nova\ErrorDetails;
use Wm\WmPackage\Nova\Fields\IconSelect\FieldServiceProvider;
use Wm\WmPackage\Policies\AppPolicy;
use Wm\WmPackage\Providers\EventServiceProvider;
use Wm\WmPackage\Providers\ScheduleServiceProvider;
use Wm\WmPackage\Services\FeaturesService;
use Wm\WmPackage\Services\Import\EcMediaImportService;
use Wm\WmPackage\Services\Import\GeohubImportService;
use Wm\WmPackage\Services\Import\UgcMediaImportService;
use Wm\WmPackage\Services\Print\Contracts\MapRenderer;
use Wm\WmPackage\Services\Print\FakeMapRenderer;
use Wm\WmPackage\Services\Print\HttpMapRenderer;
use Wm\WmPackage\Services\TaxonomyWhereDisplayService;
use Wm\WmPackage\Support\MediaLibrary\FinfoTolerantFileManipulator;
use Wm\WmPackage\Tests\Feature\OptionalDomainRegistrationTest;
use Wm\WmPackage\TrailRegistry\Models\TrailApplication as TrailApplicationModel;
use Wm\WmPackage\TrailRegistry\Models\TrailRegistryAnomaly as TrailRegistryAnomalyModel;
use Wm\WmPackage\TrailRegistry\Models\TrailRegistryCode as TrailRegistryCodeModel;
use Wm\WmPackage\TrailRegistry\Policies\TrailApplicationPolicy;
use Wm\WmPackage\TrailRegistry\Policies\TrailRegistryAnomalyPolicy;
use Wm\WmPackage\TrailRegistry\Policies\TrailRegistryCodePolicy;
use Wm\WmPackage\TrailRegistry\TrailRegistryClasses;

class WmPackageServiceProvider extends PackageServiceProvider
{
    public function register()
    {
        // Error handler
        $this->app->singleton(
            ExceptionHandler::class,
            Exceptions\Handler::class,

        );

        // A ogni ServingNova Nova rilega l'handler al proprio NovaExceptionHandler: qui lo si
        // sostituisce con la sottoclasse del package, che aggiunge il codice di riferimento ai
        // 500 di nova-api (oc:9181). Un extender sopravvive al bind() di Nova e non dipende
        // dall'ordine in cui i provider registrano i listener di ServingNova.
        $this->app->extend(ExceptionHandler::class, function ($handler, $app) {
            return $handler instanceof NovaExceptionHandler
                && ! $handler instanceof Exceptions\NovaHandler
                ? $app->make(Exceptions\NovaHandler::class)
                : $handler;
        });

        parent::register();

        $this->app->bind(HitsIteratorAggregate::class, ElasticSearchHitsIteratorAggregate::class);

        $this->app->scoped(TaxonomyWhereDisplayService::class);

        // Conversion tolleranti al warning di finfo di certe foto (oc:9141)
        $this->app->bind(FileManipulator::class, FinfoTolerantFileManipulator::class);

        // Renderer delle mappe di stampa: scelto al resolve in base a `map_service.driver`
        $this->app->bind(
            MapRenderer::class,
            fn () => config('wm-package.print.map_service.driver', 'fake') === 'http'
                ? new HttpMapRenderer
                : new FakeMapRenderer
        );

        // Registra il GlobalFileServiceProvider
        $this->app->register(GlobalFileServiceProvider::class);

        // Registra IconSelect FieldServiceProvider
        $this->app->register(FieldServiceProvider::class);
        $this->app->register(\Wm\WmPackage\Nova\Fields\Choice\FieldServiceProvider::class);
        $this->app->register(\Wm\WmPackage\Nova\Fields\LayerFeatures\FieldServiceProvider::class);
        $this->app->register(\Wm\WmPackage\Nova\Fields\FeatureCollectionMap\FieldServiceProvider::class);
        $this->app->register(\Wm\WmPackage\Nova\Fields\BboxField\FieldServiceProvider::class);
        $this->app->register(\Wm\WmPackage\Nova\Fields\FeatureCollectionGrid\FieldServiceProvider::class);
        $this->app->register(\Wm\WmPackage\Nova\Fields\OrderList\FieldServiceProvider::class);
        $this->app->register(\Wm\WmPackage\Nova\Fields\TrackColor\FieldServiceProvider::class);
        $this->app->register(\Wm\WmPackage\Nova\Fields\TranslationsBuilder\FieldServiceProvider::class);
        $this->app->register(\Wm\WmPackage\Nova\Fields\PoiTrackReferenceField\FieldServiceProvider::class);
        $this->app->register(TrailRegistry\Nova\Fields\TrailRegistryMapField\FieldServiceProvider::class);
        $this->app->register(CardServiceProvider::class);
        $this->app->register(LayerAnalyticsCardServiceProvider::class);
    }

    public static function getBasePath(): string
    {
        /** @var WmPackageServiceProvider $provider */
        $provider = app()->getProvider(static::class);

        return realpath($provider->package->basePath('/../'));
    }

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     *
     * @return void
     */
    public function boot()
    {
        parent::boot();
        $this->loadJsonTranslationsFrom(__DIR__.'/../resources/lang');
        // File PHP di traduzione (es. validation.php di oc:8247) senza namespace: il resolver dei
        // messaggi di validazione cerca `validation.custom.*` solo nel gruppo globale. Stanno in
        // una cartella senza JSON perché `FileLoader::loadJsonPaths()` rilegge i `*.json` anche
        // da ogni path PHP registrato, dopo la `lang/` dello shard: con `resources/lang` qui le
        // voci JSON del package vincevano su quelle dello shard (oc:8773).
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang-php');

        $this->registerResponseMacros();

        $packageDirPath = $this->package->basePath('/../');

        // Register Nova CSS/JS assets
        Nova::serving(function () {
            Nova::style('wm-flexible-field', __DIR__.'/../resources/css/flexible-field.css');
            Nova::style('wm-nova-overrides', __DIR__.'/../resources/css/nova.css');
            Nova::style('wm-nova-dropzone', __DIR__.'/../resources/css/nova-dropzone.css');
            Nova::script('wm-nova-overrides', __DIR__.'/../resources/js/nova.js');
            Nova::script('wm-geohub-where-selection', __DIR__.'/../resources/js/geohub-where-selection.js');
            // Dettaglio degli errori nei salvataggi e nelle Action, con i suoi testi (oc:9181)
            Nova::script('wm-nova-error-details', __DIR__.'/../resources/js/nova-error-details.js');
            Nova::translations(ErrorDetails::translations());
            $this->addWmpackageToolsMenuItem();
        });

        // Register routes as Laravel does with RouteServiceProvider
        // assign the correct group and prefix set on Laravel instance
        $this->app->call(function () use ($packageDirPath) {
            Route::name('v2.')
                ->middleware('api')
                ->prefix('api/v2')
                ->group($packageDirPath.'routes/api.php');

            Route::name('default.')
                ->middleware('api')
                ->prefix('api')
                ->group($packageDirPath.'routes/api.php');

            Route::middleware('web')
                ->group($packageDirPath.'routes/web.php');

            // Stampa PDF delle schede (oc:8982): il file dichiara da sé middleware e throttle.
            Route::group([], $packageDirPath.'routes/print.php');

            Route::middleware(['nova'])
                ->prefix('nova-vendor/layer-analytics')
                ->group(function () {
                    Route::get('/global', [AnalyticsController::class, 'global']);
                    // oc:9040: mappa della dashboard. Le due route globali prima di /{layer},
                    // che altrimenti le prenderebbe come id di un layer.
                    Route::get('/live-positions', [AnalyticsController::class, 'livePositions']);
                    Route::get('/all-routes', [AnalyticsController::class, 'allRoutes']);
                    Route::get('/{layer}/live-positions', [AnalyticsController::class, 'layerLivePositions']);
                    Route::get('/{layer}/routes', [AnalyticsController::class, 'layerRoutes']);
                    Route::get('/{layer}', [AnalyticsController::class, 'layer']);
                });

            Route::middleware(['nova'])
                ->prefix('nova-vendor/geohub-where-selection')
                ->group(function () {
                    Route::post('/import', [GeohubWhereSelectionController::class, 'import']);
                });
        });

        // Register policies
        // https://laravel.com/docs/11.x/authorization#registering-policies
        // to check registered policies:
        // ./vendor/bin/testbench tinker --execute "dd(Gate::getPolicyFor("\\Wm\\WmPackage\\Models\\User"))"
        // The procedure below OVERWRITES all application policies.
        // Gate::guessPolicyNamesUsing(function (string $modelClass) {
        //     $t =  "Wm\\WmPackage\\Policies\\".class_basename($modelClass)."Policy";
        //     //dump($t);
        //     return $t;
        // });
        Gate::policy(AppModel::class, AppPolicy::class);

        // Senza una policy registrata Nova autorizza chiunque: la scheda utente era aperta a
        // tutti quelli che entravano in Nova (oc:9158). Si registra il modello del package e
        // quello dello shard, se ne ha uno proprio, come già si fa per il Catasto qui sotto.
        Gate::policy(Models\User::class, Policies\UserPolicy::class);
        if (class_exists(User::class) && User::class !== Models\User::class) {
            Gate::policy(User::class, Policies\UserPolicy::class);
        }

        // Layer e feature collection sono la struttura dell'app, non il suo contenuto: le
        // governa chi la possiede, con `manage-layers` e `manage-feature-collections`
        // (oc:9158). Senza queste due righe Nova le apriva a chiunque entrasse in Nova, perché
        // nessuna policy era registrata.
        Gate::policy(Models\Layer::class, Policies\LayerPolicy::class);
        Gate::policy(Models\FeatureCollection::class, Policies\FeatureCollectionPolicy::class);

        // Le tassonomie classificano i contenuti di tutto lo shard, e le apre `view-taxonomies`
        // (oc:9158). Anche per queste nessuna policy era registrata, benché esistessero.
        Gate::policy(Models\TaxonomyActivity::class, Policies\TaxonomyActivityPolicy::class);
        Gate::policy(Models\TaxonomyPoiType::class, Policies\TaxonomyPoiTypePolicy::class);
        Gate::policy(Models\TaxonomyTheme::class, Policies\TaxonomyThemePolicy::class);
        Gate::policy(Models\TaxonomyWhere::class, Policies\TaxonomyWherePolicy::class);
        Gate::policy(Models\TaxonomyTarget::class, Policies\TaxonomyTargetPolicy::class);
        Gate::policy(Models\TaxonomyWhen::class, Policies\TaxonomyWhenPolicy::class);
        Gate::policy(Models\TaxonomyTerm::class, Policies\TaxonomyTermPolicy::class);

        // Catasto Sentieri (oc:8700): le policy si registrano sempre, anche a
        // dominio spento. Il flag si legge a runtime, e a dominio spento le
        // Resource restano nascoste dal trait HidesWhenTrailRegistryDisabled,
        // che mette il dominio in AND con la policy. Si registra sia il modello
        // base sia quello configurato dallo shard, se diverso.
        foreach ([
            [TrailApplicationModel::class, TrailRegistryClasses::application(), TrailApplicationPolicy::class],
            [TrailRegistryCodeModel::class, TrailRegistryClasses::code(), TrailRegistryCodePolicy::class],
            [TrailRegistryAnomalyModel::class, TrailRegistryClasses::anomaly(), TrailRegistryAnomalyPolicy::class],
        ] as [$base, $configured, $policy]) {
            Gate::policy($base, $policy);
            if ($configured !== $base) {
                Gate::policy($configured, $policy);
            }
        }

        // SENTRY
        $this->app->booted(function () {
            if (app()->bound('sentry')) {
                \Sentry\configureScope(function (Scope $scope) {
                    $scope->setTag('app_name', config('app.name'));
                });
            }
        });

        // BACKUP
        // Questo verrà eseguito dopo che tutti i provider sono stati registrati e avviati
        if (! $this->app->runningUnitTests()) {
            $this->app->booted(function () {
                if (class_exists(BackupConfig::class)) {
                    $this->app->config['backup'] = $this->setDefaultBackupSettings();
                    BackupConfig::rebind();
                    $this->commands([WmBackupCommand::class]);
                }
            });
        }
    }

    public function configurePackage(Package $package): void
    {
        /*
         * This class is a Package Service Provider
         *
         * More info: https://github.com/spatie/laravel-package-tools
         */
        $package
            ->name('wm-package')
            ->hasConfigFile([
                'wm-package',
                'wm-filesystems',
                'wm-backup',
                'wm-media-library',
                'wm-geohub-import',
                'wm-excel-ec-import',
                'wm-elasticsearch',
                'wm-minio',
                'wm-horizon',
                'wm-form-schema',
                'wm-tab-translatable',
                'wm-layer-schema',
                'wm-ec-track-schema',
                'wm-ec-poi-schema',
                'wm-ec-from-ugc-schema',
                'wm-app-languages',
                'wm-logging',
                'wm-osm-import',
            ])
            // ->hasRoutes(['api', 'web'])// Check the boot method, routes are registered there
            ->discoversMigrations()
            ->hasCommands([
                WmPackageCommand::class,
                PrintCleanupCommand::class,
                // WmBackupCommand::class,//See in the boot() method
                WmImportFromGeohubCommand::class,
                WmGeneratePBFCommand::class,
                WmDownloadDbBackupCommand::class,
                WmBuildAppPoisGeojsonCommand::class,
                WmSyncUgcTaxonomyWhereCommand::class,
                WmCleanUgcTrackGeometryCommand::class,
                WmMatchUgcTracksCommand::class,
                WmFixDuplicatedUgcCommand::class,
                WmResyncTaxonomyWhereCommand::class,
                WmBackfillGravatarAvatarsCommand::class,
                WmRestoreDbCommand::class,
                WmGenerateIconsCommand::class,
                WmPackagePublishMigrationCommand::class,
                WmPackagePublishMissingMigrationsCommand::class,
                WmImportEcPoiFromOsmCommand::class,
                WmMakeTaxonomyResourceCommand::class,
            ])
            ->hasViews();
    }

    /**
     * Registra cio' che appartiene ai domini opzionali accesi.
     *
     * Copre le quattro superfici che un dominio puo' toccare — comandi, route,
     * risorse Nova, voci di menu — perche' la promessa del meccanismo e' che a
     * dominio spento il package si comporti come se il dominio non esistesse.
     *
     * **Vincolo strutturale, non convenzione:** le risorse Nova di un dominio
     * NON possono vivere in `src/Nova`. `Nova::resourcesIn()` scandisce quella
     * cartella in modo ricorsivo e registra tutto cio' che ci trova, a
     * prescindere da questo metodo. Vanno dichiarate in
     * `config('wm-package.features.<dominio>.nova_resources')` e collocate
     * altrove. Il vincolo e' verificato da
     * {@see OptionalDomainRegistrationTest}.
     *
     * Eccezione: per il dominio `trail_registry` (Catasto) `nova_resources`
     * resta vuoto, perche' le Resource le registra lo shard con le sue
     * sottoclassi (oc:8539) — vedi il docblock di
     * {@see self::injectMenuSectionItems()}.
     *
     * @see FeaturesService
     * @see docs/resources/OptionalDomains.md
     */
    protected function registerEnabledDomains(): void
    {
        foreach (FeaturesService::enabledDomains() as $domain) {
            $commands = (array) config("wm-package.features.{$domain}.commands", []);

            if ($commands !== []) {
                $this->commands($commands);
            }

            $novaResources = (array) config("wm-package.features.{$domain}.nova_resources", []);

            if ($novaResources !== [] && class_exists(Nova::class)) {
                Nova::resources($novaResources);
            }

            $routes = $this->getPackageBaseDir()."/../routes/domains/{$domain}.php";

            if (file_exists($routes)) {
                $this->loadRoutesFrom($routes);
            }

            // Un dominio puo' portarsi dietro un po' di JavaScript — per ora
            // solo la registrazione dei componenti delle sue card. Si carica
            // qui, non fra gli script di base, cosi' chi non ha acceso il
            // dominio non se lo ritrova nel proprio pannello.
            $script = $this->getPackageBaseDir()."/../resources/js/domains/{$domain}.js";

            if (file_exists($script) && class_exists(Nova::class)) {
                Nova::script("wm-domain-{$domain}", $script);
            }
        }
    }

    /**
     * Accoda $items a una MenuSection esistente chiamata $sectionName, o la
     * crea con quegli item se il consumer non ne ha una con quel nome.
     *
     * Stesso meccanismo gia' in uso per la sezione "Tools" (via reflection,
     * perche' MenuSection non espone un modo pubblico per leggere i propri
     * item/icon/collapsable e ricostruirla accodando) — estratto qui perche'
     * anche la sezione "Catasto" del dominio trail_registry lo riusa,
     * evitando un secondo meccanismo parallelo.
     *
     * La sezione ricostruita riporta anche il `canSee` del consumer e si
     * nasconde se nessuna delle sue voci e' visibile (oc:8700).
     *
     * @param  array<int, mixed>  $menuItems
     * @param  array<int, MenuItem>  $items
     * @return array<int, mixed>
     */
    protected function injectMenuSectionItems(array $menuItems, string $sectionName, array $items, string $icon): array
    {
        foreach ($menuItems as $index => $sectionOrGroup) {
            if (! $sectionOrGroup instanceof MenuSection || $sectionOrGroup->name !== $sectionName) {
                continue;
            }

            // La sezione va ricostruita, non modificata: `items` e' protetta e
            // MenuSection non espone un modo per accodare. Tutto il resto —
            // icona, richiudibilita', stato iniziale — sono proprieta'
            // pubbliche del trait Collapsable, quindi si leggono e si
            // riportano senza reflection.
            //
            // Le voci del package vanno PRIMA di quelle gia' dichiarate dal
            // consumer: sono il contenuto della sezione — i dati su cui si
            // lavora — mentre quelle del consumer sono aggiunte, tipicamente
            // collegamenti a documentazione o strumenti esterni, che stanno
            // meglio in coda.
            //
            // Anche il `canSee` del consumer va riportato (oc:8700), in AND con
            // la regola «almeno una voce visibile».
            $merged = array_merge($items, $this->menuSectionItems($sectionOrGroup));

            $rebuilt = MenuSection::make($sectionOrGroup->name, $merged)
                ->icon($sectionOrGroup->icon ?? $icon)
                ->canSee($this->visibleWhenAnyItemIs($merged, $sectionOrGroup->seeCallback));

            // `collapsedByDefault()` chiama gia' `collapsable()`: chiamarli
            // entrambi renderebbe richiudibile anche una sezione che non lo
            // era. Si riporta lo stato piu' specifico dei due.
            if ($sectionOrGroup->collapsedByDefault) {
                $rebuilt->collapsedByDefault();
            } elseif ($sectionOrGroup->collapsable) {
                $rebuilt->collapsable();
            }

            $menuItems[$index] = $rebuilt;

            return $menuItems;
        }

        // Il consumer non ha dichiarato la sezione: la si crea in fondo, con
        // le voci del package. Chi la vuole altrove — o chiusa di default —
        // la dichiara nel proprio menu, anche vuota, e questo metodo la
        // riempie lasciandola dov'e'.
        $menuItems[] = MenuSection::make($sectionName, $items)
            ->icon($icon)
            ->collapsedByDefault()
            ->canSee($this->visibleWhenAnyItemIs($items, null));

        return $menuItems;
    }

    /**
     * Una sezione si vede solo se almeno una delle sue voci e' visibile
     * (oc:8700): Nova non nasconde da se' una sezione di primo livello vuota,
     * e un utente a cui la policy del Catasto nega tutte le voci vedrebbe
     * «Catasto» senza niente dentro. Il `canSee` che il consumer aveva messo
     * sulla sezione resta in AND: la ricostruzione non lo perde piu'.
     *
     * @param  array<int, mixed>  $items
     */
    protected function visibleWhenAnyItemIs(array $items, ?callable $sectionCallback): \Closure
    {
        return function (Request $request) use ($items, $sectionCallback): bool {
            if ($sectionCallback !== null && ! $sectionCallback($request)) {
                return false;
            }

            foreach ($items as $item) {
                if ($this->menuItemIsVisible($item, $request)) {
                    return true;
                }
            }

            return false;
        };
    }

    /**
     * Se una voce di menu si vede, guardando anche dentro i gruppi.
     *
     * Un `MenuGroup` non ha un `canSee` proprio e risponderebbe sempre di si': un gruppo le cui
     * voci sono tutte negate terrebbe in piedi la sezione, che e' esattamente cio' che la regola
     * «almeno una voce visibile» vuole evitare. Da quando le anomalie sono un gruppo con due voci
     * (oc:8989) il controllo deve scendere di un livello.
     */
    protected function menuItemIsVisible(mixed $item, Request $request): bool
    {
        if (method_exists($item, 'authorizedToSee') && ! $item->authorizedToSee($request)) {
            return false;
        }

        if ($item instanceof MenuGroup) {
            foreach ($item->items as $child) {
                if ($this->menuItemIsVisible($child, $request)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * Le voci gia' presenti in una sezione. `items` e' protetta: e' l'unica
     * cosa per cui serve ancora la reflection, e se un giorno Nova la
     * rendesse pubblica questo metodo sparirebbe.
     *
     * **Non e' un array**: Nova ci mette una `MenuCollection`. Un controllo
     * `is_array()` la scarterebbe in silenzio, e le voci che il consumer ha
     * dichiarato nella sezione sparirebbero nel momento in cui il package ci
     * appende le proprie — e' successo davvero, con la voce della
     * documentazione API dichiarata in «Catasto».
     *
     * @return array<int, mixed>
     */
    protected function menuSectionItems(MenuSection $section): array
    {
        try {
            $property = new \ReflectionProperty($section, 'items');
            $property->setAccessible(true);

            $items = $property->getValue($section);

            if ($items instanceof Collection) {
                return $items->all();
            }

            return is_array($items) ? $items : [];
        } catch (\ReflectionException $e) {
            logger()->error(
                'WM-Package: impossibile leggere le voci della sezione di menu '
                ."«{$section->name}»: ".$e->getMessage()
            );

            return [];
        }
    }

    /**
     * Voci di menu del dominio trail_registry ("Catasto"), iniettate solo a
     * dominio acceso — a interruttore spento nessuna sezione Catasto deve
     * comparire.
     *
     * Le Resource le registra lo shard (oc:8539): ogni voce si
     * risolve per uriKey, fisso nella classe base ed ereditato dalla
     * sottoclasse dello shard. Per modello non funzionerebbe: con un modello
     * sostituito da config, `$model` della Resource resta quello del package
     * e Nova::resourceForModel() non troverebbe nulla. La voce si omette se
     * lo shard non ha registrato la Resource — altrimenti il link porterebbe
     * a una pagina inesistente.
     *
     * @return array<int, MenuItem>
     */
    protected function trailRegistryMenuItems(): array
    {
        $items = [
            ['trail-applications', __('Applications')],
            ['trail-registry-codes', __('Code registry')],
        ];

        $menu = collect($items)
            ->map(fn (array $item) => [Nova::resourceForKey($item[0]), $item[1]])
            ->filter(fn (array $item) => $item[0] !== null)
            ->map(fn (array $item) => MenuItem::resource($item[0])->name($item[1]))
            ->values()
            ->all();

        // Le righe che segnalano qualcosa stanno tutte sotto «Anomalie», divise per
        // come si lavorano: quelle dell'import si correggono alla fonte, le
        // incongruenze si risolvono nel backoffice inserendo il dato che manca
        // (oc:8989). Due voci dello stesso gruppo, non due sezioni: a chi guarda il
        // menu interessa prima «c'e' qualcosa che non va», poi di che genere.
        $anomalies = collect([
            ['trail-registry-anomalies', __('From the import')],
            ['trail-registry-inconsistencies', __('Inconsistencies')],
        ])
            ->map(fn (array $item) => [Nova::resourceForKey($item[0]), $item[1]])
            ->filter(fn (array $item) => $item[0] !== null)
            ->map(fn (array $item) => MenuItem::resource($item[0])->name($item[1]))
            ->values()
            ->all();

        if ($anomalies !== []) {
            $menu[] = MenuGroup::make(__('Anomalies'), $anomalies)->collapsable();
        }

        return $menu;
    }

    /**
     * Macro response()->gpx() e response()->kml() usate da EditorialContentController: senza, le
     * rotte GPX e KML rispondevano sempre 500 (oc:8953).
     *
     * Le macro si registrano sulla classe, che le tiene in modo statico, e non sulla facade
     * `Response`: la facade risolverebbe la ResponseFactory durante il register, e con lei il
     * generatore degli URL, legato alla lista di rotte di quel momento. Le rotte registrate dopo
     * non si troverebbero più per nome, e `route('…')` lancerebbe RouteNotFoundException
     * (oc:8968).
     */
    private function registerResponseMacros(): void
    {
        $types = [
            'gpx' => 'application/gpx+xml',
            'kml' => 'application/vnd.google-earth.kml+xml',
        ];

        foreach ($types as $macro => $contentType) {
            ResponseFactory::macro($macro, function (string $content, int $status = 200, array $headers = []) use ($contentType) {
                $headers['Content-Type'] ??= $contentType;

                /** @var ResponseFactory $this */
                return $this->make($content, $status, $headers);
            });
        }
    }

    public function packageBooted()
    {
        if (FeaturesService::isEnabled('trail_registry')) {
            TrailRegistryClasses::assertValid();
        }
    }

    public function packageRegistered()
    {
        $this->registerEnabledDomains();

        // #######
        // ####### REGISTER PROVIDERS
        // #######

        // This package events
        $this->app->register(EventServiceProvider::class);

        // JWT
        $this->app->register(LaravelServiceProvider::class);

        // ElasticSearch
        $this->app->register(ElasticSearchServiceProvider::class);

        // Schedule
        $this->app->register(ScheduleServiceProvider::class);

        // Register the correct import service for the ImportEcMediaJob
        $this->app->when(ImportEcMediaJob::class)
            ->needs(GeohubImportService::class)
            ->give(function () {
                return new EcMediaImportService;
            });

        // Register the correct import service for the ImportUgcMediaJob
        $this->app->when(ImportUgcMediaJob::class)
            ->needs(GeohubImportService::class)
            ->give(function () {
                return new UgcMediaImportService;
            });

        // Register the morphMap for polymorphic relationships
        Relation::morphMap([
            'App\Models\UgcPoi' => Models\UgcPoi::class,
            'App\Models\UgcTrack' => Models\UgcTrack::class,
            'App\Models\EcPoi' => Models\EcPoi::class,
            'App\Models\EcTrack' => Models\EcTrack::class,
            'App\Models\Layer' => Models\Layer::class,
            'App\Models\App' => AppModel::class,
            // GeometryModel::getMorphClass() salva il tipo come 'App\Models\<Classe>': senza
            // l'alias, il media di un'attività non si risolve dove lo shard non ha quella classe
            // (oc:9080).
            'App\Models\TaxonomyActivity' => Models\TaxonomyActivity::class,
        ]);

        // Le assegnazioni a un ambito non esistono piu' (oc:9209): un ruolo si assegna per
        // un'app, e la riga vive in `model_has_roles`, dove la foreign key su `role_id` e la
        // cancellazione dell'utente bastano a tenerla pulita. Qui non serve piu' niente.

        $this->assertRolesPerAppConfigured();

        // #######
        // ####### CONFIGURATIONS OVERRIDE
        // #######

        $this->app->config['filesystems.disks'] = [
            ...config('wm-filesystems.disks', []),
            ...$this->app->config['filesystems.disks'],
        ];

        $this->app->config['tab-translatable'] = config('wm-tab-translatable', []);

        // Merge elasticsearch configuration from wm-elasticsearch
        $wmElasticsearchConfig = config('wm-elasticsearch', []);
        if (isset($wmElasticsearchConfig['host'])) {
            $this->app->config['elasticsearch.host'] = $wmElasticsearchConfig['host'];
        }
        if (isset($wmElasticsearchConfig['user'])) {
            $this->app->config['elasticsearch.user'] = $wmElasticsearchConfig['user'];
        }
        if (isset($wmElasticsearchConfig['password'])) {
            $this->app->config['elasticsearch.password'] = $wmElasticsearchConfig['password'];
        }
        if (isset($wmElasticsearchConfig['cloud_id'])) {
            $this->app->config['elasticsearch.cloud_id'] = $wmElasticsearchConfig['cloud_id'];
        }
        if (isset($wmElasticsearchConfig['api_key'])) {
            $this->app->config['elasticsearch.api_key'] = $wmElasticsearchConfig['api_key'];
        }
        if (isset($wmElasticsearchConfig['ssl_verification'])) {
            $this->app->config['elasticsearch.ssl_verification'] = $wmElasticsearchConfig['ssl_verification'];
        }
        if (isset($wmElasticsearchConfig['queue'])) {
            $this->app->config['elasticsearch.queue'] = $wmElasticsearchConfig['queue'];
        }
        $this->app->config['elasticsearch.indices'] =
            config('wm-elasticsearch.indices', []);

        // // Bind BackupConfig to the container to solve the instantiation error in WmBackupCommand
        // $this->app->scoped(
        //     BackupConfig::class,
        //     function () {
        //         $backupConfig = config('backup');

        //         return BackupConfig::fromArray($backupConfig);
        //     }
        // );

        $this->app->config['media-library'] = array_merge(
            $this->app->config['media-library'] ?? [],
            config('wm-media-library', []),
        );

        // merge geohub database config
        $this->app->config['database.connections'] = array_merge(
            $this->app->config['database.connections'],
            config('wm-geohub-import.connections', []),
        );

        // Configure logging channels
        // SOLUZIONE 1 - SEMPLICE: LE CONFIG DEI LOG BENGONO SOVRASCRITTE DOPO LA REGISRTAZIONE DEL PROVIDER
        if (isset($this->app->config['logging'])) {
            $wmLogging = config('wm-logging', []);
            $appChannels = $this->app->config['logging']['channels'] ?? [];
            $wmChannels = $wmLogging['channels'] ?? [];
            $merged = array_merge($this->app->config['logging'], $wmLogging);
            // Deep merge channels so app-defined channels are not lost
            $merged['channels'] = array_merge($wmChannels, $appChannels);
            $this->app->config['logging'] = $merged;
        }
        if (isset($this->app->config['logging.channels'])) {
            $this->app->config['logging.channels'] = array_merge(
                $this->app->config['logging.channels'],
                config('wm-geohub-import.logging.channels', []),
            );
        }

        // Configure Horizon
        if (isset($this->app->config['horizon']) && is_array($this->app->config['horizon'])) {
            // Merge wm-package horizon config (non-overwriting)
            $appHorizonConfig = $this->app->config['horizon'] ?? [];
            $wmPackageHorizonConfig = config('wm-horizon', []);
            $appHorizonConfig = $this->mergeHorizonConfigs($appHorizonConfig, $wmPackageHorizonConfig);

            // Merge wm-geohub-import horizon config (potentially overwriting environments)
            $importHorizonConfig = config('wm-geohub-import.horizon', []);
            if (isset($importHorizonConfig['environments']) && isset($appHorizonConfig['environments'])) {
                foreach ($importHorizonConfig['environments'] as $env => $supervisors) {
                    // Ensure the environment exists before merging
                    if (! isset($appHorizonConfig['environments'][$env])) {
                        $appHorizonConfig['environments'][$env] = [];
                    }
                    // Merge supervisors for the specific environment using array_merge (overwrites)
                    $appHorizonConfig['environments'][$env] = array_merge(
                        $appHorizonConfig['environments'][$env],
                        $supervisors
                    );
                }
            }

            // Update the application's final horizon configuration
            $this->app->config['horizon'] = $appHorizonConfig;
        }
    }

    /**
     * Merges Horizon configuration from a source array into a target array (non-overwriting).
     * Prioritizes keys already existing in the target array.
     *
     * @param  array  $target  The application's Horizon configuration.
     * @param  array  $source  The package's Horizon configuration.
     * @return array The merged Horizon configuration.
     */
    private function mergeHorizonConfigs(array $target, array $source): array
    {
        // Merge 'defaults' section (non-overwriting)
        $mergedDefaults = $target['defaults'] ?? [];
        foreach ($source['defaults'] ?? [] as $key => $value) {
            if (! isset($mergedDefaults[$key])) {
                $mergedDefaults[$key] = $value;
            }
        }
        $target['defaults'] = $mergedDefaults;

        // Merge 'environments' section (non-overwriting for supervisors within each environment)
        $mergedEnvironments = $target['environments'] ?? [];
        foreach ($source['environments'] ?? [] as $env => $sourceSupervisors) {
            // Ensure the environment array exists in the target
            if (! isset($mergedEnvironments[$env])) {
                $mergedEnvironments[$env] = [];
            }
            // Merge supervisors for the current environment (non-overwriting)
            foreach ($sourceSupervisors as $supervisorName => $supervisorConfig) {
                if (! isset($mergedEnvironments[$env][$supervisorName])) {
                    $mergedEnvironments[$env][$supervisorName] = $supervisorConfig;
                }
            }
        }
        $target['environments'] = $mergedEnvironments;

        return $target; // Return the modified target array
    }

    /**
     * Register the application's Nova resources.
     *
     * @return void
     */
    protected function resources()
    {
        // `Nova::resourcesIn()` registra tutto cio' che trova nella cartella, classi astratte
        // comprese: Nova poi prova a istanziarle — per esempio risolvendo la Resource di una
        // relazione — e muore con «Cannot instantiate abstract class». Qui si registra solo
        // quello che si puo' istanziare davvero.
        $resources = [];

        foreach ((new Finder)->in($this->getPackageBaseDir().'/Nova')->files()->name('*.php') as $file) {
            $class = 'Wm\\WmPackage\\Nova\\'.str_replace(
                ['/', '.php'],
                ['\\', ''],
                ltrim(str_replace($this->getPackageBaseDir().'/Nova', '', $file->getRealPath()), '/')
            );

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || ! $reflection->isSubclassOf(NovaResource::class)) {
                continue;
            }

            $resources[] = $class;
        }

        Nova::resources($resources);
    }

    /**
     * Get the dashboards that should be listed in the Nova sidebar.
     *
     * @return array
     */
    protected function dashboards()
    {
        return [];
    }

    /**
     * Get the tools that should be listed in the Nova sidebar.
     *
     * @return array
     */
    public function tools()
    {
        return [];
    }

    /**
     * Configure default settings for spatie/laravel-backup
     */
    protected function setDefaultBackupSettings(): array
    {
        $packageConfig = config('wm-backup');
        $appConfig = $this->app->config['backup'];

        $appConfig['backup']['source']['databases'] = $packageConfig['backup']['source']['databases'];
        $appConfig['backup']['database_dump_compressor'] = $packageConfig['backup']['database_dump_compressor'];
        $appConfig['backup']['destination']['disks'] = $packageConfig['backup']['destination']['disks'];
        $appConfig['cleanup'] = $packageConfig['cleanup'];

        return $appConfig;
    }

    protected function addWmpackageToolsMenuItem()
    {
        $createHorizonMenuItem = function () {
            $menuItem = MenuItem::externalLink(__('Horizon'), url('/horizon'))
                ->canSee(fn () => optional(Auth::user())->hasRole('Administrator'))
                ->openInNewTab();

            return $menuItem;
        };
        $createDownloadDbMenuItem = function () {
            $menuItem = MenuItem::externalLink(__('Download DB'), route('download.db'))
                ->canSee(fn () => optional(Auth::user())->hasRole('Administrator'))
                ->openInNewTab();

            return $menuItem;
        };
        $createRestoreDbMenuItem = function () {
            // Create a menu item that opens the restore confirmation page
            // Only show in non-production environments
            $menuItem = MenuItem::externalLink(__('Restore DB'), route('restore.db.show'))
                ->canSee(fn () => ! App::environment('production') && optional(Auth::user())->hasRole('Administrator'))
                ->openInNewTab();

            return $menuItem;
        };
        $createMinioMenuItem = function () {
            // Determina l'URL in base all'ambiente
            $environment = app()->environment();
            if ($environment === 'local') {
                $url = config('wm-minio.console_url', 'http://localhost:9003');
            } elseif ($environment === 'production') {
                // Non mostrare in produzione
                return null;
            } else {
                // Staging, testing, ecc.
                $url = url('/minio');
            }

            $menuItem = MenuItem::externalLink(__('Minio'), $url)
                ->canSee(fn () => optional(Auth::user())->hasRole('Administrator'))
                ->openInNewTab();

            return $menuItem;
        };
        $createKibanaMenuItem = function () {
            // Determina l'URL in base all'ambiente
            $environment = app()->environment();
            if ($environment === 'local') {
                $url = 'http://0.0.0.0:5601';
            } elseif ($environment === 'production') {
                // Non mostrare in produzione
                return null;
            } else {
                // Staging, testing, ecc.
                $url = url('/kibana');
            }
            $menuItem = MenuItem::externalLink(__('Kibana'), $url)
                ->canSee(fn () => optional(Auth::user())->hasRole('Administrator'))
                ->openInNewTab();

            return $menuItem;
        };

        if (Nova::$mainMenuCallback) {
            $originalCallback = Nova::$mainMenuCallback;

            Nova::mainMenu(function (Request $request) use ($originalCallback, $createDownloadDbMenuItem, $createRestoreDbMenuItem, $createMinioMenuItem, $createHorizonMenuItem, $createKibanaMenuItem) {
                $menuItems = call_user_func($originalCallback, $request);
                $downloadDbMenuItem = $createDownloadDbMenuItem();
                $restoreDbMenuItem = $createRestoreDbMenuItem();
                $minioMenuItem = $createMinioMenuItem();
                $horizonMenuItem = $createHorizonMenuItem();
                $kibanaMenuItem = $createKibanaMenuItem();

                $toolsItems = [];
                if ($horizonMenuItem !== null) {
                    $toolsItems[] = $horizonMenuItem;
                }
                if ($minioMenuItem !== null) {
                    $toolsItems[] = $minioMenuItem;
                }
                if ($kibanaMenuItem !== null) {
                    $toolsItems[] = $kibanaMenuItem;
                }
                $toolsItems[] = $downloadDbMenuItem;
                $toolsItems[] = $restoreDbMenuItem;

                $menuItems = $this->injectMenuSectionItems($menuItems, __('Tools'), $toolsItems, 'briefcase');

                if (FeaturesService::isEnabled('trail_registry')) {
                    $menuItems = $this->injectMenuSectionItems($menuItems, __('Trail registry'), $this->trailRegistryMenuItems(), 'map');
                }

                return $menuItems;
            });
        } else {
            Nova::mainMenu(function (Request $request) use ($createDownloadDbMenuItem, $createRestoreDbMenuItem, $createMinioMenuItem, $createHorizonMenuItem, $createKibanaMenuItem) {
                $toolsItems = [$createDownloadDbMenuItem()];
                $minioMenuItem = $createMinioMenuItem();
                if ($minioMenuItem !== null) {
                    $toolsItems[] = $minioMenuItem;
                }
                $horizonMenuItem = $createHorizonMenuItem();
                if ($horizonMenuItem !== null) {
                    $toolsItems[] = $horizonMenuItem;
                }
                $kibanaMenuItem = $createKibanaMenuItem();
                if ($kibanaMenuItem !== null) {
                    $toolsItems[] = $kibanaMenuItem;
                }
                $toolsItems[] = $createRestoreDbMenuItem();

                // Chiuse di default: e' il menu di un pannello che ha gia'
                // parecchie sezioni, e aprirle tutte all'ingresso costringe a
                // scorrere per trovare quella che serve.
                $menuItems = [
                    MenuSection::make(__('Tools'), $toolsItems)
                        ->icon('color-swatch')
                        ->collapsedByDefault()
                        ->canSee($this->visibleWhenAnyItemIs($toolsItems, null)),
                ];

                if (FeaturesService::isEnabled('trail_registry')) {
                    $catastoItems = $this->trailRegistryMenuItems();

                    // Stessa regola di injectMenuSectionItems() (oc:8700):
                    // senza voci visibili la sezione non si mostra.
                    $menuItems[] = MenuSection::make(__('Trail registry'), $catastoItems)
                        ->icon('map')
                        ->collapsedByDefault()
                        ->canSee($this->visibleWhenAnyItemIs($catastoItems, null));
                }

                return $menuItems;
            });
        }
    }

    /**
     * Config e schema devono dire la stessa cosa sui ruoli per app (oc:9209).
     *
     * Se `permission.teams` è spento ma la colonna c'è, ogni scrittura finisce su una colonna
     * obbligatoria lasciata nulla; se è acceso e la colonna manca, ogni lettura è un errore
     * SQL. In entrambi i casi il sintomo arriva lontano dalla causa, quindi si dice qui cosa
     * non torna e come si rimedia.
     *
     * Non blocca i comandi che servono a rimediare: `migrate` è esattamente ciò che va
     * lanciato quando la colonna manca, e farlo fallire chiuderebbe l'unica via d'uscita.
     */
    protected function assertRolesPerAppConfigured(): void
    {
        // Sotto test non si guarda: lo schema del database di prova si rifà a ogni corsa, e al
        // boot può essere quello della corsa precedente — il controllo parlerebbe di una
        // colonna che le migration stanno per creare. Chi configura i test è il TestCase.
        if ($this->app->runningUnitTests()) {
            return;
        }

        if ($this->app->runningInConsole() && $this->runningRemedyCommand()) {
            return;
        }

        $table = config('permission.table_names.model_has_roles');

        try {
            // Finché la tabella non c'è non c'è niente da confrontare: è lo stato di un
            // database non ancora migrato, e sotto test è lo stato normale all'avvio, perché
            // le migration girano dopo il boot. Parlare qui direbbe «manca la colonna» a chi
            // sta per crearla.
            if (! Schema::hasTable($table)) {
                return;
            }

            $hasColumn = Schema::hasColumn($table, 'app_id');
        } catch (\Throwable) {
            // Database non raggiungibile: non è questo il controllo che deve segnalarlo.
            return;
        }

        $teamsOn = (bool) config('permission.teams');

        if ($teamsOn === $hasColumn) {
            return;
        }

        throw new \RuntimeException($teamsOn
            ? 'I ruoli per app sono accesi in config/permission.php ma la colonna `app_id` non '
              .'esiste in `model_has_roles`: pubblica e lancia le migration del package '
              .'(`php artisan vendor:publish --tag=wm-package-migrations && php artisan migrate`).'
            : 'La colonna `app_id` esiste in `model_has_roles` ma `permission.teams` è spento in '
              .'config/permission.php: accendilo, insieme a `column_names.team_foreign_key` = '
              .'`app_id`, altrimenti ogni assegnazione di ruolo fallisce.');
    }

    /**
     * I comandi con cui si esce da una configurazione incoerente, che il controllo non blocca.
     */
    protected function runningRemedyCommand(): bool
    {
        $command = $_SERVER['argv'][1] ?? '';

        foreach (['migrate', 'vendor:publish', 'config:', 'cache:', 'package:discover', 'optimize'] as $prefix) {
            if (str_starts_with($command, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
