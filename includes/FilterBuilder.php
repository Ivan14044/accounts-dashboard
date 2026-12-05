<?php
/**
 * Класс для построения SQL фильтров
 * Устраняет дублирование кода фильтрации в разных частях приложения
 * 
 * Позволяет динамически строить WHERE-условия для SQL-запросов
 * с использованием prepared statements для безопасности
 * 
 * @package includes
 */
class FilterBuilder {
    /** @var string Имя таблицы аккаунтов — нужно подзапросу избранного */
    private $table = 'accounts';
    private $conditions = [];
    private $params = [];
    private $columnsList = [];
    private $numericColumns = [];
    /** @var string[] Колонки, хранящиеся как строка, но используемые как число (limit_rk, scenario_pharma и т.д.) — прямое сравнение без TRIM/CAST для индекса (slow log 19–20). */
    private $numericLikeColumns = [];

    /** @var string|null Исходный поисковый запрос (для двухфазного fallback exact→LIKE) */
    private $pendingSearchQuery = null;
    /** @var int|null Индекс search-условия в $this->conditions */
    private $searchConditionIndex = null;
    /** @var int Кол-во параметров, добавленных search-фильтром */
    private $searchParamsCount = 0;
    /** @var int Позиция первого search-параметра в $this->params */
    private $searchParamsOffset = 0;

    /**
     * @var bool Режим «только точное совпадение»: откат на LIKE запрещён.
     * Живёт здесь, а не в вызывающем коде, потому что условие отката написано
     * в двух местах (DashboardController и refresh.php) — правило должно быть
     * одно на оба.
     */
    private $exactSearchOnly = false;
    /** @var bool Откат на LIKE уже применён — по этому флагу рисуется плашка «показаны не точные совпадения» */
    private $likeFallbackApplied = false;
    
    /**
     * @param array $columns Колонки таблицы (имя => подпись)
     * @param array $numericColumns Числовые колонки
     * @param array $numericLikeColumns Колонки, которые надо сравнивать как числа
     * @param string $table Имя таблицы аккаунтов. Нужно подзапросу избранного:
     *   с жёстким `accounts` фильтр падал на любой другой таблице.
     */
    public function __construct(array $columns, array $numericColumns = [], array $numericLikeColumns = [], string $table = 'accounts') {
        $this->columnsList = $columns;
        $this->numericColumns = $numericColumns;
        $this->numericLikeColumns = $numericLikeColumns;
        $this->table = $table;
    }
    
    /**
     * Добавляет поисковый фильтр по нескольким полям.
     *
     * Двухфазная стратегия для числовых запросов и URL с ID:
     *   Фаза 1 — точный поиск по индексированным полям (id, login, id_soc_account) → мгновенно.
     *   Фаза 2 (fallback) — если фаза 1 не дала результатов, вызывается fallbackToLikeSearch(),
     *     который заменяет условие на LIKE '%...%' по всем полям (медленнее, но найдёт в social_url).
     * Для текстовых запросов — сразу LIKE '%...%' (полный скан, без fallback).
     *
     * Внутренний `id` (первичный ключ) участвует только в фазе 1 и только для
     * правдоподобного значения — см. looksLikeInternalId(). Он намеренно НЕ
     * попадает в LIKE-фазу: подстрока в числовом первичном ключе смысла не имеет.
     *
     * @param string|null $query Поисковый запрос
     * @return self Возвращает $this для цепочки вызовов
     */
    public function addSearchFilter(?string $query): self {
        if ($query === '' || $query === null) return $this;
        
        $query = trim((string)$query);
        if ($query === '') return $this;
        
        // Имя и фамилия здесь не для красоты: плейсхолдер строки поиска обещает
        // «логин, email, имя, фамилия, id», а искались только первые два поля и URL.
        // `bundle` — номер связки «кинг + рекламные кабинеты»: он стоит У ВСЕХ
        // её участников (у главного аккаунта и у каждого донора), поэтому поиск
        // по нему показывает всю десятку разом. Колонку заводит софт сборки;
        // если её в базе ещё нет, условие просто не строится — см. columnsList.
        $searchFields = ['login', 'email', 'social_url', 'first_name', 'last_name', 'bundle'];
        $availableFields = array_intersect($searchFields, array_keys($this->columnsList));
        if (empty($availableFields)) return $this;

        $hasLogin = in_array('login', $availableFields, true);
        $hasIdSoc = isset($this->columnsList['id_soc_account']);
        $hasId    = isset($this->columnsList['id']);
        $hasBundle = isset($this->columnsList['bundle']);

        // Колонки id_fan_page_1/2/3 — для поиска по числовым ID (page ID и т.п.)
        $fanPageFields = ['id_fan_page_1', 'id_fan_page_2', 'id_fan_page_3'];
        $availableFanPage = array_filter($fanPageFields, function($f) { return isset($this->columnsList[$f]); });

        // Извлекаем числовой ID из Facebook-URL
        $extractedId = null;
        if (preg_match('/(?:facebook\.com|fb\.com).*[?&]id=(\d+)/', $query, $m)) {
            $extractedId = $m[1];
        } elseif (preg_match('#(?:facebook\.com|fb\.com)/(\d+)(?:[/?]|$)#', $query, $m)) {
            $extractedId = $m[1];
        }

        $orConds = [];
        $this->searchParamsOffset = count($this->params);

        if ($extractedId) {
            // Фаза 1: точный поиск по индексированным полям + id_fan_page (LIKE убран — убивает индексы через OR)
            if ($hasLogin) { $orConds[] = '`login` = ?';          $this->params[] = $extractedId; }
            if ($hasIdSoc) { $orConds[] = '`id_soc_account` = ?'; $this->params[] = $extractedId; }
            foreach ($availableFanPage as $f) { $orConds[] = '`' . $f . '` = ?'; $this->params[] = $extractedId; }
            $this->pendingSearchQuery = $extractedId;
        } elseif (ctype_digit($query)) {
            // Фаза 1: точный поиск по id, login, id_soc_account, id_fan_page_1/2/3.
            // `id` — первичный ключ, поэтому условие бесплатное; в отличие от FB ID
            // оно осмысленно только для чисел, которые вообще могут быть нашим id.
            if ($hasId && $this->looksLikeInternalId($query)) {
                $orConds[] = '`id` = ?';
                $this->params[] = $query;
            }
            if ($hasLogin) { $orConds[] = '`login` = ?';          $this->params[] = $query; }
            if ($hasIdSoc) { $orConds[] = '`id_soc_account` = ?'; $this->params[] = $query; }
            // Номер связки — это номер главного аккаунта, то есть тоже число.
            // Условие точное и по индексу (`idx_bundle`), поэтому стоит рядом с
            // остальными точными: набрал номер — увидел всю связку целиком.
            if ($hasBundle) { $orConds[] = '`bundle` = ?';        $this->params[] = $query; }
            foreach ($availableFanPage as $f) { $orConds[] = '`' . $f . '` = ?'; $this->params[] = $query; }
            $this->pendingSearchQuery = $query;
        } else {
            // Текстовый запрос: LIKE сразу (fallback не нужен)
            // Экранируем SQL-wildcard символы % и _ в пользовательском вводе
            $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $query);
            $like = '%' . $escaped . '%';
            foreach ($availableFields as $field) {
                $orConds[] = '`' . $field . '` LIKE ?';
                $this->params[] = $like;
            }
        }

        if (!empty($orConds)) {
            $this->searchConditionIndex = count($this->conditions);
            $this->searchParamsCount = count($this->params) - $this->searchParamsOffset;
            $this->conditions[] = '(' . implode(' OR ', $orConds) . ')';
        }
        
        return $this;
    }

    /**
     * Похоже ли значение на внутренний `accounts.id` (INT UNSIGNED, первичный ключ)?
     *
     * Гейт нужен из-за приведения строки к числу при сравнении с INT-колонкой:
     * `id = '007'` MySQL выполняет как `id = 7` и находит ЧУЖУЮ строку —
     * ложное совпадение (проверено на mysql:8.0). Числа больше потолка
     * INT UNSIGNED (16-значный FB ID и т.п.) не находят ничего: обрезки до
     * максимума типа нет (там же проверено), но и условие по `id` для них
     * бессмысленно — не строим его вовсе.
     *
     * @param string $query Запрос, уже проверенный на ctype_digit()
     * @return bool
     */
    private function looksLikeInternalId(string $query): bool {
        if ($query === '' || !ctype_digit($query)) return false;
        // Ведущий ноль: '0' — само по себе допустимо, '007' — уже не наш id
        if (strlen($query) > 1 && $query[0] === '0') return false;
        // 4294967295 = максимум INT UNSIGNED. Сравниваем как строки: на 32-битном
        // PHP (int) переполнился бы, а float потерял бы точность на границе.
        // Такое условие не нашло бы ничего — просто не занимаем им место в OR.
        if (strlen($query) > 10) return false;
        if (strlen($query) === 10 && strcmp($query, '4294967295') > 0) return false;
        return true;
    }

    /**
     * Можно ли откатить поиск на LIKE (фаза 2)?
     * Возвращает true, если текущий поиск — точный (числовой/URL), fallback ещё
     * не применялся и пользователь не потребовал только точные совпадения.
     */
    public function canFallbackToLikeSearch(): bool {
        if ($this->exactSearchOnly) return false;
        return $this->pendingSearchQuery !== null && $this->searchConditionIndex !== null;
    }

    /**
     * Запретить/разрешить откат на поиск по подстроке.
     *
     * Нужен кнопке «Искать только точное совпадение»: короткое число вроде
     * `4054` живёт внутри сотен чужих длинных значений (ID соцсети, ссылка на
     * профиль, ID фан-страницы, куки), и расширенный поиск по нему выдаёт
     * мусор вместо ответа «такого аккаунта нет».
     *
     * @param bool $exactOnly
     * @return self
     */
    public function setExactSearchOnly(bool $exactOnly): self {
        $this->exactSearchOnly = $exactOnly;
        return $this;
    }

    /**
     * Включён ли режим «только точное совпадение».
     * @return bool
     */
    public function isExactSearchOnly(): bool {
        return $this->exactSearchOnly;
    }

    /**
     * Ограничивает ли режим «только точное совпадение» ХОТЬ ЧТО-ТО прямо сейчас.
     *
     * Отличается от isExactSearchOnly() тем, что учитывает вид запроса:
     * у текстового поиска фазы 1 нет вовсе (он сразу идёт по подстроке), и
     * запрещать там нечего. Без этой проверки `?q=Иван&exact=1` рисовал бы
     * плашку «показаны только точные совпадения» поверх обычного LIKE-поиска —
     * то есть врал бы пользователю.
     *
     * @return bool
     */
    public function isExactSearchEffective(): bool {
        return $this->exactSearchOnly && $this->pendingSearchQuery !== null;
    }

    /**
     * Был ли уже применён откат на поиск по подстроке (фаза 2).
     * Отвечает на вопрос «показанные строки — точные совпадения или похожие?».
     * @return bool
     */
    public function isLikeFallbackApplied(): bool {
        return $this->likeFallbackApplied;
    }

    /**
     * Фаза 2: заменяет точный поиск на LIKE '%...%' по login, email, social_url,
     * id_fan_page_1/2/3, cookies, first_cookie, token. Поиск в cookies/first_cookie/token
     * нужен для FB ID, которые типично хранятся внутри JSON cookies (c_user) или access_token,
     * а не в индексированных полях. Это симметрия с массовым переносом, который смотрит cookies.
     * Вызывать только если canFallbackToLikeSearch() === true и фаза 1 дала 0 результатов.
     */
    public function fallbackToLikeSearch(): self {
        if (!$this->canFallbackToLikeSearch()) return $this;

        $searchFields = [
            'login', 'email', 'social_url',
            'id_fan_page_1', 'id_fan_page_2', 'id_fan_page_3',
            'cookies', 'first_cookie', 'token',
            // Хвостовая форма номера связки — «216699-2» (тот же главный
            // аккаунт собрал вторую десятку). Точной фазе она не по зубам:
            // там сравниваются числа.
            'bundle',
        ];
        $availableFields = array_intersect($searchFields, array_keys($this->columnsList));

        // Удаляем старые search-параметры из массива params
        array_splice($this->params, $this->searchParamsOffset, $this->searchParamsCount);

        if (empty($availableFields)) {
            // Нет доступных полей для LIKE-поиска — убираем exact-match условие,
            // чтобы не получить невалидный SQL-фрагмент "()"
            array_splice($this->conditions, $this->searchConditionIndex, 1);
            $this->searchConditionIndex = null;
            $this->searchParamsCount = 0;
            $this->pendingSearchQuery = null;
            return $this;
        }

        $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $this->pendingSearchQuery);
        $like = '%' . $escaped . '%';

        // Вставляем новые LIKE-параметры на то же место
        $likeParams = [];
        $orConds = [];
        foreach ($availableFields as $field) {
            $orConds[] = '`' . $field . '` LIKE ?';
            $likeParams[] = $like;
        }
        array_splice($this->params, $this->searchParamsOffset, 0, $likeParams);

        // Заменяем условие на LIKE-вариант
        $this->conditions[$this->searchConditionIndex] = '(' . implode(' OR ', $orConds) . ')';
        $this->searchParamsCount = count($likeParams);

        // Сбрасываем флаг — повторный fallback невозможен
        $this->pendingSearchQuery = null;
        // Взводим только здесь: в ветке «нет полей для LIKE» поиск снимается
        // целиком, и говорить «показаны похожие» было бы враньём.
        $this->likeFallbackApplied = true;

        return $this;
    }
    
    /**
     * Добавляет фильтр по статусам (множественный выбор или пустые статусы)
     * 
     * @param array|string|null $statusArray Массив статусов или строка с разделителями
     * @param bool $includeEmpty Включать ли записи с пустым статусом
     * @return self Возвращает $this для цепочки вызовов
     */
    public function addStatusFilter($statusArray, bool $includeEmpty = false): self {
        if (!isset($this->columnsList['status'])) {
            return $this;
        }
        $statusConditions = [];

        // Фильтр по выбранным статусам
        if (!empty($statusArray)) {
            if (is_string($statusArray)) {
                $statusArray = explode(',', $statusArray);
            }
            $statusArray = array_filter(array_map('trim', $statusArray));
            
            if (!empty($statusArray)) {
                $placeholders = implode(',', array_fill(0, count($statusArray), '?'));
                $statusConditions[] = "status IN ($placeholders)";
                foreach ($statusArray as $st) {
                    $this->params[] = $st;
                }
            }
        }
        
        // Фильтр пустых статусов
        if ($includeEmpty) {
            $statusConditions[] = "(status IS NULL OR status = '')";
        }
        
        // Объединяем через OR если есть хотя бы одно условие
        if (!empty($statusConditions)) {
            $this->conditions[] = '(' . implode(' OR ', $statusConditions) . ')';
        }
        
        return $this;
    }
    
    /**
     * Добавляет фильтр по массиву ID
     */
    public function addIdsFilter($idsArray) {
        if (empty($idsArray) || !is_array($idsArray)) {
            return $this;
        }

        // Сначала фильтруем только числовые строки, потом приводим к целым числам
        $numericIds = array_filter($idsArray, 'is_numeric');
        $idsArray = array_map('intval', $numericIds);

        if (!empty($idsArray)) {
            $placeholders = implode(',', array_fill(0, count($idsArray), '?'));
            $this->conditions[] = "id IN ($placeholders)";
            foreach ($idsArray as $id) {
                $this->params[] = $id;
            }
        }

        return $this;
    }
    
    /**
     * Добавляет фильтр по избранным аккаунтам пользователя
     * 
     * @param string|null $userId ID пользователя
     * @param bool $shouldFilter Применять ли фильтр
     * @return $this
     */
    public function addFavoritesFilter($userId = null, $shouldFilter = false) {
        if (!$shouldFilter || !$userId) {
            return $this;
        }
        
        // Подзапрос строится общей функцией — она же знает про имя таблицы.
        $this->conditions[] = self::favoritesExistsClause($this->table);
        $this->params[] = $userId;

        return $this;
    }

    /**
     * Подзапрос «эта запись в избранном у пользователя».
     *
     * Имя таблицы обязано быть параметром, а не константой. Вход в панель — это
     * строка подключения, и одна установка обслуживает сколько угодно таблиц
     * (выбор через ?table=). С жёстким `accounts.id` фильтр «только избранные»
     * на любой другой таблице падал: проверено на стенде — ?table=accounts2
     * отдавал 200, а ?table=accounts2&favorites_only=1 — 500 с
     * «Unknown column 'accounts.id' in 'where clause'».
     *
     * Имя подставляется в SQL строкой: имена таблиц не биндятся как параметры.
     * Поэтому оно проверяется белым списком символов — всё, что не похоже на
     * идентификатор, отвергается, а не уезжает в запрос.
     *
     * @param string $table Имя таблицы аккаунтов
     * @return string SQL-условие для WHERE (с одним плейсхолдером под user_id)
     * @throws InvalidArgumentException При недопустимом имени таблицы
     */
    public static function favoritesExistsClause(string $table = 'accounts'): string {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new InvalidArgumentException('Недопустимое имя таблицы: ' . $table);
        }

        return "EXISTS (
            SELECT 1
            FROM account_favorites
            WHERE account_favorites.account_id = `{$table}`.id
            AND account_favorites.user_id = ?
        )";
    }
    
    /**
     * Добавляет фильтр по одному полю (равенство)
     */
    public function addEqualFilter($field, $value) {
        if ($value === '' || $value === null || !isset($this->columnsList[$field])) {
            return $this;
        }
        
        $this->conditions[] = "`$field` = ?";
        $this->params[] = $value;
        return $this;
    }
    
    /**
     * Фильтр по статусам Business Manager (status_bm_1…status_bm_4).
     *
     * Варианты ($mode):
     *   'has_valid'  — хотя бы один из слотов = 'valid'
     *   'has_ban'    — хотя бы один из слотов = 'ban'
     *   'only_valid' — ни один из присутствующих слотов не является 'ban'
     *                  (NULL-слоты не считаются баном)
     *
     * Слоты status_bm_1…status_bm_4. Если ни одна из этих колонок не существует
     * в таблице — условие не добавляется.
     */
    public function addBmStatusFilter(?string $mode): self {
        if ($mode === null || $mode === '' || $mode === 'any') {
            return $this;
        }

        // Определяем, какие слоты реально есть в таблице (обычно 1–4)
        $slots = [];
        for ($i = 1; $i <= 4; $i++) {
            $col = 'status_bm_' . $i;
            if (isset($this->columnsList[$col])) {
                $slots[] = $col;
            }
        }

        if (empty($slots)) {
            return $this;
        }

        if ($mode === 'has_valid') {
            // Хотя бы один слот = 'valid'
            $orParts = array_map(function($col) { return "`$col` = 'valid'"; }, $slots);
            $this->conditions[] = '(' . implode(' OR ', $orParts) . ')';
        } elseif ($mode === 'has_ban') {
            // Хотя бы один слот = 'ban'
            $orParts = array_map(function($col) { return "`$col` = 'ban'"; }, $slots);
            $this->conditions[] = '(' . implode(' OR ', $orParts) . ')';
        } elseif ($mode === 'only_valid') {
            // Ни один непустой слот не является 'ban' (NULL — слот не занят, не считается)
            $andParts = array_map(function($col) { return "(`$col` IS NULL OR `$col` <> 'ban')"; }, $slots);
            // Дополнительно: хотя бы один слот не NULL (у аккаунта вообще есть хотя бы один БМ)
            $hasBmParts = array_map(function($col) { return "`$col` IS NOT NULL"; }, $slots);
            $this->conditions[] = '(' . implode(' AND ', $andParts) . ' AND (' . implode(' OR ', $hasBmParts) . '))';
        }

        return $this;
    }

    /**
     * Добавляет фильтр "поле не пустое"
     */
    public function addNotEmptyFilter($field, $shouldFilter = false) {
        if (!$shouldFilter || !isset($this->columnsList[$field])) {
            return $this;
        }
        
        $this->conditions[] = "(`$field` IS NOT NULL AND `$field` <> '')";
        return $this;
    }

    /**
     * Фильтр «есть email»: проверяет основную колонку email И запасную (extra_info_2).
     * Если в email пусто, но в extra_info_2 содержится символ @ — аккаунт считается «с email».
     */
    public function addEmailPresentFilter(bool $shouldFilter = false): self {
        if (!$shouldFilter) return $this;

        $hasEmail = isset($this->columnsList['email']);
        $hasExtra = isset($this->columnsList['extra_info_2']);

        if (!$hasEmail && !$hasExtra) return $this;

        $parts = [];
        if ($hasEmail) {
            $parts[] = "(`email` IS NOT NULL AND `email` <> '')";
        }
        if ($hasExtra) {
            $parts[] = "`extra_info_2` LIKE '%@%'";
        }

        $this->conditions[] = '(' . implode(' OR ', $parts) . ')';
        return $this;
    }

    /**
     * Фильтр «пустые аккаунты» (мусор в корзине): и login, и email пусты.
     * Если колонок нет — условие не добавляется.
     *
     * @param bool $shouldFilter
     * @return self
     */
    public function addEmptyAccountFilter(bool $shouldFilter = false): self {
        if (!$shouldFilter) return $this;

        $parts = [];
        if (isset($this->columnsList['login'])) {
            $parts[] = "(`login` IS NULL OR `login` = '')";
        }
        if (isset($this->columnsList['email'])) {
            $parts[] = "(`email` IS NULL OR `email` = '')";
        }

        if (!empty($parts)) {
            $this->conditions[] = '(' . implode(' AND ', $parts) . ')';
        }
        return $this;
    }

    /**
     * Добавляет фильтр "поле пустое"
     */
    public function addEmptyFilter($field) {
        if (!isset($this->columnsList[$field])) {
            return $this;
        }
        
        $this->conditions[] = "(`$field` IS NULL OR `$field` = '')";
        return $this;
    }
    
    /**
     * Трёхпозиционный фильтр «в колонке что-то есть / пусто / без разницы».
     *
     * Отличие от пары addNotEmptyFilter()/addEmptyFilter(): те односторонние —
     * первый умеет спросить только «есть», второй вызывается только когда фильтр
     * уже решено применить. Здесь оба направления и явное «фильтр выключен»
     * в одном месте, потому что в UI это один контрол с тремя пунктами.
     *
     * Колонка может отсутствовать (phone_removed и passkey есть на проде, но их
     * нет в эталоне DatabaseSchemaManager::getRequiredSchema()) — тогда фильтр
     * молча выключается, иначе стенд на эталонной схеме падал бы с Unknown column.
     *
     * @param string $field Имя колонки
     * @param string $mode  'yes' — значение есть; 'no' — пусто (NULL или '');
     *                      любое другое значение, включая '', — фильтр выключен
     * @return self
     */
    public function addPresenceFilter($field, $mode) {
        if (!isset($this->columnsList[$field])) {
            return $this;
        }

        if ($mode === 'yes') {
            $this->conditions[] = "(`$field` IS NOT NULL AND `$field` <> '')";
        } elseif ($mode === 'no') {
            $this->conditions[] = "(`$field` IS NULL OR `$field` = '')";
        }

        return $this;
    }

    /**
     * Добавляет фильтр "все обязательные поля заполнены"
     */
    public function addFullyFilledFilter($shouldFilter = false) {
        if (!$shouldFilter) return $this;
        
        $requiredFields = ['login', 'email', 'first_name', 'last_name'];
        $conditions = [];
        
        foreach ($requiredFields as $field) {
            if (isset($this->columnsList[$field])) {
                $conditions[] = "`$field` <> ''";
            }
        }
        
        if (!empty($conditions)) {
            $this->conditions[] = '(' . implode(' AND ', $conditions) . ')';
        }
        
        return $this;
    }
    
    /**
     * Добавляет фильтр "числовое поле больше нуля".
     * Для numericColumns и numericLikeColumns — прямое сравнение (индекс); иначе CAST.
     */
    public function addGreaterThanZeroFilter($field, $shouldFilter = false) {
        if (!$shouldFilter || !isset($this->columnsList[$field])) {
            return $this;
        }
        $useDirect = in_array($field, $this->numericColumns, true) || in_array($field, $this->numericLikeColumns, true);
        $this->conditions[] = $useDirect ? "`$field` > 0" : "CAST(`$field` AS UNSIGNED) > 0";
        return $this;
    }
    
    /**
     * Добавляет фильтр по числовому диапазону.
     * Для колонок из numericColumns (INT и т.д.) используем прямое сравнение без CAST,
     * чтобы MySQL мог использовать индекс (slow log: 30 сек при CAST).
     */
    public function addRangeFilter($field, $from = null, $to = null) {
        if (!isset($this->columnsList[$field])) {
            return $this;
        }

        $hasRange = ($from !== null && $from !== '') || ($to !== null && $to !== '');
        $isNumericColumn = in_array($field, $this->numericColumns, true);
        $isNumericLike = in_array($field, $this->numericLikeColumns, true);
        $useDirectComparison = $isNumericColumn || $isNumericLike;

        if ($hasRange) {
            if ($isNumericColumn) {
                $this->conditions[] = "`$field` IS NOT NULL";
            } elseif ($isNumericLike) {
                // Числоподобное поле (VARCHAR с числами): без TRIM, чтобы индекс мог использоваться (slow log 19–20)
                $this->conditions[] = "(`$field` IS NOT NULL AND `$field` <> '')";
            } else {
                $this->conditions[] = "(`$field` IS NOT NULL AND TRIM(`$field`) <> '')";
            }
        }

        if ($from !== null && $from !== '') {
            if ($useDirectComparison) {
                $this->conditions[] = "`$field` >= ?";
            } else {
                $this->conditions[] = "CAST(`$field` AS UNSIGNED) >= ?";
            }
            $this->params[] = (int)$from;
        }

        if ($to !== null && $to !== '') {
            if ($useDirectComparison) {
                $this->conditions[] = "`$field` <= ?";
            } else {
                $this->conditions[] = "CAST(`$field` AS UNSIGNED) <= ?";
            }
            $this->params[] = (int)$to;
        }

        return $this;
    }
    
    /**
     * Добавляет фильтр по диапазону дат
     */
    public function addDateRangeFilter($field, $from = null, $to = null) {
        if (!isset($this->columnsList[$field])) {
            return $this;
        }
        
        if ($from !== null && $from !== '') {
            $this->conditions[] = "`$field` >= ?";
            $this->params[] = $from . ' 00:00:00';
        }
        
        if ($to !== null && $to !== '') {
            $this->conditions[] = "`$field` <= ?";
            $this->params[] = $to . ' 23:59:59';
        }
        
        return $this;
    }
    
    /**
     * Добавляет специальный фильтр для года создания
     */
    public function addYearCreatedFilter($from = null, $to = null) {
        if (!isset($this->columnsList['year_created'])) {
            return $this;
        }
        
        $yearFrom = ($from !== null && $from !== '' && is_numeric($from)) ? (int)$from : 0;
        $yearTo = ($to !== null && $to !== '' && is_numeric($to)) ? (int)$to : 0;
        
        if ($yearFrom > 0 || $yearTo > 0) {
            // Исключаем пустые года; прямое сравнение для использования индекса по year_created
            $this->conditions[] = '`year_created` IS NOT NULL AND `year_created` > 0';
            if ($yearFrom > 0) {
                $this->conditions[] = '`year_created` >= ?';
                $this->params[] = $yearFrom;
            }
            if ($yearTo > 0) {
                $this->conditions[] = '`year_created` <= ?';
                $this->params[] = $yearTo;
            }
        }
        
        return $this;
    }
    
    /**
     * Фильтр «у аккаунта есть фан-страница, созданная в диапазоне лет».
     *
     * Год каждой страницы лежит в своей колонке `year_fan_page_N` (слот N — тот
     * же, что у `id_fan_page_N`). Их пишет чекер софта fb_automation; в эталонной
     * схеме дашборда колонок нет, поэтому берём только реально существующие, а
     * если нет ни одной — фильтр молча выключается.
     *
     * Слоты соединяются через OR, а «от» и «до» проверяются у ОДНОЙ страницы:
     * аккаунт со страницами 2019 и 2026 НЕ должен пройти диапазон 2020–2021.
     * Пустые годы (NULL / 0) не проходят никогда — поэтому при одном «до»
     * добавляется `> 0`. Перепутанные границы меняются местами.
     *
     * @param mixed $from год «от» (строка из GET), пусто/мусор/<=0 — не задан
     * @param mixed $to   год «до»
     * @return $this
     */
    public function addFanPageYearFilter($from = null, $to = null) {
        $yearFrom = ($from !== null && $from !== '' && is_numeric($from)) ? (int)$from : 0;
        $yearTo = ($to !== null && $to !== '' && is_numeric($to)) ? (int)$to : 0;
        if ($yearFrom <= 0 && $yearTo <= 0) {
            return $this;
        }
        if ($yearFrom > 0 && $yearTo > 0 && $yearFrom > $yearTo) {
            $tmp = $yearFrom;
            $yearFrom = $yearTo;
            $yearTo = $tmp;
        }

        $perSlot = [];
        for ($n = 1; $n <= 10; $n++) {
            $col = 'year_fan_page_' . $n;
            if (!isset($this->columnsList[$col])) {
                continue;
            }
            $parts = [];
            if ($yearFrom > 0) {
                $parts[] = "`$col` >= ?";
                $this->params[] = $yearFrom;
            } else {
                $parts[] = "`$col` > 0";
            }
            if ($yearTo > 0) {
                $parts[] = "`$col` <= ?";
                $this->params[] = $yearTo;
            }
            $perSlot[] = '(' . implode(' AND ', $parts) . ')';
        }
        if ($perSlot) {
            $this->conditions[] = '(' . implode(' OR ', $perSlot) . ')';
        }
        return $this;
    }

    /**
     * Добавляет фильтр для показа только удалённых записей
     * 
     * @return $this
     */
    public function addDeletedOnly() {
        // Проверяем, существует ли колонка deleted_at
        $hasDeletedAtColumn = false;
        if (isset($this->columnsList['deleted_at'])) {
            $hasDeletedAtColumn = true;
        } else {
            // Проверяем через ColumnMetadata, если доступен
            try {
                require_once __DIR__ . '/ColumnMetadata.php';
                require_once __DIR__ . '/Database.php';
                $mysqli = Database::getInstance()->getConnection();
                if ($mysqli instanceof mysqli) {
                    $metadata = ColumnMetadata::getInstance($mysqli);
                    $hasDeletedAtColumn = $metadata->columnExists('deleted_at');
                }
            } catch (Exception $e) {
                // Игнорируем ошибки проверки
            }
        }

        // Добавляем условие только если колонка существует
        if ($hasDeletedAtColumn) {
            // Проверяем, есть ли уже фильтр по deleted_at
            $hasDeletedFilter = false;
            foreach ($this->conditions as $condition) {
                if (strpos($condition, 'deleted_at') !== false) {
                    $hasDeletedFilter = true;
                    break;
                }
            }
            
            // Добавляем условие для показа только удалённых
            // Для TIMESTAMP колонки достаточно проверки IS NOT NULL (пустая строка там быть не может)
            if (!$hasDeletedFilter) {
                $this->conditions[] = 'deleted_at IS NOT NULL';
            }
        }
        
        return $this;
    }
    
    /**
     * Условие без ведущего «WHERE» — для мест, где его дописывают сами
     * («… WHERE $body AND deleted_at IS NULL», Database::getCount()).
     *
     * Снимается ТОЛЬКО ведущее слово. Прежняя замена каждого «WHERE » на пусто
     * вырезала и WHERE внутри подзапроса избранного (favoritesExistsClause), и
     * MySQL отвечал синтаксической ошибкой (стенд, 05.12.2026). Стережёт
     * tests/test_where_body.php.
     *
     * @param string $where Результат getWhereClause(): '' или 'WHERE …'
     * @return string Условие без «WHERE»; '' — условий нет
     */
    public static function whereBody(string $where): string {
        return (string)preg_replace('/^\s*WHERE\s+/', '', $where, 1);
    }

    /**
     * Возвращает WHERE условие для SQL-запроса
     * 
     * Автоматически добавляет фильтр по deleted_at, если не включены удалённые записи.
     * 
     * @param bool|null $includeSoftDelete Включать ли удалённые записи (для корзины)
     * @return string WHERE условие (с ключевым словом WHERE) или пустая строка
     */
    public function getWhereClause(?bool $includeSoftDelete = false): string {
        // Приводим к bool, если передан null
        if ($includeSoftDelete === null) {
            $includeSoftDelete = false;
        }
        $includeSoftDelete = (bool)$includeSoftDelete;
        $conditions = $this->conditions;
        
        // Проверяем, есть ли фильтр для показа только удалённых
        $hasDeletedOnlyFilter = false;
        foreach ($conditions as $condition) {
            if (strpos($condition, 'deleted_at IS NOT NULL') !== false) {
                $hasDeletedOnlyFilter = true;
                break;
            }
        }
        
        // Если есть фильтр для показа только удалённых, не добавляем условие исключения
        if ($hasDeletedOnlyFilter) {
            // Показываем только удалённые - не добавляем условие исключения
        } elseif (!$includeSoftDelete) {
            // Проверяем, существует ли колонка deleted_at перед добавлением условия
            $hasDeletedAtColumn = false;
            if (isset($this->columnsList['deleted_at'])) {
                $hasDeletedAtColumn = true;
            } else {
                // Проверяем через ColumnMetadata, если доступен
                try {
                    require_once __DIR__ . '/ColumnMetadata.php';
                    require_once __DIR__ . '/Database.php';
                    $mysqli = Database::getInstance()->getConnection();
                    if ($mysqli instanceof mysqli) {
                        // Пробуем получить текущую таблицу из глобального контекста
                        global $tableName;
                        $tbl = !empty($tableName) ? $tableName : 'accounts';
                        $metadata = ColumnMetadata::getInstance($mysqli, $tbl);
                        $hasDeletedAtColumn = $metadata->columnExists('deleted_at');
                    }
                } catch (Exception $e) {
                    // Игнорируем ошибки проверки
                }
            }

            // Добавляем фильтр по deleted_at только если колонка существует
            if ($hasDeletedAtColumn) {
                // Добавляем фильтр по deleted_at, если не включены удалённые и нет фильтра для показа удалённых
                $hasDeletedFilter = false;
                foreach ($conditions as $condition) {
                    if (strpos($condition, 'deleted_at') !== false) {
                        $hasDeletedFilter = true;
                        break;
                    }
                }
                
                // Если нет фильтра по deleted_at, добавляем условие для исключения удалённых.
                // Ставим deleted_at первым в списке условий, чтобы оптимизатор мог использовать idx_deleted_*.
                if (!$hasDeletedFilter) {
                    array_unshift($conditions, 'deleted_at IS NULL');
                }
            }
        }

        if (empty($conditions)) {
            return '';
        }
        return 'WHERE ' . implode(' AND ', $conditions);
    }
    
    /**
     * Возвращает параметры для prepared statement
     * 
     * @return array Массив параметров в порядке их использования в WHERE условии
     */
    public function getParams(): array {
        return $this->params;
    }
    
    /**
     * Возвращает строку типов для bind_param на основе типов параметров
     * 
     * @return string Строка типов (например, 'iss' для int, string, string)
     */
    public function getParamTypes(): string {
        $types = '';
        foreach ($this->params as $param) {
            if (is_int($param)) {
                $types .= 'i';
            } elseif (is_float($param)) {
                $types .= 'd';
            } elseif (is_bool($param)) {
                $types .= 'i'; // bool как int в MySQL
            } else {
                $types .= 's';
            }
        }
        return $types;
    }
    
    /**
     * Возвращает количество условий в фильтре
     * 
     * Используется для проверки, что фильтр не пустой (защита от случайного удаления всех записей)
     * 
     * @return int Количество условий
     */
    public function getConditionsCount(): int {
        return count($this->conditions);
    }
    
    /**
     * Сбрасывает все фильтры
     */
    public function reset() {
        $this->conditions = [];
        $this->params = [];
        return $this;
    }
}



