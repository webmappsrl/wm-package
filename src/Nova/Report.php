<?php

namespace Wm\WmPackage\Nova;

use App\Nova\User;
use Ebess\AdvancedNovaMediaLibrary\Fields\Files;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Laravel\Nova\Fields\BelongsTo;
use Laravel\Nova\Fields\Code;
use Laravel\Nova\Fields\DateTime;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Nova;
use Laravel\Nova\Resource;
use Wm\WmPackage\Models\Report as ReportModel;
use Wm\WmPackage\Models\User as UserModel;
use Wm\WmPackage\Nova\Filters\ReportAppFilter;
use Wm\WmPackage\Nova\Filters\ReportEcTrackFilter;
use Wm\WmPackage\Nova\Filters\ReportFormFilter;
use Wm\WmPackage\Policies\ReportPolicy;

/**
 * Segnalazioni inviate dal form dell'App (oc:9129, R6 e R9).
 *
 * In sola lettura: create e update li nega ReportPolicy a tutti, e solo
 * l'Administrator cancella. La cancellazione di Nova passa dal modello
 * (`$model->delete()` in ResourceDestroyController), quindi il media library
 * toglie anche gli allegati.
 *
 * La Resource la registra il package stesso, servendo Nova, e la mette in
 * coda alla sezione di menu `UGC`, dopo POI e tracce (WmPackageServiceProvider):
 * gli shard non devono dichiararla. Se lo shard ha una propria
 * `App\Nova\Report`, il package non registra né questa né la voce di menu.
 *
 * @property ReportModel $resource
 */
class Report extends Resource
{
    public static $model = ReportModel::class;

    /**
     * @var array<int, string>
     */
    public static $search = ['id'];

    /**
     * Le relazioni lette dall'index: senza, una query per riga.
     *
     * @var array<int, string>
     */
    public static $with = ['app', 'reportable', 'user'];

    public static function label(): string
    {
        return __('Reports');
    }

    public static function singularLabel(): string
    {
        return __('User report');
    }

    public function title(): string
    {
        return '#'.$this->resource->id;
    }

    /**
     * Le segnalazioni delle App che ReportPolicy concede all'utente: tutte per
     * l'Administrator (se almeno un'App le ha accese), quelle delle sue App
     * accese per l'Editor, nessuna per gli altri. Vale anche per le liste
     * nelle detail view di utente e sentiero.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public static function indexQuery(NovaRequest $request, $query)
    {
        $user = Auth::user();

        if (! $user instanceof UserModel) {
            return $query->whereRaw('1 = 0');
        }

        $appIds = ReportPolicy::readableAppIds($user);

        return $appIds === null ? $query : $query->whereIn('app_id', $appIds);
    }

    /**
     * @return array<int, Field>
     */
    public function fields(NovaRequest $request): array
    {
        $userResource = static::userResource();

        return array_values(array_filter([
            ID::make()->sortable(),
            BelongsTo::make(__('App'), 'app', static::shardResource('App', App::class)),
            // Nell'index solo con almeno due form distinti fra le segnalazioni visibili: con uno
            // solo la colonna ripeterebbe lo stesso valore. Nella detail view resta sempre: costa
            // niente, e dice da quale form arriva la segnalazione anche quando oggi ce n'è uno solo.
            Text::make(__('Form'), 'form_id', fn ($value, $report) => static::formLabel($report))
                ->showOnIndex(fn () => ReportFormFilter::isUseful($request))
                ->showOnDetail(),
            // in sola lettura e non MorphTo: il tipo salvato (`App\Models\EcTrack`) si risolve con
            // la morphMap nel modello del package, che su uno shard non ha una Resource registrata
            Text::make(__('Reported content'), 'reportable', fn ($value, $report) => static::renderReportable($report))
                ->asHtml(),
            $userResource !== null ? BelongsTo::make(__('User'), 'user', $userResource)->nullable() : null,
            Text::make(__('Email'), 'email', fn ($value, $report) => data_get($report->data, 'email')),
            DateTime::make(__('Sent at'), 'created_at')->sortable(),
            Text::make(__('Report content'), 'content', fn ($value, $report) => static::renderContent($report))
                ->asHtml()
                ->onlyOnDetail(),
            Files::make(__('Attachments'), 'default')->onlyOnDetail(),
            Code::make(__('Submitted data'), 'data')->json()->onlyOnDetail(),
            Code::make(__('Form schema'), 'form_schema')->json()->onlyOnDetail(),
        ]));
    }

    public function filters(NovaRequest $request): array
    {
        return array_values(array_filter([
            new ReportAppFilter,
            new ReportEcTrackFilter,
            // come la colonna: con un solo form il filtro non distingue niente
            ReportFormFilter::isUseful($request) ? new ReportFormFilter : null,
        ]));
    }

    /**
     * Il nome del form da cui arriva la segnalazione: la `label` tradotta dell'istantanea
     * `form_schema`, o il `form_id` se la label manca.
     */
    public static function formLabel(ReportModel $report): string
    {
        return static::localized(data_get($report->form_schema, 'label')) ?? (string) $report->form_id;
    }

    /**
     * Il contenuto leggibile: per ogni campo dello schema usato, l'etichetta e
     * il valore inviato. Il contenuto segnalato si apre in Nova, gli allegati del campo si
     * aprono dal loro URL. Ogni valore arriva dall'App, quindi passa da `e()`.
     */
    public static function renderContent(ReportModel $report): string
    {
        $fields = data_get($report->form_schema, 'fields', []);
        $data = (array) $report->data;
        $rows = [];

        foreach (is_array($fields) ? $fields : [] as $field) {
            $name = (string) ($field['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $label = static::localized($field['label'] ?? null) ?? $name;
            $value = match ($field['type'] ?? null) {
                'reportable' => static::renderReportableValue($report, $data[$name] ?? null),
                'file' => static::renderAttachments($report, $name),
                'checkbox' => e(($data[$name] ?? false) === true ? __('Yes') : __('No')),
                default => static::renderValue($data[$name] ?? null),
            };

            $rows[] = '<dt class="font-bold">'.e($label).'</dt><dd class="mb-3">'.$value.'</dd>';
        }

        return $rows === [] ? '—' : '<dl>'.implode('', $rows).'</dl>';
    }

    /**
     * Il testo di un valore tradotto (`{"it": …, "en": …}`): la lingua
     * corrente, poi l'italiano, poi la prima disponibile. Una stringa resta
     * com'è.
     */
    public static function localized(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value !== '' ? $value : null;
        }

        if (! is_array($value)) {
            return null;
        }

        foreach ([app()->getLocale(), 'it'] as $locale) {
            if (is_string($value[$locale] ?? null) && $value[$locale] !== '') {
                return $value[$locale];
            }
        }

        foreach ($value as $text) {
            if (is_string($text) && $text !== '') {
                return $text;
            }
        }

        return null;
    }

    protected static function renderValue(mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '—';
        }

        $text = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);

        return nl2br(e($text));
    }

    /**
     * Il valore di un campo `reportable` nel contenuto: il collegamento al
     * contenuto se è ancora quello salvato, altrimenti solo l'id inviato.
     */
    protected static function renderReportableValue(ReportModel $report, mixed $value): string
    {
        if (blank($value)) {
            return '—';
        }

        $model = $report->reportable;

        if (! $model instanceof Model || (int) $model->getKey() !== (int) $value) {
            return e('#'.(is_scalar($value) ? (string) $value : ''));
        }

        return static::renderReportable($report);
    }

    /**
     * Il contenuto segnalato: tipo (etichetta della sua Resource) e nome, con il
     * link alla scheda se la Resource c'è. Un riferimento azzerato (contenuto
     * cancellato) o mai dato mostra un trattino.
     */
    public static function renderReportable(ReportModel $report): string
    {
        $model = $report->reportable;

        if (! $model instanceof Model) {
            return '—';
        }

        $id = (int) $model->getKey();
        $resource = static::shardResource(class_basename($model), 'Wm\\WmPackage\\Nova\\'.class_basename($model));
        $resource = is_subclass_of($resource, \Laravel\Nova\Resource::class) ? $resource : null;
        $type = $resource !== null ? (string) $resource::singularLabel() : class_basename($model);
        $translations = is_callable([$model, 'getTranslations']) ? call_user_func([$model, 'getTranslations'], 'name') : $model->getAttribute('name');
        $text = $type.': '.(static::localized($translations) ?? '#'.$id);

        if ($resource === null) {
            return e($text);
        }

        $url = Nova::path().'/resources/'.$resource::uriKey().'/'.$id;

        return '<a class="link-default" href="'.e($url).'">'.e($text).'</a>';
    }

    /**
     * Gli allegati arrivati con un campo `file`: la custom property `field`
     * del media dice da quale campo vengono.
     */
    protected static function renderAttachments(ReportModel $report, string $field): string
    {
        $links = $report->getMedia('default')
            ->filter(fn ($media) => $media->getCustomProperty('field') === $field)
            ->map(fn ($media) => '<a class="link-default" target="_blank" rel="noopener" href="'
                .e($media->getUrl()).'">'.e($media->file_name).'</a>')
            ->all();

        return $links === [] ? '—' : implode('<br>', $links);
    }

    /**
     * La Resource dello shard, se c'è, altrimenti quella del package: i link
     * delle relazioni puntano a quella registrata dallo shard.
     *
     * @param  class-string  $fallback
     * @return class-string
     */
    protected static function shardResource(string $name, string $fallback): string
    {
        $class = 'App\\Nova\\'.$name;

        return class_exists($class) ? $class : $fallback;
    }

    /**
     * La Resource dell'utente: il package non ne ha una concreta
     * (AbstractUserResource è astratta), quindi senza quella dello shard la
     * relazione non si mostra.
     *
     * @return class-string|null
     */
    protected static function userResource(): ?string
    {
        return class_exists(User::class) ? User::class : null;
    }
}
