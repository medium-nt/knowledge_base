<?php

namespace App\Services\Rag;

use App\Models\Collection;

/**
 * Перехват этикетных сообщений (приветствия, благодарности): короткий
 * вежливый ответ без обращения к векторному поиску и LLM. Перехватывается
 * только «чистое» сообщение — вопрос с содержательной частью идёт обычным
 * RAG-путём.
 */
final class GreetingResponder
{
    /** Формулировки приветствий (регистронезависимо, обрезаются из вопроса). */
    private const GREETINGS = 'прив(?:ет|етствую|етик)|здравствуй(?:те)?|здарова|добрый (?:день|вечер|утро)|доброго времени суток|хеллоу|хай|салют|hello|hi|hey|good (?:morning|afternoon|evening)|ку';

    /** Формулировки благодарностей. */
    private const THANKS = 'спасибо|благодарю|благодарствую|спс|мерси|thank(?:s| you)|выручил(?:и)?';

    /** Усилители и связки, сами по себе смысла не несущие. */
    private const FILLERS = 'очень|большое|огромное|заранее|премного|вам|тебе|вас|всех|за (?:ответ|инфу|информацию|помощь|консультацию)|было|быстрый|ответ|помощь';

    /**
     * Ответ на этикетное сообщение или null, если вопрос содержательный.
     */
    public function response(Collection $collection, string $question): ?string
    {
        if (! $this->isEtiquette($question)) {
            return null;
        }

        if (preg_match('~('.self::THANKS.')~iu', $question) === 1) {
            return 'Пожалуйста! Если появятся вопросы по документам базы — спрашивайте.';
        }

        return 'Здравствуйте! Я ассистент базы знаний «'.$collection->name
            .'» — отвечаю только по её документам и показываю источник каждого вывода. '
            .'Спросите что-нибудь по содержанию.';
    }

    /**
     * Этикетное ли сообщение: после вырезания приветствий/благодарностей,
     * связок и пунктуации содержательного остатка не остаётся.
     */
    private function isEtiquette(string $question): bool
    {
        $clean = mb_strtolower(trim($question));
        $clean = preg_replace('~(?:'.self::GREETINGS.'|'.self::THANKS.'|'.self::FILLERS.')(?!\\p{L})~iu', ' ', $clean);
        $clean = preg_replace('~[^\\p{L}\\p{N}]++~u', '', (string) $clean);

        return mb_strlen($clean) < 2 && preg_match('~(?:'.self::GREETINGS.'|'.self::THANKS.')~iu', $question) === 1;
    }
}
