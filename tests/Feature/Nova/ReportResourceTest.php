<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Laravel\Nova\Events\ServingNova;
use Laravel\Nova\Fields\Boolean;
use Laravel\Nova\Fields\HasMany;
use Laravel\Nova\Fields\MorphMany;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Menu\MenuItem;
use Laravel\Nova\Menu\MenuSection;
use Laravel\Nova\Nova;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Nova\AbstractUserResource;
use Wm\WmPackage\Nova\EcPoi as EcPoiResource;
use Wm\WmPackage\Nova\EcTrack as EcTrackResource;
use Wm\WmPackage\Nova\Filters\ReportAppFilter;
use Wm\WmPackage\Nova\Filters\ReportEcTrackFilter;
use Wm\WmPackage\Nova\Filters\ReportFormFilter;
use Wm\WmPackage\Nova\Report as ReportResource;
use Wm\WmPackage\Policies\ReportPolicy;
use Wm\WmPackage\Services\Report\ReportService;
use Wm\WmPackage\Services\RolesAndPermissionsService;

/**
 * Segnalazioni in Nova (oc:9129, R6 e R9): sola lettura, cancellazione solo
 * per l'Administrator con i suoi allegati, filtri per App e sentiero, liste
 * nelle detail view di utente e sentiero, voce nel menu UGC.
 */
class ReportResourceTestUserResource extends AbstractUserResource
{
    public static $model = User::class;
}

/**
 * Un modello delle tracce diverso da quello di default, come HikingRoute su osm2cai2: il suo
 * tipo polimorfico è `App\Models\ReportResourceTestTrack`.
 */
class ReportResourceTestTrack extends EcTrack
{
    protected $table = 'ec_tracks';
}

beforeEach(function () {
    Storage::fake(config('media-library.disk_name'));
    RolesAndPermissionsService::seedDatabase();
    Nova::auth(fn () => true);
    Nova::resources([ReportResource::class]);
});

function reportUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function reportSchema(): array
{
    return [
        'id' => 'report',
        'label' => ['it' => 'Segnalazione'],
        'fields' => [
            ['name' => 'ec_track', 'type' => 'reportable', 'model' => 'ec_track', 'label' => ['it' => 'Nome del sentiero']],
            ['name' => 'email', 'type' => 'email', 'label' => ['it' => 'La tua email']],
            ['name' => 'description', 'type' => 'textarea', 'label' => ['en' => 'Your report']],
            ['name' => 'files', 'type' => 'file', 'label' => ['it' => 'File']],
        ],
    ];
}

function reportWithAttachment(array $attributes = []): Report
{
    $report = Report::factory()->create(array_merge([
        'form_schema' => reportSchema(),
        'data' => ['email' => 'mario@example.com', 'description' => '<b>albero</b> caduto'],
    ], $attributes));

    $report->addMedia(UploadedFile::fake()->create('foto.pdf', 10, 'application/pdf'))
        ->withCustomProperties(['field' => 'files'])
        ->toMediaCollection('default');

    return $report->fresh();
}

it('denies create and update to everyone, Administrator included', function (string $role) {
    $policy = new ReportPolicy;
    $user = reportUser($role);
    $report = Report::factory()->create();

    expect($policy->create($user))->toBeFalse()
        ->and($policy->update($user, $report))->toBeFalse()
        ->and(Gate::forUser($user)->allows('create', Report::class))->toBeFalse()
        ->and(Gate::forUser($user)->allows('update', $report))->toBeFalse();
})->with(['Administrator', 'Validator', 'Editor']);

it('allows delete only to the Administrator', function () {
    $report = Report::factory()->create();

    expect(Gate::forUser(reportUser('Administrator'))->allows('delete', $report))->toBeTrue()
        ->and(Gate::forUser(reportUser('Editor'))->allows('delete', $report))->toBeFalse()
        ->and(Gate::forUser(reportUser('Validator'))->allows('delete', $report))->toBeFalse()
        ->and(Gate::forUser(reportUser('Contributor'))->allows('delete', $report))->toBeFalse();
});

function reportApp(bool $enabled, ?User $owner = null): App
{
    return App::factory()->createQuietly(array_filter([
        'user_id' => $owner?->id,
        'properties' => ['reports_enabled' => $enabled],
    ], fn ($value) => $value !== null));
}

function visibleReportIds(User $user): array
{
    test()->actingAs($user);
    $request = NovaRequest::create('/nova-api/reports', 'GET');

    return ReportResource::indexQuery($request, Report::query())->orderBy('id')->pluck('id')->all();
}

it('hides the reports from the Administrator when no app has them enabled', function () {
    $admin = reportUser('Administrator');
    reportApp(false);

    expect(Gate::forUser($admin)->allows('viewAny', Report::class))->toBeFalse();
});

it('lets the Administrator view every report once an app has them enabled', function () {
    $admin = reportUser('Administrator');
    $enabled = reportApp(true);
    $disabled = reportApp(false);
    $first = Report::factory()->create(['app_id' => $enabled->id]);
    $second = Report::factory()->create(['app_id' => $disabled->id]);

    expect(Gate::forUser($admin)->allows('viewAny', Report::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('view', $second))->toBeTrue()
        ->and(visibleReportIds($admin))->toBe([$first->id, $second->id]);
});

it('finds the apps with reports enabled as saved by the Nova Boolean field', function () {
    $app = reportApp(false);
    // lo stesso campo del tab frontend di App, riempito come in un salvataggio di Nova
    $request = NovaRequest::create('/nova-api/apps/'.$app->id, 'PUT', ['properties->reports_enabled' => '1']);
    Boolean::make('Reports enabled', 'properties->reports_enabled')->fill($request, $app);
    $app->saveQuietly();

    expect(App::query()->where('properties->reports_enabled', true)->pluck('id')->all())->toBe([$app->id])
        ->and(Gate::forUser(reportUser('Administrator'))->allows('viewAny', Report::class))->toBeTrue();
});

it('lets an Editor view only the reports of their own apps with reports enabled', function () {
    $editor = reportUser('Editor');
    $ownEnabled = reportApp(true, $editor);
    $ownDisabled = reportApp(false, $editor);
    $other = reportApp(true);

    $visible = Report::factory()->create(['app_id' => $ownEnabled->id]);
    $fromDisabled = Report::factory()->create(['app_id' => $ownDisabled->id]);
    $fromOther = Report::factory()->create(['app_id' => $other->id]);

    $gate = Gate::forUser($editor->fresh());

    expect($gate->allows('viewAny', Report::class))->toBeTrue()
        ->and($gate->allows('view', $visible))->toBeTrue()
        ->and($gate->allows('view', $fromDisabled))->toBeFalse()
        ->and($gate->allows('view', $fromOther))->toBeFalse()
        ->and(visibleReportIds($editor->fresh()))->toBe([$visible->id]);
});

it('hides the reports from an Editor whose own apps have them disabled', function () {
    $editor = reportUser('Editor');
    $own = reportApp(false, $editor);
    reportApp(true);
    $report = Report::factory()->create(['app_id' => $own->id]);

    $gate = Gate::forUser($editor->fresh());

    expect($gate->allows('viewAny', Report::class))->toBeFalse()
        ->and($gate->allows('view', $report))->toBeFalse()
        ->and(visibleReportIds($editor->fresh()))->toBe([]);
});

it('hides the reports from Validator and Contributor', function (string $role) {
    $user = reportUser($role);
    $report = Report::factory()->create();

    expect(Gate::forUser($user)->allows('viewAny', Report::class))->toBeFalse()
        ->and(Gate::forUser($user)->allows('view', $report))->toBeFalse()
        ->and(visibleReportIds($user))->toBe([]);
})->with(['Validator', 'Contributor']);

it('deletes the attachments when an Administrator deletes the report from Nova', function () {
    $report = reportWithAttachment();
    $media = $report->getFirstMedia('default');
    $disk = Storage::disk(config('media-library.disk_name'));

    $disk->assertExists($media->getPathRelativeToRoot());

    $this->actingAs(reportUser('Administrator'))
        ->deleteJson('/nova-api/reports?resources[]='.$report->id)
        ->assertOk();

    expect(Report::find($report->id))->toBeNull();
    $disk->assertMissing($media->getPathRelativeToRoot());
});

it('refuses the delete to an Editor from Nova', function () {
    $editor = reportUser('Editor');
    $app = reportApp(true, $editor);
    $report = reportWithAttachment(['app_id' => $app->id]);

    $this->actingAs($editor->fresh())
        ->deleteJson('/nova-api/reports?resources[]='.$report->id);

    expect(Report::find($report->id))->not->toBeNull();
});

it('shows app, track, user, email, content, schema, attachments and date on the detail view', function () {
    $this->actingAs(reportUser('Administrator'));
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'name' => ['it' => 'Sentiero dei pini']]);
    $report = reportWithAttachment([
        'reportable_type' => $track->getMorphClass(),
        'reportable_id' => $track->id,
        'data' => ['ec_track' => $track->id, 'email' => 'mario@example.com', 'description' => '<b>albero</b> caduto'],
    ]);

    $request = NovaRequest::create('/nova-api/reports/'.$report->id, 'GET');
    $fields = (new ReportResource($report))->detailFields($request);

    $attributes = $fields->map(fn ($field) => $field->attribute)->all();
    expect($attributes)->toContain('app', 'reportable', 'user', 'data', 'form_schema', 'created_at', 'email', 'content');

    $content = $fields->firstWhere('attribute', 'content')->value;
    $media = $report->getFirstMedia('default');

    expect($content)
        ->toContain('Nome del sentiero')
        ->toContain('Sentiero dei pini')
        ->toContain('Your report')
        ->toContain('&lt;b&gt;albero&lt;/b&gt; caduto')
        ->not->toContain('<b>albero</b>')
        ->toContain(e($media->getUrl()))
        ->toContain('foto.pdf');

    expect($fields->firstWhere('attribute', 'email')->value)->toBe('mario@example.com')
        ->and($fields->firstWhere('attribute', 'reportable')->value)->toContain('Sentiero dei pini');
});

it('shows a dash for the reported content once the track is deleted', function () {
    $this->actingAs(reportUser('Administrator'));
    $track = EcTrack::factory()->createQuietly(['osmid' => null]);
    $report = Report::factory()->create(['reportable_type' => $track->getMorphClass(), 'reportable_id' => $track->id]);

    $track->delete();

    expect(ReportResource::renderReportable($report->fresh()))->toBe('—');
});

it('offers no create or update in Nova', function () {
    $request = NovaRequest::create('/nova-api/reports', 'GET');
    $this->actingAs(reportUser('Administrator'));

    expect(ReportResource::authorizedToCreate($request))->toBeFalse()
        ->and((new ReportResource(Report::factory()->create()))->authorizedToUpdate($request))->toBeFalse();
});

it('filters reports by app and by track', function () {
    $admin = reportUser('Administrator');
    $this->actingAs($admin);
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'name' => ['it' => 'Sentiero dei pini']]);
    $withTrack = Report::factory()->create(['reportable_type' => $track->getMorphClass(), 'reportable_id' => $track->id]);
    $other = Report::factory()->create();
    $request = NovaRequest::create('/nova-api/reports', 'GET');
    $request->setUserResolver(fn () => $admin);

    $byApp = (new ReportAppFilter)->apply($request, Report::query(), $other->app_id)->pluck('id')->all();
    $byTrack = (new ReportEcTrackFilter)->apply($request, Report::query(), $track->id)->pluck('id')->all();

    expect($byApp)->toBe([$other->id])
        ->and($byTrack)->toBe([$withTrack->id])
        ->and((new ReportEcTrackFilter)->options($request))->toBe(["Sentiero dei pini (#{$track->id})" => $track->id]);
});

it('offers to an Editor only their apps and trails with reports enabled in the filters', function () {
    $editor = reportUser('Editor');
    $ownEnabled = reportApp(true, $editor);
    $ownDisabled = reportApp(false, $editor);
    $mine = EcTrack::factory()->createQuietly(['osmid' => null, 'name' => ['it' => 'Mio']]);
    $notMine = EcTrack::factory()->createQuietly(['osmid' => null, 'name' => ['it' => 'Altro']]);
    Report::factory()->create(['app_id' => $ownEnabled->id, 'reportable_type' => $mine->getMorphClass(), 'reportable_id' => $mine->id]);
    Report::factory()->create(['app_id' => $ownDisabled->id, 'reportable_type' => $notMine->getMorphClass(), 'reportable_id' => $notMine->id]);
    Report::factory()->create(['reportable_type' => $notMine->getMorphClass(), 'reportable_id' => $notMine->id]);

    $request = NovaRequest::create('/nova-api/reports', 'GET');
    $request->setUserResolver(fn () => $editor->fresh());

    expect((new ReportAppFilter)->options($request))->toBe([$ownEnabled->name => $ownEnabled->id])
        ->and((new ReportEcTrackFilter)->options($request))->toBe(["Mio (#{$mine->id})" => $mine->id]);
});

it('offers nothing to a Validator in the filters', function () {
    $validator = reportUser('Validator');
    $track = EcTrack::factory()->createQuietly(['osmid' => null]);
    Report::factory()->create(['reportable_type' => $track->getMorphClass(), 'reportable_id' => $track->id]);

    $request = NovaRequest::create('/nova-api/reports', 'GET');
    $request->setUserResolver(fn () => $validator);

    expect((new ReportAppFilter)->options($request))->toBe([])
        ->and((new ReportEcTrackFilter)->options($request))->toBe([]);
});

it('lists the reports on the detail view of the user and of the track', function () {
    $this->actingAs(reportUser('Administrator'));
    $request = NovaRequest::create('/', 'GET');

    $userFields = collect((new ReportResourceTestUserResource(User::factory()->create()))->fields($request));
    $trackFields = collect((new EcTrackResource(EcTrack::factory()->createQuietly(['osmid' => null])))->fields($request));

    $poiFields = collect((new EcPoiResource(EcPoi::factory()->createQuietly(['osmid' => null])))->fields($request));

    $isReports = fn ($field) => $field instanceof HasMany && $field->attribute === 'reports';
    $isMorphReports = fn ($field) => $field instanceof MorphMany && $field->attribute === 'reports';

    expect($userFields->first($isReports))->not->toBeNull()
        ->and($trackFields->first($isMorphReports))->not->toBeNull()
        ->and($poiFields->first($isMorphReports))->not->toBeNull();
});

it('adds the reports to the UGC section of the menu, after the shard POI and tracks', function () {
    $this->actingAs(reportUser('Administrator'));
    Nova::$mainMenuCallback = fn (Request $request) => [MenuSection::make('UGC', [
        MenuItem::link('UGC POI', '/resources/ugc-pois'),
        MenuItem::link('UGC Tracks', '/resources/ugc-tracks'),
    ])];

    ServingNova::dispatch(app(), Request::create('/'));
    $menu = call_user_func(Nova::$mainMenuCallback, Request::create('/'));

    $ugc = collect($menu)->first(fn ($section) => $section instanceof MenuSection && (string) $section->name === 'UGC');

    expect($ugc)->not->toBeNull();
    $labels = collect($ugc->items)->map(fn ($item) => (string) $item->name)->all();
    expect($labels)->toBe(['UGC POI', 'UGC Tracks', ReportResource::label()]);
});

it('saves and filters with the same type when ec_track_model changes at runtime', function () {
    $admin = reportUser('Administrator');
    config(['wm-package.ec_track_model' => ReportResourceTestTrack::class]);
    $app = reportApp(true);
    $track = ReportResourceTestTrack::query()->findOrFail(
        EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id, 'name' => ['it' => 'Pini']])->id
    );
    $form = ['id' => 'report', 'fields' => [['name' => 'trail', 'type' => 'reportable', 'model' => 'ec_track']]];

    $report = app(ReportService::class)->store($app, $form, ['trail' => $track->id], [], null);

    $request = NovaRequest::create('/nova-api/reports', 'GET');
    $request->setUserResolver(fn () => $admin);

    expect($report->reportable_type)->toBe('App\\Models\\ReportResourceTestTrack')
        ->and((new ReportEcTrackFilter)->apply($request, Report::query(), $track->id)->pluck('id')->all())->toBe([$report->id])
        ->and((new ReportEcTrackFilter)->options($request))->toBe(["Pini (#{$track->id})" => $track->id]);
});

/**
 * Una segnalazione di un form, con la label nell'istantanea dello schema.
 */
function reportOfForm(string $formId, ?array $label, array $attributes = []): Report
{
    return Report::factory()->create([
        'form_id' => $formId,
        'form_schema' => array_filter(['id' => $formId, 'label' => $label, 'fields' => []], fn ($value) => $value !== null),
        ...$attributes,
    ]);
}

function reportIndexRequest(User $user): NovaRequest
{
    test()->actingAs($user);
    $request = NovaRequest::create('/nova-api/reports', 'GET');
    $request->setUserResolver(fn () => $user);

    return $request;
}

/**
 * @return array{0: bool, 1: bool} se l'index mostra la colonna «Form» e se c'è il filtro
 */
function formColumnAndFilter(NovaRequest $request, Report $report): array
{
    $resource = new ReportResource($report);
    $column = $resource->indexFields($request)->contains(fn ($field) => $field->attribute === 'form_id');
    $filter = collect($resource->filters($request))->contains(fn ($filter) => $filter instanceof ReportFormFilter);

    return [$column, $filter];
}

it('hides the form column and filter with a single form', function () {
    $report = reportOfForm('trails', ['it' => 'Sentieri']);
    reportOfForm('trails', ['it' => 'Sentieri']);
    $request = reportIndexRequest(reportUser('Administrator'));

    expect(formColumnAndFilter($request, $report))->toBe([false, false]);

    // nella detail view il campo resta, con la label tradotta
    $detail = (new ReportResource($report))->detailFields($request)->firstWhere('attribute', 'form_id');
    expect($detail?->value)->toBe('Sentieri');
});

it('shows the form column and filter with two forms', function () {
    $report = reportOfForm('trails', ['it' => 'Sentieri', 'en' => 'Trails']);
    reportOfForm('walks', ['it' => 'Cammini']);
    $request = reportIndexRequest(reportUser('Administrator'));

    expect(formColumnAndFilter($request, $report))->toBe([true, true]);

    app()->setLocale('en');
    $column = (new ReportResource($report))->indexFields($request)->firstWhere('attribute', 'form_id');
    expect($column->value)->toBe('Trails');
});

it('filters by form and labels the options from the latest schema, falling back to the form id', function () {
    reportOfForm('trails', ['it' => 'Vecchia label']);
    $trail = reportOfForm('trails', ['it' => 'Sentieri']);
    $walk = reportOfForm('walks', null);
    $request = reportIndexRequest(reportUser('Administrator'));

    expect((new ReportFormFilter)->options($request))->toBe(['Sentieri' => 'trails', 'walks' => 'walks'])
        ->and((new ReportFormFilter)->apply($request, Report::query(), 'walks')->pluck('id')->all())->toBe([$walk->id])
        ->and((new ReportFormFilter)->apply($request, Report::query(), 'trails')->orderBy('id')->pluck('id')->last())->toBe($trail->id);
});

it('adds the form id to two forms with the same label', function () {
    reportOfForm('trails', ['it' => 'Segnalazione']);
    reportOfForm('walks', ['it' => 'Segnalazione']);
    $request = reportIndexRequest(reportUser('Administrator'));

    expect((new ReportFormFilter)->options($request))->toBe(['Segnalazione (trails)' => 'trails', 'Segnalazione (walks)' => 'walks']);
});

it('offers to an Editor only the forms of their apps and counts only those', function () {
    $editor = reportUser('Editor');
    $own = reportApp(true, $editor);
    $report = reportOfForm('trails', ['it' => 'Sentieri'], ['app_id' => $own->id]);
    reportOfForm('walks', ['it' => 'Cammini']);
    $request = reportIndexRequest($editor->fresh());

    expect((new ReportFormFilter)->options($request))->toBe(['Sentieri' => 'trails'])
        ->and(formColumnAndFilter($request, $report))->toBe([false, false]);

    reportOfForm('routes', ['it' => 'Itinerari'], ['app_id' => $own->id]);
    $request = reportIndexRequest($editor->fresh());

    expect((new ReportFormFilter)->options($request))->toBe(['Itinerari' => 'routes', 'Sentieri' => 'trails'])
        ->and(formColumnAndFilter($request, $report))->toBe([true, true]);
});

it('counts the forms once per request', function () {
    reportOfForm('trails', ['it' => 'Sentieri']);
    reportOfForm('walks', ['it' => 'Cammini']);
    $request = reportIndexRequest(reportUser('Administrator'));
    ReportFormFilter::isUseful($request);

    DB::enableQueryLog();
    foreach (Report::all() as $report) {
        (new ReportResource($report))->indexFields($request);
    }
    $formQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'max(id)'));
    DB::disableQueryLog();

    expect($formQueries)->toHaveCount(0);
});
