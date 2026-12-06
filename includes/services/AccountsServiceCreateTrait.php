<?php
/**
 * Создание аккаунтов: одиночное и массовый импорт.
 *
 * Делегирует {@see AccountsRepository::createAccount()} /
 * {@see AccountsRepository::createAccountsBulk()} и пишет события в
 * `account_history` через {@see AuditLogger}. Что именно пишет массовая
 * загрузка — в {@see ImportJournal}; сам сервис запросов к журналу не
 * собирает. Раньше собирал — одной вставкой на все аккаунты файла, и она не
 * работала вовсе: опечатка в строке типов ('issss' на четыре значения)
 * срывала её на любом файле, а на 5 000 новых аккаунтов она упёрлась бы ещё и
 * в потолок MySQL в 65 535 значений на команду. Журнал загрузки был пуст с
 * появления этого кода 15.04.2026 и до 06.12.2026 (стережёт
 * tests/integration_import_audit_mysql.php).
 *
 * Подключается в {@see AccountsService} через `use`.
 */
trait AccountsServiceCreateTrait {
    /**
     * Создание нового аккаунта
     * Делегирует работу в AccountsRepository с логированием в audit log
     *
     * @param array $data Массив данных аккаунта
     * @return array Массив с данными созданного аккаунта и его ID
     * @throws InvalidArgumentException При ошибках валидации
     * @throws Exception При ошибках БД
     */
    public function createAccount(array $data): array {
        // Валидация обязательных полей на уровне сервиса
        if (empty($data['login']) || trim((string)$data['login']) === '') {
            throw new InvalidArgumentException('Login is required');
        }

        if (empty($data['status']) || trim((string)$data['status']) === '') {
            throw new InvalidArgumentException('Status is required');
        }

        // Проверяем, что все поля существуют в метаданных
        $meta = $this->getColumnMetadata();
        foreach (array_keys($data) as $field) {
            if (!in_array($field, $meta['all'], true) && !in_array($field, ['csrf'], true)) {
                // Пропускаем служебные поля (csrf) и предупреждаем о неизвестных
                if ($field !== 'csrf') {
                    Logger::warning("Unknown field in createAccount data", ['field' => $field]);
                }
            }
        }

        // Делегируем создание в репозиторий
        $newId = $this->repository->createAccount($data);

        // Получаем созданный аккаунт
        $newAccount = $this->getAccountById($newId);

        if (!$newAccount) {
            throw new Exception('Failed to retrieve created account');
        }

        // Логируем создание через AuditLogger
        try {
            $auditLogger = AuditLogger::getInstance();
            if ($auditLogger->isEnabled()) {
                // Логируем создание каждого заполненного поля как изменение (old_value = null, new_value = значение)
                foreach ($data as $field => $value) {
                    // Пропускаем служебные поля
                    if (in_array($field, ['csrf'], true)) {
                        continue;
                    }

                    // Пропускаем пустые значения для сокращения логов
                    if ($value === '' || $value === null) {
                        continue;
                    }

                    // Проверяем, что поле существует
                    if (!in_array($field, $meta['all'], true)) {
                        continue;
                    }

                    try {
                        $auditLogger->logChange($newId, $field, null, $value);
                    } catch (Exception $e) {
                        // Игнорируем ошибки audit log для отдельных полей
                        Logger::warning("Failed to log field creation in audit log", [
                            'field' => $field,
                            'error' => $e->getMessage()
                        ]);
                    }
                }

                // Логируем общее событие создания аккаунта
                Logger::info('Account created', [
                    'id' => $newId,
                    'login' => $data['login'],
                    'created_by' => $_SESSION['username'] ?? 'unknown'
                ]);
            }
        } catch (Exception $e) {
            // Игнорируем ошибки audit log, но логируем их
            Logger::warning("Audit logging failed for account creation", [
                'account_id' => $newId,
                'error' => $e->getMessage()
            ]);
        }

        return [
            'id' => $newId,
            'account' => $newAccount
        ];
    }

    /**
     * Массовое создание аккаунтов
     * Делегирует работу в AccountsRepository с логированием в audit log
     *
     * @param array $accountsData Массив массивов данных аккаунтов
     * @param string $duplicateAction Действие при дубликате: 'skip', 'error', 'update'
     * @return array Статистика создания с деталями — как у репозитория, но без
     *               служебного ключа 'journal'. Если загрузка прошла, а журнал
     *               записать не удалось, в ответе появляется
     *               'journal_failed' => true (в обычном ответе ключа нет).
     * @throws InvalidArgumentException При ошибках валидации
     * @throws Exception При ошибках БД
     */
    public function createAccountsBulk(array $accountsData, string $duplicateAction = 'skip'): array {
        if (empty($accountsData)) {
            throw new InvalidArgumentException('Accounts data is required');
        }

        // Валидация структуры данных
        if (!is_array($accountsData)) {
            throw new InvalidArgumentException('Accounts data must be an array');
        }

        // Проверяем, что каждый элемент - массив
        foreach ($accountsData as $idx => $accountData) {
            if (!is_array($accountData)) {
                throw new InvalidArgumentException("Account data at index $idx must be an array");
            }
        }

        // Делегируем создание в репозиторий
        $result = $this->repository->createAccountsBulk($accountsData, $duplicateAction);

        // Логируем массовое создание в общий лог
        try {
            Logger::info('Bulk accounts created', [
                'created' => $result['created'],
                'skipped' => $result['skipped'],
                'errors_count' => count($result['errors']),
                'created_ids_count' => count($result['created_ids'] ?? []),
                'created_by' => $_SESSION['username'] ?? 'unknown'
            ]);
        } catch (Exception $e) {
            // Игнорируем ошибки логирования
        }

        // Сведения для журнала — служебные: наружу (в ответ API) не отдаём.
        $journal = isset($result['journal']) && is_array($result['journal']) ? $result['journal'] : [];
        unset($result['journal']);

        // Журнал пишется ПОСЛЕ того, как аккаунты записаны: номера новых
        // аккаунтов раньше неизвестны, а репозиторий коммитит по 500 строк.
        // Поэтому сбой журнала здесь не может «отменить» загрузку, и ронять
        // запрос нельзя: человек увидел бы ошибку при уже загруженных
        // аккаунтах. Ловим Throwable, а не Exception: на PHP 8 mysqli бросает
        // наследников Error (ArgumentCountError, TypeError), и до 06.12.2026
        // именно такой Error вылетал бы мимо catch (Exception).
        //
        // Но и молчать нельзя — журнал загрузки был пуст с самого появления
        // этого кода (15.04.2026), и никто этого не видел как раз потому, что
        // сбой нигде не показывался. Поэтому сбой идёт в
        // системный журнал ошибкой и в ответ отметкой journal_failed
        // (import_accounts.php показывает её предупреждением).
        try {
            $journalWritten = $this->writeImportJournal($accountsData, $journal);
        } catch (Throwable $e) {
            $journalWritten = false;
            Logger::error('Import journal: запись в журнал упала', [
                'error' => get_class($e) . ': ' . $e->getMessage(),
                'table' => $this->table,
            ]);
        }
        if (!$journalWritten) {
            $result['journal_failed'] = true;
        }

        return $result;
    }

    /**
     * Записать загрузку файла в журнал (account_history).
     *
     * Что пишется — решает {@see ImportJournal}: три строки на созданный
     * аккаунт, общая строка и по строке на каждое записанное поле — на
     * обновлённый. Как пишется — {@see AuditLogger::logNewValues()}, пачками.
     * Строки копятся не больше чем по {@see ImportJournal::FLUSH_ROWS}: файл на
     * 10 000 аккаунтов в режиме «Обновить» — это сотни тысяч строк журнала.
     *
     * Строки идут без номера действия: загрузку нельзя отменить кнопкой, и в
     * список действий она попадать не должна.
     *
     * @param array $accountsData Строки файла — те же, что ушли в репозиторий
     * @param array $journal      Ключ 'journal' из ответа репозитория:
     *                            ['created' => [...], 'updated' => [...]]
     * @return bool true — всё записано (или писать нечего, или журнал
     *              выключен); false — часть строк журнала не записалась
     */
    private function writeImportJournal(array $accountsData, array $journal): bool {
        $created = isset($journal['created']) && is_array($journal['created']) ? $journal['created'] : [];
        $updated = isset($journal['updated']) && is_array($journal['updated']) ? $journal['updated'] : [];
        if (empty($created) && empty($updated)) {
            return true;
        }

        $auditLogger = AuditLogger::getInstance();
        if (!$auditLogger->isEnabled()) {
            return true;
        }

        $ok = true;
        $pending = [];

        foreach ($created as $entry) {
            $data = isset($accountsData[$entry['row']]) && is_array($accountsData[$entry['row']]) ? $accountsData[$entry['row']] : [];
            foreach (ImportJournal::createdRows((int)$entry['id'], $data) as $row) {
                $pending[] = $row;
            }
            if (count($pending) >= ImportJournal::FLUSH_ROWS) {
                $ok = $this->flushImportJournal($auditLogger, $pending) && $ok;
                $pending = [];
            }
        }

        foreach ($updated as $entry) {
            $data = isset($accountsData[$entry['row']]) && is_array($accountsData[$entry['row']]) ? $accountsData[$entry['row']] : [];
            $fields = isset($entry['fields']) && is_array($entry['fields']) ? $entry['fields'] : [];
            foreach (ImportJournal::updatedRows((int)$entry['id'], (string)$entry['login'], $data, $fields) as $row) {
                $pending[] = $row;
            }
            if (count($pending) >= ImportJournal::FLUSH_ROWS) {
                $ok = $this->flushImportJournal($auditLogger, $pending) && $ok;
                $pending = [];
            }
        }

        if (!empty($pending)) {
            $ok = $this->flushImportJournal($auditLogger, $pending) && $ok;
        }

        return $ok;
    }

    /**
     * Отдать накопленные строки журнала на запись и проверить, что легли все.
     *
     * «Записано меньше, чем передано» считается сбоем наравне с явной ошибкой:
     * так ловится и неподготовившийся запрос, и упавшая часть вставки.
     *
     * @param AuditLogger $auditLogger
     * @param array       $rows Список [account_id, field_name, new_value]
     * @return bool true — все строки записаны
     */
    private function flushImportJournal(AuditLogger $auditLogger, array $rows): bool {
        $written = $auditLogger->logNewValues($rows, $this->table);
        if ($auditLogger->lastWriteFailed() || $written !== count($rows)) {
            Logger::error('Import journal: записаны не все строки журнала', [
                'expected' => count($rows),
                'written' => $written,
                'table' => $this->table,
            ]);
            return false;
        }
        return true;
    }
}
