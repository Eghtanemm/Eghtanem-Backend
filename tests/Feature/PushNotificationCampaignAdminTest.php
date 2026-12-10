<?php

namespace Tests\Feature;

use App\Enums\PushCampaignStatus;
use App\Enums\PushTargetType;
use App\Filament\Resources\PushNotificationCampaignResource;
use App\Filament\Resources\PushNotificationCampaignResource\Pages\CreatePushNotificationCampaign;
use App\Filament\Resources\PushNotificationCampaignResource\Pages\ListPushNotificationCampaigns;
use App\Filament\Resources\PushNotificationCampaignResource\Pages\ViewPushNotificationCampaign;
use App\Jobs\SendPushNotificationCampaign;
use App\Models\PushNotificationCampaign;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\Firebase\FcmNotificationService;
use App\Services\Notifications\PushCampaignService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PushNotificationCampaignAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();

        // Filament only lets non-FilamentUser models in when APP_ENV=local; access is
        // then enforced by App\Http\Middleware\AdminMiddleware, which is what we test.
        config(['app.env' => 'local']);
    }

    public function test_non_admin_cannot_access_push_notifications(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']));

        $this->get(PushNotificationCampaignResource::getUrl('index'))->assertForbidden();
        $this->get(PushNotificationCampaignResource::getUrl('create'))->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(PushNotificationCampaignResource::getUrl('index'))->assertRedirect();
    }

    public function test_admin_can_open_pages(): void
    {
        $this->actingAs($this->admin);
        $campaign = PushNotificationCampaign::create([
            'title' => 'T', 'body' => 'B', 'target_type' => PushTargetType::ALL_USERS, 'target_value' => 'all_users',
        ]);

        $this->get(PushNotificationCampaignResource::getUrl('index'))->assertOk();
        $this->get(PushNotificationCampaignResource::getUrl('create'))->assertOk();
        $this->get(PushNotificationCampaignResource::getUrl('view', ['record' => $campaign]))->assertOk();
    }

    public function test_admin_can_send_to_all_users_via_topic(): void
    {
        Queue::fake();
        $this->actingAs($this->admin);

        Livewire::test(CreatePushNotificationCampaign::class)
            ->fillForm([
                'target_type' => PushTargetType::ALL_USERS->value,
                'title' => 'New lesson',
                'body' => 'A new lesson is available',
                'data' => '{"screen": "lesson", "lesson_id": 5}',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $campaign = PushNotificationCampaign::sole();
        $this->assertSame(PushTargetType::ALL_USERS, $campaign->target_type);
        $this->assertSame('all_users', $campaign->target_value);
        $this->assertSame(['screen' => 'lesson', 'lesson_id' => 5], $campaign->data);
        $this->assertSame(PushCampaignStatus::PENDING, $campaign->status);
        $this->assertSame($this->admin->id, $campaign->sent_by);

        Queue::assertPushed(SendPushNotificationCampaign::class, fn ($job) => $job->campaignId === $campaign->id);
    }

    public function test_admin_can_send_to_selected_users(): void
    {
        Queue::fake();
        $this->actingAs($this->admin);
        $users = User::factory()->count(2)->create();

        Livewire::test(CreatePushNotificationCampaign::class)
            ->fillForm([
                'target_type' => PushTargetType::USERS->value,
                'target_user_ids' => $users->pluck('id')->all(),
                'title' => 'Hi',
                'body' => 'Personal message',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $campaign = PushNotificationCampaign::sole();
        $this->assertSame(PushTargetType::USERS, $campaign->target_type);
        $this->assertEqualsCanonicalizing($users->pluck('id')->all(), $campaign->target_user_ids);
        Queue::assertPushed(SendPushNotificationCampaign::class);
    }

    public function test_admin_can_send_to_custom_topic(): void
    {
        Queue::fake();
        $this->actingAs($this->admin);

        Livewire::test(CreatePushNotificationCampaign::class)
            ->fillForm([
                'target_type' => PushTargetType::TOPIC->value,
                'target_value' => 'quran_lessons',
                'title' => 'Topic',
                'body' => 'For subscribers',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('quran_lessons', PushNotificationCampaign::sole()->target_value);
    }

    public function test_form_validation(): void
    {
        Queue::fake();
        $this->actingAs($this->admin);

        Livewire::test(CreatePushNotificationCampaign::class)
            ->fillForm(['target_type' => PushTargetType::USERS->value, 'title' => '', 'body' => ''])
            ->call('create')
            ->assertHasFormErrors(['target_user_ids' => 'required', 'title' => 'required', 'body' => 'required']);

        Livewire::test(CreatePushNotificationCampaign::class)
            ->fillForm(['target_type' => PushTargetType::TOPIC->value, 'target_value' => 'bad topic!', 'title' => 'a', 'body' => 'b'])
            ->call('create')
            ->assertHasFormErrors(['target_value']);

        Livewire::test(CreatePushNotificationCampaign::class)
            ->fillForm(['target_type' => PushTargetType::ALL_USERS->value, 'title' => 'a', 'body' => 'b', 'data' => '[1,2]'])
            ->call('create')
            ->assertHasFormErrors(['data']);

        Livewire::test(CreatePushNotificationCampaign::class)
            ->fillForm(['target_type' => PushTargetType::ALL_USERS->value, 'title' => 'a', 'body' => 'b', 'data' => '{"from": "x"}'])
            ->call('create')
            ->assertHasFormErrors(['data']);

        $this->assertSame(0, PushNotificationCampaign::count());
        Queue::assertNothingPushed();
    }

    public function test_history_lists_campaigns(): void
    {
        $this->actingAs($this->admin);
        $campaigns = collect(['One', 'Two'])->map(fn ($title) => PushNotificationCampaign::create([
            'title' => $title, 'body' => 'B', 'target_type' => PushTargetType::TOPIC, 'target_value' => 'news',
        ]));

        Livewire::test(ListPushNotificationCampaigns::class)
            ->assertCanSeeTableRecords($campaigns);
    }

    public function test_topic_campaign_is_sent_and_recorded_as_accepted(): void
    {
        $this->actingAs($this->admin);
        $this->mock(Messaging::class)
            ->shouldReceive('send')
            ->once()
            ->with(Mockery::on(fn (CloudMessage $m) => $m->jsonSerialize()['topic'] === 'all_users'))
            ->andReturn(['name' => 'projects/test/messages/42']);

        Livewire::test(CreatePushNotificationCampaign::class)
            ->fillForm(['target_type' => PushTargetType::ALL_USERS->value, 'title' => 'Hello', 'body' => 'All'])
            ->call('create')
            ->assertHasNoFormErrors();

        $campaign = PushNotificationCampaign::sole();
        $this->assertSame(PushCampaignStatus::SENT, $campaign->status);
        $this->assertNull($campaign->total_recipients);
        $this->assertSame('projects/test/messages/42', $campaign->firebase_message_id);
        $this->assertNotNull($campaign->sent_at);

        Livewire::test(ViewPushNotificationCampaign::class, ['record' => $campaign->getRouteKey()])
            ->assertSee('FCM does not report per-device delivery for topics');
    }

    public function test_user_campaign_records_partial_failure_and_hides_tokens(): void
    {
        $this->actingAs($this->admin);
        $user = User::factory()->create();
        $good = UserFcmToken::factory()->for($user)->create();
        $dead = UserFcmToken::factory()->for($user)->create();

        $this->mock(Messaging::class)
            ->shouldReceive('sendMulticast')
            ->once()
            ->andReturn(MulticastSendReport::withItems([
                SendReport::success(MessageTarget::with(MessageTarget::TOKEN, $good->token), ['name' => 'x']),
                SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, $dead->token), new NotFound('Requested entity was not found.')),
            ]));

        Livewire::test(CreatePushNotificationCampaign::class)
            ->fillForm([
                'target_type' => PushTargetType::USERS->value,
                'target_user_ids' => [$user->id],
                'title' => 'Hello',
                'body' => 'You',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $campaign = PushNotificationCampaign::sole();
        $this->assertSame(PushCampaignStatus::PARTIALLY_FAILED, $campaign->status);
        $this->assertSame(2, $campaign->total_recipients);
        $this->assertSame(1, $campaign->successful_sends);
        $this->assertSame(1, $campaign->failed_sends);
        $this->assertSame(1, $campaign->invalid_tokens_removed);
        $this->assertStringContainsString('Requested entity was not found.', $campaign->error_summary);
        $this->assertModelMissing($dead);

        Livewire::test(ViewPushNotificationCampaign::class, ['record' => $campaign->getRouteKey()])
            ->assertSee('Requested entity was not found.')
            ->assertDontSee($good->token)
            ->assertDontSee($dead->token);
    }

    public function test_campaign_to_users_without_devices_fails_cleanly(): void
    {
        $this->actingAs($this->admin);
        $this->mock(Messaging::class)->shouldNotReceive('sendMulticast');

        $campaign = app(PushCampaignService::class)->createAndDispatch([
            'title' => 'Hi', 'body' => 'There', 'target_type' => 'users', 'target_user_ids' => [User::factory()->create()->id],
        ], $this->admin);

        $campaign->refresh();
        $this->assertSame(PushCampaignStatus::FAILED, $campaign->status);
        $this->assertSame('None of the selected users has a registered device.', $campaign->error_summary);
    }

    public function test_firebase_failure_marks_campaign_failed(): void
    {
        $this->mock(Messaging::class)->shouldReceive('send')->andThrow(new AuthenticationError('Invalid service account'));

        $campaign = app(PushCampaignService::class)->createAndDispatch([
            'title' => 'Hi', 'body' => 'There', 'target_type' => 'topic', 'target_value' => 'news',
        ], $this->admin);

        $campaign->refresh();
        $this->assertSame(PushCampaignStatus::FAILED, $campaign->status);
        $this->assertStringContainsString('Invalid service account', $campaign->error_summary);
        $this->assertNull($campaign->sent_at);
    }

    public function test_campaign_is_never_executed_twice(): void
    {
        Queue::fake();
        $messaging = $this->mock(Messaging::class);
        $messaging->shouldReceive('send')->once()->andReturn(['name' => 'projects/test/messages/1']);

        $campaign = app(PushCampaignService::class)->createAndDispatch([
            'title' => 'Hi', 'body' => 'There', 'target_type' => 'all_users',
        ], $this->admin);

        $job = new SendPushNotificationCampaign($campaign->id);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);

        $this->assertSame(PushCampaignStatus::SENT, $campaign->fresh()->status);
    }

    public function test_service_is_resolvable_from_container(): void
    {
        $this->mock(Messaging::class);

        $this->assertInstanceOf(FcmNotificationService::class, app(FcmNotificationService::class));
    }
}
