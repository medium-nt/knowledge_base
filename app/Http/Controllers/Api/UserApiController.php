<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserPasswordRequest;
use App\Http\Requests\UserStoreRequest;
use App\Http\Requests\UserUpdateRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Управление пользователями (зона админа): роли, пароли, удаление.
 * Удаление каскадит отзывы пользователя; диалоги остаются без автора.
 */
final class UserApiController extends Controller
{
    /**
     * Список пользователей с ролями и счётчиками активности.
     */
    public function index(): AnonymousResourceCollection
    {
        return UserResource::collection(
            User::query()
                ->orderBy('id')
                ->withCount(['feedback', 'chatMessages as messages_count'])
                ->get(),
        );
    }

    /**
     * Создание пользователя (пароль хешируется cast'ом модели).
     */
    public function store(UserStoreRequest $request): UserResource
    {
        return new UserResource(User::query()->create($request->validated()));
    }

    /**
     * Частичная правка: имя, email или роль. Собственную роль менять
     * нельзя — админ не должен уметь разжаловать себя сам.
     */
    public function update(UserUpdateRequest $request, User $user): UserResource
    {
        $data = $request->validated();

        if (isset($data['role']) && $data['role'] !== $user->role && $user->is(auth()->user())) {
            throw ValidationException::withMessages(['role' => 'Нельзя изменить собственную роль.']);
        }

        $this->assertNotLastAdmin($user, $data['role'] ?? null);

        $user->fill($data)->save();

        return new UserResource($user);
    }

    /**
     * Смена пароля администратором (сброс утерянного).
     */
    public function password(UserPasswordRequest $request, User $user): JsonResponse
    {
        $user->update(['password' => $request->validated('password')]);

        return response()->json(['message' => 'Пароль обновлён.']);
    }

    /**
     * Удаление: отзывы уходят каскадом, диалоги остаются без автора.
     */
    public function destroy(User $user): Response
    {
        if ($user->is(auth()->user())) {
            throw ValidationException::withMessages(['user' => 'Нельзя удалить собственную учётную запись.']);
        }

        if ($user->role === User::ROLE_ADMIN && $this->adminsCount() <= 1) {
            throw ValidationException::withMessages(['user' => 'Нельзя удалить последнего администратора.']);
        }

        $user->delete();

        return response()->noContent();
    }

    /**
     * Гвард-страховка: единственный администратор не теряет роль, даже
     * если выше появится путь смены чужой роли без self-гварда.
     */
    private function assertNotLastAdmin(User $user, ?string $newRole): void
    {
        $losesAdmin = $user->role === User::ROLE_ADMIN
            && $newRole !== null
            && $newRole !== User::ROLE_ADMIN;

        if ($losesAdmin && $this->adminsCount() <= 1) {
            throw ValidationException::withMessages(['role' => 'Нельзя разжаловать последнего администратора.']);
        }
    }

    /**
     * Сколько администраторов сейчас в системе.
     */
    private function adminsCount(): int
    {
        return (int) User::query()->where('role', User::ROLE_ADMIN)->count();
    }
}
