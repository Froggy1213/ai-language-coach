<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Privacy\PasswordMismatch;
use GraphQL\Error\Error;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class UpdatePassword
{
    public function __construct(
        private readonly Request $request,
    ) {}

    /**
     * @param  array{currentPassword: string, newPassword: string}  $args
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): bool
    {
        $user = $context->user();
        assert($user instanceof User);

        $currentPassword = (string) ($args['currentPassword'] ?? '');
        if (! Hash::check($currentPassword, $user->password)) {
            $exception = new PasswordMismatch('The provided password does not match.');

            throw new Error(
                $exception->getMessage(),
                extensions: ['code' => 'PASSWORD_MISMATCH'],
                previous: $exception,
            );
        }

        $user->forceFill([
            'password' => $args['newPassword'],
            'remember_token' => Str::random(60),
        ])->save();

        $user->tokens()->delete();

        DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))
            ->where('email', $user->email)
            ->delete();

        if ($this->request->hasSession()) {
            $this->request->session()->regenerate();
        }

        if (config('session.driver') === 'database') {
            $currentSessionId = $this->request->hasSession() ? $this->request->session()->getId() : null;

            $query = DB::table('sessions')->where('user_id', $user->getKey());

            if (is_string($currentSessionId) && $currentSessionId !== '') {
                $query->where('id', '!=', $currentSessionId);
            }

            $query->delete();
        }

        rescue(
            fn () => $user->notify(new PasswordChangedNotification),
            report: true,
        );

        return true;
    }
}
