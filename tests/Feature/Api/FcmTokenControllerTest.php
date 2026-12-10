<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\UserFcmToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FcmTokenControllerTest extends TestCase
{
    use RefreshDatabase;

    private function token(): string
    {
        return 'fcm_'.Str::random(150);
    }

    public function test_guest_cannot_register_token(): void
    {
        $this->postJson('/api/fcm-tokens', ['token' => $this->token()])->assertUnauthorized();
        $this->deleteJson('/api/fcm-tokens', ['token' => $this->token()])->assertUnauthorized();
    }

    public function test_user_can_register_a_new_token(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $token = $this->token();

        $this->postJson('/api/fcm-tokens', [
            'token' => $token,
            'device_id' => 'device-1',
            'device_type' => 'android',
        ])
            ->assertCreated()
            ->assertJsonPath('data.device_type', 'android')
            ->assertJsonMissing(['token' => $token]);

        $this->assertDatabaseHas('user_fcm_tokens', [
            'user_id' => $user->id,
            'token' => $token,
            'device_id' => 'device-1',
            'device_type' => 'android',
        ]);
    }

    public function test_token_is_owned_by_authenticated_user_not_payload_user_id(): void
    {
        $user = User::factory()->create();
        $victim = User::factory()->create();
        Sanctum::actingAs($user);
        $token = $this->token();

        $this->postJson('/api/fcm-tokens', ['token' => $token, 'user_id' => $victim->id])->assertCreated();

        $this->assertDatabaseHas('user_fcm_tokens', ['token' => $token, 'user_id' => $user->id]);
        $this->assertSame(0, $victim->fcmTokens()->count());
    }

    public function test_registering_same_token_twice_does_not_duplicate(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $token = $this->token();

        $this->postJson('/api/fcm-tokens', ['token' => $token])->assertCreated();
        $this->postJson('/api/fcm-tokens', ['token' => $token, 'device_type' => 'ios'])
            ->assertOk()
            ->assertJsonPath('data.device_type', 'ios');

        $this->assertSame(1, UserFcmToken::where('token', $token)->count());
    }

    public function test_refreshed_token_replaces_old_token_of_same_device(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $old = $this->token();
        $new = $this->token();

        $this->postJson('/api/fcm-tokens', ['token' => $old, 'device_id' => 'device-1'])->assertCreated();
        $this->postJson('/api/fcm-tokens', ['token' => $new, 'device_id' => 'device-1'])->assertCreated();

        $this->assertDatabaseMissing('user_fcm_tokens', ['token' => $old]);
        $this->assertDatabaseHas('user_fcm_tokens', ['token' => $new, 'device_id' => 'device-1', 'user_id' => $user->id]);
        $this->assertSame(1, $user->fcmTokens()->count());
    }

    public function test_user_can_have_multiple_devices(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/fcm-tokens', ['token' => $this->token(), 'device_id' => 'phone', 'device_type' => 'android'])->assertCreated();
        $this->postJson('/api/fcm-tokens', ['token' => $this->token(), 'device_id' => 'tablet', 'device_type' => 'ios'])->assertCreated();

        $this->assertSame(2, $user->fcmTokens()->count());
    }

    public function test_token_moves_to_new_user_when_another_account_logs_in_on_same_device(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $token = $this->token();

        Sanctum::actingAs($first);
        $this->postJson('/api/fcm-tokens', ['token' => $token])->assertCreated();

        Sanctum::actingAs($second);
        $this->postJson('/api/fcm-tokens', ['token' => $token])->assertOk();

        $this->assertSame(0, $first->fcmTokens()->count());
        $this->assertDatabaseHas('user_fcm_tokens', ['token' => $token, 'user_id' => $second->id]);
    }

    public function test_registration_is_validated(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/fcm-tokens', [])->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->postJson('/api/fcm-tokens', ['token' => 'short'])->assertJsonValidationErrors('token');
        $this->postJson('/api/fcm-tokens', ['token' => $this->token().' with spaces'])->assertJsonValidationErrors('token');
        $this->postJson('/api/fcm-tokens', ['token' => str_repeat('a', 513)])->assertJsonValidationErrors('token');
        $this->postJson('/api/fcm-tokens', ['token' => $this->token(), 'device_type' => 'windows'])->assertJsonValidationErrors('device_type');
    }

    public function test_user_can_unregister_own_token(): void
    {
        $user = User::factory()->create();
        $record = UserFcmToken::factory()->for($user)->create();
        Sanctum::actingAs($user);

        $this->deleteJson('/api/fcm-tokens', ['token' => $record->token])
            ->assertOk()
            ->assertJsonPath('removed', true);

        $this->assertModelMissing($record);
    }

    public function test_user_cannot_unregister_someone_elses_token(): void
    {
        $other = UserFcmToken::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->deleteJson('/api/fcm-tokens', ['token' => $other->token])
            ->assertOk()
            ->assertJsonPath('removed', false);

        $this->assertModelExists($other);
    }

    public function test_tokens_are_pruned_beyond_device_limit(): void
    {
        $user = User::factory()->create();
        UserFcmToken::factory()->count(10)->for($user)->create(['last_used_at' => now()->subDay()]);
        Sanctum::actingAs($user);

        $this->postJson('/api/fcm-tokens', ['token' => $this->token()])->assertCreated();

        $this->assertSame(10, $user->fcmTokens()->count());
    }

    public function test_tokens_are_deleted_with_user(): void
    {
        $record = UserFcmToken::factory()->create();

        $record->user->delete();

        $this->assertModelMissing($record);
    }

    public function test_logout_can_remove_the_device_token(): void
    {
        $user = User::factory()->create();
        $thisDevice = UserFcmToken::factory()->for($user)->create();
        $otherDevice = UserFcmToken::factory()->for($user)->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/logout', ['fcm_token' => $thisDevice->token])->assertOk();

        $this->assertModelMissing($thisDevice);
        $this->assertModelExists($otherDevice);
    }
}
