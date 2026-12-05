<?php
/**
 * Расчёт массовой смены статуса ДО того, как она выполнена.
 *
 * Зачем. Окно «Изменить статус» раньше не показывало, сколько строк реально
 * изменится, а сервер считал «обновлёнными» и те, что уже стояли в нужном
 * статусе: им просто сдвигалась дата правки (`updated_at = CURRENT_TIMESTAMP`),
 * и MySQL засчитывал строку как изменённую. Теперь запрошенный набор
 * раскладывается на три кучки:
 *   - change  — статус будет изменён;
 *   - already — уже стоит ровно этот статус. Сравнение строгое (`===`):
 *               коллация MySQL регистронезависимая и склеила бы 'Used' и 'used',
 *               тот же инвариант, что в {@see StatusRevertPlanner};
 *   - missing — id нет среди живых строк: удалён насовсем или лежит в корзине.
 *
 * Плюс «отпечаток» набора change вместе с целевым статусом. Окно показывает
 * число и запоминает отпечаток; при нажатии «Применить» сервер считает план
 * заново, и если отпечаток не совпал (внешняя программа или коллега успели
 * что-то поменять), отказывается применять молча и отдаёт свежий расчёт.
 * Исходные статусы в отпечаток НЕ входят: строка, перешедшая из «a» в «b»,
 * всё равно будет переведена в целевой статус, а число не изменилось.
 *
 * Чего здесь НЕТ: обращений к базе. На вход — уже прочитанные строки, поэтому
 * расчёт покрывается тестом без БД (tests/test_bulk_status_planner.php).
 */
class BulkStatusPlanner {
    /**
     * Разложить набор на «изменятся / уже на месте / не найдены».
     *
     * @param array|null $requestedIds Запрошенные id (режим «выбранные»). null —
     *        режим «по фильтру»: запрошено ровно то, что нашлось, пропавших нет.
     *        Повторы и строки-числа допустимы ("2" и 2 — один id).
     * @param array $rows Живые строки (не в корзине): [['id' => int, 'status' => ?string], ...].
     *        Строки с id вне запрошенного набора игнорируются, повторы — тоже.
     * @param string $target Новый статус, непустой.
     * @return array{
     *   requested:int, found:int, missing:int, already:int, change:int,
     *   change_ids:int[],
     *   from:array<int,array{status:string,count:int}>,
     *   fingerprint:string
     * } `from` — откуда уйдут строки: по убыванию числа, при равенстве по имени;
     *   null и '' — одна строка с status ''. `change_ids` идут по возрастанию.
     * @throws InvalidArgumentException Если целевой статус пустой.
     */
    public static function plan($requestedIds, array $rows, string $target): array {
        if ($target === '') {
            throw new InvalidArgumentException('Target status is required');
        }

        $requested = null;
        if ($requestedIds !== null) {
            $requested = [];
            foreach ($requestedIds as $id) {
                $requested[(int)$id] = true;
            }
        }

        $seen = [];
        $changeIds = [];
        $already = 0;
        $from = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            if (isset($seen[$id])) {
                continue;
            }
            if ($requested !== null && !isset($requested[$id])) {
                continue;
            }
            $seen[$id] = true;

            $status = isset($row['status']) ? (string)$row['status'] : '';
            if ($status === $target) {
                $already++;
                continue;
            }
            $changeIds[] = $id;
            $from[$status] = isset($from[$status]) ? $from[$status] + 1 : 1;
        }

        sort($changeIds, SORT_NUMERIC);

        $fromList = [];
        foreach ($from as $status => $count) {
            // Ключ-число PHP сам превращает в int ('123' => 123) — возвращаем строку
            $fromList[] = ['status' => (string)$status, 'count' => $count];
        }
        usort($fromList, function ($a, $b) {
            if ($a['count'] !== $b['count']) {
                return $b['count'] - $a['count'];
            }
            return strcmp($a['status'], $b['status']);
        });

        $found = count($seen);
        $requestedCount = $requested === null ? $found : count($requested);

        return [
            'requested'   => $requestedCount,
            'found'       => $found,
            'missing'     => $requestedCount - $found,
            'already'     => $already,
            'change'      => count($changeIds),
            'change_ids'  => $changeIds,
            'from'        => $fromList,
            'fingerprint' => sha1($target . "\n" . implode(',', $changeIds)),
        ];
    }

    /**
     * План без списка id — для ответа сервера: десятки тысяч чисел в окно
     * не нужны, ему нужны числа, разбивка и отпечаток.
     *
     * @param array $plan Результат {@see plan()}
     * @return array Тот же план без ключа change_ids
     */
    public static function summary(array $plan): array {
        unset($plan['change_ids']);
        return $plan;
    }
}
