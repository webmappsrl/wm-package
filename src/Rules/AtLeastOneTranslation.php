<?php

namespace Wm\WmPackage\Rules;

use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ImplicitRule;

/**
 * Un campo traducibile di `NovaTabTranslatable` deve avere un valore in almeno una lingua (oc:9181).
 *
 * `NovaTabTranslatable` copia le regole del campo su un campo per lingua
 * (`translations_<attributo>_<lingua>`) e offre solo `required_lang:<lingue>`, che obbliga lingue
 * precise. Qui basta una lingua qualunque: uno shard che scrive i layer solo in inglese non va
 * bloccato, e uno che li scrive solo in italiano nemmeno.
 *
 * Implementa la vecchia interfaccia `Rule` perché `NovaTabTranslatable` tratta come stringa ogni
 * regola che non lo è. È implicita, così gira anche sui campi vuoti. Fallisce solo sulla prima
 * lingua inviata, perché l'utente legga un errore e non uno per ogni lingua. Se la richiesta non
 * contiene nessuna lingua del campo, come in un aggiornamento parziale, non giudica.
 */
class AtLeastOneTranslation implements DataAwareRule, ImplicitRule
{
    /** @var array<string, mixed> */
    protected array $data = [];

    public function __construct(
        protected string $attribute,
        protected string $label,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function passes($attribute, $value): bool
    {
        $prefix = "translations_{$this->attribute}_";
        $keys = array_values(array_filter(
            array_keys($this->data),
            fn ($key) => str_starts_with((string) $key, $prefix),
        ));

        if ($keys === []) {
            return true;
        }

        foreach ($keys as $key) {
            if (trim((string) ($this->data[$key] ?? '')) !== '') {
                return true;
            }
        }

        return $attribute !== $keys[0];
    }

    public function message(): string
    {
        return __('The :field field is required in at least one language.', ['field' => $this->label]);
    }
}
