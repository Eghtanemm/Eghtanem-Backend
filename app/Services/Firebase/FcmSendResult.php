<?php

namespace App\Services\Firebase;

/**
 * Outcome of a send operation.
 *
 * "Successful" means Firebase accepted the message for delivery. FCM does not
 * confirm that a device actually displayed it, and for topics it does not
 * report per-device results at all ($totalTargets is null in that case).
 */
final class FcmSendResult
{
    /**
     * Maximum number of distinct error messages kept in a result.
     */
    private const MAX_ERRORS = 20;

    /**
     * @param  array<string, int>  $errors  error message => occurrences
     */
    public function __construct(
        public readonly ?int $totalTargets = 0,
        public readonly int $successCount = 0,
        public readonly int $failureCount = 0,
        public readonly int $invalidTokensRemoved = 0,
        public readonly array $errors = [],
        public readonly ?string $messageId = null,
    ) {}

    public static function empty(): self
    {
        return new self;
    }

    public static function topicAccepted(?string $messageId): self
    {
        return new self(totalTargets: null, successCount: 1, messageId: $messageId);
    }

    public static function topicFailed(string $error): self
    {
        return new self(totalTargets: null, failureCount: 1, errors: [$error => 1]);
    }

    public function isTopicResult(): bool
    {
        return $this->totalTargets === null;
    }

    public function hasFailures(): bool
    {
        return $this->failureCount > 0;
    }

    public function isFullySuccessful(): bool
    {
        return $this->successCount > 0 && $this->failureCount === 0;
    }

    public function isCompleteFailure(): bool
    {
        return $this->successCount === 0;
    }

    public function merge(self $other): self
    {
        $errors = $this->errors;
        foreach ($other->errors as $message => $count) {
            if (isset($errors[$message]) || count($errors) < self::MAX_ERRORS) {
                $errors[$message] = ($errors[$message] ?? 0) + $count;
            }
        }

        return new self(
            totalTargets: ($this->totalTargets ?? 0) + ($other->totalTargets ?? 0),
            successCount: $this->successCount + $other->successCount,
            failureCount: $this->failureCount + $other->failureCount,
            invalidTokensRemoved: $this->invalidTokensRemoved + $other->invalidTokensRemoved,
            errors: $errors,
            messageId: $this->messageId ?? $other->messageId,
        );
    }

    /**
     * Human readable summary of the errors, safe to store and show to admins.
     */
    public function errorSummary(): ?string
    {
        if ($this->errors === []) {
            return null;
        }

        $lines = [];
        foreach ($this->errors as $message => $count) {
            $lines[] = "{$count}x {$message}";
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'total_targets' => $this->totalTargets,
            'success_count' => $this->successCount,
            'failure_count' => $this->failureCount,
            'invalid_tokens_removed' => $this->invalidTokensRemoved,
            'errors' => $this->errors,
            'message_id' => $this->messageId,
        ];
    }
}
