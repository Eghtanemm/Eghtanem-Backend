<?php

namespace Database\Factories;

use App\Enums\DeviceType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\UserFcmToken>
 */
class UserFcmTokenFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'token' => 'fcm_'.Str::random(140),
            'device_id' => (string) Str::uuid(),
            'device_type' => fake()->randomElement(DeviceType::cases()),
            'last_used_at' => now(),
        ];
    }
}
