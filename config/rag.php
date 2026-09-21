<?php

use App\AI\Drivers\AnthropicDriver;
use App\AI\Drivers\GigaChatDriver;
use App\AI\Drivers\OpenAiCompatibleDriver;

/**
 * Конфигурация RAG-ядра «Базы знаний»: лимиты, пороги, таймауты,
 * дефолтные ИИ-подключения (перекрываются настройками из админки, settings ai.*).
 */
$gigachatAuthKey = env('GIGACHAT_AUTH_KEY');

return [
    /*
    | Размерность векторов эмбеддингов. Задаёт тип колонки chunks.embedding и
    | corrections.question_embedding в миграциях. Меняется только с полной
    | переиндексацией базы (смена модели эмбеддингов).
    */
    'embedding_dimension' => (int) env('RAG_EMBEDDING_DIMENSION', 1024),

    /*
    | Порог релевантности: минимальный cosine similarity лучшего фрагмента,
    | ниже которого считаем, что в базе ответа нет (порт RELEVANCE_THRESHOLD
    | из 05kbm). Внимание: pgvector-оператор <=> возвращает расстояние
    | (меньше — лучше), порог расстояния = 1 - relevance_threshold.
    */
    'relevance_threshold' => (float) env('RAG_RELEVANCE_THRESHOLD', 0.80),

    /*
    | Порог матча «проверенных ответов» (Correction): минимальная cosine
    | похожесть вопроса, при которой отдаётся ответ куратора до векторного
    | поиска (ТЗ: ~0.92).
    */
    'correction_threshold' => 0.92,

    /*
    | Размер выдачи векторного поиска для промпта (топ-8 из ТЗ).
    */
    'top_k' => 8,

    'chat' => [
        'timeout' => 60,
        'temperature' => 0.1,
    ],

    'embedding' => [
        'timeout' => 30,
        /*
        | Лимит входа на один текст: модель GigaChat Embeddings держит ~514
        | токенов (~1400 символов русского текста).
        */
        'max_chars' => 1400,
    ],

    /*
    | Чанкование ingestion-пайплайна. Чанк = единица эмбеддинга, поэтому дефолт
    | под GigaChat Embeddings (цель 1200 симв + перекрытие 160). При переходе
    | на эмбеддер с большим окном (OpenAI text-embedding-3 — 8k токенов) лимит
    | поднимается, а база переиндексируется.
    */
    'chunk' => [
        'max_chars' => (int) env('RAG_CHUNK_MAX_CHARS', 1200),
        'overlap_chars' => (int) env('RAG_CHUNK_OVERLAP_CHARS', 160),
    ],

    /*
    | Ingestion: чанков на один прогон EmbedChunksJob (GigaChat эмбеддит по
    | одному тексту за запрос, поэтому батч = серия HTTP-вызовов).
    */
    'ingestion' => [
        'embed_batch_size' => (int) env('RAG_EMBED_BATCH_SIZE', 15),
    ],

    /*
    | Лимиты диалога (порт limits.php из 05kbm/osago-chat-ai).
    */
    'limits' => [
        'max_question_length' => 2000,
        'max_history_messages' => 10,
        'max_message_length' => 2000,
    ],

    /*
    | Реестр драйверов по каналам. Класс получает массив конфига (merge
    | defaults + settings) в конструктор.
    */
    'drivers' => [
        'llm' => [
            'gigachat' => GigaChatDriver::class,
            'openai-compatible' => OpenAiCompatibleDriver::class,
            'anthropic' => AnthropicDriver::class,
        ],
        'embedding' => [
            'gigachat' => GigaChatDriver::class,
            'openai-compatible' => OpenAiCompatibleDriver::class,
        ],
    ],

    /*
    | Дефорты ИИ-подключений. Перекрываются настройками ai.llm / ai.embedding
    | в таблице settings (смена провайдера из админки без правки .env).
    | Ключи: driver, api_key, base_url, model.
    */
    'defaults' => [
        'llm' => [
            'driver' => 'gigachat',
            'api_key' => $gigachatAuthKey,
            'model' => 'GigaChat',
        ],
        'embedding' => [
            'driver' => 'gigachat',
            'api_key' => $gigachatAuthKey,
            'model' => 'Embeddings',
        ],
    ],

    /*
    | Специфика GigaChat (порт из 05kbm/osago-chat-ai/config.php).
    */
    'gigachat' => [
        'auth_url' => 'https://ngw.devices.sberbank.ru:9443/api/v2/oauth',
        'api_url' => 'https://gigachat.devices.sberbank.ru/api/v1',
        'scope' => 'GIGACHAT_API_PERS',

        /*
        | Верификация TLS Сбера: по умолчанию включена через системный CA-бандл
        | или Russian Trusted Root CA (GIGACHAT_CA_FILE). true/false — аварийный
        | выключатель (в 05kbm верификация была просто отключена).
        */
        'verify_ssl' => (bool) env('GIGACHAT_VERIFY_SSL', true),
        'ca_file' => env('GIGACHAT_CA_FILE'),

        // Кэш OAuth-токена, секунды (в 05kbm токен брали на каждый запрос).
        'token_cache_ttl' => 1800,

        // Тарифы для оценки стоимости, руб / 1 млн токенов.
        'price_input' => 65,
        'price_output' => 65,
    ],

    /*
    | Специфика Anthropic Messages API.
    */
    'anthropic' => [
        'api_url' => 'https://api.anthropic.com',
        'version' => '2023-06-01',
    ],
];
