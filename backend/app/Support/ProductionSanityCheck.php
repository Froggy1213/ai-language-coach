<?php

namespace App\Support;

use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

class ProductionSanityCheck
{
    /**
     * Refuse to boot in production if unsafe development defaults or insecure configurations are active.
     *
     * @throws RuntimeException
     */
    public static function check(?Application $app = null): void
    {
        $app = $app ?? app();

        // Safety check applies strictly to production environments so local dev and testing suites run unhindered.
        if (! $app->isProduction()) {
            return;
        }

        self::assertDebugDisabled($app);
        self::assertNoDevelopmentSecrets($app);
        self::assertCorsOriginsSecure($app);
        self::assertReverbOriginsSecure($app);
        self::assertSecureSessionCookies($app);
        self::assertMailConfigured($app);
    }

    /**
     * Ensure outbound mail is configured for non-console production API requests
     * and RESEND_API_KEY is present when MAIL_MAILER=resend.
     *
     * @throws RuntimeException
     */
    public static function assertMailConfigured(?Application $app = null): void
    {
        $app = $app ?? app();
        $mailer = (string) $app['config']->get('mail.default', '');

        if (! $app->runningInConsole() && $mailer === 'log') {
            throw new RuntimeException(
                'Production sanity check failed: MAIL_MAILER must not be log in production. '.
                'The log mailer writes verification and password reset emails to logs instead of delivering them to learners. '.
                'Set MAIL_MAILER=resend (or another live transport) in your production environment.'
            );
        }

        if ($mailer === 'resend' && trim((string) $app['config']->get('services.resend.key', '')) === '') {
            throw new RuntimeException(
                'Production sanity check failed: RESEND_API_KEY must be configured when MAIL_MAILER=resend in production. '.
                'Without an API key, verification and password reset emails cannot be delivered. '.
                'Set RESEND_API_KEY in your production secrets manager.'
            );
        }
    }

    /**
     * Ensure APP_DEBUG is disabled in production.
     *
     * @throws RuntimeException
     */
    public static function assertDebugDisabled(?Application $app = null): void
    {
        $app = $app ?? app();
        $debug = $app['config']->get('app.debug');

        if (filter_var($debug, FILTER_VALIDATE_BOOLEAN) === true) {
            throw new RuntimeException(
                "Production sanity check failed: APP_DEBUG (config('app.debug')) must be false in production. ".
                'Debug mode exposes sensitive environment details, database credentials, and stack traces on error. '.
                'Set APP_DEBUG=false in your production environment or secrets manager.'
            );
        }
    }

    /**
     * Ensure APP_KEY, LIVEKIT_API_SECRET, VOICE_INTERNAL_SECRET, and Reverb credentials
     * do not match committed development defaults, and required voice secrets are present
     * for non-console production requests.
     *
     * @throws RuntimeException
     */
    public static function assertNoDevelopmentSecrets(?Application $app = null): void
    {
        $app = $app ?? app();
        $knownDefaults = array_values(self::devDefaults($app));

        $appKey = (string) $app['config']->get('app.key', '');
        if ($appKey !== '' && in_array($appKey, $knownDefaults, true)) {
            throw new RuntimeException(
                'Production sanity check failed: APP_KEY matches a committed development default from docker-compose.yml. '.
                'The application key signs encrypted cookies, sessions, and signed URLs; running with a committed key enables cookie and session forgery. '.
                "Generate a cryptographically secure key using 'php artisan key:generate --show' and configure APP_KEY in your production secrets manager."
            );
        }

        $livekitSecret = (string) $app['config']->get('voice.livekit.api_secret', '');
        if (! $app->runningInConsole() && trim($livekitSecret) === '') {
            throw new RuntimeException(
                'Production sanity check failed: LIVEKIT_API_SECRET must be configured in production. '.
                'Without it, LiveKit access tokens cannot be minted and room webhooks fail verification. '.
                'Configure LIVEKIT_API_SECRET in your production secrets manager.'
            );
        }
        if ($livekitSecret !== '' && in_array($livekitSecret, $knownDefaults, true)) {
            throw new RuntimeException(
                'Production sanity check failed: LIVEKIT_API_SECRET matches a committed development default from docker-compose.yml. '.
                'The LiveKit API secret signs learner access tokens and authenticates room webhooks; running with a committed secret compromises room access and webhook verification. '.
                "Generate a secure 32+ character secret (e.g. 'openssl rand -base64 32') and configure LIVEKIT_API_SECRET in your production secrets manager."
            );
        }

        $voiceSecret = (string) $app['config']->get('voice.internal_secret', '');
        if (! $app->runningInConsole() && trim($voiceSecret) === '') {
            throw new RuntimeException(
                'Production sanity check failed: VOICE_INTERNAL_SECRET must be configured in production. '.
                'Without it, internal voice agent callback endpoints reject every request with 503. '.
                'Configure VOICE_INTERNAL_SECRET in your production secrets manager.'
            );
        }
        if ($voiceSecret !== '' && in_array($voiceSecret, $knownDefaults, true)) {
            throw new RuntimeException(
                'Production sanity check failed: VOICE_INTERNAL_SECRET matches a committed development default from docker-compose.yml. '.
                'The voice internal secret authenticates voice agent callback endpoints (/internal/sessions/{id}/fail, /turns); running with a committed secret permits unauthorized reports. '.
                "Generate a secure secret (e.g. 'openssl rand -hex 32') and configure VOICE_INTERNAL_SECRET in your production secrets manager."
            );
        }

        $reverbApps = $app['config']->get('reverb.apps.apps', []);
        if (is_array($reverbApps)) {
            foreach ($reverbApps as $appConfig) {
                if (! is_array($appConfig)) {
                    continue;
                }

                $reverbKey = (string) ($appConfig['key'] ?? '');
                if ($reverbKey !== '' && in_array($reverbKey, $knownDefaults, true)) {
                    throw new RuntimeException(
                        'Production sanity check failed: REVERB_APP_KEY matches a committed development default from docker-compose.yml. '.
                        'Running with a committed Reverb key weakens WebSocket channel isolation. '.
                        "Generate fresh Reverb credentials using 'php artisan install:broadcasting' and configure REVERB_APP_KEY in your production secrets manager."
                    );
                }

                $reverbSecret = (string) ($appConfig['secret'] ?? '');
                if ($reverbSecret !== '' && in_array($reverbSecret, $knownDefaults, true)) {
                    throw new RuntimeException(
                        'Production sanity check failed: REVERB_APP_SECRET matches a committed development default from docker-compose.yml. '.
                        'The Reverb app secret signs private channel authorizations and server broadcasts; running with a committed secret allows forged broadcasts. '.
                        "Generate fresh Reverb credentials using 'php artisan install:broadcasting' and configure REVERB_APP_SECRET in your production secrets manager."
                    );
                }
            }
        }
    }

    /**
     * Ensure CORS allowed origins do not contain wildcard '*' in production.
     *
     * @throws RuntimeException
     */
    public static function assertCorsOriginsSecure(?Application $app = null): void
    {
        $app = $app ?? app();
        $allowedOrigins = $app['config']->get('cors.allowed_origins', []);

        self::assertOriginsListHasNoWildcard(
            $allowedOrigins,
            "Production sanity check failed: CORS_ALLOWED_ORIGINS (config('cors.allowed_origins')) cannot contain '*' in production. ".
            'Because supports_credentials is true, wildcard origins allow arbitrary websites to make credentialed cross-origin requests. '.
            "Set CORS_ALLOWED_ORIGINS to explicit allowed origin(s) (e.g. 'https://yourdomain.com') in your production environment."
        );
    }

    /**
     * Ensure Reverb allowed origins do not contain wildcard '*' in production.
     *
     * @throws RuntimeException
     */
    public static function assertReverbOriginsSecure(?Application $app = null): void
    {
        $app = $app ?? app();
        $apps = $app['config']->get('reverb.apps.apps', []);

        if (! is_array($apps)) {
            return;
        }

        foreach ($apps as $appConfig) {
            $allowedOrigins = $appConfig['allowed_origins'] ?? [];

            self::assertOriginsListHasNoWildcard(
                $allowedOrigins,
                "Production sanity check failed: REVERB_ALLOWED_ORIGINS (config('reverb.apps.apps.*.allowed_origins')) cannot contain '*' in production. ".
                'Wildcard origins allow arbitrary websites to connect to your Reverb WebSocket server. '.
                "Set REVERB_ALLOWED_ORIGINS to explicit allowed origin(s) (e.g. 'https://yourdomain.com') in your production environment."
            );
        }
    }

    private static function assertOriginsListHasNoWildcard(mixed $allowedOrigins, string $errorMessage): void
    {
        $origins = is_array($allowedOrigins)
            ? $allowedOrigins
            : (is_string($allowedOrigins) ? explode(',', $allowedOrigins) : []);

        foreach ($origins as $origin) {
            if (trim((string) $origin) === '*') {
                throw new RuntimeException($errorMessage);
            }
        }
    }

    /**
     * Ensure SESSION_SECURE_COOKIE is true in production.
     *
     * @throws RuntimeException
     */
    public static function assertSecureSessionCookies(?Application $app = null): void
    {
        $app = $app ?? app();
        $secure = $app['config']->get('session.secure');

        if (filter_var($secure, FILTER_VALIDATE_BOOLEAN) !== true) {
            throw new RuntimeException(
                "Production sanity check failed: SESSION_SECURE_COOKIE (config('session.secure')) must be true in production. ".
                'In production, session cookies must be marked Secure to ensure they are transmitted exclusively over HTTPS. '.
                'Set SESSION_SECURE_COOKIE=true in your production environment or terraform configuration.'
            );
        }
    }

    /**
     * Retrieve the known development defaults from configuration or config file.
     *
     * @return array<string, string>
     */
    public static function devDefaults(?Application $app = null): array
    {
        $app = $app ?? app();

        /** @var array<string, string>|null $defaults */
        $defaults = $app['config']->get('dev-defaults');

        if (! is_array($defaults) || empty($defaults)) {
            $path = $app->basePath('config/dev-defaults.php');
            if (file_exists($path)) {
                $defaults = require $path;
            }
        }

        return is_array($defaults) ? $defaults : [];
    }
}
