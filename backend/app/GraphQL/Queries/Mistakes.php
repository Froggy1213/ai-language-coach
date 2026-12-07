<?php

namespace App\GraphQL\Queries;

use App\Models\Mistake;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class Mistakes
{
    public const DEFAULT_LIMIT = 200;

    public const MAX_LIMIT = 500;

    /**
     * @param  array{grammarPointId?: string|null, limit?: int|null}  $args
     * @return Collection<int, Mistake>
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): Collection
    {
        // `@guard` has already resolved the user; going through the relation
        // keeps the query scoped to them whatever guard authenticated.
        $user = $context->user();
        assert($user instanceof User);

        $limit = isset($args['limit'])
            ? max(1, min((int) $args['limit'], self::MAX_LIMIT))
            : self::DEFAULT_LIMIT;

        return $user->mistakes()
            ->with('grammarPoint')
            ->when(
                $args['grammarPointId'] ?? null,
                static fn (Builder $query, string $grammarPointId): Builder => $query->where('grammar_point_id', $grammarPointId),
            )
            ->latest('created_at')
            ->limit($limit)
            ->get();
    }
}
