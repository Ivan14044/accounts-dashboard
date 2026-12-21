<!-- Модальное окно результатов импорта -->
<style>
  /* Зелёная галочка в итоге загрузки (просьба владельца 08.12.2026: «такая
     же зелёная галочка красивая с анимацией», как у «Валидных» в окне
     проверки). Разметку рисует showImportResults() в dashboard-upload.js,
     движение — marks.drawIn / marks.cheer в validate-motion.js. Сам штрих
     галочки (.vld-mark, .vld-mark--valid) описан у окна проверки в
     templates/dashboard.php; здесь — круг, плитка и волна. Зелёный — только
     токены «валидного» --mac-ok*, готовых цветов нет: обе темы делают они. */
  .imp-tile__icon {
    display: inline-flex; align-items: center; justify-content: center;
    width: 40px; height: 40px; margin-bottom: 8px; border-radius: 10px;
    background: var(--mac-ok-soft);
  }
  .imp-tile__icon .vld-mark { width: 22px; height: 22px; stroke-width: 2.4; }
  .imp-tile--ok .imp-tile__num { color: var(--mac-ok); font-variant-numeric: tabular-nums; }
  .imp-done__badge {
    position: relative; display: flex; align-items: center; justify-content: center;
    width: 64px; height: 64px; margin: 2px auto 14px; border-radius: 50%;
    background: var(--mac-ok-soft); box-shadow: inset 0 0 0 1.5px var(--mac-ok-glow);
  }
  .imp-done__badge .vld-mark { width: 34px; height: 34px; stroke-width: 2.3; }
  /* Волна: в покое не видна, двигается только анимацией из скрипта */
  .imp-done__badge .vld-ripple {
    position: absolute; inset: 0; border-radius: inherit; pointer-events: none;
    background: var(--mac-ok-soft); box-shadow: 0 0 0 2px var(--mac-ok-glow); opacity: 0;
  }
  .imp-done__sparks { position: absolute; left: -100%; top: -100%; width: 300%; height: 300%; pointer-events: none; }
</style>
<div class="modal fade" id="importResultsModal" tabindex="-1" aria-labelledby="importResultsTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="importResultsTitle">
          <i class="fas fa-check-circle text-success me-2"></i>
          Результаты импорта аккаунтов
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body" id="importResultsBody">
        <!-- Контент загружается через JS -->
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary" data-bs-dismiss="modal">
          <i class="fas fa-check me-2"></i>Закрыть
        </button>
      </div>
    </div>
  </div>
</div>
