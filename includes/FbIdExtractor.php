<?php
/**
 * Номера профилей Фейсбука из одной строки текста.
 *
 * Общий разбор для массового переноса (MassTransferService::parseText) и
 * «Найти по списку» (PastedListMatcher). Раньше правила жили только в
 * переносе; второй копией их не делаем — если правило поменяется, оно
 * поменяется в обоих местах сразу.
 *
 * Что ловит (порядок важен только для поля urls):
 *  - profile.php?id=NNN — номер, и он же идёт в urls (по нему перенос ищет
 *    в social_url, если точный поиск ничего не нашёл);
 *  - facebook.com/NNN — числовой профиль без profile.php;
 *  - номера, начинающиеся на 10 или 61 (бывают с буквами на хвосте);
 *  - формат число_строка_число (97693208494_H9wZQ30BEX_61571235444141);
 *  - любое число из 11+ цифр — ВСЕГДА, а не «если до этого ничего не нашли»:
 *    так ловятся логины-номера рядом со ссылкой и c_user из кук.
 *
 * Чего здесь нет: логинов, почт, коротких чисел — это решает вызывающий код.
 */
class FbIdExtractor
{
    const ID_PATTERN = '/\b(10|61)[0-9A-Za-z]{10,23}\b/';

    /**
     * @param string $line Одна строка (без перевода строки)
     * @return array{ids: string[], urls: string[], parsed: bool}
     *         ids — в порядке нахождения, С повторами (как было в parseText);
     *         parsed — сработало хотя бы одно правило
     */
    public static function extract(string $line): array
    {
        $ids = [];
        $urls = [];
        $parsed = false;

        if (preg_match_all('/profile\.php\?id=(\d{8,})/', $line, $urlMatch)) {
            foreach ($urlMatch[1] as $id) {
                $ids[] = $id;
                $urls[] = $id;
            }
            $parsed = true;
        }

        if (preg_match_all('/facebook\.com\/(\d{8,})/', $line, $shortUrlMatch)) {
            foreach ($shortUrlMatch[1] as $id) { $ids[] = $id; }
            $parsed = true;
        }

        if (preg_match_all(self::ID_PATTERN, $line, $matches)) {
            foreach ($matches[0] as $id) { $ids[] = $id; }
            $parsed = true;
        }

        if (preg_match('/^(\d{11,})_[^_]+_(\d{11,})$/', $line, $formatMatches)) {
            if (isset($formatMatches[1])) { $ids[] = $formatMatches[1]; }
            if (isset($formatMatches[2])) { $ids[] = $formatMatches[2]; }
            $parsed = true;
        }

        if (preg_match_all('/\d{11,}/', $line, $numericMatches)) {
            foreach ($numericMatches[0] as $numericId) { $ids[] = $numericId; }
            $parsed = true;
        }

        return ['ids' => $ids, 'urls' => $urls, 'parsed' => $parsed];
    }
}
