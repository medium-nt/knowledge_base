<?php

namespace App\AI;

/**
 * Нормализация истории диалога из ненадёжного источника (клиентский JSON).
 * Порт normalizeChatHistory из 05kbm/osago-chat-ai/api.php:24-52.
 *
 * Защита от prompt-инъекции через историю: в историю проходят только роли
 * user и assistant — system/tool отбрасываются. Длинные сообщения обрезаются,
 * остаются последние $maxMessages.
 */
final class HistoryNormalizer
{
    /**
     * @param  list<mixed>  $history  сырая история вида [{role, content}, ...]
     * @param  int  $maxMessages  сколько последних сообщений оставить (лимит 05kbm: 10)
     * @param  int  $maxLength  обрезка каждого сообщения в символах (лимит 05kbm: 2000)
     * @return list<array{role: 'user'|'assistant', content: string}>
     */
    public static function normalize(array $history, int $maxMessages = 10, int $maxLength = 2000): array
    {
        $clean = [];

        foreach ($history as $item) {
            if (! is_array($item)) {
                continue;
            }
            $role = $item['role'] ?? null;
            $content = $item['content'] ?? null;

            if (($role === 'user' || $role === 'assistant') && is_string($content) && $content !== '') {
                $clean[] = [
                    'role' => $role,
                    'content' => mb_substr($content, 0, $maxLength),
                ];
            }
        }

        return array_slice($clean, -$maxMessages);
    }
}
