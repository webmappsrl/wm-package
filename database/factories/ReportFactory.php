<?php

namespace Wm\WmPackage\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Report;

class ReportFactory extends Factory
{
    protected $model = Report::class;

    public function definition()
    {
        return [
            // una segnalazione arriva solo da un'App con le segnalazioni accese
            'app_id' => App::factory()->createQuietly(['properties' => ['reports_enabled' => true]]),
            'reportable_type' => null,
            'reportable_id' => null,
            'user_id' => null,
            'form_id' => 'segnalazione',
            'form_schema' => ['id' => 'segnalazione', 'fields' => []],
            'data' => ['email' => $this->faker->safeEmail()],
        ];
    }
}
