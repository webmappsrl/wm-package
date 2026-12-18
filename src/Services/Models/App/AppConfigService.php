<?php

namespace Wm\WmPackage\Services\Models\App;

use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Wm\WmPackage\Enums\AppTiles;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\FeatureCollection;
use Wm\WmPackage\Models\Layer;
use Wm\WmPackage\Models\TaxonomyPoiType;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Models\Tile;
use Wm\WmPackage\Services\DetailTaxonomiesService;
use Wm\WmPackage\Services\GeometryComputationService;
use Wm\WmPackage\Services\IconSvgService;
use Wm\WmPackage\Services\Models\MediaService;
use Wm\WmPackage\Services\Models\UgcTrackCleanupService;
use Wm\WmPackage\Services\Models\UgcTrackStatsService;
use Wm\WmPackage\Services\StorageService;

class AppConfigService extends AppBaseService
{
    /**
     * Legge una chiave importata da apps.properties (oc:8488).
     */
    private function prop(string $key, mixed $default = null): mixed
    {
        $properties = $this->app->properties ?? [];

        if (! is_array($properties)) {
            return $default;
        }

        return $properties[$key] ?? $default;
    }

    /**
     * Scrive $configKey in $target solo se il valore sorgente non è null.
     *
     * Criterio `! is_null()`, NON `empty()` né `is_string()`: `false` e `0` sono valori
     * legittimi. Il frontend fa `OPTIONS: {...state.OPTIONS, ...conf.OPTIONS}` (wm-core,
     * conf.reducer.ts): una chiave assente lascia vincere il default, una chiave a null lo
     * sovrascrive. Omettere è giusto solo per null.
     */
    private function setProp(array &$target, string $key, string $configKey): void
    {
        $value = $this->prop($key);

        if (is_null($value)) {
            return;
        }

        $target[$configKey] = $value;
    }

    public function writeAppConfigOnAws()
    {
        $json = $this->config();

        StorageService::make()->storeAppConfig($this->app->id, json_encode($json));

        return $json;
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id  the app id in the database
     * @return array<string, mixed>
     */
    public function config()
    {
        $data = [];

        $data = array_merge($data, $this->config_section_app());
        $data = array_merge($data, $this->config_section_webapp());
        $data = array_merge($data, $this->config_section_translations());
        $data = array_merge($data, $this->config_section_labels());
        $data = array_merge($data, $this->config_section_home());
        $data = array_merge($data, $this->config_section_languages());
        $data = array_merge($data, $this->config_section_map());
        $data = array_merge($data, $this->config_section_pages());
        $data = array_merge($data, $this->config_section_theme());
        $data = array_merge($data, $this->config_section_wordpress());
        $data = array_merge($data, $this->config_section_options());
        $data = array_merge($data, $this->config_section_tables());
        $data = array_merge($data, $this->config_section_routing());
        $data = array_merge($data, $this->config_section_report());
        $data = array_merge($data, $this->config_section_geolocation());
        $data = array_merge($data, $this->config_section_auth());
        $data = array_merge($data, $this->config_section_offline());

        return $data;
    }

    // TODO: is jido stuff used anymore?
    public function config_update_jido_time()
    {
        $confUri = $this->app->id.'.json';
        if (Storage::disk('conf')->exists($confUri)) {
            $json = json_decode(Storage::disk('conf')->get($confUri));
            $json->JIDO_UPDATE_TIME = floor(microtime(true) * 1000);
            Storage::disk('conf')->put($confUri, json_encode($json));
        }
    }

    public function config_get_jido_time()
    {
        $confUri = $this->app->id.'.json';
        if (Storage::disk('conf')->exists($confUri)) {
            $json = json_decode(Storage::disk('conf')->get($confUri));
            if (isset($json->JIDO_UPDATE_TIME)) {
                return $json->JIDO_UPDATE_TIME;
            } else {
                return null;
            }
        }

        return null;
    }

    private function config_section_app(): array
    {
        $data = [];

        $data['APP']['name'] = $this->app->name;
        $data['APP']['sku'] = $this->app->sku;
        $data['APP']['customerName'] = $this->app->customer_name;
        $data['APP']['geohubId'] = $this->app->id;

        $properties = $this->app->properties ?? [];

        if (! is_null($this->app->welcome)) {
            $data['APP']['welcome'] = [];
            $welcome = $this->app->toArray()['welcome'];
            $data['APP']['welcome'] = $welcome;
        }
        if ($this->app->android_store_link) {
            $data['APP']['androidStore'] = $this->app->android_store_link;
        }

        if ($this->app->ios_store_link) {
            $data['APP']['iosStore'] = $this->app->ios_store_link;
        }

        if (isset($properties['force_to_release_update']) && $properties['force_to_release_update']) {
            $data['APP']['forceToReleaseUpdate'] = true;
        }

        if ($this->app->social_track_text) {
            $data['APP']['socialTrackText'] = $this->app->social_track_text;
        }
        if ($this->app->social_share_text) {
            $data['APP']['socialShareText'] = $this->app->getTranslations('social_share_text');
        }
        if ($this->app->poi_acquisition_form) {
            $data['APP']['poi_acquisition_form'] = json_decode($this->app->poi_acquisition_form, true);
        }
        if ($this->app->track_acquisition_form) {
            $data['APP']['track_acquisition_form'] = json_decode($this->app->track_acquisition_form, true);
        }
        if ($this->app->reportsEnabled() && $this->app->report_form) {
            $reportForm = json_decode($this->app->report_form, true);
            if (! empty($reportForm)) {
                $data['APP']['report_form'] = $reportForm;
            }
        }

        if (isset($properties['analytics_app_enabled']) && $properties['analytics_app_enabled']) {
            $data['APP']['analytics'] = [
                'enabled' => true,
                'recordingEnabled' => (bool) ($properties['analytics_app_recording_enabled'] ?? false),
                'recordingProbability' => (float) ($properties['analytics_app_recording_probability'] ?? 0),
            ];
        }

        if ($this->app->getMedia('my_paths')->isNotEmpty()) {
            $data['APP']['myPaths'] = $this->app->getFirstMediaUrl('my_paths');
        }
        if ($this->app->getMedia('my_downloads')->isNotEmpty()) {
            $data['APP']['myDownloads'] = $this->app->getFirstMediaUrl('my_downloads');
        }
        // share_frame is NOT for direct client-side use: it is only consumed indirectly by
        // POST /api/share-story-image (oc:8183), which resolves it server-side from the
        // authenticated user's app. Exposed here for parity with the other branding assets
        // and in case a future client needs to preview/reference it.
        if ($this->app->getMedia('share_frame')->isNotEmpty()) {
            $data['APP']['shareFrame'] = $this->app->getFirstMediaUrl('share_frame');
        }

        if (isset($properties['min_app_version']) && trim((string) $properties['min_app_version']) !== '') {
            $data['APP']['minAppVersion'] = $properties['min_app_version'];
        }

        return $data;
    }

    private function config_section_webapp(): array
    {
        $data = [];

        $data['WEBAPP']['draw_track_show'] = $this->app->draw_track_show;
        $data['WEBAPP']['editing_inline_show'] = $this->app->editing_inline_show;
        $data['WEBAPP']['splash_screen_show'] = $this->app->splash_screen_show;
        $this->setProp($data['WEBAPP'], 'draw_poi_show', 'draw_poi_show');

        $properties = $this->app->properties ?? [];

        if ($this->app->gu_id) {
            $data['WEBAPP']['gu_id'] = $this->app->gu_id;
        }
        if ($this->app->embed_code_body) {
            $data['WEBAPP']['embed_code_body'] = $this->app->embed_code_body;
        }

        if (isset($properties['analytics_webapp_enabled']) && $properties['analytics_webapp_enabled']) {
            $data['WEBAPP']['analytics'] = [
                'enabled' => true,
                'recordingEnabled' => (bool) ($properties['analytics_webapp_recording_enabled'] ?? false),
                'recordingProbability' => (float) ($properties['analytics_webapp_recording_probability'] ?? 0),
            ];
        }

        return $data;
    }

    private function config_section_translations(): array
    {
        $data = [];
        $data['TRANSLATIONS'] = [];
        if (! is_null($this->app->translations_it)) {
            $data['TRANSLATIONS']['it'] = $this->app->translations_it;
        }
        if (! is_null($this->app->translations_en)) {
            $data['TRANSLATIONS']['en'] = $this->app->translations_en;
        }

        return $data;
    }

    /**
     * `LABELS`: le etichette che i frontend usano, una volta sola per app (oc:8959). Oggi quelle
     * delle tassonomie; domani, se servono, altre (per esempio dei form) accanto, così le etichette
     * stanno tutte in un punto (scrum del 2026-11-11).
     *
     * - `taxonomies.<chiave>`: `labels` (il nome) e `tab` (la chiave del tab in cui Nova la mostra),
     *   per ogni chiave che può comparire in `properties.taxonomies` di una traccia o di un POI —
     *   prima le storiche di `DetailTaxonomiesService::LEGACY_TAXONOMIES`, poi le tassonomie di
     *   `taxonomy_terms` accese nell'app, per tracce o POI, per `sort_order`.
     * - `tabs.<chiave>`: `labels` di ogni tab usato, `General` per primo, scritte una volta sola
     *   invece che su ogni tassonomia.
     *
     * Indicizzate per chiave perché il frontend parte dalla tassonomia che trova nel contenuto e
     * vuole in un accesso nome e tab, e in un secondo il nome del tab.
     *
     * @return array{LABELS: array{taxonomies: array<string, array{labels: array<string, string>|\stdClass, tab: string}>, tabs: array<string, array{labels: array<string, string>}>}}
     */
    private function config_section_labels(): array
    {
        $taxonomies = [];
        $tabs = [DetailTaxonomiesService::DEFAULT_TAB];

        foreach (array_keys(DetailTaxonomiesService::LEGACY_TAXONOMIES) as $key) {
            $tab = DetailTaxonomiesService::legacyTaxonomyTab($key);
            $taxonomies[$key] = [
                'labels' => $this->labelTranslations(DetailTaxonomiesService::legacyTaxonomyLabel($key)),
                'tab' => $tab,
            ];
            $tabs[] = $tab;
        }

        // Stessa guardia di DetailTaxonomiesService: uno shard senza le migration di oc:8910.
        if (DetailTaxonomiesService::hasTaxonomyTermsTables()) {
            // Tutte le accese nell'app, per tracce e per POI: le etichette servono a entrambi.
            $records = TaxonomyTerm::query()->taxonomies()
                ->forApp($this->app->id)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            foreach ($records as $taxonomy) {
                $name = $taxonomy->getTranslations('name');
                $tab = DetailTaxonomiesService::taxonomyTab($taxonomy);
                $taxonomies[$taxonomy->identifier] = [
                    // Senza traduzioni resta un oggetto: un array PHP vuoto diventerebbe `[]` in JSON.
                    'labels' => $name === [] ? new \stdClass : $name,
                    'tab' => $tab,
                ];
                $tabs[] = $tab;
            }
        }

        $tabLabels = [];
        foreach (array_unique($tabs) as $tab) {
            $tabLabels[$tab] = ['labels' => $this->labelTranslations($tab)];
        }

        return ['LABELS' => ['taxonomies' => $taxonomies, 'tabs' => $tabLabels]];
    }

    /**
     * Le traduzioni di una chiave dei file di lingua, per le lingue di `wm-tab-translatable`:
     * solo quelle tradotte, e l'inglese ripiega sulla chiave, che è già in inglese.
     *
     * @return array<string, string>
     */
    private function labelTranslations(string $key): array
    {
        $translations = [];
        foreach ((array) config('wm-tab-translatable.locales', ['it', 'en']) as $locale) {
            if (Lang::hasForLocale($key, $locale)) {
                $translations[$locale] = (string) __($key, [], $locale);
            }
        }
        $translations['en'] ??= $key;

        return $translations;
    }

    private function config_section_home(): array
    {
        $data = [];

        $data['HOME'][] = [
            'view' => 'title',
            'title' => $this->app->name,
        ];

        // se chiamato dal job $this->app->config_home è di tipo Whitecube\NovaFlexibleContent\Layouts\Collection
        $configHome = $this->app->getRawOriginal('config_home');
        if (! empty($configHome)) {
            Log::info('Config home found', [
                'config_home' => $configHome,
            ]);
            $decoded = is_string($configHome) ? json_decode($configHome, true) : $configHome;
            if (is_array($decoded)) {
                // Gli elementi dei caroselli delle attività senza Image URL prendono l'immagine
                // dell'attività: si aggiunge qui, non si salva in config_home (oc:9080).
                $data = (new HomeTaxonomyImageResolver)->resolve($decoded);
            } else {
                // Un config_home illeggibile non deve far morire la scrittura del config.json:
                // resta la home di partenza, con il solo titolo (oc:9080).
                Log::warning('config_home is not valid JSON, home falls back to the title box', [
                    'app_id' => $this->app->id,
                ]);
            }
        } elseif ($this->app->layers->count() > 0) {
            foreach ($this->app->layers()->orderBy('rank')->get() as $layer) {
                $data['HOME'][] = [
                    'view' => 'compact-horizontal',
                    'title' => $layer->title,
                    'terms' => [$layer->id],
                ];
            }
        }

        Log::info('Config home data', [
            'data' => $data,
        ]);

        return $data;
    }

    /**
     * L'URL che va nelle chiavi lette anche dalle app già installate (`MAP.tiles` e `url` dei
     * bottoni). Quelle app trattano ogni URL come un template raster: per una mappa vettoriale
     * ricevono la raster Webmapp, che mostrano e scaricano offline, invece di uno style JSON che
     * darebbe una mappa vuota. Lo style va in `style_url`, che solo il frontend nuovo legge (oc:9085).
     */
    private function tileFallbackUrl(Tile $tile): string
    {
        return $tile->isVector() ? AppTiles::webmapp['url'] : $tile->server_xyz;
    }

    private function config_section_languages(): array
    {
        $data['LANGUAGES']['default'] = $this->app->default_language;
        if (isset($this->app->available_languages)) {
            $data['LANGUAGES']['available'] = json_decode($this->app->available_languages, true);
        }

        return $data;
    }

    public function get_unique_taxonomies($taxonomy_relation)
    {
        $all_taxonomies = collect();

        // Tassonomie dai layer
        $all_taxonomies = $this->collect_taxonomies_from_layers($all_taxonomies, $taxonomy_relation);

        // Tassonomie dalle tracce
        $all_taxonomies = $this->collect_taxonomies_from_tracks($all_taxonomies, $taxonomy_relation);

        $unique_taxonomies = $all_taxonomies->unique('id')->values()->all();

        return $unique_taxonomies;
    }

    private function collect_taxonomies_from_layers(Collection $all_taxonomies, $taxonomy_relation)
    {
        foreach ($this->app->layers as $layer) {
            if (! method_exists($layer, $taxonomy_relation)) {
                throw new Exception("The taxonomy relation {$taxonomy_relation} does not exist on the Layer model.");
            }

            $taxonomies = $layer->$taxonomy_relation->map(function ($taxonomy) {
                return $this->filter_taxonomy($taxonomy);
            });

            $all_taxonomies = $all_taxonomies->merge($taxonomies);
        }

        return $all_taxonomies;
    }

    private function collect_taxonomies_from_tracks(Collection $all_taxonomies, $taxonomy_relation)
    {
        $ec_tracks = EcTrack::where('user_id', $this->app->user_id)->get();

        foreach ($ec_tracks as $track) {
            if (! method_exists($track, $taxonomy_relation)) {
                throw new Exception("The taxonomy relation {$taxonomy_relation} does not exist on the EcTrack model.");
            }

            $track_taxonomies = $track->$taxonomy_relation->map(function ($taxonomy) {
                return $this->filter_taxonomy($taxonomy);
            });

            $all_taxonomies = $all_taxonomies->merge($track_taxonomies);
        }

        return $all_taxonomies;
    }

    private function filter_taxonomy($taxonomy)
    {
        return array_filter(
            [
                'id' => $taxonomy->id,
                'identifier' => $taxonomy->identifier,
                'name' => $taxonomy->getTranslations('name'),
                'color' => $taxonomy->color ?? null,
                'icon_name' => $taxonomy->icon ?? null,
            ],
            function ($value) {
                return ! is_null($value);
            },
        );
    }

    /**
     * Opzioni del filtro dei tipi di POI: i tipi dei POI mostrati sulla mappa
     * (App::globalEcPois()), di chiunque sia il POI. Filtrare per proprietario dell'App toglieva
     * i tipi dei POI passati ai gestori dei layer (oc:8911).
     *
     * @return array<int, array{identifier: string, name: mixed, id: int, icon_name: ?string}>
     */
    private function poiTypeFilterOptions(): array
    {
        try {
            // Query builder senza modello: `name` resta il JSON grezzo di tutte le traduzioni,
            // che il frontend vuole per intero (il modello lo tradurrebbe in una lingua sola).
            $poiTypes = DB::table((new TaxonomyPoiType)->getTable())
                ->select(['id', 'identifier', 'name', 'icon'])
                ->whereIn('id', DB::table('taxonomy_poi_typeables')
                    ->select('taxonomy_poi_type_id')
                    ->where('taxonomy_poi_typeable_type', (new EcPoi)->getMorphClass())
                    ->whereIn('taxonomy_poi_typeable_id', $this->app->globalEcPois()->select('ec_pois.id')))
                ->orderBy('name')
                ->get();
        } catch (Exception $e) {
            Log::error('Error fetching poi types: '.$e->getMessage());

            return [];
        }

        return $poiTypes->map(fn (object $poiType): array => [
            'identifier' => 'poi_type_'.$poiType->identifier,
            'name' => json_decode($poiType->name, true),
            'id' => $poiType->id,
            'icon_name' => $poiType->icon,
        ])->all();
    }

    private function config_section_map(): array
    {
        $data = [];
        // MAP section (zoom)
        $data['MAP']['defZoom'] = $this->app->map_def_zoom;
        $data['MAP']['maxZoom'] = $this->app->map_max_zoom;
        $data['MAP']['minZoom'] = $this->app->map_min_zoom;
        $data['MAP']['maxStrokeWidth'] = $this->app->map_max_stroke_width;
        $data['MAP']['minStrokeWidth'] = $this->app->map_min_stroke_width;

        $appTiles = $this->app->tiles()->get();
        $data['MAP']['tiles'] = $appTiles->map(function (Tile $tile) {
            return (object) [$tile->attribution => $this->tileFallbackUrl($tile)];
        })->values()->all();

        if (is_null($this->app->map_bbox)) {
            $bbox = GeometryComputationService::make()->getEcTracksBboxByAppId($this->app->id);
            $data['MAP']['bbox'] = $bbox;
        } else {
            $data['MAP']['bbox'] = json_decode($this->app->map_bbox, true);
        }

        if ($this->app->layers->count() > 0) {
            $layers = [];
            foreach ($this->app->layers as $layer) {
                $item = $layer->toArray();
                if (isset($item['properties']) && is_array($item['properties'])) {
                    foreach ($item['properties'] as $key => $value) {
                        $item[$key] = $value;
                    }
                }
                unset($item['properties']);
                if (isset($item['attributes']) && is_array($item['attributes'])) {
                    $item['attributes'] = withoutInternalConfigKeys($item['attributes']);
                }
                if (isset($item['name'])) {
                    $item['title'] = $item['name'];
                }
                try {
                    if (isset($item['bbox'])) {
                        $item['bbox'] = array_map('floatval', json_decode(strval($item['bbox']), true));
                    } elseif (isset($item['geometry'])) {
                        $item['bbox'] = GeometryComputationService::make()->getGeometryModelBbox($layer);
                    }
                } catch (Exception $e) {
                    Log::warning('The bbox value '.$layer->id.' are not correct. Error: '.$e->getMessage());
                }
                // style
                foreach (['color', 'fill_color', 'fill_opacity', 'stroke_width', 'stroke_opacity', 'zindex', 'line_dash'] as $field) {
                    if (isset($item[$field])) {
                        $item['style'][$field] = $item[$field];
                        unset($item[$field]);
                    }
                }
                // behaviour
                foreach (['noDetails', 'noInteraction', 'minZoom', 'maxZoom', 'preventFilter', 'invertPolygons', 'alert', 'show_label'] as $field) {
                    if (isset($item[$field])) {
                        $item['behaviour'][$field] = $item[$field];
                        unset($item[$field]);
                    }
                }
                $removedFields = ['created_at', 'updated_at', 'sku', 'generate_edges', 'geometry', 'geohub_synced_at', 'geohub_id', 'feature_collection', 'configuration', 'color'];
                foreach ($removedFields as $field) {
                    unset($item[$field]);
                }

                $image = $layer->getMedia()->first();
                if ($image) {
                    $item['feature_image'] = MediaService::make()->getThumbnailUrl($image);
                }
                // remove useless attribute geometry from taxonomy where of layer
                if (isset($item['taxonomy_wheres']) && ! empty($item['taxonomy_wheres'])) {
                    $unsetAttr = ['geometry', 'query_string'];
                    for ($i = 0; $i < count($item['taxonomy_wheres']); $i++) {
                        foreach ($unsetAttr as $attr) {
                            unset($item['taxonomy_wheres'][$i][$attr]);
                        }
                    }
                }

                // TODO: check if this computation is really needed
                //       then delete this and then the commented out method in the service

                // if ($layer->generate_edges || $this->app->generate_layers_edges) {
                //     $item['edges'] = GometryComputationService::make()->generateLayerEdges();//without params this is null
                // }

                $layers[] = $item;
            }

            $rank = array_column($layers, 'rank');
            array_multisort($rank, SORT_ASC, $layers);
            $data['MAP']['layers'] = $layers;
        }

        // POIS section
        $data['MAP']['pois']['apppoisApiLayer'] = $this->app->app_pois_api_layer;
        $this->setProp($data['MAP']['pois'], 'skip_route_index_download', 'skipRouteIndexDownload');
        $data['MAP']['pois']['poiMinRadius'] = $this->app->poi_min_radius;
        $data['MAP']['pois']['poiMaxRadius'] = $this->app->poi_max_radius;
        $data['MAP']['pois']['poiIconZoom'] = $this->app->poi_icon_zoom;
        $data['MAP']['pois']['poiIconRadius'] = $this->app->poi_icon_radius;
        $data['MAP']['pois']['poiMinZoom'] = $this->app->poi_min_zoom;
        $data['MAP']['pois']['poiLabelMinZoom'] = $this->app->poi_label_min_zoom;
        $data['MAP']['pois']['taxonomies'] = $this->app->getAllPoiTaxonomies();
        $data['MAP']['pois']['poi_interaction'] = $this->app->poi_interaction;

        // Other Options
        $data['MAP']['start_end_icons_show'] = $this->app->start_end_icons_show;
        $data['MAP']['start_end_icons_min_zoom'] = $this->app->start_end_icons_min_zoom;
        $data['MAP']['ref_on_track_show'] = $this->app->ref_on_track_show;
        $data['MAP']['ref_on_track_min_zoom'] = $this->app->ref_on_track_min_zoom;
        $data['MAP']['record_track_show'] = $this->app->geolocation_record_enable;
        $data['MAP']['alert_poi_show'] = $this->app->alert_poi_show;
        $data['MAP']['alert_poi_radius'] = $this->app->alert_poi_radius;
        $data['MAP']['flow_line_quote_show'] = $this->app->flow_line_quote_show;
        $data['MAP']['flow_line_quote_orange'] = $this->app->flow_line_quote_orange;
        $data['MAP']['flow_line_quote_red'] = $this->app->flow_line_quote_red;
        $properties = $this->app->properties ?? [];
        $data['MAP']['show_track_direction_arrow'] = (bool) ($properties['show_track_direction_arrow'] ?? false);

        // Tiles
        if ($appTiles->isNotEmpty()) {
            $iconService = new IconSvgService;
            $iconSvgByName = $iconService->getSvgMapByName(
                $appTiles->pluck('icon')->filter()->unique()->values()->all()
            );

            $data['MAP']['controls']['tiles'][] = ['label' => $this->app->getTranslations('tiles_label'), 'type' => 'title'];
            foreach ($appTiles as $tile) {
                $button = [
                    'name' => $tile->attribution,
                    'label' => $tile->getTranslations('label'),
                    'icon' => $iconSvgByName[$tile->icon] ?? null,
                    'url' => $this->tileFallbackUrl($tile),
                    'link' => $tile->link,
                    'type' => 'button',
                    'source_type' => $tile->source_type ?? Tile::SOURCE_TYPE_RASTER,
                ];
                if ($tile->isVector()) {
                    $button['style_url'] = $tile->server_xyz;
                }
                $data['MAP']['controls']['tiles'][] = $button;
            }
        }

        // FeatureCollections (overlays)
        $rawOverlays = $this->app->config_overlays ?? [];
        if (is_string($rawOverlays)) {
            $rawOverlays = json_decode($rawOverlays, true) ?? [];
        }
        $overlayItems = $rawOverlays['OVERLAYS'] ?? [];
        if (! empty($overlayItems)) {
            $fcIds = collect($overlayItems)
                ->where('box_type', 'feature_collection')
                ->pluck('feature_collection')
                ->filter()
                ->all();

            $fcs = FeatureCollection::whereIn('id', $fcIds)
                ->where('app_id', $this->app->id)
                ->where('enabled', true)
                ->get()
                ->keyBy('id');

            $primaryColor = sanitizeHexColor($this->app->properties['theme']['primary_color'] ?? null, '#000000');

            foreach ($overlayItems as $item) {
                $boxType = $item['box_type'] ?? null;

                if ($boxType === 'title') {
                    $data['MAP']['controls']['overlays'][] = [
                        'label' => $item['label'] ?? [],
                        'type' => 'title',
                    ];

                    continue;
                }

                if ($boxType === 'feature_collection') {
                    $fc = $fcs->get($item['feature_collection'] ?? null);
                    if (! $fc) {
                        continue;
                    }

                    $array = [];
                    $array['label'] = $fc->getTranslations('label');

                    if ($fc->default) {
                        $array['default'] = true;
                    }

                    if ($fc->icon) {
                        $array['icon'] = $fc->icon;
                    }

                    // Anche con la trasparenza (`#RRGGBBAA`), che hexToRgba() trasforma in opacità (oc:9001).
                    $array['fillColor'] = hexToRgba(sanitizeHexColorWithAlpha($fc->fill_color, $primaryColor));
                    $array['strokeColor'] = hexToRgba(sanitizeHexColorWithAlpha($fc->stroke_color, $primaryColor));

                    if ($fc->stroke_width) {
                        $array['strokeWidth'] = $fc->stroke_width;
                    }

                    if ($fc->configuration) {
                        $array = array_merge($array, $fc->configuration);
                    }

                    $array['url'] = $fc->getUrl();
                    $array['type'] = 'button';
                    $data['MAP']['controls']['overlays'][] = $array;
                }
            }
        }

        // data => turn the layers (pois,tracks) off an on
        if ($this->app->app_pois_api_layer || $this->app->layers->count() > 0) {
            $data['MAP']['controls']['data'][] = ['label' => $this->app->getTranslations('data_label'), 'type' => 'title'];
        }
        if ($this->app->app_pois_api_layer) {
            $data['MAP']['controls']['data'][] = [
                'label' => $this->app->getTranslations('pois_data_label'),
                'type' => 'button',
                'url' => 'pois',
                'default' => $this->app->pois_data_default,
                'icon' => $this->app->pois_data_icon,
            ];
        }
        if ($this->app->layers->count() > 0) {
            $data['MAP']['controls']['data'][] = [
                'label' => $this->app->getTranslations('tracks_data_label'),
                'type' => 'button',
                'url' => 'layers',
                'default' => $this->app->tracks_data_default,
                'icon' => $this->app->tracks_data_icon,
            ];
        }

        //  Activity Filter
        if ($this->app->filter_activity) {
            $app_user_id = $this->app->user_id;
            $options = $this->get_unique_taxonomies('taxonomyActivities');

            $data['MAP']['filters']['activities'] = [
                'type' => 'select',
                'name' => $this->app->getTranslations('filter_activity_label'),
                'options' => $options,
            ];
        }

        //  Layer Filter
        if ($this->app->filter_layer) {
            $options = $this->app->filterLayers()
                ->with('taxonomyActivities')
                ->get()
                ->map(function (Layer $layer) {
                    $layerProperties = is_array($layer->properties) ? $layer->properties : [];
                    $taxonomyActivity = $layer->taxonomyActivities->first();

                    $option = [
                        'id' => $layer->id,
                        'identifier' => $layer->id,
                        'name' => [
                            'it' => $layer->getStringName(),
                        ],
                        'color' => $layerProperties['fill_color'] ?? $layerProperties['color'] ?? null,
                    ];

                    if ($taxonomyActivity !== null) {
                        $option['icon_name'] = $taxonomyActivity->icon;
                    }

                    return $option;
                })
                ->values()
                ->all();

            $data['MAP']['filters']['layers'] = [
                'type' => 'select',
                'name' => $this->app->getTranslations('filter_layer_label'),
                'options' => $options,
            ];
        }

        //  Poi type Filter
        if ($this->app->filter_poi_type) {
            $options = $this->poiTypeFilterOptions();

            $data['MAP']['filters']['poi_types'] = [
                'type' => 'select',
                'name' => $this->app->getTranslations('filter_poi_type_label'),
                'options' => $options,
            ];

            // For old Applications
            // TODO: Remove it when all apps al > version .45
            $data['MAP']['filters']['poi_type'] = [
                'type' => 'select',
                'name' => $this->app->getTranslations('filter_poi_type_label'),
                'options' => $options,
            ];
        }

        //  Duration Filter
        if ($this->app->filter_track_duration) {
            $data['MAP']['filters']['track_duration'] = [
                'type' => 'slider',
                'identifier' => 'duration_forward',
                'name' => $this->app->getTranslations('filter_track_duration_label'),
                'units' => 'min',
                'steps' => $this->app->filter_track_duration_steps ?? '',
                'min' => $this->app->filter_track_duration_min ?? '',
                'max' => $this->app->filter_track_duration_max ?? '',
            ];
        }
        //  Distance Filter
        if ($this->app->filter_track_distance) {
            $data['MAP']['filters']['track_distance'] = [
                'type' => 'slider',
                'identifier' => 'distance',
                'name' => $this->app->getTranslations('filter_track_distance_label'),
                'units' => 'km',
                'steps' => $this->app->filter_track_distance_steps ?? '',
                'min' => $this->app->filter_track_distance_min ?? '',
                'max' => $this->app->filter_track_distance_max ?? '',
            ];
        }

        return $data;
    }

    /**
     * Mappa properties->theme->* (snake_case, Nova App::theme_tab()) -> chiave camelCase
     * attesa da ITHEME (wm-core) in config.json.THEME. Unica fonte di verità per questo
     * elenco di chiavi lato AppConfigService — Nova App::theme_tab() mantiene la propria
     * copia (label/help diversi per campo, non riducibile a questa sola mappa).
     */
    private const THEME_KEY_MAP = [
        'primary_color' => 'primary',
        'secondary_color' => 'secondary',
        'tertiary_color' => 'tertiary',
        'default_feature_color' => 'defaultFeatureColor',
        'font_family_header' => 'fontFamilyHeader',
        'font_family_content' => 'fontFamilyContent',
    ];

    private function config_section_theme(): array
    {
        $theme = $this->app->properties['theme'] ?? [];
        if (! is_array($theme)) {
            $theme = [];
        }

        $data = [];
        $data['THEME'] = [];

        foreach (self::THEME_KEY_MAP as $sourceKey => $targetKey) {
            $value = $theme[$sourceKey] ?? null;
            if (! is_string($value) || $value === '') {
                continue;
            }
            if (str_ends_with($sourceKey, '_color') && ! preg_match(THEME_HEX_COLOR_PATTERN, $value)) {
                continue;
            }
            $data['THEME'][$targetKey] = $value;
        }

        return $data;
    }

    private function config_section_wordpress(): array
    {
        $data = [];

        if (isset($this->app->properties['wp_download_track_enable'])) {
            $data['WORDPRESS']['downloadTrackEnable'] = $this->app->properties['wp_download_track_enable'];
        }
        if (isset($this->app->properties['wp_generate_edges'])) {
            $data['WORDPRESS']['generateEdges'] = $this->app->properties['wp_generate_edges'];
        }
        if (isset($this->app->properties['wp_show_distance'])) {
            $data['WORDPRESS']['showDistance'] = $this->app->properties['wp_show_distance'];
        }
        if (isset($this->app->properties['wp_show_duration_backward'])) {
            $data['WORDPRESS']['showDurationBackward'] = $this->app->properties['wp_show_duration_backward'];
        }
        if (isset($this->app->properties['wp_show_duration_forward'])) {
            $data['WORDPRESS']['showDurationForward'] = $this->app->properties['wp_show_duration_forward'];
        }
        if (isset($this->app->properties['wp_show_ascent'])) {
            $data['WORDPRESS']['showAscent'] = $this->app->properties['wp_show_ascent'];
        }
        if (isset($this->app->properties['wp_show_descent'])) {
            $data['WORDPRESS']['showDescent'] = $this->app->properties['wp_show_descent'];
        }
        if (isset($this->app->properties['wp_show_ele_to'])) {
            $data['WORDPRESS']['showEleTo'] = $this->app->properties['wp_show_ele_to'];
        }
        if (isset($this->app->properties['wp_show_ele_from'])) {
            $data['WORDPRESS']['showEleFrom'] = $this->app->properties['wp_show_ele_from'];
        }
        if (isset($this->app->properties['wp_primary'])) {
            $data['WORDPRESS']['primary'] = $this->app->properties['wp_primary'];
        }

        return $data;
    }

    private function config_section_pages(): array
    {
        $data = [];
        // PROJECT section DEPRICATED (v1)
        if ($this->app->page_project) {
            $data['PROJECT']['HTML'] = $this->app->page_project;
        }
        // PROJECT section NEW (v2)
        if ($this->app->page_project) {
            $data['PROJECT']['html'] = $this->app->getTranslations('page_project');
        }
        // PROJECT section NEW (v2)
        if ($this->app->page_privacy) {
            $data['PRIVACY']['html'] = $this->app->getTranslations('page_privacy');
        }
        // DISCLAIMER section
        if ($this->app->page_disclaimer) {
            $data['DISCLAIMER']['html'] = $this->app->getTranslations('page_disclaimer');
        }
        // CREDITS section
        if ($this->app->page_credits) {
            $data['CREDITS']['html'] = $this->app->getTranslations('page_credits');
        }
        if ($this->app->page_privacy) {
            $data['PRIVACY']['html'] = $this->app->getTranslations('page_privacy');
        }

        return $data;
    }

    private function config_section_options(): array
    {
        $data = [];
        $data['OPTIONS'] = [];

        $this->setProp($data['OPTIONS'], 'start_url', 'startUrl');
        $this->setProp($data['OPTIONS'], 'show_edit_link', 'showEditLink');
        $this->setProp($data['OPTIONS'], 'skip_route_index_download', 'skipRouteIndexDownload');
        $data['OPTIONS']['showTrackRefLabel'] = $this->app->show_track_ref_label;
        $data['OPTIONS']['download_track_enable'] = $this->app->download_track_enable;
        // Segnalazioni degli utenti (oc:9129): sempre presente, true o false. Lo schema resta in
        // APP.report_form, solo con le segnalazioni accese e uno schema non vuoto.
        $data['OPTIONS']['reports_enabled'] = $this->app->reportsEnabled();
        // Stampa PDF delle schede di tracce e POI (oc:8982): il dato è `properties.ec_pdf_enabled`, non la
        // colonna `print_track_enable`. Sempre presente, default false.
        $ecPdfEnabled = (bool) $this->prop('ec_pdf_enabled', false);
        $data['OPTIONS']['ec_pdf_enabled'] = $ecPdfEnabled;
        // @deprecated: usare OPTIONS.ec_pdf_enabled. Stesso valore, resta per la web app e l'app che leggono
        // già la chiave di Geohub; si toglie quando i frontend sono passati alla nuova.
        $data['OPTIONS']['print_track_enable'] = $ecPdfEnabled;
        $data['OPTIONS']['show_searchbar'] = $this->app->show_search;
        // showFavorites NON passa da setProp() apposta: oc:8176 (precedente a questo ticket)
        // ha già un contratto diverso — sempre presente, default false — non "omesso se null"
        // come il resto di questo metodo. Non un'incoerenza da correggere, un campo con una
        // storia distinta. Per un nuovo campo, il pattern da seguire è setProp(), non questo.
        $data['OPTIONS']['showFavorites'] = (bool) ($this->app->properties['show_favorites'] ?? false);
        $this->setProp($data['OPTIONS'], 'table_details_show_scale', 'show_scale');
        $this->setProp($data['OPTIONS'], 'table_details_show_gpx_download', 'showGpxDownload');
        $this->setProp($data['OPTIONS'], 'table_details_show_kml_download', 'showKmlDownload');
        $this->setProp($data['OPTIONS'], 'table_details_show_geojson_download', 'showGeojsonDownload');
        $this->setProp($data['OPTIONS'], 'table_details_show_shapefile_download', 'showShapefileDownload');

        // Gruppo C-attivi: nuova esposizione, chiavi identiche a Geohub
        $this->setProp($data['OPTIONS'], 'show_embedded_html', 'showEmbeddedHtml');
        $this->setProp($data['OPTIONS'], 'show_get_directions', 'showGetDirections');
        $this->setProp($data['OPTIONS'], 'show_media_name', 'showMediaName');

        // Accesso diretto, non setProp(): scrive DUE chiavi di output dallo stesso valore
        // sorgente (showDownloadTilesButton legacy 3.1.6 + showDownloadTiles corrente), cosa
        // che setProp() (un solo $configKey per chiamata) non fa in una riga sola. TODO:
        // opzione usata solo dalla 3.1.6, rimuovere showDownloadTilesButton al prossimo rilascio.
        if (isset($this->app->properties['show_download_tiles'])) {
            $data['OPTIONS']['showDownloadTilesButton'] = $this->app->properties['show_download_tiles'];
            $data['OPTIONS']['showDownloadTiles'] = $this->app->properties['show_download_tiles'];
        }

        // Assicuriamoci che track_technical_details sia un array
        $technical_details = $this->app->track_technical_details;
        if (is_string($technical_details)) {
            $technical_details = json_decode($technical_details, true);
        }

        if (is_array($technical_details)) {
            foreach ($technical_details as $label => $value) {
                $label = Str::camel($label);
                $data['OPTIONS'][$label] = $value;
            }
        }

        // Ensure "new" options come from properties and are never overwritten by track_technical_details.
        $properties = $this->app->properties ?? [];
        $data['OPTIONS']['showTravelMode'] = (bool) ($properties['show_travel_mode'] ?? false);
        // oc:8183 — gates the "Share" button on recorded UGC tracks in the app; default false/absent
        // means the button stays hidden, zero impact on shards that don't opt in.
        $data['OPTIONS']['ugcTrackShareEnabled'] = (bool) ($properties['ugc_track_share_enabled'] ?? false);
        $data['OPTIONS']['showFeaturesInViewport'] = (bool) ($properties['show_features_in_viewport'] ?? false);
        $data['OPTIONS']['minZoomFeaturesInViewport'] = (int) ($properties['min_zoom_features_in_viewport'] ?? 10);
        $data['OPTIONS']['maxZoomFeaturesInViewport'] = (int) ($properties['max_zoom_features_in_viewport'] ?? 12);

        return $data;
    }

    private function config_section_tables(): array
    {
        $data = [];
        if (in_array($this->app->api, ['elbrus'])) {
            // TABLES section
            $data['TABLES']['details']['showGpxDownload'] = (bool) $this->prop('table_details_show_gpx_download');
            $data['TABLES']['details']['showKmlDownload'] = (bool) $this->prop('table_details_show_kml_download');
            $data['TABLES']['details']['showRelatedPoi'] = (bool) $this->prop('table_details_show_related_poi');
            $data['TABLES']['details']['hide_duration:forward'] = ! $this->prop('table_details_show_duration_forward', true);
            $data['TABLES']['details']['hide_duration:backward'] = ! $this->prop('table_details_show_duration_backward', true);
            $data['TABLES']['details']['hide_distance'] = ! $this->prop('table_details_show_distance', true);
            $data['TABLES']['details']['hide_ascent'] = ! $this->prop('table_details_show_ascent', true);
            $data['TABLES']['details']['hide_descent'] = ! $this->prop('table_details_show_descent', true);
            $data['TABLES']['details']['hide_ele:max'] = ! $this->prop('table_details_show_ele_max', true);
            $data['TABLES']['details']['hide_ele:min'] = ! $this->prop('table_details_show_ele_min', true);
            $data['TABLES']['details']['hide_ele:from'] = ! $this->prop('table_details_show_ele_from', true);
            $data['TABLES']['details']['hide_ele:to'] = ! $this->prop('table_details_show_ele_to', true);
            $data['TABLES']['details']['hide_scale'] = ! $this->prop('table_details_show_scale', true);
            $data['TABLES']['details']['hide_cai_scale'] = ! $this->prop('table_details_show_cai_scale', true);
            $data['TABLES']['details']['hide_mtb_scale'] = ! $this->prop('table_details_show_mtb_scale', true);
            $data['TABLES']['details']['hide_ref'] = ! $this->prop('table_details_show_ref', true);
            $data['TABLES']['details']['hide_surface'] = ! $this->prop('table_details_show_surface', true);
            $data['TABLES']['details']['showGeojsonDownload'] = (bool) $this->prop('table_details_show_geojson_download');
            $data['TABLES']['details']['showShapefileDownload'] = (bool) $this->prop('table_details_show_shapefile_download');
        }

        return $data;
    }

    private function config_section_routing(): array
    {
        $data = [];
        if (in_array($this->app->api, ['elbrus'])) {
            // ROUTING section — via setProp(), non un assegnamento diretto: senza,
            // un'app senza properties->enable_routing (es. mai toccata dal nuovo campo Nova)
            // emette "enable": null invece di omettere la chiave, esattamente la
            // manifestazione che questo ticket elimina per ogni altro campo (vedi criterio
            // ! is_null() nel docblock di setProp()).
            $routing = [];
            $this->setProp($routing, 'enable_routing', 'enable');
            if ($routing !== []) {
                $data['ROUTING'] = $routing;
            }
        }

        return $data;
    }

    private function config_section_report(): array
    {
        $data = [];
        if (in_array($this->app->api, ['elbrus'])) {
            // REPORT SECION
            $data['REPORTS'] = $this->_getReportSection();
        }

        return $data;
    }

    private function config_section_geolocation(): array
    {
        $data = [];
        if (in_array($this->app->api, ['elbrus'])) {
            // GEOLOCATION SECTION
            $data['GEOLOCATION']['record']['enable'] = (bool) $this->app->geolocation_record_enable;
            $data['GEOLOCATION']['record']['export'] = true;
            $data['GEOLOCATION']['record']['uploadUrl'] = 'https://geohub.webmapp.it/api/usergenerateddata/store';
        } else {
            if ((bool) $this->app->geolocation_record_enable) {
                $data['GEOLOCATION']['record']['enable'] = (bool) $this->app->geolocation_record_enable;
            }
        }
        // oc:8742: parametri del calcolo dei dati tecnici, perché l'app calcoli le tracce non
        // ancora sincronizzate con le stesse regole del server.
        if (isset($data['GEOLOCATION']['record'])) {
            $stats = UgcTrackStatsService::make();
            $cleanup = UgcTrackCleanupService::make();
            $data['GEOLOCATION']['record']['stats'] = [
                'max_accuracy' => $cleanup->maxAccuracyMeters(),
                'max_deviation' => $cleanup->maxDeviationMeters(),
                'max_speed_percentile' => $stats->maxSpeedPercentile(),
                'moving_min_speed' => $stats->movingMinSpeedKmh(),
            ];
        }
        if ($this->app->gps_accuracy_default) {
            $data['GEOLOCATION']['gps_accuracy_default'] = $this->app->gps_accuracy_default;
        }

        return $data;
    }

    private function config_section_auth(): array
    {
        $data = [];

        if ($this->app->auth_show_at_startup) {
            $data['AUTH']['enable'] = true;
            $data['AUTH']['showAtStartup'] = true;
        } else {
            $data['AUTH']['enable'] = false;
        }
        if ($this->app->webapp_auth_show_at_startup) {
            $data['AUTH']['webappEnable'] = true;
        }

        return $data;
    }

    private function config_section_offline(): array
    {
        $data = [];
        // OFFLINE section. Eccezione deliberata al criterio trasversale ! is_null(): questi 3
        // campi sono sempre emessi via cast (bool), mai omessi via setProp(). Nessun consumer
        // frontend noto in wm-core per l'intera sezione OFFLINE (oc:8488), quindi "chiave
        // assente" vs "false esplicito" non fa differenza a valle — non convertire senza
        // aggiornare anche il test che si aspetta forceAuth => false quando non configurato.
        $data['OFFLINE']['enable'] = (bool) $this->prop('offline_enable');
        $data['OFFLINE']['forceAuth'] = (bool) $this->prop('offline_force_auth');
        $data['OFFLINE']['tracksOnPayment'] = (bool) $this->prop('tracks_on_payment');

        return $data;
    }

    private function _getReportSection()
    {
        $json_string = <<<'EOT'
         {
            "enable": true,
            "url": "https://geohub.webmapp.it/api/usergenerateddata/store",
            "items": [
            {
            "title": "Crea un nuovo waypoint",
            "success": "Waypoint creato con successo",
            "url": "https://geohub.webmapp.it/api/usergenerateddata/store",
            "type": "geohub",
            "fields": [
            {
            "label": "Nome",
            "name": "title",
            "mandatory": true,
            "type": "text",
            "placeholder": "Scrivi qua il nome del waypoint"
            },
            {
            "label": "Descrizione",
            "name": "description",
            "mandatory": true,
            "type": "textarea",
            "placeholder": "Descrivi brevemente il waypoint"
            },
            {
            "label": "Foto",
            "name": "gallery",
            "mandatory": false,
            "type": "gallery",
            "limit": 5,
            "placeholder": "Aggiungi qualche foto descrittiva del waypoint"
            }
            ]
            }
            ]
            }
        EOT;

        return json_decode($json_string, true);
    }
}
