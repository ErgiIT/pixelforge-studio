<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * The only way to become admin. Registering or changing your email can't grant it.
 */
class MakeAdmin extends Command
{
    protected $signature = 'users:make-admin {email} {--revoke : Remove admin instead}';

    protected $description = 'Let an existing user open the admin report (or stop them with --revoke)';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($user === null) {
            $this->error("No user with email {$email}. They must register first.");

            return self::FAILURE;
        }

        $user->forceFill(['is_admin' => ! $this->option('revoke')])->save();

        $this->info($user->is_admin ? "{$user->email} is now an admin." : "{$user->email} is no longer an admin.");

        return self::SUCCESS;
    }
}
