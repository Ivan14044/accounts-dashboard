<?php
/**
 * «Найти по списку»: разбор вставленного текста и сопоставление строк с
 * найденными аккаунтами. Чистая логика, без базы — запросы делает
 * AccountsService::findByPastedList().
 *
 * Строка = один аккаунт в том виде, в каком его присылают: `логин|пароль|…`,
 * `почта:пароль`, голая почта, номер профиля, ссылка на профиль, строка с
 * куками или номер строки в панели. Из строки берутся значения для ТОЧНОГО
 * поиска (по индексам: login, email, id_soc_account, id):
 *   - первое поле (до `|`, табуляции или `;`; дальше до `:`, если это не
 *     ссылка; дальше до пробела) — обычно логин;
 *   - все почты в строке;
 *   - номера профилей — по правилам FbIdExtractor (как в массовом переносе);
 *   - если вся строка — число до 9 цифр, ещё и номер строки панели (id).
 *
 * Чего здесь осознанно нет:
 *   - поиска «похожих» (LIKE по social_url и т.п.): это полный проход по
 *     таблице, а здесь отмечаются аккаунты для массовых действий — лишний
 *     аккаунт в отмеченных хуже ненайденного;
 *   - пароля и прочих полей строки: ищем только по тому, что идентифицирует.
 *
 * Невидимые символы по краям (пробел, табуляция, перевод строки,
 * неразрывный пробел, метка BOM в начале скопированного файла) срезаются и
 * у вставленного текста, и у значений из базы — clean(). На проде 05.12.2026
 * минимум 26 логинов лежали в базе как « 100…» с пробелом впереди: таблица
 * его не показывает, человек копирует логин без пробела, и точный поиск
 * говорил «не найдено». Такие строки база отдаёт отдельным запросом
 * (AccountsRepository::fetchRowsForListMatch).
 *
 * Итог отдаётся НОМЕРАМИ строк (1 — первая строка исходного текста, пустые
 * тоже считаются), а не самими строками: окно показывает и копирует «не
 * найдено» из своего же текста. Строки с куками длинные — на 50 000 строк
 * ответ с текстом весил 2,2 МБ, с номерами — около 105 КБ
 * (замер на стенде 05.12.2026).
 */
require_once __DIR__ . '/FbIdExtractor.php';

class PastedListMatcher
{
    /** Строк за один поиск: столько же принимает массовый перенос */
    const MAX_LINES = 50000;
    /** Длиннее — это не логин и не почта (колонки VARCHAR(255)) */
    const MAX_TOKEN_LENGTH = 255;

    /**
     * Разбор текста на строки и значения для поиска.
     *
     * @param string $text     Вставленный текст
     * @param int    $maxLines Сколько непустых строк брать
     * @return array{lines: array<int, array{n: int, tokens: string[], panel_id: ?int}>,
     *               total_lines: int, truncated: bool}
     *         total_lines — все непустые строки, даже сверх лимита
     */
    public static function parse(string $text, int $maxLines = self::MAX_LINES): array
    {
        $raw = explode("\n", $text);
        $lines = [];
        $total = 0;
        foreach ($raw as $i => $rawLine) {
            $line = self::clean($rawLine);
            if ($line === '') {
                continue;
            }
            $total++;
            if (count($lines) >= $maxLines) {
                continue;
            }
            $lines[] = [
                'n'        => $i + 1,
                'tokens'   => self::lineTokens($line),
                'panel_id' => preg_match('/^\d{1,9}$/', $line) ? (int)$line : null,
            ];
        }
        return ['lines' => $lines, 'total_lines' => $total, 'truncated' => $total > count($lines)];
    }

    /**
     * Все значения для запроса к базе, без повторов (без учёта регистра:
     * коллация базы *_ci всё равно сравнивает так).
     *
     * @param array $lines Результат parse()['lines']
     * @return array{tokens: string[], panel_ids: int[]}
     */
    public static function collectTokens(array $lines): array
    {
        $tokens = [];
        $panelIds = [];
        foreach ($lines as $line) {
            foreach ($line['tokens'] as $t) {
                $key = self::key($t);
                if (!isset($tokens[$key])) {
                    $tokens[$key] = $t;
                }
            }
            if ($line['panel_id'] !== null) {
                $panelIds[$line['panel_id']] = true;
            }
        }
        return ['tokens' => array_values($tokens), 'panel_ids' => array_map('intval', array_keys($panelIds))];
    }

    /**
     * Сопоставить строки с найденными в базе аккаунтами.
     *
     * @param array $lines Результат parse()['lines']
     * @param array $rows  Строки базы: id, login, email, id_soc_account, in_trash (0/1)
     * @return array{
     *   ids: int[],                 живые найденные аккаунты, по возрастанию — их отмечаем
     *   found_lines: int,           строк, нашедших хотя бы один живой аккаунт
     *   not_found: int[],           номера строк, по которым ничего не нашли
     *   in_trash: int[],            номера строк, нашедших только аккаунты в корзине
     *   ambiguous: array,           [{n, count}] — строка нашла больше одного живого
     *   repeated_lines: int         строк, чей аккаунт уже нашла строка выше
     * }
     */
    public static function match(array $lines, array $rows): array
    {
        $byValue = [];   // ключ значения => [id => true]
        $byId = [];      // id => in_trash
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $byId[$id] = !empty($row['in_trash']);
            foreach (['login', 'email', 'id_soc_account'] as $col) {
                $v = isset($row[$col]) ? self::clean((string)$row[$col]) : '';
                if ($v !== '') {
                    $byValue[self::key($v)][$id] = true;
                }
            }
        }

        $ids = [];
        $seenIds = [];
        $foundLines = 0;
        $repeated = 0;
        $notFound = [];
        $inTrash = [];
        $ambiguous = [];

        foreach ($lines as $line) {
            $hit = [];
            foreach ($line['tokens'] as $t) {
                $k = self::key($t);
                if (isset($byValue[$k])) {
                    $hit += $byValue[$k];
                }
            }
            if ($line['panel_id'] !== null && isset($byId[$line['panel_id']])) {
                $hit[$line['panel_id']] = true;
            }

            $live = [];
            $trashed = 0;
            foreach (array_keys($hit) as $id) {
                if (!isset($byId[$id])) {
                    continue;
                }
                if ($byId[$id]) {
                    $trashed++;
                } else {
                    $live[] = $id;
                }
            }

            if (!$live) {
                if ($trashed > 0) {
                    $inTrash[] = $line['n'];
                } else {
                    $notFound[] = $line['n'];
                }
                continue;
            }

            $foundLines++;
            if (count($live) > 1) {
                $ambiguous[] = ['n' => $line['n'], 'count' => count($live)];
            }
            $allSeen = true;
            foreach ($live as $id) {
                if (!isset($seenIds[$id])) {
                    $allSeen = false;
                    $seenIds[$id] = true;
                    $ids[] = $id;
                }
            }
            if ($allSeen) {
                $repeated++;
            }
        }

        sort($ids);
        return [
            'ids'            => $ids,
            'found_lines'    => $foundLines,
            'not_found'      => $notFound,
            'in_trash'       => $inTrash,
            'ambiguous'      => $ambiguous,
            'repeated_lines' => $repeated,
        ];
    }

    /**
     * Значения для поиска из одной (непустой, обрезанной) строки.
     *
     * @return string[] без повторов (без учёта регистра), в порядке нахождения
     */
    private static function lineTokens(string $line): array
    {
        $found = [];

        // Первое поле: до | / табуляции / ;
        $parts = preg_split('/[|\t;]/', $line);
        $first = self::clean((string)$parts[0]);
        // логин:пароль — но не ссылка (https://…)
        if (strpos($first, ':') !== false && strpos($first, '://') === false) {
            $first = self::clean(substr($first, 0, strpos($first, ':')));
        }
        // «логин пароль» через пробел
        if (preg_match('/\s/u', $first)) {
            $first = (string)preg_split('/\s+/u', $first)[0];
        }
        if ($first !== '') {
            $found[] = $first;
        }

        if (preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $line, $m)) {
            foreach ($m[0] as $email) {
                $found[] = $email;
            }
        }

        $fb = FbIdExtractor::extract($line);
        foreach ($fb['ids'] as $id) {
            $found[] = $id;
        }

        $tokens = [];
        foreach ($found as $t) {
            $t = self::clean($t);
            if ($t === '' || strlen($t) > self::MAX_TOKEN_LENGTH) {
                continue;
            }
            $key = self::key($t);
            if (!isset($tokens[$key])) {
                $tokens[$key] = $t;
            }
        }
        return array_values($tokens);
    }

    /**
     * Срезать невидимые символы по краям: пробельные (в т.ч. неразрывный
     * пробел), метку BOM и пробел нулевой ширины. Обычный trim() неразрывный
     * пробел и BOM не трогает.
     *
     * Битый UTF-8 регулярка с /u не разбирает — тогда хотя бы обычный trim().
     */
    public static function clean(string $value): string
    {
        $out = preg_replace('/^[\s\x{00A0}\x{FEFF}\x{200B}]+|[\s\x{00A0}\x{FEFF}\x{200B}]+$/u', '', $value);
        return $out === null ? trim($value) : $out;
    }

    /** Ключ сравнения: без учёта регистра, как коллация базы */
    private static function key(string $value): string
    {
        return mb_strtolower($value, 'UTF-8');
    }
}
