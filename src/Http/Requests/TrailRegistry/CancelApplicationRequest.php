<?php

namespace Wm\WmPackage\Http\Requests\TrailRegistry;

use Illuminate\Foundation\Http\FormRequest;
use Wm\WmPackage\Http\Requests\TrailRegistry\Concerns\AuthorizesApiChannelApplication;

/**
 * Annullamento di una domanda: porta il controllo di appartenenza al canale e
 * la sola motivazione, che e' facoltativa.
 *
 * Non estende `ApiChannelApplicationRequest`, che e' per le chiamate senza
 * payload e non dichiara `rules()` apposta: questa un `422` ce l'ha davvero, e
 * il trait porta comunque il controllo che le due condividono.
 */
class CancelApplicationRequest extends FormRequest
{
    use AuthorizesApiChannelApplication;

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        // Facoltativa, a differenza del respingimento: la pratica si e' chiusa
        // anche dall'altra parte, e chi chiama sa gia' perche'. Il limite e'
        // lo stesso del respingimento, perche' e' la stessa colonna.
        return [
            'closure_reason' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
