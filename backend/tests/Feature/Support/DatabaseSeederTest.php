<?php

namespace Tests\Feature\Support;

use App\Models\GrammarPoint;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function tearDown(): void
    {
        $this->app->detectEnvironment(fn () => 'testing');

        parent::tearDown();
    }

    public function test_the_demo_account_is_seeded_with_a_working_password_and_is_idempotent(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $user = User::query()->where('email', 'test@example.com')->sole();

        $this->assertSame('Test User', $user->name);
        $this->assertTrue(Hash::check('password', $user->password));
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotNull($user->voice_consent_at);
        $this->assertSame('en', $user->target_language);
        $this->assertNotNull($user->roadmap);
        $this->assertGreaterThan(0, $user->roadmap->lessonCards()->count());
    }

    public function test_the_demo_account_is_not_seeded_in_production(): void
    {
        // Trigger LazilyRefreshDatabase migration while still in the testing environment.
        $this->assertDatabaseCount('users', 0);

        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('db:seed', [
            '--class' => DatabaseSeeder::class,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertGreaterThan(0, GrammarPoint::query()->count());
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }
}
