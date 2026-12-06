<?php
/**
 * Тест: кольцо, лента и рисованные галочки в окне «Проверка на валидность».
 *
 * Зачем (06.12.2026). Владелец попросил красивую анимацию проверки и галочки
 * у валидных («тёплый, как в панели» — выбор цвета из образца). Вместо тонкой
 * полосы и вращающегося значка теперь кольцо хода с процентом в центре, рядом
 * два числа (валидные/невалидные), под ним лента последних проверенных
 * аккаунтов с галочкой или крестиком, а в конце в кольце рисуется итоговая
 * галочка. Сторонних библиотек нет: всё — SVG и встроенная анимация браузера
 * (assets/js/modules/validate-motion.js).
 *
 * Что стережёт тест:
 *   - окно и модуль связаны строками id: переименуй id в шаблоне — модуль
 *     молча не найдёт элемент. Каждый id — ровно один раз на странице;
 *   - старых элементов (полоса, вращающийся значок, полоса долей) нет ни в
 *     шаблоне, ни в модуле — иначе код писал бы в пустоту;
 *   - валидные — цветом акцента, невалидные — «опасным», «не проверен» —
 *     серым; готовых цветов в новых правилах нет (зелёный на главной запрещён
 *     решением владельца 05.12.2026, стережёт и test_mac_palette.php);
 *   - кольцо читается с экрана как ход проверки (role="progressbar");
 *     лента и искры — украшение, чтению с экрана скрыты;
 *   - «меньше движения»: в CSS — своё правило, а в модуле — своя проверка.
 *     Анимации из скрипта (element.animate) правило CSS из core-base.css НЕ
 *     касается, поэтому без проверки в модуле они бы шли всё равно;
 *   - итог не зависит от того, нарисовал ли браузер кадр: модуль не ждёт
 *     конца анимации (onfinish/finished), а финал снимается таймером в
 *     resetState, если окно закрыли посреди него.
 *
 * Запуск:  php tests/test_validate_motion_markup.php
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

function src(string $rel): string {
    global $ROOT;
    $path = $ROOT . '/' . $rel;
    return is_file($path) ? (string)file_get_contents($path) : '';
}

/** Открывающий тег элемента с этим id (или '' если нет). */
function tagById(string $html, string $id): string {
    return preg_match('~<[a-z]+\b[^>]*\bid="' . preg_quote($id, '~') . '"[^>]*>~i', $html, $m) ? $m[0] : '';
}

$template = src('templates/dashboard.php');
$validate = src('assets/js/modules/dashboard-validate.js');
$motion   = src('assets/js/modules/validate-motion.js');
$bundles  = src('includes/AssetBundles.php');

$start = strpos($template, 'id="validateAccountsModal"');
$end   = $start === false ? false : strpos($template, 'class="modal fade"', $start + 1);
$modal = ($start !== false && $end !== false) ? substr($template, $start, $end - $start) : '';
// Стили окна — в <style> внутри его разметки, перед .modal-dialog
$style = preg_match('~<style\b[^>]*>(.*?)</style>~s', $modal, $sm) ? $sm[1] : '';
$progress = preg_match('~id="vldProgressPane".*?id="vldCancelBtn"~s', $modal, $pm) ? $pm[0] : '';

echo "── Модуль и подключение\n";
check('модуль движения есть', $motion !== '');
$posMotion = strpos($bundles, "'assets/js/modules/validate-motion.js'");
$posValidate = strpos($bundles, "'assets/js/modules/dashboard-validate.js'");
check('модуль в бандле и строго ДО dashboard-validate.js',
    $posMotion !== false && $posValidate !== false && $posMotion < $posValidate);
check('сторонних библиотек анимации нет',
    preg_match('~(lottie|gsap|anime(\.min)?\.js|confetti)~i', $template . $bundles) === 0);

echo "── Кольцо хода\n";
check('ход проверки — в шаге «Прогресс»', $progress !== '');
$ring = tagById($progress, 'vldRing');
check('кольцо читается как ход проверки',
    $ring !== '' && strpos($ring, 'role="progressbar"') !== false
    && strpos($ring, 'aria-valuemin="0"') !== false && strpos($ring, 'aria-valuemax="100"') !== false
    && strpos($ring, 'aria-labelledby="vldProgressLabel"') !== false);
check('дуга считается в процентах длины (pathLength="100")',
    strpos(tagById($progress, 'vldRingArc'), 'pathLength="100"') !== false);
check('итоговая галочка рисуется штрихом (pathLength="1")',
    strpos(tagById($progress, 'vldRingMark'), 'pathLength="1"') !== false);
check('искры — украшение, скрыты от чтения с экрана',
    preg_match('~<canvas\b[^>]*id="vldSparks"[^>]*aria-hidden="true"~', $progress) === 1);
check('лента — украшение, скрыта от чтения с экрана (итог — в группах результата)',
    preg_match('~<ol\b[^>]*id="vldFeed"[^>]*aria-hidden="true"~', $progress) === 1);

$ids = array('vldRing', 'vldRingArc', 'vldRingMark', 'vldRingPct', 'vldSparks', 'vldFeed',
    'vldTally', 'vldTallyValid', 'vldTallyInvalid', 'vldProgressLabel', 'vldEta');
foreach ($ids as $id) {
    check("#{$id} — один раз на странице, в шаге «Прогресс»",
        substr_count($template, 'id="' . $id . '"') === 1 && strpos($progress, 'id="' . $id . '"') !== false);
    check("окно знает #{$id}", strpos($validate . $motion, "'" . $id . "'") !== false);
}

echo "── Старое убрано\n";
foreach (array('vldProgressBar', 'vldProgressWrap', 'vldSpinner', 'vldRatioWrap', 'vldRatioValid', 'vldRatioInvalid', 'vldRatioLabel') as $old) {
    check("#{$old} нет ни в шаблоне, ни в модуле",
        strpos($template, 'id="' . $old . '"') === false && strpos($validate, "'" . $old . "'") === false);
}
check('нет вращающегося значка в шаге «Прогресс»', strpos($progress, 'fa-spin') === false);

echo "── Галочки в итоге\n";
foreach (array('vldGroupValid' => 'valid', 'vldGroupInvalid' => 'invalid') as $group => $kind) {
    $html = preg_match('~<section\b[^>]*\bid="' . $group . '"[^>]*>(.*?)</section>~s', $modal, $gm) ? $gm[1] : '';
    check("значок группы {$kind} — рисуемый SVG, а не шрифтовая иконка",
        preg_match('~class="vld-icon"[^>]*>\s*(?:<span class="vld-ripple"></span>\s*)?<svg\b[^>]*class="vld-mark vld-mark--' . $kind . '"[^>]*>\s*<path\b[^>]*pathLength="1"~s', $html) === 1
        && strpos($html, 'fa-check-circle') === false && strpos($html, 'fa-times-circle') === false);
}

echo "── Цвета\n";
// С 06.12.2026 «валидное» зелёное (просьба владельца): галочки, итог,
// плитка группы, доля в полосе. Ход (дуга во время проверки) — акцент.
check('галочка — зелёным «валидным»', (bool)preg_match('~\.vld-mark--valid\s*\{[^}]*stroke\s*:\s*var\(--mac-ok\)~', $style));
check('итог «есть валидные» — дуга и галочка кольца зелёные', (bool)preg_match('~\.vld-ring\.is-done--valid \.vld-ring__mark\s*\{[^}]*stroke\s*:\s*var\(--mac-ok\)~', $style));
check('плитка и число «Валидные» — зелёные', (bool)preg_match('~\.vld-card-valid \.vld-icon\s*\{[^}]*var\(--mac-ok-soft\)[^}]*color\s*:\s*var\(--mac-ok\)~', $style)
    && (bool)preg_match('~\.vld-card-valid \.vld-num\s*\{[^}]*color\s*:\s*var\(--mac-ok\)~', $style));
check('у плитки «Валидные» есть слой волны', strpos($modal, '<span class="vld-ripple"></span>') !== false);
$vjs = (string)file_get_contents(dirname(__DIR__) . '/assets/js/modules/dashboard-validate.js');
check('волна запускается только когда валидных больше нуля', strpos($vjs, 'v > 0 && M.marks.celebrate') !== false);
check('крестик — «опасным»', (bool)preg_match('~\.vld-mark--invalid\s*\{[^}]*stroke\s*:\s*var\(--mac-danger\)~', $style));
// ink-2, а не светлее: ink-3 на плашке давал 2,4–3,0:1 при норме 3:1 для значков (стенд)
check('«не проверен» — серым, не итоговым цветом', (bool)preg_match('~\.vld-mark--errored\s*\{[^}]*stroke\s*:\s*var\(--mac-ink-2\)~', $style));
check('дуга кольца — цветом акцента', (bool)preg_match('~\.vld-ring__arc\s*\{[^}]*stroke\s*:\s*var\(--mac-accent\)~', $style));
// Новые правила — только токены палитры: готовый цвет не перекрасится темой
$newRules = '';
if (preg_match_all('~\.vld-(ring|feed|mark|tally)[^{]*\{[^}]*\}~', $style, $rm)) $newRules = implode("\n", $rm[0]);
check('в правилах кольца, ленты и галочек нет готовых цветов',
    $newRules !== '' && preg_match('~#[0-9a-f]{3,8}\b|rgba?\(~i', $newRules) === 0, $newRules === '' ? 'правил нет' : '');

echo "── Меньше движения\n";
check('в стилях окна своё правило «меньше движения» для кольца и ленты',
    (bool)preg_match('~@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{[^@]*\.vld-ring~s', $style));
check('модуль сам проверяет «меньше движения» (CSS его анимации не касается)',
    strpos($motion, 'prefers-reduced-motion: reduce') !== false);
check('и режим «лёгкая панель»', strpos($motion, 'dashboard-perf-light') !== false);

echo "── Без пружины\n";
// Кривая с перелётом (y > 1 или < 0) — «пружина»: выглядит дёшево (замечание
// проверки оформления 06.12.2026). Движение только плавно замедляется.
$bouncy = array();
if (preg_match_all('~cubic-bezier\(\s*([-\d.]+)\s*,\s*([-\d.]+)\s*,\s*([-\d.]+)\s*,\s*([-\d.]+)\s*\)~', $motion . $style, $cm, PREG_SET_ORDER)) {
    foreach ($cm as $c) {
        if ((float)$c[2] > 1 || (float)$c[2] < 0 || (float)$c[4] > 1 || (float)$c[4] < 0) $bouncy[] = $c[0];
    }
}
check('ни одной кривой с перелётом в модуле и стилях окна', count($bouncy) === 0, implode(', ', $bouncy));

echo "── Итог не ждёт кадров\n";
check('модуль не ждёт конца анимации', preg_match('~\.onfinish|\.finished\b~', $motion) === 0);
check('финал снимается при закрытии окна',
    (bool)preg_match('~function resetState\(\)\s*\{.*?finaleTimer.*?\n  \}~s', $validate));

echo "\n" . ($failures === 0 ? "OK" : "FAIL") . ": {$passed} прошло, {$failures} упало\n";
exit($failures === 0 ? 0 : 1);
