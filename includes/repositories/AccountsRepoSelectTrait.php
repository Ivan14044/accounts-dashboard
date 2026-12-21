<?php
/**
 * Чтение аккаунтов из БД.
 *
 * Содержит SELECT-методы AccountsRepository — выборка списка/одной записи,
 * deferred join по id (чтобы не таскать тяжёлые TEXT-колонки при фильтрации),
 * усечённые SELECT для валидации.
 *
 * Подключается в {@see AccountsRepository} через `use`.
 */
require_once __DIR__ . '/../RefreshRowsClipper.php';

trait AccountsRepoSelectTrait {
    /** Страница таблицы с короткими фрагментами тяжёлых текстовых колонок. */
    public function getDashboardRows(FilterBuilder $filter, string $orderBy, int $limit, int $offset): array {
        return $this->selectAccountsPage($filter, $orderBy, $limit, $offset, false, null, true);
    }

    /**
     * Получение списка аккаунтов с фильтрами и пагинацией
     *
     * @param FilterBuilder $filter Фильтр
     * @param string $orderBy SQL выражение для ORDER BY
     * @param int $limit Лимит записей
     * @param int $offset Смещение
     * @param bool $includeDeleted Включать ли удалённые записи
     * @return array
     */
    public function getAccounts(FilterBuilder $filter, string $orderBy, int $limit, int $offset, bool $includeDeleted = false, ?array $columns = null): array {
        return $this->selectAccountsPage($filter, $orderBy, $limit, $offset, $includeDeleted, $columns, false);
    }

    private function selectAccountsPage(FilterBuilder $filter, string $orderBy, int $limit, int $offset, bool $includeDeleted, ?array $columns, bool $preview): array {
        // $columns !== null — выбрать только эти колонки (+ id для INNER JOIN USING(id)).
        // Лёгкий экспорт: не тащим все колонки (вкл. тяжёлые cookies/full_cookies) на 1000 строк,
        // когда в файл идёт лишь часть. null = все колонки (прежнее поведение, дашборд/CSV).
        if ($columns !== null) {
            $meta = array_values(array_unique(array_merge(['id'], $columns)));
        } else {
            $meta = $this->metadata->getAllColumns();
        }

        $validCols = [];
        $originalColumns = [];
        foreach ($meta as $col) {
            if (!$this->metadata->columnExists($col)) {
                Logger::warning("Column '$col' does not exist in table '{$this->table}', skipping");
                continue;
            }
            $name = '`' . str_replace('`', '``', $col) . '`';
            if ($preview && RefreshRowsClipper::canProjectText($col, $this->metadata->getColumn($col)['type'] ?? '')) {
                // Лишний символ отличает значение ровно в MAX_CHARS от
                // усечённого. LEFT считает символы и сохраняет NULL.
                $validCols[] = "LEFT($name, " . (RefreshRowsClipper::MAX_CHARS + 1) . ") AS $name";
                // В ORDER BY псевдоним SELECT имеет приоритет над исходной
                // колонкой. Сортируем по полному значению в обоих SELECT.
                $originalColumns[$name] = "`{$this->table}`.$name";
            } else {
                $validCols[] = $name;
            }
        }

        if (empty($validCols)) {
            $validCols = ['`id`', '`login`', '`status`'];
            Logger::error("No valid columns found, using default columns");
        }

        $selectCols = implode(', ', $validCols);
        $where = $filter->getWhereClause($includeDeleted);
        $params = $filter->getParams();

        // Deferred join: внутренний подзапрос выбирает только id — MySQL не читает тяжёлые
        // TEXT/BLOB колонки (cookies, full_cookies, token и т.д.) при фильтрации и сортировке.
        // Полные данные подтягиваются JOIN-ом только для финальных LIMIT строк.
        $innerSql = "SELECT id FROM {$this->table} $where ORDER BY $orderBy LIMIT ? OFFSET ?";
        $params[] = (int)$limit;
        $params[] = (int)$offset;

        $outerOrder = $originalColumns ? strtr($orderBy, $originalColumns) : $orderBy;
        $sql = "SELECT $selectCols FROM {$this->table} "
             . "INNER JOIN ($innerSql) AS _page USING(id) "
             . "ORDER BY $outerOrder";

        $cacheKey = null;
        if (Config::FEATURE_STATS_CACHING && $limit <= 100) {
            $cacheKey = 'accounts_' . md5($sql . serialize($params));
        }

        return $this->db->prepare($sql, $params, $cacheKey);
    }

    /**
     * Подсчет количества записей с фильтрами
     *
     * @param FilterBuilder $filter Фильтр
     * @param bool $includeDeleted Включать ли удалённые записи
     * @return int
     */
    public function getAccountsCount(FilterBuilder $filter, bool $includeDeleted = false): int {
        $where = $filter->getWhereClause($includeDeleted);
        $params = $filter->getParams();
        // Только ведущее WHERE: в подзапросе избранного есть своё
        $whereClause = FilterBuilder::whereBody($where);

        return (int)$this->db->getCount($this->table, $whereClause, $params);
    }

    /**
     * Получение одной записи аккаунта по ID
     *
     * @param int $id ID аккаунта
     * @return array|null
     */
    public function getAccountById(int $id): ?array {
        if ($id <= 0) {
            return null;
        }
        $sql = "SELECT * FROM {$this->table} WHERE id = ? LIMIT 1";
        $conn = $this->db->getConnection();
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new Exception('Failed to prepare select statement');
        }
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new Exception('Failed to fetch account by id');
        }
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        return $row ?: null;
    }

    /**
     * Получение записей для проверки валидности (id, login, status, id_soc_account, social_url, cookies)
     * Используется для prepare перед вызовом check.fb.tools.
     *
     * @param array $ids Массив ID записей
     * @return array
     */
    public function getAccountsByIdsForValidation(array $ids): array {
        if (empty($ids)) {
            return [];
        }
        $ids = array_map('intval', array_unique(array_filter($ids)));
        if (empty($ids)) {
            return [];
        }
        $selectCols = $this->buildValidationSelectColumns();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $deletedCond = $this->metadata->columnExists('deleted_at') ? ' AND (deleted_at IS NULL OR deleted_at = 0)' : '';
        $sql = "SELECT $selectCols FROM {$this->table} WHERE id IN ($placeholders)" . $deletedCond;
        $types = str_repeat('i', count($ids));
        $stmt = $this->db->getConnection()->prepare($sql);
        if (!$stmt) {
            throw new Exception('Failed to prepare getAccountsByIdsForValidation');
        }
        $stmt->bind_param($types, ...$ids);
        $stmt->execute();
        $result = $stmt->get_result();
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    /**
     * SELECT-выражения для validation-запросов.
     * cookies — LONGTEXT, на FB-аккаунтах это 5–10KB JSON. Нам нужен только c_user,
     * который всегда в первых ~4KB. Обрезаем в БД, чтобы не таскать мегабайты данных.
     */
    private function buildValidationSelectColumns(): string {
        $cols = ['`id`', '`login`'];
        // Статус в момент проверки — для сверки перед «В корзину» (DeletePlanner)
        if ($this->metadata->columnExists('status')) {
            $cols[] = '`status`';
        }
        if ($this->metadata->columnExists('id_soc_account')) {
            $cols[] = '`id_soc_account`';
        }
        if ($this->metadata->columnExists('social_url')) {
            $cols[] = '`social_url`';
        }
        if ($this->metadata->columnExists('cookies')) {
            $cols[] = 'SUBSTRING(`cookies`, 1, ' . (int)Config::VALIDATE_COOKIES_TRUNCATE . ') AS `cookies`';
        }
        return implode(', ', $cols);
    }

    /**
     * Получение записей по фильтру для проверки валидности (только id, login, status, id_soc_account, social_url, cookies)
     *
     * @param FilterBuilder $filter
     * @param string $orderBy
     * @param int $limit
     * @param int $offset
     * @return array
     */
    public function getAccountsByFilterForValidation(FilterBuilder $filter, string $orderBy, int $limit, int $offset): array {
        $selectCols = $this->buildValidationSelectColumns();
        $where = $filter->getWhereClause(false);
        $params = $filter->getParams();
        $innerSql = "SELECT id FROM {$this->table} $where ORDER BY $orderBy LIMIT ? OFFSET ?";
        $params[] = (int) $limit;
        $params[] = (int) $offset;
        $sql = "SELECT $selectCols FROM {$this->table} INNER JOIN ($innerSql) AS _page USING(id) ORDER BY $orderBy";
        return $this->db->prepare($sql, $params);
    }

    /**
     * Текущие статусы живых (не в корзине) строк из списка id — для расчёта
     * массовой смены статуса ({@see BulkStatusPlanner}).
     *
     * Частями по Config::ID_LIST_CHUNK, как всё, что ходит по длинному списку id
     * (см. AccountsRepoIdChunksTrait).
     *
     * @param int[] $ids
     * @return array<int,array{id:int,status:?string}> Порядок — как вернула база
     * @throws Exception Если запрос не удался. Пустой список вместо ошибки здесь
     *         превратился бы в «изменится 0» — то есть в молча пропущенную операцию.
     */
    public function fetchLiveStatusesByIds(array $ids): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            return [];
        }
        $softDeleteClause = $this->metadata->columnExists('deleted_at') ? ' AND deleted_at IS NULL' : '';
        return $this->selectRowsInChunks(
            "SELECT id, status FROM {$this->table} WHERE id IN ({IDS})$softDeleteClause",
            $ids,
            'Не удалось прочитать текущие статусы'
        );
    }

    /**
     * Id и текущие статусы всех строк под фильтром — для расчёта смены статуса
     * «всем по фильтру». Корзину исключает сам фильтр ({@see FilterBuilder::getWhereClause()}).
     *
     * Раньше для журнала ту же выборку делал AccountsService::collectIdsByFilter(),
     * и при сбое prepare он молча возвращал [] — смена статуса проходила, а в
     * журнал не попадало ничего. Здесь сбой — исключение.
     *
     * @param FilterBuilder $filter
     * @return array<int,array{id:int,status:?string}>
     * @throws Exception Если запрос не удался.
     */
    public function fetchStatusesByFilter(FilterBuilder $filter): array {
        $sql = "SELECT id, status FROM {$this->table} " . $filter->getWhereClause();
        $conn = $this->db->getConnection();
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            Logger::error('fetchStatusesByFilter: prepare failed', ['error' => $conn->error]);
            throw new Exception('Не удалось прочитать строки под фильтром');
        }
        $params = $filter->getParams();
        if (!empty($params)) {
            $stmt->bind_param($filter->getParamTypes(), ...$params);
        }
        if (!$stmt->execute()) {
            Logger::error('fetchStatusesByFilter: execute failed', ['error' => $stmt->error]);
            $stmt->close();
            throw new Exception('Не удалось прочитать строки под фильтром');
        }
        $result = $stmt->get_result();
        if (!$result) {
            $stmt->close();
            throw new Exception('Не удалось прочитать строки под фильтром');
        }
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = ['id' => (int)$row['id'], 'status' => $row['status']];
        }
        $stmt->close();
        return $rows;
    }

    /**
     * Строки для «Найти по списку»: точные совпадения по login, email,
     * id_soc_account и номеру строки (id), ВКЛЮЧАЯ корзину — чтобы сказать
     * человеку «нашлось, но в корзине», а не «не найдено».
     *
     * Каждая колонка — отдельный запрос по своему индексу, частями по
     * Config::ID_LIST_CHUNK (длинный IN на проде уводил запрос в полный
     * проход — см. AccountsRepoIdChunksTrait). OR по трём колонкам в одном
     * запросе индексом не покрывается.
     *
     * Плюс отдельно — все значения, которые НАЧИНАЮТСЯ с пробела, табуляции
     * или перевода строки: точный IN их не находит («␣100…» ≠ «100…»), а на
     * проде таких логинов минимум 26 (05.12.2026). Сравнивает их уже
     * PastedListMatcher, срезав края. Замер 05.12.2026, 185 000 строк:
     *   - `col <> ''` обязателен: в коллации с PAD SPACE пустая строка равна
     *     «␣», и без него диапазон LIKE '␣%' захватывает все пустые значения —
     *     оптимизатор уходит в полный проход (160 мс и вся таблица против
     *     0,2 мс и нескольких записей индекса);
     *   - неразрывный пробел в *_unicode_ci равен обычному — LIKE '␣%' ловит
     *     и его;
     *   - метку BOM коллация при сравнении пропускает — «\u{FEFF}abc» = «abc»,
     *     такие значения находит уже точный IN;
     *   - хвостовые пробелы отдельно не ищутся: PAD SPACE сравнивает
     *     «abc␣» = «abc», и IN их уже находит.
     *
     * @param string[] $tokens   Значения для login/email/id_soc_account
     * @param int[]    $panelIds Номера строк панели
     * @return array<int,array{id:int,login:?string,email:?string,id_soc_account:?string,in_trash:int}>
     *         по одной строке на аккаунт
     * @throws Exception Если запрос не удался (пустой ответ выглядел бы как «ничего не нашли»)
     */
    public function fetchRowsForListMatch(array $tokens, array $panelIds): array {
        $cols = ['id', 'login'];
        foreach (['email', 'id_soc_account'] as $optional) {
            if ($this->metadata->columnExists($optional)) {
                $cols[] = $optional;
            }
        }
        $trashExpr = $this->metadata->columnExists('deleted_at') ? '(deleted_at IS NOT NULL)' : '0';
        $select = 'SELECT ' . implode(', ', $cols) . ", $trashExpr AS in_trash FROM {$this->table}";
        $error = 'Не удалось выполнить поиск по списку';

        $byId = [];
        $tokens = array_values(array_unique(array_map('strval', $tokens)));
        if ($tokens) {
            foreach (array_slice($cols, 1) as $col) {
                foreach ($this->selectRowsInChunks("$select WHERE $col IN ({IDS})", $tokens, $error, 's') as $row) {
                    $byId[$row['id']] = $row;
                }
            }
        }
        if ($tokens) {
            $padded = [' %', "\t%", "\n%", "\r%"];
            foreach (array_slice($cols, 1) as $col) {
                $like = implode(' OR ', array_fill(0, count($padded), "$col LIKE ?"));
                foreach ($this->db->prepare("$select WHERE $col <> '' AND ($like)", $padded) as $row) {
                    $byId[$row['id']] = $row;
                }
            }
        }
        $panelIds = array_values(array_unique(array_filter(array_map('intval', $panelIds))));
        if ($panelIds) {
            foreach ($this->selectRowsInChunks("$select WHERE id IN ({IDS})", $panelIds, $error) as $row) {
                $byId[$row['id']] = $row;
            }
        }

        $rows = [];
        foreach ($byId as $row) {
            $row['in_trash'] = (int)$row['in_trash'];
            $rows[] = $row;
        }
        return $rows;
    }
}
