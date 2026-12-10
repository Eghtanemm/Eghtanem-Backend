<?php

namespace App\Models;

use App\Enums\PushCampaignStatus;
use App\Enums\PushTargetType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushNotificationCampaign extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'body',
        'target_type',
        'target_value',
        'target_user_ids',
        'data',
        'status',
        'total_recipients',
        'successful_sends',
        'failed_sends',
        'invalid_tokens_removed',
        'firebase_message_id',
        'error_summary',
        'sent_by',
        'started_at',
        'sent_at',
    ];

    protected $casts = [
        'target_type' => PushTargetType::class,
        'status' => PushCampaignStatus::class,
        'target_user_ids' => 'array',
        'data' => 'array',
        'total_recipients' => 'integer',
        'successful_sends' => 'integer',
        'failed_sends' => 'integer',
        'invalid_tokens_removed' => 'integer',
        'started_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    protected $attributes = [
        'status' => 'pending',
        'successful_sends' => 0,
        'failed_sends' => 0,
        'invalid_tokens_removed' => 0,
    ];

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
