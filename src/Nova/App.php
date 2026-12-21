<?php

namespace Wm\WmPackage\Nova;

use App\Nova\User as NovaUser;
use Ebess\AdvancedNovaMediaLibrary\Fields\Images as EbessImages;
use Wm\WmPackage\Models\Assignment;
use Illuminate\Support\Facades\Config;
use Kongulov\NovaTabTranslatable\NovaTabTranslatable;
use Laravel\Nova\Fields\BelongsTo;
use Laravel\Nova\Fields\Boolean;
use Laravel\Nova\Fields\Code;
use Laravel\Nova\Fields\Color;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Fields\FormData;
use Laravel\Nova\Fields\MorphToMany;
use Laravel\Nova\Fields\Heading;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Fields\Number;
use Laravel\Nova\Fields\Repeater;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Fields\Textarea;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Resource;
use Laravel\Nova\Tabs\Tab;
use Marshmallow\Tiptap\Tiptap;
use Outl1ne\MultiselectField\Multiselect;
use Whitecube\NovaFlexibleContent\Flexible;
use Wm\WmPackage\Jobs\Track\UpdateEcTrackAwsJob;
use Wm\WmPackage\Models\App as ModelsApp;
use Wm\WmPackage\Models\FeatureCollection as FeatureCollectionModel;
use Wm\WmPackage\Models\Layer;
use Wm\WmPackage\Models\TaxonomyActivity as TaxonomyActivityModel;
use Wm\WmPackage\Models\TaxonomyPoiType as TaxonomyPoiTypeModel;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Models\Tile;
use Wm\WmPackage\Nova\Actions\BuildAppPoisGeojsonAction;
use Wm\WmPackage\Nova\Actions\ExecuteEcTrackDataChainAction;
use Wm\WmPackage\Nova\Actions\GenerateAppIconsAction;
use Wm\WmPackage\Nova\Actions\RegenerateAppPbfAction;
use Wm\WmPackage\Nova\Actions\ReindexAppScoutAction;
use Wm\WmPackage\Nova\Cards\ApiLinksCard\AppApiLinksCard;
use Wm\WmPackage\Nova\Fields\BboxField\BboxField;
use Wm\WmPackage\Nova\Fields\FlexibleTranslatable;
use Wm\WmPackage\Nova\Fields\OrderList\src\OrderList;
use Wm\WmPackage\Nova\Fields\StoreVersionField;
use Wm\WmPackage\Nova\Fields\TranslationsBuilder\TranslationsBuilder;
use Wm\WmPackage\Nova\Flexible\ConfigHome\HorizontalScrollItemRepeatable;
use Wm\WmPackage\Nova\Flexible\ConfigHome\HorizontalScrollPoiTrackItemRepeatable;
use Wm\WmPackage\Nova\Flexible\ConfigHome\HorizontalScrollPoiTrackRepeaterJsonPreset;
use Wm\WmPackage\Nova\Flexible\ConfigHome\HorizontalScrollRepeaterJsonPreset;
use Wm\WmPackage\Nova\Flexible\Resolvers\ConfigHomeResolver;
use Wm\WmPackage\Nova\Flexible\Resolvers\ConfigOverlaysResolver;
use Wm\WmPackage\Services\DetailTaxonomiesService;
use Wm\WmPackage\Services\IconSvgService;
use Wm\WmPackage\Services\Models\App\AppConfigService;
use Wm\WmPackage\Services\Models\App\HomeTaxonomyImageResolver;
use Wm\WmPackage\Services\Models\UgcTrackMatchingService;
use Wm\WmPackage\Services\RolesAndPermissionsService;
use Wm\WmPackage\Services\TaxonomyWhereDisplayService;
use Wm\WmPackage\Support\ImportedAppProperties;
use Wm\WmPackage\Support\TaxonomyTermLabel;

class App extends Resource
{
    public static $model = ModelsApp::class;

    protected function tiptapButtons(): array
    {
        return [
            'heading',
            '|',
            'bold',
            'italic',
            'underline',
            '|',
            'bulletList',
            'orderedList',
            '|',
            'link',
            'image',
            '|',
            'textAlign',
            '|',
            'horizontalRule',
            '|',
            'editHtml',
        ];
    }

    /**
     * The single value that should be used to represent the resource when being displayed.
     *
     * @var string
     */
    public static $title = 'name';

    public function fields(NovaRequest $request): array
    {
        return [
            ID::make()->sortable(),
            Text::make('Name')->sortable(),

            // Gli utenti che possono lavorare sui contenuti di questa app senza esserne owner
            // (oc:9158). Chi può aggiungerli e toglierli lo decide AppPolicy, con il permesso
            // manage-assignments.
            // Visibile a chi assegna, come il campo gemello sulla scheda dell'utente.
            MorphToMany::make(__('Assigned users'), 'assignedUsers', NovaUser::class)
                ->fields(fn () => [
                    Select::make(__('Role'), 'role')
                        ->options([Assignment::ROLE_EDITOR => __('Editor')])
                        ->default(Assignment::ROLE_EDITOR)
                        ->rules('required'),
                ])
                ->canSee(fn (NovaRequest $request) => $request->user()?->can(RolesAndPermissionsService::MANAGE_ASSIGNMENTS) ?? false),

            Tab::group('Configuration', [
                Tab::make('frontend', $this->app_tab()),
                Tab::make('Release', $this->app_release_data_tab()),
                Tab::make('home', $this->home_tab()),
                Tab::make('translations', $this->translations_tab()),
                Tab::make(__('Taxonomies'), $this->taxonomies_tab()),
                Tab::make('map', $this->map_tab()),
                Tab::make('pois', $this->pois_tab()),
                Tab::make('theme', $this->theme_tab()),
                Tab::make('pages', $this->pages_tab()),
                Tab::make('acquisition_form', $this->acquisition_form_tab()),
                Tab::make('filters', $this->filters_tab()),
                Tab::make('wordpress', $this->wordpress_tab()),
                Tab::make('languages', $this->languages_tab()),
                Tab::make('searchable', $this->searchable_tab()),
                Tab::make('analytics', $this->analytics_tab()),
                Tab::make('overlays', $this->overlays_tab()),
                Tab::make('UGC', $this->ugc_tab()),
            ]),

            // TODO: implement fields
        ];
    }

    /**
     * Le tassonomie di classificazione accese in questa app (oc:8910).
     *
     * Si configura da qui, non dalla scheda della tassonomia: chi mette in piedi un'app decide
     * in un posto solo quali classificazioni vedranno i suoi contenuti. Quelli di sistema
     * arrivano accesi alla nascita dell'app e si possono spegnere; gli altri si accendono qui.
     *
     * @return array<int, Field>
     */
    protected function taxonomies_tab(): array
    {
        $options = TaxonomyTerm::query()
            ->taxonomies()
            ->orderBy('is_system', 'desc')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (TaxonomyTerm $v) => [
                $v->id => TaxonomyTermLabel::for($v).($v->is_system ? ' — '.__('System taxonomy') : ''),
            ])
            ->all();

        // Un elenco per tipo di contenuto, e non uno solo, perché l'accensione e l'ambito sono
        // due domande diverse: la stessa tassonomia, condivisa fra app, può valere sulle EC
        // Track di una e sui EC Poi di un'altra. Una tassonomia scelta in tutti e due vale per
        // entrambi; sui Layer, dove le tassonomie sono filtri, valgono comunque tutte (oc:8910).
        return [
            $this->taxonomiesForModelField(__('EC Track taxonomies'), 'taxonomies_ec_track', 'EcTrack', $options),
            $this->taxonomiesForModelField(__('EC Poi taxonomies'), 'taxonomies_ec_poi', 'EcPoi', $options),
        ];
    }

    /**
     * L'elenco delle tassonomie accese per un tipo di contenuto.
     *
     * Legge e scrive il pivot `app_taxonomy_term`: la riga esiste se la tassonomia è accesa in
     * almeno un elenco, e `models` dice in quali. Il `fillUsing` non può fare un `sync()` per
     * campo — il secondo cancellerebbe quello che ha scritto il primo — quindi ognuno aggiorna
     * solo il proprio modello dentro `models`.
     *
     * @param  array<int, string>  $options
     */
    protected function taxonomiesForModelField(string $label, string $attribute, string $model, array $options): Multiselect
    {
        return Multiselect::make($label, $attribute)
            ->options($options)
            ->help(__('Only the taxonomies enabled here appear on these contents of this app.'))
            ->resolveUsing(fn () => $this->resource->exists
                ? $this->resource->taxonomies()->get()
                    ->filter(fn (TaxonomyTerm $t) => self::pivotCoversModel($t->pivot->models ?? null, $model))
                    ->pluck('id')
                    ->all()
                : [])
            ->fillUsing(function (NovaRequest $request, $appModel, $attr, $requestAttribute) use ($options, $model) {
                $selected = $request->input($requestAttribute);
                if (is_string($selected)) {
                    $decoded = json_decode($selected, true);
                    $selected = is_array($decoded) ? $decoded : [$selected];
                }
                $selected = collect((array) $selected)
                    ->filter(fn ($id) => $id !== null && $id !== '' && array_key_exists((int) $id, $options))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                // Dopo il salvataggio: un'app appena creata non ha ancora un id.
                return function () use ($appModel, $selected, $model) {
                    $appModel->syncTaxonomiesForModel($model, $selected);
                };
            });
    }

    /**
     * Il valore `models` del pivot copre questo modello: nullo o vuoto vuol dire tutti.
     */
    protected static function pivotCoversModel(mixed $models, string $model): bool
    {
        $models = is_string($models) ? json_decode($models, true) : $models;

        return ! is_array($models) || $models === [] || in_array($model, $models, true);
    }

    public function fieldsForCreate(NovaRequest $request): array
    {
        return [
            Text::make('Name')
                ->rules('required'),
            Text::make(__('Customer Name'), 'customer_name')
                ->rules('required')
                ->help(__('Name of the customer or organization that owns this app.')),
            Text::make(__('Sku'), 'sku')
                ->rules('required', 'unique:apps,sku')
                ->help(__('Unique app identifier on the stores (App Store and Play Store).')),
            BelongsTo::make(__('Author'), 'author', NovaUser::class)
                ->nullable()
                ->searchable()
                ->help(__('User responsible for this app. Leave empty if not applicable.')),
        ];
    }

    public function cards(NovaRequest $request): array
    {
        if (! $request->resourceId) {
            return [];
        }

        return [
            new AppApiLinksCard($request->findModelOrFail()),
        ];
    }

    public function actions(NovaRequest $request): array
    {
        $superAdminOnly = fn (NovaRequest $req) => RolesAndPermissionsService::allows($req);

        return [
            (new RegenerateAppPbfAction)
                ->onlyOnDetail()
                ->canSee($superAdminOnly)
                ->canRun($superAdminOnly)
                ->confirmText(__('Are you sure you want to regenerate all PBFs for this app? This operation may take a long time.'))
                ->confirmButtonText(__('Yes, regenerate'))
                ->cancelButtonText(__('Cancel')),
            (new ReindexAppScoutAction)
                ->onlyOnDetail()
                ->canSee($superAdminOnly)
                ->canRun($superAdminOnly)
                ->confirmText(__('Are you sure you want to reindex the search for this app? This operation may take a long time.'))
                ->confirmButtonText(__('Yes, reindex'))
                ->cancelButtonText(__('Cancel')),
            ExecuteEcTrackDataChainAction::make([
                fn ($track) => new UpdateEcTrackAwsJob($track),
            ], __('Update Tracks on AWS'))
                ->onlyOnDetail()
                ->canSee($superAdminOnly)
                ->canRun($superAdminOnly)
                ->confirmText(__('Are you sure you want to update all tracks of this app on AWS?'))
                ->confirmButtonText(__('Yes, update'))
                ->cancelButtonText(__('No, cancel')),
            ExecuteEcTrackDataChainAction::make()
                ->onlyOnDetail()
                ->canSee($superAdminOnly)
                ->canRun($superAdminOnly)
                ->confirmText(__('Are you sure you want to process all tracks of this app?'))
                ->confirmButtonText(__('Yes, process'))
                ->cancelButtonText(__('No, cancel')),
            (new BuildAppPoisGeojsonAction)
                ->onlyOnDetail()
                ->canSee($superAdminOnly)
                ->canRun($superAdminOnly)
                ->confirmText(__('Are you sure you want to regenerate pois.geojson for this app? The job will be queued and may take a while.'))
                ->confirmButtonText(__('Yes, regenerate'))
                ->cancelButtonText(__('Cancel')),
            (new GenerateAppIconsAction)
                ->onlyOnDetail()
                ->canSee($superAdminOnly)
                ->canRun($superAdminOnly)
                ->confirmText(__('Are you sure you want to regenerate icons.json for this app? This operation may take a while.'))
                ->confirmButtonText(__('Yes, regenerate'))
                ->cancelButtonText(__('Cancel')),
        ];
    }

    protected function webapp_tab(): array
    {
        return [
            Heading::make(
                <<<'HTML'
                <h2><strong>WEBAPP</strong></h2>
                HTML
            )->asHtml()->hideFromIndex(),
            Boolean::make(__('Show Auth at startup'), 'webapp_auth_show_at_startup')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Shows the authentication and registration page for users')),
            // Importata da Geohub (oc:8488), nessun campo Nova prima. Alimenta WEBAPP.draw_poi_show.
            $this->importedPropertyField('draw_poi_show'),
        ];
    }

    private function mobileAuthDependent(Boolean $field): Boolean
    {
        return $field->dependsOn('auth_show_at_startup', function (Boolean $field, NovaRequest $request, FormData $formData) {
            if (! $formData->boolean('auth_show_at_startup')) {
                $lockMessage = __('Requires authentication at startup to be enabled');
                $field->readonly(true)
                    ->help(implode(' — ', array_filter([$field->helpText, $lockMessage])));
            }
        });
    }

    protected function mobile_tab(): array
    {
        return [
            Heading::make(
                <<<'HTML'
                <h2><strong>MOBILE</strong></h2>
                HTML
            )->asHtml()->hideFromIndex(),
            Boolean::make(__('Show Auth at startup'), 'auth_show_at_startup')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Shows the authentication and registration page for users')),
            Text::make(__('Geolocation Record Enable'), 'geolocation_record_enable', function () {
                $effective = $this->auth_show_at_startup && $this->geolocation_record_enable;

                return $effective
                    ? '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" data-slot="icon" class="w-6 h-6 text-green-500"><path fill-rule="evenodd" d="M2.25 12c0-5.385 4.365-9.75 9.75-9.75s9.75 4.365 9.75 9.75-4.365 9.75-9.75 9.75S2.25 17.385 2.25 12Zm13.36-1.814a.75.75 0 1 0-1.22-.872l-3.236 4.53L9.53 12.22a.75.75 0 0 0-1.06 1.06l2.25 2.25a.75.75 0 0 0 1.14-.094l3.75-5.25Z" clip-rule="evenodd"/></svg>'
                    : '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" data-slot="icon" class="w-6 h-6 text-red-500"><path fill-rule="evenodd" d="M12 2.25c-5.385 0-9.75 4.365-9.75 9.75s4.365 9.75 9.75 9.75 9.75-4.365 9.75-9.75S17.385 2.25 12 2.25Zm-1.72 6.97a.75.75 0 1 0-1.06 1.06L10.94 12l-1.72 1.72a.75.75 0 1 0 1.06 1.06L12 13.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L13.06 12l1.72-1.72a.75.75 0 1 0-1.06-1.06L12 10.94l-1.72-1.72Z" clip-rule="evenodd"/></svg>';
            })->asHtml()->onlyOnDetail(),
            $this->mobileAuthDependent(
                Boolean::make(__('Geolocation Record Enable'), 'geolocation_record_enable')
                    ->default(false)
                    ->onlyOnForms()
                    ->help(__('Enables user geolocation recording on tracks'))
            ),
            Boolean::make(__('Show Download Tiles'), 'properties->show_download_tiles')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Shows the download tiles button on the map')),
            Text::make(__('Min App Version'), 'properties->min_app_version')
                ->hideFromIndex()
                ->placeholder('0.0.0')
                ->rules('nullable', 'regex:/^\\d+\\.\\d+\\.\\d+$/')
                ->help(__('Minimum app version required. Versions below this value will be blocked and forced to update. Format: X.Y.Z (e.g. 3.1.10, 0.12.55, 12.55.32).')),
            Boolean::make(__('Native App Deep Link'), 'properties->native_app_deep_link_enabled')
                ->default(false)
                ->hideFromIndex()
                ->help(__('When enabled, this app is registered in the shared well-known file so links open the native app directly instead of the browser, and a QR code / direct link field becomes available on Track and Poi detail pages.')),
        ];
    }

    protected function widget_tab(): array
    {
        return [
            Heading::make(
                <<<'HTML'
                <h2><strong>WIDGET</strong></h2>
                HTML
            )->asHtml()->hideFromIndex(),
            Boolean::make(__('Enable Web Component copy (layers and tracks)'), 'properties->layer_web_component_enabled')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Shows a button in layer and track details to copy the wm-layer-map web component snippet')),
        ];
    }

    /** Parametri della corrispondenza fra UgcTrack ed EcTrack per segmenti (oc:8773). */
    protected function ugc_tab(): array
    {
        return [
            // CORRISPONDENZA FRA UGC TRACK ED EC TRACK
            Heading::make(
                '<h2><strong>'.e(__('UGC TRACK MATCHING WITH EC TRACKS')).'</strong></h2>'
                .'<p>'.e(__('Every UGC track is compared with the EC tracks of the app to know which EC tracks, and therefore which layers, it crossed. Each EC track is split into fixed-length segments: a segment counts as covered if the UGC track passes within the given distance. Changing these values recomputes all the UGC tracks of the app.')).'</p>'
            )->asHtml()->hideFromIndex(),
            Number::make(__('EC track segment length (m)'), 'properties->'.UgcTrackMatchingService::SEGMENT_LENGTH_KEY)
                ->min(UgcTrackMatchingService::SEGMENT_LENGTH_MIN)
                ->max(UgcTrackMatchingService::SEGMENT_LENGTH_MAX)
                ->step(1)
                ->nullable()
                ->rules('nullable', 'integer', 'between:'.UgcTrackMatchingService::SEGMENT_LENGTH_MIN.','.UgcTrackMatchingService::SEGMENT_LENGTH_MAX)
                ->placeholder((string) config('wm-package.ugc_track_matching.segment_length_meters'))
                ->hideFromIndex()
                ->help(__('Each EC track is split into segments of this length, and its match is the share of segments touched by the UGC track (e.g. 30 segments out of 40 = 75%). A lower value gives a more precise match but makes the computation slower.')),
            Number::make(__('Maximum distance from the UGC track (m)'), 'properties->'.UgcTrackMatchingService::MAX_DISTANCE_KEY)
                ->min(UgcTrackMatchingService::MAX_DISTANCE_MIN)
                ->max(UgcTrackMatchingService::MAX_DISTANCE_MAX)
                ->step(1)
                ->nullable()
                ->rules('nullable', 'integer', 'between:'.UgcTrackMatchingService::MAX_DISTANCE_MIN.','.UgcTrackMatchingService::MAX_DISTANCE_MAX)
                ->placeholder((string) config('wm-package.ugc_track_matching.max_distance_meters'))
                ->hideFromIndex()
                ->help(__('An EC track segment counts as covered if the UGC track passes within this distance. A higher value tolerates inaccurate GPS and small deviations, but may also count nearby or parallel EC tracks that were not actually covered.')),
        ];
    }

    protected function overlays_tab(): array
    {
        return [
            Flexible::make('config_overlays')
                ->resolver(ConfigOverlaysResolver::class)
                ->menu('flexible-search-menu')
                ->button('Aggiungi elemento')
                ->help('Configurazione degli overlay della mappa')
                ->addLayout('Titolo', 'title', $this->overlays_title_layout())
                ->addLayout('Feature Collection', 'feature_collection', $this->feature_collection_layout())
                ->confirmRemove('Sei sicuro di voler eliminare questo elemento?', 'Elimina', 'Annulla'),
        ];
    }

    protected function map_layers_rank_tab(): array
    {
        return [
            OrderList::make(__('Layer Rank'))
                ->model(Layer::class)
                ->scope('app_id', fn ($resource) => (int) $resource->id)
                ->orderColumn('rank')
                ->labelColumn('name')
                ->color(fn (Layer $layer) => $layer->getStrokeColorHex())
                ->gate('update', fn ($resource) => $resource)
                ->onlyOnDetail(),
        ];
    }

    protected function map_tab(): array
    {
        return array_merge(
            $this->map_settings_tab(),
            [
                Heading::make(
                    <<<'HTML'
                    <hr style="margin: 2rem 0 1rem; border: none; border-top: 2px solid #e5e7eb;">
                    <h2 style="font-size: 1.25rem; font-weight: 700; margin: 0;">LAYERS RANK</h2>
                    <p style="margin-top: 0.25rem;">
                        Ordina i layer della mappa per <strong>priorità di visualizzazione</strong> nel frontend.
                        I layer in cima alla lista sono disegnati <strong>sopra</strong> gli altri e quindi più visibili;
                        quelli in fondo vengono coperti dai layer con priorità maggiore.
                    </p>
                    <p style="margin-top: 0.25rem;">
                        Trascina gli elementi per cambiare l'ordine: la modifica viene salvata automaticamente.
                    </p>
                    HTML
                )->asHtml()->onlyOnDetail(),
            ],
            $this->map_layers_rank_tab(),
        );
    }

    protected function overlays_title_layout(): array
    {
        return [FlexibleTranslatable::simple('Label', [Text::make('Label', 'label')])];
    }

    protected function feature_collection_layout(): array
    {
        return [
            Select::make('Feature Collection', 'feature_collection')
                ->options(function () {
                    return FeatureCollectionModel::where('app_id', $this->model()->id)
                        ->get()
                        ->pluck('name', 'id')
                        ->all();
                })
                ->rules('required')
                ->displayUsingLabels(),
        ];
    }

    protected function analytics_tab(): array
    {
        return [
            // APP ANALYTICS
            Heading::make(
                <<<'HTML'
                <h2><strong>APP ANALYTICS</strong></h2>
                <p>Configure PostHog analytics settings for the mobile app.</p>
                HTML
            )->asHtml()->hideFromIndex(),
            Boolean::make(__('Enable Analytics'), 'properties->analytics_app_enabled')
                ->default(false)
                ->hideFromIndex()
                ->help(__('If enabled, the mobile app will use Posthog for analytics')),
            Boolean::make(__('Enable Session Recording'), 'properties->analytics_app_recording_enabled')
                ->default(false)
                ->hideFromIndex()
                ->help(__('If enabled, Posthog will video record user sessions in the mobile app')),
            Number::make(__('Recording Probability'), 'properties->analytics_app_recording_probability')
                ->step(0.1)
                ->min(0)
                ->max(1)
                ->default(0)
                ->hideFromIndex()
                ->help(__('Probability of triggering session recording in the mobile app (0 = never, 1 = always)')),

            // WEBAPP ANALYTICS
            Heading::make(
                <<<'HTML'
                <hr style="margin: 2rem 0; border: none; border-top: 2px solid #e5e7eb;">
                <h2><strong>WEBAPP ANALYTICS</strong></h2>
                <p>Configure PostHog analytics settings for the webapp.</p>
                HTML
            )->asHtml()->hideFromIndex(),
            Boolean::make(__('Enable Analytics'), 'properties->analytics_webapp_enabled')
                ->default(false)
                ->hideFromIndex()
                ->help(__('If enabled, the webapp will use Posthog for analytics')),
            Boolean::make(__('Enable Session Recording'), 'properties->analytics_webapp_recording_enabled')
                ->default(false)
                ->hideFromIndex()
                ->help(__('If enabled, Posthog will video record user sessions in the webapp')),
            Number::make(__('Recording Probability'), 'properties->analytics_webapp_recording_probability')
                ->step(0.1)
                ->min(0)
                ->max(1)
                ->default(0)
                ->hideFromIndex()
                ->help(__('Probability of triggering session recording in the webapp (0 = never, 1 = always)')),
        ];
    }

    /**
     * L'opzione di stampa delle schede PDF di tracce e POI. La colonna è la stessa di Geohub (arriva
     * con l'import): vedi PrintService::enabledFor(). La vede e la modifica solo il superAdmin
     * (`wm-package.super_admin_emails`): un campo non visibile non viene neanche salvato da Nova
     * (oc:8982).
     */
    protected function printPdfField(): Boolean
    {
        return Boolean::make(__('Print PDF'), 'properties->ec_pdf_enabled')
            ->default(false)
            ->hideFromIndex()
            ->canSee(fn (NovaRequest $request) => RolesAndPermissionsService::allows($request))
            ->help(__('Enables the PDF sheets of tracks and POIs: the print button in the app and on the website, and their generation.'));
    }

    protected function app_tab(): array
    {
        return [
            Boolean::make(__('Show Download Tracks'), 'download_track_enable')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Shows download track in GPX, KML, GEOJSON')),
            $this->printPdfField(),
            Boolean::make(__('Show Travel Mode'), 'properties->show_travel_mode')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Enable the Travel Mode feature on the app')),
            Boolean::make(__('Ugc Track Share Enabled'), 'properties->ugc_track_share_enabled')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Shows the "Share" button on recorded UGC tracks (Instagram/Facebook Stories). Upload a Story frame image in the Release tab for branded compositing; falls back to an unbranded image otherwise.')),
            Boolean::make(__('Show favorites'), 'properties->show_favorites')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Activate to show the favorite heart on layers and the "My favorites" section')),

            // --- OPTIONS importate da Geohub (oc:8488), nessuna colonna dedicata prima ---
            // start_url/show_edit_link/skip_route_index_download rimossi (post-review): né
            // wm-core/webmapp-app né Geohub stesso le espongono come editabili — vedi
            // ImportedAppProperties::MAP per il dettaglio, il dato resta comunque importato.
            $this->importedPropertyField('show_embedded_html'),
            $this->importedPropertyField('show_get_directions'),
            $this->importedPropertyField('show_media_name'),

            // Tabella dettagli traccia: le 5 chiavi senza equivalente su Geohub e senza
            // consumer confermato né in wm-core/webmapp-app né nell'admin di Geohub stesso
            // (related_poi, cai_scale, mtb_scale, ref, surface — TABLES.details, solo app
            // elbrus, non verificabile: nessun frontend elbrus disponibile qui) restano
            // editabili. Le altre 5 (gpx/kml/geojson/shapefile download, scale — con doppia
            // lettura anche in OPTIONS) sono state rimosse (post-review): confermato nessun
            // uso né in OPTIONS lato wm-core/webmapp-app né nell'admin Geohub.
            ...array_map(fn (string $key) => $this->importedPropertyField($key), self::TABLE_DETAILS_KEYS_WITHOUT_GEOHUB_UI),

            // Le altre 9 chiavi table_details_show_*, con un equivalente su Geohub che però
            // scrive su un'altra colonna (vedi technicalDetailsFields() sotto). Suffisso label
            // esplicito (review: le due liste avevano label quasi identiche nello stesso tab,
            // senza nessun indizio visivo per distinguerle).
            ...array_map(
                fn (string $suffix) => $this->importedPropertyField('table_details_show_'.$suffix, __('(Elbrus table)')),
                self::TABLE_DETAILS_TECHNICAL_DETAILS_TWIN_SUFFIXES
            ),

            // track_technical_details->*: stesse chiavi/label di Geohub, colonna diversa dal
            // gruppo sopra (oc:8488, mai esposta in Nova prima).
            ...$this->technicalDetailsFields(),

            // Subito dopo le opzioni generali e prima dei tab FEwebapp/FE: mobile: vale per
            // entrambe (richiesta del dev, oc:8588).
            // Outl1ne (non il MultiSelect nativo di Nova, che rende un <select multiple> del
            // browser: impossibile selezionare una sola voce, oc:8588 post-test). Senza
            // ->saveAsJSON() il campo, non trovando un cast per la chiave letterale
            // "properties->taxonomy_where_display" in $model->getCasts(), salverebbe
            // json_encode($value) come STRINGA dentro properties invece dell'array nativo
            // (verificato nel vendor, Outl1ne\MultiselectField\Multiselect::fillAttributeFromRequest
            // + shouldSaveAsJson()).
            Multiselect::make(__('Displayed locations'), 'properties->taxonomy_where_display')
                ->options(fn () => $this->resource->id
                    ? TaxonomyWhereDisplayService::make()->availableCategories(
                        $this->resource->id,
                        // normalizeOptionValue() invece di un cast (array) diretto: un valore
                        // salvato come stringa JSON (dato storico, o un futuro campo che
                        // dimentica ->saveAsJSON()) con (array) produrrebbe una voce finta con
                        // l'intera stringa (oc:8588, review).
                        TaxonomyWhereDisplayService::make()->normalizeOptionValue($this->resource->properties['taxonomy_where_display'] ?? [])
                    )
                    : [])
                ->saveAsJSON()
                ->hideFromIndex()
                ->help(__('Location categories shown in the app and on the WordPress sites (track and POI detail, cards, search filters). Leave empty to show them all. The app detail only shows Region, Province and Municipality; cards show the last selected level. After saving, published files and the search index are regenerated in the background.')),

            Tab::make('FEwebapp', $this->webapp_tab()),
            Tab::make('FE: mobile', $this->mobile_tab()),
            Tab::make('FE: widget', $this->widget_tab()),

        ];
    }

    /**
     * Elenco duplicato di proposito in AppConfigService::THEME_KEY_MAP (chiave sorgente
     * properties->theme->* -> chiave camelCase in config.json) — mantenere sincronizzati:
     * un nuovo campo qui senza il corrispondente in THEME_KEY_MAP non produce mai errore,
     * semplicemente non raggiunge mai il frontend.
     */
    protected function theme_tab(): array
    {
        return [
            Text::make(__('Font Family Header'), 'properties->theme->font_family_header')
                ->hideFromIndex()
                ->help(__('Font family used for headings in the app theme')),
            Text::make(__('Font Family Content'), 'properties->theme->font_family_content')
                ->hideFromIndex()
                ->help(__('Font family used for body content in the app theme')),
            $this->themeColorField(__('Primary color'), 'primary_color', __('Primary color for the app theme (e.g. buttons, links)')),
            $this->themeColorField(__('Secondary color'), 'secondary_color', __('Secondary color for the app theme')),
            $this->themeColorField(__('Tertiary color'), 'tertiary_color', __('Tertiary color for the app theme')),
            $this->themeColorField(__('Default feature color'), 'default_feature_color', __('Default color used for map features when no specific style is set')),
        ];
    }

    private function themeColorField(string $label, string $attribute, string $help): Color
    {
        return Color::make($label, "properties->theme->{$attribute}")
            ->rules('nullable', 'regex:'.THEME_HEX_COLOR_PATTERN)
            ->hideFromIndex()
            ->help($help);
    }

    /**
     * Campo Nova per UNA chiave di ImportedAppProperties (oc:8488).
     *
     * Estratto da un unico generatore per-chiave (invece che una tab piatta con tutte le 30
     * chiavi): ogni tab di destinazione richiama questo helper solo per le chiavi che le
     * appartengono concettualmente — niente "Imported config" come discarica. Vedi
     * app_tab()/mobile_tab()/map_settings_tab() per la distribuzione. I 4 campi theme di
     * oc:8367 restano scritti a mano in theme_tab(): NON uniformare, la divergenza è
     * deliberata.
     *
     * Chiavi di traduzione `app.prop.{$key}`/`app.prop.{$key}.help`, non una frase inglese
     * come nel resto del file: 31 campi generati da un loop su ImportedAppProperties hanno
     * bisogno di una chiave stabile derivabile dal nome della property, non di una frase che
     * cambierebbe ogni volta che si tocca il label. Convenzione locale a questo helper, non da
     * riusare per campi Nova "normali" scritti a mano altrove nel file.
     */
    private function importedPropertyField(string $key, ?string $labelSuffix = null)
    {
        $label = __("app.prop.{$key}").($labelSuffix !== null ? ' '.$labelSuffix : '');
        $help = __("app.prop.{$key}.help");
        $attribute = "properties->{$key}";

        return match (ImportedAppProperties::type($key)) {
            'bool' => Boolean::make($label, $attribute)->hideFromIndex()->help($help),
            'int' => Number::make($label, $attribute)->nullable()->hideFromIndex()->help($help),
            default => Text::make($label, $attribute)->nullable()->hideFromIndex()->help($help),
        };
    }

    /**
     * Le 9 chiavi properties->table_details_show_* (oc:8488) che alimentano TABLES.details
     * (solo app `elbrus`, vedi AppConfigService::config_section_tables()) E hanno un
     * equivalente già editabile su Geohub — lì però la UI scrive su track_technical_details->*
     * (OPTIONS, generico), non sulla colonna che l'import di Maphub legge davvero. Le due
     * cose restano volutamente separate: stesso nome concettuale, output di config diversi.
     *
     * Suffissi condivisi con `technicalDetailsFields()` sotto (stesso set di 9 concetti, due
     * colonne/sezioni di config diverse) — dichiarati una sola volta qui per evitare che le
     * due liste divergano in un futuro edit.
     *
     * @return array<int, string>
     */
    private const TABLE_DETAILS_TECHNICAL_DETAILS_TWIN_SUFFIXES = [
        'duration_forward',
        'duration_backward',
        'distance',
        'ascent',
        'descent',
        'ele_max',
        'ele_min',
        'ele_from',
        'ele_to',
    ];

    /**
     * Le chiavi properties->table_details_show_* senza equivalente su Geohub in nessuna forma
     * (oc:8488) E senza un secondo punto di lettura in OPTIONS: restano editabili perché
     * alimentano solo TABLES.details (app elbrus), non verificabile — nessun frontend elbrus
     * disponibile qui. gpx_download/kml_download/geojson_download/shapefile_download/scale
     * sono state rimosse da questo elenco (post-review): avevano anche un secondo punto di
     * lettura in OPTIONS, confermato senza consumer né in wm-core/webmapp-app né nell'admin
     * di Geohub stesso — restano comunque importate in properties (ImportedAppProperties),
     * solo senza campo Nova.
     *
     * @return array<int, string>
     */
    private const TABLE_DETAILS_KEYS_WITHOUT_GEOHUB_UI = [
        'table_details_show_related_poi',
        'table_details_show_cai_scale',
        'table_details_show_mtb_scale',
        'table_details_show_ref',
        'table_details_show_surface',
    ];

    /**
     * track_technical_details->show_* (colonna jsonb preesistente, letta da
     * AppConfigService::config_section_options() ma MAI esposta in Nova prima di oc:8488):
     * stesso set di 9 concetti di TABLE_DETAILS_TECHNICAL_DETAILS_TWIN_SUFFIXES, stessa label
     * di Geohub (app/Nova/App.php::options_tab()), ma qui alimentano OPTIONS.show* generico
     * invece di TABLES.details (solo elbrus). Campi nuovi, non generati da ImportedAppProperties
     * (colonna diversa, fuori mappa).
     *
     * @return array<int, Field>
     */
    private function technicalDetailsFields(): array
    {
        // Chiave = suffisso condiviso con TABLE_DETAILS_TECHNICAL_DETAILS_TWIN_SUFFIXES (unica
        // fonte per il SET di 9 concetti); label/help restano qui perché diversi dal lato
        // TABLES.details. Suffisso "(General options)" per distinguerle nello stesso tab
        // (review: label quasi identiche, nessun indizio visivo prima di questo fix).
        $labels = [
            'duration_forward' => [__('Show Duration Forward'), __('Enable to display the duration forward.')],
            'duration_backward' => [__('Show Duration Backward'), __('Enable to display the duration backward.')],
            'distance' => [__('Show Distance'), __('Enable to display the distance.')],
            'ascent' => [__('Show Ascent'), __('Enable to display the ascent.')],
            'descent' => [__('Show Descent'), __('Enable to display the descent.')],
            'ele_max' => [__('Show Ele Max'), __('Enable to display the maximum elevation.')],
            'ele_min' => [__('Show Ele Min'), __('Enable to display the minimum elevation.')],
            'ele_from' => [__('Show Ele From'), __('Enable to display the starting elevation.')],
            'ele_to' => [__('Show Ele To'), __('Enable to display the ending elevation.')],
        ];

        $out = [];
        foreach (self::TABLE_DETAILS_TECHNICAL_DETAILS_TWIN_SUFFIXES as $suffix) {
            [$label, $help] = $labels[$suffix];

            $out[] = Boolean::make($label.' '.__('(General options)'), "track_technical_details->show_{$suffix}")
                ->default(true)
                ->hideFromIndex()
                ->help($help);
        }

        return $out;
    }

    protected function pois_tab(): array
    {
        return [
            Boolean::make(__('App POIs API Layer'), 'app_pois_api_layer')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Enable POIs API layer for the app')),

            Number::make(__('POI Min Radius'), 'poi_min_radius')
                ->step(0.1)
                ->default(0.5)
                ->hideFromIndex()
                ->help(__('Minimum radius for POI clustering')),

            Number::make(__('POI Max Radius'), 'poi_max_radius')
                ->step(0.1)
                ->default(1.2)
                ->hideFromIndex()
                ->help(__('Maximum radius for POI clustering')),

            Number::make(__('POI Icon Zoom'), 'poi_icon_zoom')
                ->step(0.1)
                ->default(16)
                ->hideFromIndex()
                ->help(__('Zoom level for POI icons')),

            Number::make(__('POI Icon Radius'), 'poi_icon_radius')
                ->step(0.1)
                ->default(1)
                ->hideFromIndex()
                ->help(__('Radius for POI icons')),

            Number::make(__('POI Min Zoom'), 'poi_min_zoom')
                ->step(0.1)
                ->default(5)
                ->hideFromIndex()
                ->help(__('Minimum zoom level to show POIs')),

            Number::make(__('POI Label Min Zoom'), 'poi_label_min_zoom')
                ->step(0.1)
                ->default(10.5)
                ->hideFromIndex()
                ->help(__('Minimum zoom level to show POI labels')),

            Select::make(__('POI Interaction'), 'poi_interaction')
                ->options([
                    'popup' => __('Popup'),
                    'modal' => __('Modal'),
                    'none' => __('None'),
                ])
                ->default('popup')
                ->hideFromIndex()
                ->help(__('Type of interaction when clicking on POIs')),
        ];
    }

    protected function translations_tab(): array
    {
        return [
            TranslationsBuilder::make(__('Translations'), 'translations_builder')
                ->langs(['it', 'en'])
                ->hideFromIndex(),
        ];
    }

    protected function pages_tab(): array
    {
        return [
            NovaTabTranslatable::make([
                Tiptap::make('Page Project', 'page_project')
                    ->buttons($this->tiptapButtons())
                    ->headingLevels([2, 3, 4]),
                Tiptap::make('Page Disclaimer', 'page_disclaimer')
                    ->buttons($this->tiptapButtons())
                    ->headingLevels([2, 3, 4]),
                Tiptap::make('Page Credits', 'page_credits')
                    ->buttons($this->tiptapButtons())
                    ->headingLevels([2, 3, 4]),
                Tiptap::make('Page Privacy', 'page_privacy')
                    ->buttons($this->tiptapButtons())
                    ->headingLevels([2, 3, 4]),
            ]),
        ];
    }

    protected function languages_tab(): array
    {
        $availableLanguages = is_null($this->model()->available_languages) ? [] : json_decode($this->model()->available_languages, true);
        $languages = Config::get('wm-app-languages.languages', []);

        return [
            Select::make(__('Default Language'), 'default_language')
                ->hideFromIndex()
                ->options($languages)
                ->displayUsingLabels()
                ->default('it')
                ->rules('required')
                ->help(__('This is the default language displayed by the app.')),
            Multiselect::make(__('Available Languages'), 'available_languages')
                ->hideFromIndex()
                ->options($languages, $availableLanguages)
                ->help(__('Select languages for app translations')),
        ];
    }

    protected function searchable_tab(): array
    {
        $track_selected = is_null($this->model()->track_searchables) ? [] : json_decode($this->model()->track_searchables, true);
        $poi_selected = is_null($this->model()->poi_searchables) ? [] : json_decode($this->model()->poi_searchables, true);

        return [
            Multiselect::make(__('Track Search In'), 'track_searchables')
                ->options([
                    'name' => 'Name',
                    'description' => 'Description',
                    'excerpt' => 'Excerpt',
                    'ref' => 'REF',
                    'osmid' => 'OSMID',
                    'taxonomyThemes' => 'Themes',
                    'taxonomyWheres' => 'Wheres',
                    'taxonomyActivities' => 'Activity',
                ])
                ->help(__('Select one or more criteria from "name", "description", "excerpt", "ref", "osmid", "taxonomy themes", "taxonomy activity"')),
            Multiselect::make(__('POI Search In'), 'poi_searchables')
                ->options([
                    'name' => 'Name',
                    'description' => 'Description',
                    'excerpt' => 'Excerpt',
                    'osmid' => 'OSMID',
                    'taxonomyPoiTypes' => 'POI Types',
                ])
                ->help(__('Select one or more criteria from "name", "description", "excerpt", "osmid", "poi types"')),

        ];
    }

    protected function home_tab(): array
    {
        return [
            // Le immagini dell'app si sostituiscono intere, con le loro misure: niente ritaglio (oc:9184).
            EbessImages::make('Home Images', 'home_images')->croppable(false),
            Boolean::make(__('Show searchbar'), 'show_search')
                ->default(true)
                ->hideFromIndex()
                ->help(__('Activate to show the search bar on the home')),
            NovaTabTranslatable::make([
                Code::make('Welcome', 'welcome'),
                /*   Tiptap::make('Welcome', 'welcome')
                    ->buttons([
                        'heading',
                        '|',
                        'bold',
                        'italic',
                        'underline',
                        '|',
                        'bulletList',
                        'orderedList',
                        '|',
                        'link',
                        'image',
                        '|',
                        'textAlign',
                        '|',
                        'horizontalRule',
                        '|',
                        'editHtml',
                    ])
                    ->headingLevels([2, 3, 4]),*/
            ]),
            $this->configHomeField(),
        ];
    }

    /**
     * Il campo `config_home`. I layout dei caroselli delle tassonomie di `taxonomy_terms` non
     * sono scritti qui: ce n'è uno per ogni tassonomia accesa sull'app, aggiunto a runtime da
     * `taxonomyScrollLayouts()` (oc:9080).
     */
    protected function configHomeField(): Flexible
    {
        $field = Flexible::make('config_home')
            ->resolver(ConfigHomeResolver::class)
            ->menu('flexible-search-menu')
            ->button('Aggiungi contenuto')
            ->help("Configurazione della home page dell'app")
            ->addLayout('Titolo', 'title', $this->title_layout())
            ->addLayout(__('Horizontal Scroll Activities'), 'horizontal_scroll_activities', $this->horizontal_scroll_activities_layout())
            ->addLayout(__('Horizontal Scroll POI Types'), 'horizontal_scroll_poi_types', $this->horizontal_scroll_poi_types_layout())
            ->addLayout(__('Horizontal Scroll Poi/Track'), 'horizontal_scroll_poi_track', $this->horizontal_scroll_poi_track_layout());

        foreach ($this->taxonomyScrollLayouts() as $layout) {
            $field->addLayout($layout['title'], $layout['name'], $layout['fields']);
        }

        return $field
            ->addLayout('Layer', 'layer', $this->layer_layout())
            ->addLayout('Slug', 'slug', $this->slug_layout())
            ->addLayout('External URL', 'external_url', $this->external_url_layout())
            ->confirmRemove('Sei sicuro di voler eliminare questo elemento?', 'Elimina', 'Annulla');
    }

    /**
     * Un layout per ogni tassonomia accesa sull'app: solo le tassonomie, non i loro termini, e
     * solo su un'App già salvata — in creazione non c'è ancora un id da cui ricavarle.
     *
     * @return array<int, array{name: string, title: string, fields: array}>
     */
    protected function taxonomyScrollLayouts(): array
    {
        $appId = $this->resource->id ?? null;

        if ($appId === null || ! DetailTaxonomiesService::hasTaxonomyTermsTables()) {
            return [];
        }

        return TaxonomyTerm::query()
            ->taxonomies()
            ->where(function ($query) use ($appId) {
                // Le tassonomie accese sull'app, più quelle già citate in `config_home`: senza le
                // seconde, spegnere una tassonomia farebbe sparire il suo layout e il box salvato
                // verrebbe cancellato dal primo salvataggio dell'App (oc:9080).
                $query->whereIn('id', TaxonomyTerm::query()->taxonomies()->forApp($appId)->select('id'))
                    ->orWhereIn('identifier', $this->configHomeItemTypes());
            })
            // Una tassonomia non può chiamarsi come i due `item_type` fissi dei caroselli nativi:
            // la chiave del layout collide con quelle di `horizontal_scroll_activities` e
            // `horizontal_scroll_poi_types` (oc:9080).
            ->whereNotIn('identifier', ['activities', 'poi_types'])
            // Una query sola per i termini di tutte le famiglie, con i media: sull'index delle App
            // il campo si costruisce per ogni riga, e una query per famiglia le moltiplicherebbe.
            ->with(['children' => fn ($query) => $query->orderBy('sort_order')->orderBy('id'), 'children.media'])
            ->orderBy('sort_order')
            ->orderBy('identifier')
            ->get()
            ->map(function (TaxonomyTerm $taxonomy) {
                return [
                    // La chiave finisce dentro `config_home`: è l'identifier, lo stesso valore che
                    // esce come `item_type` nel config.json (oc:9080).
                    'name' => 'horizontal_scroll_'.$taxonomy->identifier,
                    'title' => __('Horizontal Scroll').' — '.$this->getTaxonomyLabel($taxonomy->getTranslations('name'), $taxonomy->identifier),
                    'fields' => $this->horizontal_scroll_taxonomy_layout($taxonomy),
                ];
            })
            ->all();
    }

    /**
     * Gli `item_type` dei box `horizontal_scroll` già salvati in `config_home` di questa App.
     *
     * @return array<int, string>
     */
    protected function configHomeItemTypes(): array
    {
        $raw = $this->resource->getRawOriginal('config_home');
        $home = is_string($raw) ? json_decode($raw, true) : $raw;

        if (! is_array($home) || ! is_array($home['HOME'] ?? null)) {
            return [];
        }

        $types = [];

        foreach ($home['HOME'] as $box) {
            if (is_array($box) && is_string($box['item_type'] ?? null) && $box['item_type'] !== '') {
                $types[] = $box['item_type'];
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * Stessa forma dei caroselli di attività e tipi di POI: un titolo e gli elementi, che qui
     * sono i termini della tassonomia.
     */
    public function horizontal_scroll_taxonomy_layout(TaxonomyTerm $taxonomy): array
    {
        $fields = $this->config_home_title_layout();
        $fields[] = $this->horizontalScrollItemsRepeater(
            HorizontalScrollItemRepeatable::make($this->horizontalScrollTaxonomyTermOptions($taxonomy))
        );
        $fields[] = $this->horizontalScrollPreviewField($taxonomy->identifier);

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    public function horizontalScrollTaxonomyTermOptions(TaxonomyTerm $taxonomy): array
    {
        // `children` è già caricata da taxonomyScrollLayouts(): si usa la relazione se c'è, e si
        // interroga il database solo quando il metodo è chiamato da solo (oc:9080).
        $terms = $taxonomy->relationLoaded('children')
            ? $taxonomy->children
            : TaxonomyTerm::query()
                ->where('parent_id', $taxonomy->id)
                ->with('media')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

        return $terms
            ->mapWithKeys(function (TaxonomyTerm $term) {
                return [
                    $term->identifier => $this->taxonomyOptionLabel(
                        $this->getTaxonomyLabel($term->getTranslations('name'), $term->identifier),
                        $term->getFirstMedia('default') !== null
                    ),
                ];
            })
            ->all();
    }

    /**
     * L'etichetta di un elemento nella select del carosello. Una tassonomia senza immagine è
     * segnalata: chi configura vedrebbe altrimenti un campo `Image URL` vuoto senza sapere se
     * l'elemento uscirà con un'immagine o senza (oc:9080).
     */
    protected function taxonomyOptionLabel(string $label, bool $hasImage): string
    {
        return $hasImage ? $label : $label.' — '.__('no image');
    }

    /**
     * L'anteprima del carosello sulla detail view: per ogni elemento la miniatura che finirà nel
     * `config.json`. Gli URL li risolve `HomeTaxonomyImageResolver`, lo stesso servizio che scrive
     * il file, così l'anteprima non può divergere da ciò che l'app riceve (oc:9080).
     *
     * L'`image_url` è scritto a mano e il risultato è reso come HTML: ogni valore passa da `e()`,
     * come per l'`help()` dei campi, reso con `v-html` (oc:8543).
     *
     * @param  array<int, mixed>  $items
     */
    public function horizontalScrollPreviewHtml(string $itemType, array $items): string
    {
        if ($items === []) {
            return '<p style="opacity:.6;">'.e(__('No items yet.')).'</p>';
        }

        // Il Repeater di Nova passa gli elementi come blocchi `{type, fields}`, mentre in
        // `config_home` sono piatti: l'anteprima deve reggere tutte e due le forme, altrimenti
        // legge un `res` che non c'è e mostra ogni elemento come «senza immagine» (oc:9080).
        $items = array_values(array_filter(array_map(
            fn ($item) => is_array($item)
                ? (isset($item['fields']) && is_array($item['fields']) ? $item['fields'] : $item)
                : null,
            $items
        )));

        $resolved = (new HomeTaxonomyImageResolver)->resolve([
            'HOME' => [[
                'box_type' => 'horizontal_scroll',
                'item_type' => $itemType,
                'items' => $items,
            ]],
        ]);

        $resolvedItems = $resolved['HOME'][0]['items'] ?? [];
        $identifiers = array_values(array_filter(array_map(
            fn ($item) => is_array($item) && is_string($item['res'] ?? null) ? $item['res'] : null,
            $resolvedItems
        )));

        $taxonomies = $this->previewTaxonomiesByIdentifier($itemType, $identifiers);
        $icons = (new IconSvgService)->getSvgMapByName(
            collect($taxonomies)->map(fn ($taxonomy) => $taxonomy->icon ?? null)->filter()->unique()->values()->all()
        );

        $cards = [];

        foreach ($resolvedItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $res = is_string($item['res'] ?? null) ? $item['res'] : '';
            if ($res === '') {
                continue;
            }

            $taxonomy = $taxonomies[$res] ?? null;
            $label = $taxonomy !== null
                ? $this->getTaxonomyLabel($taxonomy->getTranslations('name'), $res)
                : $res;
            $url = is_string($item['image_url'] ?? null) ? trim($item['image_url']) : '';

            $figure = $url === ''
                ? '<div style="height:110px;display:flex;align-items:center;justify-content:center;'
                    .'border-bottom:1px solid rgba(127,127,127,.25);font-size:12px;opacity:.55;">'
                    .e(__('no image')).'</div>'
                : '<img src="'.e($url).'" alt="'.e($label).'" style="display:block;width:100%;height:110px;'
                    .'object-fit:cover;border-bottom:1px solid rgba(127,127,127,.25);">';

            // Lo SVG viene dal file di icone del progetto, non da un valore scritto a mano: la
            // chiave è il nome scelto nell'IconSelect, e un nome sconosciuto non produce nulla.
            $iconName = $taxonomy->icon ?? null;
            $icon = is_string($iconName) && isset($icons[$iconName])
                ? '<span style="display:inline-flex;width:16px;height:16px;flex:0 0 16px;opacity:.75;">'
                    .$icons[$iconName].'</span>'
                : '';

            $cards[] = '<figure style="margin:0;width:190px;border:1px solid rgba(127,127,127,.25);'
                .'border-radius:8px;overflow:hidden;background:rgba(127,127,127,.06);">'
                .$figure
                .'<figcaption style="display:flex;align-items:center;gap:6px;padding:8px 10px;font-size:13px;'
                .'line-height:1.3;">'.$icon.'<span>'.e($label).'</span></figcaption>'
                .'</figure>';
        }

        if ($cards === []) {
            return '<p style="opacity:.6;">'.e(__('No items yet.')).'</p>';
        }

        return '<div style="display:flex;flex-wrap:wrap;gap:12px;">'.implode('', $cards).'</div>';
    }

    /**
     * Le tassonomie citate negli elementi, per identifier: servono il nome tradotto e l'icona.
     *
     * @param  array<int, string>  $identifiers
     * @return array<string, TaxonomyActivityModel|TaxonomyTerm>
     */
    protected function previewTaxonomiesByIdentifier(string $itemType, array $identifiers): array
    {
        if ($identifiers === []) {
            return [];
        }

        if ($itemType === 'activities') {
            return TaxonomyActivityModel::query()
                ->whereIn('identifier', $identifiers)
                ->get()
                ->keyBy('identifier')
                ->all();
        }

        return TaxonomyTerm::query()
            ->whereIn('identifier', $identifiers)
            ->get()
            ->keyBy('identifier')
            ->all();
    }

    /**
     * Il campo di sola lettura che mostra l'anteprima sotto gli elementi del carosello.
     */
    protected function horizontalScrollPreviewField(string $itemType): Text
    {
        // L'attributo è `items_preview`, non `items`: due campi con lo stesso attributo nello
        // stesso layout si sovrascrivono a vicenda nel fill, e il Repeater perderebbe i suoi
        // elementi. Il valore vero si legge dal gruppo in `resolveUsing()` (oc:9080).
        // `resolveUsing()` ri-binda la closure al campo: `$this` lì dentro è il Text, non la
        // Resource, quindi il riferimento va catturato prima (oc:9080).
        $appResource = $this;

        return Text::make(__('Preview'), 'items_preview')
            ->onlyOnDetail()
            ->asHtml()
            ->resolveUsing(function ($value, $resource) use ($itemType, $appResource) {
                // Il gruppo Flexible arriva in tre forme a seconda del punto: oggetto Layout nel
                // form, array piatto, o array con gli attributi annidati sotto `attributes`
                // (è la forma serializzata della detail view). Si cerca in tutte e tre (oc:9080).
                $items = null;

                if (is_array($resource)) {
                    $items = $resource['items']
                        ?? (is_array($resource['attributes'] ?? null) ? ($resource['attributes']['items'] ?? null) : null);
                } elseif (is_object($resource) && method_exists($resource, 'getAttribute')) {
                    $items = $resource->getAttribute('items');
                }

                return $appResource->horizontalScrollPreviewHtml($itemType, is_array($items) ? $items : []);
            });
    }

    private function appModel(): ModelsApp
    {
        /** @var ModelsApp */
        return $this->resource;
    }

    protected function app_release_data_tab(): array
    {
        return [
            StoreVersionField::make(),

            Text::make(__('Name'), 'name')
                ->sortable()
                ->required()
                ->help(__('App name on the stores (App Store and Playstore).')),
            Text::make(__('Sku'), 'sku')
                ->required()
                ->rules('required')
                ->creationRules('unique:apps,sku')
                ->updateRules('unique:apps,sku,{{resourceId}}')
                ->help(__('App name on the stores (App Store and Playstore).')),
            Text::make(__('Play Store link (android)'), 'android_store_link')
                ->hideFromIndex()
                ->help(__('Link to the app on the Play Store')),
            Text::make(__('App Store link (iOS)'), 'ios_store_link')
                ->hideFromIndex()
                ->help(__('Link to the app on the App Store')),
            Text::make(__('App download QR code'), 'app_open_qr_code', fn () => $this->appModel()->renderAppOpenQrCodeHtml())
                ->asHtml()
                ->onlyOnDetail()
                ->canSee(fn () => $this->appModel()->hasStoreLinks())
                ->help(__('Single link and QR code to download the app: App Store on iOS, the app or Google Play on Android, the web app elsewhere.')),
            // Le immagini dell'app si sostituiscono intere, con le loro misure: niente ritaglio (oc:9184).
            EbessImages::make(__('Icon'), 'icon')->croppable(false)
                ->singleMediaRules(['image', 'mimes:png', 'dimensions:min_width=1024,min_height=1024,ratio=1/1'])
                ->help(__('Required size is :widthx:heightpx', ['width' => 1024, 'height' => 1024]))
                ->hideFromIndex(),
            EbessImages::make(__('Splash image'), 'splash')->croppable(false)
                ->singleMediaRules(['image', 'mimes:png', 'dimensions:min_width=2732,min_height=2732,ratio=1/1'])
                ->help(__('Required size is :widthx:heightpx', ['width' => 2732, 'height' => 2732]))
                ->hideFromIndex(),
            EbessImages::make(__('Icon small'), 'icon_small')->croppable(false)
                ->help(__('Required size is :widthx:heightpx', ['width' => 512, 'height' => 512]))
                ->hideFromIndex(),
            EbessImages::make(__('My paths image'), 'my_paths')->croppable(false)
                ->help(__('Box image (ratio 2.2:1, object-fit cover). Minimum :minwx:minhpx, recommended :recwx:rechpx or larger for retina screens.', ['minw' => 800, 'minh' => 360, 'recw' => 2214, 'rech' => 1013]))
                ->hideFromIndex(),
            EbessImages::make(__('My downloads image'), 'my_downloads')->croppable(false)
                ->help(__('Box image (ratio 2.2:1, object-fit cover). Minimum :minwx:minhpx, recommended :recwx:rechpx or larger for retina screens.', ['minw' => 800, 'minh' => 360, 'recw' => 2214, 'rech' => 1013]))
                ->hideFromIndex(),
            EbessImages::make(__('Share frame image'), 'share_frame')->croppable(false)
                ->singleMediaRules(['image', 'mimes:png,jpg,jpeg', 'dimensions:min_width=1080,min_height=1920,ratio=9/16'])
                ->help(__('Branded background frame used to compose the track-share image (9:16), shared via any channel (not Instagram Stories specifically). Required size is :widthx:heightpx or larger with the same 9:16 ratio.', ['width' => 1080, 'height' => 1920]))
                ->hideFromIndex(),
            Boolean::make(__('Force to Release Update'), 'properties->force_to_release_update')
                ->default(false)
                ->hideFromIndex()
                ->help(__('If enabled, the app will check for updates and show a popup when a new version is available.')),
            Heading::make(
                <<<'HTML'
                <h2><strong>DEEP LINK WELL-KNOWN FILES</strong></h2>
                HTML
            )->asHtml()->hideFromIndex(),
            Text::make(__('Android Certificate SHA-256'), 'properties->android_cert_sha256')
                ->canSee(fn (NovaRequest $request) => optional($request->user())->hasRole('Administrator'))
                ->rules('nullable', 'regex:/^([0-9A-Fa-f]{2}:){31}[0-9A-Fa-f]{2}(\s*,\s*([0-9A-Fa-f]{2}:){31}[0-9A-Fa-f]{2})*$/')
                ->hideFromIndex()
                ->help(__('SHA-256 signing certificate fingerprint(s) (format XX:XX:...), used to build the Android assetlinks.json entry for the QR code deep link feature. Separate multiple fingerprints with a comma (e.g. upload key + Play Store signing key).')),
            Text::make(__('Apple Team ID'), 'properties->apple_team_id')
                ->canSee(fn (NovaRequest $request) => optional($request->user())->hasRole('Administrator'))
                ->rules('nullable', 'regex:/^[A-Z0-9]{10}$/')
                ->hideFromIndex()
                ->help(__("Apple Developer Team ID used to build the appID in apple-app-site-association for the QR code deep link feature. Leave empty to use Webmapp's default team.")),
            Text::make(__('Website URL'), 'website_url')
                ->nullable()
                ->hideFromIndex()
                ->help(__('Custom domain used to build QR code deep link URLs (Track/Poi). Leave empty to use the default {app_id}.{APP_NAME}.webmapp.it domain.')),
        ];
    }

    protected function acquisition_form_tab(): array
    {
        return [
            Code::Make(__('POI acquisition forms'), 'poi_acquisition_form')
                ->language('json')
                ->rules('json')
                ->default($this->getDefaultPoiForm())
                ->help(__('This JSON structures the acquisition form for UGC POIs. Knowledge of JSON format required.').view('wm-package::poi-forms')->render()),
            Code::Make(__('TRACK acquisition forms'), 'track_acquisition_form')
                ->language('json')
                ->rules('json')
                ->default($this->getDefaultTrackForm())
                ->help(__('This JSON structures the acquisition form for UGC Tracks. Knowledge of JSON format required.').view('wm-package::track-forms')->render()),
        ];
    }

    protected function filters_tab(): array
    {
        return [
            Heading::make(
                <<<'HTML'
                <h2><strong>FILTERS ACTIVATION</strong></h2>
                HTML
            )->asHtml()->hideFromIndex(),
            Boolean::make(__('Activity Filter'), 'filter_activity')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Activates the activity filter for tracks')),
            Boolean::make(__('Layer Filter'), 'filter_layer')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Activates the layer-based filter for tracks and data')),
            Boolean::make(__('POI Type Filter'), 'filter_poi_type')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Activates the POI type filter for points of interest')),
            Boolean::make(__('Track Duration Filter'), 'filter_track_duration')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Enables filtering of tracks by duration')),
            Boolean::make(__('Track Distance Filter'), 'filter_track_distance')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Enables filtering of tracks by distance')),
            Boolean::make(__('Track Difficulty Filter'), 'filter_track_difficulty')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Enables filtering of tracks by difficulty level')),
            Heading::make(
                <<<'HTML'
                <h2><strong>FILTERS LABELS</strong></h2>
                <br/>
                <ul>
                    <li><p><strong>Activity Filter Label</strong>: Text to be displayed for the Activity filter.</p></li>
                    <li><p><strong>Layer Filter Label</strong>: Text to be displayed for the Layer filter.</p></li>
                    <li><p><strong>Poi Type Filter Label</strong>: Text to be displayed for the Poi Type filter.</p></li>
                    <li><p><strong>Duration Filter Label</strong>: Text to be displayed for the tracks duration filter.</p></li>
                    <li><p><strong>Distance Filter Label</strong>: Text to be displayed for the tracks distance filter.</p></li>
                </ul>
                HTML
            )->asHtml()->hideFromIndex(),
            NovaTabTranslatable::make([
                Text::make(__('Activity Filter Label'), 'filter_activity_label'),
                Text::make(__('Layer Filter Label'), 'filter_layer_label'),
                Text::make(__('Poi Type Filter Label'), 'filter_poi_type_label'),
                Text::make(__('Duration Filter Label'), 'filter_track_duration_label'),
                Text::make(__('Distance Filter Label'), 'filter_track_distance_label'),
            ])->hideFromIndex(),

            Text::make(__('Activity Exclude Filter'), 'filter_activity_exclude')
                ->hideFromIndex()
                ->help(__('Insert the activities you want to exclude from the filter, separated by commas')),
            Multiselect::make(__('Filterable layers'), 'filter_layers_ids')
                ->onlyOnForms()
                ->options(function () {
                    $app = $this->model();

                    return $app->layers()
                        ->orderBy('id')
                        ->get()
                        ->mapWithKeys(function ($layer) {
                            $title = $layer->getStringName() ?: ('Layer #'.$layer->id);

                            return [$layer->id => $title];
                        })
                        ->toArray();
                })
                ->resolveUsing(function () {
                    return $this->model()
                        ->filterLayers()
                        ->pluck('layers.id')
                        ->all();
                })
                ->fillUsing(function ($request, $model, $attribute, $requestAttribute) {
                    $ids = $request->input($requestAttribute, []);
                    $model->filterLayers()->sync($ids ?? []);
                })
                ->help(__('Select which layers will be available as filters')),
            Text::make(__('Poi Type Exclude Filter'), 'filter_poi_type_exclude')
                ->hideFromIndex()
                ->help(__('Insert the poi types you want to exclude from the filter, separated by commas')),
            Number::make(__('Track Min Duration Filter'), 'filter_track_duration_min')
                ->hideFromIndex()
                ->help(__('Set the minimum duration of the duration filter')),
            Number::make(__('Track Max Duration Filter'), 'filter_track_duration_max')
                ->hideFromIndex()
                ->help(__('Set the maximum duration of the duration filter')),
            Number::make(__('Track Duration Steps Filter'), 'filter_track_duration_steps')
                ->hideFromIndex()
                ->help(__('Set the steps of the duration filter')),
            Number::make(__('Track Min Distance Filter'), 'filter_track_distance_min')
                ->hideFromIndex()
                ->help(__('Set the minimum distance of the distance filter')),
            Number::make(__('Track Max Distance Filter'), 'filter_track_distance_max')
                ->hideFromIndex()
                ->help(__('Set the maximum distance of the distance filter')),
            Number::make(__('Track Distance Step Filter'), 'filter_track_distance_steps')
                ->hideFromIndex()
                ->help(__('Set the steps of the distance filter')),
        ];
    }

    protected function wordpress_tab(): array
    {
        $title = __('WordPress Configuration');
        $description = __('Configuration for WordPress (wm-package) integration. These values are included in the app config.json.');
        $heading = <<<HTML
            <h2><strong>{$title}</strong></h2>
            <p>{$description}</p>
            HTML;

        return [
            Heading::make($heading)
                ->asHtml()
                ->hideFromIndex(),
            Boolean::make(__('Download Track Enable'), 'properties->wp_download_track_enable')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Enables track download on the WordPress site')),
            Boolean::make(__('Generate Edges'), 'properties->wp_generate_edges')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Generates edges for tracks')),
            Boolean::make(__('Show Distance'), 'properties->wp_show_distance')
                ->default(true)
                ->hideFromIndex()
                ->help(__('Shows the distance')),
            Boolean::make(__('Show Duration Backward'), 'properties->wp_show_duration_backward')
                ->default(true)
                ->hideFromIndex()
                ->help(__('Shows duration in backward direction')),
            Boolean::make(__('Show Duration Forward'), 'properties->wp_show_duration_forward')
                ->default(true)
                ->hideFromIndex()
                ->help(__('Shows duration in forward direction')),
            Boolean::make(__('Show Ascent'), 'properties->wp_show_ascent')
                ->default(true)
                ->hideFromIndex()
                ->help(__('Shows ascent elevation gain')),
            Boolean::make(__('Show Descent'), 'properties->wp_show_descent')
                ->default(true)
                ->hideFromIndex()
                ->help(__('Shows descent elevation loss')),
            Boolean::make(__('Show Ele To'), 'properties->wp_show_ele_to')
                ->default(true)
                ->hideFromIndex()
                ->help(__('Shows arrival elevation')),
            Boolean::make(__('Show Ele From'), 'properties->wp_show_ele_from')
                ->default(true)
                ->hideFromIndex()
                ->help(__('Shows start elevation')),
            Color::make(__('Primary Color'), 'properties->wp_primary')
                ->default('#de1b0d')
                ->hideFromIndex()
                ->help(__('Primary color for the WordPress theme (e.g. buttons, links)')),
        ];
    }

    protected function getDefaultPoiForm(): string
    {
        $form = Config::get('wm-acquisiotion-form-default.poi');

        return json_encode($form, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    protected function getDefaultTrackForm(): string
    {
        $form = Config::get('wm-acquisiotion-form-default.track');

        return json_encode($form, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    protected function title_layout(): array
    {
        return $this->config_home_title_layout();
    }

    /**
     * Title is required here: this box shows a themed collection of items (an activity, a POI type) and
     * needs a heading to explain what the collection is about. Unlike `horizontal_scroll_poi_track_layout()`
     * below, this is not something to "align" — the two boxes have genuinely different needs.
     */
    protected function horizontal_scroll_activities_layout(): array
    {
        $fields = $this->config_home_title_layout();
        $fields[] = $this->horizontalScrollItemsRepeater(
            HorizontalScrollItemRepeatable::make($this->horizontalScrollActivityOptions())
        );
        $fields[] = $this->horizontalScrollPreviewField('activities');

        return $fields;
    }

    /**
     * Title is required here, same reasoning as `horizontal_scroll_activities_layout()` above.
     */
    protected function horizontal_scroll_poi_types_layout(): array
    {
        $fields = $this->config_home_title_layout();
        $fields[] = $this->horizontalScrollItemsRepeater(
            HorizontalScrollItemRepeatable::make($this->horizontalScrollPoiTypeOptions())
        );

        return $fields;
    }

    /**
     * No Title field here, unlike the taxonomy layouts above — this box shows individually picked Poi/Track
     * references, not a themed collection, so it doesn't need a heading of its own. Confirmed against a real
     * production `config_home` from GeoHub: `box_type: "base"` never carries a `title` key there; section
     * headings are separate sibling `title` boxes instead. See `wm-package/CLAUDE.md` for full context.
     */
    protected function horizontal_scroll_poi_track_layout(): array
    {
        return [
            $this->horizontalScrollPoiTrackItemsRepeater(),
        ];
    }

    /**
     * JSON preset for config_home horizontal scroll layouts: reliable hydration of `items` from the Whitecube layout.
     *
     * NON aggiungere `->showOnDetail()` finché questo preset non sa leggere un array: sulla
     * detail view Nova passa al preset il gruppo Flexible, che è un array, e
     * `Presets\JSON::get()` fa `$model->{$attribute}` — «Attempt to read property "items" on
     * array», provato in Nova. Il box Poi/Traccia lo regge perché il suo preset ha un `get()`
     * proprio (`extractRawItems()`). Il riepilogo sul dettaglio lo dà intanto il campo
     * `Preview`, che mostra anche le immagini (oc:9080).
     */
    protected function horizontalScrollItemsRepeater(HorizontalScrollItemRepeatable $repeatable): Repeater
    {
        return Repeater::make(__('Items'), 'items')
            ->repeatables([$repeatable])
            ->preset(new HorizontalScrollRepeaterJsonPreset)
            ->rules('required', 'array')
            ->help(__('Add one or more items for this horizontal scroll.'));
    }

    protected function horizontalScrollActivityOptions(): array
    {
        return TaxonomyActivityModel::query()
            ->with('media')
            ->get()
            ->mapWithKeys(function (TaxonomyActivityModel $activity) {
                return [
                    $activity->identifier => $this->taxonomyOptionLabel(
                        $this->getTaxonomyLabel($activity->name, $activity->identifier),
                        $activity->getFirstMedia('default') !== null
                    ),
                ];
            })
            ->sort()
            ->toArray();
    }

    protected function horizontalScrollPoiTypeOptions(): array
    {
        return TaxonomyPoiTypeModel::query()
            ->get(['identifier', 'name'])
            ->mapWithKeys(function (TaxonomyPoiTypeModel $poiType) {
                $identifier = 'poi_type_'.$poiType->identifier;

                return [
                    $identifier => $this->getTaxonomyLabel($poiType->name, $identifier),
                ];
            })
            ->sort()
            ->toArray();
    }

    protected function getTaxonomyLabel($name, ?string $fallback): string
    {
        if (is_array($name)) {
            return $name['it'] ?? $name['en'] ?? (string) $fallback;
        }

        if (is_string($name) && $name !== '') {
            return $name;
        }

        return (string) $fallback;
    }

    /**
     * JSON preset for the config_home Poi/Track horizontal scroll layout: reliable hydration of `items` from
     * the Whitecube layout. Each item is a Poi or a Track — see `HorizontalScrollPoiTrackItemRepeatable`.
     */
    protected function horizontalScrollPoiTrackItemsRepeater(): Repeater
    {
        return Repeater::make(__('Items'), 'items')
            ->repeatables([HorizontalScrollPoiTrackItemRepeatable::make()])
            ->preset(new HorizontalScrollPoiTrackRepeaterJsonPreset)
            ->rules('required', 'array')
            ->help(__('Add one or more items — each can be a Poi or a Track.'))
            ->showOnDetail();
    }

    protected function slug_layout(): array
    {
        return array_merge($this->config_home_title_layout(), [
            Text::make('Slug', 'slug')
                ->rules('required')
                ->resolveUsing(function ($value) {
                    return $value ?: 'project';
                }),
            Text::make('Image url', 'image_url'), // TODO: fare in modo di usare Media caricando un immagine e restituendo l'url
        ]);
    }

    protected function external_url_layout(): array
    {
        return array_merge($this->config_home_title_layout(), [
            Text::make('Url', 'url')->rules('required'),
            Text::make('Image url', 'image_url'), // TODO: fare in modo di usare Media caricando un immagine e restituendo l'url
        ]);
    }

    protected function config_home_title_layout(): array
    {
        return [FlexibleTranslatable::simple('Title', [Text::make('Title', 'title')])];
    }

    protected function layer_layout(): array
    {
        return [
            Select::make('Layer', 'layer')
                ->options(function () {
                    $app = $this->model();

                    // Allineato a UpdateAppConfigHomeLayerIdsJob, che risolve su layers +
                    // associatedLayers: se le options coprissero solo i layer diretti, un remap
                    // corretto potrebbe produrre un id valido ma non offerto, e il guard lo
                    // renderebbe non editabile in silenzio. oc:8488.
                    $layers = $app->layers()->get()->concat($app->associatedLayers()->get())->unique('id');

                    $layers = $layers->map(function ($layer) {
                        // Accesso al titolo translatable in modo più pulito
                        $title = $layer->getStringName();
                        if (is_array($title)) {
                            // Se è un array, prendi prima la versione italiana, poi quella inglese, altrimenti usa l'ID
                            $title = $title['it'] ?? $title['en'] ?? ('Layer #'.$layer->id);
                        } elseif (is_null($title)) {
                            $title = 'Layer #'.$layer->id;
                        }

                        return [
                            'id' => $layer->id,
                            'title' => $title,
                        ];
                    });
                    $layers = $layers->sortBy('title');

                    return $layers->pluck('title', 'id')->all();
                })
                ->searchable()
                ->rules('required')
                ->help(__('Select an existing layer'))
                ->displayUsingLabels(),
        ];
    }

    protected function map_settings_tab(): array
    {
        $tileOptions = Tile::query()
            ->orderBy('attribution')
            ->get()
            ->mapWithKeys(function (Tile $tile) {
                $label = is_array($tile->label) ? ($tile->label[app()->getLocale()] ?? $tile->label['it'] ?? null) : null;

                return [$tile->id => ($label ?? $tile->attribution)];
            })
            ->all();

        return [
            // --- TILES ---
            Heading::make(
                <<<'HTML'
                <p><strong>Tiles Label</strong>: Text displayed for selecting tiles through the app.</p>
                HTML
            )->asHtml()->hideFromIndex(),
            NovaTabTranslatable::make([
                Text::make('Tiles Label'),
            ])->hideFromIndex(),
            Multiselect::make(__('Tiles'), 'tiles')
                ->options($tileOptions)
                ->reorderable()
                ->hideFromIndex()
                ->resolveUsing(function () {
                    $model = $this->model();
                    if (! $model || ! $model->exists) {
                        return [];
                    }

                    return $model->tiles()->pluck('tiles.id')->all();
                })
                ->fillUsing(function ($request, $model, $attribute, $requestAttribute) {
                    $input = $request->input($requestAttribute);

                    if (is_string($input)) {
                        $decoded = json_decode($input, true);
                        $input = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $input)));
                    }

                    $ids = array_values(array_filter((array) ($input ?? []), fn ($v) => $v !== null && $v !== ''));

                    $sync = [];
                    foreach ($ids as $index => $tileId) {
                        $sync[(int) $tileId] = ['sort_order' => $index];
                    }

                    $model::saved(function ($saved) use ($model, $sync) {
                        if ($saved !== $model) {
                            return;
                        }
                        $saved->tiles()->sync($sync);
                        // AppObserver::saved scrive il config.json prima di questo listener, cioè con le
                        // tile vecchie: senza riscriverlo qui, un cambio di mappe in Nova non arriva alle
                        // app (oc:9085)
                        (new AppConfigService($saved))->writeAppConfigOnAws();
                    });
                })
                ->help(__('Select which tile layers the app will use; order follows insertion order. The first tile type in the list is used to download tiles for offline mode in the frontend.')),

            // --- DATA CONTROLS ---
            Heading::make(
                <<<'HTML'
                <ul>
                  <li><p><strong>Data Label</strong>: Text to be displayed as the header of the data filter.</p></li>
                  <li><p><strong>Pois Data Label</strong>: Text to be displayed for the POIs filter.</p></li>
                  <li><p><strong>Tracks Data Label</strong>: Text to be displayed for the Tracks filter.</p></li>
                </ul>
                HTML
            )->asHtml()->hideFromIndex(),
            NovaTabTranslatable::make([
                Text::make('Data Label')->help(__('Text to be displayed as the header of the data filter.')),
                Text::make('Pois Data Label'),
                Text::make('Tracks Data Label'),
            ])->hideFromIndex(),
            Boolean::make('Show POIs data by default', 'pois_data_default')
                ->hideFromIndex()
                ->help(__('Turn this option off if you do not want to show POIs by default on the map.')),
            Text::make('POI Data Icon', 'pois_data_icon', function () {
                return '<div style="width:64px;height:64px;">'.$this->pois_data_icon.'</div>';
            })->asHtml()->onlyOnDetail(),
            Textarea::make('POI Data Icon SVG', 'pois_data_icon')
                ->onlyOnForms()
                ->help(__('SVG icon shown in the filter for POIs')),
            Boolean::make('Show Tracks data by default', 'tracks_data_default')
                ->hideFromIndex()
                ->help(__('Turn this option off if you do not want to show all track layers by default on the map')),
            Text::make('Track Data Icon', 'tracks_data_icon', function () {
                return '<div style="width:64px;height:64px;">'.$this->tracks_data_icon.'</div>';
            })->asHtml()->onlyOnDetail(),
            Textarea::make('Track Data Icon SVG', 'tracks_data_icon')
                ->onlyOnForms()
                ->help(__('SVG icon shown in the filter for Tracks')),

            // --- ZOOM & STROKE ---
            Heading::make(
                <<<'HTML'
                <p><strong>Map zoom and stroke settings.</strong></p>
                HTML
            )->asHtml()->hideFromIndex(),
            Number::make(__('Def Zoom'), 'map_def_zoom')
                ->min(1)->max(19)->step(0.1)->default(12)
                ->hideFromIndex()
                ->help(__('The default zoom level when the map is first loaded.')),
            Number::make(__('Max Zoom'), 'map_max_zoom')
                ->min(1)->max(20)->default(16)
                ->rules([
                    function (string $attribute, mixed $value, \Closure $fail) {
                        $min = request()->input('map_min_zoom');
                        if ($min === null || $min === '') {
                            return;
                        }

                        if ((float) $value < (float) $min) {
                            $fail(__('Max Zoom must be greater than or equal to Min Zoom.'));
                        }
                    },
                ])
                ->hideFromIndex()
                ->help(__('Maximum zoom level for the map')),
            Number::make(__('Min Zoom'), 'map_min_zoom')
                ->min(1)->max(20)->default(12)
                ->rules([
                    function (string $attribute, mixed $value, \Closure $fail) {
                        $max = request()->input('map_max_zoom');
                        if ($max === null || $max === '') {
                            return;
                        }

                        if ((float) $value > (float) $max) {
                            $fail(__('Min Zoom must be less than or equal to Max Zoom.'));
                        }
                    },
                ])
                ->hideFromIndex()
                ->help(__('Minimum zoom level for the map')),
            Number::make(__('Max Stroke width'), 'map_max_stroke_width')
                ->min(0)->max(19)->default(6)
                ->hideFromIndex()
                ->help(__('Set max stroke width of line string, applied at max zoom level')),
            Number::make(__('Min Stroke width'), 'map_min_stroke_width')
                ->min(0)->max(19)->default(3)
                ->hideFromIndex()
                ->help(__('Set min stroke width of line string, applied at min zoom level')),

            // --- BBOX ---
            BboxField::make(__('Bounding BOX'), 'map_bbox')
                ->nullable()
                ->hideFromIndex()
                ->rules([
                    function ($attribute, $value, $fail) {
                        if ($value === null || $value === '') {
                            return;
                        }
                        $decoded = json_decode($value, true);
                        if (! is_array($decoded) || count($decoded) !== 4) {
                            $fail(__('The :attribute must be a JSON array of 4 numbers. Example: [9.9456,43.9116,11.3524,45.0186]', ['attribute' => $attribute]));

                            return;
                        }
                        [$minLon, $minLat, $maxLon, $maxLat] = array_map('floatval', $decoded);
                        if ($minLon < -180 || $maxLon > 180 || $minLat < -90 || $maxLat > 90) {
                            $fail(__('The :attribute has coordinates out of WGS84 range (lon: -180/180, lat: -90/90).', ['attribute' => $attribute]));

                            return;
                        }
                        if ($minLon >= $maxLon || $minLat >= $maxLat) {
                            $fail(__('The :attribute min values must be less than max values.', ['attribute' => $attribute]));
                        }
                    },
                ])
                ->help(__('Automatically calculated from the tracks associated with the app. To visualize the area: <a href="https://boundingbox.klokantech.com/" target="_blank">boundingbox.klokantech.com</a>')),

            // --- ADVANCED MAP SETTINGS ---
            Heading::make(
                <<<'HTML'
                <p><strong>Advanced map display settings.</strong></p>
                HTML
            )->asHtml()->hideFromIndex(),
            Boolean::make(__('Start/End Icons Show'), 'start_end_icons_show')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Displays start and end icons on the map')),
            Number::make(__('start_end_icons_min_zoom'))
                ->min(10)->max(20)
                ->default(10)
                ->rules('required')
                ->hideFromIndex()
                ->help(__('Set minimum zoom at which start and end icons are shown in general maps (start_end_icons_show must be true)')),
            Boolean::make(__('Ref on Track Show'), 'ref_on_track_show')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Displays reference labels on tracks')),
            Number::make(__('ref_on_track_min_zoom'))
                ->min(10)->max(20)
                ->default(10)
                ->rules('required')
                ->hideFromIndex()
                ->help(__('Set minimum zoom at which ref parameter is shown on tracks line in general maps (ref_on_track_show must be true)')),
            Boolean::make(__('Show Features In Viewport'), 'properties->show_features_in_viewport')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Enable the Features In Viewport on the app')),
            Number::make(__('Min Zoom Features In Viewport'), 'properties->min_zoom_features_in_viewport')
                ->min(1)
                ->max(20)
                ->default(10)
                ->hideFromIndex()
                ->help(__('Minimum zoom level for enabling Features In Viewport')),
            Number::make(__('Max Zoom Features In Viewport'), 'properties->max_zoom_features_in_viewport')
                ->min(1)
                ->max(20)
                ->default(12)
                ->hideFromIndex()
                ->help(__('Maximum zoom level for enabling Features In Viewport')),
            Boolean::make(__('Show Track Direction Arrow'), 'properties->show_track_direction_arrow')
                ->default(false)
                ->hideFromIndex()
                ->help(__('Enables the track direction arrow in the map.')),
            // Importata da Geohub (oc:8488), nessun campo Nova prima. Alimenta ROUTING.enable
            // (solo app elbrus, vedi AppConfigService::config_section_routing()).
            $this->importedPropertyField('enable_routing'),
            Number::make(__('alert_poi_radius'))
                ->default(100)
                ->hideFromIndex()
                ->help(__('Set the radius (in meters) of the activation circle with the center as the user position. The nearest POI inside the circle triggers the alert')),
            Number::make(__('flow_line_quote_orange'))
                ->default(800)
                ->hideFromIndex()
                ->help(__('Defines the elevation by which the track turns orange')),
            Number::make(__('flow_line_quote_red'))
                ->default(1500)
                ->hideFromIndex()
                ->help(__('Defines the elevation by which the track turns red')),

            // --- GPS ---
            Select::make(__('GPS Accuracy Default'), 'gps_accuracy_default')
                ->options([
                    '5' => '5 meters',
                    '10' => '10 meters',
                    '20' => '20 meters',
                    '100' => '100 meters',
                ])
                ->hideFromIndex()
                ->help(__('Set the default GPS accuracy level for tracking.'))
                ->displayUsingLabels(),
        ];
    }
}
