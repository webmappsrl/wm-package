<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Models\TaxonomyActivity;
use Wm\WmPackage\Models\TaxonomyPoiType;
use Wm\WmPackage\Models\TaxonomyTerm;
use Wm\WmPackage\Rules\ReportFormSchema;

function reportFormFails(array|string $schema): bool
{
    $value = is_string($schema) ? $schema : json_encode($schema);

    return Validator::make(['report_form' => $value], ['report_form' => [new ReportFormSchema]])->fails();
}

function reportSchemaFixture(array $fields): array
{
    return [['id' => 'report', 'label' => ['it' => 'Segnalazione'], 'fields' => $fields]];
}

it('accepts the example schema', function () {
    $schema = reportSchemaFixture([
        ['name' => 'ec_track', 'type' => 'reportable', 'model' => 'ec_track', 'required' => false, 'label' => ['it' => 'Sentiero']],
        ['name' => 'municipality', 'type' => 'text', 'required' => false, 'label' => ['it' => 'Comune']],
        ['name' => 'email', 'type' => 'email', 'required' => false, 'label' => ['it' => 'Email']],
        ['name' => 'description', 'type' => 'textarea', 'required' => false, 'label' => ['it' => 'Testo']],
        ['name' => 'kind', 'type' => 'select', 'values' => [['value' => 'a', 'label' => ['it' => 'A']]], 'label' => ['it' => 'Tipo']],
        ['name' => 'files', 'type' => 'file', 'required' => false, 'label' => ['it' => 'File']],
    ]);

    expect(reportFormFails($schema))->toBeFalse();
});

it('accepts a schema without an email field', function () {
    expect(reportFormFails(reportSchemaFixture([['name' => 'description', 'type' => 'textarea']])))->toBeFalse();
});

it('rejects an email type field with a name other than email', function () {
    expect(reportFormFails(reportSchemaFixture([['name' => 'contact', 'type' => 'email']])))->toBeTrue();
});

it('rejects a field named email with a type other than email', function () {
    expect(reportFormFails(reportSchemaFixture([['name' => 'email', 'type' => 'text']])))->toBeTrue();
});

it('rejects a type outside the seven allowed', function () {
    expect(reportFormFails(reportSchemaFixture([['name' => 'n', 'type' => 'number']])))->toBeTrue();
});

it('rejects a select without values', function () {
    expect(reportFormFails(reportSchemaFixture([['name' => 'kind', 'type' => 'select']])))->toBeTrue();
});

it('rejects select values that are not a non-empty list of objects with a scalar value key', function (mixed $values) {
    expect(reportFormFails(reportSchemaFixture([['name' => 'kind', 'type' => 'select', 'values' => $values]])))->toBeTrue();
})->with([
    'plain strings' => [['frana', 'albero']],
    'empty list' => [[]],
    'object without value' => [[['label' => ['it' => 'Frana']]]],
    'array value' => [[['value' => ['frana'], 'label' => ['it' => 'Frana']]]],
    'null value' => [[['value' => null]]],
    'map instead of list' => [['a' => ['value' => 'frana']]],
    'string instead of list' => ['frana'],
]);

it('explains the expected select values in the error, in every language', function (string $locale, string $fragment) {
    app()->setLocale($locale);
    $validator = Validator::make(
        ['report_form' => json_encode(reportSchemaFixture([['name' => 'kind', 'type' => 'select', 'values' => ['frana']]]))],
        ['report_form' => [new ReportFormSchema]],
    );

    expect($validator->errors()->first('report_form'))->toContain($fragment)->toContain('kind');
})->with([
    ['en', 'each an object with a value key'],
    ['it', 'ognuno un oggetto con la chiave value'],
    ['fr', 'chacune un objet avec la clé value'],
    ['de', 'jeder ein Objekt mit dem Schlüssel value'],
    ['es', 'cada uno un objeto con la clave value'],
]);

it('rejects a form without id or fields and invalid json', function () {
    expect(reportFormFails([['label' => ['it' => 'x'], 'fields' => []]]))->toBeTrue();
    expect(reportFormFails([['id' => 'report']]))->toBeTrue();
    expect(reportFormFails('{not json'))->toBeTrue();
});

it('rejects a field name with characters outside letters, digits, hyphen and underscore', function () {
    expect(reportFormFails(reportSchemaFixture([['name' => 'a.b', 'type' => 'text']])))->toBeTrue();
    expect(reportFormFails(reportSchemaFixture([['name' => 'a b', 'type' => 'text']])))->toBeTrue();
    expect(reportFormFails(reportSchemaFixture([['name' => 'files[]', 'type' => 'file']])))->toBeTrue();
    expect(reportFormFails(reportSchemaFixture([['name' => 'trail_note-2', 'type' => 'text']])))->toBeFalse();
});

it('rejects the same field name twice in one form', function () {
    expect(reportFormFails(reportSchemaFixture([
        ['name' => 'note', 'type' => 'text'],
        ['name' => 'note', 'type' => 'textarea'],
    ])))->toBeTrue();
});

it('accepts a file field with valid accept, max_files and max_size_kb', function () {
    $field = ['name' => 'files', 'type' => 'file', 'accept' => ['pdf', 'png'], 'max_files' => 2, 'max_size_kb' => 1024];

    expect(reportFormFails(reportSchemaFixture([$field])))->toBeFalse();
});

it('rejects accept with an extension outside the config, empty, or not lowercase', function () {
    foreach ([['exe'], [], ['PDF'], 'pdf'] as $accept) {
        expect(reportFormFails(reportSchemaFixture([['name' => 'files', 'type' => 'file', 'accept' => $accept]])))->toBeTrue();
    }
});

it('rejects max_files below one, above the config ceiling or not an integer', function () {
    $ceiling = (int) config('wm-package.reports.max_files');

    foreach ([0, $ceiling + 1, '2', 1.5] as $max) {
        expect(reportFormFails(reportSchemaFixture([['name' => 'files', 'type' => 'file', 'max_files' => $max]])))->toBeTrue();
    }
});

it('rejects max_size_kb below one, above the config ceiling or not an integer', function () {
    $ceiling = (int) config('wm-package.reports.max_file_kb');

    foreach ([0, $ceiling + 1, '10'] as $max) {
        expect(reportFormFails(reportSchemaFixture([['name' => 'files', 'type' => 'file', 'max_size_kb' => $max]])))->toBeTrue();
    }
});

it('rejects file limit keys on a field that is not a file', function () {
    foreach (['accept' => ['pdf'], 'max_files' => 1, 'max_size_kb' => 10] as $key => $value) {
        expect(reportFormFails(reportSchemaFixture([['name' => 'note', 'type' => 'text', $key => $value]])))->toBeTrue();
    }
});

it('accepts a reportable field for each model of the config', function () {
    foreach (['ec_track', 'ec_poi'] as $model) {
        expect(reportFormFails(reportSchemaFixture([['name' => 'content', 'type' => 'reportable', 'model' => $model]])))->toBeFalse();
    }
});

it('rejects the old ec_track type', function () {
    expect(reportFormFails(reportSchemaFixture([['name' => 'ec_track', 'type' => 'ec_track']])))->toBeTrue();
});

it('rejects two reportable fields in one form', function () {
    expect(reportFormFails(reportSchemaFixture([
        ['name' => 'track', 'type' => 'reportable', 'model' => 'ec_track'],
        ['name' => 'poi', 'type' => 'reportable', 'model' => 'ec_poi'],
    ])))->toBeTrue();
});

it('accepts one reportable field in each of two forms', function () {
    $schema = [
        ['id' => 'a', 'fields' => [['name' => 'track', 'type' => 'reportable', 'model' => 'ec_track']]],
        ['id' => 'b', 'fields' => [['name' => 'poi', 'type' => 'reportable', 'model' => 'ec_poi']]],
    ];

    expect(reportFormFails($schema))->toBeFalse();
});

it('rejects a reportable field with an unknown or missing model, or a class name', function () {
    foreach ([['model' => 'layer'], [], ['model' => EcTrack::class], ['model' => ['ec_track']]] as $extra) {
        expect(reportFormFails(reportSchemaFixture([['name' => 'content', 'type' => 'reportable', ...$extra]])))->toBeTrue();
    }
});

it('rejects the model key on a field that is not reportable', function () {
    expect(reportFormFails(reportSchemaFixture([['name' => 'note', 'type' => 'text', 'model' => 'ec_track']])))->toBeTrue();
});

it('rejects an alias of the map whose class does not exist', function () {
    config(['wm-package.reports.reportable_models.ec_track' => 'App\\Models\\MissingTrack']);

    expect(reportFormFails(reportSchemaFixture([['name' => 'content', 'type' => 'reportable', 'model' => 'ec_track']])))->toBeTrue();
});

it('follows ec_track_model for the ec_track alias left to null', function () {
    config(['wm-package.reports.reportable_models.ec_track' => null, 'wm-package.ec_track_model' => 'App\\Models\\MissingTrack']);

    expect(reportFormFails(reportSchemaFixture([['name' => 'content', 'type' => 'reportable', 'model' => 'ec_track']])))->toBeTrue();
});

it('accepts a checkbox with a url as a string or translated by language', function () {
    expect(reportFormFails(reportSchemaFixture([
        ['name' => 'privacy', 'type' => 'checkbox', 'required' => true, 'url' => 'https://example.org/privacy'],
    ])))->toBeFalse()
        ->and(reportFormFails(reportSchemaFixture([
            ['name' => 'privacy', 'type' => 'checkbox', 'url' => ['it' => 'https://example.org/privacy', 'en' => 'https://example.org/en/privacy']],
        ])))->toBeFalse()
        ->and(reportFormFails(reportSchemaFixture([['name' => 'newsletter', 'type' => 'checkbox']])))->toBeFalse();
});

it('rejects url on a field that is not a checkbox', function () {
    expect(reportFormFails(reportSchemaFixture([['name' => 'note', 'type' => 'text', 'url' => 'https://example.org']])))->toBeTrue();
});

it('rejects a checkbox url that is not a valid url', function () {
    foreach (['not a url', ['it' => 'nope'], [], ['https://example.org'], 42] as $url) {
        expect(reportFormFails(reportSchemaFixture([['name' => 'privacy', 'type' => 'checkbox', 'url' => $url]])))->toBeTrue();
    }
});

it('rejects a checkbox url with a scheme other than http or https', function () {
    foreach (['javascript://x', 'mailto:privacy@example.org', 'ftp://example.org/privacy', ['it' => 'javascript://x']] as $url) {
        expect(reportFormFails(reportSchemaFixture([['name' => 'privacy', 'type' => 'checkbox', 'url' => $url]])))->toBeTrue();
    }
});

/**
 * Una famiglia di taxonomy_terms con i suoi termini, identifier univoci per il test.
 *
 * @param  list<string>  $terms  suffissi degli identifier dei termini
 * @return array{0: TaxonomyTerm, 1: array<string, TaxonomyTerm>}
 */
function reportFilterFamily(string $identifier, array $terms): array
{
    $family = TaxonomyTerm::create(['identifier' => $identifier, 'name' => ['it' => $identifier]]);
    $children = [];

    foreach ($terms as $term) {
        $children[$term] = TaxonomyTerm::create(['identifier' => $identifier.'-'.$term, 'parent_id' => $family->id, 'name' => ['it' => $term]]);
    }

    return [$family, $children];
}

function reportFilterField(mixed $filter, string $type = 'reportable', string $model = 'ec_track'): array
{
    $field = ['name' => 'track', 'type' => $type, 'filter' => $filter];

    return $type === 'reportable' ? [...$field, 'model' => $model] : $field;
}

it('accepts a filter on a taxonomy family with its terms', function () {
    reportFilterFamily('route-type', ['trail', 'itinerary']);

    expect(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'route-type', 'terms' => ['route-type-trail']])])))->toBeFalse();
});

it('accepts a filter on the legacy activities with their identifiers', function () {
    $hiking = TaxonomyActivity::create(['name' => ['it' => 'Hiking']]);
    $trekking = TaxonomyActivity::create(['name' => ['it' => 'Trekking']]);

    expect(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'activities', 'terms' => [$hiking->identifier, $trekking->identifier]])])))->toBeFalse();
});

it('rejects a filter on a field that is not reportable', function () {
    reportFilterFamily('route-type', ['trail']);

    expect(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'route-type', 'terms' => ['route-type-trail']], 'text')])))->toBeTrue();
});

it('rejects a filter that is not an object with only taxonomy and a non-empty list of terms', function (mixed $filter) {
    reportFilterFamily('route-type', ['trail']);

    expect(reportFormFails(reportSchemaFixture([reportFilterField($filter)])))->toBeTrue();
})->with([
    'empty terms' => [['taxonomy' => 'route-type', 'terms' => []]],
    'terms not a list' => [['taxonomy' => 'route-type', 'terms' => 'route-type-trail']],
    'term not a string' => [['taxonomy' => 'route-type', 'terms' => [1]]],
    'missing taxonomy' => [['terms' => ['route-type-trail']]],
    'extra key' => [['taxonomy' => 'route-type', 'terms' => ['route-type-trail'], 'legacy' => 'activities']],
    'legacy instead of taxonomy' => [['legacy' => 'activities', 'terms' => ['hiking']]],
    'string' => ['route-type'],
    'list' => [['route-type', ['route-type-trail']]],
]);

it('rejects a filter on a taxonomy that does not exist', function () {
    expect(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'missing-'.uniqid(), 'terms' => ['x']])])))->toBeTrue();
});

it('rejects a term of another family', function () {
    reportFilterFamily('route-type', ['trail']);
    reportFilterFamily('hiking-difficulty', ['e']);

    expect(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'route-type', 'terms' => ['hiking-difficulty-e']])])))->toBeTrue();
});

it('rejects a term that is not a legacy activity', function () {
    expect(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'activities', 'terms' => ['missing-'.uniqid()]])])))->toBeTrue();
});

it('rejects the family itself among the terms', function () {
    reportFilterFamily('route-type', ['trail']);

    expect(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'route-type', 'terms' => ['route-type']])])))->toBeTrue();
});

it('rejects a taxonomy that is both a legacy key and a family', function () {
    // il termine `hiking` esiste in entrambe le parti: solo il controllo dell'ambiguità rifiuta
    $activity = TaxonomyActivity::create(['name' => ['it' => 'Hiking']]);
    [$family] = reportFilterFamily('activities', []);
    TaxonomyTerm::create(['identifier' => $activity->identifier, 'parent_id' => $family->id, 'name' => ['it' => 'Hiking']]);

    expect(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'activities', 'terms' => [$activity->identifier]])])))->toBeTrue();
});

it('rejects a legacy taxonomy that does not apply to the model of the field', function () {
    $type = TaxonomyPoiType::create(['name' => ['it' => 'Fonte']]);

    expect(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'poi_types', 'terms' => [$type->identifier]])])))->toBeTrue()
        ->and(reportFormFails(reportSchemaFixture([reportFilterField(['taxonomy' => 'poi_types', 'terms' => [$type->identifier]], model: 'ec_poi')])))->toBeFalse();
});

it('explains a term outside the taxonomy in the error, in every language', function (string $locale, string $fragment) {
    reportFilterFamily('route-type', ['trail']);
    app()->setLocale($locale);
    $validator = Validator::make(
        ['report_form' => json_encode(reportSchemaFixture([reportFilterField(['taxonomy' => 'route-type', 'terms' => ['wrong-term']])]))],
        ['report_form' => [new ReportFormSchema]],
    );

    expect($validator->errors()->first('report_form'))->toContain($fragment)->toContain('wrong-term');
})->with([
    ['en', 'do not belong to the taxonomy'],
    ['it', 'non appartengono alla tassonomia'],
    ['fr', "n'appartiennent pas à la taxonomie"],
    ['de', 'nicht zur Taxonomie'],
    ['es', 'no pertenecen a la taxonomía'],
]);
