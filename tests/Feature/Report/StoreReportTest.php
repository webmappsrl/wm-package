<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcPoi;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Services\Report\ReportService;

const STORE_REPORT_TOKEN = 'test-client-token';

/**
 * Lo schema delle segnalazioni usato nei test: quello di forestas, ridotto.
 */
function storeReportSchema(): array
{
    return [[
        'id' => 'report',
        'label' => ['it' => 'Segnalazione'],
        'fields' => [
            ['name' => 'ec_track', 'type' => 'reportable', 'model' => 'ec_track', 'required' => false],
            ['name' => 'nickname', 'type' => 'text', 'required' => false],
            ['name' => 'email', 'type' => 'email', 'required' => false],
            ['name' => 'description', 'type' => 'textarea', 'required' => false],
            ['name' => 'files', 'type' => 'file', 'required' => false],
        ],
    ]];
}

function storeReportApp(bool $enabled = true): App
{
    return App::factory()->createQuietly([
        'properties' => ['reports_enabled' => $enabled],
        'report_form' => json_encode(storeReportSchema()),
    ]);
}

function storeReportUrl(App $app): string
{
    return "/api/app/{$app->id}/reports";
}

beforeEach(function () {
    // nessun allegato deve uscire verso S3: si finge il disco dei media
    Storage::fake(config('media-library.disk_name'));
    config(['wm-package.reports.client_token' => STORE_REPORT_TOKEN]);
    config(['jwt.secret' => str_repeat('s', 64)]);
});

it('stores a report sent with the client token', function () {
    $app = storeReportApp();
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);

    $response = $this->withToken(STORE_REPORT_TOKEN)->post(storeReportUrl($app), [
        'form_id' => 'report',
        'data' => ['nickname' => 'mario', 'ec_track' => $track->id, 'description' => 'fallen tree'],
    ], ['Accept' => 'application/json']);

    $response->assertCreated();
    $report = Report::findOrFail($response->json('id'));
    expect($report->app_id)->toBe($app->id)
        ->and($report->form_id)->toBe('report')
        ->and($report->reportable_type)->toBe($track->getMorphClass())
        ->and($report->reportable_id)->toBe($track->id)
        ->and($report->reportable->is($track))->toBeTrue()
        ->and($report->user_id)->toBeNull()
        ->and($report->data['description'])->toBe('fallen tree')
        ->and($report->form_schema)->toEqual(storeReportSchema()[0]);
});

it('accepts a valid jwt on a shard without client token', function () {
    config(['wm-package.reports.client_token' => null]);
    $app = storeReportApp();
    // il claim `prv` del JWT e' l'hash della classe del modello del provider: deve coincidere
    config(['auth.providers.users.model' => User::class]);
    $user = User::factory()->create();
    $token = auth('api')->login($user);
    // nessun utente gia' in memoria: la richiesta deve risolverlo dal token
    auth()->forgetGuards();

    $response = $this->withToken($token)->postJson(storeReportUrl($app), [
        'form_id' => 'report',
        'data' => ['description' => 'x'],
    ]);

    $response->assertCreated();
    expect(Report::find($response->json('id'))->user_id)->toBe($user->id);
});

it('rejects a request without credentials', function () {
    $this->postJson(storeReportUrl(storeReportApp()), ['form_id' => 'report'])->assertUnauthorized();
});

it('rejects a wrong token without jwt', function () {
    $this->withToken('wrong-token')->postJson(storeReportUrl(storeReportApp()), ['form_id' => 'report'])
        ->assertUnauthorized();
});

it('rejects a wrong token on a shard without client token', function () {
    config(['wm-package.reports.client_token' => '']);

    $this->withToken('')->postJson(storeReportUrl(storeReportApp()), ['form_id' => 'report'])
        ->assertUnauthorized();
});

it('returns 404 when reports are disabled on the app', function () {
    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl(storeReportApp(false)), ['form_id' => 'report'])
        ->assertNotFound();
});

it('returns 404 without form id when reports are disabled on the app', function () {
    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl(storeReportApp(false)), [])
        ->assertNotFound();
});

it('treats as disabled a reports_enabled that is not the boolean true', function (mixed $value) {
    $app = App::factory()->createQuietly([
        'properties' => ['reports_enabled' => $value],
        'report_form' => json_encode(storeReportSchema()),
    ]);

    expect($app->fresh()->reportsEnabled())->toBeFalse();
    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), ['form_id' => 'report'])
        ->assertNotFound();
})->with(['string one' => ['1'], 'integer one' => [1], 'string true' => ['true']]);

it('returns 404 for an app id that is not a number', function () {
    $this->withToken(STORE_REPORT_TOKEN)->postJson('/api/app/abc/reports', ['form_id' => 'report'])
        ->assertNotFound();
});

it('returns 404 when the app has no schema', function () {
    $app = App::factory()->createQuietly(['properties' => ['reports_enabled' => true], 'report_form' => null]);

    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), ['form_id' => 'report'])
        ->assertNotFound();
});

it('returns 404 for an unknown form id', function () {
    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl(storeReportApp()), ['form_id' => 'unknown'])
        ->assertNotFound();
});

it('returns 422 without form id', function () {
    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl(storeReportApp()), [])
        ->assertUnprocessable()->assertJsonValidationErrors('form_id');
});

it('returns 422 with the wrong field and saves nothing', function () {
    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl(storeReportApp()), [
        'form_id' => 'report',
        'data' => ['email' => 'non-una-email', 'foo' => 'bar'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['data.email', 'data.foo']);

    expect(Report::count())->toBe(0);
});

it('links the report to the user with the same email, lowercasing it', function () {
    $user = User::factory()->create(['email' => 'mario@example.it']);

    $response = $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl(storeReportApp()), [
        'form_id' => 'report',
        'data' => ['email' => 'Mario@Example.it'],
    ])->assertCreated();

    $report = Report::find($response->json('id'));
    expect($report->user_id)->toBe($user->id)
        ->and($report->data['email'])->toBe('mario@example.it');
});

it('leaves the report without user for an unknown email and creates no user', function () {
    $app = storeReportApp();
    $users = User::count();

    $response = $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'report',
        'data' => ['email' => 'nobody@example.it'],
    ])->assertCreated();

    expect(Report::find($response->json('id'))->user_id)->toBeNull()
        ->and(User::count())->toBe($users);
});

it('keeps the old form schema after the app schema changes', function () {
    $app = storeReportApp();

    $response = $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'report',
        'data' => ['nickname' => 'mario'],
    ])->assertCreated();

    $app->report_form = json_encode([['id' => 'report', 'fields' => [['name' => 'other', 'type' => 'text']]]]);
    $app->saveQuietly();

    expect(Report::find($response->json('id'))->form_schema)->toEqual(storeReportSchema()[0]);
});

it('stores two attachments with safe names, content type and field', function () {
    $response = $this->withToken(STORE_REPORT_TOKEN)->post(storeReportUrl(storeReportApp()), [
        'form_id' => 'report',
        'files' => ['files' => [
            UploadedFile::fake()->image('../../Foto Sentiero.JPG'),
            UploadedFile::fake()->createWithContent('traccia.gpx', '<?xml version="1.0"?><gpx version="1.1"/>'),
        ]],
    ], ['Accept' => 'application/json']);

    $response->assertCreated();
    $media = Report::find($response->json('id'))->getMedia('default')->sortBy('id')->values();

    expect($media)->toHaveCount(2)
        ->and($media[0]->file_name)->toBe('foto-sentiero.jpg')
        ->and($media[0]->getCustomProperty('field'))->toBe('files')
        ->and($media[0]->getCustomHeaders()['ContentType'])->toBe('image/jpeg')
        ->and($media[1]->file_name)->toBe('traccia.gpx')
        ->and($media[1]->getCustomHeaders()['ContentType'])->toBe('application/gpx+xml')
        ->and($media[1]->mime_type)->toBe('application/gpx+xml');
    Storage::disk(config('media-library.disk_name'))->assertExists($media[0]->getPathRelativeToRoot());
});

it('throttles after thirty requests per minute', function () {
    $app = storeReportApp();

    for ($i = 0; $i < 30; $i++) {
        $this->postJson(storeReportUrl($app), ['form_id' => 'report'])->assertUnauthorized();
    }

    $this->postJson(storeReportUrl($app), ['form_id' => 'report'])->assertStatus(429);
});

it('links reports without user to a user by email', function () {
    // l'utente nasce prima: l'observer di creazione non ha segnalazioni da legare
    $user = User::factory()->create(['email' => 'Luigi@Example.it']);
    $mine = Report::factory()->create(['data' => ['email' => 'luigi@example.it']]);
    $other = Report::factory()->create(['data' => ['email' => 'other@example.it']]);
    $mine->update(['user_id' => null]);

    $count = app(ReportService::class)->linkUsersByEmail($user);

    expect($count)->toBe(1)
        ->and($mine->fresh()->user_id)->toBe($user->id)
        ->and($other->fresh()->user_id)->toBeNull();
});

it('never sets an author on the attachment, neither the app owner nor the known user', function () {
    $owner = User::factory()->create();
    $app = App::factory()->createQuietly([
        'user_id' => $owner->id,
        'properties' => ['reports_enabled' => true],
        'report_form' => json_encode(storeReportSchema()),
    ]);
    $known = User::factory()->create(['email' => 'known@example.it']);

    $send = fn (array $data) => $this->withToken(STORE_REPORT_TOKEN)->post(storeReportUrl($app), [
        'form_id' => 'report',
        'data' => $data,
        'files' => ['files' => [UploadedFile::fake()->image('a.jpg')]],
    ], ['Accept' => 'application/json'])->assertCreated()->json('id');

    $anonymous = Report::find($send([]))->getFirstMedia('default');
    $linked = Report::find($send(['email' => 'known@example.it']))->getFirstMedia('default');

    // l'autore sta su reports.user_id: sul media la FK cancellerebbe gli allegati con l'utente
    expect($anonymous->fresh()->user_id)->toBeNull()
        ->and($linked->fresh()->user_id)->toBeNull()
        ->and($linked->model->user_id)->toBe($known->id);
});

it('leaves the attachment without author also with the jwt user', function () {
    config(['auth.providers.users.model' => User::class]);
    $user = User::factory()->create();
    $token = auth('api')->login($user);
    auth()->forgetGuards();

    $id = $this->withToken($token)->post(storeReportUrl(storeReportApp()), [
        'form_id' => 'report',
        'files' => ['files' => [UploadedFile::fake()->image('a.jpg')]],
    ], ['Accept' => 'application/json'])->assertCreated()->json('id');

    expect(Report::find($id)->getFirstMedia('default')->fresh()->user_id)->toBeNull()
        ->and(Report::find($id)->user_id)->toBe($user->id);
});

it('hides report attachments from the public media route', function () {
    $id = $this->withToken(STORE_REPORT_TOKEN)->post(storeReportUrl(storeReportApp()), [
        'form_id' => 'report',
        'files' => ['files' => [UploadedFile::fake()->image('a.jpg')]],
    ], ['Accept' => 'application/json'])->assertCreated()->json('id');

    $media = Report::find($id)->getFirstMedia('default');

    $this->getJson(route('default.api.media.geojson', $media->id))->assertNotFound();
});

it('rejects more than five files in total across file fields', function () {
    $app = App::factory()->createQuietly([
        'properties' => ['reports_enabled' => true],
        'report_form' => json_encode([[
            'id' => 'report',
            'fields' => [
                ['name' => 'photos', 'type' => 'file', 'required' => false],
                ['name' => 'tracks', 'type' => 'file', 'required' => false],
            ],
        ]]),
    ]);
    $three = fn (string $prefix) => array_map(fn ($i) => UploadedFile::fake()->image("$prefix$i.jpg"), range(1, 3));

    $this->withToken(STORE_REPORT_TOKEN)->post(storeReportUrl($app), [
        'form_id' => 'report',
        'files' => ['photos' => $three('p'), 'tracks' => $three('t')],
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('files');

    expect(Report::count())->toBe(0);
});

/**
 * Un'App con un form che riferisce un POI invece di una traccia.
 */
function storeReportPoiApp(): App
{
    return App::factory()->createQuietly([
        'properties' => ['reports_enabled' => true],
        'report_form' => json_encode([[
            'id' => 'poi-report',
            'fields' => [
                ['name' => 'poi', 'type' => 'reportable', 'model' => 'ec_poi', 'required' => false],
                ['name' => 'description', 'type' => 'textarea', 'required' => false],
            ],
        ]]),
    ]);
}

it('stores type and id of the poi chosen in an ec_poi reportable field', function () {
    $app = storeReportPoiApp();
    $poi = EcPoi::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);

    $id = $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'poi-report',
        'data' => ['poi' => $poi->id, 'description' => 'closed'],
    ])->assertCreated()->json('id');

    $report = Report::findOrFail($id);
    expect($report->reportable_type)->toBe($poi->getMorphClass())
        ->and($report->reportable_id)->toBe($poi->id)
        ->and($report->reportable)->toBeInstanceOf(EcPoi::class);
});

it('returns 422 for a poi of another app', function () {
    $app = storeReportPoiApp();
    $poi = EcPoi::factory()->createQuietly(['osmid' => null, 'app_id' => App::factory()->createQuietly()->id]);

    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'poi-report',
        'data' => ['poi' => $poi->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('data.poi');

    expect(Report::count())->toBe(0);
});

it('leaves type and id null without a value in the reportable field', function () {
    $id = $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl(storeReportApp()), [
        'form_id' => 'report',
        'data' => ['description' => 'x'],
    ])->assertCreated()->json('id');

    $report = Report::findOrFail($id);
    expect($report->reportable_type)->toBeNull()
        ->and($report->reportable_id)->toBeNull();
});

/**
 * Un'App con il consenso privacy obbligatorio e una spunta facoltativa.
 */
function storeReportCheckboxApp(): App
{
    return App::factory()->createQuietly([
        'properties' => ['reports_enabled' => true],
        'report_form' => json_encode([[
            'id' => 'consent',
            'fields' => [
                ['name' => 'description', 'type' => 'textarea', 'required' => false],
                ['name' => 'privacy', 'type' => 'checkbox', 'required' => true, 'url' => 'https://example.org/privacy'],
                ['name' => 'newsletter', 'type' => 'checkbox', 'required' => false],
            ],
        ]]),
    ]);
}

it('returns 422 without the tick on a required checkbox', function () {
    $app = storeReportCheckboxApp();

    foreach ([[], ['privacy' => '0'], ['privacy' => 'off']] as $data) {
        $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
            'form_id' => 'consent',
            'data' => $data + ['description' => 'x'],
        ])->assertUnprocessable()->assertJsonValidationErrors('data.privacy');
    }

    expect(Report::count())->toBe(0);
});

it('stores the ticked checkbox as true and the missing optional one as false', function () {
    $app = storeReportCheckboxApp();

    foreach (['1', 'true', 'on'] as $tick) {
        $id = $this->withToken(STORE_REPORT_TOKEN)->post(storeReportUrl($app), [
            'form_id' => 'consent',
            'data' => ['privacy' => $tick],
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $data = Report::findOrFail($id)->data;
        expect($data['privacy'])->toBeTrue()
            ->and($data['newsletter'])->toBeFalse();
    }
});

it('rejects a value that is neither a tick nor its absence on an optional checkbox', function () {
    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl(storeReportCheckboxApp()), [
        'form_id' => 'consent',
        'data' => ['privacy' => '1', 'newsletter' => 'maybe'],
    ])->assertUnprocessable()->assertJsonValidationErrors('data.newsletter');
});

/**
 * Un'App con un campo reportable limitato da `filter`.
 */
function storeReportFilterApp(array $filter): App
{
    return App::factory()->createQuietly([
        'properties' => ['reports_enabled' => true],
        'report_form' => json_encode([[
            'id' => 'trail-report',
            'fields' => [
                ['name' => 'track', 'type' => 'reportable', 'model' => 'ec_track', 'required' => false, 'filter' => $filter],
                ['name' => 'description', 'type' => 'textarea', 'required' => false],
            ],
        ]]),
    ]);
}

/**
 * La famiglia `route-type` con i termini `route-type-trail` e `route-type-itinerary`.
 *
 * @return array<string, TaxonomyTerm>
 */
function storeReportRouteTypes(): array
{
    $family = TaxonomyTerm::create(['identifier' => 'route-type', 'name' => ['it' => 'Tipo di percorso']]);

    return collect(['trail', 'itinerary'])->mapWithKeys(fn (string $term) => [$term => TaxonomyTerm::create([
        'identifier' => 'route-type-'.$term,
        'parent_id' => $family->id,
        'name' => ['it' => $term],
    ])])->all();
}

it('accepts a track that has one of the terms of the filter', function () {
    $terms = storeReportRouteTypes();
    $app = storeReportFilterApp(['taxonomy' => 'route-type', 'terms' => ['route-type-trail']]);
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);
    $track->taxonomyTerms()->attach($terms['trail']->id);

    $id = $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'trail-report',
        'data' => ['track' => $track->id],
    ])->assertCreated()->json('id');

    expect(Report::findOrFail($id)->reportable_id)->toBe($track->id);
});

it('returns 422 for a track without any of the terms of the filter', function () {
    $terms = storeReportRouteTypes();
    $app = storeReportFilterApp(['taxonomy' => 'route-type', 'terms' => ['route-type-trail']]);
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);
    $track->taxonomyTerms()->attach($terms['itinerary']->id);
    $bare = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);

    foreach ([$track, $bare] as $candidate) {
        $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
            'form_id' => 'trail-report',
            'data' => ['track' => $candidate->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('data.track');
    }

    expect(Report::count())->toBe(0);
});

it('accepts a track with an allowed activity and rejects one with another activity', function () {
    $hiking = TaxonomyActivity::create(['name' => ['it' => 'Hiking']]);
    $trekking = TaxonomyActivity::create(['name' => ['it' => 'Trekking']]);
    $cycling = TaxonomyActivity::create(['name' => ['it' => 'Cycling']]);
    $app = storeReportFilterApp(['taxonomy' => 'activities', 'terms' => [$hiking->identifier, $trekking->identifier]]);
    $allowed = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);
    $allowed->taxonomyActivities()->attach($trekking->id);
    $other = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);
    $other->taxonomyActivities()->attach($cycling->id);

    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'trail-report',
        'data' => ['track' => $allowed->id],
    ])->assertCreated();

    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'trail-report',
        'data' => ['track' => $other->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('data.track');

    expect(Report::count())->toBe(1);
});

it('accepts a report without a value in a filtered reportable field', function () {
    storeReportRouteTypes();
    $app = storeReportFilterApp(['taxonomy' => 'route-type', 'terms' => ['route-type-trail']]);

    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'trail-report',
        'data' => ['description' => 'x'],
    ])->assertCreated();
});

it('gives only the exists error for a missing track in a filtered field', function () {
    storeReportRouteTypes();
    $app = storeReportFilterApp(['taxonomy' => 'route-type', 'terms' => ['route-type-trail']]);

    $errors = $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'trail-report',
        'data' => ['track' => 999999],
    ])->assertUnprocessable()->json('errors')['data.track'];

    expect($errors)->toHaveCount(1)->and($errors[0])->toBe(__('validation.exists', ['attribute' => 'data.track']));
});

it('rejects any value when the filter no longer resolves after the schema was saved', function () {
    // lo schema è salvato con createQuietly senza la famiglia: come se fosse stata cancellata dopo
    $app = storeReportFilterApp(['taxonomy' => 'route-type', 'terms' => ['route-type-trail']]);
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);

    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'trail-report',
        'data' => ['track' => $track->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['data.track' => __('validation.prohibited', ['attribute' => 'data.track'])]);

    expect(Report::count())->toBe(0);
});

it('rejects any value when a family with the same name makes a saved legacy filter ambiguous', function () {
    $hiking = TaxonomyActivity::create(['name' => ['it' => 'Hiking']]);
    $app = storeReportFilterApp(['taxonomy' => 'activities', 'terms' => [$hiking->identifier]]);
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);
    $track->taxonomyActivities()->attach($hiking->id);
    TaxonomyTerm::create(['identifier' => 'activities', 'name' => ['it' => 'Attività']]);

    $this->withToken(STORE_REPORT_TOKEN)->postJson(storeReportUrl($app), [
        'form_id' => 'trail-report',
        'data' => ['track' => $track->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['data.track' => __('validation.prohibited', ['attribute' => 'data.track'])]);
});
