<?php

namespace App\Services\Firebase;

use InvalidArgumentException;

/**
 * Immutable, Firebase-agnostic description of a push notification.
 *
 * Callers build one of these and hand it to FcmNotificationService; they never
 * touch the Firebase SDK directly.
 */
final class PushMessage
{
    /**
     * Keys FCM reserves inside the data payload.
     */
    public const RESERVED_DATA_KEYS = ['from', 'notification', 'message_type', 'collapse_key'];

    public const RESERVED_DATA_KEY_PREFIXES = ['google', 'gcm'];

    /**
     * @param  array<string, string>  $data  Already normalized to string values.
     * @param  array<string, mixed>|null  $android  Raw AndroidConfig overrides.
     * @param  array<string, mixed>|null  $apns  Raw ApnsConfig overrides.
     */
    private function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
        public readonly ?string $imageUrl = null,
        public readonly ?array $android = null,
        public readonly ?array $apns = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function make(string $title, string $body, array $data = []): self
    {
        $title = trim($title);
        $body = trim($body);

        if ($title === '' || $body === '') {
            throw new InvalidArgumentException('Push notification title and body are required.');
        }

        return new self($title, $body, self::normalizeData($data));
    }

    public function withImage(?string $imageUrl): self
    {
        return new self($this->title, $this->body, $this->data, $imageUrl, $this->android, $this->apns);
    }

    /**
     * @param  array<string, mixed>  $android  e.g. ['priority' => 'high', 'notification' => ['channel_id' => 'news']]
     */
    public function withAndroidConfig(array $android): self
    {
        return new self($this->title, $this->body, $this->data, $this->imageUrl, $android, $this->apns);
    }

    /**
     * @param  array<string, mixed>  $apns  e.g. ['payload' => ['aps' => ['badge' => 1]]]
     */
    public function withApnsConfig(array $apns): self
    {
        return new self($this->title, $this->body, $this->data, $this->imageUrl, $this->android, $apns);
    }

    /**
     * FCM data payloads only accept string values; flatten everything else.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    public static function normalizeData(array $data): array
    {
        $normalized = [];

        foreach ($data as $key => $value) {
            $key = (string) $key;

            if (self::isReservedDataKey($key)) {
                throw new InvalidArgumentException("The data key [{$key}] is reserved by Firebase.");
            }

            $normalized[$key] = match (true) {
                is_string($value) => $value,
                is_bool($value) => $value ? 'true' : 'false',
                is_null($value) => '',
                is_scalar($value) => (string) $value,
                default => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            };
        }

        return $normalized;
    }

    public static function isReservedDataKey(string $key): bool
    {
        if ($key === '' || in_array(strtolower($key), self::RESERVED_DATA_KEYS, true)) {
            return true;
        }

        foreach (self::RESERVED_DATA_KEY_PREFIXES as $prefix) {
            if (str_starts_with(strtolower($key), $prefix)) {
                return true;
            }
        }

        return false;
    }
}
