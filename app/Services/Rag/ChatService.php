<?php

namespace App\Services\Rag;

use App\AI\AiManager;
use App\AI\HistoryNormalizer;
use App\AI\LlmRequest;
use App\AI\LlmResponse;
use App\Models\ChatMessage;
use App\Models\Collection;
use App\Models\User;
use Illuminate\Support\Str;
use Throwable;

/**
 * Чат-рантайм базы знаний: вопрос → (1) матч «проверенных ответов» до
 * векторного поиска → (2) retrieval топ-8 с порогом релевантности →
 * (3) промпт + LLM → лог диалога в chat_messages. Низкая релевантность
 * помечается low_confidence (авто-флаг будущей очереди триажа).
 * Порт RAG-флоу из 05kbm/osago-chat-ai/api.php:250-277.
 */
final class ChatService
{
    /** Ответ при отсутствии релевантного контекста в базе. */
    public const NO_ANSWER_TEXT = 'По базе знаний не нашлось релевантного материала, чтобы ответить на этот вопрос. '
        .'Попробуйте переформулировать вопрос или обратитесь к куратору базы.';

    public function __construct(
        private readonly AiManager $ai,
        private readonly Retriever $retriever,
        private readonly CorrectionMatcher $corrections,
        private readonly PromptBuilder $prompts,
        private readonly GreetingResponder $greetings,
    ) {}

    /**
     * Спросить базу знаний. Любой исход (проверенный ответ, заглушка, ответ
     * LLM, ошибка) логируется репликой в chat_messages.
     *
     * @param  string|null  $sessionId  сессия диалога; null — новая (uuid)
     */
    public function ask(Collection $collection, string $question, ?string $sessionId = null, ?User $user = null): ChatMessage
    {
        $sessionId ??= (string) Str::uuid();
        $question = trim(mb_substr($question, 0, (int) config('rag.limits.max_question_length')));
        $startedAt = microtime(true);

        // 0. Этикетные сообщения (приветствие/благодарность) — без RAG и LLM.
        $greeting = $this->greetings->response($collection, $question);
        if ($greeting !== null) {
            return $this->log($collection, $sessionId, $user, $question, [
                'answer' => $greeting,
                'sources' => [],
                'latency_ms' => $this->elapsedMs($startedAt),
            ]);
        }

        // 1. Проверенные ответы — до векторного поиска (слой самоисправления).
        $matched = $this->corrections->match($collection, $question);
        if ($matched !== null) {
            return $this->log($collection, $sessionId, $user, $question, [
                'answer' => $matched->correction->answer_html,
                'is_verified' => true,
                'correction_id' => $matched->correction->id,
                'sources' => [],
                'latency_ms' => $this->elapsedMs($startedAt),
            ]);
        }

        // 2. Векторный поиск по документам базы.
        $chunks = $this->retriever->search($collection, $question, (int) config('rag.top_k', 8));
        $bestSimilarity = $chunks[0]?->similarity ?? 0.0;
        if ($chunks === [] || $bestSimilarity < (float) config('rag.relevance_threshold')) {
            return $this->log($collection, $sessionId, $user, $question, [
                'answer' => self::NO_ANSWER_TEXT,
                'low_confidence' => true,
                'sources' => [],
                'latency_ms' => $this->elapsedMs($startedAt),
            ]);
        }

        // 3. Промпт с контекстом и историей сессии → LLM.
        $history = HistoryNormalizer::normalize($this->sessionHistory($collection, $sessionId));
        $request = LlmRequest::make(
            $this->prompts->buildSystem($collection),
            $history,
            $this->prompts->buildUserMessage($chunks, $question),
            (float) config('rag.chat.temperature', 0.1),
        );

        try {
            $response = $this->ai->llm()->chat($request);
        } catch (Throwable $e) {
            $this->log($collection, $sessionId, $user, $question, [
                'answer' => null,
                'error' => mb_substr($e->getMessage(), 0, 1000),
                'sources' => $this->sourcesSnapshot($chunks),
                'latency_ms' => $this->elapsedMs($startedAt),
            ]);

            throw $e;
        }

        $llmConfig = $this->ai->configFor('llm');

        return $this->log($collection, $sessionId, $user, $question, [
            'answer' => $response->content,
            'sources' => $this->sourcesSnapshot($chunks),
            'tokens_prompt' => $response->promptTokens,
            'tokens_completion' => $response->completionTokens,
            'tokens_total' => $response->totalTokens,
            'cost' => $this->estimateCost((string) ($llmConfig['driver'] ?? ''), $response),
            'provider' => $llmConfig['driver'] ?? null,
            'model' => $llmConfig['model'] ?? null,
            'latency_ms' => $this->elapsedMs($startedAt),
        ]);
    }

    /**
     * История сессии парами user/assistant из предыдущих реплик
     * (источник правды — БД, а не клиентский localStorage). Заглушки
     * «нет ответа» (low_confidence) в контекст LLM не попадают.
     *
     * @return list<array{role: string, content: string}>
     */
    public function sessionHistory(Collection $collection, string $sessionId): array
    {
        $rows = ChatMessage::query()
            ->where('session_id', $sessionId)
            ->where('collection_id', $collection->id)
            ->whereNotNull('answer')
            ->whereNull('error')
            ->where('low_confidence', false)
            ->orderByDesc('id')
            ->limit((int) config('rag.limits.max_history_messages'))
            ->get(['question', 'answer'])
            ->reverse();

        $history = [];
        foreach ($rows as $row) {
            $history[] = ['role' => 'user', 'content' => $row->question];
            $history[] = ['role' => 'assistant', 'content' => (string) $row->answer];
        }

        return $history;
    }

    /**
     * Снапшот источников для чипов UI и триажа: {chunk_id, document_id,
     * label, score} — формат поля chat_messages.sources.
     *
     * @param  list<RetrievedChunk>  $chunks
     * @return list<array{chunk_id: int, document_id: int, label: string, score: float}>
     */
    private function sourcesSnapshot(array $chunks): array
    {
        return array_map(static fn (RetrievedChunk $chunk): array => [
            'chunk_id' => $chunk->chunkId,
            'document_id' => $chunk->documentId,
            'label' => $chunk->sourceLabel(),
            'score' => round($chunk->similarity, 4),
        ], $chunks);
    }

    /**
     * Оценка стоимости ответа по тарифам провайдера из конфига
     * (для провайдеров без тарифов в конфиге — 0).
     */
    private function estimateCost(string $driver, LlmResponse $response): float
    {
        $input = config("rag.{$driver}.price_input");
        $output = config("rag.{$driver}.price_output");

        return is_numeric($input) && is_numeric($output)
            ? $response->cost((float) $input, (float) $output)
            : 0.0;
    }

    /**
     * Записать реплику диалога (флаги — явные дефолты, кроме переданных).
     *
     * @param  array<string, mixed>  $fields
     */
    private function log(Collection $collection, string $sessionId, ?User $user, string $question, array $fields): ChatMessage
    {
        return ChatMessage::create(array_merge([
            'session_id' => $sessionId,
            'collection_id' => $collection->id,
            'user_id' => $user?->id,
            'question' => $question,
            'is_verified' => false,
            'low_confidence' => false,
            'error' => null,
        ], $fields));
    }

    /**
     * Прошедшие миллисекунды от метки старта.
     */
    private function elapsedMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
