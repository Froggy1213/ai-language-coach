<?php

namespace Tests\Unit\GraphQL;

use App\GraphQL\Queries\Mistakes;
use App\GraphQL\Subscriptions\SubscriptionRouter;
use App\Http\Middleware\RejectGraphQLBatching;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    public function test_lighthouse_query_cache_defaults_to_disabled(): void
    {
        $config = require base_path('config/lighthouse.php');

        // Unless explicitly opted in via env, query_cache.enable must default to false (H1).
        if (env('LIGHTHOUSE_QUERY_CACHE_ENABLE') === null) {
            $this->assertFalse($config['query_cache']['enable']);
        }

        $this->assertContains('throttle:graphql', $config['route']['middleware']);
        $this->assertContains(RejectGraphQLBatching::class, $config['route']['middleware']);
    }

    public function test_reject_graphql_batching_blocks_json_array_payloads(): void
    {
        $middleware = new RejectGraphQLBatching;

        $batchRequest = Request::create(
            '/graphql',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                ['query' => 'query { __typename }'],
                ['query' => 'query { __typename }'],
            ], JSON_THROW_ON_ERROR),
        );

        $response = $middleware->handle($batchRequest, static fn (): Response => new JsonResponse(['ok' => true]));

        $this->assertSame(400, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('BATCHING_NOT_SUPPORTED', $payload['errors'][0]['extensions']['code'] ?? null);
    }

    public function test_reject_graphql_batching_blocks_multipart_array_operations(): void
    {
        $middleware = new RejectGraphQLBatching;

        $multipartRequest = Request::create(
            '/graphql',
            'POST',
            [
                'operations' => json_encode([
                    ['query' => 'query { __typename }'],
                ], JSON_THROW_ON_ERROR),
            ],
        );

        $response = $middleware->handle($multipartRequest, static fn (): Response => new JsonResponse(['ok' => true]));

        $this->assertSame(400, $response->getStatusCode());
    }

    public function test_reject_graphql_batching_allows_single_operation_payload(): void
    {
        $middleware = new RejectGraphQLBatching;

        $singleRequest = Request::create(
            '/graphql',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['query' => 'query { __typename }'], JSON_THROW_ON_ERROR),
        );

        $response = $middleware->handle($singleRequest, static fn (): Response => new JsonResponse(['data' => ['__typename' => 'Query']]));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_subscription_auth_route_has_throttle_and_sanctum_middleware(): void
    {
        /** @var Router $router */
        $router = app('router');
        (new SubscriptionRouter)->reverb($router);

        $route = $router->getRoutes()->getByName('lighthouse.subscriptions.auth');
        $this->assertNotNull($route);
        $this->assertContains(EnsureFrontendRequestsAreStateful::class, $route->middleware());
        $this->assertContains('throttle:graphql-subscriptions-auth', $route->middleware());
    }

    public function test_auth_rate_limiters_enforce_both_ip_and_normalized_email_limits(): void
    {
        foreach (['gql-login', 'gql-forgot-password', 'gql-reset-password'] as $limiterName) {
            $limiter = RateLimiter::limiter($limiterName);
            $this->assertNotNull($limiter, "Expected rate limiter {$limiterName} to be registered.");

            $req1 = Request::create('/graphql', 'POST', [
                'query' => 'mutation ($email: String!) { login(email: $email, password: "x") { id } }',
                'variables' => ['email' => '  User@Example.COM '],
            ], [], [], ['REMOTE_ADDR' => '203.0.113.1']);

            $req2 = Request::create('/graphql', 'POST', [
                'query' => 'mutation { login(email: "user@example.com", password: "x") { id } }',
            ], [], [], ['REMOTE_ADDR' => '203.0.113.2']);

            /** @var array<int, Limit> $limits1 */
            $limits1 = $limiter($req1);
            /** @var array<int, Limit> $limits2 */
            $limits2 = $limiter($req2);

            $this->assertCount(2, $limits1);
            $this->assertCount(2, $limits2);
            $this->assertNotSame($limits1[0]->key, $limits2[0]->key);
            $this->assertSame($limits1[1]->key, $limits2[1]->key);
        }
    }

    public function test_newly_throttled_mutation_rate_limiters_are_registered(): void
    {
        foreach ([
            'graphql',
            'graphql-subscriptions-auth',
            'gql-generate-roadmap',
            'gql-select-initial-level',
            'gql-complete-lesson-card',
            'gql-confirm-custom-scenario',
            'gql-delete-custom-scenario',
            'gql-finish-voice-session',
        ] as $limiterName) {
            $this->assertNotNull(
                RateLimiter::limiter($limiterName),
                "Expected rate limiter {$limiterName} to be registered.",
            );
        }
    }

    public function test_mistakes_query_bounds_constants(): void
    {
        $this->assertSame(200, Mistakes::DEFAULT_LIMIT);
        $this->assertSame(500, Mistakes::MAX_LIMIT);
    }
}
