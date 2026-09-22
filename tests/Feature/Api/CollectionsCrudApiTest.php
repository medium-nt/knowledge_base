<?php

namespace Tests\Feature\Api;

use App\Models\ChatMessage;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Correction;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAs;
use Tests\TestCase;

/**
 * CRUD баз знаний: куратор создаёт базы (slug — транслит имени с суффиксом
 * при коллизии), переименовывает без смены slug, удаляет с каскадом
 * документов и проверенных ответов; диалоги переживают удаление базы.
 */
final class CollectionsCrudApiTest extends TestCase
{
    use ActsAs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAsCurator();
    }

    /**
     * POST: база создаётся, slug — транслит имени.
     */
    public function test_curator_creates_collection_with_transliterated_slug(): void
    {
        $this->postJson('/api/collections', [
            'name' => 'Инструкции по охране труда',
            'description' => 'ОТ и ПБ для сотрудников',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Инструкции по охране труда')
            ->assertJsonPath('data.slug', 'instruktsii-po-ohrane-truda');

        $this->assertDatabaseHas('collections', ['slug' => 'instruktsii-po-ohrane-truda']);
    }

    /**
     * Коллизия имён: вторая база получает суффикс, обе живут.
     */
    public function test_duplicate_name_gets_suffixed_slug(): void
    {
        $this->postJson('/api/collections', ['name' => 'Регламенты'])->assertCreated();
        $this->postJson('/api/collections', ['name' => 'Регламенты'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'reglamenty-2');

        $this->assertDatabaseCount('collections', 2);
    }

    /**
     * Валидация: имя обязательно, до 200 символов.
     */
    public function test_validation_requires_name(): void
    {
        $this->postJson('/api/collections', [])->assertUnprocessable();
        $this->postJson('/api/collections', ['name' => str_repeat('а', 201)])->assertUnprocessable();

        $this->assertDatabaseCount('collections', 0);
    }

    /**
     * Роль user не управляет базами.
     */
    public function test_plain_user_cannot_manage_collections(): void
    {
        $this->actingAs(User::factory()->create());
        $collection = Collection::factory()->create();

        $this->postJson('/api/collections', ['name' => 'X'])->assertStatus(403);
        $this->patchJson("/api/collections/{$collection->slug}", ['name' => 'Y'])->assertStatus(403);
        $this->deleteJson("/api/collections/{$collection->slug}")->assertStatus(403);

        $this->assertDatabaseHas('collections', ['id' => $collection->id, 'name' => $collection->name]);
    }

    /**
     * PATCH: имя и описание меняются, slug и системный промпт — тоже
     * обновляются, адрес базы стабилен.
     */
    public function test_rename_updates_fields_but_keeps_slug(): void
    {
        $collection = Collection::factory()->create(['name' => 'Старое имя']);

        $this->patchJson("/api/collections/{$collection->slug}", [
            'name' => 'Новое имя',
            'description' => 'Обновлённое описание',
            'system_prompt' => 'Отвечай кратко.',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Новое имя')
            ->assertJsonPath('data.slug', $collection->slug);

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'name' => 'Новое имя',
            'slug' => $collection->slug,
            'system_prompt' => 'Отвечай кратко.',
        ]);
    }

    /**
     * DELETE: документы, фрагменты и проверенные ответы уходят каскадом,
     * диалоги остаются (collection_id → null, история не теряется).
     */
    public function test_delete_cascades_content_but_keeps_dialogs(): void
    {
        $collection = Collection::factory()->create();
        $document = Document::factory()->for($collection)->create();
        Chunk::factory()->for($document)->count(2)->create();
        $correction = Correction::factory()->for($collection)->create();
        $message = ChatMessage::factory()->for($collection)->create(['answer' => 'Ответ']);

        $this->deleteJson("/api/collections/{$collection->slug}")->assertNoContent();

        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
        $this->assertDatabaseMissing('corrections', ['id' => $correction->id]);
        $this->assertDatabaseCount('chunks', 0);
        $this->assertDatabaseHas('chat_messages', ['id' => $message->id, 'collection_id' => null]);
    }

    /**
     * 404 на чужой/несуществующий идентификатор.
     */
    public function test_unknown_collection_returns_404(): void
    {
        $this->patchJson('/api/collections/nope', ['name' => 'X'])->assertNotFound();
        $this->deleteJson('/api/collections/nope')->assertNotFound();
    }
}
