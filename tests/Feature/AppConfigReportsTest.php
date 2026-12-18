<?php

declare(strict_types=1);

use Wm\WmPackage\Models\App;
use Wm\WmPackage\Services\Models\App\AppConfigService;

$schema = [[
    'id' => 'report',
    'label' => ['it' => 'Segnalazione'],
    'fields' => [['name' => 'description', 'type' => 'textarea', 'required' => false, 'label' => ['it' => 'Testo']]],
]];

it('exposes reports_enabled false and no report_form when the switch is off', function () use ($schema) {
    $app = App::factory()->createQuietly([
        'properties' => [],
        'report_form' => json_encode($schema),
    ]);

    $config = (new AppConfigService($app))->config();

    expect($config['OPTIONS']['reports_enabled'])->toBeFalse()
        ->and($config['APP'])->not->toHaveKey('reports_enabled')
        ->and($config['APP'])->not->toHaveKey('report_form')
        ->and($app->reportsEnabled())->toBeFalse();
});

it('exposes reports_enabled and report_form when on with a schema', function () use ($schema) {
    $app = App::factory()->createQuietly([
        'properties' => ['reports_enabled' => true],
        'report_form' => json_encode($schema),
    ]);

    $config = (new AppConfigService($app))->config();

    expect($config['OPTIONS']['reports_enabled'])->toBeTrue()
        ->and($config['APP']['report_form'])->toBe($schema)
        ->and($app->reportForm('report'))->toBe($schema[0])
        ->and($app->reportForm('other'))->toBeNull();
});

it('omits report_form when on but the schema is empty', function () {
    $app = App::factory()->createQuietly(['properties' => ['reports_enabled' => true]]);

    $config = (new AppConfigService($app))->config();

    expect($config['OPTIONS']['reports_enabled'])->toBeTrue()
        ->and($config['APP'])->not->toHaveKey('report_form')
        ->and($app->reportForm('report'))->toBeNull();
});

it('exposes the file limits declared by a file field in report_form', function () {
    $schema = [[
        'id' => 'report',
        'label' => ['it' => 'Segnalazione'],
        'fields' => [['name' => 'files', 'type' => 'file', 'accept' => ['pdf'], 'max_files' => 2, 'max_size_kb' => 512]],
    ]];
    $app = App::factory()->createQuietly(['properties' => ['reports_enabled' => true], 'report_form' => json_encode($schema)]);

    $field = (new AppConfigService($app))->config()['APP']['report_form'][0]['fields'][0];

    expect($field['accept'])->toBe(['pdf'])->and($field['max_files'])->toBe(2)->and($field['max_size_kb'])->toBe(512);
});

it('exposes the filter declared by a reportable field in report_form', function () {
    $filter = ['taxonomy' => 'route-type', 'terms' => ['route-type-trail']];
    $schema = [[
        'id' => 'report',
        'label' => ['it' => 'Segnalazione'],
        'fields' => [['name' => 'track', 'type' => 'reportable', 'model' => 'ec_track', 'filter' => $filter]],
    ]];
    $app = App::factory()->createQuietly(['properties' => ['reports_enabled' => true], 'report_form' => json_encode($schema)]);

    $field = (new AppConfigService($app))->config()['APP']['report_form'][0]['fields'][0];

    expect($field['filter'])->toBe($filter);
});
