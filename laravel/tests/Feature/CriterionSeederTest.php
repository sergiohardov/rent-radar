<?php

use App\Models\Criterion;
use Database\Seeders\CriterionSeeder;

it('adds the questions whose answers are measured, once', function () {
    $this->seed(CriterionSeeder::class);
    $this->seed(CriterionSeeder::class);

    $measured = json_decode(file_get_contents(base_path('tests/Fixtures/model-eval/cases.json')), true)['questions'];

    expect(Criterion::pluck('question')->all())->toContain(...array_values($measured))
        // all of them fit into what the model is shown
        ->and(Criterion::count())->toBe(19);
});
