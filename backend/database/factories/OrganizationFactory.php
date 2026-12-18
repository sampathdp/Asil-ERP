<?php

namespace Database\Factories;

use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    protected $model = Organization::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper($this->faker->unique()->bothify('ORG###')),
            'name' => $this->faker->company(),
            'base_currency' => 'LKR',
            'timezone' => 'Asia/Colombo',
            'country_code' => 'LK',
            'is_active' => true,
        ];
    }
}
