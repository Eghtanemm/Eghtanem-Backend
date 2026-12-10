<?php

namespace App\Services\Firebase;

use App\Models\User;
use App\Models\UserFcmToken;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\FirebaseException;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\SendReport;

/**
 * Single entry point for every Firebase Cloud Messaging send in the app.
 *
 * Nothing outside this class should talk to the Firebase Messaging SDK.
 */
class FcmNotificationService
{
    /**
     * FCM accepts at most 500 registration tokens per multicast request.
     */
    public const MAX_TOKENS_PER_BATCH = 500;

    /**
     * Topic names allowed by FCM.
     */
    public const TOPIC_PATTERN = '/^[a-zA-Z0-9\-_.~%]{1,900}$/';

    public function __construct(private readonly Messaging $messaging) {}

    public static function isValidTopic(string $topic): bool
    {
        return preg_match(self::TOPIC_PATTERN, $topic) === 1;
    }

    /**
     * Send to every device subscribed to a topic.
     *
     * FCM only tells us that it accepted the message; it does not report how
     * many devices received it.
     */
    public function sendToTopic(string $topic, PushMessage $message): FcmSendResult
    {
        if (! self::isValidTopic($topic)) {
            throw new InvalidArgumentException("Invalid FCM topic name [{$topic}].");
        }

        try {
            $response = $this->messaging->send($this->buildMessage($message)->toTopic($topic));
        } catch (FirebaseException $e) {
            Log::error('FCM topic send failed', [
                'topic' => $topic,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return FcmSendResult::topicFailed($e->getMessage());
        }

        return FcmSendResult::topicAccepted(isset($response['name']) ? (string) $response['name'] : null);
    }

    /**
     * Send to specific registration tokens, batched to respect FCM limits.
     * Tokens that FCM reports as invalid or unregistered are deleted.
     *
     * @param  iterable<string>  $tokens
     */
    public function sendToTokens(iterable $tokens, PushMessage $message): FcmSendResult
    {
        $result = FcmSendResult::empty();
        $cloudMessage = $this->buildMessage($message);
        $batch = [];

        foreach ($tokens as $token) {
            if (! is_string($token) || $token === '') {
                continue;
            }

            $batch[$token] = true;

            if (count($batch) === self::MAX_TOKENS_PER_BATCH) {
                $result = $result->merge($this->sendBatch($cloudMessage, array_keys($batch)));
                $batch = [];
            }
        }

        if ($batch !== []) {
            $result = $result->merge($this->sendBatch($cloudMessage, array_keys($batch)));
        }

        return $result;
    }

    /**
     * Send to every registered device of a single user.
     */
    public function sendToUser(User|int $user, PushMessage $message): FcmSendResult
    {
        return $this->sendToUsers([$user instanceof User ? $user->getKey() : $user], $message);
    }

    /**
     * Send to every registered device of the given users.
     *
     * Tokens are streamed from the database in batches so large audiences are
     * never fully loaded into memory.
     *
     * @param  iterable<User|int>  $users
     */
    public function sendToUsers(iterable $users, PushMessage $message): FcmSendResult
    {
        $userIds = [];
        foreach ($users as $user) {
            $userIds[] = $user instanceof User ? (int) $user->getKey() : (int) $user;
        }
        $userIds = array_values(array_unique(array_filter($userIds)));

        $result = FcmSendResult::empty();
        if ($userIds === []) {
            return $result;
        }

        $cloudMessage = $this->buildMessage($message);

        foreach (array_chunk($userIds, 1000) as $userIdChunk) {
            UserFcmToken::query()
                ->whereIn('user_id', $userIdChunk)
                ->select(['id', 'token'])
                ->chunkById(self::MAX_TOKENS_PER_BATCH, function ($records) use (&$result, $cloudMessage) {
                    $tokens = $records->pluck('token')->unique()->values()->all();
                    $result = $result->merge($this->sendBatch($cloudMessage, $tokens));
                });
        }

        return $result;
    }

    /**
     * @param  list<string>  $tokens  At most MAX_TOKENS_PER_BATCH tokens.
     */
    private function sendBatch(CloudMessage $message, array $tokens): FcmSendResult
    {
        $count = count($tokens);

        try {
            $report = $this->messaging->sendMulticast($message, $tokens);
        } catch (FirebaseException $e) {
            Log::error('FCM multicast batch failed', [
                'tokens' => $count,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return new FcmSendResult(
                totalTargets: $count,
                failureCount: $count,
                errors: [$e->getMessage() => $count],
            );
        }

        $errors = [];
        foreach ($report->failures()->getItems() as $item) {
            /** @var SendReport $item */
            $error = $item->error()?->getMessage() ?: 'Unknown FCM error';
            $errors[$error] = ($errors[$error] ?? 0) + 1;
        }

        $deadTokens = array_values(array_unique(array_merge($report->invalidTokens(), $report->unknownTokens())));
        $removed = $this->removeTokens($deadTokens);

        if ($errors !== []) {
            Log::warning('FCM multicast batch had failures', [
                'tokens' => $count,
                'failures' => $report->failures()->count(),
                'invalid_tokens_removed' => $removed,
                'errors' => $errors,
            ]);
        }

        return new FcmSendResult(
            totalTargets: $count,
            successCount: $report->successes()->count(),
            failureCount: $report->failures()->count(),
            invalidTokensRemoved: $removed,
            errors: $errors,
        );
    }

    /**
     * @param  list<string>  $tokens
     */
    private function removeTokens(array $tokens): int
    {
        if ($tokens === []) {
            return 0;
        }

        return UserFcmToken::query()->whereIn('token', $tokens)->delete();
    }

    private function buildMessage(PushMessage $message): CloudMessage
    {
        $notification = ['title' => $message->title, 'body' => $message->body];
        if ($message->imageUrl !== null) {
            $notification['image'] = $message->imageUrl;
        }

        $cloudMessage = CloudMessage::new()
            ->withNotification($notification)
            ->withDefaultSounds()
            ->withHighestPossiblePriority();

        if ($message->data !== []) {
            $cloudMessage = $cloudMessage->withData($message->data);
        }

        if ($message->android !== null) {
            $cloudMessage = $cloudMessage->withAndroidConfig($message->android);
        }

        if ($message->apns !== null) {
            $cloudMessage = $cloudMessage->withApnsConfig($message->apns);
        }

        return $cloudMessage;
    }
}
