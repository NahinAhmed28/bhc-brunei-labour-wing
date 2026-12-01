<?php

namespace Database\Factories;

use App\Models\DocumentRequirement;
use App\Models\TokenCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentRequirement>
 */
class DocumentRequirementFactory extends Factory
{
    /**
     * Define the model's default state: a required, single PDF of up to 10 MB.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'token_category_id' => fn (): int => TokenCategory::create([
                'name' => 'Category '.fake()->unique()->numerify('#####'),
                'code' => 'C'.fake()->unique()->numerify('#####'),
            ])->id,
            'name' => ucfirst(fake()->unique()->words(3, true)),
            'description' => fake()->sentence(),
            'checklist_reference' => (string) fake()->numberBetween(1, 10),
            'is_required' => true,
            'allows_multiple_files' => false,
            'max_file_size_mb' => 10,
            'display_order' => 0,
            'is_active' => true,
        ];
    }

    public function optional(): static
    {
        return $this->state(fn (): array => ['is_required' => false]);
    }

    public function multipleFiles(): static
    {
        return $this->state(fn (): array => ['allows_multiple_files' => true]);
    }

    public function requiredAboveWorkers(int $workers): static
    {
        return $this->state(fn (): array => ['required_above_workers' => $workers]);
    }

    public function attestedDemandLetter(): static
    {
        return $this->state(fn (): array => ['accepts_attested_demand_letter' => true]);
    }

    public function originalVerification(): static
    {
        return $this->state(fn (): array => ['requires_original_verification' => true]);
    }

    public function restricted(): static
    {
        return $this->state(fn (): array => ['is_sensitive' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
