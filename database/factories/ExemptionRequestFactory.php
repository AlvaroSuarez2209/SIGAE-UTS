<?php

namespace Database\Factories;

use App\Enums\ExemptionReason;
use App\Enums\ExemptionRequestStatus;
use App\Models\Evidence;
use App\Models\ExemptionRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExemptionRequest>
 */
class ExemptionRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'evidence_id' => Evidence::factory(),
            'reason' => ExemptionReason::AcademicLoad,
            'justification' => $this->faker->sentence(12),
            'status' => ExemptionRequestStatus::Pending,
        ];
    }
}
