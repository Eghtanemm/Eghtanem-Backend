<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fcm\RegisterFcmTokenRequest;
use App\Http\Requests\Fcm\UnregisterFcmTokenRequest;
use App\Services\Firebase\FcmTokenService;
use Illuminate\Http\JsonResponse;

/**
 * @OA\Tag(
 *     name="Push Notifications",
 *     description="Register and unregister the device FCM token used for push notifications"
 * )
 */
class FcmTokenController extends Controller
{
    public function __construct(private readonly FcmTokenService $tokens) {}

    /**
     * @OA\Post(
     *     path="/api/fcm-tokens",
     *     summary="Register or refresh the FCM token of the current device",
     *     description="Call after login and whenever Firebase rotates the token (onTokenRefresh). Idempotent.",
     *     tags={"Push Notifications"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             required={"token"},
     *
     *             @OA\Property(property="token", type="string", example="dGVzdF9mY21fdG9rZW4..."),
     *             @OA\Property(property="device_id", type="string", nullable=true, example="a1b2c3d4-device-uuid"),
     *             @OA\Property(property="device_type", type="string", nullable=true, enum={"android","ios","web"})
     *         )
     *     ),
     *
     *     @OA\Response(response=201, description="Token registered",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="message", type="string", example="FCM token registered."),
     *             @OA\Property(property="data", type="object",
     *                 @OA\Property(property="id", type="integer", example=12),
     *                 @OA\Property(property="device_id", type="string", nullable=true),
     *                 @OA\Property(property="device_type", type="string", nullable=true),
     *                 @OA\Property(property="updated_at", type="string", format="date-time")
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(response=200, description="Existing token refreshed"),
     *     @OA\Response(response=401, description="Unauthenticated"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function store(RegisterFcmTokenRequest $request): JsonResponse
    {
        $record = $this->tokens->register(
            $request->user(),
            $request->string('token')->value(),
            $request->filled('device_id') ? $request->string('device_id')->value() : null,
            $request->deviceType(),
        );

        $created = $record->wasRecentlyCreated;

        return response()->json([
            'message' => $created ? 'FCM token registered.' : 'FCM token updated.',
            'data' => [
                'id' => $record->id,
                'device_id' => $record->device_id,
                'device_type' => $record->device_type?->value,
                'updated_at' => $record->updated_at,
            ],
        ], $created ? 201 : 200);
    }

    /**
     * @OA\Delete(
     *     path="/api/fcm-tokens",
     *     summary="Unregister the FCM token of the current device",
     *     description="Call BEFORE /api/logout (logout revokes the access token). Idempotent: unknown tokens return 200.",
     *     tags={"Push Notifications"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(required={"token"}, @OA\Property(property="token", type="string"))
     *     ),
     *
     *     @OA\Response(response=200, description="Token removed",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="message", type="string", example="FCM token removed."),
     *             @OA\Property(property="removed", type="boolean", example=true)
     *         )
     *     ),
     *
     *     @OA\Response(response=401, description="Unauthenticated"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function destroy(UnregisterFcmTokenRequest $request): JsonResponse
    {
        $removed = $this->tokens->unregister($request->user(), $request->string('token')->value());

        return response()->json([
            'message' => $removed ? 'FCM token removed.' : 'FCM token was not registered for this user.',
            'removed' => $removed,
        ]);
    }
}
