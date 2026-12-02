<?php

namespace Database\Factories;

use App\Models\DocumentCheckpoint;
use App\Models\DocumentRequirement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentCheckpoint>
 */
class DocumentCheckpointFactory extends Factory
{
    /**
     * Define the model's default state: one checklist line of a new upload section.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_requirement_id' => DocumentRequirement::factory(),
            'checklist_reference' => (string) fake()->numberBetween(1, 20),
            'label' => ucfirst(fake()->unique()->words(3, true)),
            'display_order' => 0,
        ];
    }
}
