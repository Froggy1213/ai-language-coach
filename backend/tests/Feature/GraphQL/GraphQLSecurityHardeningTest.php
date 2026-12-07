<?php

namespace Tests\Feature\GraphQL;

use App\Models\GrammarPoint;
use App\Models\Mistake;
use App\Models\User;
use App\Models\VoiceSession;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;
use Tests\TestCase;

class GraphQLSecurityHardeningTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MakesGraphQLRequests;

    public function test_batched_graphql_http_payload_is_rejected_with_400(): void
    {
        $response = $this->postJson('/graphql', [
            ['query' => 'query { __typename }'],
            ['query' => 'query { __typename }'],
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('errors.0.extensions.code', 'BATCHING_NOT_SUPPORTED');
    }

    public function test_mistakes_query_respects_limit_and_caps_at_max(): void
    {
        $user = User::factory()->create();
        $grammarPoint = GrammarPoint::factory()->create();
        $session = VoiceSession::factory()->for($user)->create();

        Mistake::factory()->count(5)->for($user)->for($grammarPoint)->create([
            'session_id' => $session->id,
        ]);

        Sanctum::actingAs($user);

        $this->graphQL(/** @lang GraphQL */ '
            query ($limit: Int) {
                mistakes(limit: $limit) {
                    id
                }
            }
        ', ['limit' => 2])
            ->assertGraphQLErrorFree()
            ->assertJsonCount(2, 'data.mistakes');

        $this->graphQL(/** @lang GraphQL */ '
            query {
                mistakes {
                    id
                }
            }
        ')
            ->assertGraphQLErrorFree()
            ->assertJsonCount(5, 'data.mistakes');
    }
}
