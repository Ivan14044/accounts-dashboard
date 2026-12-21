<?php
/**
 * Рендер тела таблицы
 */

/**
 * Семантический тон статуса (для цветного риббона на строке и для badge-окраски).
 *
 * @param string|null $status
 * @return string  one of: danger, success, warning, info, muted
 */
if (!function_exists('resolveStatusTone')) {
    function resolveStatusTone(?string $status): string {
        $s = strtolower(trim((string)$status));
        if ($s === '') return 'warning'; // пустой статус — внимание
        // Сначала отсеиваем "invalid_..." — это всегда danger, даже если содержит "valid"
        if (preg_match('/(invalid|error|ban|block|fraud|dead|reject|fail)/', $s)) return 'danger';
        if (preg_match('/(new|valid|active|ready|^ok$|success|done)/', $s))      return 'success';
        if (preg_match('/(check|pending|wait|progress|warm|selphi|review)/', $s)) return 'warning';
        return 'muted';
    }
}

// Защита от undefined-переменных при включённом error_reporting=E_ALL.
// custom set_error_handler конвертирует undefined в ErrorException и обрывает рендер.
$ALL_COLUMNS  = isset($ALL_COLUMNS)  && is_array($ALL_COLUMNS)  ? $ALL_COLUMNS  : [];
$LONG_FIELDS  = isset($LONG_FIELDS)  && is_array($LONG_FIELDS)  ? $LONG_FIELDS  : [];
$NUMERIC_COLS = isset($NUMERIC_COLS) && is_array($NUMERIC_COLS) ? $NUMERIC_COLS : [];
$CLIP_LEN     = isset($CLIP_LEN)     ? (int)$CLIP_LEN     : 80;
$TOKEN_CLIP   = isset($TOKEN_CLIP)   ? (int)$TOKEN_CLIP   : 20;

// Видимость колонок известна только в браузере. В обычных ячейках
// передаём только текст. Обёртки редактора получат оставшиеся после
// скрытия колонок (columns-cards-settings.js). Пустота помечена явно:
// «—» может быть и настоящим значением. Для ссылок, паролей, статусов
// и длинных значений сохраняем специальную разметку.
$emptyCells = [];
$plainCellStarts = [];
foreach ($ALL_COLUMNS as $key => $_title) {
    if (in_array($key, ['id', 'password', 'email_password', 'actions', 'status'], true)) continue;
    $cellStart = '<td class="ac-cell" data-col="' . e($key) . '"'
        . (in_array($key, $NUMERIC_COLS, true) ? ' data-field-type="numeric"' : '');
    $emptyCells[$key] = $cellStart . ' data-plain="empty">—</td>';
    if (!in_array($key, ['login', 'email', 'token', 'bundle', 'social_url'], true)) {
        $plainCellStarts[$key] = $cellStart . ' data-plain>';
    }
}
?>
<tbody id="accountsTableBody">
<?php if (!$rows): ?>
  <?php include __DIR__ . '/empty-state.php'; ?>
<?php else: ?>
  <?php foreach ($rows as $r):
    $rowStatus = strtolower(trim((string)($r['status'] ?? '')));
    $rowTone   = resolveStatusTone($rowStatus);
  ?>
    <tr class="ac-row" data-id="<?= (int)$r['id'] ?>" data-status="<?= e($rowStatus) ?>" data-tone="<?= e($rowTone) ?>" role="row">
      <td class="ac-cell ac-cell--checkbox checkbox-cell" data-column="checkbox">
        <div class="form-check">
          <input class="form-check-input row-checkbox" type="checkbox"
                 value="<?= (int)$r['id'] ?>"
                 title="ID записи: <?= (int)$r['id'] ?>">
        </div>
      </td>
      <?php foreach ($ALL_COLUMNS as $k => $title):
        $v = $r[$k];
        if (($v === null || $v === '') && isset($emptyCells[$k])) {
            echo $emptyCells[$k];
            continue;
        }
        $isLong = is_string($v) && (strlen($v) > $CLIP_LEN || in_array($k, $LONG_FIELDS, true));
        if (!$isLong && isset($plainCellStarts[$k])) {
            echo $plainCellStarts[$k], e((string)$v), '</td>';
            continue;
        }
      ?>
        <?php if ($k === 'id'): ?>
          <td class="ac-cell ac-cell--id" data-col="<?= e($k) ?>">
            <span class="fw-bold text-primary">#<?= (int)$v ?></span>
          </td>
          <td class="ac-cell ac-cell--favorite favorite-cell text-center" data-column="favorite" data-account-id="<?= (int)$r['id'] ?>">
            <button 
              type="button" 
              class="btn btn-sm btn-link favorite-btn p-0" 
              data-account-id="<?= (int)$r['id'] ?>"
              title="Избранное">
              <i class="far fa-star"></i>
            </button>
          </td>
          <?php continue; ?>
        <?php endif; ?>
        <td class="ac-cell" data-col="<?= e($k) ?>">
          <?php
          // Тип поля нужен фронту только чтобы отличить числовой инпут от текстового.
          // JS сравнивает строго с 'numeric' (dashboard-init.js), поэтому
          // data-field-type="text" — это ~45 лишних атрибутов на строку, которые
          // ничего не значат: отсутствие атрибута читается как text.
          $isNumeric     = isset($NUMERIC_COLS) && in_array($k, $NUMERIC_COLS, true);
          $fieldTypeAttr = $isNumeric ? ' data-field-type="numeric"' : '';
          ?>
          <?php if ($k === 'email'): ?>
            <div class="editable-field-wrap" data-row-id="<?= (int)$r['id'] ?>" data-field="<?= e($k) ?>">
              <a href="mailto:<?= e($v) ?>" class="text-decoration-none field-value">
                <?= e($v) ?>
              </a>
            </div>
          <?php elseif ($k === 'login'): ?>
            <div class="editable-field-wrap" data-row-id="<?= (int)$r['id'] ?>" data-field="<?= e($k) ?>">
              <span class="fw-semibold field-value"><?= e((string)$v) ?></span>
            </div>
          <?php elseif ($k === 'password' || $k === 'email_password'): ?>
            <div class="pw-mask" data-row-id="<?= (int)$r['id'] ?>" data-field="<?= e($k) ?>">
              <?php if ($v === null || $v === ''): ?>
                <span class="pw-dots text-muted">(не задан)</span>
              <?php else: ?>
                <span class="pw-dots">••••••••</span>
              <?php endif; ?>
              <span class="pw-text d-none"><?= e((string)$v) ?></span>
            </div>
          <?php elseif ($k === 'token'): ?>
            <?php $clip = mb_substr((string)$v, 0, $TOKEN_CLIP, 'UTF-8') . '…'; ?>
            <span class="truncate mono" title="Нажмите для просмотра" data-clipped="1" data-title="Token" data-row-id="<?= (int)$r['id'] ?>" data-field="token">
              <?= e($clip) ?>
            </span>
          <?php elseif ($k === 'status'): ?>
            <?php
            // Семантический тон + дисплей
            $statusDisplay = ($v === null || $v === '') ? 'Пустой статус' : (string)$v;
            $cellTone      = $rowTone; // используем уже вычисленный для строки
            // Сохраняем legacy classes для backward-compat с существующим CSS
            $legacyClass = 'badge-default';
            if ($v === null || $v === '') {
              $legacyClass = 'badge-empty-status';
            } elseif ($cellTone === 'success') {
              $legacyClass = 'badge-new';
            } elseif ($cellTone === 'danger') {
              $legacyClass = 'badge-error_login';
            } elseif ($cellTone === 'warning') {
              $legacyClass = 'badge-add_selphi_true';
            }
            ?>
            <div class="editable-field-wrap" data-row-id="<?= (int)$r['id'] ?>" data-field="<?= e($k) ?>">
              <span class="badge <?= $legacyClass ?> field-value" data-tone="<?= e($cellTone) ?>"><?= e($statusDisplay) ?></span>
            </div>
          <?php elseif ($k === 'bundle'): ?>
            <?php
            // СВЯЗКА «КИНГ + РЕКЛАМНЫЕ КАБИНЕТЫ». Один и тот же номер стоит у
            // главного аккаунта и у всех его доноров, поэтому по нему видно всю
            // десятку. Номер связки — это номер главного аккаунта: строка, где
            // `id` совпадает с номером, и есть кинг.
            $этоКинг = (string)$v !== '' && (string)$v === (string)$r['id'];
            ?>
            <div class="editable-field-wrap" data-row-id="<?= (int)$r['id'] ?>" data-field="<?= e($k) ?>">
              <a href="?q=<?= urlencode((string)$v) ?>" class="text-decoration-none field-value"
                 title="Показать всю связку: главный аккаунт и его доноры">
                <i class="fas fa-link me-2"></i><?= e((string)$v) ?><?= $этоКинг ? ' <span class="badge badge-new">главный</span>' : '' ?>
              </a>
            </div>
          <?php elseif ($k === 'social_url' && preg_match('~^https?://~i', $v)): ?>
            <div class="editable-field-wrap" data-row-id="<?= (int)$r['id'] ?>" data-field="<?= e($k) ?>">
              <a href="<?= e($v) ?>" target="_blank" rel="noopener" class="text-decoration-none field-value">
                <i class="fas fa-external-link-alt me-2"></i><?= e($v) ?>
              </a>
            </div>
          <?php elseif ($isLong && strlen((string)$v) > $CLIP_LEN): ?>
            <?php // Полное значение НЕ кладём в DOM (вес страницы) — подгружается по требованию (data-clipped) ?>
            <?php $clip = mb_substr((string)$v, 0, $CLIP_LEN, 'UTF-8') . '…'; ?>
            <div class="editable-field-wrap" data-row-id="<?= (int)$r['id'] ?>" data-field="<?= e($k) ?>"<?= $fieldTypeAttr ?>>
              <span class="truncate mono field-value" data-clipped="1" data-title="<?= e($title) ?>">
                <?= e($clip) ?>
              </span>
            </div>
          <?php else: ?>
            <div class="editable-field-wrap" data-row-id="<?= (int)$r['id'] ?>" data-field="<?= e($k) ?>"<?= $fieldTypeAttr ?>>
              <span class="<?= $isLong ? 'truncate mono ' : '' ?>field-value"><?= e((string)$v) ?></span>
            </div>
          <?php endif; ?>
        </td>
      <?php endforeach; ?>
      <td class="ac-cell ac-cell--actions text-end" data-column="actions">
        <a class="btn-table-open" href="view.php?id=<?= (int)$r['id'] ?>">
          <i class="fas fa-arrow-right"></i> Открыть
        </a>
      </td>
    </tr>
  <?php endforeach; ?>
<?php endif; ?>
</tbody>
