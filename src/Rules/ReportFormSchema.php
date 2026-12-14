<?php

namespace Wm\WmPackage\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Wm\WmPackage\Models\Report;
use Wm\WmPackage\Services\Report\ReportableFilter;

/**
 * Valida lo schema JSON del form delle segnalazioni di un'App.
 *
 * Il formato è quello degli acquisition form: un array di form, ognuno con
 * `id`, `label` e `fields`. I tipi di campo ammessi sono sette. Il campo email è
 * l'unico che la segnalazione tratta in modo speciale (contatto di chi
 * segnala), quindi nome e tipo devono coincidere: `type: email` solo se
 * `name: email`, e viceversa.
 *
 * Il nome di un campo diventa una chiave della richiesta (`data[<name>]`,
 * `files[<name>][]`) e della validazione: solo lettere, cifre, `-` e `_`, e
 * mai due volte nello stesso form, altrimenti le regole di un campo
 * sovrascriverebbero quelle dell'altro.
 *
 * Il campo `reportable` lega la segnalazione a un contenuto: la chiave `model`
 * (obbligatoria, ammessa solo lì) è un alias di
 * `wm-package.reports.reportable_models`, e un form ne ha al massimo uno, così
 * la segnalazione riferisce un solo contenuto. La chiave facoltativa `filter`,
 * ammessa solo lì, limita i contenuti a quelli con certi termini di una
 * tassonomia (`ReportableFilter`).
 *
 * Il campo `checkbox` (per esempio il consenso privacy) può dichiarare `url`, il
 * link alla pagina da leggere: una stringa o un oggetto lingua → stringa, ogni
 * valore un URL valido `http` o `https`. `url` è ammessa solo sui campi `checkbox`.
 */
class ReportFormSchema implements ValidationRule
{
    public const ALLOWED_TYPES = ['text', 'textarea', 'email', 'select', 'reportable', 'file', 'checkbox'];

    /** Chiavi facoltative che solo un campo `file` può dichiarare: la config resta il tetto. */
    public const FILE_LIMIT_KEYS = ['accept', 'max_files', 'max_size_kb'];

    public const NAME_PATTERN = '/^[A-Za-z0-9_-]+$/';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $forms = is_array($value) ? $value : json_decode((string) $value, true);

        if (! is_array($forms) || ! array_is_list($forms)) {
            $fail(__('The report form must be a JSON list of forms.'));

            return;
        }

        foreach ($forms as $form) {
            if (! is_array($form) || empty($form['id']) || ! is_string($form['id']) || ! isset($form['fields']) || ! is_array($form['fields'])) {
                $fail(__('Every report form needs an id and a list of fields.'));

                return;
            }

            $seen = [];
            $reportables = 0;

            foreach ($form['fields'] as $field) {
                $name = is_array($field) ? ($field['name'] ?? null) : null;
                $type = is_array($field) ? ($field['type'] ?? null) : null;

                if (! is_string($name) || $name === '' || ! is_string($type)) {
                    $fail(__('Every report form field needs a name and a type.'));

                    return;
                }

                if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                    $fail(__('The field name :name may only contain letters, digits, hyphens and underscores.', ['name' => $name]));

                    return;
                }

                if (isset($seen[$name])) {
                    $fail(__('The field name :name appears more than once in the form :form.', ['name' => $name, 'form' => $form['id']]));

                    return;
                }

                $seen[$name] = true;

                if (! in_array($type, self::ALLOWED_TYPES, true)) {
                    $fail(__('The field :name has a type that is not allowed. Allowed types: :types.', [
                        'name' => $name,
                        'types' => implode(', ', self::ALLOWED_TYPES),
                    ]));

                    return;
                }

                if (($type === 'email') !== ($name === 'email')) {
                    $fail(__('The field type email and the field name email must go together (field :name).', ['name' => $name]));

                    return;
                }

                if ($type === 'select' && ! self::selectValuesAreValid($field['values'] ?? null)) {
                    $fail(__('The select field :name needs a non-empty list of values, each an object with a value key.', ['name' => $name]));

                    return;
                }

                if (! $this->fileLimitsAreValid($name, $type, $field, $fail)) {
                    return;
                }

                if (! $this->reportableIsValid($name, $type, $field, $fail)) {
                    return;
                }

                if (! $this->checkboxUrlIsValid($name, $type, $field, $fail)) {
                    return;
                }

                if ($type === 'reportable' && ++$reportables > 1) {
                    $fail(__('The form :form can have at most one reportable field.', ['form' => $form['id']]));

                    return;
                }
            }
        }
    }

    /**
     * Le voci di una `select`: una lista non vuota di oggetti con la chiave `value`
     * scalare, come `[{"value": "frana", "label": {...}}]`. La validazione dell'invio
     * legge solo `values[*].value`: con stringhe semplici (`["frana"]`) la lista dei
     * valori ammessi sarebbe vuota e ogni invio con quel campo risponderebbe 422.
     */
    private static function selectValuesAreValid(mixed $values): bool
    {
        if (! is_array($values) || $values === [] || ! array_is_list($values)) {
            return false;
        }

        foreach ($values as $item) {
            if (! is_array($item) || ! array_key_exists('value', $item) || ! is_scalar($item['value'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * `url` vale solo sui campi `checkbox`: una stringa o un oggetto tradotto
     * (lingua → stringa), non vuoto, con ogni valore un URL valido.
     */
    private function checkboxUrlIsValid(string $name, string $type, array $field, Closure $fail): bool
    {
        if (! array_key_exists('url', $field)) {
            return true;
        }

        $url = $field['url'];
        $values = is_array($url) && ! array_is_list($url) ? $url : [$url];
        $valid = $type === 'checkbox'
            && $url !== []
            && array_filter($values, fn ($value) => ! self::isWebUrl($value)) === [];

        if (! $valid) {
            $fail(__('The key url is allowed only on checkbox fields and must be a valid URL or an object of valid URLs by language (field :name).', ['name' => $name]));

            return false;
        }

        return true;
    }

    /**
     * Un URL valido con schema `http` o `https`: il link finisce nel form
     * dell'App e del sito, e `javascript:`, `mailto:` o `data:` lì non hanno
     * senso o sono pericolosi, anche se `FILTER_VALIDATE_URL` li accetta.
     */
    private static function isWebUrl(mixed $value): bool
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        return in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /**
     * `model` vale solo sui campi `reportable`, che devono dichiararlo con un
     * alias della mappa `reportable_models`.
     */
    private function reportableIsValid(string $name, string $type, array $field, Closure $fail): bool
    {
        if ($type !== 'reportable') {
            if (array_key_exists('model', $field)) {
                $fail(__('The key model is only allowed on reportable fields (field :name).', ['name' => $name]));

                return false;
            }

            if (array_key_exists('filter', $field)) {
                $fail(__('The key filter is only allowed on reportable fields (field :name).', ['name' => $name]));

                return false;
            }

            return true;
        }

        $models = Report::reportableModels();
        $model = $field['model'] ?? null;

        // non basta la chiave: la classe deve esistere ed essere un modello, altrimenti la
        // validazione dell'invio rifiuterebbe ogni valore e l'errore arriverebbe all'utente
        if (Report::reportableModelFor($model) === null) {
            $fail(__('The reportable field :name needs a model among: :models.', [
                'name' => $name,
                'models' => implode(', ', array_keys($models)),
            ]));

            return false;
        }

        return ! array_key_exists('filter', $field) || $this->filterIsValid($name, $field['filter'], Report::reportableModelFor($model), $fail);
    }

    /**
     * `filter` di un campo `reportable`: un oggetto con solo `taxonomy` (stringa) e `terms` (lista
     * non vuota di stringhe). La tassonomia deve risolversi senza ambiguità, il modello deve avere
     * la relazione e ogni termine deve appartenere alla tassonomia (`ReportableFilter`).
     *
     * @param  class-string<Model>  $class
     */
    private function filterIsValid(string $name, mixed $filter, string $class, Closure $fail): bool
    {
        $keys = is_array($filter) ? array_keys($filter) : [];
        sort($keys);
        $terms = is_array($filter) ? ($filter['terms'] ?? null) : null;

        if ($keys !== ['taxonomy', 'terms']
            || ! is_string($filter['taxonomy']) || $filter['taxonomy'] === ''
            || ! is_array($terms) || $terms === [] || ! array_is_list($terms)
            || array_filter($terms, fn ($term) => ! is_string($term) || $term === '') !== []) {
            $fail(__('The filter of the reportable field :name must be an object with only taxonomy (a string) and terms (a non-empty list of strings).', ['name' => $name]));

            return false;
        }

        $taxonomy = $filter['taxonomy'];
        $resolved = ReportableFilter::resolve($class, $taxonomy);

        if (is_string($resolved)) {
            $fail(match ($resolved) {
                'ambiguous' => __('The filter taxonomy :taxonomy of the field :name is ambiguous: it is both a legacy taxonomy and a taxonomy family.', ['taxonomy' => $taxonomy, 'name' => $name]),
                'relation' => __('The filter taxonomy :taxonomy of the field :name does not apply to the model of the field.', ['taxonomy' => $taxonomy, 'name' => $name]),
                default => __('The filter taxonomy :taxonomy of the field :name does not exist.', ['taxonomy' => $taxonomy, 'name' => $name]),
            });

            return false;
        }

        $missing = ReportableFilter::missingTerms($resolved, $terms);

        if ($missing !== []) {
            $fail(__('The filter of the field :name has terms that do not belong to the taxonomy :taxonomy: :terms.', [
                'name' => $name,
                'taxonomy' => $taxonomy,
                'terms' => implode(', ', $missing),
            ]));

            return false;
        }

        return true;
    }

    /**
     * `accept`, `max_files` e `max_size_kb` valgono solo sui campi `file` e non
     * possono allargare i limiti di `config('wm-package.reports')`.
     */
    private function fileLimitsAreValid(string $name, string $type, array $field, Closure $fail): bool
    {
        $present = array_filter(self::FILE_LIMIT_KEYS, fn ($key) => array_key_exists($key, $field));

        if ($present === []) {
            return true;
        }

        if ($type !== 'file') {
            $fail(__('The keys accept, max_files and max_size_kb are only allowed on file fields (field :name).', ['name' => $name]));

            return false;
        }

        $allowed = (array) config('wm-package.reports.allowed_extensions');
        $accept = $field['accept'] ?? null;

        if (array_key_exists('accept', $field)
            && (! is_array($accept) || $accept === [] || ! array_is_list($accept)
                || array_filter($accept, fn ($ext) => ! is_string($ext) || ! in_array($ext, $allowed, true)) !== [])) {
            $fail(__('The field :name accepts only lowercase extensions from the allowed list (:extensions), in a non-empty list.', [
                'name' => $name,
                'extensions' => implode(', ', $allowed),
            ]));

            return false;
        }

        $integers = ['max_files' => (int) config('wm-package.reports.max_files'), 'max_size_kb' => (int) config('wm-package.reports.max_file_kb')];

        foreach ($integers as $key => $ceiling) {
            if (array_key_exists($key, $field) && (! is_int($field[$key]) || $field[$key] < 1 || $field[$key] > $ceiling)) {
                $fail(__('The field :name has an invalid :key: it must be an integer between 1 and :max.', ['name' => $name, 'key' => $key, 'max' => $ceiling]));

                return false;
            }
        }

        return true;
    }
}
