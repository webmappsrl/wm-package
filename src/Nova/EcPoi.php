<?php

namespace Wm\WmPackage\Nova;

use Kongulov\NovaTabTranslatable\NovaTabTranslatable;
use Laravel\Nova\Actions\Action;
use Laravel\Nova\Fields\BelongsToMany;
use Laravel\Nova\Fields\Boolean;
use Laravel\Nova\Fields\KeyValue;
use Laravel\Nova\Fields\MorphMany;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Tabs\Tab;
use Marshmallow\Tiptap\Tiptap;
use Wm\WmPackage\Nova\Actions\DownloadEcPoiAction;
use Wm\WmPackage\Nova\Actions\ExecuteEcPoiDataChainAction;
use Wm\WmPackage\Nova\Actions\GeneratePrintPdfAction;
use Wm\WmPackage\Nova\Actions\ImportEcPoiFromOsm;
use Wm\WmPackage\Nova\Actions\TranslateModelAction;
use Wm\WmPackage\Nova\Actions\UploadPoiFile;
use Wm\WmPackage\Nova\Fields\PropertiesPanel;
use Wm\WmPackage\Nova\Filters\EcPoiRegionFilter;
use Wm\WmPackage\Nova\Filters\GlobalEcPoiFilter;
use Wm\WmPackage\Nova\Traits\HasConfigDetailPanel;
use Wm\WmPackage\Nova\Traits\PointResourceTrait;
use Wm\WmPackage\Services\RolesAndPermissionsService;

class EcPoi extends AbstractEcResource
{
    use HasConfigDetailPanel;
    use PointResourceTrait {
        fields as protected fieldsTrait;
    }

    public static function label(): string
    {
        return __('Poi');
    }

    public static function singularLabel(): string
    {
        return __('EC Poi');
    }

    public static $model = \Wm\WmPackage\Models\EcPoi::class;

    public static $title = 'name';

    public function title()
    {
        return $this->getTranslation('name', 'it') ?: $this->id;
    }

    public function fields(NovaRequest $request): array
    {
        return [
            ...$this->fieldsTrait($request),
            Boolean::make(__('Show image on map'), 'properties->show_image_on_map')
                ->nullable()
                ->readonly(fn ($request) => $this->resource->getMedia()->isEmpty())
                ->help(__('Show the feature image on the track map instead of the category icon. Only has effect if the POI has an image.'))
                ->showOnIndex(),
            // Le tassonomie del modello unico, sopra i Blocchi Dettaglio: valgono per ogni
            // shard, quindi la sezione la compone il package e lo shard la eredita (oc:8910).
            ...$this->taxonomySectionFields(),
            $this->configDetailPanel(),
            // Niente pannello di attach per `taxonomyPoiTypes`: la relazione si governa dalla
            // sezione «Tassonomie» qui sopra, e due controlli sulla stessa relazione nella
            // stessa pagina confondono chi la usa — su uno shard la rimozione era stata fatta
            // come override locale, quindi ogni altro consumer vedeva il doppione (oc:8951).
            PropertiesPanel::makeWithModel(__('Converted from UGC'), 'properties->ugc', $this, false),
            PropertiesPanel::makeWithModel('Form', 'properties->form', $this, false),
            BelongsToMany::make('EcTracks', 'ecTracks', EcTrack::class),
            Boolean::make(__('Global'), 'global')
                ->default(true)
                ->help(__('Indicates if the POI is global and visible always on the map')),
            Tab::group(__('Details'), [
                Tab::make(__('Info'), $this->getInfoTabFields()),
            ]),
            // Le segnalazioni che hanno scelto questo POI (oc:9129, R6).
            MorphMany::make(__('Reports'), 'reports', Report::class)
                ->collapsedByDefault(),
        ];
    }

    public function getInfoTabFields(): array
    {
        return [
            NovaTabTranslatable::make([
                Tiptap::make(__('Description'), 'properties->description')
                    ->buttons($this->tiptapButtons())
                    ->headingLevels([2, 3, 4]),
            ]),
            Text::make(__('Contact email'), 'properties->contact_email'),
            Text::make(__('Contact phone'), 'properties->contact_phone'),
            Text::make(__('Opening hours'), 'properties->opening_hours'),
            Text::make(__('Locality'), 'properties->addr_locality'),
            Text::make(__('House number'), 'properties->addr_housenumber'),
            KeyValue::make(__('Related URL'), 'properties->related_url'),
            Text::make(__('Complete address'), 'properties->addr_complete'),
            Text::make(__('QR Code'), 'deep_link_qr_code', function () {
                return $this->app?->renderDeepLinkQrCodeHtml('poi', $this->id);
            })
                ->asHtml()
                ->onlyOnDetail()
                ->canSee(fn () => optional($this->resource->app)->isNativeAppDeepLinkEnabled() ?? false),
        ];
    }

    /**
     * Azioni disponibili sul resource EcPoi.
     *
     * @return array<int, Action>
     */
    public function actions(NovaRequest $request): array
    {
        $superAdminOnly = fn (NovaRequest $req) => RolesAndPermissionsService::allows($req);

        return [
            new ExecuteEcPoiDataChainAction,
            new DownloadEcPoiAction,
            (new UploadPoiFile)->standalone(),
            new TranslateModelAction,
            (new ImportEcPoiFromOsm)
                ->canSee($superAdminOnly)
                ->canRun($superAdminOnly),
            new GeneratePrintPdfAction(static::$model),
        ];
    }

    /**
     * Filtri disponibili sul resource EcPoi.
     */
    public function filters(NovaRequest $request): array
    {
        return [
            ...parent::filters($request),
            new GlobalEcPoiFilter,
            new EcPoiRegionFilter,
        ];
    }
}
