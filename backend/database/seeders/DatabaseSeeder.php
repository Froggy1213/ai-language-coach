<?php

namespace Database\Seeders;

use App\Enums\CefrLevel;
use App\Grammar\RoadmapGenerator;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(GrammarPointSeeder::class);

        if (app()->isProduction()) {
            return;
        }

        // The demo account is seeded directly rather than through UserFactory:
        // the production image installs Composer with --no-dev, and the factory
        // calls Faker, which is a dev dependency. `db:seed` must work inside the
        // deployed `api` container, not only in a checkout with dev packages.
        $user = User::query()->updateOrCreate(
            ['email' => 'test@example.com'],
            [
                'name' => 'Test User',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
                'voice_consent_at' => now(),
                'target_language' => 'en',
                'current_level' => CefrLevel::A1,
                'timezone' => 'UTC',
            ],
        );

        // The demo learner needs a roadmap for the home screen, the roadmap
        // smoke test, and the lesson CTA. Generation is idempotent: a second
        // seed returns the existing active roadmap instead of replacing it.
        app(RoadmapGenerator::class)->generate($user);
    }
}
