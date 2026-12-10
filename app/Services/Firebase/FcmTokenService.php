<?php

namespace App\Services\Firebase;

use App\Enums\DeviceType;
use App\Models\User;
use App\Models\UserFcmToken;
use Illuminate\Support\Facades\DB;

/**
 * Stores and removes the FCM registration tokens of authenticated users.
 */
class FcmTokenService
{
    /**
     * Upper bound of devices kept per user; the least recently used are pruned.
     */
    public const MAX_TOKENS_PER_USER = 10;

    /**
     * Register or refresh a device token for the given user.
     *
     * - A token is unique: if it already exists (even for another account on the
     *   same device) it is moved to this user instead of being duplicated.
     * - When a device_id is supplied, any older token stored for that device is
     *   replaced, which handles FCM token rotation.
     */
    public function register(User $user, string $token, ?string $deviceId = null, ?DeviceType $deviceType = null): UserFcmToken
    {
        return DB::transaction(function () use ($user, $token, $deviceId, $deviceType) {
            $values = [
                'user_id' => $user->getKey(),
                'last_used_at' => now(),
            ];
            if ($deviceId !== null) {
                $values['device_id'] = $deviceId;
            }
            if ($deviceType !== null) {
                $values['device_type'] = $deviceType;
            }

            $record = UserFcmToken::query()->updateOrCreate(['token' => $token], $values);

            if ($deviceId !== null) {
                UserFcmToken::query()
                    ->where('user_id', $user->getKey())
                    ->where('device_id', $deviceId)
                    ->whereKeyNot($record->getKey())
                    ->delete();
            }

            $this->pruneExcessTokens($user, $record);

            return $record;
        });
    }

    /**
     * Remove a token, but only if it belongs to the given user.
     */
    public function unregister(User $user, string $token): bool
    {
        return UserFcmToken::query()
            ->where('user_id', $user->getKey())
            ->where('token', $token)
            ->delete() > 0;
    }

    private function pruneExcessTokens(User $user, UserFcmToken $keep): void
    {
        $staleIds = UserFcmToken::query()
            ->where('user_id', $user->getKey())
            ->whereKeyNot($keep->getKey())
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->skip(self::MAX_TOKENS_PER_USER - 1)
            ->take(PHP_INT_MAX)
            ->pluck('id');

        if ($staleIds->isNotEmpty()) {
            UserFcmToken::query()->whereKey($staleIds)->delete();
        }
    }
}
