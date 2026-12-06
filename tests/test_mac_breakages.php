<?php
/**
 * Тест: поломки главной, избранного и корзины, найденные дизайн-обходом
 * 05.12.2026 (шаг 1 переделки «как Почта на Маке»).
 *
 * Что стережёт и почему каждое из этого уже ломалось:
 *   1. Полоса разделов «Аккаунты / Избранное / Корзина» на телефоне —
 *      position: fixed внутри шапки. Стекло шапки (backdrop-filter) делает
 *      шапку «рамкой отсчёта» для fixed-потомков, и полоса вставала не к
 *      низу экрана, а к низу шапки: на 390×844 top 71 вместо 789. Поэтому
 *      сама шапка не имеет права получать backdrop-filter / filter /
 *      transform там, где полоса фиксированная (уже 768px); стекло живёт на
 *      подложке ::before.
 *   2. Ссылки шаблонов ведут только на существующие страницы — кнопка
 *      «Управление» у карточки «Пустые статусы» вела на несуществующую.
 *   3. Список «Статус» в фильтре, открывшись вверх, уходил под шапку:
 *      поле поиска статусов закрывало имя подключения. z-index списка это
 *      не лечит — весь блок фильтров отдельный слой ниже шапки (#filtersBody
 *      с contain: layout), поэтому список больше не переворачивается вверх
 *      (сама подгонка высоты — tests/status-filter.test.cjs). А выбранный
 *      статус в тёмной теме был почти невидим (#3a3a3c на #141416, 1,62:1)
 *      — цвет брался из --primary-600.
 *   4. Окно полного значения ячейки не закрывалось клавишей Esc.
 *   5. Высокие окна (перенос, настройки, своя карточка) были выше экрана
 *      1440×900, и кнопки внизу уезжали за край — тело окна должно
 *      прокручиваться само, шапка и кнопки — стоять на месте.
 *   6. В избранном и корзине имя подключения в шапке и подпись пустого
 *      состояния лежат прямо на обоях и были серыми #6f6d69: по пикселям
 *      2,97–3,46:1 при норме 4,5.
 *   7. Число у «Пустого статуса» в списке — единственная жёлтая плашка
 *      (4,29:1 в светлой теме); остальные числа там нейтральные.
 *
 * Как выглядит и где стоит на самом деле — проверяется на стенде в
 * браузере; здесь — то, что держит это в коде.
 *
 * Запуск:  php tests/test_mac_breakages.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
$failures = 0;
$passed   = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "  ✓ $name\n";
    } else {
        $failures++;
        echo "  ✗ $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

/**
 * Разобрать CSS в плоский список правил с их условием @media.
 * Вложенные @media склеиваются через « and ». @supports/@layer считаются
 * прозрачными (условие не добавляют), @keyframes/@font-face пропускаются.
 *
 * @return array<int, array{media: string, selectors: string[], decl: array<string,string>}>
 */
function css_rules(string $css): array {
    $css = (string)preg_replace('~/\*.*?\*/~s', '', $css);
    $rules = [];
    $stack = [];          // условия открытых @-блоков
    $buf = '';
    $len = strlen($css);
    for ($i = 0; $i < $len; $i++) {
        $ch = $css[$i];
        if ($ch === '{') {
            $head = trim($buf);
            $buf = '';
            if ($head !== '' && $head[0] === '@') {
                if (preg_match('~^@media\s+(.*)$~is', $head, $m)) {
                    $stack[] = ['kind' => 'media', 'cond' => trim($m[1])];
                } elseif (preg_match('~^@(-webkit-)?keyframes|^@font-face~i', $head)) {
                    // тело пропускаем целиком
                    $depth = 1;
                    for ($i++; $i < $len && $depth > 0; $i++) {
                        if ($css[$i] === '{') $depth++;
                        elseif ($css[$i] === '}') $depth--;
                    }
                    $i--;
                } else {
                    $stack[] = ['kind' => 'other', 'cond' => ''];
                }
                continue;
            }
            // обычное правило: читаем тело до }
            $end = strpos($css, '}', $i);
            if ($end === false) break;
            $body = substr($css, $i + 1, $end - $i - 1);
            $i = $end;
            $decl = [];
            foreach (explode(';', $body) as $d) {
                $p = strpos($d, ':');
                if ($p === false) continue;
                $decl[strtolower(trim(substr($d, 0, $p)))] = trim(substr($d, $p + 1));
            }
            $media = [];
            foreach ($stack as $s) {
                if ($s['kind'] === 'media') $media[] = $s['cond'];
            }
            $rules[] = [
                'media'     => implode(' and ', $media),
                'selectors' => array_map('trim', explode(',', $head)),
                'decl'      => $decl,
            ];
        } elseif ($ch === '}') {
            array_pop($stack);
            $buf = '';
        } else {
            $buf .= $ch;
        }
    }
    return $rules;
}

/** Самая большая min-width в условии @media (0 — нет условия на ширину снизу). */
function media_min_width(string $media): int {
    $max = 0;
    if (preg_match_all('~min-width:\s*(\d+)~', $media, $m)) {
        foreach ($m[1] as $v) $max = max($max, (int)$v);
    }
    return $max;
}

/** Правило задаёт свойство значением, отличным от none. */
function sets_non_none(array $decl, string $prop): bool {
    if (!isset($decl[$prop])) return false;
    $v = strtolower(trim(str_replace('!important', '', $decl[$prop])));
    return $v !== '' && $v !== 'none' && $v !== 'initial' && $v !== 'unset';
}

$macCss = (string)file_get_contents($ROOT . '/assets/css/core-mac.css');
$macRules = css_rules($macCss);

echo "── 1. Полоса разделов на телефоне: шапка не рамка отсчёта для fixed\n";
$offenders = [];
foreach (glob($ROOT . '/assets/css/*.css') as $file) {
    foreach (css_rules((string)file_get_contents($file)) as $r) {
        if (media_min_width($r['media']) >= 768) continue; // там полоса не fixed
        foreach ($r['selectors'] as $sel) {
            // сама шапка, а не её потомок и не псевдоэлемент
            if (!preg_match('~\.workspace-header(\.[\w-]+)*$~', $sel)) continue;
            foreach (['backdrop-filter', '-webkit-backdrop-filter', 'filter', 'transform', 'perspective', 'will-change'] as $prop) {
                if (sets_non_none($r['decl'], $prop)) {
                    $offenders[] = basename($file) . ": {$sel} { {$prop}: {$r['decl'][$prop]} }"
                        . ($r['media'] !== '' ? " @media {$r['media']}" : '');
                }
            }
        }
    }
}
check('ни одно правило не даёт самой шапке backdrop-filter/filter/transform уже 768px',
    $offenders === [], implode(' | ', $offenders));

$glassOnBefore = false;
foreach ($macRules as $r) {
    foreach ($r['selectors'] as $sel) {
        if (preg_match('~\.workspace-header\.modern-header::before$~', $sel)
            && isset($r['decl']['backdrop-filter']) && strpos($r['decl']['backdrop-filter'], '--mac-blur') !== false
            && isset($r['decl']['-webkit-backdrop-filter'])) {
            $glassOnBefore = true;
        }
    }
}
check('стекло шапки не потеряно: размытие стоит на подложке ::before (оба префикса)', $glassOnBefore);

$beforeHiddenInReducedTransparency = false;
foreach ($macRules as $r) {
    if (strpos($r['media'], 'prefers-reduced-transparency') === false) continue;
    foreach ($r['selectors'] as $sel) {
        if (preg_match('~\.workspace-header\.modern-header::before$~', $sel)
            && isset($r['decl']['display']) && $r['decl']['display'] === 'none') {
            $beforeHiddenInReducedTransparency = true;
        }
    }
}
check('при «уменьшить прозрачность» подложка стекла шапки снимается', $beforeHiddenInReducedTransparency);

echo "── 2. Ссылки шаблонов ведут на существующие страницы\n";
$tplFiles = array_merge(
    [$ROOT . '/templates/dashboard.php', $ROOT . '/templates/favorites.php', $ROOT . '/templates/trash.php'],
    glob($ROOT . '/templates/partials/dashboard/*.php'),
    glob($ROOT . '/templates/partials/dashboard/*/*.php'),
    glob($ROOT . '/templates/partials/table/*.php')
);
$dead = [];
$linkCount = 0;
foreach ($tplFiles as $file) {
    $src = (string)file_get_contents($file);
    if (!preg_match_all('~href="([a-z0-9_\-]+\.php)~i', $src, $m)) continue;
    foreach ($m[1] as $target) {
        $linkCount++;
        if (!is_file($ROOT . '/' . $target)) {
            $dead[] = basename($file) . ' → ' . $target;
        }
    }
}
check("ссылки на страницы найдены ({$linkCount})", $linkCount > 0);
check('нет ссылок на несуществующие страницы', $dead === [], implode(', ', array_unique($dead)));

/**
 * Отрисовать карточки с фейковыми данными; $table — выбранная таблица
 * (null — переменной нет в scope вовсе).
 */
function render_cards($table): string {
    $totals           = ['all' => 1234];
    $recentAll        = 12;
    $dailyTotals      = [10, 20, 15, 30];
    $emptyStatusCount = 3;
    $countEmailTwoFa  = 7;
    $byStatus         = ['active' => 100, '' => 3];
    $recentByStatus   = [];
    if ($table !== null) $currentTable = $table;
    ob_start();
    try {
        include dirname(__DIR__) . '/templates/partials/dashboard/stats-cards.php';
    } finally {
        $html = (string)ob_get_clean();
    }
    return $html;
}
/** href кнопки в карточке «Пустые статусы». */
function empty_card_href(string $html): string {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    $a = (new DOMXPath($doc))->query('//*[@data-card="empty_status" and contains(@class,"stat-card")]//a[@href]');
    return $a->length ? $a->item(0)->getAttribute('href') : '';
}
check('«Пустые статусы» → таблица с фильтром «без статуса»',
    empty_card_href(render_cards(null)) === 'index.php?empty_status=1', empty_card_href(render_cards(null)));
check('…в выбранной таблице, а не в accounts',
    empty_card_href(render_cards('accounts_2')) === 'index.php?empty_status=1&table=accounts_2',
    empty_card_href(render_cards('accounts_2')));
check('…имя таблицы экранировано',
    empty_card_href(render_cards('a&b"c')) === 'index.php?empty_status=1&table=' . urlencode('a&b"c'),
    empty_card_href(render_cards('a&b"c')));

echo "── 3. Список «Статус»: не уходит под шапку, выбранный читается\n";
$sf = (string)file_get_contents($ROOT . '/assets/js/modules/status-filter.js');
check('список создаётся без переворота вверх (до первого щелчка)',
    (bool)preg_match('~Dropdown\.getOrCreateInstance\(toggle,\s*\{\s*popperConfig:\s*noFlipPopper\s*\}\)~', $sf));
$showAt = strpos($sf, "addEventListener('show.bs.dropdown'");
$showBody = $showAt === false ? '' : substr($sf, $showAt, 300);
check('перед открытием высота списка подгоняется под место снизу',
    strpos($showBody, 'fitMenu()') !== false);
check('слой самого списка не трогаем — он ничего не решает (см. шапку теста)',
    !preg_match('~\.status-dropdown-menu\s*\{[^}]*z-index~', $macCss));

$checkedInk = false;
foreach ($macRules as $r) {
    foreach ($r['selectors'] as $sel) {
        if (strpos($sel, 'html.mac-ui') === 0
            && strpos($sel, '.status-checkbox-item') !== false
            && strpos($sel, ':checked ~ .form-check-label') !== false
            && isset($r['decl']['color']) && trim($r['decl']['color']) === 'var(--mac-ink)') {
            $checkedInk = true;
        }
    }
}
check('выбранный статус — основным цветом текста, а не --primary-600', $checkedInk);

$filters = (string)file_get_contents($ROOT . '/templates/partials/dashboard/filters.php');
check('число у «Пустого статуса» — нейтральная плашка, как у остальных',
    (bool)preg_match('~class="badge bg-secondary status-count" data-status="__empty__"~', $filters)
    && strpos($filters, 'badge bg-warning status-count') === false);

echo "── 4. Окно полного значения закрывается по Esc\n";
$cell = (string)file_get_contents($ROOT . '/assets/js/modules/cell-actions.js');
$fnStart = strpos($cell, 'function showValueModal(');
$fnEnd = $fnStart === false ? false : strpos($cell, 'async function onClippedClick', $fnStart);
check('функция окна найдена', $fnStart !== false && $fnEnd !== false);
$fn = ($fnStart !== false && $fnEnd !== false) ? substr($cell, $fnStart, $fnEnd - $fnStart) : '';
check('обрабатывает клавишу Escape', strpos($fn, "'Escape'") !== false);
check('снимает обработчик клавиш при закрытии', strpos($fn, "removeEventListener('keydown'") !== false);
check('окно объявлено диалогом (role="dialog", aria-modal)',
    strpos($fn, 'role="dialog"') !== false && strpos($fn, 'aria-modal="true"') !== false);
check('у крестика есть подпись для читалки', (bool)preg_match('~fdm-close[^>]*aria-label="Закрыть"~', $fn));

echo "── 5. Высокие окна прокручиваются внутри\n";
$tpl = (string)file_get_contents($ROOT . '/templates/dashboard.php');
$settings = (string)file_get_contents($ROOT . '/templates/partials/dashboard/modals/settings-modal.php');
foreach ([
    'transferAccountsModal' => $tpl,
    'customCardModal'       => $tpl,
    'settingsModal'         => $settings,
] as $id => $src) {
    $ok = (bool)preg_match('~id="' . $id . '"[^>]*>\s*<div class="modal-dialog[^"]*modal-dialog-scrollable~', $src);
    check("#{$id}: тело прокручивается, кнопки на месте", $ok);
}

echo "── 6. Избранное и корзина: текст на обоях читается\n";
$userInk = false;
$descInk = false;
foreach ($macRules as $r) {
    foreach ($r['selectors'] as $sel) {
        if (preg_match('~^html\.mac-ui \.page-nav \.page-nav-user$~', $sel)
            && isset($r['decl']['color']) && strpos($r['decl']['color'], 'var(--mac-ink)') === 0
            && strpos($r['decl']['color'], '!important') !== false) {
            $userInk = true; // .text-muted у Bootstrap с !important
        }
        if (preg_match('~^html\.mac-ui \.empty-state-desc$~', $sel)
            && isset($r['decl']['color']) && trim($r['decl']['color']) === 'var(--mac-ink)') {
            $descInk = true;
        }
    }
}
check('имя подключения в шапке — основным цветом текста', $userInk);
check('подпись пустого состояния — основным цветом текста', $descInk);

echo "\n";
echo $failures === 0 ? "OK: {$passed} проверок\n" : "ПАДЕНИЙ: {$failures} (прошло {$passed})\n";
exit($failures === 0 ? 0 : 1);
