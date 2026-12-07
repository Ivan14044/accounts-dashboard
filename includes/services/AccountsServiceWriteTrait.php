<?php
/**
 * Изменение и удаление аккаунтов с audit-логированием.
 *
 * Здесь живут update*, delete*, restoreAccounts — все они:
 *   1) собирают старое состояние или ID-список под фильтром,
 *   2) делегируют изменение в {@see AccountsRepository},
 *   3) пишут event в {@see AuditLogger} (ошибки логирования не ломают UPDATE).
 *
 * Подключается в {@see AccountsService} через `use`.
 */
trait AccountsServiceWriteTrait {
    /**
     * Обновление статуса для выбранных аккаунтов
     * Делегирует работу в AccountsRepository с логированием в audit log
     */
    public function updateStatus(array $ids, string $status): int {
        // Логируем изменения в audit log ДО обновления (чтобы сохранить старые значения)
        $auditLogger = null;
        try {
            $auditLogger = AuditLogger::getInstance();
            if ($auditLogger->isEnabled()) {
                $auditLogger->beginAction('update_status', $this->table,
                    'Смена статуса на «' . $status . '» (' . count($ids) . ' акк.)');
                $auditLogger->logBulkChange($ids, 'status', null, $status, null, $this->table);
            }
        } catch (Exception $e) {
            Logger::warning('Audit log failed for updateStatus', ['error' => $e->getMessage()]);
        }

        // Делегируем в репозиторий
        $affectedRows = 0;
        try {
            $affectedRows = $this->repository->updateStatus($ids, $status);
        } finally {
            if ($auditLogger !== null) {
                try { $auditLogger->finishAction($affectedRows); } catch (Exception $e) {}
            }
        }
        return $affectedRows;
    }

    /**
     * Обновление статуса для всех записей по фильтру
     * Делегирует работу в AccountsRepository с логированием в audit log
     */
    public function updateStatusByFilter(FilterBuilder $filter, string $status): int {
        // Получаем ID аккаунтов, которые будут обновлены, для audit log
        $auditLogger = null;
        try {
            $auditLogger = AuditLogger::getInstance();
            if ($auditLogger->isEnabled()) {
                $ids = $this->collectIdsByFilter($filter);
                if (!empty($ids)) {
                    $auditLogger->beginAction('update_status', $this->table,
                        'Смена статуса по фильтру на «' . $status . '» (' . count($ids) . ' акк.)');
                    $auditLogger->logBulkChange($ids, 'status', null, $status, null, $this->table);
                }
            }
        } catch (Exception $e) {
            Logger::warning('Audit log failed for updateStatusByFilter', ['error' => $e->getMessage()]);
        }

        // Делегируем в репозиторий
        $affectedRows = 0;
        try {
            $affectedRows = $this->repository->updateStatusByFilter($filter, $status);
        } finally {
            if ($auditLogger !== null) {
                try { $auditLogger->finishAction($affectedRows); } catch (Exception $e) {}
            }
        }
        return $affectedRows;
    }

    /**
     * Расчёт смены статуса для выбранных id: что изменится, что уже стоит в
     * этом статусе, чего нет среди живых строк. Ничего не меняет.
     *
     * @param int[]  $ids    Выбранные id (уже провалидированные)
     * @param string $status Новый статус
     * @return array План {@see BulkStatusPlanner::plan()}
     * @throws Exception Если прочитать статусы не удалось
     */
    public function planStatusChangeByIds(array $ids, string $status): array {
        return BulkStatusPlanner::plan($ids, $this->repository->fetchLiveStatusesByIds($ids), $status);
    }

    /**
     * Расчёт смены статуса «всем по фильтру». Ничего не меняет.
     *
     * @param FilterBuilder $filter Фильтр; без условий — отказ (защита от «всем вообще»)
     * @param string        $status Новый статус
     * @return array План {@see BulkStatusPlanner::plan()}
     * @throws InvalidArgumentException Если в фильтре нет условий
     * @throws Exception Если прочитать строки не удалось
     */
    public function planStatusChangeByFilter(FilterBuilder $filter, string $status): array {
        if ($filter->getConditionsCount() === 0) {
            throw new InvalidArgumentException('Нельзя применить ко всем без фильтра. Уточните фильтры или выберите строки.');
        }
        return BulkStatusPlanner::plan(null, $this->repository->fetchStatusesByFilter($filter), $status);
    }

    /**
     * Выполнить рассчитанную смену статуса: одна операция в списке действий
     * (значит, одна отмена), строка истории на каждый реально изменённый аккаунт.
     *
     * Чем отличается от {@see updateStatus()} / {@see updateStatusByFilter()}:
     *   - меняются только строки из $plan['change_ids']. Уже стоящие в статусе
     *     не трогаются — раньше им сдвигалась дата правки, и они попадали в
     *     число «обновлено»;
     *   - «по фильтру» меняется по списку id, а не повторным UPDATE по фильтру:
     *     ровно те строки, что посчитаны и записаны в журнал;
     *   - сбой журнала НЕ глотается. Если историю записать не удалось, статус
     *     не меняется, а вызывающий получает исключение. Старые методы в этом
     *     случае меняли статус молча, и операцию потом нельзя было ни отменить,
     *     ни разобрать — на проде так пропали из журнала целые смены статуса
     *     (см. CLAUDE.md, «Журнал теряет часть смен статуса»).
     *
     * @param array  $plan     План {@see BulkStatusPlanner::plan()} для этого же $status
     * @param string $status   Новый статус
     * @param bool   $byFilter Операция «всем по фильтру» — только для подписи в журнале
     * @return array{changed:int, action_id:?int} Сколько строк реально изменено и
     *         id операции в списке действий (null — журнал выключен или менять было нечего)
     * @throws RuntimeException Если журнал не записался (данные не тронуты)
     * @throws Exception Если упал сам UPDATE (данные не тронуты — части идут одной транзакцией)
     */
    public function applyStatusPlan(array $plan, string $status, bool $byFilter = false): array {
        $ids = $plan['change_ids'];
        if (empty($ids)) {
            return ['changed' => 0, 'action_id' => null];
        }

        $audit = AuditLogger::getInstance();
        $actionId = null;
        if ($audit->isEnabled()) {
            $actionId = $audit->beginAction('update_status', $this->table, self::describeStatusChange($plan, $status, $byFilter));
            if ($actionId === null) {
                throw new RuntimeException('Не удалось записать операцию в журнал — статус не менялся. Попробуйте ещё раз.');
            }
            try {
                $audit->logBulkChange($ids, 'status', null, $status, null, $this->table);
                $journalFailed = $audit->lastWriteFailed();
            } catch (Throwable $e) {
                Logger::error('applyStatusPlan: audit write threw', ['error' => $e->getMessage()]);
                $journalFailed = true;
            }
            if ($journalFailed) {
                $audit->abortAction();
                throw new RuntimeException('Не удалось записать изменения в журнал — статус не менялся. Попробуйте ещё раз.');
            }
        }

        try {
            $changed = $this->repository->updateStatus($ids, $status);
        } catch (Throwable $e) {
            if ($actionId !== null) {
                $audit->abortAction();
            }
            throw $e;
        }

        if ($actionId !== null) {
            if ($changed > 0) {
                $audit->finishAction($changed);
            } else {
                // Все строки успели встать в статус без нас — история этой
                // операции описывала бы изменения, которых не было
                $audit->abortAction();
            }
        }
        return ['changed' => $changed, 'action_id' => $changed > 0 ? $actionId : null];
    }

    /**
     * Подпись операции для списка действий: куда, сколько и откуда.
     * Пример: «Смена статуса по фильтру на «sold» (1214 акк.): из «new» 1000, «used» 214».
     *
     * @param array  $plan
     * @param string $status
     * @param bool   $byFilter
     * @return string
     */
    private static function describeStatusChange(array $plan, string $status, bool $byFilter): string {
        $text = ($byFilter ? 'Смена статуса по фильтру' : 'Смена статуса')
            . ' на «' . $status . '» (' . $plan['change'] . ' акк.)';
        $parts = [];
        foreach (array_slice($plan['from'], 0, 3) as $f) {
            $parts[] = '«' . ($f['status'] === '' ? 'пустой' : $f['status']) . '» ' . $f['count'];
        }
        if (!empty($parts)) {
            $rest = count($plan['from']) - count($parts);
            $text .= ': из ' . implode(', ', $parts) . ($rest > 0 ? ' и ещё ' . $rest . ' стат.' : '');
        }
        return $text;
    }

    /**
     * ID записей, попадающих под фильтр (для audit log перед массовой операцией).
     *
     * @param FilterBuilder $filter
     * @param string $extraWhere Дополнительное условие (без ведущего AND)
     * @return int[]
     */
    private function collectIdsByFilter(FilterBuilder $filter, string $extraWhere = ''): array {
        $where = $filter->getWhereClause();
        $params = $filter->getParams();
        if ($extraWhere !== '') {
            $where = $where ? ($where . ' AND ' . $extraWhere) : ('WHERE ' . $extraWhere);
        }
        $sql = "SELECT id FROM {$this->table} " . ($where ?: '');
        $mysqli = $this->db->getConnection();
        $stmt = $mysqli->prepare($sql);
        if (!$stmt) {
            return [];
        }
        if (!empty($params)) {
            $stmt->bind_param($filter->getParamTypes(), ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $ids = [];
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int)$row['id'];
        }
        $stmt->close();
        return $ids;
    }

    /**
     * Обновление одного поля для одной записи
     * Делегирует работу в AccountsRepository с логированием в audit log
     */
    public function updateField(int $id, string $field, $value): int {
        // Получаем старое значение для audit log
        $oldValue = null;
        $auditLogger = null;
        try {
            $auditLogger = AuditLogger::getInstance();
            if ($auditLogger->isEnabled()) {
                $oldAccount = $this->getAccountById($id);
                $oldValue = $oldAccount[$field] ?? null;
                $auditLogger->beginAction('update_field', $this->table,
                    'Изменение поля «' . $field . '» у аккаунта #' . $id);
            }
        } catch (Exception $e) {
            // Игнорируем ошибки audit log
        }

        // Делегируем в репозиторий
        $affectedRows = $this->repository->updateField($id, $field, $value);

        // Логируем изменение в audit log
        if ($auditLogger !== null && $auditLogger->isEnabled()) {
            try {
                if ($affectedRows > 0) {
                    $auditLogger->logChange($id, $field, $oldValue, $value);
                }
                $auditLogger->finishAction($affectedRows);
            } catch (Exception $e) {
                // Игнорируем ошибки audit log
            }
        }

        return $affectedRows;
    }

    /**
     * Массовое обновление поля
     * Делегирует работу в AccountsRepository с логированием в audit log
     */
    public function bulkUpdateField(array $ids, string $field, $value): int {
        // Логируем изменения в audit log
        $auditLogger = null;
        try {
            $auditLogger = AuditLogger::getInstance();
            if ($auditLogger->isEnabled()) {
                $auditLogger->beginAction('bulk_update_field', $this->table,
                    'Массовое изменение поля «' . $field . '» (' . count($ids) . ' акк.)');
                $auditLogger->logBulkChange($ids, $field, null, $value, null, $this->table);
            }
        } catch (Exception $e) {
            // Игнорируем ошибки audit log
        }

        // Делегируем в репозиторий
        $affectedRows = 0;
        try {
            $affectedRows = $this->repository->bulkUpdateField($ids, $field, $value);
        } finally {
            if ($auditLogger !== null) {
                try { $auditLogger->finishAction($affectedRows); } catch (Exception $e) {}
            }
        }
        return $affectedRows;
    }

    /**
     * Массовое обновление произвольного поля по фильтру
     * Делегирует работу в AccountsRepository, предварительно фиксируя старые значения в audit log.
     */
    public function updateFieldByFilter(FilterBuilder $filter, string $field, $value): int {
        // AUDIT: зеркалит схему updateStatusByFilter — сначала собираем ID по фильтру,
        // потом logBulkChange (который сам прочитает старые значения через $field),
        // потом основной UPDATE.
        $auditLogger = null;
        try {
            $auditLogger = AuditLogger::getInstance();
            if ($auditLogger->isEnabled()) {
                $ids = $this->collectIdsByFilter($filter);
                if (!empty($ids)) {
                    $auditLogger->beginAction('bulk_update_field', $this->table,
                        'Изменение поля «' . $field . '» по фильтру (' . count($ids) . ' акк.)');
                    $auditLogger->logBulkChange($ids, $field, null, $value, null, $this->table);
                }
            }
        } catch (Exception $e) {
            Logger::warning('Audit log failed for updateFieldByFilter', [
                'field' => $field,
                'error' => $e->getMessage(),
            ]);
        }

        $affectedRows = 0;
        try {
            $affectedRows = $this->repository->updateFieldByFilter($filter, $field, $value);
        } finally {
            if ($auditLogger !== null) {
                try { $auditLogger->finishAction($affectedRows); } catch (Exception $e) {}
            }
        }
        return $affectedRows;
    }

    /**
     * Массовое обновление поля по всей таблице (использовать только после явного подтверждения)
     * Делегирует работу в AccountsRepository
     */
    public function updateFieldForAll(string $field, $value): int {
        return $this->repository->updateFieldForAll($field, $value);
    }

    /**
     * Удаление аккаунтов по ID в корзину (или насовсем, если в таблице нет
     * deleted_at). Обёртка над {@see planDeleteByIds()} + {@see applyDeletePlan()}
     * без сверки — для вызовов, которым расчёт не нужен (страница дублей).
     *
     * С 07.12.2026 сбой журнала НЕ глотается: раньше удаление проходило молча,
     * и отменить его потом было нечем. Теперь — исключение, данные не тронуты.
     *
     * @param array $ids Id аккаунтов
     * @return int Сколько строк перенесено в корзину (или удалено физически)
     * @throws RuntimeException Если журнал не записался (ничего не удалено)
     */
    public function deleteAccounts(array $ids): int {
        $result = $this->applyDeletePlan($this->planDeleteByIds($ids, null));
        return $result['changed'];
    }

    /**
     * Расчёт удаления выбранных в корзину. Ничего не меняет.
     *
     * @param array      $ids    Запрошенные id
     * @param array|null $expect Сверка {@see DeletePlanner::normalizeExpect()}:
     *        статус каждого аккаунта в момент проверки на валидность. Кто с тех
     *        пор сменил статус — не удаляется. null — без сверки.
     * @return array План {@see DeletePlanner::plan()}
     * @throws Exception Если прочитать строки не удалось
     */
    public function planDeleteByIds(array $ids, $expect): array {
        return DeletePlanner::plan($ids, $this->repository->fetchLiveStatusesByIds($ids), $expect);
    }

    /**
     * Выполнить рассчитанное удаление: одна операция в списке действий (одна
     * отмена), строка истории на каждый удаляемый аккаунт.
     *
     * Журнал пишется ДО удаления и строго, как в {@see applyStatusPlan()}:
     *   - журнал не записался — исключение, ничего не удалено, пустой
     *     операции в списке действий не остаётся;
     *   - упало само удаление (части по 500 идут одной транзакцией, поэтому
     *     не удалено ничего) — журнал этой операции вычищается.
     * Раньше {@see deleteAccounts()} глотал сбой журнала: удаление проходило,
     * а отменить его было нечем (см. CLAUDE.md, «Журнал теряет часть смен
     * статуса» — там та же грабля у статусов).
     * В журнал попадают только живые строки — корзину отмена не трогает
     * (стережёт tests/integration_delete_audit_mysql.php).
     *
     * @param array $plan План {@see planDeleteByIds()}
     * @return array{changed:int, action_id:?int}
     * @throws RuntimeException Если журнал не записался (данные не тронуты)
     * @throws Exception Если упало само удаление (данные не тронуты)
     */
    public function applyDeletePlan(array $plan): array {
        $ids = $plan['change_ids'];
        if (empty($ids)) {
            return ['changed' => 0, 'action_id' => null];
        }
        $softDelete = $this->metadata->columnExists('deleted_at');

        $audit = AuditLogger::getInstance();
        $actionId = null;
        if ($audit->isEnabled()) {
            $actionId = $audit->beginAction('delete', $this->table, self::describeDelete($plan));
            if ($actionId === null) {
                throw new RuntimeException('Не удалось записать операцию в журнал — ничего не удалено. Попробуйте ещё раз.');
            }
            try {
                $audit->logBulkKnownChange($ids, 'deleted_at', null,
                    $softDelete ? date('Y-m-d H:i:s') : 'DELETED', null, $this->table);
                $journalFailed = $audit->lastWriteFailed();
            } catch (Throwable $e) {
                Logger::error('applyDeletePlan: audit write threw', ['error' => $e->getMessage()]);
                $journalFailed = true;
            }
            if ($journalFailed) {
                $audit->abortAction();
                throw new RuntimeException('Не удалось записать удаление в журнал — ничего не удалено. Попробуйте ещё раз.');
            }
        }

        try {
            $changed = $this->repository->deleteAccounts($ids);
        } catch (Throwable $e) {
            if ($actionId !== null) {
                $audit->abortAction();
            }
            throw $e;
        }

        if ($actionId !== null) {
            if ($changed > 0) {
                $audit->finishAction($changed);
            } else {
                // Все успели уйти в корзину без нас — история описывала бы
                // удаления, которых не было
                $audit->abortAction();
            }
        }
        return ['changed' => $changed, 'action_id' => $changed > 0 ? $actionId : null];
    }

    /**
     * Подпись удаления для списка действий: сколько и откуда.
     * Пример: «Удаление в корзину (4 акк.): из «locked_no_way» 4».
     */
    private static function describeDelete(array $plan): string {
        $text = 'Удаление в корзину (' . $plan['change'] . ' акк.)';
        $parts = [];
        foreach (array_slice($plan['from'], 0, 3) as $f) {
            $parts[] = '«' . ($f['status'] === '' ? 'пустой' : $f['status']) . '» ' . $f['count'];
        }
        if (!empty($parts)) {
            $rest = count($plan['from']) - count($parts);
            $text .= ': из ' . implode(', ', $parts) . ($rest > 0 ? ' и ещё ' . $rest . ' стат.' : '');
        }
        return $text;
    }

    /**
     * Удаление аккаунтов по фильтру (Soft Delete - в корзину)
     * Делегирует работу в AccountsRepository с логированием в audit log
     */
    public function deleteAccountsByFilter(FilterBuilder $filter): int {
        // Проверяем, поддерживается ли Soft Delete для логирования
        $supportsSoftDelete = $this->metadata->columnExists('deleted_at');

        // AUDIT: собираем ID ДО удаления. Раньше ID добирались после удаления
        // эвристикой «deleted_at за последнюю минуту LIMIT 100» — при массовом
        // удалении история теряла всё сверх 100 строк и могла захватить чужие удаления.
        $auditLogger = null;
        if ($supportsSoftDelete) {
            try {
                $auditLogger = AuditLogger::getInstance();
                if ($auditLogger->isEnabled()) {
                    // Логируем только строки, которые реально перейдут в корзину
                    $ids = $this->collectIdsByFilter($filter, 'deleted_at IS NULL');
                    if (!empty($ids)) {
                        $auditLogger->beginAction('delete', $this->table,
                            'Удаление в корзину по фильтру (' . count($ids) . ' акк.)');
                        $auditLogger->logBulkChange($ids, 'deleted_at', null, date('Y-m-d H:i:s'), null, $this->table);
                    } else {
                        $auditLogger = null;
                    }
                }
            } catch (Exception $e) {
                $auditLogger = null;
                // Игнорируем ошибки audit log
            }
        }

        // Делегируем в репозиторий
        $affectedRows = 0;
        try {
            $affectedRows = $this->repository->deleteAccountsByFilter($filter);
        } finally {
            if ($auditLogger !== null) {
                try { $auditLogger->finishAction($affectedRows); } catch (Exception $e) {}
            }
        }

        return $affectedRows;
    }

    /**
     * Восстановление аккаунтов из корзины (Soft Delete)
     * Делегирует работу в AccountsRepository с логированием в audit log
     *
     * @param array $ids Массив ID аккаунтов для восстановления
     * @return int Количество восстановленных аккаунтов
     */
    public function restoreAccounts(array $ids): int {
        // Делегируем в репозиторий
        $affectedRows = $this->repository->restoreAccounts($ids);

        // Логируем восстановление в audit log
        try {
            $auditLogger = AuditLogger::getInstance();
            if ($auditLogger->isEnabled() && $affectedRows > 0) {
                // Получаем ID восстановленных аккаунтов для логирования (используем prepared statement)
                $validIds = array_filter(array_map('intval', $ids));
                if (!empty($validIds)) {
                    $placeholders = str_repeat('?,', count($validIds) - 1) . '?';
                    $restoredQuery = "SELECT id FROM {$this->table} WHERE id IN ($placeholders) AND deleted_at IS NULL LIMIT 100";
                    $restoredStmt = $this->db->getConnection()->prepare($restoredQuery);
                    if ($restoredStmt) {
                        $types = str_repeat('i', count($validIds));
                        $restoredStmt->bind_param($types, ...$validIds);
                        $restoredStmt->execute();
                        $restoredResult = $restoredStmt->get_result();
                        if ($restoredResult) {
                            while ($row = $restoredResult->fetch_assoc()) {
                                $auditLogger->logChange($row['id'], 'deleted_at', date('Y-m-d H:i:s'), null);
                            }
                        }
                        $restoredStmt->close();
                    }
                }
            }
        } catch (Exception $e) {
            // Игнорируем ошибки audit log
        }

        return $affectedRows;
    }

    /**
     * Восстановление всех записей под фильтром корзины (Soft Delete → NULL).
     * Один UPDATE на стороне БД. Аудит — суммарной строкой в Logger (не per-row,
     * чтобы не плодить десятки тысяч записей account_history на массовой операции).
     *
     * @param FilterBuilder $filter Фильтр корзины (scoped к deleted_at IS NOT NULL)
     * @return int Кол-во восстановленных
     */
    public function restoreAccountsByFilter(FilterBuilder $filter): int {
        $affectedRows = $this->repository->restoreAccountsByFilter($filter);

        if ($affectedRows > 0) {
            Logger::info('Trash: bulk restore by filter', [
                'user'  => $_SESSION['username'] ?? 'unknown',
                'count' => $affectedRows,
            ]);
        }

        return $affectedRows;
    }

    /**
     * Окончательное удаление записей под фильтром корзины (Hard Delete) чанками.
     * За вызов удаляет не более $maxRows строк; остаток клиент дочищает повторно.
     *
     * @param FilterBuilder $filter  Фильтр корзины (scoped к deleted_at IS NOT NULL)
     * @param int           $maxRows Кэп строк за вызов (0 = без лимита)
     * @return int Кол-во удалённых за этот вызов
     */
    public function permanentlyDeleteByFilter(FilterBuilder $filter, int $maxRows = 50000): int {
        $deleted = $this->repository->permanentlyDeleteByFilter($filter, $maxRows);

        if ($deleted > 0) {
            Logger::warning('Trash: bulk permanent delete by filter', [
                'user'  => $_SESSION['username'] ?? 'unknown',
                'count' => $deleted,
            ]);
        }

        return $deleted;
    }

    /**
     * Retention-purge: удаление записей корзины старше N дней (чанками).
     *
     * @param int $days    Порог в днях
     * @param int $maxRows  Кэп строк за вызов (0 = без лимита)
     * @return int Кол-во удалённых за этот вызов
     */
    public function purgeTrashOlderThan(int $days, int $maxRows = 50000): int {
        $deleted = $this->repository->purgeOlderThan($days, $maxRows);

        if ($deleted > 0) {
            Logger::warning('Trash: retention purge', [
                'user'  => $_SESSION['username'] ?? 'system',
                'days'  => $days,
                'count' => $deleted,
            ]);
        }

        return $deleted;
    }

    /** Кол-во записей в корзине старше N дней. */
    public function countTrashOlderThan(int $days): int {
        return $this->repository->countOlderThan($days);
    }
}
