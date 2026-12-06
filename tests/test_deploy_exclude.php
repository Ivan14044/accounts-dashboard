<?php
/**
 * Тест: список исключений FTP-выкладки (.github/workflows/deploy.yml).
 *
 * Запуск:  php tests/test_deploy_exclude.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 *
 * Зачем (06.12.2026). С первого дня выкладки (март 2026) список `exclude:` у
 * SamKirkland/FTP-Deploy-Action был записан как YAML-список внутри блока «|»:
 *
 *     exclude: |
 *       - **\/tests/**
 *
 * Действие читает этот блок построчно (core.getMultilineInput), и строка
 * целиком — вместе с «- » — становится шаблоном. Шаблон «- **\/tests/**» не
 * совпадает ни с чем, поэтому на хостинг при каждой выкладке уезжали .git/
 * (pack ~2,3 МБ и .git/config с токеном checkout), tests/, docs/, openspec/,
 * *.md. Снаружи их закрывал .htaccess, но лишние файлы шли через и без того
 * рвущееся FTP-соединение: выкладка 06.12.2026 трижды падала именно на них.
 *
 * Причина подтверждена прогоном НАСТОЯЩЕГО кода действия v4.3.6 (dist/index.js
 * с тега, функции getMultilineInput → optionalStringArray → getLocalFiles) по
 * копии проекта в том виде, в каком она лежит в CI перед заливкой: старый
 * список — 444 файла к заливке, из них 207 лишних; новый — 236, лишних 0, всё
 * нужное проду на месте.
 *
 * Что стережёт тест:
 *   1) список один, в env DEPLOY_EXCLUDE, и все шаги FTP-Deploy-Action берут
 *      именно его (опечатка в имени = пустая строка = действие молча берёт свои
 *      умолчания и заливает tests/ и доки);
 *   2) строки — голые шаблоны: без «- », без «#» (внутри «|» это текст, а не
 *      комментарий), без пробелов по краям (они часть шаблона);
 *   3) папки исключены шаблоном с «/**»: обход файлов действия НЕ
 *      останавливается на исключённой папке, «**\/.cursor» убирает только
 *      запись о самой папке, а файлы внутри заливаются (проверено тем же
 *      прогоном);
 *   4) по сопоставлению с шаблонами: служебное исключено, нужное проду —
 *      .htaccess, .panel_password.php, .nppr_token, assets/build/*,
 *      deployed-version.txt, tools/ — нет; и то же по реальным файлам проекта.
 *
 * Сопоставление ниже повторяет minimatch 3.1.2 (через multimatch 5,
 * { dot: true, matchBase: true }) ТОЛЬКО для узкой грамматики: сегменты из
 * букв/цифр/«._-» и «*», плюс «**» целым сегментом. Шаблон вне грамматики —
 * падение теста, а не тихое «наверное совпадёт». Сверка с настоящим
 * multimatch 06.12.2026: на 530 путях копии проекта (446 файлов и 84 папки,
 * обход тем же getLocalFiles) оба дали одно и то же множество исключённых —
 * 267, побайтово. Повторить сверку: найти список путей тем же обходом и
 * подать его сюда —
 *     php tests/test_deploy_exclude.php --list-excluded < paths.txt
 * (печатает исключённые; пути папок — с «/» на конце, как у действия).
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
$failures = 0;
$passed = 0;

function deCheck($ok, $label)
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "  ✓ {$label}\n";
    } else {
        $failures++;
        echo "  ✗ {$label}\n";
    }
}

/**
 * Достаёт содержимое блочной строки «KEY: |» из YAML так, как это делает
 * YAML-парсер: строки с отступом больше, чем у ключа; общий отступ (по первой
 * непустой строке) срезается; пустые строки внутри сохраняются как пустые.
 *
 * @param string $yaml
 * @param string $key
 * @return array{found: bool, parentLine: string, lines: string[]}
 */
function deBlockScalar($yaml, $key)
{
    $all = preg_split('/\r?\n/', $yaml);
    $res = array('found' => false, 'parentLine' => '', 'lines' => array());
    $n = count($all);
    for ($i = 0; $i < $n; $i++) {
        if (!preg_match('/^( *)' . preg_quote($key, '/') . ':\s*\|\s*$/', $all[$i], $m)) {
            continue;
        }
        $res['found'] = true;
        $keyIndent = strlen($m[1]);
        // Родитель ключа — ближайшая строка выше с меньшим отступом.
        for ($j = $i - 1; $j >= 0; $j--) {
            if (trim($all[$j]) === '' || preg_match('/^\s*#/', $all[$j])) {
                continue;
            }
            $ind = strlen($all[$j]) - strlen(ltrim($all[$j], ' '));
            if ($ind < $keyIndent) {
                $res['parentLine'] = trim($all[$j]);
                break;
            }
        }
        $blockIndent = null;
        for ($j = $i + 1; $j < $n; $j++) {
            $line = $all[$j];
            if (trim($line) === '') {
                $res['lines'][] = '';
                continue;
            }
            $ind = strlen($line) - strlen(ltrim($line, ' '));
            if ($ind <= $keyIndent) {
                break;
            }
            if ($blockIndent === null) {
                $blockIndent = $ind;
            }
            $res['lines'][] = substr($line, $blockIndent);
        }
        while (count($res['lines']) > 0 && end($res['lines']) === '') {
            array_pop($res['lines']);
        }
        break;
    }
    return $res;
}

/** Шаблон в узкой грамматике, которую понимает deGlobMatch()? */
function deGlobSupported($pattern)
{
    if ($pattern === '' || $pattern[0] === '/' || substr($pattern, -1) === '/') {
        return false;
    }
    foreach (explode('/', $pattern) as $seg) {
        if ($seg === '**') {
            continue;
        }
        if ($seg === '' || !preg_match('/^[A-Za-z0-9._*-]+$/', $seg) || strpos($seg, '**') !== false) {
            return false;
        }
    }
    return true;
}

/** Один сегмент шаблона против одного сегмента пути (dot: true — «*» ловит и «.x»). */
function deSegMatch($pat, $seg)
{
    if ($seg === '.' || $seg === '..') {
        return false;
    }
    $re = '/^' . str_replace('\*', '[^\/]*', preg_quote($pat, '/')) . '$/';
    return preg_match($re, $seg) === 1;
}

/**
 * Сегменты шаблона против сегментов пути — как matchOne() в minimatch 3:
 * «**» съедает ноль и больше сегментов; если шаблон кончился, а у пути
 * остался ровно один пустой сегмент (путь папки «x/»), это совпадение.
 */
function deSegsMatch(array $p, $pi, array $f, $fi)
{
    $pl = count($p);
    $fl = count($f);
    for (; $pi < $pl && $fi < $fl; $pi++, $fi++) {
        if ($p[$pi] === '**') {
            if ($pi === $pl - 1) {
                for (; $fi < $fl; $fi++) {
                    if ($f[$fi] === '.' || $f[$fi] === '..') {
                        return false;
                    }
                }
                return true;
            }
            for ($fr = $fi; $fr < $fl; $fr++) {
                if (deSegsMatch($p, $pi + 1, $f, $fr)) {
                    return true;
                }
                if ($f[$fr] === '.' || $f[$fr] === '..') {
                    return false;
                }
            }
            return false;
        }
        if (!deSegMatch($p[$pi], $f[$fi])) {
            return false;
        }
    }
    if ($pi === $pl && $fi === $fl) {
        return true;
    }
    if ($pi === $pl) {
        return $fi === $fl - 1 && $f[$fi] === '';
    }
    // Путь кончился, шаблон нет: совпадает, только если остался один «**».
    return $pi === $pl - 1 && $p[$pi] === '**';
}

/**
 * Совпадает ли путь с шаблоном так, как это решит multimatch действия.
 * matchBase: шаблон без «/» сравнивается с последним сегментом пути.
 *
 * @param string $path    путь от корня выкладки; у папки — с «/» на конце
 * @param string $pattern шаблон из deGlobSupported()-грамматики
 */
function deGlobMatch($path, $pattern)
{
    $f = explode('/', $path);
    if (strpos($pattern, '/') === false) {
        $base = $f;
        while (count($base) > 1 && end($base) === '') {
            array_pop($base);
        }
        return deSegMatch($pattern, end($base));
    }
    return deSegsMatch(explode('/', $pattern), 0, $f, 0);
}

/** Исключён ли путь хотя бы одним шаблоном. */
function deExcluded($path, array $patterns)
{
    foreach ($patterns as $p) {
        if (deGlobMatch($path, $p)) {
            return true;
        }
    }
    return false;
}

$yml = file_get_contents($ROOT . '/.github/workflows/deploy.yml');
$block = deBlockScalar($yml, 'DEPLOY_EXCLUDE');
$patterns = array_values(array_filter($block['lines'], static function ($l) {
    return $l !== '';
}));

// Режим сверки с настоящим multimatch (см. шапку): пути со STDIN → исключённые.
if (isset($argv[1]) && $argv[1] === '--list-excluded') {
    while (($line = fgets(STDIN)) !== false) {
        $path = rtrim($line, "\r\n");
        if ($path !== '' && deExcluded($path, $patterns)) {
            echo $path, "\n";
        }
    }
    exit(0);
}

echo "Сопоставление само по себе (контрольные примеры minimatch):\n";
$selfCases = array(
    array('.git/', '**/.git*', true),
    array('.git/config', '**/.git*', false),
    array('.git/config', '**/.git*/**', true),
    array('.github/workflows/deploy.yml', '**/.git*/**', true),
    array('.gitignore', '**/.git*', true),
    array('.htaccess', '**/.git*', false),
    array('tests/', '**/tests/**', true),
    array('tests/fixtures/a.csv', '**/tests/**', true),
    array('a/tests/b.php', '**/tests/**', true),
    array('testsuite/b.php', '**/tests/**', false),
    array('.cursor/commands/x.md', '**/.cursor', false),
    array('.cursor/', '**/.cursor', true),
    array('README.md', '**/*.md', true),
    array('assets/vendor/x/LICENSE.md', '**/*.md', true),
    array('php_errors.log', '*.log', true),
    array('a/b/php_errors.log', '*.log', true),
);
$selfOk = true;
foreach ($selfCases as $c) {
    if (deGlobMatch($c[0], $c[1]) !== $c[2]) {
        $selfOk = false;
        echo "    «{$c[0]}» против «{$c[1]}»: ждали " . ($c[2] ? 'да' : 'нет') . "\n";
    }
}
deCheck($selfOk, 'сопоставление ведёт себя как minimatch на ' . count($selfCases) . ' примерах');

echo "Один список на все попытки:\n";
deCheck($block['found'], 'в deploy.yml есть блок «DEPLOY_EXCLUDE: |»');
deCheck($block['parentLine'] === 'env:', 'DEPLOY_EXCLUDE лежит внутри env: (а не где-то ещё)');
$uses = preg_match_all('~uses:\s*SamKirkland/FTP-Deploy-Action@~', $yml);
$refs = preg_match_all('~^\s*exclude:\s*\$\{\{\s*env\.DEPLOY_EXCLUDE\s*\}\}\s*$~m', $yml);
$anyExclude = preg_match_all('~^\s*exclude:~m', $yml);
deCheck($uses >= 1, "шагов заливки FTP-Deploy-Action: {$uses}");
deCheck($refs === $uses, "каждый из них берёт exclude из env.DEPLOY_EXCLUDE ({$refs} из {$uses})");
deCheck($anyExclude === $refs, 'других exclude: в файле нет (иначе списки разъедутся)');

echo "Формат строк (читаются построчно, целиком):\n";
deCheck(count($patterns) > 0, 'шаблонов: ' . count($patterns));
$dash = array();
$hash = array();
$spaces = array();
$grammar = array();
foreach ($patterns as $p) {
    if (preg_match('/^-\s/', $p)) {
        $dash[] = $p;
    }
    if (strpos($p, '#') !== false) {
        $hash[] = $p;
    }
    if ($p !== trim($p)) {
        $spaces[] = $p;
    }
    if (!deGlobSupported(trim($p))) {
        $grammar[] = $p;
    }
}
deCheck(count($dash) === 0, 'ни одна строка не начинается с «- »' . ($dash ? ': ' . implode(' | ', $dash) : ''));
deCheck(count($hash) === 0, 'нет «#» — внутри «|» это не комментарий, а часть шаблона');
deCheck(count($spaces) === 0, 'нет пробелов по краям строк');
deCheck(count($grammar) === 0, 'все шаблоны в грамматике теста' . ($grammar ? ': ' . implode(' | ', $grammar) : ''));
foreach (array('**/.git*', '**/.git*/**', '**/node_modules/**', '**/tests/**', '**/docs/**', '**/openspec/**', '**/*.md') as $need) {
    deCheck(in_array($need, $patterns, true), "есть шаблон «{$need}»");
}
$folderNoStar = array();
foreach ($patterns as $p) {
    // «**/имя» без точки и звёздочки в последнем сегменте — похоже на папку без «/**».
    if (preg_match('~^\*\*/([A-Za-z0-9_-]+|\.(cursor|github|idea|vscode))$~', $p)) {
        $folderNoStar[] = $p;
    }
}
deCheck(count($folderNoStar) === 0, 'папки исключены с «/**» на конце' . ($folderNoStar ? ': ' . implode(' | ', $folderNoStar) : ''));

echo "Что уезжает и что нет (пути как у действия, папки — с «/»):\n";
$mustExclude = array(
    '.git/', '.git/config', '.git/HEAD', '.git/objects/pack/pack-0123.pack', '.git/hooks/pre-commit.sample',
    '.github/', '.github/workflows/deploy.yml', '.gitignore',
    'tests/', 'tests/test_deploy_exclude.php', 'tests/fixtures/', 'tests/fixtures/accounts.csv',
    'docs/', 'docs/DOMAIN_MIGRATION.md', 'openspec/', 'openspec/specs/x/spec.md',
    '.cursor/', '.cursor/commands/openspec-apply.md',
    'node_modules/', 'node_modules/a/index.js',
    'README.md', 'CLAUDE.md', 'tools/migrations/README.md',
    'php_errors.log', '.env', '.DS_Store', 'assets/.DS_Store',
);
$mustKeep = array(
    '.htaccess', '.panel_password.php', '.nppr_token', 'deployed-version.txt',
    'assets/', 'assets/build/', 'assets/build/core.css', 'assets/build/dashboard.sync.js',
    'assets/build/dashboard.defer.js', 'assets/js/modules/dashboard-validate.js',
    'tools/', 'tools/build_assets.php', 'tools/panel_password.php',
    'index.php', 'login.php', 'config.php', 'includes/Database.php', 'api/index.php',
    'templates/dashboard.php', 'sql/create_all_tables.sql',
);
$wrongIn = array();
foreach ($mustExclude as $p) {
    if (!deExcluded($p, $patterns)) {
        $wrongIn[] = $p;
    }
}
$wrongOut = array();
foreach ($mustKeep as $p) {
    if (deExcluded($p, $patterns)) {
        $wrongOut[] = $p;
    }
}
deCheck(count($wrongIn) === 0, 'служебное исключено (' . count($mustExclude) . ')' . ($wrongIn ? ', уехало бы: ' . implode(', ', $wrongIn) : ''));
deCheck(count($wrongOut) === 0, 'нужное проду не исключено (' . count($mustKeep) . ')' . ($wrongOut ? ', пропало бы: ' . implode(', ', $wrongOut) : ''));

echo "По реальным файлам проекта:\n";
$it = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS),
        static function ($cur) {
            // .claude — локальные рабочие копии других сессий, в CI её нет.
            return !($cur->isDir() && $cur->getFilename() === '.claude');
        }
    )
);
$total = 0;
$leaked = array();
$lost = array();
foreach ($it as $file) {
    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($ROOT) + 1));
    $total++;
    $ex = deExcluded($rel, $patterns);
    $service = preg_match('~^(\.git|\.github|tests|docs|openspec|\.cursor|node_modules)(/|$)~', $rel) || substr($rel, -3) === '.md';
    if ($service && !$ex) {
        $leaked[] = $rel;
    }
    if (!$service && $ex === true && preg_match('~\.(php|js|css|svg|png|woff2?)$~', $rel)) {
        $lost[] = $rel;
    }
}
deCheck($total > 100, "обойдено файлов: {$total}");
deCheck(count($leaked) === 0, 'ни один файл tests/, docs/, openspec/, .git*, *.md не уедет' . ($leaked ? ': ' . implode(', ', array_slice($leaked, 0, 5)) : ''));
deCheck(count($lost) === 0, 'ни один файл кода и оформления вне них не потеряется' . ($lost ? ': ' . implode(', ', array_slice($lost, 0, 5)) : ''));

echo "\nИтог: {$passed} прошло, {$failures} упало\n";
exit($failures > 0 ? 1 : 0);
