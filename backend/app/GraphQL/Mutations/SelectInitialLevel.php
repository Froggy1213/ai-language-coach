<?php

namespace App\GraphQL\Mutations;

use App\Enums\CefrLevel;
use App\Enums\LevelSource;
use App\Grammar\RoadmapGenerator;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

/**
 * Fast-start placement: lets the learner pick an initial CEFR level or skip
 * straight to A1 without waiting for a voice interview.
 */
final class SelectInitialLevel
{
    public function __construct(private readonly RoadmapGenerator $roadmaps) {}

    /**
     * @param  array{level: CefrLevel, source: LevelSource}  $args
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): User
    {
        $user = $context->user();
        assert($user instanceof User);

        $level = $args['level'];
        $source = $args['source'];

        if (! in_array($source, [LevelSource::SelfSelected, LevelSource::Skipped], true)) {
            throw ValidationException::withMessages([
                'source' => 'Initial level source must be self_selected or skipped.',
            ]);
        }

        return DB::transaction(function () use ($user, $level, $source): User {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedUser->forceFill([
                'current_level' => $level,
                'level_source' => $source,
                'level_placed_at' => now(),
                'previous_level' => null,
                'last_calibrated_at' => null,
                'calibration_dismissed_at' => null,
            ])->save();

            $this->roadmaps->regenerate($lockedUser->refresh());

            return $lockedUser->fresh();
        });
    }
}
