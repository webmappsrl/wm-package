<?php

namespace Wm\WmPackage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Services\Report\ReportFormRules;

/**
 * Validazione dell'invio di una segnalazione (oc:9129): le regole vengono dal
 * form dell'App indicato da `form_id`. App con le segnalazioni spente, senza
 * schema o `form_id` sconosciuto rispondono 404.
 */
class StoreReportRequest extends FormRequest
{
    private ?array $form = null;

    public function authorize(): bool
    {
        // l'autenticazione la fa il middleware AuthenticateReportClient
        return true;
    }

    public function rules(): array
    {
        $rules = ['form_id' => ['required', 'string']];

        $app = $this->reportApp();
        if (! $app->reportsEnabled()) {
            abort(404);
        }

        $formId = $this->input('form_id');
        if (! is_string($formId) || $formId === '') {
            // manca form_id: risponde 422 sul campo
            return $rules;
        }

        $this->form = $app->reportForm($formId);
        if ($this->form === null) {
            abort(404);
        }

        return $rules + ReportFormRules::for($app, $this->form);
    }

    public function reportApp(): App
    {
        $app = $this->route('app');

        return $app instanceof App ? $app : App::findOrFail($app);
    }

    /**
     * Il form con cui è stata validata la richiesta.
     */
    public function reportForm(): array
    {
        return $this->form ?? [];
    }
}
