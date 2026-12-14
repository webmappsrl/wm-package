<?php

namespace Wm\WmPackage\Services\Report;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Rules\OnlyAllowedKeys;

/**
 * Traduce lo schema di un form delle segnalazioni nelle regole di validazione
 * della richiesta multipart: `data[<name>]` per i campi non file,
 * `files[<name>][]` per i campi file.
 */
class ReportFormRules
{
    /**
     * @param  array  $form  un form di `report_form` (`id`, `label`, `fields`)
     * @return array<string, mixed> regole chiave per la richiesta (`data`, `data.<name>`, `files`, `files.<name>`, `files.<name>.*`)
     */
    public static function for(App $app, array $form): array
    {
        $config = config('wm-package.reports');
        $rules = [];
        $dataNames = [];
        $fileNames = [];

        foreach ($form['fields'] ?? [] as $field) {
            $name = $field['name'];
            $presence = ! empty($field['required']) ? 'required' : 'nullable';

            if ($field['type'] === 'file') {
                $fileNames[] = $name;
                // i valori del campo valgono se presenti, altrimenti la config (il tetto)
                // e la config vince comunque se è stata abbassata dopo il salvataggio dello schema
                $extensions = array_values(array_intersect($field['accept'] ?? $config['allowed_extensions'], $config['allowed_extensions']));
                $maxFiles = min($field['max_files'] ?? $config['max_files'], $config['max_files']);
                $maxKb = min($field['max_size_kb'] ?? $config['max_file_kb'], $config['max_file_kb']);
                $rules["files.$name"] = [$presence, 'array', 'max:'.$maxFiles];
                $rules["files.$name.*"] = [
                    'file',
                    'extensions:'.implode(',', $extensions),
                    'max:'.$maxKb,
                    self::contentRule($extensions),
                ];

                continue;
            }

            $dataNames[] = $name;
            $rules["data.$name"] = $field['type'] === 'checkbox'
                ? self::checkboxRules($field)
                : [$presence, ...self::typeRules($app, $field)];
        }

        $rules['data'] = ['nullable', 'array', new OnlyAllowedKeys($dataNames)];
        $rules['files'] = ['nullable', 'array', new OnlyAllowedKeys($fileNames), self::totalFilesRule((int) $config['max_files'])];

        return $rules;
    }

    /**
     * Il limite degli allegati vale per la segnalazione intera, sommando tutti
     * i campi `file`: il `max` su ogni campo da solo lascerebbe passare 5 file
     * per campo.
     */
    private static function totalFilesRule(int $max): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($max): void {
            if (! is_array($value)) {
                return;
            }

            $total = array_sum(array_map(fn ($files) => is_array($files) ? count($files) : 1, $value));

            if ($total > $max) {
                $fail('A report can have at most :max attachments in all its file fields.')->translate(['max' => $max]);
            }
        };
    }

    /**
     * Controlla il contenuto reale del file, non solo l'estensione dichiarata:
     * un html rinominato `.jpg` non deve arrivare nel bucket pubblico.
     */
    private static function contentRule(array $allowedExtensions): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($allowedExtensions): void {
            if (! $value instanceof UploadedFile) {
                return;
            }

            // finfo sul contenuto: getMimeType() dei file fake dei test si fida del nome
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($value->getRealPath());
            $extension = strtolower($value->getClientOriginalExtension());
            $isImage = in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic'], true);

            $forbidden = in_array($mime, ['text/html', 'image/svg+xml'], true)
                || str_starts_with($mime, 'application/x-');
            // heic: finfo puo' non riconoscerlo e rispondere octet-stream
            $notImage = $isImage && ! str_starts_with($mime, 'image/')
                && ! ($extension === 'heic' && $mime === 'application/octet-stream');

            // il contenuto deve corrispondere a un'estensione ammessa per il campo
            $matchesAllowed = $mime === 'application/octet-stream' && $extension === 'heic'
                ? in_array('heic', $allowedExtensions, true)
                : array_intersect(self::extensionsForMime($mime), $allowedExtensions) !== [];

            if ($forbidden || $notImage || ! $matchesAllowed) {
                $fail('The content of the file :attribute does not match an allowed type.')->translate();
            }
        };
    }

    /**
     * Estensioni compatibili con il mime rilevato da finfo.
     *
     * @return list<string>
     */
    private static function extensionsForMime(string $mime): array
    {
        return match ($mime) {
            'image/jpeg' => ['jpg', 'jpeg'],
            'image/png' => ['png'],
            'image/gif' => ['gif'],
            'image/webp' => ['webp'],
            'image/heic', 'image/heif' => ['heic'],
            'application/pdf' => ['pdf'],
            'text/xml', 'application/xml', 'application/gpx+xml', 'application/vnd.google-earth.kml+xml', 'text/plain' => ['gpx', 'kml'],
            default => [],
        };
    }

    /**
     * Le regole del valore, in base al tipo del campo.
     */
    private static function typeRules(App $app, array $field): array
    {
        return match ($field['type']) {
            'textarea' => ['string', 'max:10000'],
            'email' => ['email'],
            'select' => [Rule::in(array_column($field['values'] ?? [], 'value'))],
            'reportable' => self::reportableRules($app, $field),
            default => ['string', 'max:255'],
        };
    }

    /**
     * Un checkbox obbligatorio (il consenso privacy) va spuntato: `accepted`, e
     * senza spunta 422. Uno facoltativo accetta i valori di spunta e di non spunta
     * che `accepted` e `declined` riconoscono (anche `on`, che un form HTML manda),
     * non solo quelli di `boolean`. ReportService poi salva un booleano.
     */
    private static function checkboxRules(array $field): array
    {
        if (! empty($field['required'])) {
            return ['accepted'];
        }

        return ['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
            if (ReportFormRules::checkboxValue($value) === null) {
                $fail('The :attribute field must be checked or unchecked.')->translate();
            }
        }];
    }

    /**
     * Il valore di un checkbox come booleano: true per i valori di `accepted`
     * (`1`, `true`, `on`, `yes`), false per quelli di `declined` (`0`, `false`,
     * `off`, `no`) e per l'assenza, null per tutto il resto.
     */
    public static function checkboxValue(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        if (is_bool($value)) {
            return $value;
        }

        $text = is_scalar($value) ? strtolower((string) $value) : null;

        return match (true) {
            in_array($text, ['1', 'true', 'on', 'yes'], true) => true,
            in_array($text, ['0', 'false', 'off', 'no'], true) => false,
            default => null,
        };
    }

    /**
     * Il valore di un campo `reportable` è l'id di un record del modello
     * indicato dall'alias `model`, e della stessa App quando la tabella ha
     * `app_id`. Un alias che non porta a un modello (config cambiata dopo il
     * salvataggio dello schema) non accetta nessun valore. Con `filter` il
     * contenuto deve avere almeno uno dei `terms` della tassonomia (OR).
     */
    private static function reportableRules(App $app, array $field): array
    {
        $class = Report::reportableModelFor($field['model'] ?? null);

        if ($class === null) {
            return ['prohibited'];
        }

        $table = (new $class)->getTable();
        $exists = Rule::exists($table, 'id');

        if (Schema::hasColumn($table, 'app_id')) {
            $exists->where('app_id', $app->id);
        }

        if (! array_key_exists('filter', $field)) {
            return ['integer', $exists];
        }

        // Con `filter` il contenuto deve avere almeno uno dei termini. Un filtro che non si
        // risolve più (config o tassonomie cambiate dopo il salvataggio) non accetta nessun valore,
        // come un alias di model che non porta a un modello.
        $filter = (array) $field['filter'];
        $terms = array_values((array) ($filter['terms'] ?? []));
        $resolved = is_string($filter['taxonomy'] ?? null) ? ReportableFilter::resolve($class, $filter['taxonomy']) : 'unknown';

        if (is_string($resolved)) {
            return ['prohibited'];
        }

        // `bail`: un id inesistente o di un'altra App dà solo l'errore di `exists`, senza le query
        // del filtro e senza un secondo messaggio fuorviante sullo stesso campo
        return ['bail', 'integer', $exists, function (string $attribute, mixed $value, \Closure $fail) use ($class, $resolved, $terms): void {
            $id = filter_var($value, FILTER_VALIDATE_INT);

            // un valore non intero lo rifiuta già `integer`: qui non arriva al database
            if ($id !== false && ! ReportableFilter::matches($class, $id, $resolved, $terms)) {
                $fail('The selected :attribute does not have any of the terms the form requires.')->translate();
            }
        }];
    }
}
