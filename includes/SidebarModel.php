<?php
/**
 * SidebarModel — данные боковой колонки главной («как Почта на Маке»):
 * строки статусов с числом, цветом и долей для полоски величины.
 *
 * Чистая логика без базы: на вход — те же byStatus и totals['all'], что
 * получают карточки статусов (DashboardController), поэтому числа в колонке
 * и на карточках не могут разойтись.
 *
 * Чего здесь осознанно НЕТ:
 *   - закреплённых и недавних: они живут в браузере (status-filter.js,
 *     localStorage на таблицу) — колонка берёт их оттуда в modules/sidebar.js;
 *   - фильтрации: щелчок по статусу применяет фильтр через тот же список
 *     статусов в фильтрах (DashboardStatusFilter.selectOnlyStatus).
 *
 * Цвет статуса постоянный: сначала по смыслу слова в имени (ban — красный,
 * sold — графит, trash — серый…), остальные — по хэшу имени из тёплой
 * палитры без красного (он только «плохим») и без графита (он «хорошим»).
 * Индиго и фиолетового нет (решение владельца 05.12.2026: «эти цвета мне не
 * подходят»), зелёного и холодных — тоже («зелёный сюда не вписывается»,
 * 05.12.2026): палитра в тон обоям и графитовой главной кнопке.
 */
require_once __DIR__ . '/Utils.php'; // format_count()

class SidebarModel
{
    /** Слово в имени статуса → цвет. Порядок важен: первое совпадение. */
    const KEYWORD_COLORS = [
        // «invalid» раньше «valid», «Used_Chek_valid» — проверенный, а не «использованный»
        ['ban', 'red'], ['dead', 'red'], ['block', 'red'], ['disabl', 'red'], ['invalid', 'red'],
        ['valid', 'ink'],
        ['trash', 'gray'], ['delete', 'gray'], ['no_cookie', 'gray'], ['used', 'gray'],
        ['sold', 'ink'], ['king', 'ink'],
        ['premium', 'amber'], ['setup', 'amber'],
        ['checkpoint', 'copper'], ['return', 'copper'], ['trend', 'copper'],
        // «perechek_new» — перепроверка, а не «новый»
        ['perechek', 'sand'], ['warmup', 'sand'],
        ['new', 'rose'], ['active', 'rose'],
        ['farm', 'umber'], ['fp_', 'umber'],
        ['need', 'sand'], ['reserve', 'sand'], ['review', 'sand'],
    ];

    /**
     * Палитра для остальных: тёплые, без красного (он «плохим»), без графита
     * («хорошим») и без серого (выбывшим) — чтобы цвет по имени не выдавал
     * себя за смысл.
     */
    const HASH_PALETTE = ['sand', 'amber', 'copper', 'rose', 'umber', 'stone'];

    /**
     * Постоянный цвет статуса — имя токена (--st-<цвет> в core-mac.css).
     *
     * @param string $status
     * @return string
     */
    public static function colorFor(string $status): string
    {
        $lower = mb_strtolower($status, 'UTF-8');
        foreach (self::KEYWORD_COLORS as $pair) {
            if (strpos($lower, $pair[0]) !== false) {
                return $pair[1];
            }
        }
        // crc32 одинаков на 32- и 64-битном PHP после sprintf('%u')
        $hash = (int)sprintf('%u', crc32($lower));
        return self::HASH_PALETTE[$hash % count(self::HASH_PALETTE)];
    }

    /**
     * Строки статусов для колонки.
     *
     * Порядок — по имени без учёта регистра, как в списке статусов фильтра
     * (там владелец привык искать глазами). Пустой статус ('') в общий список
     * не входит: у него своя строка «Без статуса» в конце, если он есть.
     *
     * @param array $byStatus статус => число (как в DashboardController)
     * @return array{rows: array<int, array{name: string, count: int, color: string, share: float}>, empty: int, max: int}
     *         share — доля от самого большого статуса, 0..1, не меньше 0.02 у
     *         ненулевых (тонкая полоска видна всегда)
     */
    public static function statusRows(array $byStatus): array
    {
        $rows = [];
        $empty = 0;
        $max = 0;
        foreach ($byStatus as $name => $count) {
            $name = (string)$name;
            $count = (int)$count;
            if ($name === '') {
                $empty += $count;
                continue;
            }
            $rows[] = ['name' => $name, 'count' => $count];
            if ($count > $max) {
                $max = $count;
            }
        }
        usort($rows, function ($a, $b) {
            $c = strcmp(mb_strtolower($a['name'], 'UTF-8'), mb_strtolower($b['name'], 'UTF-8'));
            return $c !== 0 ? $c : strcmp($a['name'], $b['name']);
        });
        foreach ($rows as $i => $row) {
            $share = $max > 0 ? $row['count'] / $max : 0.0;
            if ($row['count'] > 0 && $share < 0.02) {
                $share = 0.02;
            }
            $rows[$i]['color'] = self::colorFor($row['name']);
            $rows[$i]['share'] = round($share, 3);
        }
        return ['rows' => $rows, 'empty' => $empty, 'max' => $max];
    }

    /** «Мелкие»: статусы, где аккаунтов не больше этого… */
    const SMALL_MAX = 2;
    /** …собираются в одну папку, только если их хотя бы столько. */
    const SMALL_MIN_ROWS = 2;
    /** id папки «Мелкие» — для раскрытости (cookie), у настоящих папок таких нет. */
    const SMALL_ID = '__small__';
    const SMALL_NAME = 'Мелкие';

    /**
     * Раскладка колонки по папкам статусов (с 06.12.2026).
     *
     * Порядок: папки в порядке владельца → статусы вне папок по алфавиту →
     * «Мелкие» (статусы вне папок, где 0–2 аккаунта, если таких хотя бы два).
     * Внутри папки статусы идут в том же порядке, что пришли строки (по
     * алфавиту колонки), а не в порядке хранения: глазами ищут по алфавиту.
     * Статус, которого сейчас нет в таблице, в папке помнится, но строки у
     * него нет; папка без живых статусов остаётся с числом 0. Статус в двух
     * папках (сохранённое должно этого не допускать) — в первой.
     *
     * Тот же расчёт — logic.layout() в assets/js/modules/status-folders.js:
     * сервер раскладывает при загрузке, браузер — после правки папок. Случаи
     * общие: tests/fixtures/status_folders_layout.json.
     *
     * @param array $rows    строки statusRows()['rows'] (name, count, …), уже по алфавиту
     * Значок и цвет папки (icon, color) проходят как есть, если похожи на
     * ключ ([a-z]{1,16}), иначе null; есть ли такой ключ в списке, решает
     * StatusFolders::normalize() при сохранении и разметка при показе.
     *
     * @param array $folders папки [{id, name, statuses[], icon?, color?}] (StatusFoldersStore::load)
     * @param array $openIds id раскрытых папок (cookie браузера), SMALL_ID — «Мелкие»
     * @param bool  $small   собирать ли «Мелкие»
     * @return array{
     *   folders: array<int, array{id: string, name: string, statuses: string[], rows: array, count: int, open: bool,
     *                             icon: string|null, color: string|null}>,
     *   loose: array,
     *   small: array{id: string, name: string, rows: array, count: int, open: bool}|null
     * }
     */
    public static function folderLayout(array $rows, array $folders, array $openIds = [], bool $small = true): array
    {
        $open = [];
        foreach ($openIds as $id) {
            if (is_string($id)) {
                $open[$id] = true;
            }
        }
        $owner = [];   // статус → индекс папки
        $out = [];
        foreach ($folders as $f) {
            if (!is_array($f) || !isset($f['id'], $f['name']) || !is_string($f['id']) || !is_string($f['name'])) {
                continue;
            }
            $stored = [];
            foreach (isset($f['statuses']) && is_array($f['statuses']) ? $f['statuses'] : [] as $st) {
                if ((is_string($st) || is_int($st)) && (string)$st !== '' && !isset($owner[(string)$st])) {
                    $owner[(string)$st] = count($out);
                    $stored[] = (string)$st;
                }
            }
            $out[] = [
                'id' => $f['id'], 'name' => $f['name'], 'statuses' => $stored, 'rows' => [], 'count' => 0,
                'open' => isset($open[$f['id']]),
                'icon' => self::lookKey($f, 'icon'), 'color' => self::lookKey($f, 'color'),
            ];
        }
        $loose = [];
        $tiny = [];
        foreach ($rows as $row) {
            $name = (string)$row['name'];
            $count = max(0, (int)$row['count']);
            if (isset($owner[$name])) {
                $i = $owner[$name];
                $out[$i]['rows'][] = $row;
                $out[$i]['count'] += $count;
            } elseif ($count <= self::SMALL_MAX) {
                $tiny[] = $row;
                $loose[] = $row;
            } else {
                $loose[] = $row;
            }
        }
        $smallGroup = null;
        if ($small && count($tiny) >= self::SMALL_MIN_ROWS) {
            $sum = 0;
            foreach ($tiny as $row) {
                $sum += max(0, (int)$row['count']);
            }
            $smallGroup = ['id' => self::SMALL_ID, 'name' => self::SMALL_NAME, 'rows' => $tiny, 'count' => $sum, 'open' => isset($open[self::SMALL_ID])];
            $loose = array_values(array_filter($loose, function ($row) {
                return max(0, (int)$row['count']) > self::SMALL_MAX;
            }));
        }
        return ['folders' => $out, 'loose' => $loose, 'small' => $smallGroup];
    }

    /** Ключ оформления папки (icon/color) правильного вида или null — как copy() в status-folders.js. */
    private static function lookKey(array $f, string $field)
    {
        return isset($f[$field]) && is_string($f[$field]) && preg_match('~^[a-z]{1,16}$~', $f[$field]) === 1 ? $f[$field] : null;
    }

    /**
     * Группы для заголовка «где я» из раскладки: папка — со всеми своими
     * статусами (и теми, которых сейчас нет), «Мелкие» — с теми, что внутри.
     *
     * @param array $layout folderLayout()
     * @return array<int, array{name: string, statuses: string[]}>
     */
    public static function titleGroups(array $layout): array
    {
        $groups = [];
        foreach (isset($layout['folders']) && is_array($layout['folders']) ? $layout['folders'] : [] as $f) {
            $groups[] = ['name' => (string)$f['name'], 'statuses' => array_values($f['statuses'])];
        }
        if (!empty($layout['small'])) {
            $groups[] = ['name' => (string)$layout['small']['name'], 'statuses' => array_map(function ($r) {
                return (string)$r['name'];
            }, $layout['small']['rows'])];
        }
        return $groups;
    }

    /**
     * Значок панели «Кольцо» (выбран владельцем 05.12.2026 из трёх): кольцо из
     * цветов статусов и силуэт человека на графите. Тот же рисунок — в
     * assets/favicon.svg.
     *
     * @param string $uid приставка к id градиента: значок стоит на странице
     *                    дважды (колонка и шапка), одинаковые id в одном
     *                    документе ломают заливку у второго
     * @return string SVG, декоративный (aria-hidden)
     */
    /**
     * Заголовок «где я» над таблицей, как имя ящика в «Почте»: что выбрано в
     * фильтре по статусу и сколько в этом аккаунтов.
     *
     * Тот же расчёт — viewTitle() в assets/js/modules/sidebar.js: сервер
     * рисует заголовок при загрузке, JS переписывает его после обновления
     * таблицы. Случаи в тестах общие (test_sidebar_model.php и
     * sidebar.test.cjs).
     *
     * Число — сколько аккаунтов в выбранных статусах целиком, а не сколько
     * осталось после поиска и быстрых фильтров (то видно над таблицей:
     * «Показано: 50 из …»). Так же «Почта» показывает число писем ящика.
     *
     * @param array $statuses выбранные статусы (status[] из адреса), повторы не считаются
     * @param bool  $empty    выбран «Без статуса» (empty_status)
     * @param array $byStatus статус → число, пустой статус под ключом ''
     * @param mixed $total    всего аккаунтов; не число — берётся сумма по статусам
     * @param array $groups   папки [{name, statuses[]}] (titleGroups()): если
     *                        выбрано от двух статусов, все они из одной папки и
     *                        выбраны все её статусы, которые сейчас есть в
     *                        таблице, — заголовок = имя папки. «Сейчас есть», а
     *                        не «все сохранённые»: щелчок по папке выбирает
     *                        только живые статусы (у пустых нет галочки в
     *                        списке фильтра).
     * @return array{title: string, count: int}
     */
    public static function viewTitle(array $statuses, bool $empty, array $byStatus, $total, array $groups = []): array
    {
        $names = [];
        $count = 0;
        foreach ($statuses as $st) {
            if (!is_scalar($st)) {
                continue;
            }
            $st = (string)$st;
            if ($st === '' || isset($names[$st])) {
                continue;
            }
            $names[$st] = true;
            $count += self::countOf($byStatus, $st);
        }
        $labels = array_map('strval', array_keys($names));
        if ($empty) {
            $labels[] = 'Без статуса';
            $count += self::countOf($byStatus, '');
        }
        if (!$labels) {
            if (is_numeric($total)) {
                $all = max(0, (int)$total);
            } else {
                $all = 0;
                foreach ($byStatus as $n) {
                    $all += is_numeric($n) ? max(0, (int)$n) : 0;
                }
            }
            return ['title' => 'Все аккаунты', 'count' => $all];
        }
        if (!$empty && count($names) >= 2) {
            foreach ($groups as $g) {
                if (is_array($g) && isset($g['name']) && self::isWholeGroup($names, $g, $byStatus)) {
                    return ['title' => (string)$g['name'], 'count' => $count];
                }
            }
        }
        $n = count($labels);
        if ($n === 1) {
            $title = $labels[0];
        } elseif ($n === 2) {
            $title = $labels[0] . ', ' . $labels[1];
        } else {
            $title = $labels[0] . ', ' . $labels[1] . ' и ещё ' . ($n - 2);
        }
        return ['title' => $title, 'count' => $count];
    }

    /**
     * Подпись под заголовком: «1 аккаунт», «2 аккаунта», «1 585 аккаунтов».
     * Число — format_count() (разряды неразрывным пробелом), как на карточках.
     */
    public static function countCaption(int $n): string
    {
        $n = max(0, $n);
        $mod10 = $n % 10;
        $mod100 = $n % 100;
        if ($mod10 === 1 && $mod100 !== 11) {
            $word = 'аккаунт';
        } elseif ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
            $word = 'аккаунта';
        } else {
            $word = 'аккаунтов';
        }
        return format_count($n) . ' ' . $word;
    }

    /**
     * Имя статуса или папки для колонки: экранированное, с местами переноса
     * (<wbr>) после «_», «-», «.», «/».
     *
     * Зачем (07.12.2026, жалоба владельца «статусы обрезаются»): имена
     * статусов — слитные слова через подчёркивание, браузер сам их не
     * переносит, и длинное имя («Trend_x_farm_new_soft_error», 27 знаков)
     * обрезалось многоточием. <wbr> — только возможность переноса: короткое
     * имя остаётся в одну строку, а текст элемента (его читают поиск и
     * заголовок «где я») не меняется. Слово без разделителей добивает CSS
     * (overflow-wrap: anywhere в core-mac.css).
     *
     * Подряд идущие разделители и разделитель в конце переноса не получают:
     * «a__b_» → «a__<wbr>b_».
     *
     * @param string $name как в базе
     * @return string HTML
     */
    public static function nameHtml(string $name): string
    {
        $safe = function_exists('e') ? e($name) : htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        // После экранирования «&lt;», «&#039;» разделителей не содержат —
        // разметку сущностей перенос не порвёт
        return (string)preg_replace('~([_\-./]+)(?=[^_\-./])~u', '$1<wbr>', $safe);
    }

    /**
     * Строка внизу колонки при выборе нескольких: «Выбрано 2 статуса»,
     * «Выбран 21 статус». То же правило — pickedCaption в sidebar.js.
     */
    public static function pickedCaption(int $n): string
    {
        $n = max(0, $n);
        $mod10 = $n % 10;
        $mod100 = $n % 100;
        if ($mod10 === 1 && $mod100 !== 11) {
            return 'Выбран ' . format_count($n) . ' статус';
        }
        if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
            return 'Выбрано ' . format_count($n) . ' статуса';
        }
        return 'Выбрано ' . format_count($n) . ' статусов';
    }

    /**
     * Выбранное — это вся папка: каждый выбранный статус в ней, и каждый её
     * статус, что сейчас есть в таблице, выбран. Им же колонка подсвечивает
     * строку папки при загрузке (sidebar.php).
     *
     * @param array<string, true> $selected выбранные статусы (ключи)
     * @param array $group    {name, statuses[]}
     * @param array $byStatus статус → число; «есть в таблице» = есть ключ
     */
    public static function isWholeGroup(array $selected, array $group, array $byStatus): bool
    {
        $in = [];
        foreach (isset($group['statuses']) && is_array($group['statuses']) ? $group['statuses'] : [] as $st) {
            if (is_scalar($st)) {
                $in[(string)$st] = true;
            }
        }
        foreach ($selected as $st => $_) {
            if (!isset($in[(string)$st])) {
                return false;
            }
        }
        foreach ($in as $st => $_) {
            if (array_key_exists((string)$st, $byStatus) && !isset($selected[(string)$st])) {
                return false;
            }
        }
        return true;
    }

    /** Число статуса из byStatus; нет ключа или не число — 0. */
    private static function countOf(array $byStatus, string $status): int
    {
        if (!array_key_exists($status, $byStatus) || !is_numeric($byStatus[$status])) {
            return 0;
        }
        return max(0, (int)$byStatus[$status]);
    }

    public static function brandMarkSvg(string $uid): string
    {
        $id = preg_replace('~[^a-z0-9_-]+~i', '', $uid) . 'g';
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" aria-hidden="true" focusable="false">'
            . '<defs><linearGradient id="' . $id . '" x1="0" y1="0" x2="0" y2="1">'
            . '<stop offset="0" stop-color="#4c4c52"/><stop offset="1" stop-color="#171719"/></linearGradient></defs>'
            . '<rect width="64" height="64" fill="url(#' . $id . ')"/>'
            . '<g fill="none" stroke-width="5" transform="rotate(-90 32 32)">'
            . '<circle cx="32" cy="32" r="18" stroke="#f0b445" stroke-dasharray="30 83.1"/>'
            . '<circle cx="32" cy="32" r="18" stroke="#ec8644" stroke-dasharray="24 89.1" stroke-dashoffset="-33.5"/>'
            . '<circle cx="32" cy="32" r="18" stroke="#e5968c" stroke-dasharray="20 93.1" stroke-dashoffset="-61"/>'
            . '<circle cx="32" cy="32" r="18" stroke="#d4b98c" stroke-dasharray="14 99.1" stroke-dashoffset="-84.5"/>'
            . '<circle cx="32" cy="32" r="18" stroke="#b38b67" stroke-dasharray="7.6 105.5" stroke-dashoffset="-102"/>'
            . '</g><circle cx="32" cy="28.2" r="4.6" fill="#f5f5f7"/><path d="M23.6 41.6a8.4 7.2 0 0 1 16.8 0z" fill="#f5f5f7"/></svg>';
    }
}
