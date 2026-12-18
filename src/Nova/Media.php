<?php

namespace Wm\WmPackage\Nova;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Laravel\Nova\Fields\Code;
use Laravel\Nova\Fields\MorphTo;
use Laravel\Nova\Fields\Number;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;
use Wm\WmPackage\Models\Media as MediaModel;
use Wm\WmPackage\Nova\Fields\ImageCredits;
use Wm\WmPackage\Nova\Traits\PointResourceTrait;

class Media extends AbstractGeometryResource
{
    use PointResourceTrait {
        fields as protected fieldsFromTrait;
    }

    public static $model = \Wm\WmPackage\Models\Media::class;

    public static function label(): string
    {
        return __('Media');
    }

    public static function singularLabel(): string
    {
        return __('Media');
    }

    /**
     * Ricerca della pagina «Media» (oc:9190): la stessa delle foto esistenti dei campi immagine
     * (`Media::scopeMatchingText()`: parole in nome, nome del file e didascalia, senza maiuscole), più
     * l'id, che la ricerca di Nova trovava già (`$search` = id, name).
     */
    protected static function applySearch(Builder $query, string $search): Builder
    {
        $search = trim($search);

        return $query->where(function (Builder $query) use ($search) {
            $query->where(fn (EloquentBuilder $query) => (new MediaModel)->scopeMatchingText($query, $search));
            if (ctype_digit($search)) {
                $query->orWhere($query->getModel()->getQualifiedKeyName(), (int) $search);
            }
        });
    }

    public function fields(NovaRequest $request): array
    {

        return [
            ...$this->fieldsFromTrait($request),
            MorphTo::make(__('Model'), 'model')
                ->types([
                    App::class,
                    EcPoi::class,
                    EcTrack::class,
                    Layer::class,
                    UgcPoi::class,
                    UgcTrack::class,
                ])
                ->searchable(),
            // Didascalia, autore e crediti, come nei campi immagine di tracce, POI e layer (oc:9190)
            ...ImageCredits::resourceFields(),
            Text::make('UUID', 'uuid'),
            Text::make('Collection Name', 'collection_name'),
            Text::make('Name', 'name'),
            Text::make('File Name', 'file_name'),
            Text::make('MIME Type', 'mime_type'),
            Text::make('Disk', 'disk'),
            Text::make('Conversions Disk', 'conversions_disk'),
            Number::make('Size', 'size'),
            Code::make('Manipulations', 'manipulations')->json()->rules('required', 'json'),
            Code::make('Generated Conversions', 'generated_conversions')->json()->rules('required', 'json'),
            Code::make('Responsive Images', 'responsive_images')->json()->rules('required', 'json'),
            Number::make('Order Column', 'order_column'),
        ];
    }
}
