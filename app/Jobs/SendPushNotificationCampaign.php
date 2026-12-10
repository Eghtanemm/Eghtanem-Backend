<?php

namespace App\Jobs;

use App\Services\Firebase\FcmNotificationService;
use App\Services\Notifications\PushCampaignService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class SendPushNotificationCampaign implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Never retry automatically: a retry could re-send to devices that already
     * received the notification. Failures are recorded on the campaign instead.
     */
    public int $tries = 1;

    /**
     * Large user campaigns can take a while. Keep the queue connection's
     * retry_after above this value.
     */
    public int $timeout = 600;

    public function __construct(public readonly int $campaignId)
    {
        if ($queue = config('services.fcm.queue')) {
            $this->onQueue($queue);
        }
    }

    public function uniqueId(): string
    {
        return (string) $this->campaignId;
    }

    public function handle(PushCampaignService $campaigns, FcmNotificationService $fcm): void
    {
        $campaigns->execute($this->campaignId, $fcm);
    }

    public function failed(?Throwable $exception): void
    {
        app(PushCampaignService::class)->markFailed(
            $this->campaignId,
            $exception ?? new \RuntimeException('Push campaign job failed.'),
        );
    }
}
