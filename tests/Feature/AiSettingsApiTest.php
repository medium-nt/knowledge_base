<?php

namespace Tests\Feature;

use App\AI\AiManager;
use App\Jobs\ReindexEmbeddingsJob;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Document;
use App\Models\User;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Pgvector\Vector;
use Tests\Concerns\ActsAs;
use Tests\TestCase;

/**
 * API страницы «ИИ-подключение» (только admin): чтение конфигов без ключа,
 * проверка LLM/эмбеддера реальным запросом из черновика, сохранение LLM,
 * запуск переиндексации при смене эмбеддера и блокировки на её время.
 */
final class AiSettingsApiTest extends TestCase
{
    use ActsAs, RefreshDatabase;

    /** @var list<float> вектор «правильной» размерности 1024 */
    private array $vector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->vector = array_fill(0, 1024, 0.01);
    }

    /**
     * Страница настроек ИИ доступна только админу.
     */
    public function test_only_admin_reaches_ai_api(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/ai/settings')->assertStatus(403);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CURATOR]))
            ->getJson('/api/ai/settings')->assertStatus(403);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->getJson('/api/ai/settings')->assertOk();
    }

    /**
     * GET settings: конфиги без секрета, только факт его наличия.
     */
    public function test_settings_returns_configs_without_secret(): void
    {
        $this->app->make(SettingsRepository::class)->set('ai.llm', [
            'driver' => 'openai-compatible',
            'api_key' => 'sk-secret',
            'base_url' => 'http://api.test/v1',
            'model' => 'gpt-test',
        ]);

        $this->getJson('/api/ai/settings')
            ->assertOk()
            ->assertJsonPath('data.llm.driver', 'openai-compatible')
            ->assertJsonPath('data.llm.model', 'gpt-test')
            ->assertJsonPath('data.llm.has_api_key', true)
            ->assertJsonMissing(['api_key' => 'sk-secret']);
    }

    /**
     * Проверка LLM: реальный запрос из черновика, настройки не меняются.
     */
    public function test_llm_probe_makes_real_request_from_draft(): void
    {
        Http::fake([
            'api.test/v1/chat/completions' => Http::response([
                'model' => 'gpt-test',
                'choices' => [['message' => ['content' => 'Да']]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 1, 'total_tokens' => 11],
            ]),
        ]);

        $this->postJson('/api/ai/test-llm', [
            'driver' => 'openai-compatible',
            'api_key' => 'sk-draft',
            'base_url' => 'http://api.test/v1',
            'model' => 'gpt-test',
        ])
            ->assertOk()
            ->assertJsonPath('data.model', 'gpt-test')
            ->assertJsonPath('data.tokens_total', 11);

        Http::assertSentCount(1);
        $this->assertDatabaseMissing('settings', ['key' => 'ai.llm']);
    }

    /**
     * Недоступный провайдер → 502 с сообщением, а не 500.
     */
    public function test_llm_probe_failure_maps_to_502(): void
    {
        Http::fake(['api.test/v1/chat/completions' => Http::response(['error' => 'bad key'], 401)]);

        $this->postJson('/api/ai/test-llm', [
            'driver' => 'openai-compatible',
            'api_key' => 'sk-bad',
            'base_url' => 'http://api.test/v1',
            'model' => 'gpt-test',
        ])->assertStatus(502);
    }

    /**
     * Сохранение LLM: settings обновлены, AiManager видит новый конфиг.
     */
    public function test_save_llm_updates_settings(): void
    {
        $this->putJson('/api/ai/llm', [
            'driver' => 'openai-compatible',
            'api_key' => 'sk-new',
            'base_url' => 'http://api.test/v1',
            'model' => 'gpt-4o-mini',
        ])->assertOk();

        $this->assertSame('gpt-4o-mini', $this->app->make(AiManager::class)->configFor('llm')['model']);
        $this->assertDatabaseHas('settings', ['key' => 'ai.llm']);
    }

    /**
     * Пустой ключ при сохранении = «не менять»: остаётся сохранённый.
     */
    public function test_save_llm_without_key_keeps_stored_secret(): void
    {
        $settings = $this->app->make(SettingsRepository::class);
        $settings->set('ai.llm', ['driver' => 'openai-compatible', 'api_key' => 'sk-old', 'model' => 'm1']);

        $this->putJson('/api/ai/llm', [
            'driver' => 'openai-compatible',
            'model' => 'm2',
        ])->assertOk();

        $this->assertSame('sk-old', $this->app->make(AiManager::class)->configFor('llm')['api_key']);
        $this->assertSame('m2', $this->app->make(AiManager::class)->configFor('llm')['model']);
    }

    /**
     * Пустой base_url в черновике не затирает сохранённый (поле «не менять»).
     */
    public function test_save_llm_with_empty_base_url_keeps_stored_value(): void
    {
        $settings = $this->app->make(SettingsRepository::class);
        $settings->set('ai.llm', [
            'driver' => 'openai-compatible',
            'api_key' => 'sk-old',
            'base_url' => 'http://old.test/v1',
            'model' => 'm1',
        ]);

        $this->putJson('/api/ai/llm', [
            'driver' => 'openai-compatible',
            'model' => 'm2',
            'base_url' => '',
        ])->assertOk();

        $config = $this->app->make(AiManager::class)->configFor('llm');
        $this->assertSame('http://old.test/v1', $config['base_url']);
        $this->assertSame('m2', $config['model']);
    }

    /**
     * Драйвер вне белого списка config('rag.drivers.llm') — 422 без запроса наружу.
     */
    public function test_llm_driver_outside_allow_list_is_rejected(): void
    {
        $this->postJson('/api/ai/test-llm', [
            'driver' => 'not-in-list',
            'model' => 'gpt-test',
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('settings', ['key' => 'ai.llm']);
    }

    /**
     * Куратору нельзя менять LLM-подключение (только админ).
     */
    public function test_curator_cannot_save_llm(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CURATOR]));

        $this->putJson('/api/ai/llm', [
            'driver' => 'openai-compatible',
            'model' => 'gpt-4o-mini',
        ])->assertStatus(403);

        $this->assertDatabaseMissing('settings', ['key' => 'ai.llm']);
    }

    /**
     * Проверка эмбеддера: размерность из реального запроса.
     */
    public function test_embedding_probe_reports_dimension(): void
    {
        $this->fakeEmbeddings($this->vector);

        $this->postJson('/api/ai/test-embedding', [
            'driver' => 'openai-compatible',
            'api_key' => 'sk-x',
            'base_url' => 'http://api.test/v1',
            'model' => 'text-embed-test',
        ])
            ->assertOk()
            ->assertJsonPath('data.dimension', 1024);
    }

    /**
     * Сохранение эмбеддера той же модели: настройки обновлены,
     * переиндексация не запускается.
     */
    public function test_save_embedding_same_model_skips_reindex(): void
    {
        Queue::fake();
        $settings = $this->app->make(SettingsRepository::class);
        $settings->set('ai.embedding', ['driver' => 'openai-compatible', 'api_key' => 'sk-old', 'model' => 'same-model']);

        $this->fakeEmbeddings($this->vector);
        $this->putJson('/api/ai/embedding', [
            'driver' => 'openai-compatible',
            'base_url' => 'http://api.test/v1',
            'model' => 'same-model',
        ])->assertOk();

        Queue::assertNotPushed(ReindexEmbeddingsJob::class);
        $this->assertSame('idle', $this->getJson('/api/ai/reindex')->json('data.status'));
        $this->assertSame('sk-old', $this->app->make(AiManager::class)->configFor('embedding')['api_key']);
    }

    /**
     * Смена модели эмбеддингов: проверка размерности, старт переиндексации
     * (джоб в очередь, статус running), повторное сохранение и загрузка
     * документов на это время — 409.
     */
    public function test_save_new_embedding_starts_reindex_and_blocks_writes(): void
    {
        Queue::fake();
        $collection = Collection::factory()->create();
        $document = Document::factory()->for($collection)->create(['status' => Document::STATUS_READY]);
        Chunk::factory()->for($document)->create(['embedding' => new Vector($this->vector)]);

        $this->fakeEmbeddings($this->vector);
        $this->putJson('/api/ai/embedding', [
            'driver' => 'openai-compatible',
            'api_key' => 'sk-embed',
            'base_url' => 'http://api.test/v1',
            'model' => 'new-model',
        ])->assertStatus(202);

        Queue::assertPushed(ReindexEmbeddingsJob::class);
        $state = $this->getJson('/api/ai/reindex')->json('data');
        $this->assertSame('running', $state['status']);
        $this->assertSame(1, $state['total']);

        $this->fakeEmbeddings($this->vector);
        $this->putJson('/api/ai/embedding', [
            'driver' => 'openai-compatible',
            'api_key' => 'sk-embed',
            'base_url' => 'http://api.test/v1',
            'model' => 'another-model',
        ])->assertStatus(409);

        $file = UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf');
        $this->post("/api/collections/{$collection->slug}/documents", ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Идёт переиндексация базы — дождитесь завершения перед загрузкой документов.');
    }

    /**
     * Чужая размерность (≠ размерности колонки) — отказ с объяснением,
     * переиндексация не стартует.
     */
    public function test_save_embedding_with_wrong_dimension_is_rejected(): void
    {
        Queue::fake();
        $this->fakeEmbeddings(array_fill(0, 512, 0.02));

        $this->putJson('/api/ai/embedding', [
            'driver' => 'openai-compatible',
            'api_key' => 'sk-x',
            'base_url' => 'http://api.test/v1',
            'model' => 'small-model',
        ])->assertStatus(422);

        Queue::assertNotPushed(ReindexEmbeddingsJob::class);
    }

    /**
     * Страница настроек ИИ доступна только админу.
     */
    public function test_only_admin_opens_ai_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/ai')->assertRedirect('/');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CURATOR]))
            ->get('/ai')->assertRedirect('/');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get('/ai')->assertOk()->assertSee('ИИ-подключение', false);
    }

    /**
     * Fake-ответ /embeddings: эхо по числу входов, элементы {index, embedding}.
     */
    private function fakeEmbeddings(array $vector): void
    {
        Http::fake([
            'api.test/v1/embeddings' => function ($request) use ($vector) {
                $input = $request->data()['input'] ?? [];
                $count = is_array($input) ? count($input) : 1;

                return Http::response([
                    'data' => array_map(
                        fn (int $i): array => ['index' => $i, 'embedding' => $vector],
                        range(0, $count - 1),
                    ),
                ]);
            },
        ]);
    }
}
