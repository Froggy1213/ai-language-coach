<?php

namespace App\Providers;

use App\Assessments\AssessmentAudioStorage;
use App\Assessments\CefrAssessor;
use App\Assessments\DeepSeekCefrAssessor;
use App\Assessments\S3AssessmentAudioStorage;
use App\Billing\StripeGateway;
use App\Billing\StripeSdkGateway;
use App\Enums\AssessmentStatus;
use App\Enums\BillingInterval;
use App\Enums\CefrLevel;
use App\Enums\LessonCardStatus;
use App\Enums\LevelSource;
use App\Enums\RoadmapStatus;
use App\Enums\VoiceSessionKind;
use App\Enums\VoiceSessionStatus;
use App\GraphQL\Types\NativeEnumType;
use App\GraphQL\Validation\ValidationRulesProvider;
use App\Mistakes\DeepSeekGoalReviewer;
use App\Mistakes\DeepSeekMistakeAnalyzer;
use App\Mistakes\GoalReviewer;
use App\Mistakes\MistakeAnalyzer;
use App\Scenarios\DeepSeekScenarioDrafter;
use App\Scenarios\ScenarioDrafter;
use App\Support\ProductionSanityCheck;
use App\Voice\LiveKitToken;
use Aws\S3\S3Client;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Nuwave\Lighthouse\Schema\TypeRegistry;
use Nuwave\Lighthouse\Support\Contracts\ProvidesValidationRules;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Built from the `s3` disk so the credentials live in one place. The
        // Laravel filesystem driver needs league/flysystem-aws-s3-v3, which the
        // presigned-POST flow does not: it needs the SDK's signing, not its
        // storage adapter (README, decision 12).
        $this->app->singleton(S3Client::class, function (Application $app): S3Client {
            /** @var array<string, mixed> $disk */
            $disk = $app['config']->get('filesystems.disks.s3', []);

            $config = [
                'version' => 'latest',
                'region' => $disk['region'] ?: 'us-east-1',
            ];

            // Only supply static credentials when configured; on ECS the task
            // role supplies them via the SDK's default credential chain, and an
            // empty key pair disables that chain.
            $key = (string) ($disk['key'] ?? '');
            $secret = (string) ($disk['secret'] ?? '');

            if ($key !== '' && $secret !== '') {
                $config['credentials'] = [
                    'key' => $key,
                    'secret' => $secret,
                ];
            }

            if (filled($disk['endpoint'] ?? null)) {
                $config['endpoint'] = $disk['endpoint'];
                $config['use_path_style_endpoint'] = (bool) ($disk['use_path_style_endpoint'] ?? false);
            }

            return new S3Client($config);
        });

        $this->app->bind(AssessmentAudioStorage::class, fn (Application $app): S3AssessmentAudioStorage => new S3AssessmentAudioStorage(
            client: $app->make(S3Client::class),
            bucket: (string) $app['config']->get('filesystems.disks.s3.bucket'),
            browserEndpoint: $app['config']->get('filesystems.disks.s3.public_endpoint'),
        ));

        $this->app->bind(CefrAssessor::class, DeepSeekCefrAssessor::class);
        $this->app->bind(MistakeAnalyzer::class, DeepSeekMistakeAnalyzer::class);
        $this->app->bind(GoalReviewer::class, DeepSeekGoalReviewer::class);
        $this->app->bind(ScenarioDrafter::class, DeepSeekScenarioDrafter::class);

        // Stripe is behind an interface so billing tests can assert what was
        // sold without a network call, and so a misconfigured key fails in one
        // place with BILLING_NOT_CONFIGURED rather than inside the SDK.
        $this->app->bind(StripeGateway::class, fn (Application $app): StripeSdkGateway => new StripeSdkGateway(
            (string) $app['config']->get('billing.secret'),
        ));

        // LiveKit access tokens and the server API calls that dispatch the voice
        // agent (plan §5). A singleton because LiveKitApi wraps it and both read
        // the same key pair from `config/voice.php`.
        $this->app->singleton(LiveKitToken::class, fn (): LiveKitToken => new LiveKitToken(
            apiKey: (string) $this->app['config']->get('voice.livekit.api_key'),
            apiSecret: (string) $this->app['config']->get('voice.livekit.api_secret'),
        ));

        // Lighthouse builds its validation rules — including the query depth
        // limit — from `lighthouse.security`. Its stock QueryDepth rule counts the
        // standard introspection query as deeper than any product query, which
        // would refuse the introspection Lighthouse's own test helper performs;
        // the replacement mirrors webonyx's handling of `__schema`. `extend`, not
        // `bind`, because Lighthouse registers its own binding after this provider.
        $this->app->extend(
            ProvidesValidationRules::class,
            fn (): ProvidesValidationRules => new ValidationRulesProvider($this->app['config']),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(TypeRegistry $typeRegistry): void
    {
        // Refuse to boot in production if unsafe development defaults or insecure
        // configurations are active, failing fast before traffic is accepted.
        ProductionSanityCheck::check($this->app);

        // The Deepgram package issues its own HTTP request, so the limit for a
        // batch transcription is global rather than per call: the framework
        // default of 30 seconds is shorter than a long recording takes, and the
        // assessment job would burn its attempts on timeouts.
        Http::globalOptions([
            'connect_timeout' => 5,
            'timeout' => (int) config('assessments.transcription_timeout_seconds'),
        ]);

        // Exposed through the registry rather than the SDL so the values on the
        // wire stay the backed values (`active`), not the case names (`Active`).
        $typeRegistry->register(new NativeEnumType(CefrLevel::class));
        $typeRegistry->register(new NativeEnumType(RoadmapStatus::class));
        $typeRegistry->register(new NativeEnumType(LessonCardStatus::class));
        $typeRegistry->register(new NativeEnumType(AssessmentStatus::class));
        $typeRegistry->register(new NativeEnumType(VoiceSessionStatus::class));
        $typeRegistry->register(new NativeEnumType(VoiceSessionKind::class));
        $typeRegistry->register(new NativeEnumType(LevelSource::class));
        $typeRegistry->register(new NativeEnumType(BillingInterval::class));

        $this->registerRateLimiters();
    }

    /**
     * Isolate each GraphQL mutation's rate limit into its own bucket.
     *
     * Without a `name:` or `prefix:`, Lighthouse's `@throttle` shares a single
     * key across all fields per IP.
     */
    private function registerRateLimiters(): void
    {
        $byIp = static fn (int $perMinute): \Closure => static fn (Request $request): Limit => Limit::perMinute($perMinute)
            ->by((string) $request->ip());

        $byUserOrIp = static fn (int $perMinute): \Closure => static fn (Request $request): Limit => Limit::perMinute($perMinute)
            ->by((string) ($request->user('sanctum')?->getKey() ?? $request->user()?->getKey() ?? $request->ip()));

        $normalizedEmail = static function (Request $request): ?string {
            $variables = $request->input('variables');
            if (is_string($variables)) {
                $decoded = json_decode($variables, true);
                $variables = is_array($decoded) ? $decoded : [];
            }

            $email = is_array($variables) ? ($variables['email'] ?? null) : null;

            if (! is_string($email) || trim($email) === '') {
                $query = $request->input('query');
                if (is_string($query) && preg_match('/\bemail\s*:\s*"([^"\\\\]{1,320})"/i', $query, $matches) === 1) {
                    $email = $matches[1];
                }
            }

            if (! is_string($email)) {
                return null;
            }

            $normalized = mb_strtolower(trim($email));

            return $normalized !== '' ? $normalized : null;
        };

        $byIpAndEmail = static fn (int $perMinute): \Closure => static function (Request $request) use ($perMinute, $normalizedEmail): array {
            $limits = [
                Limit::perMinute($perMinute)->by('ip:'.(string) $request->ip()),
            ];

            $email = $normalizedEmail($request);
            if ($email !== null) {
                $limits[] = Limit::perMinute($perMinute)->by('email:'.hash('sha256', $email));
            }

            return $limits;
        };

        // Route-level ceiling on /graphql and /graphql/subscriptions/auth.
        // Generous enough that normal SPA traffic and E2E suites never trip it,
        // while still capping unauthenticated and authenticated floods.
        RateLimiter::for('graphql', static function (Request $request): Limit {
            $userId = $request->user('sanctum')?->getKey() ?? $request->user()?->getKey();

            return $userId !== null
                ? Limit::perMinute(300)->by("user:{$userId}")
                : Limit::perMinute(120)->by('ip:'.(string) $request->ip());
        });

        RateLimiter::for('graphql-subscriptions-auth', static function (Request $request): Limit {
            $userId = $request->user('sanctum')?->getKey() ?? $request->user()?->getKey();

            return $userId !== null
                ? Limit::perMinute(120)->by("user:{$userId}")
                : Limit::perMinute(60)->by('ip:'.(string) $request->ip());
        });

        RateLimiter::for('gql-login', $byIpAndEmail(10));
        RateLimiter::for('gql-register', $byIp(5));
        RateLimiter::for('gql-forgot-password', $byIpAndEmail(5));
        RateLimiter::for('gql-reset-password', $byIpAndEmail(5));
        RateLimiter::for('gql-verify-email', $byIp(10));

        RateLimiter::for('gql-verify-email-send', $byUserOrIp(5));
        RateLimiter::for('gql-update-profile', $byUserOrIp(10));
        RateLimiter::for('gql-update-password', $byUserOrIp(5));
        RateLimiter::for('gql-generate-roadmap', $byUserOrIp(10));
        RateLimiter::for('gql-select-initial-level', $byUserOrIp(10));
        RateLimiter::for('gql-complete-lesson-card', $byUserOrIp(30));
        RateLimiter::for('gql-assessment-upload', $byUserOrIp(10));
        RateLimiter::for('gql-assessment-submit', $byUserOrIp(10));
        RateLimiter::for('gql-scenario-draft', $byUserOrIp(10));
        RateLimiter::for('gql-confirm-custom-scenario', $byUserOrIp(20));
        RateLimiter::for('gql-delete-custom-scenario', $byUserOrIp(20));
        RateLimiter::for('gql-voice-token', $byUserOrIp(15));
        RateLimiter::for('gql-finish-voice-session', $byUserOrIp(30));
        RateLimiter::for('gql-review-submit', $byUserOrIp(60));
        RateLimiter::for('gql-delete-account', $byUserOrIp(5));
        RateLimiter::for('gql-billing-checkout', $byUserOrIp(10));
        RateLimiter::for('gql-billing-portal', $byUserOrIp(10));
    }
}
