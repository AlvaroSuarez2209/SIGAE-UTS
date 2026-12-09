<?php

namespace Database\Factories;

use App\Models\AcademicPeriod;
use App\Models\TeacherPeriodExtraMinutes;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TeacherPeriodExtraMinutes>
 */
class TeacherPeriodExtraMinutesFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'academic_period_id' => AcademicPeriod::factory(),
            'extra_minutes' => fake()->randomElement([0, 15, 30]),
        ];
    }
}
