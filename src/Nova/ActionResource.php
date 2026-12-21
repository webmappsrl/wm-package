<?php

namespace Wm\WmPackage\Nova;

use Illuminate\Http\Request;
use Laravel\Nova\Actions\ActionResource as NovaActionResource;
use Laravel\Nova\Fields\KeyValue;
use Laravel\Nova\Http\Requests\NovaRequest;

/**
 * Il log delle modifiche fatte da Nova, ristretto agli amministratori (oc:9158).
 *
 * Nova scrive in `action_events` da sempre, a ogni creazione e a ogni salvataggio: questa
 * Resource non aggiunge il dato, decide chi può leggerlo. Senza, il log nascerebbe visibile
 * a chiunque entri in Nova su tutti gli shard, perché la Resource di Nova non restringe nulla.
 *
 * Si attiva indicandola in `config/nova.php`, voce `actions.resource`.
 *
 * Attenzione: il log vede solo ciò che passa da Nova. Una modifica fatta da un comando artisan,
 * da un job o da un import non lascia traccia qui, e l'assenza di una riga non significa che
 * nessuno abbia toccato il record.
 */
class ActionResource extends NovaActionResource
{
    /**
     * I ruoli che possono leggere il log. Uno shard che voglia allargarli ridefinisce questo
     * metodo nella propria sottoclasse.
     *
     * @return array<int, string>
     */
    protected static function readerRoles(): array
    {
        return ['Administrator'];
    }

    public static function authorizedToViewAny(Request $request): bool
    {
        $user = $request->user();

        if (! $user || ! method_exists($user, 'hasAnyRole')) {
            return false;
        }

        return $user->hasAnyRole(static::readerRoles());
    }

    public function authorizedToView(Request $request): bool
    {
        return static::authorizedToViewAny($request);
    }

    /**
     * Ai campi di Nova aggiunge «Cosa è cambiato»: le sole chiavi diverse fra `original` e
     * `changes`, ognuna con il valore prima e dopo (oc:9158).
     *
     * Nova mostra già le due tabelle intere, ma su una traccia il campo che cambia è quasi
     * sempre `properties`, un JSON unico con dentro ref, from, to, layers e i dati DEM: le due
     * tabelle risultano un muro di testo in cui il pezzo diverso non si trova. Qui il JSON viene
     * aperto chiave per chiave e si tiene solo ciò che è davvero cambiato.
     */
    public function fields(NovaRequest $request)
    {
        // «Original» e «Changes» di Nova restano fuori: su una traccia sono due tabelle con
        // dentro l'intero `properties`, dove la differenza non si trova a occhio. Al loro posto
        // c'è il campo qui sotto, che mostra le sole chiavi diverse. Il dato in tabella non
        // cambia: è nascosta la loro resa, non il log.
        $fields = array_values(array_filter(
            parent::fields($request),
            fn ($field) => ! in_array($field->attribute ?? null, ['original', 'changes'], true),
        ));

        $fields[] = KeyValue::make(__('Cosa è cambiato'), 'changes')
            ->resolveUsing(fn () => $this->changedKeys())
            ->keyLabel(__('Field'))
            ->valueLabel(__('Before → after'))
            ->onlyOnDetail();

        return $fields;
    }

    /**
     * Le chiavi cambiate, nella forma `prima → dopo`.
     *
     * @return array<string, string>
     */
    protected function changedKeys(): array
    {
        $diff = static::diffValues(static::decode($this->original), static::decode($this->changes));

        if ($diff === []) {
            return [__('No field changed') => ''];
        }

        ksort($diff);

        return $diff;
    }

    /**
     * Confronta i due lati scendendo insieme nell'albero.
     *
     * Scendere separatamente e confrontare le chiavi alla fine sembra equivalente e non lo è:
     * dove un valore passa da lista a stringa i due lati producono chiavi diverse
     * (`info_utili.it` e `info_utili.it.0`) e la stessa modifica compare due volte, una per
     * ciascuna forma. Qui si scende solo finché entrambi i lati sono array.
     *
     * @param  mixed  $before
     * @param  mixed  $after
     * @return array<string, string>
     */
    protected static function diffValues($before, $after, string $prefix = ''): array
    {
        // Basta che un lato sia un array per scendere: su una creazione il «prima» è nullo, e
        // fermarsi qui produrrebbe una riga sola con dentro l'intero record. Il lato mancante
        // vale array vuoto, così ogni campo compare con «— → valore».
        if ((is_array($before) || is_array($after))
            && (is_array($before) || static::isBlank($before))
            && (is_array($after) || static::isBlank($after))) {
            $before = is_array($before) ? $before : [];
            $after = is_array($after) ? $after : [];
            $diff = [];

            foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
                $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

                $diff += static::diffValues(
                    static::decode($before[$key] ?? null),
                    static::decode($after[$key] ?? null),
                    $path,
                );
            }

            return $diff;
        }

        // Un salvataggio da Nova riscrive l'intero `properties` e aggiunge le chiavi che il
        // form conosce ma il record non aveva: `excerpt` che diventa `{"de":null}`,
        // `related_url` che diventa `[]`. Sono differenze vere per il database e rumore per
        // chi legge, quindi due lati entrambi vuoti non fanno una riga.
        if (static::isBlank($before) && static::isBlank($after)) {
            return [];
        }

        $from = static::shorten($before);
        $to = static::shorten($after);

        // Il confronto è sulla forma mostrata, non sul valore PHP: lo stesso numero arriva
        // dalle due colonne una volta come intero e una come stringa, e un `===` sui valori
        // segnalerebbe «160 → 160» come una modifica.
        if ($from === $to) {
            return [];
        }

        return [$prefix => $from.' → '.$to];
    }

    /**
     * Apre il JSON annidato: le colonne del log tengono campi come `properties` come stringa
     * JSON dentro l'array, e senza aprirla il confronto si ferma al primo carattere diverso.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected static function decode($value)
    {
        if (is_string($value) && static::looksLikeJson($value)) {
            return json_decode($value, true);
        }

        return $value;
    }

    /**
     * Vuoto in senso largo: `null`, stringa vuota, array vuoto, e array i cui valori sono
     * tutti vuoti a loro volta — è la forma dei campi tradotti mai compilati, `{"de":null}`.
     *
     * @param  mixed  $value
     */
    protected static function isBlank($value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! static::isBlank($item)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || $value === '';
    }

    protected static function looksLikeJson(string $value): bool
    {
        $trimmed = ltrim($value);

        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return false;
        }

        json_decode($value);

        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Un valore lungo in tabella rende la riga illeggibile: si taglia.
     *
     * @param  mixed  $value
     */
    protected static function shorten($value): string
    {
        if ($value === null) {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        $value = (string) $value;

        return mb_strlen($value) > 120 ? mb_substr($value, 0, 120).'…' : $value;
    }
}
