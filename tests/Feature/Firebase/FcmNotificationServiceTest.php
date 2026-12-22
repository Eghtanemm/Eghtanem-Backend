<?php

namespace Tests\Feature\Firebase;

use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\Firebase\FcmNotificationService;
use App\Services\Firebase\PushMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class FcmNotificationServiceTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $messaging;

    protected function setUp(): void
    {
        parent::setUp();

        $this->messaging = $this->mock(Messaging::class);
    }

    private function service(): FcmNotificationService
    {
        return app(FcmNotificationService::class);
    }

    private function message(array $data = []): PushMessage
    {
        return PushMessage::make('Hello', 'World', $data);
    }

    /**
     * @param  array<string, \Throwable|null>  $outcomes  token => null for success, exception for failure
     */
    private function report(array $outcomes): MulticastSendReport
    {
        $items = [];
        foreach ($outcomes as $token => $error) {
            $target = MessageTarget::with(MessageTarget::TOKEN, (string) $token);
            $items[] = $error === null
                ? SendReport::success($target, ['name' => 'projects/test/messages/'.$token])
                : SendReport::failure($target, $error);
        }

        return MulticastSendReport::withItems($items);
    }

    /**
     * Respond to every multicast call with success for all given tokens.
     */
    private function expectAllTokensAccepted(?int $times = null): void
    {
        $expectation = $this->messaging->shouldReceive('sendMulticast')
            ->andReturnUsing(fn (CloudMessage $m, array $tokens) => $this->report(array_fill_keys($tokens, null)));

        $times === null ? $expectation->atLeast()->once() : $expectation->times($times);
    }

    public function test_send_to_topic(): void
    {
        $this->messaging->shouldReceive('send')
            ->once()
            ->with(Mockery::on(function (CloudMessage $message) {
                $payload = $message->jsonSerialize();

                return $payload['topic'] === 'all_users'
                    && $payload['notification']['title'] === 'Hello'
                    && $payload['data'] === ['screen' => 'video', 'id' => '12', 'flag' => 'true'];
            }))
            ->andReturn(['name' => 'projects/test/messages/123']);

        $result = $this->service()->sendToTopic('all_users', $this->message(['screen' => 'video', 'id' => 12, 'flag' => true]));

        $this->assertTrue($result->isTopicResult());
        $this->assertTrue($result->isFullySuccessful());
        $this->assertSame('projects/test/messages/123', $result->messageId);
    }

    public function test_topic_failure_is_reported_not_thrown(): void
    {
        $this->messaging->shouldReceive('send')->once()->andThrow(new AuthenticationError('Invalid credentials'));

        $result = $this->service()->sendToTopic('news', $this->message());

        $this->assertTrue($result->isCompleteFailure());
        $this->assertSame(['Invalid credentials' => 1], $result->errors);
    }

    public function test_invalid_topic_name_is_rejected(): void
    {
        $this->messaging->shouldNotReceive('send');

        $this->expectException(InvalidArgumentException::class);
        $this->service()->sendToTopic('bad topic!', $this->message());
    }

    public function test_send_to_individual_tokens(): void
    {
        $this->expectAllTokensAccepted(1);

        $result = $this->service()->sendToTokens(['token-a', 'token-b', 'token-a'], $this->message());

        $this->assertSame(2, $result->totalTargets);
        $this->assertSame(2, $result->successCount);
        $this->assertFalse($result->hasFailures());
    }

    public function test_send_to_user_devices_only_targets_that_user(): void
    {
        $user = User::factory()->create();
        $mine = UserFcmToken::factory()->count(2)->for($user)->create()->pluck('token')->sort()->values()->all();
        UserFcmToken::factory()->create(); // someone else's device

        $this->messaging->shouldReceive('sendMulticast')
            ->once()
            ->with(Mockery::type(CloudMessage::class), Mockery::on(fn (array $tokens) => collect($tokens)->sort()->values()->all() === $mine))
            ->andReturnUsing(fn ($m, array $tokens) => $this->report(array_fill_keys($tokens, null)));

        $result = $this->service()->sendToUser($user, $this->message());

        $this->assertSame(2, $result->successCount);
    }

    public function test_user_without_devices_sends_nothing(): void
    {
        $this->messaging->shouldNotReceive('sendMulticast');

        $result = $this->service()->sendToUser(User::factory()->create(), $this->message());

        $this->assertSame(0, $result->totalTargets);
    }

    public function test_invalid_and_unregistered_tokens_are_removed(): void
    {
        $user = User::factory()->create();
        $valid = UserFcmToken::factory()->for($user)->create();
        $invalid = UserFcmToken::factory()->for($user)->create();
        $unregistered = UserFcmToken::factory()->for($user)->create();

        $this->messaging->shouldReceive('sendMulticast')->once()->andReturn($this->report([
            $valid->token => null,
            $invalid->token => new InvalidArgument('The registration token is not a valid FCM registration token'),
            $unregistered->token => new NotFound('Requested entity was not found.'),
        ]));

        $result = $this->service()->sendToUser($user, $this->message());

        $this->assertSame(3, $result->totalTargets);
        $this->assertSame(1, $result->successCount);
        $this->assertSame(2, $result->failureCount);
        $this->assertSame(2, $result->invalidTokensRemoved);
        $this->assertModelExists($valid);
        $this->assertModelMissing($invalid);
        $this->assertModelMissing($unregistered);
    }

    public function test_transient_failures_keep_tokens(): void
    {
        $record = UserFcmToken::factory()->create();

        $this->messaging->shouldReceive('sendMulticast')->once()->andReturn($this->report([
            $record->token => new ServerUnavailable('Service unavailable'),
        ]));

        $result = $this->service()->sendToUser($record->user_id, $this->message());

        $this->assertSame(1, $result->failureCount);
        $this->assertSame(0, $result->invalidTokensRemoved);
        $this->assertModelExists($record);
    }

    public function test_firebase_exception_for_a_batch_marks_batch_failed(): void
    {
        UserFcmToken::factory()->count(3)->for($user = User::factory()->create())->create();

        $this->messaging->shouldReceive('sendMulticast')->once()->andThrow(new AuthenticationError('Invalid credentials'));

        $result = $this->service()->sendToUser($user, $this->message());

        $this->assertSame(3, $result->totalTargets);
        $this->assertSame(3, $result->failureCount);
        $this->assertTrue($result->isCompleteFailure());
        $this->assertSame(['Invalid credentials' => 3], $result->errors);
        $this->assertSame(3, UserFcmToken::count());
    }

    public function test_tokens_are_sent_in_batches_of_500(): void
    {
        $tokens = array_map(fn ($i) => "token-{$i}", range(1, 1201));
        $batchSizes = [];

        $this->messaging->shouldReceive('sendMulticast')
            ->times(3)
            ->andReturnUsing(function ($m, array $batch) use (&$batchSizes) {
                $batchSizes[] = count($batch);

                return $this->report(array_fill_keys($batch, null));
            });

        $result = $this->service()->sendToTokens($tokens, $this->message());

        $this->assertSame([500, 500, 201], $batchSizes);
        $this->assertSame(1201, $result->successCount);
    }

    public function test_multiple_users_are_streamed_in_batches(): void
    {
        $users = User::factory()->count(3)->create();
        foreach ($users as $user) {
            UserFcmToken::factory()->count(200)->for($user)->create();
        }
        $batchSizes = [];

        $this->messaging->shouldReceive('sendMulticast')
            ->andReturnUsing(function ($m, array $batch) use (&$batchSizes) {
                $batchSizes[] = count($batch);

                return $this->report(array_fill_keys($batch, null));
            });

        $result = $this->service()->sendToUsers($users, $this->message());

        $this->assertSame([500, 100], $batchSizes);
        $this->assertSame(600, $result->successCount);
    }

    public function test_reserved_data_keys_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PushMessage::make('Hi', 'There', ['google.foo' => 'x']);
    }
}
