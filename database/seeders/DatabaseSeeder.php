<?php

namespace Database\Seeders;

use App\Models\Collection;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Стартовый сид: три роли-пользователя (пароли из env или dev-дефолт) и
 * демо-база «Регламенты компании».
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $password = Hash::make(env('SEED_USER_PASSWORD', 'password'));

        $roles = [
            [User::ROLE_ADMIN, 'admin@kb.local'],
            [User::ROLE_CURATOR, 'curator@kb.local'],
            [User::ROLE_USER, 'user@kb.local'],
        ];

        foreach ($roles as [$role, $email]) {
            User::query()->firstOrCreate(
                ['email' => $email],
                ['name' => ucfirst($role), 'role' => $role, 'password' => $password],
            );
        }

        Collection::query()->firstOrCreate(
            ['slug' => 'reglamenty-kompanii'],
            [
                'name' => 'Регламенты компании',
                'description' => 'Внутренние регламенты, инструкции и приказы.',
                'system_prompt' => null,
            ],
        );
    }
}
