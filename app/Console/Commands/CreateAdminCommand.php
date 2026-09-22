<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Создание администратора базы знаний: интерактивные промпты (как при
 * первой настройке на VPS) или опции --name/--email/--password для
 * скриптового вызова без TTY.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'kb:create-admin
        {--name= : Имя администратора (без флага — интерактивный ввод)}
        {--email= : Email администратора}
        {--password= : Пароль (минимум 8 символов)}';

    protected $description = 'Создать пользователя-администратора (интерактивно или через опции)';

    /**
     * Собирает данные из опций или промптов, валидирует и создаёт админа.
     */
    public function handle(): int
    {
        $data = [
            'name' => $this->option('name') ?: text(
                label: 'Имя',
                placeholder: 'Например: Мария Петрова',
                required: 'Имя обязательно для заполнения',
            ),
            'email' => $this->option('email') ?: text(
                label: 'Email',
                placeholder: 'admin@company.ru',
                required: 'Email обязателен для заполнения',
                validate: fn (string $value): ?string => filter_var($value, FILTER_VALIDATE_EMAIL) === false
                    ? 'Укажите корректный email'
                    : null,
            ),
            'password' => $this->option('password') ?: password(
                label: 'Пароль',
                required: 'Пароль обязателен для заполнения',
                validate: fn (string $value): ?string => strlen($value) < 8
                    ? 'Пароль должен быть не менее 8 символов'
                    : null,
            ),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:200', Rule::unique(User::class)],
            'password' => ['required', 'string', 'min:8'],
        ], [
            'email.unique' => 'Пользователь с таким email уже существует.',
            'password.min' => 'Пароль должен быть не менее 8 символов.',
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::query()->create([
            ...$data,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->info("Администратор «{$user->name}» ({$user->email}) успешно создан с ID {$user->id}.");

        return self::SUCCESS;
    }
}
