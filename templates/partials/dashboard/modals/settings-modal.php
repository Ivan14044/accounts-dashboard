<!-- Модалка настроек -->
<div class="modal fade" id="settingsModal" tabindex="-1" aria-labelledby="settingsModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="settingsModalTitle">
          <i class="fas fa-cog me-2"></i>Настройки дашборда
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body">
        <div class="row gy-4">
          <div class="col-md-6">
            <h6 class="mb-3">
              <i class="fas fa-columns me-2"></i>Видимые колонки
            </h6>
            <div class="mb-2">
              <input type="text" class="form-control form-control-sm settings-search"
                     id="columnSearch" aria-label="Поиск колонок" placeholder="Поиск колонок…" data-target=".column-settings">
            </div>
            <div class="d-flex justify-content-between align-items-center mb-2">
              <small class="text-muted settings-counter" data-target=".column-toggle" id="columnCounter"></small>
              <div class="btn-group btn-group-sm">
                <button type="button" class="btn btn-outline-secondary btn-select-all" data-target=".column-toggle" title="Выбрать все">
                  <i class="fas fa-check-double"></i>
                </button>
                <button type="button" class="btn btn-outline-secondary btn-deselect-all" data-target=".column-toggle" title="Снять все">
                  <i class="fas fa-times"></i>
                </button>
              </div>
            </div>
            <div class="column-settings" style="max-height: 350px; overflow-y: auto;">
              <?php foreach ($ALL_COLUMNS as $k => $title): ?>
              <div class="form-check">
                <input class="form-check-input column-toggle" type="checkbox"
                       value="<?= e($k) ?>" id="col_<?= e($k) ?>"
                       data-col="<?= e($k) ?>" checked>
                <label class="form-check-label" for="col_<?= e($k) ?>">
                  <?= e($title) ?>
                </label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="col-md-6">
            <h6 class="mb-3">
              <i class="fas fa-eye me-2"></i>Видимые карточки статистики
            </h6>
            <div class="mb-2">
              <input type="text" class="form-control form-control-sm settings-search"
                     id="cardSearch" aria-label="Поиск карточек" placeholder="Поиск карточек…" data-target=".card-settings">
            </div>
            <div class="d-flex justify-content-between align-items-center mb-2">
              <small class="text-muted settings-counter" data-target=".card-toggle" id="cardCounter"></small>
              <div class="btn-group btn-group-sm">
                <button type="button" class="btn btn-outline-secondary btn-select-all" data-target=".card-toggle" title="Выбрать все">
                  <i class="fas fa-check-double"></i>
                </button>
                <button type="button" class="btn btn-outline-secondary btn-deselect-all" data-target=".card-toggle" title="Снять все">
                  <i class="fas fa-times"></i>
                </button>
              </div>
            </div>
            <div class="card-settings" style="max-height: 350px; overflow-y: auto;">
              <div class="form-check">
                <input class="form-check-input card-toggle" type="checkbox"
                       value="total" id="card_total" data-card="total" checked>
                <label class="form-check-label" for="card_total">
                  Общее количество
                </label>
              </div>
              <?php /* Пользовательские карточки, включая Email + 2FA, управляются
                       в своём разделе ниже. Серверная заготовка удаляется при
                       загрузке и не должна попадать в счётчик или массовый выбор. */ ?>
              <?php
              $statusIndex = 0;
              foreach ($byStatus as $stName => $cnt):
                  $cardKey = status_card_key((string)$stName);
                  $statusIndex++;
              ?>
              <div class="form-check">
                <input class="form-check-input card-toggle" type="checkbox"
                       value="<?= e($cardKey) ?>" id="card_status_<?= $statusIndex ?>"
                       data-card="<?= e($cardKey) ?>" checked>
                <label class="form-check-label" for="card_status_<?= $statusIndex ?>">
                  <?= $cardKey === 'empty_status' ? 'Пустые статусы' : e($stName) ?> <span class="badge bg-secondary ms-2"><?= format_count((int)$cnt) ?></span>
                </label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
        
        <!-- Секция кастомных карточек -->
        <div class="row mt-4">
          <div class="col-12">
            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
              <h6 class="mb-0">
                <i class="fas fa-magic me-2"></i>Кастомные карточки статистики
              </h6>
              <button type="button" class="btn btn-sm btn-primary flex-shrink-0" data-bs-toggle="modal" data-bs-target="#customCardModal" id="addCustomCardBtn">
                <i class="fas fa-plus me-1"></i>Создать карточку
              </button>
            </div>
            <div id="customCardsList" class="border rounded p-3" style="max-height: 300px; overflow-y: auto;">
              <div class="text-muted text-center">Загрузка...</div>
            </div>
          </div>
        </div>
        
        <!-- Секция: Внешний вид → Плотность строк -->
        <div class="row mt-4">
          <div class="col-12">
            <h6 class="mb-3">
              <i class="fas fa-th-list me-2" aria-hidden="true"></i>Внешний вид
            </h6>
            <div class="settings-density">
              <label class="form-label fw-medium d-block mb-2">Плотность строк таблицы</label>
              <div class="density-toggle density-toggle--lg" role="group" aria-label="Плотность строк">
                <button type="button" class="density-toggle__btn" data-density="comfortable" aria-pressed="true">
                  <i class="fas fa-grip-lines" aria-hidden="true"></i>
                  <span class="density-toggle__label">Просторно</span>
                </button>
                <button type="button" class="density-toggle__btn" data-density="cozy" aria-pressed="false">
                  <i class="fas fa-bars" aria-hidden="true"></i>
                  <span class="density-toggle__label">Средне</span>
                </button>
                <button type="button" class="density-toggle__btn" data-density="compact" aria-pressed="false">
                  <i class="fas fa-align-justify" aria-hidden="true"></i>
                  <span class="density-toggle__label">Компактно</span>
                </button>
              </div>
              <p class="text-muted small mt-2 mb-0">
                Применяется сразу и запоминается на этом устройстве.
              </p>
            </div>
          </div>
        </div>


      </div>
      <div class="modal-footer">
        <span id="settingsSaveStatus" class="text-muted small me-auto" role="status" aria-live="polite">Изменения сохраняются автоматически.</span>
        <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Готово</button>
      </div>
    </div>
  </div>
</div>
