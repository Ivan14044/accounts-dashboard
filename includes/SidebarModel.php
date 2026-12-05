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
     * @return array{title: string, count: int}
     */
    public static function viewTitle(array $statuses, bool $empty, array $byStatus, $total): array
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
