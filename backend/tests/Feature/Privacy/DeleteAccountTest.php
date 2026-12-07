<?php

namespace Tests\Feature\Privacy;

use App\Billing\StripeGateway;
use App\Enums\AssessmentStatus;
use App\Enums\LessonCardStatus;
use App\Enums\VoiceSessionStatus;
use App\Models\Assessment;
use App\Models\GrammarPoint;
use App\Models\LessonCard;
use App\Models\Mistake;
use App\Models\ReviewItem;
use App\Models\Roadmap;
use App\Models\Subscription;
use App\Models\User;
use App\Models\VoiceSession;
use Aws\CommandInterface;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Nuwave\Lighthouse\Subscriptions\Contracts\StoresSubscriptions;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;
use Tests\Support\ClearsSubscriptionStorage;
use Tests\Support\FakeStripeGateway;
use Tests\TestCase;

class DeleteAccountTest extends TestCase
{
    use ClearsSubscriptionStorage;
    use LazilyRefreshDatabase;
    use MakesGraphQLRequests;

    private const SPA_HEADERS = [
        'Origin' => 'http://localhost:3000',
        'X-Socket-ID' => '9999.8888',
    ];

    private const DELETE_ACCOUNT = /** @lang GraphQL */ '
        mutation ($password: String!, $confirmation: String!) {
            deleteAccount(password: $password, confirmation: $confirmation)
        }
    ';

    private const SUBSCRIBE_ASSESSMENT = /** @lang GraphQL */ '
        subscription ($userId: ID!) {
            assessmentReady(userId: $userId) {
                id
                status
            }
        }
    ';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'filesystems.disks.s3.bucket' => 'coach-audio',
            'assessments.key_prefix' => 'assessments',
        ]);
    }

    public function test_guests_cannot_delete_account(): void
    {
        $this->graphQL(self::DELETE_ACCOUNT, [
            'password' => 'secret',
            'confirmation' => 'DELETE',
        ])->assertGraphQLErrorMessage('Unauthenticated.');
    }

    public function test_confirmation_must_literally_equal_delete(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        Sanctum::actingAs($user);

        $response = $this->graphQL(self::DELETE_ACCOUNT, [
            'password' => 'password123',
            'confirmation' => 'delete', // lowercase
        ]);

        $this->assertSame(
            'CONFIRMATION_REQUIRED',
            $response->json('errors.0.extensions.code'),
        );
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_wrong_password_returns_password_mismatch(): void
    {
        $user = User::factory()->create(['password' => 'correct-password']);
        Sanctum::actingAs($user);

        $response = $this->graphQL(self::DELETE_ACCOUNT, [
            'password' => 'wrong-password',
            'confirmation' => 'DELETE',
        ]);

        $this->assertSame(
            'PASSWORD_MISMATCH',
            $response->json('errors.0.extensions.code'),
        );
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_it_clears_genuine_lighthouse_subscribers_before_deleting_user_row(): void
    {
        $otherUser = User::factory()->create();
        Sanctum::actingAs($otherUser);
        $otherSubscribeResponse = $this->graphQL(
            self::SUBSCRIBE_ASSESSMENT,
            ['userId' => (string) $otherUser->id],
            [],
            self::SPA_HEADERS,
        )->assertGraphQLErrorFree();
        $otherChannel = $otherSubscribeResponse->json('extensions.lighthouse_subscriptions.channel');
        $this->assertNotNull($otherChannel);

        $user = User::factory()->create(['password' => 'secret123']);
        Sanctum::actingAs($user);

        // 1. Create a genuine subscriber in Redis as AssessmentReadyChannelTest does
        $subscribeResponse = $this->graphQL(
            self::SUBSCRIBE_ASSESSMENT,
            ['userId' => (string) $user->id],
            [],
            self::SPA_HEADERS,
        )->assertGraphQLErrorFree();

        $channel = $subscribeResponse->json('extensions.lighthouse_subscriptions.channel');
        $this->assertNotNull($channel);

        /** @var StoresSubscriptions $storage */
        $storage = $this->app->make(StoresSubscriptions::class);
        $subscriber = $storage->subscriberByChannel($channel);
        $this->assertNotNull($subscriber);
        $this->assertNotNull($storage->subscriberByChannel($otherChannel));

        // 2. Set up S3 client mock
        $s3Mock = Mockery::mock(S3Client::class);
        $s3Mock->shouldReceive('deleteMatchingObjects')
            ->once()
            ->with('coach-audio', "assessments/{$user->id}/");
        $this->app->instance(S3Client::class, $s3Mock);

        // 3. Delete account
        $deleteResponse = $this->graphQL(self::DELETE_ACCOUNT, [
            'password' => 'secret123',
            'confirmation' => 'DELETE',
        ]);
        $deleteResponse->assertGraphQLErrorFree();
        $this->assertTrue($deleteResponse->json('data.deleteAccount'));

        // 4. Assert subscriber is GONE from Redis while other user's subscriber survives
        $this->assertNull($storage->subscriberByChannel($channel));
        $this->assertNotNull($storage->subscriberByChannel($otherChannel));

        // 5. Assert user row is GONE from database while other user remains
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseHas('users', ['id' => $otherUser->id]);
    }

    public function test_fk_on_delete_cascade_removes_all_associated_records(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        Sanctum::actingAs($user);

        $grammarPoint = GrammarPoint::factory()->create();

        $roadmap = Roadmap::factory()->for($user)->create();
        $card = LessonCard::factory()->for($roadmap)->for($grammarPoint)->create(['status' => LessonCardStatus::Ready]);
        $assessment = Assessment::factory()->for($user)->create(['status' => AssessmentStatus::Done]);
        $voiceSession = VoiceSession::factory()->for($user)->for($card)->create(['status' => VoiceSessionStatus::Completed]);
        $mistake = Mistake::factory()->for($user)->for($grammarPoint)->create(['session_id' => $voiceSession->id]);
        $reviewItem = ReviewItem::factory()->for($user)->for($grammarPoint)->create();

        $s3Mock = Mockery::mock(S3Client::class);
        $s3Mock->shouldReceive('deleteMatchingObjects')->once();
        $this->app->instance(S3Client::class, $s3Mock);

        $this->graphQL(self::DELETE_ACCOUNT, [
            'password' => 'secret123',
            'confirmation' => 'DELETE',
        ])->assertGraphQLErrorFree();

        // Verify FK cascades
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('roadmaps', ['id' => $roadmap->id]);
        $this->assertDatabaseMissing('lesson_cards', ['id' => $card->id]);
        $this->assertDatabaseMissing('assessments', ['id' => $assessment->id]);
        $this->assertDatabaseMissing('voice_sessions', ['id' => $voiceSession->id]);
        $this->assertDatabaseMissing('mistakes', ['id' => $mistake->id]);
        $this->assertDatabaseMissing('review_items', ['id' => $reviewItem->id]);

        // Grammar points must survive because they are shared reference data
        $this->assertDatabaseHas('grammar_points', ['id' => $grammarPoint->id]);
    }

    public function test_an_s3_failure_is_reported_and_does_not_resurrect_the_user_row(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        Sanctum::actingAs($user);

        $s3Mock = Mockery::mock(S3Client::class);
        $s3Mock->shouldReceive('deleteMatchingObjects')
            ->once()
            ->andThrow(new S3Exception('S3 delete failure', Mockery::mock(CommandInterface::class)));
        $this->app->instance(S3Client::class, $s3Mock);

        $response = $this->graphQL(self::DELETE_ACCOUNT, [
            'password' => 'secret123',
            'confirmation' => 'DELETE',
        ]);
        $response->assertGraphQLErrorFree();

        // User row is permanently deleted despite S3 exception
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_it_cancels_a_live_stripe_subscription_before_deleting_the_account(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $subscription = Subscription::factory()->for($user)->forPlan('entry')->create();

        $stripe = new FakeStripeGateway;
        $this->app->instance(StripeGateway::class, $stripe);
        Sanctum::actingAs($user);

        $this->graphQL(self::DELETE_ACCOUNT, [
            'password' => 'password123',
            'confirmation' => 'DELETE',
        ])->assertGraphQLErrorFree();

        $this->assertSame([$subscription->stripe_subscription_id], $stripe->cancellations);
        $this->assertDatabaseMissing('users', ['id' => $user->getKey()]);
    }

    public function test_a_failed_cancellation_keeps_the_account_so_billing_can_be_stopped(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $subscription = Subscription::factory()->for($user)->forPlan('entry')->create();

        $stripe = new FakeStripeGateway;
        $stripe->cancelFailure = new \RuntimeException('Stripe is unreachable');
        $this->app->instance(StripeGateway::class, $stripe);
        Sanctum::actingAs($user);

        $response = $this->graphQL(self::DELETE_ACCOUNT, [
            'password' => 'password123',
            'confirmation' => 'DELETE',
        ]);

        $this->assertSame('BILLING_CANCEL_FAILED', $response->json('errors.0.extensions.code'));
        $this->assertDatabaseHas('users', ['id' => $user->getKey()]);
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription->getKey()]);
    }

    public function test_operator_command_deletes_user_by_email(): void
    {
        $user = User::factory()->create(['email' => 'operator-test@example.com']);
        $roadmap = Roadmap::factory()->for($user)->create();

        $s3Mock = Mockery::mock(S3Client::class);
        $s3Mock->shouldReceive('deleteMatchingObjects')->once();
        $this->app->instance(S3Client::class, $s3Mock);

        $this->artisan('privacy:delete-user', ['email' => 'operator-test@example.com'])
            ->expectsOutputToContain('was permanently deleted')
            ->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('roadmaps', ['id' => $roadmap->id]);
    }

    public function test_operator_command_fails_for_unknown_email(): void
    {
        $this->artisan('privacy:delete-user', ['email' => 'nobody@example.com'])
            ->expectsOutputToContain('User with email `nobody@example.com` not found.')
            ->assertFailed();
    }

    public function test_delete_account_revokes_tokens_sessions_reset_tokens_and_active_livekit_rooms(): void
    {
        config([
            'session.driver' => 'database',
            'voice.livekit.url' => 'https://livekit.example.test',
            'voice.livekit.api_key' => 'test-key',
            'voice.livekit.api_secret' => 'test-secret-that-is-long-enough-for-hs256',
        ]);

        Http::fake([
            'https://livekit.example.test/twirp/livekit.RoomService/DeleteRoom' => Http::response([], 200),
        ]);

        $user = User::factory()->create(['password' => 'secret123']);
        $token = $user->createToken('api-client');
        Password::createToken($user);

        DB::table('sessions')->insert([
            'id' => 'other-device-session-id',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'OtherDevice',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => now()->timestamp,
        ]);

        VoiceSession::factory()->for($user)->create([
            'status' => VoiceSessionStatus::Active,
            'room_name' => 'room-active-1',
        ]);
        VoiceSession::factory()->for($user)->create([
            'status' => VoiceSessionStatus::Pending,
            'room_name' => 'room-pending-2',
        ]);
        VoiceSession::factory()->for($user)->create([
            'status' => VoiceSessionStatus::Completed,
            'room_name' => 'room-completed-3',
        ]);

        $s3Mock = Mockery::mock(S3Client::class);
        $s3Mock->shouldReceive('deleteMatchingObjects')->once();
        $this->app->instance(S3Client::class, $s3Mock);

        Sanctum::actingAs($user);

        $this->graphQL(self::DELETE_ACCOUNT, [
            'password' => 'secret123',
            'confirmation' => 'DELETE',
        ])->assertGraphQLErrorFree();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session-id']);

        Http::assertSent(fn (HttpClientRequest $request): bool => $request->url() === 'https://livekit.example.test/twirp/livekit.RoomService/DeleteRoom'
            && ($request->data()['room'] ?? null) === 'room-active-1');
        Http::assertSent(fn (HttpClientRequest $request): bool => $request->url() === 'https://livekit.example.test/twirp/livekit.RoomService/DeleteRoom'
            && ($request->data()['room'] ?? null) === 'room-pending-2');
        Http::assertNotSent(fn (HttpClientRequest $request): bool => ($request->data()['room'] ?? null) === 'room-completed-3');
    }
}
