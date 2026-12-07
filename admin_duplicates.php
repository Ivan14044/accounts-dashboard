<?php
/**
 * admin_duplicates.php — поиск и удаление существующих дублей в БД.
 *
 * Под старой логикой дедуп шёл только по login → в БД могли накопиться
 * дубли по FB ID (тот же FB-аккаунт под разными логинами). Эта страница:
 *   1. Сканирует все активные аккаунты.
 *   2. Извлекает FB ID-fingerprint (id_soc_account / social_url / c_user
 *      из cookies — см. AccountFingerprint).
 *   3. Группирует аккаунты по совпадающим FB ID через union-find.
 *   4. Показывает группы пользователю; для каждой группы можно выбрать
 *      какой аккаунт оставить (по дефолту — самый старый по created_at).
 *   5. По нажатию "Удалить помеченные" — soft-delete всех неотмеченных
 *      (через AccountsService::deleteAccounts → deleted_at = NOW).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AnimatedIcons.php'; // значки кнопок с движением
require_once __DIR__ . '/includes/AccountsService.php';
require_once __DIR__ . '/includes/AccountFingerprint.php';
require_once __DIR__ . '/includes/Validator.php';
require_once __DIR__ . '/includes/Database.php';
require_once __DIR__ . '/includes/Logger.php';
require_once __DIR__ . '/includes/SidebarModel.php'; // значок «Кольцо» в шапке

requireAuth();
checkSessionTimeout();

function e_html($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/**
 * Тон статуса для цветного бейджа — те же правила, что в основной таблице
 * (templates/partials/table/rows.php::resolveStatusTone).
 *
 * @return string  one of: danger, success, warning, muted
 */
function dup_status_tone(?string $status): string {
    $s = strtolower(trim((string)$status));
    if ($s === '') return 'warning';
    if (preg_match('/(invalid|error|ban|block|fraud|dead|reject|fail)/', $s)) return 'danger';
    if (preg_match('/(new|valid|active|ready|^ok$|success|done)/', $s))      return 'success';
    if (preg_match('/(check|pending|wait|progress|warm|selphi|review)/', $s)) return 'warning';
    return 'muted';
}

$service = new AccountsService($tableName);
$flash = null;

// ───────────── POST: удаление выбранных дублей ─────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        Validator::validateCsrfToken((string)($_POST['csrf'] ?? ''));
    } catch (Throwable $e) {
        http_response_code(403);
        die('CSRF validation failed');
    }

    if (($_POST['action'] ?? '') === 'delete') {
        // $_POST['keep'][groupKey] = id оставляемого аккаунта.
        // $_POST['group_ids'][groupKey] = CSV всех id в группе.
        $keepMap   = is_array($_POST['keep'] ?? null)      ? $_POST['keep']      : [];
        $groupIdsMap = is_array($_POST['group_ids'] ?? null) ? $_POST['group_ids'] : [];

        $toDelete = [];
        foreach ($groupIdsMap as $groupKey => $csvIds) {
            $idsInGroup = array_filter(array_map('intval', explode(',', (string)$csvIds)));
            $keepId     = (int)($keepMap[$groupKey] ?? 0);
            // Безопасность: keepId должен быть в составе группы (чтобы юзер
            // не мог через подделку формы удалить произвольную запись).
            if (!in_array($keepId, $idsInGroup, true)) {
                continue;
            }
            foreach ($idsInGroup as $id) {
                if ($id !== $keepId) {
                    $toDelete[] = $id;
                }
            }
        }
        $toDelete = array_values(array_unique(array_filter($toDelete, function ($x) { return $x > 0; })));

        if (empty($toDelete)) {
            $flash = ['type' => 'info', 'msg' => 'Не выбрано ни одного аккаунта для удаления.'];
        } else {
            try {
                $deleted = $service->deleteAccounts($toDelete);
                Logger::info('ADMIN DUPLICATES: deleted', ['count' => $deleted, 'ids' => $toDelete]);
                $flash = ['type' => 'success', 'msg' => "Удалено $deleted аккаунтов в корзину (восстановимы оттуда)."];
            } catch (Throwable $e) {
                Logger::error('ADMIN DUPLICATES: delete failed', ['error' => $e->getMessage()]);
                $flash = ['type' => 'danger', 'msg' => 'Ошибка удаления: ' . $e->getMessage()];
            }
        }
    }
}

// ───────────── GET: поиск групп дублей ─────────────
//
// Двухпроходная стратегия — на хостинге обычно memory_limit=128M,
// а с 10K аккаунтов × cookies LONGTEXT всё в память сразу не влезает.
//
// Pass 1: streaming через unbuffered query, для каждой строки только
//         извлекаем FB IDs и регистрируем в индексе fbid → [id, id, ...].
//         НЕ храним сами строки — экономим десятки МБ.
// Pass 2: union-find по индексу, выделяем только дубль-кандидатов
//         (id, у которых FB ID разделяется ≥2 аккаунтами).
// Pass 3: для дубль-кандидатов делаем точечный SELECT с display-полями
//         (id, login, created_at, id_soc_account, social_url, c_user).
//
// Memory: на 10K аккаунтов с ~5% дубликатов — пик ≤10MB.

$mysqli = Database::getInstance()->getConnection();
$cookiesTrunc = 1024; // c_user всегда в первых ~200 байт FB-cookies, 1KB — с большим запасом

// ── Pass 1: streaming-обход ВСЕЙ таблицы, только для извлечения FB IDs ──
$fbidToAccounts = [];   // fbId → [account_id, ...]
$accountFbIdsSparse = []; // account_id → [fbId, ...] — заполняется только для дубль-кандидатов в Pass 3

$sql = "SELECT id, login, id_soc_account, social_url, "
     . "SUBSTRING(cookies, 1, $cookiesTrunc) AS cookies "
     . "FROM accounts WHERE deleted_at IS NULL";

$mysqli->real_query($sql);
$stream = $mysqli->use_result(); // unbuffered — не загружает весь result-set в память

if ($stream) {
    while ($row = $stream->fetch_assoc()) {
        $id = (int)$row['id'];
        $fbIds = AccountFingerprint::extractFbIds($row);
        // login сам по себе FB ID? (edge-case)
        $login = trim((string)($row['login'] ?? ''));
        if ($login !== '' && preg_match(AccountFingerprint::FB_ID_PATTERN, $login)) {
            $fbIds[] = $login;
        }
        if (empty($fbIds)) {
            continue; // аккаунт без FB ID не может быть дублем по нашей логике
        }
        $fbIds = array_values(array_unique($fbIds));
        foreach ($fbIds as $fbId) {
            $fbidToAccounts[$fbId][] = $id;
        }
        // Сохраняем fbIds аккаунта только если хоть один из них уже встречался
        // у другого (т.е. потенциальный дубль). Иначе забываем — экономим память.
        // На самом деле проверка "встречался ли" требует знать состояние индекса
        // ПОСЛЕ полного прохода. Поэтому копим всё, но компактно.
        $accountFbIdsSparse[$id] = $fbIds;
    }
    $stream->free();
}

// ── Pass 2: выделяем дубль-кандидатов и группируем через union-find ──
$dupCandidates = [];
foreach ($fbidToAccounts as $fbId => $ids) {
    if (count($ids) < 2) continue;
    foreach ($ids as $id) $dupCandidates[$id] = true;
}

$groups = [];

if (!empty($dupCandidates)) {
    $parent = [];
    foreach (array_keys($dupCandidates) as $id) { $parent[$id] = $id; }

    $find = function (int $x) use (&$parent): int {
        while ($parent[$x] !== $x) {
            $parent[$x] = $parent[$parent[$x]] ?? $parent[$x];
            $x = $parent[$x];
        }
        return $x;
    };
    $union = function (int $a, int $b) use (&$parent, $find): void {
        $ra = $find($a); $rb = $find($b);
        if ($ra !== $rb) { $parent[$ra] = $rb; }
    };

    foreach ($fbidToAccounts as $fbId => $ids) {
        if (count($ids) < 2) continue;
        $first = $ids[0];
        foreach ($ids as $i => $other) {
            if ($i === 0) continue;
            $union($first, $other);
        }
    }

    $rootToIds = [];
    foreach (array_keys($dupCandidates) as $id) {
        $root = $find($id);
        $rootToIds[$root][] = $id;
    }

    // ── Pass 3: догружаем display-данные ТОЛЬКО для дубль-кандидатов ──
    $allDupIds = array_keys($dupCandidates);
    $accounts = []; // id → row
    if (!empty($allDupIds)) {
        $placeholders = implode(',', array_fill(0, count($allDupIds), '?'));
        $sql2 = "SELECT id, login, id_soc_account, social_url, created_at, status, "
              . "SUBSTRING(cookies, 1, $cookiesTrunc) AS cookies "
              . "FROM accounts WHERE id IN ($placeholders)";
        $stmt = $mysqli->prepare($sql2);
        if ($stmt) {
            $stmt->bind_param(str_repeat('i', count($allDupIds)), ...$allDupIds);
            $stmt->execute();
            $r = $stmt->get_result();
            while ($row = $r->fetch_assoc()) {
                $accounts[(int)$row['id']] = $row;
            }
            $stmt->close();
        }
    }

    // Собираем группы для рендера.
    foreach ($rootToIds as $root => $ids) {
        if (count($ids) < 2) continue;
        $fbIdsInGroup = [];
        foreach ($ids as $id) {
            foreach ($accountFbIdsSparse[$id] ?? [] as $fbId) {
                $fbIdsInGroup[$fbId] = true;
            }
        }
        // Сортировка по created_at ASC (старые сверху, дефолт keep = первый).
        usort($ids, function ($a, $b) use ($accounts) {
            $ca = strtotime((string)($accounts[$a]['created_at'] ?? '1970-01-01'));
            $cb = strtotime((string)($accounts[$b]['created_at'] ?? '1970-01-01'));
            if ($ca === $cb) return $a - $b;
            return $ca - $cb;
        });
        $groups[] = [
            'key'     => 'g_' . $root,
            'ids'     => $ids,
            'fb_ids'  => array_keys($fbIdsInGroup),
        ];
    }
    usort($groups, function ($a, $b) { return count($b['ids']) - count($a['ids']); });
} else {
    $accounts = [];
}

// Освобождаем память от тяжёлых структур, которые больше не нужны для рендера.
unset($fbidToAccounts, $accountFbIdsSparse, $dupCandidates, $parent);

$totalDupGroups = count($groups);
$totalDupAccounts = array_sum(array_map(function ($g) { return count($g['ids']); }, $groups));
$totalToDelete   = array_sum(array_map(function ($g) { return count($g['ids']) - 1; }, $groups));

$csrf = getCsrfToken();
?>
<!DOCTYPE html>
<html lang="ru" class="mac-ui mac-solo">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <script>
    (function(){try{var t=localStorage.getItem('dashboard-theme');
      if(!t){t=(window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light';}
      document.documentElement.setAttribute('data-bs-theme',t);}catch(e){}})();
  </script>
  <title>Поиск дублей — Dashboard</title>
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
  <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
  <link href="assets/css/core-base.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <!-- core-components.css — стили своего окна вопроса (.app-dialog) -->
  <link href="assets/css/core-components.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-theme.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-mobile.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-design-v2.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-dark.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <!-- Каркас страниц без колонки: шапка-стекло, листы -->
  <link href="assets/css/solo-pages.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <style>
    /* Дубли — в материале главной (с 06.12.2026). Цвета — только токены
       --mac-*: готовых цветов и отдельного блока тёмной темы здесь нет.
       Раньше «оставить» было зелёным, «удалить» — оранжевым, номер — синим.
       Теперь оставляемая строка — мягкий акцент с полосой слева, удаляемые —
       обычные строки с плашкой «удалить» цвета «опасно». */
    .dup-bar {
      position: sticky; top: 8px; z-index: 10;
      margin-bottom: 14px; padding: 10px 14px; border-radius: 14px;
      background: var(--mac-glass-sheen), var(--mac-glass-bg);
      -webkit-backdrop-filter: var(--mac-blur); backdrop-filter: var(--mac-blur);
      box-shadow: inset 0 1px 0 var(--mac-glass-hi), inset 0 0 0 1px var(--mac-glass-line),
        0 0 0 .5px var(--mac-glass-edge), 0 14px 30px -18px var(--mac-sh), 0 2px 6px var(--mac-sh-2);
    }
    .dup-bar__count { color: var(--mac-ink); font-size: .875rem; }
    .dup-bar__count .dup-danger { color: var(--mac-ink); box-shadow: inset 0 -2px 0 var(--mac-danger); }
    @media (prefers-reduced-transparency: reduce) {
      .dup-bar { -webkit-backdrop-filter: none; backdrop-filter: none; background: var(--mac-surface); }
    }
    .group-card { margin-bottom: 12px; overflow: hidden; }
    .group-head {
      padding: 10px 16px; background: var(--mac-fill-2); border-bottom: 1px solid var(--mac-sep);
      font-weight: 600; font-size: .875rem; color: var(--mac-ink);
      display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap;
    }
    .group-head i { color: var(--mac-ink-2); }
    .group-head .fbids { font-family: var(--font-family-mono, monospace); font-size: .8125rem; font-weight: 500; color: var(--mac-ink-2); word-break: break-all; }
    .acc-row {
      padding: 8px 16px; border-bottom: 1px solid var(--mac-sep);
      display: grid; grid-template-columns: 32px 80px 1.4fr 130px 1.8fr 1.3fr 80px;
      gap: 12px; align-items: center; font-size: .875rem; color: var(--mac-ink); cursor: pointer;
    }
    .acc-row:last-child { border-bottom: none; }
    .acc-row.keep { background: var(--mac-accent-soft); box-shadow: inset 2px 0 0 var(--mac-accent); }
    .acc-row input[type="radio"] { accent-color: var(--mac-accent); }
    .acc-id { font-weight: 700; color: var(--mac-ink); font-variant-numeric: tabular-nums; }
    .acc-login { font-weight: 500; word-break: break-all; }
    .acc-meta { color: var(--mac-ink-2); font-size: .8125rem; word-break: break-all; }
    .badge-keep, .badge-del { font-size: .6875rem; font-weight: 600; padding: 2px 8px; border-radius: 999px; white-space: nowrap; }
    .badge-keep { background: var(--mac-accent); color: var(--mac-accent-ink); }
    .badge-del  { background: var(--mac-danger-soft); color: var(--mac-ink); box-shadow: inset 0 0 0 1px var(--mac-danger-line); }
    /* Статус — нейтральная плашка с точкой: смысл несёт точка, как в таблице главной. */
    .status-pill {
      display: inline-flex; align-items: center; gap: 6px; max-width: 100%;
      padding: 2px 9px; border-radius: 999px; background: var(--mac-fill-2); color: var(--mac-ink);
      font-size: .72rem; font-weight: 600; line-height: 1.4; word-break: break-all;
    }
    .status-pill::before { content: ''; flex: none; width: 6px; height: 6px; border-radius: 50%; background: var(--mac-ink-3); }
    .status-pill[data-tone="success"]::before { background: var(--mac-accent); }
    .status-pill[data-tone="danger"]::before  { background: var(--mac-danger); }
    .status-pill[data-tone="warning"]::before { background: var(--mac-warn); }
    .status-pill.is-empty { color: var(--mac-ink-2); font-style: italic; }

    /* ===== Мобильная адаптация ===== */
    @media (max-width: 768px) {
      .dup-bar { padding: 10px 12px; }
      .group-head { padding: .65rem .85rem; }

      /* 7-колоночный grid → вертикальный стек, радио в углу */
      .acc-row {
        display: block;
        position: relative;
        padding: .85rem 1rem .85rem 2.6rem;
        font-size: .9rem;
      }
      .acc-row > input[type="radio"] {
        position: absolute;
        left: 1rem;
        top: 1rem;
        width: 1.1rem;
        height: 1.1rem;
      }
      .acc-row > div { margin-bottom: .4rem; }
      .acc-row > div:last-child { margin-bottom: 0; }
      .acc-id { font-size: 1rem; }
    }
  </style>
  <!-- Мобильный слой: после стилей страницы (см. шапку файла) -->
  <!-- Значки кнопок с движением (includes/AnimatedIcons.php): до мобильного слоя, как в бандле core.css -->
  <link href="assets/css/animated-icons.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-touch.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <!-- Материал главной (обои, токены --mac-*, окна): последним, как в бандле core.css -->
  <link href="assets/css/core-mac.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
</head>
<body>
<div class="mac-wall" aria-hidden="true"></div>

<header class="solo-nav">
  <a class="solo-nav__brand" href="index.php" title="К таблице аккаунтов" aria-label="К таблице аккаунтов">
    <span class="solo-nav__mark"><?= SidebarModel::brandMarkSvg('dpLogo') ?></span>
  </a>
  <div class="solo-nav__titles">
    <h1 class="solo-nav__title">Поиск и удаление дублей</h1>
  </div>
  <div class="solo-nav__actions">
    <button type="button" id="themeToggle" class="btn btn-sm" title="Тёмная тема" aria-pressed="false" aria-label="Переключить тему"><?= AnimatedIcons::html('theme') ?></button>
    <a href="index.php" class="btn btn-sm"><?= AnimatedIcons::html('arrow-left') ?>К дашборду</a>
  </div>
</header>

<main class="solo-main">
<p class="solo-lead">Аккаунты с одинаковым FB ID (id_soc_account / c_user в cookies / FB ID в social_url)</p>

<?php if ($flash): ?>
  <div class="alert alert-<?= e_html($flash['type']) ?>"><?= e_html($flash['msg']) ?></div>
<?php endif; ?>

<?php if ($totalDupGroups === 0): ?>
  <div class="solo-sheet solo-empty">
    <i class="fas fa-check-circle fa-3x mb-3" aria-hidden="true"></i>
    <h2 class="h5">Дублей не найдено</h2>
    <p class="mb-0">Все аккаунты в БД уникальны по FB ID.</p>
  </div>
<?php else: ?>

  <form method="POST" id="dupForm" data-delete-count="<?= (int)$totalToDelete ?>">
    <input type="hidden" name="csrf" value="<?= e_html($csrf) ?>">
    <input type="hidden" name="action" value="delete">

    <div class="alert alert-danger" id="dupAskFailed" hidden>Не удалось показать вопрос — обновите страницу. Ничего не удалено.</div>
    <div class="dup-bar">
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div class="dup-bar__count">
          <strong><?= $totalDupGroups ?></strong> групп · <strong><?= $totalDupAccounts ?></strong> аккаунтов с дублями · к удалению по умолчанию: <strong class="dup-danger"><?= $totalToDelete ?></strong>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <button type="button" id="keepNewest" class="btn btn-sm btn-outline-secondary" title="В каждой группе оставить самый новый">Оставить новые</button>
          <button type="button" id="keepOldest" class="btn btn-sm btn-outline-secondary" title="В каждой группе оставить самый старый (дефолт)">Оставить старые</button>
          <button type="submit" class="btn btn-sm btn-danger">
            <?= AnimatedIcons::html('trash', 'me-1') ?> Удалить помеченные
          </button>
        </div>
      </div>
    </div>

    <?php foreach ($groups as $group): ?>
      <?php $groupKey = $group['key']; $idsCsv = implode(',', $group['ids']); ?>
      <div class="solo-sheet group-card" data-group="<?= e_html($groupKey) ?>">
        <div class="group-head">
          <div>
            <i class="fas fa-users me-1" aria-hidden="true"></i>
            <?= count($group['ids']) ?> аккаунтов · общий FB ID:
            <span class="fbids"><?= e_html(implode(', ', array_slice($group['fb_ids'], 0, 3))) ?><?= count($group['fb_ids']) > 3 ? ' …' : '' ?></span>
          </div>
        </div>
        <input type="hidden" name="group_ids[<?= e_html($groupKey) ?>]" value="<?= e_html($idsCsv) ?>">

        <?php foreach ($group['ids'] as $i => $accId): $acc = $accounts[$accId]; ?>
          <?php $isDefaultKeep = ($i === 0); // первый = oldest по сортировке выше ?>
          <?php
            $statusRaw = (string)($acc['status'] ?? '');
            $statusTone = dup_status_tone($statusRaw);
            $statusLabel = $statusRaw !== '' ? $statusRaw : 'пустой';
            $statusEmpty = $statusRaw === '';
          ?>
          <label class="acc-row <?= $isDefaultKeep ? 'keep' : 'del' ?>">
            <input type="radio" name="keep[<?= e_html($groupKey) ?>]" value="<?= (int)$accId ?>" <?= $isDefaultKeep ? 'checked' : '' ?> class="keep-radio">
            <div class="acc-id">#<?= (int)$acc['id'] ?></div>
            <div>
              <div class="acc-login"><?= e_html($acc['login'] ?? '') ?></div>
              <div class="acc-meta">создан: <?= e_html($acc['created_at'] ?? '—') ?></div>
            </div>
            <div>
              <span class="status-pill <?= $statusEmpty ? 'is-empty' : '' ?>" data-tone="<?= e_html($statusTone) ?>" title="Статус: <?= e_html($statusLabel) ?>">
                <?= e_html($statusLabel) ?>
              </span>
            </div>
            <div class="acc-meta">
              <?php if (!empty($acc['id_soc_account'])): ?>
                <div><strong>id_soc:</strong> <?= e_html($acc['id_soc_account']) ?></div>
              <?php endif; ?>
              <?php if (!empty($acc['social_url'])): ?>
                <div><strong>url:</strong> <?= e_html($acc['social_url']) ?></div>
              <?php endif; ?>
            </div>
            <div class="acc-meta">
              <?php
                $cUser = !empty($acc['cookies']) ? AccountFingerprint::extractCUserFromCookies($acc['cookies']) : null;
                if ($cUser !== null):
              ?>
                <strong>c_user:</strong> <?= e_html($cUser) ?>
              <?php else: ?>
                <span>— нет c_user в cookies</span>
              <?php endif; ?>
            </div>
            <div>
              <span class="default-badge badge-keep" style="<?= $isDefaultKeep ? '' : 'display:none' ?>">оставить</span>
              <span class="default-badge badge-del"  style="<?= $isDefaultKeep ? 'display:none' : '' ?>">удалить</span>
            </div>
          </label>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>

  </form>

<?php endif; ?>

</main>

<!-- Свои окна вопросов: раньше скрипта страницы, который их зовёт -->
<script src="assets/js/modules/dialogs.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
<script>
// Перерасчёт визуальных подсветок (keep/del) по выбору radio в группе.
function updateGroup(groupCard) {
  const checkedId = groupCard.querySelector('input[type="radio"]:checked')?.value;
  groupCard.querySelectorAll('.acc-row').forEach(row => {
    const radio = row.querySelector('input[type="radio"]');
    const isKeep = radio && radio.value === checkedId;
    row.classList.toggle('keep', isKeep);
    row.classList.toggle('del',  !isKeep);
    const keepBadge = row.querySelector('.badge-keep');
    const delBadge  = row.querySelector('.badge-del');
    if (keepBadge) keepBadge.style.display = isKeep ? '' : 'none';
    if (delBadge)  delBadge.style.display  = isKeep ? 'none' : '';
  });
}

document.querySelectorAll('.keep-radio').forEach(r => {
  r.addEventListener('change', () => updateGroup(r.closest('.group-card')));
});

document.getElementById('keepOldest')?.addEventListener('click', () => {
  document.querySelectorAll('.group-card').forEach(card => {
    const first = card.querySelector('.keep-radio'); // первый — oldest по серверной сортировке
    if (first) { first.checked = true; updateGroup(card); }
  });
});
document.getElementById('keepNewest')?.addEventListener('click', () => {
  document.querySelectorAll('.group-card').forEach(card => {
    const radios = card.querySelectorAll('.keep-radio');
    const last = radios[radios.length - 1];
    if (last) { last.checked = true; updateGroup(card); }
  });
});

// Вопрос перед удалением — своим окном панели, а не системным окошком
// браузера (до 06.12.2026 был confirm() прямо в onclick кнопки). Отправку
// формы перехватываем, спрашиваем и только после «да» отправляем её сами:
// form.submit() события submit не вызывает, второго вопроса не будет.
(function () {
  var form = document.getElementById('dupForm');
  if (!form) return;
  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var dialogs = window.DashboardDialogs;
    if (!dialogs || typeof dialogs.confirm !== 'function') {
      // Модуль окон не загрузился: без вопроса ничего не удаляем.
      var warn = document.getElementById('dupAskFailed');
      if (warn) warn.hidden = false;
      return;
    }
    var count = Number(form.getAttribute('data-delete-count')) || 0;
    dialogs.confirm({
      title: 'Удалить дубли в корзину?',
      message: 'В корзину уйдёт аккаунтов: ' + count + '.\nВ каждой группе останется тот, что отмечен. Из корзины их можно восстановить.',
      confirmText: 'Удалить в корзину',
      danger: true
    }).then(function (yes) {
      if (yes) form.submit();
    });
  });
})();
</script>
<script src="assets/js/theme-toggle.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" defer></script>

</body>
</html>
