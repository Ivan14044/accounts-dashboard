# Руководство разработчика — Accounts Dashboard

## Структура проекта

```
dashboard/
├── assets/
│   ├── js/
│   │   ├── core/           # logger.js, dom-cache.js, performance.js
│   │   ├── modules/        # dashboard-*.js, table-module.js
│   │   └── *.js            # standalone скрипты (quick-search, favorites, trash…)
│   ├── css/
│   └── build/              # Минифицированные сборки
├── includes/
│   ├── Database.php        # Singleton для доступа к БД
│   ├── AccountsRepository.php
│   ├── AccountsService.php
│   ├── FilterBuilder.php
│   ├── ColumnMetadata.php
│   ├── StatisticsService.php
│   ├── Csv.php             # ЕДИНСТВЕННОЕ место записи CSV (RFC 4180)
│   ├── CsvParser.php       # чтение CSV, включая ручной парсер для PHP < 7.4
│   ├── ErrorHandler.php    # выбор HTTP-кода и формата ответа на исключение
│   └── ...
├── templates/
│   ├── dashboard.php       # Каркас страницы
│   └── partials/
│       ├── dashboard/
│       │   ├── config-script.php
│       │   ├── init-script.php
│       │   └── modals/
│       └── table/
├── api/                    # API endpoints
│   ├── index.php           # Единая точка входа, регистрирует маршруты
│   └── routes/             # Группы маршрутов: accounts, favorites, settings, filters, status
├── sql/                    # Миграции и индексы
├── config.php
├── auth.php
└── index.php
```

## Работа с базой данных

### Единая точка доступа

Все операции с БД выполняются через `Database::getInstance()`:

```php
$mysqli = Database::getInstance()->getConnection();

// Prepared statement
$stmt = $mysqli->prepare("SELECT * FROM accounts WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();

// Или через prepare() для SELECT
$rows = Database::getInstance()->prepare("SELECT * FROM accounts WHERE status = ?", [$status]);
```

### Важно

- `config.php` и `auth.php` создают подключение; остальные файлы используют `Database::getInstance()`.
- Не используйте `global $mysqli` в новом коде.

### Массовые изменения: одним запросом, журнал обязателен

- **Клиент не режет выбор на части.** Смена статуса, удаление, правка поля и
  действия окна проверки шлют весь выбор одним запросом (сервер принимает до
  50 000 id — `Validator::validateIds`, сам идёт частями по 500 в одной
  транзакции — `AccountsRepoIdChunksTrait`). Одна операция = одна строка в
  `user_actions` = одна отмена. Стережёт `tests/test_bulk_actions_single_request.php`.
- **Смена статуса — расчёт, потом применение** (`status_update.php`):
  `preview: true` возвращает сводку `BulkStatusPlanner` (requested / found /
  missing / already / change / from / fingerprint) и ничего не меняет;
  `expect: <fingerprint>` применяет, только если набор не изменился, иначе
  HTTP 409 `code: plan_changed` со свежей сводкой. Без `expect` применяет сразу
  (старые вызовы). Меняются только строки, чей статус строго (`===`) отличается
  от целевого.
- **Отметки вне страницы** (с 08.12.2026). Отметки строк живут в
  localStorage (`dashboard_selected_ids`) и переживают перезагрузку, смену
  фильтра и страницы. `DashboardSelection.getOffPageIds()` — отмеченные,
  которых нет среди строк текущей страницы (`getAllRowIdsOnPage()`, то есть
  и ушедших за край экрана); в режиме «все по фильтру» — пусто.
  `dropOffPage()` снимает их, сохраняет и обновляет счётчики. Окно «Изменить
  статус» показывает число над полем (`renderOffPage()` в
  `dashboard-modals.js`, блок `#statusOffPage`) и кнопку «Снять с них
  отметку» — после неё расчёт идёт заново, а фокус возвращается в окно
  (иначе Esc его не закроет). Молча не снимаем: отметка вне страницы бывает
  нужной («Найти по списку»). Остальные действия над отмеченными (удалить,
  правка поля, выгрузка, проверка) этого пока не показывают. Стережёт
  `tests/status-offpage.test.cjs`.
- **Сбой журнала = отказ, а не молчаливый успех.** `AccountsService::applyStatusPlan()`
  проверяет `AuditLogger::lastWriteFailed()` и при сбое зовёт `abortAction()`
  (удаляет строки истории и саму операцию) и бросает исключение — статус не
  меняется. Упал UPDATE — тоже `abortAction()`. Новые массовые операции
  делайте по этому образцу; старые `updateStatus()/updateStatusByFilter()`
  остались для переноса и утилит и ошибки журнала по-прежнему глотают.
  Стережёт `tests/integration_bulk_status_mysql.php`.
- **Журнал действий** (`assets/js/modules/action-journal.js`, панель
  `#actionJournal` в `templates/dashboard.php`). Список — `GET undo.php?list=1
  &limit=30&before=<id>` → `UndoService::listActions()`: новые сверху, только
  текущая таблица, строки в форме `UndoService::presentAction()` (числа — int,
  `can_undo`/`reason` из `undoability()`, имени входа в базу нет). `server_now`
  — время базы, от него окно считает «N мин назад». Отмена — тот же
  `POST undo.php`, что у «Отменить последнее»: `undoAction()` работает с любым
  id и не трогает строки, изменённые позже. Новый тип операции, который можно
  отменять, добавляется в `UndoService::UNDOABLE_TYPES` — от него зависят и
  кнопка «Отменить последнее», и кнопки журнала. Стерегут
  `tests/test_action_journal.php`, `tests/test_action_journal_markup.php`,
  `tests/integration_action_journal_mysql.php`.
  Время на экране: `created_at` пишется часами базы, а у базы свой пояс.
  «N мин назад» считается от `server_now` (пояс не важен), абсолютные часы —
  сдвигом на разницу `server_now` и часов браузера, округлённую до 15 минут
  (`formatWhen()`, тест `tests/action-journal.test.cjs`).
- **Ход проверки на валидность** (`assets/js/modules/validate-motion.js`,
  с 06.12.2026). Кольцо `#vldRing`, лента `#vldFeed`, итоговая галочка и
  искры (`canvas#vldSparks`) окна `#validateAccountsModal`. Модуль только
  рисует: что и когда показать, решает `dashboard-validate.js` (`showInFeed()`
  после каждой пачки /check, `finaleThenResult()` в конце). В бандле стоит
  строго ДО `dashboard-validate.js`. Правила, на которых всё держится:
  (1) конечный вид ставится сразу, анимация (`element.animate`,
  `fill: 'backwards'`) только доигрывает к нему — без кадров (скрытая
  вкладка, встроенная панель) человек всё равно видит итог; (2) конца
  анимации никто не ждёт (`onfinish`/`finished` запрещены тестом), финал
  снимается таймером `state.finaleTimer` в `resetState()`; (3) «меньше
  движения» модуль проверяет сам (`calm()`): правило из `core-base.css` гасит
  только CSS-анимации, `element.animate()` его не слушается; (4) результаты
  приходят пачками до 1000 (`BATCH_SIZE`), лента держит последние 24
  (`FEED_CAP`). Цвета — только токены (`--mac-accent`, `--mac-danger`,
  `--mac-ink-2`). Стерегут `tests/validate-motion.test.cjs` и
  `tests/test_validate_motion_markup.php`; счётчики итога —
  `countFrame()` в `tests/validate-move.test.cjs`.
  Та же зелёная галочка — в итогах загрузки файла (с 08.12.2026):
  `showImportResults()` в `dashboard-upload.js` рисует SVG-галочку
  (`OK_MARK_SVG`, классы `.vld-mark .vld-mark--valid`) у плитки «Добавлено»
  и крупно в «Импорт завершён успешно!» и ДО показа окна зовёт
  `marks.drawIn()` и `marks.cheer()` с задержками под проявление окна. Круг,
  плитка и волна описаны в `<style>` партиала
  `import-results-modal.php`, цвет — только `--mac-ok*`. Крупная галочка —
  только когда ошибок нет. Стережёт `tests/import-results-ok.test.cjs`.
- **«Найти по списку»** (`assets/js/modules/find-by-list.js`, окно
  `#findByListModal`). `POST /api/accounts/find-by-list` `{text, csrf}` →
  `AccountsService::findByPastedList()`: `PastedListMatcher::parse()` режет
  текст на строки и значения (первое поле, почты, номера профилей по
  `FbIdExtractor` — те же правила, что у массового переноса), репозиторий
  `fetchRowsForListMatch()` ищет точным `IN (…)` по `login`, `email`,
  `id_soc_account` (если колонки есть) и `id`, частями по
  `Config::ID_LIST_CHUNK`, вместе с корзиной; `PastedListMatcher::match()`
  раскладывает строки на найденные / не найденные / только в корзине / нашли
  несколько. Ответ — номера строк, а не тексты (на 50 000 строк 2,2 МБ →
  ~105 КБ): тексты окно берёт из своего снимка. «Отметить найденные»
  заменяет `DashboardSelection` целиком. Ничего не пишет в базу. Стерегут
  `tests/test_pasted_list_matcher.php`, `tests/test_find_by_list_markup.php`,
  `tests/integration_find_by_list_mysql.php`.
- **«Что изменилось с прошлого просмотра»** (`assets/js/modules/status-changes.js`:
  значки на карточках статусов и событие `dashboard:status-changes` для
  колонки; строки-сводки `#statusChanges` с кнопкой «Отметить
  просмотренным» с 06.12.2026 нет — просьба владельца). У сервера ничего не
  спрашивает. Первые числа — `window.__DASHBOARD_CONFIG__.statusCounts` и
  `totalAll` (`config-script.php`, тот же `byStatus`, что у карточек: вся
  таблица без фильтра; отдаётся объектом, иначе статусы «0», «1» стали бы
  индексами массива). Дальше — `DashboardStatusChanges.update(byStatus, total)`
  из `applyStatsToDom()` в `dashboard-refresh.js`. Снимок —
  localStorage `dashboard_status_changes:<таблица>`, `{baseline, last}`;
  перерыв дольше `GAP_MS` (30 мин) делает базой прошлый `last`, внутри захода
  база не двигается. Снимок в браузере, а не на сервере: все входят под одним
  входом в базу (см. CLAUDE.md), серверный был бы общим на всех. Значок
  ставится рядом с числом в `.stat-value-row` (модуль заворачивает в неё
  `.stat-value`), а не внутрь: число перерисовывают через `textContent`.
  Стерегут `tests/status-changes.test.cjs` и `tests/test_status_changes_markup.php`.
- **Материал «как Почта на Маке» и боковая колонка** (с 05.12.2026, шаг 1 из
  трёх, план — `openspec/changes/redesign-dashboard-mac/`).
  - `assets/css/core-mac.css` — последний файл бандла `core.css`, но все
    правила под `html.mac-ui`. Класс стоит в `templates/dashboard.php`,
    избранном и корзине, а с 06.12.2026 — и на страницах без колонки (см.
    «Страницы без колонки» ниже).
    Синий убран переопределением ТОКЕНОВ (`--primary-*`, `--gray-*`,
    `--bs-primary`…), а не правил; что шло мимо токенов (готовые цвета
    Bootstrap, прямые `rgba(37,99,235,…)`), перебито поштучно в разделе 4.
    Свои токены — `--mac-*`, цвета статусов — `--st-*`. Колонка и раскладка с
    ней — только от 1200px; ниже размеры не трогаются (стережёт
    `tests/test_mobile_touch_layer.php`).
  - Палитра тёплая: зелёного и холодных цветов в `core-mac.css` нет, «успех»
    (`--success-*`, `--bs-success*`) — графит, галочки — свои токены
    `--mac-check-*` (раздел 4б), остатки зелёного Bootstrap — раздел 4в.
    Новый цвет — только тёплый или нейтральный; `tests/test_mac_palette.php`
    упадёт на зелёном, мятном, бирюзовом, голубом и синем.
  - Акцент — оранжевый (`--mac-accent`, `-hover`, `-ink`, `-soft`, `-line`,
    раздел 1; правила — раздел 4г). Им красится только «включённое» и
    «главное»: галочки (`--mac-check-on` ссылается на акцент), тумблеры
    быстрых фильтров, `.btn-primary`, текущая страница, выбранные строки,
    счётчики выбора, кольцо фокуса, `accent-color` для стандартных
    элементов браузера. Текст, ссылки и рамки — графит (`--primary-*` и
    `--bs-primary` НЕ акцент: на них висят значки `bg-primary` и ссылки).
    Надпись на акценте — всегда `var(--mac-accent-ink)`: в тёмной теме она
    тёмная (белая на светлом оранжевом тёмной темы — 2,5:1). Акцент
    ПРИГЛУШЁННЫЙ: насыщенность по OKLCH держится в коридоре 0,07–0,115
    (чистый оранжевый 0,15+ владелец назвал «бьёт по глазам», ниже 0,07 —
    бежевый, сливается со статусом «песочный»). Выбранная строка —
    `--mac-row-sel`, СПЛОШНАЯ смесь акцента с листом: залипающие ячейки
    (галочка, кнопки справа, на телефоне — номер) должны закрывать текст под
    собой, полупрозрачный фон там — баг. Тест проверяет оттенок,
    насыщенность, контраст надписи (≥ 4,5) и места, где акцент обязан стоять.
  - Стекло: «живое» размытие (`backdrop-filter`) — только у плавающих
    панелей: колонка, панель выбранных, шапка (на главной — уже 1200px, в
    избранном и корзине — всегда). Блоки фильтров и карточки — матовые листы без
    размытия (`--mac-sheet` + блик `--mac-glass-sheen`); кромка стекла —
    `::before` с маской (`--mac-glass-rim`). Не добавляй размытие спискам и
    таблице — каждое такое пересчитывается на каждом кадре прокрутки.
  - Окна (с 05.12.2026) — раздел 9 `core-mac.css`: окна Bootstrap, боковая
    панель журнала, выпадающие меню, список выбора статуса, уведомления и
    окошки, которые собирают скрипты (быстрый поиск, «весь текст ячейки»,
    плашки хода переноса и выгрузки). С 08.12.2026 все они — «жидкое
    стекло»: размытие `--mac-win-blur`, лист `--mac-win-glass` (у меню,
    списков и уведомлений плотнее — `--mac-pop-glass`), подсветка
    `--mac-win-glow`, толщина кромки `--mac-win-lens`, тень
    `--mac-win-shadow` (у мелких — `--mac-pop-shadow`); под окном —
    затемнение `--mac-backdrop` со своим размытием `--mac-backdrop-blur`.
    Поля и вторичные кнопки внутри — тоже стекло (`--mac-field*`,
    `--mac-btn-*`), главная кнопка — акцент с бликом `--mac-gloss`.
    Сплошной `--mac-win` остался запасным: его берёт «меньше прозрачности».
    Тест — `tests/test_liquid_glass.php`. Правила для новых окон:
    - шапке окна не давать своей заливки (`bg-success`, `bg-warning`,
      `bg-danger`, `bg-light`, `text-white`): дизайн-слой (`core-theme.css`)
      красит такие классы СВЕТЛЫМ с `!important`, и в тёмной теме шапка
      выходит кремовой или розовой с нечитаемым заголовком;
    - главная кнопка окна — всегда `btn-primary` (акцент); `btn-success` и
      `btn-warning` на главной перекрашены в тот же акцент, но в разметке их
      не ставить;
    - готовых цветов (`#fff`, `rgb(...)`) в стилях окна и в скриптах, которые
      собирают окна, быть не должно — только `var(--mac-*, запасной)`.
      Запасной цвет внутри `var()` разрешён: он срабатывает там, где слоя
      главной нет;
    - «опасно» — `--mac-danger` (надпись на нём — `--mac-danger-ink`, в тёмной
      теме она тёмная), «внимание» — `--mac-warn`. Оба приглушены так же, как
      акцент (насыщенность по OKLCH не выше 0,15), и разведены с ним по
      оттенку. Предупреждения (`.alert-warning`) — нейтральный лист, цвет
      только у значка;
    - полоса хода (`.progress-bar`) — акцент. Селектор обязан быть сильнее
      трёх классов (`.progress > .progress-bar[class]`), иначе
      `.bg-primary:not(.btn):not(.btn-primary)` дизайн-слоя красит полосу в
      цвет её же подложки;
    - выбранная строка `<select multiple>` перекрашивается только градиентом
      плюс `-webkit-text-fill-color` — одну заливку Хром игнорирует и
      оставляет системный синий.
    - стекло окна Bootstrap — на `.modal-content::before` (на телефоне — на
      `::after`: `::before` там «ручка» шторки). `backdrop-filter` на самом
      листе сделал бы его точкой отсчёта для fixed-потомков, а предок с
      `opacity < 1` или `filter` отрезает размытие от страницы — поэтому
      `.modal` не гаснет прозрачностью, проявляются лист и его дети, и в
      конце появления у детей `filter: none`, а не `blur(0)`;
    - затемнение: Bootstrap ждёт окончания перехода у `.modal-backdrop`,
      прежде чем показать окно, и берёт для этого только ПЕРВУЮ
      длительность из `transition`. У `.modal-backdrop.show` первой стоит
      короткая `visibility .12s`, а прозрачность (.32s) идёт следом — иначе
      окно ждало бы, пока затемнение проявится целиком;
    - появление меню и списков — свойствами `scale`/`translate`, а не
      `transform`: место меню ставит Popper инлайновым `transform`, и
      анимация `transform` увела бы меню в угол на время появления;
    - поля в окне красить `background-color`, не сокращённым `background`:
      стрелка `<select>` — картинка фона из `core-design-v2.css`;
    - у выпадающих меню стекло задано с `!important`: старые слои
      (`core-theme.css`, `core-dark.css`) заливают `.dropdown-menu` фон,
      рамку и тень тоже с `!important`, и правило без него проигрывало —
      размытие было включено, а под сплошной заливкой его не было видно.
      Новая всплывающая поверхность — проверь, не заливает ли её чужое
      `!important`: это ловит `tests/test_liquid_glass.php` (раздел «Чужое
      !important…») для всех поверхностей из списка;
    - блик главной кнопки не заходит на буквы: в светлой теме светлое —
      только в верхних 6px (надпись белая), в тёмной тёмное — только в
      нижних 6px (надпись тёмная). Мягкий блик до трети высоты давал белой
      надписи 4,46:1 при норме 4,5;
    - анимации с ключевыми кадрами — внутри
      `@media (prefers-reduced-motion: no-preference)`;
    - стекло на снимках проверять с настоящей видеокартой: Playwright с
      `args: ['--use-angle=metal', '--enable-gpu', '--ignore-gpu-blocklist']`.
      Программная отрисовка безголового Хрома при плотности 2 оставляет
      часть страницы под стеклом несмазанной и рисует «призрачный» текст у
      нижнего края шторки — в настоящем браузере этого нет.
    - вопросы «да / нет», сообщения и ввод одной строки — только через
      `window.DashboardDialogs` (`assets/js/modules/dialogs.js`, с 06.12.2026):
      `await DashboardDialogs.confirm({ title, message, confirmText, danger })`,
      `.alert(...)`, `.prompt(...)`. Системные `confirm()` / `alert()` /
      `prompt()` в скриптах главной, избранного, корзины и страницы аккаунта
      запрещены — их вид задаёт браузер (стережёт
      `tests/test_app_dialogs.php`). Страница вне общей сборки подключает
      модуль сама, раньше своего скрипта, и обязана грузить
      `core-components.css` (там стили окна). Окно — это
      `<dialog>`, открытый `showModal()`: он в верхнем слое браузера, поэтому
      встаёт поверх открытого окна Bootstrap и не спорит с ним за фокус.
      Второе окно Bootstrap поверх первого для вопросов не использовать.
      Обработчик, который спрашивает, становится `async`; то, над чем
      выполняется действие (список id), берётся ДО вопроса. Текст в окно
      попадает только как текст. Необратимое — `danger: true` (красная
      кнопка, фокус на «Отмена»). Стили — блок `.app-dialog` в
      `core-components.css` (размеры в `core-mac.css` класть нельзя);
    - таблица внутри окна (`.modal .table`) лежит на листе окна: фон и
      линии — через переменные Bootstrap (`--bs-table-bg`,
      `--bs-table-border-color`), строка с ошибкой — `.table-danger` со
      спокойным «опасным». Главную таблицу аккаунтов это не трогает;
    - содержимое окна, которое рисует скрипт после действия (предпросмотр
      файла, итоги загрузки, итог «Найти по списку», расчёт смены статуса,
      журнал), проверять вживую в обеих темах: пустое окно таких мест не
      показывает.
    Скругление листа 18px задаётся только от 576px: на телефоне окно — шторка
    снизу (`core-touch.css`). Стережёт `tests/test_mac_windows.php`.
  - Плавная смена страниц: правило перехода стоит в `<head>` главной,
    избранного и корзины (его должны объявить обе страницы), колонке задано
    своё имя перехода в `core-mac.css`, раздел 8.
  - Разметка — `templates/partials/dashboard/sidebar.php`, данные —
    `includes/SidebarModel.php` (цвет статуса: сначала слово в имени, порядок
    слов важен — «invalid» раньше «valid»; остальные — `crc32` по палитре без
    красного и без фиолетового; доли для полосок; значок «Кольцо»).
  - Поведение — `assets/js/modules/sidebar.js`. Своего состояния нет: щелчок
    по статусу зовёт `DashboardStatusFilter.selectOnlyStatus()`, закреплённые
    берёт `pinnedStatuses()` и слушает `dashboard:status-quick-changed`,
    числа обновляет общий `updateCounts()` (у чисел колонки класс
    `status-count`), значки — событие `dashboard:status-changes` из
    `status-changes.js`, подсветка — по адресу после `onAfterRefresh`.
    `DashboardSidebar.update(byStatus, total)` из `applyStatsToDom()`
    пересчитывает полоски. Что делает щелчок по статусу или папке, решает
    чистая `logic.clickIntent(selected, target, detail, shownCurrent)`
    (с 06.12.2026): выбрано ровно то, что щелчок выбрал бы, — снять выбор
    (`clearFromSidebar()` → тот же `clearStatuses()`, что у «Аккаунты»),
    иначе «только это»; второй щелчок двойного (`detail ≥ 2`) — ничего.
    Стерегут `tests/sidebar.test.cjs`,
    `tests/test_sidebar_model.php`, `tests/test_sidebar_markup.php`.
  - **Папки статусов** (с 06.12.2026, дизайн —
    `docs/superpowers/specs/2026-12-06-status-folders-design.md`).
    Хранение — `includes/StatusFoldersStore.php` (`user_settings`, пользователь
    `__system__`, тип `status_folders:<таблица>`, JSON `{version, folders}`);
    разбор и проверки — `includes/StatusFolders.php`. API —
    `api/routes/status-folders.php`: `GET /status-folders`, `POST
    /status-folders` (`{csrf, version, folders}`; не PUT — поддержку PUT
    хостингом не проверяли), `POST /status-folders/suggest`. Чужая версия →
    409 `version_conflict` с текущими папками; `DashboardStatusFolders.change(fn)`
    в `status-folders.js` один раз применяет правку поверх свежих данных.
    Раскладку при загрузке считает `SidebarModel::folderLayout()`, после
    правки — `logic.layout()` в JS; случаи общие —
    `tests/fixtures/status_folders_layout.json` (его читают и
    `test_sidebar_model.php`, и `status-folders.test.cjs`). Порядок: папки
    владельца → отдельные статусы → «Мелкие» (0–2 аккаунта, от двух статусов)
    → «Без статуса». Раскрытые папки — cookie `sbOpen_<таблица>`, «Мелкие»
    выкл — `sbSmall=0`. Меню, перетаскивание и окно «Предложить раскладку» —
    `sidebar-folders.js` (строки статусов при правке переносятся, а не
    рисуются заново). Выбор статуса (`status-picker.js`) и списки
    `select[data-status-options]` (с 07.12.2026 такой список один —
    «Установить статус» своей карточки) раскладываются по папкам
    (`initSelects()` из `dashboard-main.js`). Своя карточка на папку хранит
    `filters.status_folder = {id, name}` и снимок статусов; считает и
    фильтрует по `DashboardStatusFolders.cardStatuses()`.
    **Значок и цвет папки** (с 06.12.2026): необязательные `icon`/`color` у
    папки — ключи из `StatusFolders::ICONS` (27 шт., рисунки
    `<symbol id="sb-fi-<ключ>">` в `sidebar.php`) и `StatusFolders::COLORS`
    (8 токенов палитры `--st-*`). Обычная папка — без этих ключей; чужой
    ключ `normalize()` молча отбрасывает (папку не роняет). Списки с
    подписями сервер кладёт в `script#sbFoldersData` (`icons`, `colors` —
    пары `[ключ, подпись]`), браузер берёт их через
    `DashboardStatusFolders.looks()`. На папке — метка `data-fcolor`, цвет
    даёт `core-mac.css` (`[data-fcolor="red"] { --fc: var(--st-red) }`);
    в светлой теме линия значка на треть графитом (`--fc-line`), иначе
    жёлтый и песочный не дотягивали до 3:1. Окно — `openLook()` в
    `sidebar-folders.js`, правка — `logic.setLook()`. Новый значок: ключ в
    `ICONS` + `<symbol>` в `sidebar.php` (без символа упадёт
    `test_sidebar_markup.php`); новый цвет — только токен `--st-*` в обеих
    темах.
  - **Поле статуса** (`status-picker.js`, с 07.12.2026 — во всех окнах, где
    статус выбирают для переноса): «Изменить статус» (`#statusInput`),
    «Массовый перенос» (`#transferStatusInput`) и оба поля окна проверки.
    Одно поле вместо пары «список + строка «Новый статус»»: подсказки с
    числом аккаунтов, «Создать статус …», регистр как у существующего
    (`resolve()` → `empty/existing/case/new/invalid`). Под полем
    (`renderHint()`) у `existing` — пусто (с 08.12.2026, просьба владельца;
    раньше «Статус уже есть — в нём сейчас N»), у остальных — строка;
    `min-height` подсказки равен её `line-height`, иначе окно меняет
    высоту на выборе статуса. Список статусов и
    числа сервер считает ОДИН раз — `status_picker_json()` из
    `includes/Utils.php` в начале окон `templates/dashboard.php`
    (`$statusPick`), в поля они ложатся атрибутами `data-statuses` /
    `data-status-counts`, браузер читает их `DashboardStatusPicker.readData()`.
    Окна смены статуса и переноса ставят поле одним помощником
    `attachStatusPicker()` в `dashboard-modals.js`; что уйдёт на сервер,
    решает `pickedStatus()` (неподходящее имя — пусто и текст ошибки).
    Недавние у этих двух окон общие (`scope: 'change'`), у окна проверки —
    свои: пустой scope — это «невалидные», и окно проверки подставляет
    оттуда последний статус. `applied(status)` запоминает статус и, если он
    новый, раздаёт его всем полям страницы (`learnStatus()`); свежие числа
    раздаёт `dashboard-refresh.js` через `updateCounts()`. **Грабли:**
    `applied()` зовёт `onChange` поля — в окне смены статуса это запускало
    расчёт уже со снятым выбором (400 «IDs are required» на каждое
    «Применить»), поэтому на время применения расчёт выключен флагом
    `applying`. Стерегут `tests/status-picker.test.cjs` и
    `tests/test_status_field_markup.php` (связь id шаблона и модуля).
  - **Движение строк колонки** (с 06.12.2026) — `sidebar-motion.js`, приём
    FLIP: перерисовка остаётся прежней и мгновенной, а
    `DashboardSidebarMotion.around(root, fn)` меряет части колонки до и после
    `fn()` и доигрывает путь (`element.animate`, `fill: 'backwards'`, конца
    никто не ждёт; тающие копии `.sb-ghost` в `#sbScroll` убирает таймер).
    Части узнаются по ключу: `p:<статус>` — копия в «Закреплённых»,
    `r:<статус>` — строка списка, `f:<id>` — папка, `s:pinned`/`s:statuses`
    — разделы (только едут), `h:pinned` — заголовок. Через `withMotion()`
    идут `renderPinned()` и `setOpen()` в `sidebar.js`, `relayout()` и
    `setAllOpen()` в `sidebar-folders.js`; вложенные вызовы движение не
    дублируют. Повторная перерисовка без изменений раскладки (ответ сервера
    после правки папок) идущее движение не трогает — см. `signature()`.
    «Меньше движения» и `body.dashboard-perf-light` модуль проверяет сам.
    Новое место, которое переставляет строки колонки, — тоже через
    `withMotion()`, иначе оно будет «прыгать». Стерегут
    `tests/sidebar-motion.test.cjs` и `tests/test_sidebar_motion_wiring.php`.
  - Числа на главной пишутся по-русски — разряды через неразрывный пробел:
    на сервере `format_count()` из `includes/Utils.php` (не `number_format()`,
    тот ставит запятую), в JS — `formatCount()` в `status-filter.js` и
    `sidebar.js`, `countLabel()` в `status-picker.js`. Правило одно, потому что
    JS переписывает числа, нарисованные сервером, после каждого обновления.
  - Тема: в `dashboard-theme` всегда конкретная тема (`light`/`dark`) — её
    читают загрузочные скрипты девяти страниц, не знающих про режим. Режим
    «как в системе» — отдельный ключ `dashboard-theme-mode`
    (`light|dark|auto`). Скрипт в `<head>` главной, избранного и корзины
    повторяет `resolveMode()`/`themeFor()` из `theme-toggle.js` и ставит
    `data-theme-mode` на `<html>` — по нему CSS двигает ползунок до JS.
    Совпадение стережёт `tests/theme-mode.test.cjs`.
- **Верхняя полоса и плавающая панель выбранных** (шаг 2, с 05.12.2026).
  - Заголовок «где я»: `SidebarModel::viewTitle()` рисует его на сервере,
    `viewTitle()` в `sidebar.js` повторяет то же правило и переписывает
    `#viewTitle`/`#viewCaption` после каждого обновления таблицы (числа — из
    последнего `update()`, иначе из колонки). Учитываются только статусы и
    «Без статуса», остальные фильтры — нет. Рядом в шаблоне остались старые
    «Аккаунты / Рабочее пространство» (`.wt-default`) — их видно ниже 1200px.
  - Кнопки обёрнуты в `.toolbar-capsule` и `.toolbar-history`. Ниже 1200px у
    обёрток `display: contents` — кнопки раскладываются как прямые дети ряда,
    ровно как до шага 2 (замер на 1199/768/375: позиции кнопок не сдвинулись).
    id и обработчики не менялись — включение/выключение по выбору в
    `dashboard-selection.js` работает как было.
  - Панель выбранных — тот же `.toolbar-row--selection`; от 1200px она
    `position: fixed` внизу по центру рабочей области и выезжает по классу
    `body.has-selection` (его ставит `dashboard-selection.js`, той же меткой
    пользуется телефонная панель из `core-touch.css`). Новой логики выбора нет.
  - **Раскрытый выпадающий список панель не закрывает.** Списки фильтров
    лежат в `#filtersBody` с `contain: layout` — это свой слой, и любой
    z-index списка внутри него ниже панели (1035 на телефоне, 1030 от
    1200px). Поэтому уступает панель: `modules/selection-dock.js` ставит
    ей `is-yielding`, пока хоть один `.dropdown-menu.show` лежит на ней,
    и снимает, когда закрыты все. Уход — тот же, что без выбора (правила
    рядом с `body.has-selection` в `core-touch.css` и `core-mac.css`).
    Место меряется следующей задачей после `shown.bs.dropdown` и ещё раз
    по `animationend`: Popper ставит список микрозадачей позже, а
    «выпрыгивание» меняет размер. От 768 до 1199px панель — обычный ряд,
    модуль её не трогает. Стерегут `tests/selection-dock.test.cjs` и
    `tests/test_toolbar_dock.php`.
  - **На телефоне списки фильтров не уходят под нижние вкладки.** Полоса
    разделов (`.workspace-header > .workspace-nav`) закреплена внизу, а
    Popper знает только край экрана. Высоту под место до вкладок считает
    `DashboardStatusFilter.fitBelow(toggle, menu, preferred, min)`:
    «Статус» зовёт её сам (с выключенным переворотом), остальные списки
    внутри `.filters-modern` — `modules/filter-menu-fit.js` в
    `shown.bs.dropdown` (список уже виден и измерим, а Popper ставит его
    следующей микрозадачей — то есть по новой высоте и прокрутке).
    `preferred` — меньшее из своей высоты списка и потолка из стилей,
    `min` — 220px; после `hidden.bs.dropdown` высота из `style` прежняя.
    Новый выпадающий список в фильтрах подхватывается сам.
  - Кнопка «Наверх» (`#scrollToTop`, fixed справа внизу) уходит так же,
    как панель, — тем же `selection-dock.js`, класс `is-yielding`, правило
    `.scroll-to-top.show.is-yielding` во встроенных стилях
    `templates/dashboard.php`. Её место меряется и пока она спрятана: она
    появляется по прокрутке, а прокрутку делает и сама подгонка списка.
  - Сдвиг `translate(-50%)` у панели — только внутри медиа «от 1200px»,
    включая правило для «уменьшить движение»: ниже панель живёт по
    другим правилам, и сдвиг уводил её на полширины за край (было до
    08.12.2026).
  - **Грабли: у `.toolbar` в `core-base.css` был `z-index: 5` — свой слой.**
    Всё внутри, даже fixed с `z-index: 1030`, рисовалось не выше 5, а блок
    фильтров стоит на 15 — панель пряталась под фильтрами (и на телефоне с
    26.09.2026). На главной слой снят (`html.mac-ui .toolbar { z-index: auto }`);
    больше внутри `.toolbar` никто z-index не задаёт. Новый элемент с
    z-index в полосе — проверь, что он не вылезет поверх открытых списков
    фильтров.
  - Стерегут `tests/test_toolbar_dock.php` (группы, порядок, id, правила
    вида), `tests/test_sidebar_model.php` и `tests/sidebar.test.cjs`
    (заголовок), `tests/test_sidebar_markup.php` (связка шаблона и модуля).
- **Колонка шторкой уже 1200px** (шаг 3, с 05.12.2026).
  - Кнопка `#sbOpenBtn` — первой в `partials/dashboard/header.php`, классы
    `header-action-btn sb-open` (размер под палец — от первого, из
    `core-touch.css`). Затемнение `#sbScrim` — сразу после `</aside>` в
    `partials/dashboard/sidebar.php`.
  - Вид — раздел 5а `core-mac.css`: та же `.sb`, но `transform` за левый
    край и `visibility: hidden` (вне Tab и чтения с экрана); открытость —
    класс `sb-drawer-open` на `<html>`. Слой 1046: выше нижней панели
    вкладок (1040), ниже окон Bootstrap (1055). Размеров кнопки в
    `core-mac.css` нет — их запрещает `test_mobile_touch_layer.php` вне
    правил колонки (`.sb*`).
  - Поведение — раздел «Шторка» в `modules/sidebar.js`: открытая шторка —
    окно (`role="dialog"`, `aria-modal`), Tab по кругу внутри, Esc и
    затемнение закрывают с возвратом фокуса, выбор статуса закрывает и
    прокручивает к `.toolbar` (если таблица не на виду). При расширении
    окна до 1200px шторка закрывается сама (`matchMedia`). Наружу —
    `DashboardSidebar.openDrawer/closeDrawer`.
  - Стережёт `tests/test_sidebar_drawer.php`; поведение проверено на стенде
    (1024, 375, клавиатура, тёмная тема).
- **Страницы без колонки** (с 06.12.2026): вход (`login.php`), страница
  аккаунта (`view.php`), история изменений (`history.php`), журнал действий
  (`admin_logs.php`), поиск дублей (`admin_duplicates.php`), связки
  (`bundles.php`), системный журнал и история действий (`log.php`), журнал
  выгрузок (`export_logs.php`). Тот же материал, что у главной, но без
  колонки со статусами — ей нужны запросы статистики, а эти страницы только
  переоформлялись. `loading.php` не оформлялась: ссылок на неё в панели нет.
  - На `<html>` два класса: `mac-ui` (включает слой главной) и `mac-solo`
    (от 1200px снимает место под колонку: `html.mac-ui.mac-solo body
    { padding-left: 0 }` в разделе 6 `core-mac.css`).
  - Порядок стилей: Bootstrap → общие слои `core-*` → `solo-pages.css` →
    стили страницы → `core-touch.css` → `core-mac.css`. Бандл `core.css`
    здесь НЕ подходит: в нём телефонный слой стоит раньше стилей страницы, а
    в `core-touch.css` есть правила для классов этих страниц
    (`.history-item`, `.login-theme-toggle`, `.period-btn`…), которые обязаны
    идти после них. Слой главной — последним, как в бандле.
  - `assets/css/solo-pages.css` — общий каркас: шапка-стекло `.solo-nav`
    (значок «Кольцо» — `SidebarModel::brandMarkSvg()`), лист `.solo-sheet`,
    плашки `.solo-pill`, «было → стало» `.solo-old` / `.solo-new`, вид
    таблиц, вкладок, страниц и второстепенных кнопок Bootstrap вне окон
    (под `html.mac-solo`). В бандл не входит. Размеры здесь можно: запрет на
    размеры касается только `core-mac.css`.
  - Цвета — только токены `--mac-*`. В `solo-pages.css` и
    `account-view.css` готовых цветов нет вообще, отдельных блоков тёмной
    темы тоже. В самих страницах запрещены зелёный, холодные, фиолетовый и
    розовый готовым цветом и классы Bootstrap со своей подложкой
    (`bg-white`, `text-white`, `btn-outline-light`…).
  - Текст прямо на обоях — только `--mac-ink`. Серый `--mac-ink-2` на тёплом
    пятне обоев внизу слева даёт 4,46:1 (расчёт по токенам), поэтому всё
    второстепенное лежит на листах.
  - Кнопки в шапке оставляют класс `.btn`: по нему телефонный слой даёт цель
    44px. У ссылки-значка `.solo-nav__brand` цель задана в самом
    `solo-pages.css` — класс `.navbar-brand`, по которому её давал телефонный
    слой, из разметки ушёл.
  - Служебные страницы (журналы, дубли, связки) пишут свой `<style>` только
    токенами: готовых цветов и отдельных блоков тёмной темы в них нет
    (в `$pages` теста — `'tokens' => true`). Цвет по смыслу задаётся
    атрибутом, а не готовым значением из PHP: `actionTone()` в
    `admin_logs.php` отдаёт `accent` / `danger` / `plain`, разметка ставит
    `data-tone`, цвет выбирает CSS.
  - Цвет статуса — один на всю панель: `SidebarModel::colorFor()`. Страница
    аккаунта ставит его точке статуса через `--c: var(--st-…)`, как колонка
    главной. Свой расчёт цвета по имени статуса не заводить — разойдётся с
    колонкой.
  - Классы страницы не должны совпадать с классами главной. `.stats-grid`,
    `.stat-card`, `.stat-icon`, `.table-wrapper` описаны в `core-base.css` и
    `core-mac.css` для карточек и таблицы главной; у журнала действий свои
    `.al-stats`, `.al-stat`, `.al-table-wrap` (их же читает
    `refreshLogsInPlace()`).
  - Таблицы: `core-theme.css` красит `.table thead th` и наведение на строку
    через `!important`, поэтому правила каркаса для них тоже с `!important`
    (раздел 5 `solo-pages.css`).
  - Вопрос из скрипта, встроенного в страницу (`admin_duplicates.php`,
    `log.php`): `modules/dialogs.js` подключается ПЕРЕД этим скриптом, стили
    окна — `core-components.css` в `<head>`. Вопрос не вешается на разметку
    (`onclick="return confirm(…)"`): у формы обработчик `submit`, который
    отменяет отправку, спрашивает и при «да» зовёт `form.submit()`. Если
    модуль окон не загрузился, действие не выполняется, а на странице
    появляется скрытая до того плашка «Не удалось показать вопрос».
  - Стережёт `tests/test_solo_pages.php` (новая страница — строка в его
    списке `$pages`), встроенные скрипты и вопросы на кнопках —
    `tests/test_app_dialogs.php`.
- **Колонка в избранном и корзине** (с 05.12.2026, шаг 3б). Тот же партиал
  `sidebar.php` подключают `templates/favorites.php` и `templates/trash.php`
  (класс `mac-ui` на `<html>`, кнопка `#sbOpenBtn` первой в `.page-nav`).
  - Страницу партиал узнаёт по `SCRIPT_NAME` и пишет в `data-page`
    (`index` / `favorites` / `trash`). Вне главной подсветки статусов нет, а
    щелчок по статусу — переход на главную (`homeHref()` в `sidebar.js`:
    адрес «Аккаунтов» колонки, то есть с `?table=`, плюс `status[]=…`).
  - Данные для колонки контроллеры (`favorites.php`, `trash.php`) берут из
    `getStatistics()` БЕЗ фильтра страницы: числа — по всей таблице, как на
    главной. В корзине сбой подсчёта не роняет страницу (колонка пустая,
    `Logger::warning`).
  - Скрипты в шаблоне по порядку: `constants.js` → `modules/status-filter.js`
    (без списка «Статус» работает «голым»: только закреплённые, по
    `DashboardConfig.currentTable`) → `modules/sidebar.js` →
    `list-refresh.js` (после обновления списка зовёт
    `DashboardSidebar.syncCountsFrom()`) → скрипт страницы; `init()` — из
    шаблона, не из `favorites.js` (тот общий с главной и `view.php`).
  - **Таблица страницы — в каждом запросе и каждом переходе.** Сервер берёт
    таблицу только из `?table=`. Шаблоны ставят
    `DashboardConfig.currentTable`, запросы `trash.js` идут через
    `getTableAwareUrl()`, ссылки — через `$pageTableQuery`, формы поиска
    несут скрытое поле `table`, а SQL в точках входа корзины пишет
    `$tableName`, а не голое `accounts`. До 05.12.2026 корзина другой таблицы
    действовала на `accounts` (см. «Проверенные факты» в `CLAUDE.md`).
    Стережёт `tests/test_sidebar_other_pages.php`.
  - Стерегут `tests/test_sidebar_other_pages.php`, `tests/sidebar.test.cjs`
    (`homeHref`), `tests/status-filter.test.cjs` (закреплённые без списка),
    `tests/theme-mode.test.cjs`, `tests/test_format_count.php`.
- **Условие без «WHERE» — только `FilterBuilder::whereBody()`.** Фильтр
  «Только избранные» — подзапрос со своим `WHERE`; замена каждого
  `'WHERE '` на пусто ломала SQL. Стерегут `tests/test_where_body.php` (в
  `includes/` такой замены нет) и `tests/integration_favorites_filter_mysql.php`.

## JavaScript модули

### Порядок загрузки скриптов и бандлы

**Единственный источник правды — `includes/AssetBundles.php`.** Там лежит список
файлов каждого бандла; порядок в списке = порядок выполнения. Раньше этот порядок
жил в разметке двух шаблонов, а описание здесь успело разойтись с кодом (в списке
значилось «`dashboard-init.js` — последним», хотя фактически он грузился седьмым,
до `core/*`). Не переписывай список сюда — смотри манифест.

Что важно знать, не открывая манифест:

- Бандлов три: `core.css` (весь свой CSS, общий для дашборда, избранного и
  корзины), `dashboard.sync.js` (обычные скрипты) и `dashboard.defer.js`
  (скрипты с `defer`). Сколько файлов в каждом — смотри в манифесте: числа,
  записанные здесь, дважды успели устареть (на 05.12.2026 — 30 и 9). Разделение sync/defer обязательное: `defer`-скрипты
  выполняются после всех обычных, свалить их в один бандл — поменять порядок.
- Инлайновые `<script>` (`partials/dashboard/config-script.php` и
  `init-script.php`) остаются на своих местах и выполняются ДО бандлов. Они
  объявляют `window.__DASHBOARD_CONFIG__` и `window.DashboardConfig`, а
  `modules/constants.js` читает `DashboardConfig.activeFiltersCount` в момент
  загрузки: окажись бандл выше инлайна — `ACTIVE_FILTERS_COUNT` молча станет нулём.
- `core/logger.js`, `core/dom-cache.js`, `core/performance.js` идут ПЕРВЫМИ.
  Они объявляют `logger`, `domCache`, `batchUpdater` через top-level `const`, а
  в конкатенации такие объявления попадают в temporal dead zone на весь бандл:
  привычная защита `typeof domCache !== 'undefined'` в файле выше не вернёт
  `'undefined'`, а бросит `Cannot access 'domCache' before initialization` и
  оборвёт весь бандл. Инвариант «объявлено раньше, чем использовано» стережёт
  `tests/test_asset_bundles.php`.
- Модуль, который подписывается на чужой API, обязан грузиться после того, кто
  этот API объявляет (`modules/undo.js` и `favorites.js` подписаны на
  `DashboardRefresh.onAfterRefresh` из `modules/dashboard-refresh.js`).

Как собрать бандлы локально и как их убрать:

```bash
docker run --rm -v "$PWD":/app -w /app php:7.3-cli php tools/build_assets.php
```

```bash
docker run --rm -v "$PWD":/app -w /app php:7.3-cli php tools/build_assets.php --clean
```

Шаблон подключает бандл, только если файл реально существует, иначе отдаёт
исходники по одному. Поэтому локальный стенд работает и без сборки, а на проде
недоехавший бандл не ломает страницу. **Грабли:** собранный бандл сам не
пересобирается — поправил JS и не видишь изменений, запусти `--clean` или
пересобери. В проде этого нет: бандлы собираются в GitHub Actions на каждый деплой.

Добавляешь новый JS-файл — добавь его в манифест, а не `<script src>` в шаблон:
`tests/test_asset_bundles.php` падает, если шаблон подключает бандлируемый ассет
мимо `AssetBundles`.

### Телефон и планшет: мобильный слой

Всё «телефонное» живёт в двух файлах, общих для ВСЕХ страниц панели:

- `assets/css/core-touch.css` — подключается последним: на дашборде, в
  избранном и корзине — последним файлом бандла `core.css` (после него —
  только `core-mac.css`, материал главной; размеров он не трогает), на остальных
  страницах — отдельным `<link>` после `<style>` страницы (на страницах без
  колонки следом за ним идёт ещё `core-mac.css`). Правила про палец (цели 44×44, шрифт полей 16px, реакция на
  нажатие) — только под `@media (pointer: coarse)`; правила раскладки (окна-
  шторки снизу, нижняя панель вкладок, панель выбранных строк, закреплённый
  номер в таблице) — только под `max-width ≤ 767/575px`. Поэтому мышь на
  мониторе этих правил не видит ни на какой ширине.
- `assets/js/mobile-touch.js` — жест «смахнуть окно вниз», нажатие по всей
  ячейке с галочкой (кроме главной таблицы, где строка и так отмечается по
  щелчку) и класс `body.kb-open`, пока открыта экранная клавиатура.

Что нужно помнить при правках:

- Новая страница с целым HTML-документом: `viewport-fit=cover` в meta
  viewport и `<link>` на `core-touch.css` перед `</head>`. Есть окна — ещё
  `<script src="assets/js/mobile-touch.js" defer>`.
- Высота «на весь экран» — `100vh` и сразу строкой ниже `100dvh`.
- Числовое поле — `type="number" inputmode="numeric"`.
- Панель действий с выбранными строками на телефоне появляется по классу
  `body.has-selection`; его ставят `dashboard-selection.js` и `trash.js`.
- Инварианты стережёт `tests/test_mobile_touch_layer.php`, в том числе «ни
  одного 44px вне медиа-условия» — такое правило изменило бы вид на компьютере.

### Обновление таблицы: подписка, а не обёртка

Нужно что-то сделать после обновления данных — подписывайся, не оборачивай
глобальную функцию:

```js
window.DashboardRefresh.onAfterRefresh((info) => {
  // вызывается и при успехе, и при ошибке обновления;
  // падение обработчика логируется и не мешает остальным.
  // info.applied — данные ЭТОГО запроса легли на экран (false при ошибке и
  // при отмене более свежим запросом); info.search — параметры, с которыми
  // запрос ушёл (адрес к этому моменту мог уже смениться).
});
```

Так, например, `modules/status-filter.js` пишет «Недавние» статусы — только
при `info.applied`. Второй механизм «данные обновились» (своё событие,
обёртку) не заводите.

Раньше модули переопределяли `window.refreshDashboardData` своей обёрткой —
цепочка зависела от порядка загрузки, а одна из обёрток глотала `AbortError`
всей цепочки. Так больше не делаем.

**Применение данных к DOM не откладывайте до кадра.** Всё, что показывает
пользователю пришедшие с сервера данные — `tableModule.updateRows()`,
`renderActiveFiltersFromUrl()`, снятие прелоадера — вызывается в
`refreshDashboardData` синхронно. `requestAnimationFrame` тут не «оптимизация с
нулевой ценой»: кадр браузер выдаёт не всегда (скрытая вкладка, перекрытое окно,
дросселяция рендера), и без кадра колбэк не вызывается ВООБЩЕ — обновление
теряется целиком, а прелоадер висит поверх таблицы. Ровно на этом стоял баг
«крестик на chip сменил URL, а таблица старая». В rAF оставлен только
layout-догон (`tableLayoutManager.refresh()`, виртуализация, sticky-скроллбар):
он читает геометрию, и его пропуск без кадра безвреден — смотреть всё равно
некому. Инвариант стережёт `tests/test_filter_chip_refresh.php`.

**Обновление идёт в два запроса (с 15.11.2026).** Сначала `refresh.php?light=1`
— строки, число найденного, пагинация; по нему снимается «Загрузка данных…» и
резолвится промис `refreshDashboardData()`. Затем, не задерживая таблицу,
`refresh.php?stats_only=1` с тем же фильтром — карточки «Всего»/статусов и
числа в списках статусов (`applyStatsToDom`); пока он идёт, у `#statsRow`
стоит `aria-busy="true"`. Новое обновление отменяет недогруженные счётчики
прошлого. `refreshDashboardData({light: true})` второй запрос не делает.
Зачем: после своей правки сервер пересчитывает счётчики по всей базе, и на
рабочей панели это 1,1–1,3 с против 0,3 с без пересчёта — таблица ждала
карточки. Стережёт `tests/refresh-two-phase.test.cjs`.

**Строки из `refresh.php` несут длинные значения только началом** (200 знаков,
`includes/RefreshRowsClipper.php`), а у строки есть список `_clipped`. Полное
значение берите только через `CellValues.getFor()` (`cell-actions.js`): для
обрезанного поля `tableModule.getRowValue()` отвечает `null`, и значение идёт
с `field_value.php`. Не читайте `tableModule.rowsById` напрямую ради полного
значения — получите обрезок. Логин, почта, пароли, ссылка и статус не
обрезаются никогда (их таблица показывает целиком). Стережёт
`tests/test_refresh_rows_clip.php`.

### Одно действие — одно сообщение (`modules/undo.js`, с 07.12.2026)

Журнал отмен после каждого обновления таблицы смотрит, не появилось ли новое
отменяемое действие, и предлагает его отменить («Можно отменить: …» с
кнопкой). Если окно, которое сделало действие, тоже скажет о нём своим
`showToast`, человек получит ДВА сообщения об одном и том же — так было после
смены статуса, переноса, правки поля и удаления до 07.12.2026. Поэтому:

```js
// Итог — всплывающим сообщением: кнопка «Отменить» в нём же,
// второго «Можно отменить» не будет
window.UndoManager.notify('Статус «sold»: изменено 3', 'success');

// Итог — строкой внутри своего окна: журнал отмен о действии промолчит
window.UndoManager.claim();
```

Звать после успешного ответа сервера и до `refreshDashboardData()`.
Предупреждение действует на одно следующее новое действие и не дольше двух
минут — правку из другой вкладки или внешней программы журнал по-прежнему
предлагает отменить сам. В `dashboard-modals.js` для этого есть
`announceDone(текст, дошло_до_базы)`. Новым считается только действие с
номером БОЛЬШЕ прежнего: после отмены последним становится прежнее действие,
и раньше журнал предлагал отменить и его. Стережёт
`tests/one-message-per-action.test.cjs`.

Окно, которое показывает итог у себя, не дублирует его всплывающим
сообщением. Окно проверки на валидность пишет итог переноса и удаления
строкой в окне, ошибки ввода — строкой под полем.

### Таблица аккаунтов: что делает её тяжёлой (с 07.12.2026)

Таблица — самый тяжёлый кусок главной: на проде 176 колонок, до 200 строк.
Три правила, нарушение каждого стоило заметных тормозов (замеры — в
CLAUDE.md, «Скорость таблицы при отметке и переносе»):

1. **Скрытых колонок в строках нет.** Строки, которые рисует
   `table-module.js`, берут набор у `getHiddenColumns()`
   (`columns-cards-settings.js`, источник — галочки окна настроек), строки
   с сервера чистит `syncTableColumns()` одним проходом. Заголовки `th`
   остаются все и прячутся стилем. Нужна ячейка колонки, которая может
   быть скрыта, — проверяйте на `null`: её нет в DOM, а не «невидима».
   Показали колонку, которой нет в строках, — `tableModule.redraw()` из
   последнего ответа, иначе один `refreshDashboardData()`. Стережёт
   `tests/table-hidden-columns.test.cjs`.
2. **Внутри `#accountsTable tbody` ничего не плавает.** Любой CSS-переход
   внутри таблицы перерисовывает её целиком на каждом кадре; правило
   `transition: none !important` в `core-tables.css` гасит все. Анимации
   (`fa-spin` при сохранении) не тронуты. Хотите движение в строке — только
   `transform`/`opacity` на отдельном слое и с замером. Стережёт
   `tests/table-no-transitions.test.cjs`.
3. **Закреплённые ячейки — только у строк рядом с экраном.** Галочка,
   «Открыть» и (на телефоне) номер залипают через `position: sticky`, а
   каждая такая ячейка — отдельный слой. `modules/table-pinned-rows.js`
   ставит `is-far` строкам дальше 1000px от экрана И от края рамки таблицы
   (`rootMargin` + `scrollMargin` у IntersectionObserver), CSS снимает с них
   залипание. Без `scrollMargin` модуль молчит. Новая залипающая ячейка —
   добавьте её в правило `tr.is-far` в `core-tables.css`. Стережёт
   `tests/table-pinned-rows.test.cjs`.
4. **Во время прокрутки строки не реагируют на наведение.** Мышь стоит,
   таблица едет под ней — без этого на каждый щелчок колеса подсвечивалась
   следующая строка и в её ячейку переезжала панелька кнопок, причём с
   опозданием на кадр-другой: это выглядело как мерцание под курсором.
   `modules/scroll-calm.js` на время прокрутки (и 200 мс после, или до
   первого настоящего движения мыши) ставит на таблицу `is-scrolling` и
   шлёт событие `dashboard:scrollcalm`; `cell-actions.js` по нему убирает
   панельку, а потом ставит её в ячейку под курсором. Новое правило
   подсветки строки при наведении пишите с условием на таблице:
   `.ac-table:where(:not(.is-scrolling)) tbody tr:hover …` — `:where()` не
   добавляет силы, порядок правил прежний. Правая часть такого правила —
   строка или ячейка с классом, но не голое `td`: тогда браузер на каждое
   включение режима перепроверяет все ~10 000 ячеек (17–19 мс вместо
   ~4 мс). `pointer-events: none` на таблицу не ставить — 49–65 мс на
   переключение и пропавший щелчок сразу после прокрутки. На устройствах
   без мышки (`hover: none`) модуль не включается. Стерегут
   `tests/scroll-calm.test.cjs` и `tests/test_scroll_calm_wiring.php`.

Выбор строк (`dashboard-selection.js`) ищет галочки только в `tbody`
таблицы и кнопки — по одной через `getElementById`; поиск по всему
документу на каждый щелчок не возвращайте (`tests/selection-hot-path.test.cjs`).
Полоска-таймер тоста сжимается `transform: scaleX`, а не `width`
(`tests/toast-progress.test.cjs`).

Не вешайте полноэкранные слои на псевдоэлементы `<body>` (и `<html>`).
`<body>` правят часто — первая отметка (`has-selection`), любое окно
Bootstrap (`modal-open`, `overflow: hidden`), отступ под панель
выбранных, — и каждая правка перерисовывала обои с `body::before/::after`
во весь экран вместе со стеклом: ~0,2 с на проде. Обои — элемент
`<div class="mac-wall" aria-hidden="true"></div>` первым в `<body>`; новая
страница в материале главной обязана его иметь
(`tests/test_mac_wall_layer.php`).

`assets/vendor/bootstrap/bootstrap.bundle.min.js` — **не оригинал**:
обработчик делегирования событий Bootstrap поправлен, чтобы не делать
`querySelectorAll` по всей странице на каждый щелчок и клавишу (14–18 мс на
щелчок на проде). Пояснение — в шапке файла. Обновляете Bootstrap —
повторите правку: без неё упадёт `tests/bootstrap-delegation.test.cjs`.
Файл подключается с `?v=<?= ASSETS_VERSION ?>`, как и свои ассеты.

Мерить — не на глаз: трасса Chromium (`UpdateLayoutTree`, `Layout`, `Paint`,
`Layerize`) по одному и тому же сценарию до и после, минимум два прогона.
Перерисовку стекла и растр безголовый браузер не показывает — их мерить в
настоящем браузере (время до второго `requestAnimationFrame`).

### Движение в окнах (`modules/window-motion.js`, с 06.12.2026)

`DashboardWindowMotion.init()` вешает слежку на каждое открытое окно Bootstrap
(`shown.bs.modal` → наблюдение, `hide.bs.modal` → снятие):

- блок, ставший видимым (снят `hidden`/`d-none`, добавлен узел), раскрывается
  по высоте вместе с отступами и рамкой; содержимое, выросшее посреди
  раскрытия, перецеливает анимацию, а не прыгает в её конце;
- изменение высоты листа окна (`.modal-content`) доводится плавно.

Конечное состояние ставится сразу, анимация только «доигрывает» к нему
(`fill: 'backwards'`), поэтому ни один код не ждёт её конца. Метки в разметке:
`data-motion-swap` — шаг, который сменяет другой шаг на том же месте (панели
окна проверки), его не раскрывать; `data-motion-skip` — не трогать ничего
внутри. Строки длинных списков не раскрываются, больше 4 блоков за раз — тоже.
`calm()` сам учитывает «Уменьшить движение» и облегчённый режим. Чистая логика
— `DashboardWindowMotion.logic`, тест — `tests/window-motion.test.cjs`.

Стекло окна лежит на `.modal-content::before`, а не на самом листе:
`backdrop-filter` делает элемент точкой отсчёта для fixed-потомков. И у
`.modal` больше нет прозрачности при открытии — предок с `opacity < 1`
отрезает `backdrop-filter` от страницы, размытие пропадает до конца анимации.
Проявляются лист и его дети; задержку закрытия для Bootstrap держит
`transition: visibility 0s linear .2s` у `.modal.fade` (на телефоне — `.28s`,
столько едет вниз шторка).

**Блок «Активные фильтры»** показывает и прячет только
`setActiveFiltersShown(section, shown)` в `filters-modern.js`: по умолчанию
блок `display: none`, класс `has-filters` его включает. Сообщения об ошибке
обновления пишутся в `#resultsFeedback` под блоком (класс `is-error`), а не в
подпись блока — раньше ошибка стирала надпись «Активные фильтры».

### Значки с движением (`includes/AnimatedIcons.php`, с 06.12.2026)

`AnimatedIcons::html('refresh')` отдаёт `<i class="ai ai-refresh"><svg>…</svg></i>`.
Рисунки взяты из набора Lucide Animated (21st.dev, github.com/pqoqubbw/icons,
MIT): там это React-компоненты с библиотекой motion, у нас — те же пути SVG,
а движение переписано на CSS (`assets/css/animated-icons.css`).

- **Обёртка `<i>` — нарочно.** Правила кнопок задают размер и цвет значка
  селектором `.btn i` (в узком окне подпись гасится `font-size: 0`, значку
  размер возвращается) — SVG в 1em внутри `<i>` встаёт на место шрифтового
  значка без правки этих правил.
- **Движение запускает наведение или фокус на кнопке-хозяине**, всё оно в
  одном блоке `@media (hover: hover) and (prefers-reduced-motion: no-preference)`.
- **Как добавить значок:** взять пути со страницы значка на 21st.dev или из
  репозитория, положить в `AnimatedIcons::SHAPES` (подвижные части пометить
  классами `ai-*`), описать движение в блоке CSS. Значок-подпись без кнопки —
  в `AnimatedIcons::STILL`. Тест `tests/test_animated_icons.php` проверит,
  что движение есть и что шаблон зовёт существующее имя.
- **Линии, которые «рисуются» или меняют длину,** — с `pathLength="1"` и
  `stroke-dasharray`/`stroke-dashoffset`: CSS не умеет менять `x1/x2` у
  `<line>`, а растягивание `scaleX` раздувает скруглённые концы.
- Кнопку «Сохранённые фильтры» рисует `saved-filters.js` — разметка закладки
  там повторена дословно, совпадение стережёт тест. Кнопку темы
  `theme-toggle.js` не трогает, если в ней `.ai`: луна и солнце лежат в одном
  значке, видимое выбирает CSS.
- **На других страницах** (с 06.12.2026): страница подключает
  `includes/AnimatedIcons.php` сама, а страницы без колонки — ещё и
  `assets/css/animated-icons.css` ссылкой до `core-touch.css`. Кнопки окна
  подробностей журнала действий рисует JS: разметку значков ему отдаёт PHP
  (`MODAL_ICONS` в `admin_logs.php`), своей копии SVG в скрипте нет.

### Кольцо загрузки (`assets/css/ring-loader.css`, с 06.12.2026)

- Разметка одна: `<span class="ring-loader" aria-hidden="true"><i></i><i></i><i></i><i></i></span>`
  (ровно четыре дуги — CSS красит их по `:nth-child`). Размеры —
  `ring-loader--sm` (44px), обычный (56px), `ring-loader--lg` (104px) или
  своя `--rl-size`. Цвет — `currentColor`, по умолчанию акцент главной.
- Экран загрузки страницы: `showPageLoader()` / `hidePageLoader()`;
  `showPageLoader({ backdrop: true })` — только матовый фон, когда своё
  окно ожидания рисует кольцо само (массовый перенос).
- Плашку таблицы по высоте ставит `placeLoadingCard()` в
  `dashboard-refresh.js` — sticky там не работает (см. шапку CSS).
- Стережёт `tests/test_ring_loader.php`.

### Ключевые модули

| Модуль | Назначение |
|--------|------------|
| `dashboard-main.js` | Координация инициализации модулей |
| `dashboard-selection.js` | Выбор строк, selectedIds, selectAll |
| `selection-dock.js` | Панель выбранных и кнопка «Наверх» (`#scrollToTop`) уходят, пока раскрытый выпадающий список лежит на них (`is-yielding`) |
| `dashboard-filters.js` | Фильтры, слайдеры pharma/friends |
| `status-filter.js` | Список статусов: закреплённые/недавние (localStorage по таблице), «только этот» по щелчку на названии, поиск с раскладкой и транслитом, «Все»/«Очистить», подпись кнопки, счётчики. Единственный владелец списка — не добавляйте ему обработчиков в другие файлы. Чистая логика — `DashboardStatusFilter.logic`, тесты — `tests/status-filter.test.cjs` |
| `filter-menu-fit.js` | На телефоне остальные списки фильтров (кроме «Статуса») кончаются над нижними вкладками: высоту и прокрутку страницы считает `DashboardStatusFilter.fitBelow()` — то же правило, что у «Статуса» (`menuFit`), своей копии расчёта нет. На компьютере не делает ничего. Тесты — `tests/filter-menu-fit.test.cjs` |
| `sidebar.js` | Боковая колонка главной (≥1200px): статусы, закреплённые, тема. Своего фильтра нет — всё через `DashboardStatusFilter` |
| `window-motion.js` | Плавное раскрытие блоков и рост окон Bootstrap — см. «Движение в окнах» |
| `dashboard-refresh.js` | refreshDashboardData, collectRefreshParams, setTableLoadingState |
| `dashboard-stats.js` | Скрытие/показ карточек статистики |
| `table-module.js` | Виртуализация, рендеринг строк (только видимые колонки), `redraw()` из последнего ответа |
| `table-pinned-rows.js` | `is-far` у строк далеко от экрана — снимает с них залипающие ячейки (см. «Таблица аккаунтов: что делает её тяжёлой») |
| `scroll-calm.js` | `is-scrolling` на таблице во время прокрутки — строки под мышкой не подсвечиваются, панелька кнопок не прыгает (там же) |
| `touch-gestures.js` | Свайп влево по карточке статистики (мобильные) |
| `dom-cache.js` | Кеширование DOM-элементов |
| `performance.js` | debounce, batchDOM, BatchUpdater |
| `logger.js` | Логирование (вместо console) |

### Страница аккаунта (`view.php`)

Какое поле в какой раздел — решает чистый класс `includes/AccountViewLayout.php`
(без HTML и БД): `build($row)` раскладывает строку по двум колонкам, сводит
`*_fan_page_N`/`*_bm_N` в таблицы и помечает пустые поля. Новая колонка базы,
которой нет в его списках, сама попадёт в раздел «Прочее» — добавьте её в
нужный раздел с русской подписью. Скрипт страницы — `assets/js/account-view.js`
(копирование, код 2FA по RFC 6238 через `crypto.subtle`, показ пустых),
стили — `assets/css/account-view.css`. Данные скрипту отдаются через
`<script type="application/json" id="accountViewData">` с `JSON_HEX_TAG`.
Стерегут `tests/test_account_view_layout.php` (ни одна колонка не теряется и не
дублируется) и `tests/account-view.test.cjs` (векторы RFC 6238).

### Чем помечены карточки статистики

Атрибуты у карточек разные, и это стык, на котором уже ломался свайп:

| Откуда карточка | Атрибуты |
|-----------------|----------|
| `templates/partials/dashboard/stats-cards.php` | `data-card="total"`, `data-card="status:<ключ>"` + `data-status="<статус>"`, `data-card="empty_status"` |
| `assets/js/modules/custom-cards.js` (создаёт в рантайме) | `data-card="custom:<ключ>"`, `data-card-type="custom"`, `data-card-key="<ключ>"` |

`data-card-type` есть **только** у кастомных карточек — сервер его не рендерит.
Фильтровать по статусу нужно по `data-status`: в `data-card` лежит ключ,
безопасный для CSS-селектора (всё, кроме `[a-z0-9_]`, схлопнуто в `_`), а не имя
статуса. Стык стережёт `tests/test_card_swipe_contract.php`.

### Глобальные объекты

- `window.DashboardSelection` — выбор строк
- `window.DashboardFilters` — фильтры, слайдеры
- `window.refreshDashboardData` — обновление данных
- `window.domCache` — кеш DOM
- `window.logger` — логирование

## Настройка окружения

1. Подключение к БД задаётся через форму логина (`login.php` → сессия `db_config`).
   Кроме строки подключения форма требует **пароль панели**
   (`includes/PanelPassword.php`). Его bcrypt-хэш лежит в `.panel_password.php`
   в корне (в `.gitignore`; на проде пишется деплоем из секрета
   `PANEL_PASSWORD_HASH`). Для локального стенда файл создаётся руками:
   `printf '%s' 'пароль' | php tools/panel_password.php hash`, затем
   `PANEL_PASSWORD_HASH='<хэш>' php tools/panel_password.php write`. Без файла
   вход закрыт всем — это намеренно.
   `isAuthenticated()` сверяет отпечаток пароля в сессии с текущим, поэтому
   смена пароля = выход всех; `forgetStaleAuthentication()` на странице
   логина стирает из такой сессии строку подключения.
2. `DEBUG` в `config.php` — включение отладочных логов.
3. `php tools/migrations/apply_indexes_safe.php` — применение индексов БД.

## Добавление новой фичи

1. **Backend:** Используйте `AccountsService`, `FilterBuilder`, `Database::getInstance()`.
2. **Frontend:** Создайте модуль в `assets/js/modules/` или используйте `dashboard-main.js` для координации.
3. **API:** Добавьте маршрут в `api/routes/<resource>.php` (роутер — `api/index.php`).
4. **Логирование:** Используйте `logger.debug/warn/error` вместо `console.log`.
5. **Долгая операция (массовая правка, выгрузка, импорт):** сразу после
   `requireAuth()` + `checkSessionTimeout()` (+ `checkRateLimit()`) вызовите
   `SessionManager::releaseLock()` (для чтения — `releaseLock(false)`). Иначе
   PHP держит файл сессии запертым до конца запроса, и все остальные вкладки
   панели в этом браузере «просто грузятся». После этого запись в `$_SESSION`
   не сохраняется; отметку «сам менял данные» дописывает `json_response()`.
6. **Запрос по списку id:** не больше `Config::ID_LIST_CHUNK` (500) id в одном
   `WHERE id IN (...)`. В репозитории для этого есть `executeForIdChunks()` и
   `selectIdsInChunks()` (`includes/repositories/AccountsRepoIdChunksTrait.php`):
   список в 1000 id на проде уводил запрос в полный проход по таблице.

### Добавление фильтра дашборда

Один фильтр живёт в **восьми** файлах, и пропуск любого из них даёт тихий баг
(фильтр «работает», но экспорт с ним одним отдаёт 400, или кнопка «Сбросить
все» его не сбрасывает). Полный список мест — на примере `has_passkey` и
`phone_removed`:

| Файл | Что добавить |
|------|--------------|
| `includes/RequestHandler.php` | параметр в `$allowedFilters` и в счётчик `countActiveFilters()` |
| `includes/services/AccountsServiceFiltersTrait.php` | вызов нужного метода `FilterBuilder` |
| `includes/DashboardController.php` | `get_param()` и передача значения в шаблон (для многозначного фильтра — `get_param_array()` и запись ключа в `RequestHandler::$multiValueFilters`) |
| `templates/partials/dashboard/filters.php` | контрол в форме + chip активного фильтра (с `data-filter`, БЕЗ inline `onclick`) |
| `templates/dashboard.php` | поле в модалке кастомной карточки |
| `assets/js/filters-modern.js` | chip, `case` в `removeFilterChip()`, `ALL_FILTER_PARAMS`, `QUICK_FILTER_PARAMS` (только чекбоксы), синхронизация в `syncFormFromUrl()` |
| `assets/js/modules/custom-cards.js` | сбор из модалки, подпись карточки, data-атрибут |
| `assets/js/modules/touch-gestures.js` | перенос фильтра карточки в URL |
| `export.php` | `$otherFilterKeys` — иначе экспорт «только по этому фильтру» блокируется как «без фильтров» |

Правила, которые стоили отладки:

- **Значения — строки, а не `1`/`0`.** Маппинг в трейте построен на `!empty()`,
  и `'0'` в нём читается как «фильтр выключен». Для трёхпозиционных фильтров
  используйте `'yes'`/`'no'` (см. `FilterBuilder::addPresenceFilter()`).
- **Колонка может отсутствовать.** Часть колонок есть на проде, но их нет в
  эталоне `DatabaseSchemaManager::getRequiredSchema()`. Контрол в шаблоне
  закрывайте `isset($ALL_COLUMNS['имя'])`, а условие в `FilterBuilder` —
  проверкой `columnsList`, иначе стенд на эталонной схеме упадёт.
- **Select нужно синхронизировать вручную** в `syncFormFromUrl()`: крестик на
  chip и «Сбросить все» правят URL напрямую, минуя форму. Чекбоксы за счёт
  `QUICK_FILTER_PARAMS` синхронизируются сами, select — нет.
- **Крестику chip не нужен inline `onclick`.** Клики по `.filter-chip-remove`
  ловит делегированный обработчик в `filters-modern.js`, он берёт фильтр из
  `data-filter` (статус — из `data-status-value`). Достаточно отдать чипу
  правильный `data-filter`. `onclick` в разметке даст ВТОРОЙ вызов
  `removeFilterChip()` на тот же клик: два запроса `refresh.php`, первый из
  которых сразу отменяется. Стережёт `tests/test_filter_chip_refresh.php`.

Инвентаризацию всех восьми мест стережёт `tests/test_presence_filters.php`.

## Совместимость с PHP

**Прод работает на PHP старее 7.4** (доказано: стрелочная функция `fn() =>`
давала там Parse error). Поэтому:

- не используйте синтаксис новее 7.3 — ни `fn() =>`, ни `??=`, ни
  типизированных свойств, ни `[$a, $b] = ...`;
- то же относится к тестам: тест, который не парсится на 7.3, врёт о
  совместимости;
- гейт `lint` линтует на 7.3 и гоняет тесты на 7.3 и 8.2.

Различия версий, на которые уже наступали:
`count()` без аргумента — Warning на 7.x и фатальная ошибка на 8.x;
`fgetcsv/fputcsv` умеют `escape=''` только с 7.4, поэтому `Csv`/`CsvParser`
держат ручные реализации для старых версий.

## Выгрузки CSV

Пишите строки **только** через `Csv::writeRow()` — не через `fputcsv()`.
У `fputcsv` по умолчанию `escape='\'`, и значения с обратными слэшами
(cookies, token, пути) не переживают round-trip. Раньше эта обёртка была
скопирована в двух файлах, а третий писал напрямую и портил выгрузку истории.

`Csv::sanitizeCell()` защищает от формул Excel, но **меняет содержимое ячейки** —
применяйте только там, где выгрузка предназначена человеку, а не для обратного
импорта.

## Полезные ссылки

- [PROJECT_AUDIT.md](PROJECT_AUDIT.md) — аудит безопасности и качества кода
- [DEPLOY.md](DEPLOY.md) — деплой через GitHub Actions / FTP
