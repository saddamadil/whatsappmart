<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * There is no public registration. The single administrator is created on the server:
 *   php artisan admin:create
 * Non-interactive (CI / scripts): php artisan admin:create --name=... --email=... --password=...
 */
class CreateAdmin extends Command
{
    protected $signature = 'admin:create {--name=} {--email=} {--password=} {--reset : Reset the password of the existing administrator}';

    protected $description = 'Create the single administrator account, or reset its password';

    public function handle(AuditLogger $audit): int
    {
        $existing = User::query()->first();

        if ($existing && ! $this->option('reset')) {
            $this->error("An administrator already exists ({$existing->email}). Use --reset to change its password.");

            return self::FAILURE;
        }

        $name = $existing?->name ?? ($this->option('name') ?: text('Name', required: true));
        $email = $existing?->email ?? ($this->option('email') ?: text('Email', required: true));
        $plain = $this->option('password') ?: password('Password (12+ characters, mixed case, number, symbol)', required: true);

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $plain],
            [
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required', 'email:rfc', 'max:255'],
                'password' => ['required', Password::min(12)->mixedCase()->numbers()->symbols()],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        if ($existing) {
            $existing->forceFill(['password' => $plain, 'is_active' => true])->save();
            $audit->log('auth.password_reset_cli', $existing);
            $this->info("Password reset for {$existing->email}.");

            return self::SUCCESS;
        }

        $user = User::create(['name' => $name, 'email' => mb_strtolower($email), 'password' => $plain, 'is_active' => true]);
        $audit->log('auth.admin_created_cli', $user);
        $this->info("Administrator {$user->email} created.");

        return self::SUCCESS;
    }
}
