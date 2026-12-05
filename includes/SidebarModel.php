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
 * sold — зелёный, trash — серый…), остальные — по хэшу имени из палитры без
 * красного (красный — только «плохим») и без индиго/фиолетового (решение
 * владельца 05.12.2026: «эти цвета мне не подходят»).
 */
class SidebarModel
{
    /** Слово в имени статуса → цвет. Порядок важен: первое совпадение. */
    const KEYWORD_COLORS = [
        // «invalid» раньше «valid», «Used_Chek_valid» — проверенный, а не «использованный»
        ['ban', 'red'], ['dead', 'red'], ['block', 'red'], ['disabl', 'red'], ['invalid', 'red'],
        ['valid', 'mint'],
        ['trash', 'gray'], ['delete', 'gray'], ['no_cookie', 'gray'], ['used', 'gray'],
        ['sold', 'green'], ['king', 'green'],
        ['premium', 'gold'], ['setup', 'gold'],
        ['checkpoint', 'orange'], ['return', 'orange'], ['trend', 'orange'],
        // «perechek_new» — перепроверка, а не «новый»
        ['perechek', 'cyan'], ['warmup', 'cyan'],
        ['new', 'blue'], ['active', 'blue'],
        ['farm', 'brown'], ['fp_', 'brown'],
        ['need', 'yellow'], ['reserve', 'yellow'], ['review', 'yellow'],
    ];

    /** Палитра для остальных: без красного (он для «плохих») и без фиолетового. */
    const HASH_PALETTE = ['blue', 'teal', 'mint', 'cyan', 'green', 'yellow', 'orange', 'pink', 'brown', 'gold'];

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
    public static function brandMarkSvg(string $uid): string
    {
        $id = preg_replace('~[^a-z0-9_-]+~i', '', $uid) . 'g';
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" aria-hidden="true" focusable="false">'
            . '<defs><linearGradient id="' . $id . '" x1="0" y1="0" x2="0" y2="1">'
            . '<stop offset="0" stop-color="#4c4c52"/><stop offset="1" stop-color="#171719"/></linearGradient></defs>'
            . '<rect width="64" height="64" fill="url(#' . $id . ')"/>'
            . '<g fill="none" stroke-width="5" transform="rotate(-90 32 32)">'
            . '<circle cx="32" cy="32" r="18" stroke="#30d158" stroke-dasharray="30 83.1"/>'
            . '<circle cx="32" cy="32" r="18" stroke="#63e6e2" stroke-dasharray="24 89.1" stroke-dashoffset="-33.5"/>'
            . '<circle cx="32" cy="32" r="18" stroke="#e0b04f" stroke-dasharray="20 93.1" stroke-dashoffset="-61"/>'
            . '<circle cx="32" cy="32" r="18" stroke="#ff9f0a" stroke-dasharray="14 99.1" stroke-dashoffset="-84.5"/>'
            . '<circle cx="32" cy="32" r="18" stroke="#ac8e68" stroke-dasharray="7.6 105.5" stroke-dashoffset="-102"/>'
            . '</g><circle cx="32" cy="28.2" r="4.6" fill="#f5f5f7"/><path d="M23.6 41.6a8.4 7.2 0 0 1 16.8 0z" fill="#f5f5f7"/></svg>';
    }
}
