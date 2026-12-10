<?php

namespace App\Services\Notifications;

use App\Enums\PushCampaignStatus;
use App\Enums\PushTargetType;
use App\Jobs\SendPushNotificationCampaign;
use App\Models\PushNotificationCampaign;
use App\Models\User;
use App\Services\Firebase\FcmNotificationService;
use App\Services\Firebase\FcmSendResult;
use App\Services\Firebase\PushMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Creates push notification campaigns and executes them through the FCM service.
 */
class PushCampaignService
{
    /**
     * Create a campaign and queue it for sending.
     *
     * @param  array{title: string, body: string, target_type: PushTargetType|string, target_value?: ?string, target_user_ids?: ?array<int|string>, data?: ?array<string, mixed>}  $attributes
     */
    public function createAndDispatch(array $attributes, ?User $sender = null): PushNotificationCampaign
    {
        $targetType = $attributes['target_type'] instanceof PushTargetType
            ? $attributes['target_type']
            : PushTargetType::from($attributes['target_type']);

        $targetValue = null;
        $userIds = null;

        switch ($targetType) {
            case PushTargetType::ALL_USERS:
                $targetValue = $this->allUsersTopic();
                break;
            case PushTargetType::TOPIC:
                $targetValue = trim((string) ($attributes['target_value'] ?? ''));
                if (! FcmNotificationService::isValidTopic($targetValue)) {
                    throw new InvalidArgumentException('A valid topic name is required.');
                }
                break;
            case PushTargetType::USERS:
                $userIds = collect($attributes['target_user_ids'] ?? [])
                    ->map(fn ($id) => (int) $id)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                if ($userIds === []) {
                    throw new InvalidArgumentException('Select at least one user.');
                }
                break;
        }

        $data = $attributes['data'] ?? null;
        // Validates title/body and the data payload before anything is persisted.
        PushMessage::make($attributes['title'], $attributes['body'], $data ?? []);

        return DB::transaction(function () use ($attributes, $targetType, $targetValue, $userIds, $data, $sender) {
            $campaign = PushNotificationCampaign::create([
                'title' => trim($attributes['title']),
                'body' => trim($attributes['body']),
                'target_type' => $targetType,
                'target_value' => $targetValue,
                'target_user_ids' => $userIds,
                'data' => $data ?: null,
                'status' => PushCampaignStatus::PENDING,
                'sent_by' => $sender?->getKey(),
            ]);

            // Only dispatch once the campaign row is committed.
            SendPushNotificationCampaign::dispatch($campaign->getKey())->afterCommit();

            return $campaign;
        });
    }

    /**
     * Execute a pending campaign. Safe to call more than once: only the first
     * caller that moves the campaign from "pending" to "processing" sends it.
     */
    public function execute(int $campaignId, FcmNotificationService $fcm): void
    {
        $claimed = PushNotificationCampaign::query()
            ->whereKey($campaignId)
            ->where('status', PushCampaignStatus::PENDING->value)
            ->update([
                'status' => PushCampaignStatus::PROCESSING->value,
                'started_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            Log::info('Push campaign skipped: not pending or missing', ['campaign_id' => $campaignId]);

            return;
        }

        $campaign = PushNotificationCampaign::query()->findOrFail($campaignId);
        $message = PushMessage::make($campaign->title, $campaign->body, $campaign->data ?? []);

        $result = match ($campaign->target_type) {
            PushTargetType::ALL_USERS, PushTargetType::TOPIC => $fcm->sendToTopic((string) $campaign->target_value, $message),
            PushTargetType::USERS => $fcm->sendToUsers($campaign->target_user_ids ?? [], $message),
        };

        $this->recordResult($campaign, $result);
    }

    public function markFailed(int $campaignId, Throwable $e): void
    {
        PushNotificationCampaign::query()
            ->whereKey($campaignId)
            ->whereIn('status', [PushCampaignStatus::PENDING->value, PushCampaignStatus::PROCESSING->value])
            ->update([
                'status' => PushCampaignStatus::FAILED->value,
                'error_summary' => mb_substr($e->getMessage(), 0, 2000) ?: $e::class,
                'updated_at' => now(),
            ]);

        Log::error('Push campaign failed', [
            'campaign_id' => $campaignId,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);
    }

    public function allUsersTopic(): string
    {
        return (string) config('services.fcm.all_users_topic', 'all_users');
    }

    private function recordResult(PushNotificationCampaign $campaign, FcmSendResult $result): void
    {
        $errorSummary = $result->errorSummary();

        if (! $result->isTopicResult() && $result->totalTargets === 0) {
            $status = PushCampaignStatus::FAILED;
            $errorSummary = 'None of the selected users has a registered device.';
        } elseif ($result->isFullySuccessful()) {
            $status = PushCampaignStatus::SENT;
        } elseif ($result->isCompleteFailure()) {
            $status = PushCampaignStatus::FAILED;
        } else {
            $status = PushCampaignStatus::PARTIALLY_FAILED;
        }

        $campaign->forceFill([
            'status' => $status,
            'total_recipients' => $result->totalTargets,
            'successful_sends' => $result->successCount,
            'failed_sends' => $result->failureCount,
            'invalid_tokens_removed' => $result->invalidTokensRemoved,
            'firebase_message_id' => $result->messageId,
            'error_summary' => $errorSummary,
            'sent_at' => $status === PushCampaignStatus::FAILED ? null : now(),
        ])->save();

        Log::info('Push campaign finished', ['campaign_id' => $campaign->getKey()] + $result->toArray());
    }
}
