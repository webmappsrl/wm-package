<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Services\Report\ReportFormRules;

function reportForm(): array
{
    return [
        'id' => 'report',
        'fields' => [
            ['name' => 'ec_track', 'type' => 'reportable', 'model' => 'ec_track', 'required' => false],
            ['name' => 'nickname', 'type' => 'text', 'required' => true],
            ['name' => 'email', 'type' => 'email', 'required' => false],
            ['name' => 'kind', 'type' => 'select', 'required' => false, 'values' => [['value' => 'a'], ['value' => 'b']]],
            ['name' => 'description', 'type' => 'textarea', 'required' => false],
            ['name' => 'files', 'type' => 'file', 'required' => false],
        ],
    ];
}

function reportValidator(App $app, array $input)
{
    return Validator::make($input, ReportFormRules::for($app, reportForm()));
}

it('accepts valid content', function () {
    $app = App::factory()->createQuietly();
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $app->id]);

    $v = reportValidator($app, [
        'data' => ['nickname' => 'mario', 'email' => 'a@b.it', 'kind' => 'a', 'ec_track' => $track->id, 'description' => 'x'],
        'files' => ['files' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->createWithContent('t.gpx', '<?xml version="1.0"?><gpx version="1.1"/>')]],
    ]);

    expect($v->fails())->toBeFalse($v->errors()->toJson());
});

it('rejects a missing required field', function () {
    $v = reportValidator(App::factory()->createQuietly(), ['data' => ['email' => 'a@b.it']]);

    expect($v->errors()->keys())->toContain('data.nickname');
});

it('rejects a select value outside the list', function () {
    $v = reportValidator(App::factory()->createQuietly(), ['data' => ['nickname' => 'm', 'kind' => 'z']]);

    expect($v->errors()->keys())->toContain('data.kind');
});

it('rejects a reportable ec track of another app', function () {
    $app = App::factory()->createQuietly();
    $other = App::factory()->createQuietly();
    $track = EcTrack::factory()->createQuietly(['osmid' => null, 'app_id' => $other->id]);

    $v = reportValidator($app, ['data' => ['nickname' => 'm', 'ec_track' => $track->id]]);

    expect($v->errors()->keys())->toContain('data.ec_track');
});

it('rejects an unexpected key in data', function () {
    $v = reportValidator(App::factory()->createQuietly(), ['data' => ['nickname' => 'm', 'foo' => 'bar']]);

    expect($v->errors()->keys())->toContain('data.foo');
});

it('rejects an svg file', function () {
    $v = reportValidator(App::factory()->createQuietly(), [
        'data' => ['nickname' => 'm'],
        'files' => ['files' => [UploadedFile::fake()->create('a.svg', 10, 'image/svg+xml')]],
    ]);

    expect($v->errors()->keys())->toContain('files.files.0');
});

it('rejects more than five files', function () {
    $files = array_map(fn ($i) => UploadedFile::fake()->image("$i.jpg"), range(1, 6));

    $v = reportValidator(App::factory()->createQuietly(), ['data' => ['nickname' => 'm'], 'files' => ['files' => $files]]);

    expect($v->errors()->keys())->toContain('files.files');
});

it('rejects a file over 20 MB', function () {
    $v = reportValidator(App::factory()->createQuietly(), [
        'data' => ['nickname' => 'm'],
        'files' => ['files' => [UploadedFile::fake()->create('a.pdf', 21 * 1024)]],
    ]);

    expect($v->errors()->keys())->toContain('files.files.0');
});

function reportFileErrors(UploadedFile $file): array
{
    $v = reportValidator(App::factory()->createQuietly(), ['data' => ['nickname' => 'm'], 'files' => ['files' => [$file]]]);

    return $v->errors()->keys();
}

it('rejects html content renamed to jpg', function () {
    $file = UploadedFile::fake()->createWithContent('a.jpg', '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>');

    expect(reportFileErrors($file))->toContain('files.files.0');
});

it('rejects svg content renamed to png', function () {
    $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    expect(reportFileErrors(UploadedFile::fake()->createWithContent('a.png', $svg)))->toContain('files.files.0');
});

it('accepts a real png', function () {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

    expect(reportFileErrors(UploadedFile::fake()->createWithContent('a.png', $png)))->toBe([]);
});

it('accepts a gpx file', function () {
    $gpx = '<?xml version="1.0"?><gpx version="1.1" creator="t"><trk><trkseg><trkpt lat="1" lon="1"/></trkseg></trk></gpx>';

    expect(reportFileErrors(UploadedFile::fake()->createWithContent('t.gpx', $gpx)))->toBe([]);
});

function reportPdf(string $name, int $kb = 1): UploadedFile
{
    // contenuto reale: finfo rifiuta i file vuoti (application/x-empty)
    return UploadedFile::fake()->createWithContent($name, '%PDF-1.4 '.str_repeat('a', $kb * 1024));
}

function reportLimitErrors(array $fileField, array $files): array
{
    $form = ['id' => 'report', 'fields' => [['name' => 'files', 'type' => 'file', 'required' => false, ...$fileField]]];
    $v = Validator::make(['files' => ['files' => $files]], ReportFormRules::for(App::factory()->createQuietly(), $form));

    return $v->errors()->keys();
}

it('rejects a png when the field accepts only pdf', function () {
    expect(reportLimitErrors(['accept' => ['pdf']], [UploadedFile::fake()->image('a.png')]))->toContain('files.files.0');
    expect(reportLimitErrors(['accept' => ['pdf']], [reportPdf('a.pdf')]))->toBe([]);
});

it('rejects two files when the field allows one', function () {
    $files = [reportPdf('a.pdf'), reportPdf('b.pdf')];

    expect(reportLimitErrors(['max_files' => 1], $files))->toContain('files.files');
});

it('rejects a 2 KB file when the field allows 1 KB', function () {
    expect(reportLimitErrors(['max_size_kb' => 1], [reportPdf('a.pdf', 2)]))->toContain('files.files.0');
});

it('falls back to the config limits when the field declares none', function () {
    expect(reportLimitErrors([], [reportPdf('a.pdf', 2), UploadedFile::fake()->image('b.png')]))->toBe([]);
    expect(reportLimitErrors([], [UploadedFile::fake()->create('a.pdf', 21 * 1024)]))->toContain('files.files.0');
});

it('rejects a real png uploaded as pdf when the field accepts only pdf', function () {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

    expect(reportLimitErrors(['accept' => ['pdf']], [UploadedFile::fake()->createWithContent('a.pdf', $png)]))->toContain('files.files.0');
});

it('lets a config lowered after the schema was saved win over the stored limits', function () {
    config(['wm-package.reports.max_files' => 1, 'wm-package.reports.max_file_kb' => 1, 'wm-package.reports.allowed_extensions' => ['pdf']]);
    $field = ['accept' => ['pdf', 'png'], 'max_files' => 3, 'max_size_kb' => 50];

    expect(reportLimitErrors($field, [reportPdf('a.pdf'), reportPdf('b.pdf')]))->toContain('files.files');
    expect(reportLimitErrors($field, [reportPdf('a.pdf', 2)]))->toContain('files.files.0');
    expect(reportLimitErrors($field, [UploadedFile::fake()->image('a.png')]))->toContain('files.files.0');
});
