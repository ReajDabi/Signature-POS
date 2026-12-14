<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class CreateHqAdminCommand extends Command
{
    protected $signature = 'app:create-hq-admin
        {--username= : Unique login username}
        {--name= : Full display name}
        {--email= : Unique email address}
        {--password= : Account password}';

    protected $description = 'Create an initial HQ Super Admin account for production deployments';

    public function handle(): int
    {
        $username = (string) ($this->option('username') ?? $this->ask('Username', 'hq.admin'));
        $name = (string) ($this->option('name') ?? $this->ask('Full Name', 'HQ Admin'));
        $email = (string) ($this->option('email') ?? $this->ask('Email Address'));
        $password = (string) ($this->option('password') ?? $this->secret('Password'));

        $validator = Validator::make([
            'username' => trim($username),
            'name' => trim($name),
            'email' => trim($email),
            'password' => $password,
        ], [
            'username' => ['required', 'string', 'max:50', 'unique:users,username'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'string', Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        Role::findOrCreate(UserRole::HqAdmin->value, 'web');

        $validated = $validator->validated();
        $user = User::create([
            'username' => $validated['username'],
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'branch_id' => null,
            'is_active' => true,
        ]);
        $user->assignRole(UserRole::HqAdmin->value);

        $this->info("HQ Super Admin [{$user->username}] created successfully.");

        return self::SUCCESS;
    }
}
