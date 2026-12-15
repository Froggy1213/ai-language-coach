<?php

namespace Tests\Feature\Support;

use App\Providers\AppServiceProvider;
use App\Support\ProductionSanityCheck;
use Aws\S3\S3Client;
use Illuminate\Foundation\Application;
use Nuwave\Lighthouse\Schema\TypeRegistry;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

class ProductionSanityCheckTest extends TestCase
{
    protected function tearDown(): void
    {
        // Explicitly restore testing environment and console state so subsequent tests are never contaminated.
        $this->app->detectEnvironment(fn () => 'testing');
        $this->setRunningInConsole(null);

        parent::tearDown();
    }

    /**
     * Parity test: verify that backend/config/dev-defaults.php stays in lockstep
     * with the interpolation defaults committed in docker-compose.yml.
     */
    public function test_dev_defaults_match_docker_compose_interpolation_defaults(): void
    {
        $composePath = base_path('../docker-compose.yml');
        $this->assertFileExists($composePath, 'docker-compose.yml must exist at repository root.');

        $composeContent = (string) file_get_contents($composePath);

        $keysToVerify = [
            'app_key' => 'APP_KEY',
            'livekit_api_secret' => 'LIVEKIT_API_SECRET',
            'voice_internal_secret' => 'VOICE_INTERNAL_SECRET',
            'reverb_app_key' => 'REVERB_APP_KEY',
            'reverb_app_secret' => 'REVERB_APP_SECRET',
        ];

        $parsedDefaults = [];
        foreach ($keysToVerify as $configKey => $envVar) {
            $pattern = '/\$\{'.preg_quote($envVar, '/').':-([^}\s]+)\}/';
            $matched = preg_match_all($pattern, $composeContent, $matches);

            $this->assertGreaterThan(
                0,
                $matched,
                "Failed to find default interpolation for \${$envVar}:-...} in docker-compose.yml."
            );

            $uniqueValues = array_unique($matches[1]);
            $this->assertCount(
                1,
                $uniqueValues,
                "Conflicting defaults found for {$envVar} in docker-compose.yml: ".implode(', ', $uniqueValues)
            );

            $parsedDefaults[$configKey] = $uniqueValues[0];
        }

        $configDefaults = config('dev-defaults');
        $this->assertIsArray($configDefaults, 'config/dev-defaults.php must return an array.');

        foreach ($keysToVerify as $configKey => $envVar) {
            $this->assertSame(
                $parsedDefaults[$configKey],
                $configDefaults[$configKey] ?? null,
                "dev-defaults.php key '{$configKey}' has drifted from \${$envVar}:-...} in docker-compose.yml."
            );
        }
    }

    /**
     * Verify that a valid, production-hardened environment passes sanity check without error.
     */
    public function test_passes_when_production_environment_is_correctly_configured(): void
    {
        $this->configureValidProduction();

        $this->assertTrue($this->app->isProduction());

        // Should execute smoothly with no exception thrown
        ProductionSanityCheck::check($this->app);
    }

    /**
     * Condition (a): APP_DEBUG must not be true in production.
     */
    public function test_condition_a_refuses_to_boot_when_app_debug_is_true(): void
    {
        $this->configureValidProduction();
        config(['app.debug' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_DEBUG');

        ProductionSanityCheck::check($this->app);
    }

    /**
     * Condition (b): APP_KEY must not equal committed docker-compose default.
     */
    public function test_condition_b_refuses_to_boot_when_app_key_is_dev_default(): void
    {
        $this->configureValidProduction();
        config(['app.key' => (string) config('dev-defaults.app_key')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_KEY');

        ProductionSanityCheck::check($this->app);
    }

    /**
     * Condition (b): LIVEKIT_API_SECRET must not equal committed docker-compose default.
     */
    public function test_condition_b_refuses_to_boot_when_livekit_api_secret_is_dev_default(): void
    {
        $this->configureValidProduction();
        config(['voice.livekit.api_secret' => (string) config('dev-defaults.livekit_api_secret')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('LIVEKIT_API_SECRET');

        ProductionSanityCheck::check($this->app);
    }

    /**
     * Condition (b): VOICE_INTERNAL_SECRET must not equal committed docker-compose default.
     */
    public function test_condition_b_refuses_to_boot_when_voice_internal_secret_is_dev_default(): void
    {
        $this->configureValidProduction();
        config(['voice.internal_secret' => (string) config('dev-defaults.voice_internal_secret')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('VOICE_INTERNAL_SECRET');

        ProductionSanityCheck::check($this->app);
    }

    /**
     * Condition (c): cors.allowed_origins must not contain wildcard '*' (array format).
     */
    public function test_condition_c_refuses_to_boot_when_cors_allowed_origins_contains_wildcard_array(): void
    {
        $this->configureValidProduction();
        config(['cors.allowed_origins' => ['https://app.example.com', '*']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CORS_ALLOWED_ORIGINS');

        ProductionSanityCheck::check($this->app);
    }

    /**
     * Condition: reverb.apps.apps.*.allowed_origins must not contain wildcard '*' in production.
     */
    public function test_refuses_to_boot_when_reverb_allowed_origins_contains_wildcard(): void
    {
        $this->configureValidProduction();
        config(['reverb.apps.apps.0.allowed_origins' => ['*']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REVERB_ALLOWED_ORIGINS');

        ProductionSanityCheck::check($this->app);
    }

    /**
     * Condition (c): cors.allowed_origins must not contain wildcard '*' (string format).
     */
    public function test_condition_c_refuses_to_boot_when_cors_allowed_origins_contains_wildcard_string(): void
    {
        $this->configureValidProduction();
        config(['cors.allowed_origins' => '*']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CORS_ALLOWED_ORIGINS');

        ProductionSanityCheck::check($this->app);
    }

    /**
     * Condition (d): SESSION_SECURE_COOKIE must be true in production (testing false value).
     */
    public function test_condition_d_refuses_to_boot_when_session_secure_cookie_is_false(): void
    {
        $this->configureValidProduction();
        config(['session.secure' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SESSION_SECURE_COOKIE');

        ProductionSanityCheck::check($this->app);
    }

    /**
     * Condition (d): SESSION_SECURE_COOKIE must be true in production (testing null value).
     */
    public function test_condition_d_refuses_to_boot_when_session_secure_cookie_is_null(): void
    {
        $this->configureValidProduction();
        config(['session.secure' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SESSION_SECURE_COOKIE');

        ProductionSanityCheck::check($this->app);
    }

    public function test_refuses_to_boot_when_resend_mailer_has_empty_api_key_in_production(): void
    {
        $this->configureValidProduction();
        config([
            'mail.default' => 'resend',
            'services.resend.key' => '',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('RESEND_API_KEY');

        ProductionSanityCheck::check($this->app);
    }

    public function test_passes_when_resend_mailer_has_api_key_configured_in_production(): void
    {
        $this->configureValidProduction();
        config([
            'mail.default' => 'resend',
            'services.resend.key' => 're_live_configured_key',
        ]);

        ProductionSanityCheck::check($this->app);

        $this->assertTrue(true);
    }

    public function test_refuses_to_boot_when_reverb_app_key_is_dev_default(): void
    {
        $this->configureValidProduction();
        config(['reverb.apps.apps.0.key' => (string) config('dev-defaults.reverb_app_key')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REVERB_APP_KEY');

        ProductionSanityCheck::check($this->app);
    }

    public function test_refuses_to_boot_when_reverb_app_secret_is_dev_default(): void
    {
        $this->configureValidProduction();
        config(['reverb.apps.apps.0.secret' => (string) config('dev-defaults.reverb_app_secret')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REVERB_APP_SECRET');

        ProductionSanityCheck::check($this->app);
    }

    public function test_non_console_production_refuses_empty_livekit_api_secret(): void
    {
        $this->configureValidProduction();
        $this->setRunningInConsole(false);
        config(['voice.livekit.api_secret' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('LIVEKIT_API_SECRET');

        ProductionSanityCheck::check($this->app);
    }

    public function test_non_console_production_refuses_empty_voice_internal_secret(): void
    {
        $this->configureValidProduction();
        $this->setRunningInConsole(false);
        config(['voice.internal_secret' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('VOICE_INTERNAL_SECRET');

        ProductionSanityCheck::check($this->app);
    }

    public function test_non_console_production_refuses_log_mailer(): void
    {
        $this->configureValidProduction();
        $this->setRunningInConsole(false);
        config(['mail.default' => 'log']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MAIL_MAILER');

        ProductionSanityCheck::check($this->app);
    }

    public function test_console_production_allows_empty_voice_secrets_and_log_mailer(): void
    {
        $this->configureValidProduction();
        $this->setRunningInConsole(true);
        config([
            'voice.livekit.api_secret' => '',
            'voice.internal_secret' => '',
            'mail.default' => 'log',
        ]);

        ProductionSanityCheck::check($this->app);

        $this->assertTrue(true);
    }

    /**
     * Verify that non-production environments (local/testing) are completely unhindered by dev defaults.
     */
    public function test_does_not_throw_in_non_production_environments_even_with_dev_defaults(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->assertFalse($this->app->isProduction());

        // In local/testing, all dev defaults are expected to be present and active
        config([
            'app.debug' => true,
            'app.key' => (string) config('dev-defaults.app_key'),
            'voice.livekit.api_secret' => (string) config('dev-defaults.livekit_api_secret'),
            'voice.internal_secret' => (string) config('dev-defaults.voice_internal_secret'),
            'cors.allowed_origins' => ['*'],
            'session.secure' => false,
        ]);

        // Must return cleanly without exception
        ProductionSanityCheck::check($this->app);
    }

    /**
     * Verify that AppServiceProvider boots and triggers the production sanity check.
     */
    public function test_app_service_provider_triggers_sanity_check_during_boot(): void
    {
        $this->configureValidProduction();
        config(['app.debug' => true]);

        $provider = new AppServiceProvider($this->app);
        $typeRegistry = $this->app->make(TypeRegistry::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_DEBUG');

        $provider->boot($typeRegistry);
    }

    /**
     * Verify that S3Client falls back to the AWS default credential chain when static keys are empty.
     */
    public function test_s3_client_uses_default_credential_chain_when_static_keys_are_empty(): void
    {
        $envVars = ['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN'];
        $previous = [];
        foreach ($envVars as $var) {
            $previous[$var] = [
                'getenv' => getenv($var),
                'env_exists' => array_key_exists($var, $_ENV),
                'env' => $_ENV[$var] ?? null,
                'server_exists' => array_key_exists($var, $_SERVER),
                'server' => $_SERVER[$var] ?? null,
            ];
        }

        config([
            'filesystems.disks.s3.key' => '',
            'filesystems.disks.s3.secret' => '',
            'filesystems.disks.s3.region' => 'ap-northeast-1',
        ]);

        try {
            putenv('AWS_ACCESS_KEY_ID=task-role-env-key');
            putenv('AWS_SECRET_ACCESS_KEY=task-role-env-secret');
            putenv('AWS_SESSION_TOKEN');
            $_ENV['AWS_ACCESS_KEY_ID'] = 'task-role-env-key';
            $_ENV['AWS_SECRET_ACCESS_KEY'] = 'task-role-env-secret';
            $_SERVER['AWS_ACCESS_KEY_ID'] = 'task-role-env-key';
            $_SERVER['AWS_SECRET_ACCESS_KEY'] = 'task-role-env-secret';
            unset($_ENV['AWS_SESSION_TOKEN'], $_SERVER['AWS_SESSION_TOKEN']);

            $this->app->forgetInstance(S3Client::class);

            /** @var S3Client $client */
            $client = $this->app->make(S3Client::class);
            $credentials = $client->getCredentials()->wait();

            $this->assertSame('task-role-env-key', $credentials->getAccessKeyId());
            $this->assertSame('task-role-env-secret', $credentials->getSecretKey());
        } finally {
            foreach ($envVars as $var) {
                $state = $previous[$var];
                if ($state['getenv'] === false) {
                    putenv($var);
                } else {
                    putenv($var.'='.$state['getenv']);
                }

                if ($state['env_exists']) {
                    $_ENV[$var] = $state['env'];
                } else {
                    unset($_ENV[$var]);
                }

                if ($state['server_exists']) {
                    $_SERVER[$var] = $state['server'];
                } else {
                    unset($_SERVER[$var]);
                }
            }

            $this->app->forgetInstance(S3Client::class);
        }
    }

    /**
     * Helper to set up a known-good production configuration.
     */
    private function configureValidProduction(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        config([
            'app.debug' => false,
            'app.key' => 'base64:cHJvZHVjdGlvbmtleXRlc3QxMjM0NTY3ODkwMTIzNDU2Nw==',
            'voice.livekit.api_secret' => 'production_livekit_secret_at_least_32_chars_long',
            'voice.internal_secret' => 'production_voice_internal_secret_at_least_32_chars_long',
            'reverb.apps.apps.0.key' => 'production_reverb_app_key',
            'reverb.apps.apps.0.secret' => 'production_reverb_app_secret',
            'mail.default' => 'resend',
            'services.resend.key' => 're_live_configured_key',
            'cors.allowed_origins' => ['https://app.example.com'],
            'session.secure' => true,
        ]);
    }

    private function setRunningInConsole(?bool $runningInConsole): void
    {
        $property = new ReflectionProperty(Application::class, 'isRunningInConsole');
        $property->setValue($this->app, $runningInConsole);
    }
}
