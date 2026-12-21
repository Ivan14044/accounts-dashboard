<?php
/**
 * bundles.php — связки «кинг + рекламные кабинеты»: список и выгрузка.
 *
 * ЧТО ТАКОЕ СВЯЗКА. Один главный аккаунт (кинг) и несколько дешёвых авторегов,
 * которые отдали ему права на свои рекламные кабинеты. Собирает их софт
 * фермы; в базу он кладёт две колонки:
 *
 *   `bundle`      — номер связки. Стоит У ВСЕХ её участников, и равен `id`
 *                   главного аккаунта: номер уникален в базе навсегда и сам
 *                   говорит, чья это десятка. Вторая связка того же кинга
 *                   получает хвост: «262-2».
 *   `bundle_ads`  — у кинга перечень кабинетов, которые ему отдали.
 *
 * ЗАЧЕМ ЭТА СТРАНИЦА. Собранную связку надо ОТДАТЬ покупателю одним файлом:
 * вход кинга, входы всех доноров и номера кабинетов. До сих пор такой файл
 * умела отдавать только панель на самой ферме — то есть за ним приходилось
 * лезть на сервер. Здесь то же самое делается из общей панели.
 *
 * ПОЧЕМУ БЕЗ ОБРАЩЕНИЙ К ФЕРМЕ. Всё, что нужно, уже лежит в этой же базе:
 * номер связки, входы аккаунтов и номера кабинетов. Ходить за этим по сети на
 * чужую машину значило бы поставить выгрузку в зависимость от того, включена
 * ли ферма и доступна ли она снаружи.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AnimatedIcons.php'; // значки кнопок с движением
require_once __DIR__ . '/includes/Database.php';
require_once __DIR__ . '/includes/SidebarModel.php'; // значок «Кольцо» в шапке

requireAuth();
checkSessionTimeout();

if (!function_exists('e_html')) {
    function e_html($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

$mysqli = Database::getInstance()->getConnection();

/**
 * Строки одной связки: главный аккаунт первым, доноры под ним.
 *
 * Кинг узнаётся по тому, что номер связки — это его `id` (см. шапку). У формы
 * с хвостом («262-2») сравнение идёт по числовой части, поэтому CAST.
 *
 * @param mysqli $mysqli
 * @param string $bundle Номер связки
 * @return array Список строк аккаунтов
 */
function bundle_rows(mysqli $mysqli, string $bundle): array {
    $sql = "SELECT id, login, password, email, email_password, two_fa, "
         . "first_name, last_name, status, ads_id, bundle, bundle_ads "
         . "FROM accounts WHERE bundle = ? AND deleted_at IS NULL "
         . "ORDER BY (CAST(bundle AS UNSIGNED) <> id), id";
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) return [];
    $stmt->bind_param('s', $bundle);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) { $rows[] = $row; }
    $stmt->close();
    return $rows;
}

/**
 * Одна строка входа — ровно в том виде, в каком её ждёт покупатель.
 */
function bundle_login_line(array $r): string {
    $parts = [(string)($r['login'] ?? ''), (string)($r['password'] ?? '')];
    foreach (['email', 'email_password', 'two_fa'] as $k) {
        if (!empty($r[$k])) { $parts[] = (string)$r[$k]; }
    }
    return implode(':', array_filter($parts, function ($p) { return $p !== ''; }));
}

// ───────────── выгрузка одной связки файлом ─────────────
$download = isset($_GET['download']) ? trim((string)$_GET['download']) : '';
if ($download !== '') {
    // Номер связки — цифры и, возможно, хвост «-2». Всё прочее отсекаем: имя
    // попадает в заголовок файла, и подставлять туда что угодно нельзя.
    if (!preg_match('/^\d{1,20}(-\d{1,3})?$/', $download)) {
        http_response_code(400);
        die('Неверный номер связки');
    }
    $rows = bundle_rows($mysqli, $download);
    if (!$rows) {
        http_response_code(404);
        die('Связки с таким номером нет');
    }
    $king = array_shift($rows);
    $lines = [
        'Связка №' . $download,
        'Кабинетов: ' . count(array_filter($rows, function ($r) {
            return !empty($r['ads_id']);
        })),
        '',
        'ГЛАВНЫЙ (кинг):',
        bundle_login_line($king),
        '',
        'ДОНОРЫ И ИХ КАБИНЕТЫ:',
    ];
    $cabs = [];
    foreach ($rows as $r) {
        $cab = trim((string)($r['ads_id'] ?? ''));
        if ($cab !== '') { $cabs[] = $cab; }
        $lines[] = ($cab !== '' ? 'act_' . $cab . '  ' : '')
                 . bundle_login_line($r);
    }
    $lines[] = '';
    $lines[] = 'Кабинеты одной строкой:';
    $lines[] = implode(', ', $cabs);

    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="svyazka-' . $download . '.txt"');
    header('Cache-Control: no-store');
    echo implode("\n", $lines) . "\n";
    exit;
}

// ───────────── список связок ─────────────
//
// Считаем прямо в базе и по указателю `idx_bundle` (его заводит софт фермы):
// перебирать 185 тысяч строк ради списка из десятка связок незачем.
$bundles = [];
$sql = "SELECT bundle, COUNT(*) AS total, "
     . "SUM(CASE WHEN ads_id IS NOT NULL AND ads_id <> '' THEN 1 ELSE 0 END) AS with_cab, "
     . "MAX(updated_at) AS touched "
     . "FROM accounts WHERE bundle IS NOT NULL AND bundle <> '' "
     . "AND deleted_at IS NULL GROUP BY bundle ORDER BY touched DESC";
if ($res = $mysqli->query($sql)) {
    while ($row = $res->fetch_assoc()) { $bundles[] = $row; }
    $res->free();
}

// Главные аккаунты связок — одним запросом, чтобы показать имя и статус.
$kings = [];
if ($bundles) {
    $ids = [];
    foreach ($bundles as $b) {
        $ids[] = (int)$b['bundle'];   // «262-2» -> 262, это и есть кинг
    }
    $ids = array_values(array_unique(array_filter($ids)));
    if ($ids) {
        $in = implode(',', $ids);
        $sqlK = "SELECT id, first_name, last_name, login, status, bundle, bundle_ads "
              . "FROM accounts WHERE id IN ($in)";
        if ($res = $mysqli->query($sqlK)) {
            while ($row = $res->fetch_assoc()) { $kings[(int)$row['id']] = $row; }
            $res->free();
        }
    }
}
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
  <title>Связки — Dashboard</title>
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
  <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
  <link href="assets/css/core-base.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-theme.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-mobile.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-design-v2.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-dark.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <!-- Каркас страниц без колонки: шапка-стекло, листы -->
  <link href="assets/css/solo-pages.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <style>
    /* Связки — в материале главной (с 06.12.2026). Цвета — только токены
       --mac-*: готовых цветов и отдельного блока тёмной темы здесь нет.
       Раньше номер связки был синим, «полный набор кабинетов» — зелёным. */
    .bundle-card { margin-bottom: 10px; }
    .bundle-head { padding: 14px 18px; display: flex; align-items: center; justify-content: space-between; gap: 12px 16px; flex-wrap: wrap; }
    .bundle-info { overflow-wrap: anywhere; }
    .bundle-num { font-weight: 700; color: var(--mac-ink); letter-spacing: -.01em; }
    .bundle-name { color: var(--mac-ink); }
    .bundle-meta { margin-top: 2px; color: var(--mac-ink-2); font-size: .8125rem; }
    .cab-count { font-weight: 600; }
    /* Полный набор (9 кабинетов и больше) — основным цветом и с точкой акцента */
    .cab-count.full { color: var(--mac-ink); }
    .cab-count.full::before {
      content: ''; display: inline-block; width: 6px; height: 6px; margin-right: 6px;
      border-radius: 50%; background: var(--mac-accent); vertical-align: middle;
    }
  </style>
  <!-- Мобильный слой: после стилей страницы (см. шапку файла) -->
  <!-- Значки кнопок с движением (includes/AnimatedIcons.php): до мобильного слоя, как в бандле core.css -->
  <link href="assets/css/animated-icons.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-touch.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <!-- Материал главной (обои, токены --mac-*): последним, как в бандле core.css -->
  <link href="assets/css/core-mac.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
</head>
<body>
<div class="mac-wall" aria-hidden="true"></div>
  <header class="solo-nav">
    <a class="solo-nav__brand" href="index.php" title="К таблице аккаунтов" aria-label="К таблице аккаунтов">
      <span class="solo-nav__mark"><?= SidebarModel::brandMarkSvg('bnLogo') ?></span>
    </a>
    <div class="solo-nav__titles">
      <h1 class="solo-nav__title">Связки</h1>
      <p class="solo-nav__sub">Кинг и его рекламные кабинеты</p>
    </div>
    <div class="solo-nav__actions">
      <button type="button" id="themeToggle" class="btn btn-sm" title="Тёмная тема" aria-pressed="false" aria-label="Переключить тему">
        <?= AnimatedIcons::html('theme') ?>
      </button>
      <a href="index.php" class="btn btn-sm text-nowrap">
        <?= AnimatedIcons::html('arrow-left') ?>К аккаунтам
      </a>
    </div>
  </header>

  <main class="solo-main solo-main--narrow">
    <?php if (!$bundles): ?>
      <div class="solo-sheet solo-empty">
        <i class="fas fa-link fa-2x mb-3" aria-hidden="true"></i>
        <p>Связок пока нет.</p>
        <p class="mb-0">Они появятся здесь, как только ферма соберёт первую.</p>
      </div>
    <?php else: ?>
      <?php foreach ($bundles as $b):
        $num   = (string)$b['bundle'];
        $king  = $kings[(int)$num] ?? null;
        $cabs  = (int)$b['with_cab'];
        $name  = $king ? trim((string)$king['first_name'] . ' ' . (string)$king['last_name']) : '';
        if ($name === '' && $king) { $name = (string)$king['login']; }
      ?>
        <div class="solo-sheet bundle-card">
          <div class="bundle-head">
            <div class="bundle-info">
              <span class="bundle-num">Связка №<?= e_html($num) ?></span>
              <?php if ($name !== ''): ?>
                <span class="bundle-name ms-2"><?= e_html($name) ?></span>
              <?php endif; ?>
              <div class="bundle-meta">
                <span class="cab-count<?= $cabs >= 9 ? ' full' : '' ?>">
                  кабинетов: <?= $cabs ?>
                </span>
                · аккаунтов в связке: <?= (int)$b['total'] ?>
                <?php if ($king && $king['status'] !== ''): ?>
                  · статус главного: <?= e_html((string)$king['status']) ?>
                <?php endif; ?>
              </div>
            </div>
            <div class="d-flex gap-2">
              <a class="btn btn-sm btn-outline-secondary"
                 href="index.php?q=<?= urlencode($num) ?>">
                <?= AnimatedIcons::html('search', 'me-1') ?>Показать аккаунты
              </a>
              <a class="btn btn-sm btn-primary"
                 href="bundles.php?download=<?= urlencode($num) ?>">
                <?= AnimatedIcons::html('download', 'me-1') ?>Скачать
              </a>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </main>
  <script src="assets/js/theme-toggle.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" defer></script>
</body>
</html>
