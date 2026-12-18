<?php

namespace Database\Factories;

use App\Modules\Organization\Enums\BranchType;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'code' => strtoupper($this->faker->unique()->bothify('BR-###')),
            'name' => $this->faker->city().' Branch',
            'type' => BranchType::Outlet,
            'city' => $this->faker->city(),
            'is_active' => true,
        ];
    }

    public function headOffice(): static
    {
        return $this->state(['type' => BranchType::HeadOffice, 'code' => 'HO', 'name' => 'Head Office']);
    }
}
