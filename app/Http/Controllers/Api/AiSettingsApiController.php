<?php

namespace App\Http\Controllers\Api;

use App\AI\AiManager;
use App\AI\ConnectionTester;
use App\Http\Controllers\Controller;
use App\Http\Requests\EmbeddingDraftRequest;
use App\Http\Requests\LlmDraftRequest;
use App\Jobs\ReindexEmbeddingsJob;
use App\Models\Chunk;
use App\Services\Rag\ReindexService;
use App\Services\SettingsRepository;
use Illuminate\Http\JsonResponse;

/**
 * API страницы «ИИ-подключение» (admin): текущие конфиги без секретов,
 * живая проверка черновиков, сохранение LLM и смена эмбеддера с
 * переиндексацией. Секрет не возвращается наружу, пустой ключ при
 * сохранении = «не менять».
 */
final class AiSettingsApiController extends Controller
{
    public function __construct(
        private readonly AiManager $ai,
        private readonly SettingsRepository $settings,
        private readonly ConnectionTester $tester,
        private readonly ReindexService $reindex,
    ) {}

    /**
     * Конфиги обоих каналов (без ключей) + объём возможной переиндексации.
     */
    public function settings(): JsonResponse
    {
        return response()->json([
            'data' => [
                'llm' => $this->publicConfig('llm'),
                'embedding' => $this->publicConfig('embedding'),
                'chunks_count' => Chunk::query()->whereNotNull('embedding')->count(),
                'reindex' => $this->reindex->state(),
            ],
        ]);
    }

    /**
     * Живая проверка LLM из несохранённого черновика.
     */
    public function testLlm(LlmDraftRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->tester->testLlm($this->draft('llm', $request->validated())),
        ]);
    }

    /**
     * Сохранить LLM: работает сразу, переиндексация не нужна.
     */
    public function saveLlm(LlmDraftRequest $request): JsonResponse
    {
        $this->settings->set('ai.llm', $this->draft('llm', $request->validated()));
        $this->ai->forgetCache();

        return response()->json(['data' => ['llm' => $this->publicConfig('llm')]]);
    }

    /**
     * Живая проверка эмбеддера из черновика: модель, задержка, размерность.
     */
    public function testEmbedding(EmbeddingDraftRequest $request): JsonResponse
    {
        $result = $this->tester->testEmbedding($this->draft('embedding', $request->validated()));
        $this->assertDimension($result['dimension']);

        return response()->json(['data' => $result]);
    }

    /**
     * Сменить эмбеддер: та же модель — сохранить без переиндексации;
     * новая — живая проба, старт переиндексации и джоб в очередь.
     */
    public function saveEmbedding(EmbeddingDraftRequest $request): JsonResponse
    {
        abort_if($this->reindex->isRunning(), 409, 'Переиндексация уже идёт — дождитесь завершения.');

        $draft = $this->draft('embedding', $request->validated());
        $probe = $this->tester->testEmbedding($draft);
        $this->assertDimension($probe['dimension']);

        $current = $this->ai->configFor('embedding');
        $sameModel = ($current['driver'] ?? null) === $draft['driver']
            && ($current['model'] ?? null) === $draft['model'];

        if ($sameModel) {
            $this->settings->set('ai.embedding', $draft);
            $this->ai->forgetCache();

            return response()->json(['data' => ['reindex' => $this->reindex->state()]]);
        }

        $state = $this->reindex->start($draft);
        ReindexEmbeddingsJob::dispatch();

        return response()->json(['data' => ['reindex' => $state]], 202);
    }

    /**
     * Статус переиндексации для поллинга UI.
     */
    public function reindexState(): JsonResponse
    {
        return response()->json(['data' => $this->reindex->state()]);
    }

    /**
     * Черновик поверх активного конфига: пустые поля не затирают
     * сохранённые значения (ключ «не менять»).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function draft(string $kind, array $validated): array
    {
        $filled = array_filter(
            $validated,
            fn ($value) => $value !== null && $value !== '',
        );

        return array_merge($this->ai->configFor($kind), $filled);
    }

    /**
     * Публичный вид конфига: без секрета, только факт его наличия.
     *
     * @return array<string, mixed>
     */
    private function publicConfig(string $kind): array
    {
        $config = $this->ai->configFor($kind);

        return [
            'driver' => $config['driver'] ?? null,
            'model' => $config['model'] ?? null,
            'base_url' => $config['base_url'] ?? null,
            'has_api_key' => ! empty($config['api_key']),
        ];
    }

    /**
     * Размерность вектора новой модели обязана совпадать с колонкой
     * pgvector: смена размерности в v1 не поддерживается.
     */
    private function assertDimension(int $dimension): void
    {
        $expected = (int) config('rag.embedding_dimension');

        abort_if(
            $dimension !== $expected,
            422,
            "Модель даёт векторы размерности {$dimension}, а база проиндексирована в {$expected}. Смена размерности не поддерживается в этой версии.",
        );
    }
}
