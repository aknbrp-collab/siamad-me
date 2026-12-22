<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AcademicYear>
 */
class AcademicYearFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // After every year the tests name themselves (2024/2025 …): names are unique, and a random clash failed a run now and then.
        $start = fake()->unique()->numberBetween(2035, 2099);

        return [
            'name' => $start.'/'.($start + 1),
            'starts_on' => "{$start}-07-01",
            'ends_on' => ($start + 1).'-06-30',
        ];
    }
}
