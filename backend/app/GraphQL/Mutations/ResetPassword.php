<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use GraphQL\Error\Error;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

final class ResetPassword
{
    /**
     * @param  array{token: string, email: string, password: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        $resetUser = null;

        $status = Password::broker()->reset(
            [
                'email' => trim($args['email']),
                'password' => $args['password'],
                'password_confirmation' => $args['password'],
                'token' => $args['token'],
            ],
            function (User $user, #[\SensitiveParameter] string $password) use (&$resetUser): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                $resetUser = $user;
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw new Error(
                'Invalid or expired password reset token.',
                extensions: ['code' => 'PASSWORD_RESET_INVALID'],
            );
        }

        if ($resetUser instanceof User) {
            event(new PasswordReset($resetUser));

            $resetUser->tokens()->delete();

            DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))
                ->where('email', $resetUser->email)
                ->delete();

            if (config('session.driver') === 'database') {
                DB::table('sessions')
                    ->where('user_id', $resetUser->getKey())
                    ->delete();
            }

            rescue(
                fn () => $resetUser->notify(new PasswordChangedNotification),
                report: true,
            );
        }

        return true;
    }
}
