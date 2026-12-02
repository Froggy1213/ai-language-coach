<?php

namespace App\Models;

use App\Enums\CefrLevel;
use App\Enums\LevelSource;
use App\Enums\RoadmapStatus;
use App\Enums\VoiceSessionKind;
use App\Enums\VoiceSessionStatus;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Date;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'target_language', 'timezone', 'stripe_customer_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Mirror of the column defaults, so a freshly created user is complete
     * before it is reloaded from the database.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'current_level' => 'A1',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'current_level' => CefrLevel::class,
            'level_source' => LevelSource::class,
            'previous_level' => CefrLevel::class,
            'level_placed_at' => 'datetime',
            'last_calibrated_at' => 'datetime',
            'calibration_dismissed_at' => 'datetime',
            'voice_consent_at' => 'datetime',
        ];
    }

    /**
     * Send the Japanese email verification notification with a signed SPA link.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    /**
     * Send the Japanese password reset notification with a signed SPA link.
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * Whether the learner has given consent to voice audio recording and processing.
     */
    public function hasGivenVoiceConsent(): bool
    {
        return $this->voice_consent_at !== null;
    }

    /**
     * Records voice consent on the user model without overwriting an existing timestamp.
     */
    public function recordVoiceConsent(): bool
    {
        if ($this->hasGivenVoiceConsent()) {
            return false;
        }

        $this->forceFill([
            'voice_consent_at' => Date::now(),
        ])->save();

        return true;
    }

    /**
     * Count completed lesson/scenario voice sessions since placement for continuous calibration.
     */
    public function qualifyingCalibrationSessionsCount(): int
    {
        if ($this->level_source === null || $this->level_source === LevelSource::Calibrated) {
            return 0;
        }

        $query = $this->voiceSessions()
            ->whereIn('kind', [VoiceSessionKind::Lesson, VoiceSessionKind::Scenario])
            ->where('status', VoiceSessionStatus::Completed);

        if ($this->level_placed_at !== null) {
            $query->where('created_at', '>=', $this->level_placed_at);
        }

        return $query->count();
    }

    /**
     * Resolve the human-readable display name of the user's target language,
     * falling back to the uppercased language code when unconfigured.
     */
    public function targetLanguageName(): string
    {
        return config("languages.names.{$this->target_language}") ?? mb_strtoupper($this->target_language);
    }

    /**
     * The roadmap the learner is working through now.
     *
     * Regeneration archives the previous roadmap instead of deleting it, so the
     * relation has to name the active one — otherwise `User.roadmap` could
     * return the plan the user has already moved on from.
     *
     * @return HasOne<Roadmap, $this>
     */
    public function roadmap(): HasOne
    {
        return $this->hasOne(Roadmap::class)
            ->whereIn('status', [RoadmapStatus::Active, RoadmapStatus::Completed])
            ->latest('id');
    }

    /**
     * @return HasMany<Assessment, $this>
     */
    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class);
    }

    /**
     * @return HasMany<VoiceSession, $this>
     */
    public function voiceSessions(): HasMany
    {
        return $this->hasMany(VoiceSession::class);
    }

    /**
     * @return HasMany<Mistake, $this>
     */
    public function mistakes(): HasMany
    {
        return $this->hasMany(Mistake::class);
    }

    /**
     * @return HasMany<ReviewItem, $this>
     */
    public function reviewItems(): HasMany
    {
        return $this->hasMany(ReviewItem::class);
    }

    /**
     * @return HasMany<CustomScenario, $this>
     */
    public function customScenarios(): HasMany
    {
        return $this->hasMany(CustomScenario::class);
    }

    /**
     * Every subscription Stripe has ever reported for this learner.
     *
     * The newest row is the current plan; keeping the history is what lets a
     * cancelled plan and a later resubscribe coexist without losing the
     * previous billing period.
     *
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
