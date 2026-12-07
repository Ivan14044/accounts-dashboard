<?php
/**
 * Расчёт удаления выбранных аккаунтов в корзину ДО того, как оно выполнено.
 *
 * Зачем (07.12.2026). Окно проверки на валидность отправляет в корзину
 * невалидных, а между проверкой и нажатием «В корзину» может пройти сколько
 * угодно времени. Если за это время аккаунт перевели в другой статус
 * (внешняя программа взяла его в работу, коллега переложил), удалять его по
 * старому результату проверки нельзя. Окно присылает статус, который был у
 * аккаунта в момент проверки («сверка»); расчёт откладывает тех, у кого он
 * с тех пор сменился (moved). Сравнение строгое (`===`): коллация MySQL
 * регистронезависимая и склеила бы 'Used' и 'used' — тот же инвариант, что в
 * {@see BulkStatusPlanner} и {@see StatusRevertPlanner}.
 *
 * Плюс отпечаток набора на удаление — как у смены статуса: окно показывает
 * число в вопросе, а сервер при «да» считает заново и при несовпадении
 * ничего не удаляет (HTTP 409).
 *
 * Кучки:
 *   - change  — уйдут в корзину;
 *   - moved   — живые, но статус сменился после проверки (или сверка
 *               противоречива) — не трогаем;
 *   - missing — нет среди живых: уже в корзине или стёрты.
 *
 * Чего здесь НЕТ: обращений к базе. На вход — уже прочитанные строки, поэтому
 * расчёт покрывается тестом без БД (tests/test_delete_planner.php).
 */
class DeletePlanner {
    /**
     * Разложить набор на «удалим / статус сменился / нет среди живых».
     *
     * @param array $requestedIds Запрошенные id. Повторы и строки-числа допустимы.
     * @param array $rows Живые строки: [['id' => int, 'status' => ?string], ...].
     *        Строки вне запрошенного набора и повторы игнорируются.
     * @param array|null $expect Сверка из {@see normalizeExpect()}: id => статус
     *        при проверке (null — сверка противоречива, не удалять). id без
     *        записи не сверяются. null целиком — сверки нет (таблица).
     * @return array{
     *   requested:int, found:int, missing:int, moved:int, change:int,
     *   change_ids:int[],
     *   from:array<int,array{status:string,count:int}>,
     *   moved_to:array<int,array{status:string,count:int}>,
     *   fingerprint:string
     * } `from` — из каких статусов уходят в корзину, `moved_to` — где сейчас
     *   отложенные; оба по убыванию числа, при равенстве по имени.
     */
    public static function plan(array $requestedIds, array $rows, $expect): array {
        $requested = [];
        foreach ($requestedIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $requested[$id] = true;
            }
        }
        $expect = is_array($expect) ? $expect : null;

        $seen = [];
        $changeIds = [];
        $from = [];
        $movedTo = [];
        $moved = 0;
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            if (isset($seen[$id]) || !isset($requested[$id])) {
                continue;
            }
            $seen[$id] = true;
            $status = isset($row['status']) ? (string)$row['status'] : '';

            if ($expect !== null && array_key_exists($id, $expect) && $expect[$id] !== $status) {
                $moved++;
                $movedTo[$status] = isset($movedTo[$status]) ? $movedTo[$status] + 1 : 1;
                continue;
            }
            $changeIds[] = $id;
            $from[$status] = isset($from[$status]) ? $from[$status] + 1 : 1;
        }
        sort($changeIds, SORT_NUMERIC);

        $found = count($seen);
        return [
            'requested'   => count($requested),
            'found'       => $found,
            'missing'     => count($requested) - $found,
            'moved'       => $moved,
            'change'      => count($changeIds),
            'change_ids'  => $changeIds,
            'from'        => self::countList($from),
            'moved_to'    => self::countList($movedTo),
            // Префикс — чтобы отпечаток удаления не совпал с отпечатком смены
            // статуса того же набора: это разные операции
            'fingerprint' => sha1("delete\n" . implode(',', $changeIds)),
        ];
    }

    /**
     * Разобрать присланную окном сверку.
     *
     * Формат на проводе сгруппирован по статусу, чтобы тело запроса не росло
     * вдвое: на 50 000 id карта «id => статус» весила бы ~1,4 МБ при потолке
     * read_json_input() в 1 МБ, а группы — примерно столько же, сколько сам
     * список id.
     *   [{"status": "locked_no_way", "ids": [1, 2]}, {"status": "", "ids": [6]}]
     *
     * Мусор не роняет запрос: берутся только целые id > 0 и строковый статус.
     * Если один id пришёл в двух разных статусах, сверка по нему противоречива —
     * он помечается null и не удаляется.
     *
     * @param mixed $raw
     * @return array<int,?string>|null id => статус при проверке; null — сверки нет
     */
    public static function normalizeExpect($raw) {
        if (!is_array($raw) || empty($raw)) {
            return null;
        }
        $out = [];
        foreach ($raw as $group) {
            if (!is_array($group) || !isset($group['status'], $group['ids'])
                || !is_string($group['status']) || !is_array($group['ids'])) {
                continue;
            }
            foreach ($group['ids'] as $id) {
                if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                    continue;
                }
                $id = (int)$id;
                if ($id <= 0) {
                    continue;
                }
                if (array_key_exists($id, $out) && $out[$id] !== $group['status']) {
                    $out[$id] = null;
                } else {
                    $out[$id] = $group['status'];
                }
            }
        }
        return empty($out) ? null : $out;
    }

    /**
     * План без списка id — для ответа окну.
     *
     * @param array $plan Результат {@see plan()}
     * @return array
     */
    public static function summary(array $plan): array {
        unset($plan['change_ids']);
        return $plan;
    }

    /** status => count в список по убыванию числа, при равенстве по имени. */
    private static function countList(array $counts): array {
        $list = [];
        foreach ($counts as $status => $count) {
            // Ключ-число PHP сам превращает в int ('123' => 123) — возвращаем строку
            $list[] = ['status' => (string)$status, 'count' => $count];
        }
        usort($list, function ($a, $b) {
            if ($a['count'] !== $b['count']) {
                return $b['count'] - $a['count'];
            }
            return strcmp($a['status'], $b['status']);
        });
        return $list;
    }
}
