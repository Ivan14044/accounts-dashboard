<?php
/**
 * login.php — страница авторизации
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AnimatedIcons.php'; // значки кнопок с движением
require_once __DIR__ . '/includes/Utils.php';
require_once __DIR__ . '/includes/RateLimitMiddleware.php';
require_once __DIR__ . '/includes/SidebarModel.php'; // значок «Кольцо» для шапки формы

// Вход, сделанный до появления пароля панели или под прежним паролем, больше не
// действует — стираем его вместе с сохранённой строкой подключения к БД.
forgetStaleAuthentication();

// Если пользователь уже авторизован, перенаправляем на главную
if (isAuthenticated()) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'];
    $scriptDir = dirname($_SERVER['SCRIPT_NAME']);
    $indexUrl = $protocol . '://' . $host . rtrim($scriptDir, '/') . '/index.php';

    header('Location: ' . $indexUrl);
    exit;
}

$error = '';
$message = '';

// Обработка формы входа
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        require_once __DIR__ . '/includes/RateLimiter.php';
        require_once __DIR__ . '/includes/Config.php';

        // Проверка CSRF-токена
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (!verifyCsrfToken($csrfToken)) {
            $error = 'Недействительный токен безопасности. Обновите страницу и попробуйте снова.';
        }

        if (empty($error) && Config::FEATURE_RATE_LIMITING) {
            $limiter = new RateLimiter();
            $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            $key = 'login_' . $ip;
            $maxAttempts = Config::LOGIN_RATE_LIMIT ?? 5;
            $timeWindow = Config::RATE_LIMIT_WINDOW ?? 60;

            if (!$limiter->checkLimit($key, $maxAttempts, $timeWindow)) {
                $error = 'Слишком много попыток входа. Пожалуйста, подождите несколько секунд перед повторной попыткой.';
            }
        }

        if (empty($error)) {
            $dbConnectionString = trim($_POST['db_connection_string'] ?? '');
            // Без trim: пробел — законная часть пароля. Массив вместо строки — «не введён».
            $panelPassword = isset($_POST['panel_password']) && is_string($_POST['panel_password'])
                ? $_POST['panel_password'] : '';
            $rememberMe = isset($_POST['remember_me']) && $_POST['remember_me'] === '1';
            $panelHash = PanelPassword::loadHash();

            // Пароль панели проверяется ДО подключения к БД: без него панель не
            // должна ни ходить в чужую базу, ни подтверждать, что строка рабочая,
            // ни запускать автомиграцию схемы (её делает testDatabaseConnection).
            if (empty($dbConnectionString)) {
                $error = 'Введите строку подключения к базе данных';
            } elseif ($panelHash === null) {
                $error = 'Вход временно закрыт: на сервере не задан пароль панели.';
                require_once __DIR__ . '/includes/Logger.php';
                Logger::error('AUTH: panel password is not configured', ['file' => PanelPassword::FILE_NAME]);
            } elseif ($panelPassword === '') {
                $error = 'Введите пароль панели';
            } elseif (!PanelPassword::verify($panelPassword, $panelHash)) {
                $error = 'Неверный пароль панели';
                require_once __DIR__ . '/includes/Logger.php';
                // Адрес — чтобы владелец видел, откуда подбирают. За Cloudflare
                // REMOTE_ADDR — адрес его узла, настоящий клиент — в CF-Connecting-IP.
                Logger::warning('AUTH: wrong panel password', [
                    'ip'    => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                    'cf_ip' => substr((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''), 0, 45),
                ]);
            } else {
                if (!function_exists('parseConnectionString')) {
                    $error = 'Ошибка системы: функция parseConnectionString не найдена';
                    require_once __DIR__ . '/includes/Logger.php';
                    Logger::error('parseConnectionString function not found');
                } elseif (!function_exists('testDatabaseConnection')) {
                    $error = 'Ошибка системы: функция testDatabaseConnection не найдена';
                    require_once __DIR__ . '/includes/Logger.php';
                    Logger::error('testDatabaseConnection function not found');
                } else {
                    $dbConfig = parseConnectionString($dbConnectionString);
                    if (!$dbConfig) {
                        $error = 'Неверный формат строки подключения к БД';
                    } else {
                        $testConnection = testDatabaseConnection($dbConfig);
                        if (!$testConnection['success']) {
                            // Весь текст сообщения экранируется при выводе через e().
                            $error = 'Ошибка подключения к БД: ' . $testConnection['error'];
                        } elseif (authenticate($dbConfig, $rememberMe)) {
                            $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                            $host = $_SERVER['HTTP_HOST'];
                            $scriptDir = dirname($_SERVER['SCRIPT_NAME']);
                            $indexUrl = $protocol . '://' . $host . rtrim($scriptDir, '/') . '/index.php';

                            if (!headers_sent()) {
                                header('Location: ' . $indexUrl);
                                exit;
                            } else {
                                $error = 'Ошибка редиректа: заголовки уже отправлены';
                                require_once __DIR__ . '/includes/Logger.php';
                                Logger::warning('Headers already sent when trying to redirect');
                            }
                        } else {
                            $error = 'Ошибка авторизации';
                        }
                    }
                }
            }
        }
    } catch (Exception $e) {
        $error = 'Произошла ошибка: ' . htmlspecialchars($e->getMessage());
        require_once __DIR__ . '/includes/Logger.php';
        Logger::error('ERROR in login.php', [
            'message' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);
    } catch (Throwable $e) {
        $error = 'Произошла критическая ошибка';
        require_once __DIR__ . '/includes/Logger.php';
        Logger::error('FATAL ERROR in login.php', [
            'message' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);
    }
}

// Получаем сообщения из сессии
if (isset($_SESSION['message'])) {
    $message = $_SESSION['message'];
    unset($_SESSION['message']);
}

// Пароль панели не настроен — предупреждаем сразу, а не после попытки входа.
if ($error === '' && PanelPassword::loadHash() === null) {
    $error = 'Вход временно закрыт: на сервере не задан пароль панели.';
}

// Строка подключения уже введена (вернулись с ошибкой) — курсор сразу в поле пароля.
$focusPanelPassword = isset($_POST['db_connection_string']) && is_string($_POST['db_connection_string'])
    && trim($_POST['db_connection_string']) !== '';

// Проверяем сообщения из URL
if (isset($_GET['message'])) {
    switch ($_GET['message']) {
        case 'timeout':
            $message = 'Время сессии истекло. Войдите снова.';
            break;
        case 'logout':
            $message = 'Вы успешно вышли из системы.';
            break;
    }
}

// Функция для экранирования
function e($string) {
    return htmlspecialchars($string, ENT_QUOTES, 'UTF-8');
}

// Версия ассетов (login.php не подключает config.php — отсюда guard)
$assetV = defined('ASSETS_VERSION') ? ASSETS_VERSION : (string) max(filemtime(__DIR__ . '/assets/css/core-base.css'), filemtime(__DIR__ . '/assets/css/core-dark.css'), filemtime(__DIR__ . '/assets/css/animated-icons.css'), filemtime(__DIR__ . '/assets/css/core-touch.css'), filemtime(__DIR__ . '/assets/css/core-mac.css'), filemtime(__DIR__ . '/assets/js/theme-toggle.js'));
?>
<!DOCTYPE html>
<html lang="ru" class="mac-ui mac-solo">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Вход в систему — Dashboard</title>
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
  <link rel="alternate icon" href="assets/favicon.svg">
  <!-- Тема: выставляем data-bs-theme ДО отрисовки (no-flash), синхронно с дашбордом -->
  <script>
    (function(){try{var t=localStorage.getItem('dashboard-theme');
      if(!t){t=(window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light';}
      document.documentElement.setAttribute('data-bs-theme',t);}catch(e){}})();
  </script>
  <link href="assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
  <!-- Единая токен-система (один источник правды) -->
  <link href="assets/css/core-base.css?v=<?= e($assetV) ?>" rel="stylesheet">
  <link href="assets/css/core-dark.css?v=<?= e($assetV) ?>" rel="stylesheet">
  <style>
    /* ================================================================
       ВХОД — тот же материал, что у главной (с 06.12.2026): обои и зерно
       из core-mac.css, форма — лист окна, главная кнопка — акцент.
       Все цвета — токены --mac-*; готовых цветов здесь нет, поэтому
       отдельного блока для тёмной темы тоже нет. Bootstrap страница не
       подключает: разметка своя, классы .login-*.
       ================================================================ */
    body {
      min-height: 100vh;
      min-height: 100dvh;
      margin: 0;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 24px;
      color: var(--mac-ink);
      font-family: var(--font-family-base);
    }

    /* Переключатель темы — кружок матового стекла в углу */
    .login-theme-toggle {
      position: fixed;
      top: 20px; right: 20px;
      width: 40px; height: 40px;
      display: flex; align-items: center; justify-content: center;
      border: 0;
      border-radius: 50%;
      background: var(--mac-glass-bg);
      -webkit-backdrop-filter: var(--mac-blur);
      backdrop-filter: var(--mac-blur);
      box-shadow: inset 0 1px 0 var(--mac-glass-hi), 0 0 0 .5px var(--mac-glass-edge), 0 8px 18px -10px var(--mac-sh);
      color: var(--mac-ink-2);
      cursor: pointer;
      transition: color .15s ease, background-color .15s ease;
    }
    .login-theme-toggle:hover { color: var(--mac-ink); }
    .login-theme-toggle:active { transform: scale(0.96); }
    .login-theme-toggle:focus-visible { outline: 2px solid var(--mac-accent); outline-offset: 2px; }

    /* Форма — лист окна: без рамки, с тенью окна */
    .login-card {
      width: 100%;
      max-width: 480px;
      background: var(--mac-win);
      border: 0;
      border-radius: 22px;
      padding: clamp(24px, 5vw, 48px);
      box-shadow: var(--mac-win-shadow);
      animation: loginIn .4s cubic-bezier(0.16, 1, 0.3, 1) both;
    }
    @keyframes loginIn { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: translateY(0); } }

    .login-brand { display: flex; align-items: center; gap: 12px; margin-bottom: 28px; }
    /* Значок «Кольцо» — тот же, что в шапке и на вкладке браузера */
    .login-brand-mark {
      width: 44px; height: 44px;
      border-radius: 11px;
      overflow: hidden;
      flex-shrink: 0;
      box-shadow: 0 0 0 .5px var(--mac-glass-edge), 0 4px 10px -3px var(--mac-sh);
    }
    .login-brand-mark svg { display: block; width: 100%; height: 100%; }
    .login-brand-text { display: flex; flex-direction: column; line-height: 1.25; }
    .login-brand-name { font-size: var(--font-size-md); font-weight: 600; letter-spacing: -0.02em; color: var(--mac-ink); }
    .login-brand-sub { font-size: var(--font-size-xs); color: var(--mac-ink-2); text-transform: uppercase; letter-spacing: 0.06em; }

    .login-heading { font-size: clamp(26px, 4vw, 32px); font-weight: 700; letter-spacing: -0.03em; color: var(--mac-ink); margin: 0 0 6px; }
    .login-subtitle { font-size: var(--font-size-sm); color: var(--mac-ink-2); margin: 0 0 28px; line-height: 1.5; }

    .login-field { margin-bottom: 20px; }
    .login-label { display: block; font-size: var(--font-size-sm); font-weight: 500; color: var(--mac-ink); margin-bottom: 8px; }
    .login-input {
      width: 100%;
      padding: 12px 14px;
      font-family: var(--font-family-mono);
      font-size: 13px; line-height: 1.6;
      color: var(--mac-ink);
      background: var(--mac-fill-2);
      border: 1.5px solid var(--mac-sep);
      border-radius: 12px;
      outline: none; resize: vertical; min-height: 104px;
      transition: border-color .18s ease, box-shadow .18s ease, background-color .18s ease;
    }
    /* Однострочное поле (пароль панели): без высоты и ручки textarea */
    .login-input--line { min-height: 0; resize: none; font-family: var(--font-family-base); }
    .login-input::placeholder { color: var(--mac-ink-2); opacity: 1; }
    .login-input:hover { border-color: var(--mac-sep-2); }
    .login-input:focus { border-color: var(--mac-accent); box-shadow: 0 0 0 3px var(--mac-accent-soft); background: var(--mac-win); }

    .login-help { font-size: var(--font-size-xs); color: var(--mac-ink-2); margin-top: 10px; line-height: 1.5; }
    .login-help code {
      display: block; margin-top: 8px; padding: 10px 12px;
      background: var(--mac-fill-2);
      border: 1px solid var(--mac-sep);
      border-radius: 10px;
      font-family: var(--font-family-mono); font-size: 11px;
      /* Перенос — по точкам с запятой (в разметке после них стоит <wbr>);
         посреди слова — только если иначе не помещается. */
      color: var(--mac-ink-2); overflow-wrap: anywhere;
    }

    .login-check { display: flex; align-items: center; gap: 10px; margin: 4px 0 24px; font-size: var(--font-size-sm); color: var(--mac-ink-2); cursor: pointer; user-select: none; }
    .login-check input { width: 18px; height: 18px; accent-color: var(--mac-accent); }

    .login-btn {
      width: 100%;
      display: inline-flex; align-items: center; justify-content: center; gap: 8px;
      padding: 13px 20px;
      font-family: inherit; font-size: var(--font-size-md); font-weight: 600;
      color: var(--mac-accent-ink); background: var(--mac-accent);
      border: 1px solid var(--mac-accent);
      border-radius: 12px;
      cursor: pointer;
      transition: background-color .15s ease, transform .12s ease, opacity .15s ease;
    }
    .login-btn:hover:not(:disabled) { background: var(--mac-accent-hover); border-color: var(--mac-accent-hover); }
    .login-btn:active:not(:disabled) { transform: scale(0.99); }
    .login-btn:focus-visible { outline: 2px solid var(--mac-accent); outline-offset: 3px; }
    .login-btn:disabled { opacity: .6; cursor: not-allowed; }

    /* Сообщения: тонкая рамка без цветной полосы слева, как подсказки в окнах
       главной. Ошибка — мягкий «опасный», остальное — нейтральный лист. */
    .login-alert {
      padding: 12px 14px; margin-bottom: 20px;
      overflow-wrap: anywhere;
      border-radius: 12px;
      font-size: var(--font-size-sm); line-height: 1.5;
      border: 1px solid var(--mac-sep);
      color: var(--mac-ink);
    }
    .login-alert--error { background: var(--mac-danger-soft); border-color: var(--mac-danger-line); }
    .login-alert--ok { background: var(--mac-fill-2); }

    /* Крутилка на кнопке — цветом надписи кнопки (в тёмной теме она тёмная) */
    .login-spinner {
      display: inline-block; width: 16px; height: 16px;
      border: 2px solid var(--mac-accent-ink); border-right-color: transparent;
      border-radius: 50%; animation: loginSpin .6s linear infinite;
    }
    @keyframes loginSpin { to { transform: rotate(360deg); } }

    @media (prefers-reduced-motion: reduce) {
      .login-card, .login-spinner { animation: none; }
      .login-theme-toggle:active, .login-btn:active { transform: none; }
    }
    @media (prefers-reduced-transparency: reduce) {
      .login-theme-toggle { -webkit-backdrop-filter: none; backdrop-filter: none; background: var(--mac-win); }
    }

    @media (max-width: 480px) {
      body { padding: 16px; }
      .login-card { padding: 28px 22px; border-radius: 18px; }
      .login-heading { font-size: var(--font-size-xl); }
      /* iOS не зумит поле при фокусе, если шрифт ≥ 16px */
      .login-input { font-size: 16px; }
    }

    @media (max-width: 360px) {
      body { padding: 12px; }
      .login-card { padding: 22px 16px; }
      .login-brand { margin-bottom: 22px; }
    }

    /* На узком экране переключателю нужно место над формой, в том числе
       при открытой клавиатуре и при появлении сообщения об ошибке. */
    @media (max-width: 639.98px) {
      body { padding-top: calc(72px + env(safe-area-inset-top, 0px)); }
      .login-theme-toggle { position: absolute; top: calc(14px + env(safe-area-inset-top, 0px)); right: 14px; }
    }
  </style>
  <!-- Мобильный слой: подключается последним, после стилей страницы (см. шапку файла) -->
  <!-- Значки кнопок с движением (includes/AnimatedIcons.php): до мобильного слоя, как в бандле core.css -->
  <link href="assets/css/animated-icons.css?v=<?= e($assetV) ?>" rel="stylesheet">
  <link href="assets/css/core-touch.css?v=<?= e($assetV) ?>" rel="stylesheet">
  <!-- Материал главной (обои, токены --mac-*): последним, как в бандле core.css -->
  <link href="assets/css/core-mac.css?v=<?= e($assetV) ?>" rel="stylesheet">
</head>
<body>
<div class="mac-wall" aria-hidden="true"></div>
  <button type="button" id="themeToggle" class="login-theme-toggle" title="Тёмная тема" aria-pressed="false" aria-label="Переключить тему">
    <?= AnimatedIcons::html('theme') ?>
  </button>

  <main class="login-card">
    <form method="post" novalidate>
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">

      <div class="login-brand">
        <div class="login-brand-mark"><?= SidebarModel::brandMarkSvg('lgLogo') ?></div>
        <div class="login-brand-text">
          <span class="login-brand-name">Accounts Dashboard</span>
          <span class="login-brand-sub">Панель управления</span>
        </div>
      </div>

      <h1 class="login-heading">Вход в систему</h1>
      <p class="login-subtitle">Подключение к базе данных аккаунтов</p>

      <?php if ($message): ?>
        <div class="login-alert login-alert--ok" role="alert"><?= e($message) ?></div>
      <?php endif; ?>

      <?php if ($error): ?>
        <div class="login-alert login-alert--error" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <div class="login-field">
        <label class="login-label" for="db_connection_string">Строка подключения</label>
        <textarea
          class="login-input"
          name="db_connection_string"
          id="db_connection_string"
          placeholder="server=host;port=3306;…"
          autocapitalize="off"
          autocorrect="off"
          spellcheck="false"
          required
          <?= $focusPanelPassword ? '' : 'autofocus' ?>><?= e($_POST['db_connection_string'] ?? '') ?></textarea>
        <div class="login-help">
          Формат: <code>server=host;<wbr>port=3306;<wbr>user id=username;<wbr>password=pass;<wbr>database=dbname;<wbr>characterset=utf8mb4</code>
        </div>
      </div>

      <div class="login-field">
        <label class="login-label" for="panel_password">Пароль панели</label>
        <input
          class="login-input login-input--line"
          type="password"
          name="panel_password"
          id="panel_password"
          autocomplete="off"
          autocapitalize="off"
          autocorrect="off"
          spellcheck="false"
          required
          <?= $focusPanelPassword ? 'autofocus' : '' ?>>
        <div class="login-help">Отдельный пароль входа в панель — не тот, что в строке подключения.</div>
      </div>

      <label class="login-check">
        <input type="checkbox" value="1" id="remember_me" name="remember_me" checked> Запомнить меня
      </label>

      <button class="login-btn" type="submit" id="loginBtn">Войти</button>
    </form>
  </main>

  <script>
    (function () {
      'use strict';
      var form = document.querySelector('form');
      if (!form) return;
      form.addEventListener('submit', function (event) {
        if (!form.checkValidity()) {
          event.preventDefault();
          event.stopPropagation();
          return false;
        }
        var btn = document.getElementById('loginBtn');
        if (btn) {
          btn.disabled = true;
          btn.innerHTML = '<span class="login-spinner"></span>Вход…';
        }
      }, false);

      document.addEventListener('DOMContentLoaded', function () {
        // Поле с autofocus выбирает сервер: строка уже введена → пароль, иначе строка.
        var field = document.querySelector('[autofocus]') || document.getElementById('db_connection_string');
        if (field) setTimeout(function () { field.focus(); }, 100);
      });
    })();
  </script>
  <script src="assets/js/theme-toggle.js?v=<?= e($assetV) ?>" defer></script>
</body>
</html>
