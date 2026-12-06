<?php
/**
 * StatusFolders — папки статусов в левой колонке: проверка того, что прислал
 * браузер, разбор сохранённого и предложение раскладки «по началу имени».
 *
 * Чистая логика без базы (хранение — StatusFoldersStore, адрес —
 * api/routes/status-folders.php). Папки общие для всех в панели (решение
 * владельца 06.12.2026) и лежат одной строкой JSON в user_settings, поэтому
 * всё, что приходит снаружи, проходит через normalize(): кривая папка не
 * должна лечь в базу и сломать колонку у всех сразу.
 *
 * Папка: ['id' => 'a1b2…', 'name' => 'Фермы', 'statuses' => ['farm_1', …]]
 * и, если владелец выбрал, 'icon' => 'phone', 'color' => 'red' (с 06.12.2026:
 * «чтобы можно было какие-то им давать иконки, также чтобы цвета можно было
 * менять этих папок»). Обычная папка — без этих ключей: так старые записи и
 * новые выглядят одинаково, и откат кода ничего не ломает (старый разбор
 * лишние ключи просто не видит).
 * Порядок папок — порядок в списке (его задаёт владелец). Статусы хранятся
 * как есть, с регистром и пробелами: это точные значения из базы.
 *
 * Чего здесь осознанно НЕТ:
 *   - своих цветов и картинок: только значки и цвета из списков ниже —
 *     готовый цвет мимо палитры главной сломал бы тёмную тему;
 *   - проверки, что статус существует в таблице: статус может опустеть и
 *     вернуться, а папка о нём помнить должна;
 *   - вложенных папок — одна ступень.
 */
class StatusFolders
{
    /** Имя папки, знаков (не байт). */
    const NAME_MAX = 40;
    /** Статус, байт — как Validator::validateStatus. */
    const STATUS_MAX_BYTES = 100;
    const FOLDERS_MAX = 200;
    /** Колонка setting_value — TEXT (65 535 байт); оставляем запас на версию. */
    const JSON_MAX_BYTES = 60000;

    /**
     * Значки папок: ключ → подпись для читалки и подсказки. Первый — обычная
     * папка (его не храним). Рисунки — <symbol id="sb-fi-<ключ>"> в
     * templates/partials/dashboard/sidebar.php (стережёт
     * tests/test_sidebar_markup.php); ключи только [a-z] — их же пропускает
     * браузер (status-folders.js). Набор подобран под статусы панели:
     * телефоны, почта, куки, БМ (портфель), кинги (корона), фермы (росток),
     * гео (глобус), продажа (тележка). Их 27 — ровно три ряда по девять в
     * окне выбора, по тем же столбцам, что девять кнопок цвета над ними.
     */
    const ICONS = [
        'folder' => 'Папка', 'star' => 'Звезда', 'flag' => 'Флажок', 'tag' => 'Ярлык',
        'crown' => 'Корона', 'briefcase' => 'Портфель', 'diamond' => 'Бриллиант', 'gift' => 'Подарок',
        'cart' => 'Тележка', 'box' => 'Коробка', 'sprout' => 'Росток', 'flame' => 'Огонь',
        'bolt' => 'Молния', 'clock' => 'Часы', 'calendar' => 'Календарь', 'check' => 'Галочка',
        'shield' => 'Щит', 'ban' => 'Запрет', 'warning' => 'Внимание', 'key' => 'Ключ',
        'lock' => 'Замок', 'cookie' => 'Печенье', 'globe' => 'Глобус', 'phone' => 'Телефон',
        'mail' => 'Почта', 'user' => 'Человек', 'users' => 'Люди',
    ];

    /**
     * Цвета папок: ключ → подпись. Значение — токен палитры главной
     * --st-<ключ> (assets/css/core-mac.css, своя пара для светлой и тёмной
     * темы), поэтому зелёного, синего и фиолетового нет: их владелец убрал
     * из главной (05.12.2026). Порядок — как в окне выбора.
     */
    const COLORS = [
        'red' => 'Красный', 'rose' => 'Розовый', 'copper' => 'Оранжевый', 'amber' => 'Жёлтый',
        'sand' => 'Песочный', 'umber' => 'Коричневый', 'stone' => 'Серый', 'ink' => 'Графит',
    ];

    /**
     * Проверить и почистить список папок из браузера.
     *
     * Имя: управляющие символы выкидываются, пробелы по краям обрезаются,
     * пробельные подряд — один пробел; 1–40 знаков; повтор имени (без учёта
     * регистра) — ошибка: две «Фермы» в колонке неразличимы.
     * id: [a-z0-9_-]{1,32}; нет, кривой или повтор — выдаётся новый.
     * Статусы: строки (число — строкой), 1–100 байт; '' пропускается (у
     * «Без статуса» своя строка); повтор — убирается; статус, уже лежащий в
     * папке выше, — убирается (первая побеждает).
     *
     * @param mixed $input список папок
     * @param bool  $strict false — для сохранённого в базе: битая папка
     *                      пропускается, а не роняет всё
     * @return array<int, array{id: string, name: string, statuses: string[]}>
     * @throws InvalidArgumentException ошибка ввода (в strict)
     */
    public static function normalize($input, bool $strict = true): array
    {
        if (!is_array($input)) {
            if ($strict) {
                throw new InvalidArgumentException('Папки: ожидается список');
            }
            return [];
        }
        $out = [];
        $names = [];
        $ids = [];
        $taken = [];
        foreach (array_values($input) as $i => $raw) {
            try {
                if (!is_array($raw)) {
                    throw new InvalidArgumentException('Папка №' . ($i + 1) . ': ожидается объект');
                }
                $name = self::cleanName(isset($raw['name']) && is_scalar($raw['name']) ? (string)$raw['name'] : '');
                if ($name === '') {
                    throw new InvalidArgumentException('Папка №' . ($i + 1) . ': пустое имя');
                }
                if (mb_strlen($name, 'UTF-8') > self::NAME_MAX) {
                    throw new InvalidArgumentException('Имя папки длиннее ' . self::NAME_MAX . ' знаков: «' . $name . '»');
                }
                $key = mb_strtolower($name, 'UTF-8');
                if (isset($names[$key])) {
                    throw new InvalidArgumentException('Папка «' . $name . '» уже есть');
                }
                $list = isset($raw['statuses']) ? $raw['statuses'] : [];
                if (!is_array($list)) {
                    throw new InvalidArgumentException('Папка «' . $name . '»: статусы — не список');
                }
                $statuses = [];
                $local = [];
                foreach ($list as $st) {
                    if (!is_string($st) && !is_int($st)) {
                        throw new InvalidArgumentException('Папка «' . $name . '»: статус — не строка');
                    }
                    $st = (string)$st;
                    if ($st === '') {
                        continue;
                    }
                    if (strlen($st) > self::STATUS_MAX_BYTES) {
                        throw new InvalidArgumentException('Статус длиннее ' . self::STATUS_MAX_BYTES . ' байт');
                    }
                    if (isset($taken[$st]) || isset($local[$st])) {
                        continue;
                    }
                    $local[$st] = true;
                    $statuses[] = $st;
                }
            } catch (InvalidArgumentException $e) {
                if ($strict) {
                    throw $e;
                }
                continue;
            }
            $id = isset($raw['id']) && is_string($raw['id']) ? $raw['id'] : '';
            if (preg_match('~^[a-z0-9_-]{1,32}$~', $id) !== 1 || isset($ids[$id])) {
                $id = self::newId($name, $i, $ids);
            }
            $ids[$id] = true;
            $names[$key] = true;
            // Занятыми статусы становятся только у принятой папки: иначе битая
            // папка (в lenient) отняла бы их у следующих
            $taken += $local;
            $folder = ['id' => $id, 'name' => $name, 'statuses' => $statuses];
            // Значок и цвет — только из списков. Чужое не ложится в базу, но и
            // папку не роняет даже в strict: кривой значок — это обычная папка,
            // а не повод потерять перестановку статусов, ради которой сохраняли
            $icon = self::lookKey($raw, 'icon', self::ICONS);
            if ($icon !== null && $icon !== 'folder') {
                $folder['icon'] = $icon;
            }
            $color = self::lookKey($raw, 'color', self::COLORS);
            if ($color !== null) {
                $folder['color'] = $color;
            }
            $out[] = $folder;
            if (count($out) > self::FOLDERS_MAX) {
                if ($strict) {
                    throw new InvalidArgumentException('Папок больше ' . self::FOLDERS_MAX);
                }
                array_pop($out);
                break;
            }
        }
        if ($strict && strlen(self::encode(0, $out)) > self::JSON_MAX_BYTES) {
            throw new InvalidArgumentException('Папки не помещаются в настройки: слишком много статусов');
        }
        return $out;
    }

    /**
     * Сохранённое значение → {version, folders}. Никогда не бросает: битая
     * строка в базе даёт пустые папки, а не сломанную колонку.
     *
     * @param string|null $json
     * @return array{version: int, folders: array}
     */
    public static function decode($json): array
    {
        $empty = ['version' => 0, 'folders' => []];
        if (!is_string($json) || $json === '') {
            return $empty;
        }
        $val = json_decode($json, true);
        if (!is_array($val)) {
            return $empty;
        }
        $version = isset($val['version']) && is_numeric($val['version']) ? max(0, (int)$val['version']) : 0;
        $folders = self::normalize(isset($val['folders']) ? $val['folders'] : [], false);
        return ['version' => $version, 'folders' => $folders];
    }

    /**
     * Адрес рисунка значка для <use href>. Обычная папка и незнакомый ключ —
     * прежний знак колонки (#sb-i-folder), чтобы кривые данные не давали
     * пустое место вместо значка.
     *
     * @param string|null $icon ключ из ICONS
     * @return string
     */
    public static function iconHref($icon): string
    {
        if (!is_string($icon) || $icon === 'folder' || !isset(self::ICONS[$icon])) {
            return '#sb-i-folder';
        }
        return '#sb-fi-' . $icon;
    }

    /** {version, folders} → строка для user_settings. */
    public static function encode(int $version, array $folders): string
    {
        return (string)json_encode(
            ['version' => $version, 'folders' => array_values($folders)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Начало имени статуса — ключ группы для предложения раскладки.
     *
     * Первый кусок до «_», «-» или пробела; хвостовые цифры отрезаются, если
     * остаётся не меньше трёх знаков (king9 → king, но bm5 остаётся bm5 —
     * у «bm» и «bm5» на проде разный смысл); кусок из одних цифр — берутся
     * два первых куска (100_days). Без учёта регистра.
     *
     * @param string $status
     * @return string ключ в нижнем регистре
     */
    public static function prefixOf(string $status): string
    {
        return mb_strtolower(self::prefixDisplay($status), 'UTF-8');
    }

    /**
     * Предложить папки по началу имени.
     *
     * Группа — от двух статусов. Статусы, уже лежащие в папках, не
     * предлагаются. Если имя группы совпадает с существующей папкой (без учёта
     * регистра) — это предложение «добавить в неё» (folder_id), и тогда
     * хватает одного статуса. Группы — по алфавиту, статусы внутри — по
     * алфавиту без учёта регистра (как в колонке). Имя группы — начало имени
     * первого статуса, с его регистром.
     *
     * @param array $statuses имена статусов (не строки пропускаются)
     * @param array $folders  уже сохранённые папки
     * @return array<int, array{name: string, key: string, statuses: string[], folder_id: string|null}>
     */
    public static function suggest(array $statuses, array $folders): array
    {
        $inFolders = [];
        $folderByKey = [];
        foreach ($folders as $f) {
            if (!is_array($f)) {
                continue;
            }
            if (isset($f['name']) && is_string($f['name']) && isset($f['id'])) {
                $folderByKey[mb_strtolower($f['name'], 'UTF-8')] = (string)$f['id'];
            }
            foreach (isset($f['statuses']) && is_array($f['statuses']) ? $f['statuses'] : [] as $st) {
                $inFolders[(string)$st] = true;
            }
        }

        $clean = [];
        foreach ($statuses as $st) {
            if (!is_string($st) || $st === '' || isset($inFolders[$st]) || isset($clean[$st])) {
                continue;
            }
            $clean[$st] = true;
        }
        $list = array_keys($clean);
        usort($list, [self::class, 'compareNames']);

        $groups = [];
        foreach ($list as $st) {
            $st = (string)$st;
            $key = self::prefixOf($st);
            if (!isset($groups[$key])) {
                $groups[$key] = ['name' => self::prefixDisplay($st), 'key' => $key, 'statuses' => [], 'folder_id' => null];
            }
            $groups[$key]['statuses'][] = $st;
        }

        $out = [];
        foreach ($groups as $key => $g) {
            $key = (string)$key;
            if (isset($folderByKey[$key])) {
                $g['folder_id'] = $folderByKey[$key];
                foreach ($folders as $f) {
                    if (is_array($f) && isset($f['id']) && (string)$f['id'] === $g['folder_id']) {
                        $g['name'] = (string)$f['name'];
                    }
                }
            } elseif (count($g['statuses']) < 2) {
                continue;
            }
            $out[] = $g;
        }
        usort($out, function ($a, $b) {
            return strcmp($a['key'], $b['key']);
        });
        return $out;
    }

    /** Сравнение имён как в колонке: без учёта регистра, при равенстве — с ним. */
    public static function compareNames($a, $b): int
    {
        $c = strcmp(mb_strtolower((string)$a, 'UTF-8'), mb_strtolower((string)$b, 'UTF-8'));
        return $c !== 0 ? $c : strcmp((string)$a, (string)$b);
    }

    /** Начало имени с исходным регистром (см. prefixOf). */
    private static function prefixDisplay(string $status): string
    {
        $parts = preg_split('~([_\- ])~u', $status, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts) || $parts[0] === '') {
            return $status;
        }
        $first = $parts[0];
        if (ctype_digit($first)) {
            // 100_days: одно число ничего не говорит — берём два куска
            return isset($parts[2]) && $parts[2] !== '' ? $first . $parts[1] . $parts[2] : $first;
        }
        $trimmed = preg_replace('~\d+$~', '', $first);
        if (is_string($trimmed) && mb_strlen($trimmed, 'UTF-8') >= 3) {
            return $trimmed;
        }
        return $first;
    }

    /**
     * Ключ оформления из присланной папки, если он есть в списке.
     *
     * @param array $raw  папка как пришла
     * @param string $field 'icon' | 'color'
     * @param array $allowed ICONS | COLORS
     * @return string|null
     */
    private static function lookKey(array $raw, string $field, array $allowed)
    {
        if (!isset($raw[$field]) || !is_string($raw[$field])) {
            return null;
        }
        return isset($allowed[$raw[$field]]) ? $raw[$field] : null;
    }

    /** Имя папки: без управляющих символов, без пробелов по краям, пробельные подряд — один. */
    private static function cleanName(string $name): string
    {
        $name = preg_replace('~[\x00-\x08\x0B-\x1F\x7F]~u', '', $name);
        $name = preg_replace('~\s+~u', ' ', (string)$name);
        return trim((string)$name);
    }

    /** Новый id: от имени и номера, без повторов среди уже выданных. */
    private static function newId(string $name, int $i, array $taken): string
    {
        $n = 0;
        do {
            $id = 'f' . substr(md5($name . '|' . $i . '|' . $n), 0, 10);
            $n++;
        } while (isset($taken[$id]));
        return $id;
    }
}
