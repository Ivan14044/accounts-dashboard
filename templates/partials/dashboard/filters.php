<?php require_once __DIR__ . '/../../../includes/Utils.php'; /* e(), format_count() — партиал самодостаточен */ ?>
<?php require_once __DIR__ . '/../../../includes/AnimatedIcons.php'; /* значки с движением */ ?>
<?php
// Пустая граница диапазона не равна нулю. В частности, «до 0» —
// полезный фильтр для поля количества, его тоже можно снять крестиком.
$rangeLabel = static function ($from, $to): string {
    if ((string)$from === '') return 'до ' . $to;
    if ((string)$to === '') return 'от ' . $from;
    return $from . '–' . $to;
};
?>
  <!-- Фильтры (Современный дизайн) -->
  <div class="filters-modern">
    <!-- Заголовок -->
    <div class="filters-modern-header">
      <div class="filters-modern-header-left">
        <div class="filters-modern-icon">
          <?= AnimatedIcons::html('funnel') ?>
        </div>
        <span class="filters-modern-title">Фильтры</span>
        <span class="filters-modern-badge" style="<?= $activeFiltersCount > 0 ? '' : 'display:none' ?>"><?= (int)$activeFiltersCount ?></span>
      </div>
      <div class="filters-modern-actions" id="filtersActionsContainer">
        <div id="savedFiltersContainer" style="display: inline-block; margin-right: 8px;"></div>
        <?php /* Кнопка сворачивает/разворачивает тело блока. Синей (primary)
                 она быть не должна: на странице один главный призыв к действию —
                 «Добавить аккаунт», а два синих пятна спорят друг с другом.
                 Шеврон поворачивается так же, как у «Дополнительных фильтров». */ ?>
        <button class="filters-modern-btn" type="button" data-bs-toggle="collapse" data-bs-target="#filtersBody" aria-expanded="true" aria-controls="filtersBody">
          <?= AnimatedIcons::html('sliders') ?>
          <span class="d-none d-md-inline">Настроить</span>
          <i class="fas fa-chevron-down filters-modern-btn__chevron" aria-hidden="true"></i>
        </button>
      </div>
    </div>

    <!-- Активные фильтры (Chips) -->
    <div class="active-filters-section <?= $activeFiltersCount > 0 ? 'has-filters' : '' ?>" id="activeFiltersSection">
      <div class="active-filters-header">
        <div class="active-filters-label">Активные фильтры</div>
        <button type="button" class="btn btn-sm btn-outline-danger active-filters-reset-btn" id="resetAllFiltersBtn"
                style="<?= $activeFiltersCount > 0 ? '' : 'visibility:hidden' ?>"
                title="Сбросить все фильтры">
          <i class="fas fa-times-circle me-1"></i>Сбросить все
        </button>
      </div>
      <?php /*
        У крестиков .filter-chip-remove НЕТ inline onclick — и добавлять его нельзя.
        Клики ловит делегированный обработчик в assets/js/filters-modern.js: он берёт
        фильтр из data-filter (и статус из data-status-value) и зовёт removeFilterChip /
        removeStatusChip. Пока onclick тут был, на один клик приходилось ДВА вызова —
        inline и делегированный, — то есть два запроса refresh.php, первый из которых
        тут же отменялся abort'ом второго. Чипы, которые перерисовывает из JS
        renderActiveFiltersFromUrl(), inline onclick не имеют и всегда жили на
        делегировании: серверная разметка просто расходилась с клиентской.
        Инвариант стережёт tests/test_filter_chip_refresh.php.
      */ ?>
      <div class="active-filters-list" id="activeFiltersList">
        <?php if ($q !== ''): ?>
        <div class="filter-chip" data-filter="q">
          <i class="fas fa-search filter-chip-icon"></i>
          <span>Поиск: "<?= e(mb_substr($q, 0, 20)) ?><?= mb_strlen($q) > 20 ? '...' : '' ?>"</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php foreach ($statusArray as $selectedStatus): ?>
        <div class="filter-chip" data-filter="status" data-status-value="<?= e($selectedStatus) ?>">
          <i class="fas fa-tag filter-chip-icon"></i>
          <span><?= e($selectedStatus) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endforeach; ?>
        
        <?php if (!empty($emptyStatusParam)): ?>
        <div class="filter-chip" data-filter="status" data-status-value="__empty__">
          <i class="fas fa-exclamation-triangle filter-chip-icon"></i>
          <span>Пустой статус</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if ($hasEmailParam !== ''): ?>
        <div class="filter-chip" data-filter="has_email">
          <i class="fas fa-envelope filter-chip-icon"></i>
          <span>Есть Email</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if ($hasTwoFaParam !== ''): ?>
        <div class="filter-chip" data-filter="has_two_fa">
          <i class="fas fa-shield-alt filter-chip-icon"></i>
          <span>Есть 2FA</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($hasTokenParam ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="has_token">
          <i class="fas fa-key filter-chip-icon"></i>
          <span>Есть Token</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($hasFanPageParam ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="has_fan_page">
          <i class="fas fa-flag filter-chip-icon"></i>
          <span>Есть Fan Page</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>

        <?php if (isset($ALL_COLUMNS['year_fan_page_1']) && (($fpYearFrom ?? '') !== '' || ($fpYearTo ?? '') !== '')): ?>
        <div class="filter-chip" data-filter="fp_year">
          <i class="fas fa-flag filter-chip-icon"></i>
          <span>Год FP: <?= e($rangeLabel($fpYearFrom ?? '', $fpYearTo ?? '')) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($pharmaFrom ?? '') !== '' || ($pharmaTo ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="pharma">
          <i class="fas fa-pills filter-chip-icon"></i>
          <span>Pharma: <?= e($rangeLabel($pharmaFrom ?? '', $pharmaTo ?? '')) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($hasAvatarParam ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="has_avatar">
          <i class="fas fa-image filter-chip-icon"></i>
          <span>Есть Аватар</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($hasPasswordParam ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="has_password">
          <i class="fas fa-lock filter-chip-icon"></i>
          <span>Есть Пароль</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (isset($ALL_COLUMNS['bm']) && (($bmFrom ?? '') !== '' || ($bmTo ?? '') !== '')): ?>
        <div class="filter-chip" data-filter="bm_range">
          <i class="fas fa-briefcase filter-chip-icon"></i>
          <span>БМ: <?= e($rangeLabel($bmFrom ?? '', $bmTo ?? '')) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>

        <?php
        // Chip для статуса БМ — показываем если выбран конкретный режим (не any и не пусто)
        $bmStatusLabels = ['has_valid' => 'БМ: есть валидный', 'has_ban' => 'БМ: есть в бане', 'only_valid' => 'БМ: только валидные'];
        if (isset($bmStatus) && $bmStatus !== '' && $bmStatus !== 'any' && isset($bmStatusLabels[$bmStatus])):
        ?>
        <div class="filter-chip" data-filter="bm_status">
          <i class="fas fa-briefcase filter-chip-icon"></i>
          <span><?= e($bmStatusLabels[$bmStatus]) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($favoritesOnlyParam ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="favorites_only">
          <i class="fas fa-star filter-chip-icon" style="color: var(--color-warning);"></i>
          <span>Только избранные</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($hasCoverParam ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="has_cover">
          <i class="fas fa-image filter-chip-icon"></i>
          <span>Есть Обложка</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($fullFilledParam ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="full_filled">
          <i class="fas fa-check-circle filter-chip-icon"></i>
          <span>Полностью заполненные</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($friendsFrom ?? '') !== '' || ($friendsTo ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="friends">
          <i class="fas fa-users filter-chip-icon"></i>
          <span>Друзья: <?= e($rangeLabel($friendsFrom ?? '', $friendsTo ?? '')) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($yearCreatedFrom ?? '') !== '' || ($yearCreatedTo ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="year_created">
          <i class="fas fa-calendar filter-chip-icon"></i>
          <span>Год: <?= e($rangeLabel($yearCreatedFrom ?? '', $yearCreatedTo ?? '')) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($limitRkFrom ?? '') !== '' || ($limitRkTo ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="limit_rk">
          <i class="fas fa-chart-line filter-chip-icon"></i>
          <span>Limit RK: <?= e($rangeLabel($limitRkFrom ?? '', $limitRkTo ?? '')) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($statusMarketplace ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="status_marketplace">
          <i class="fas fa-store filter-chip-icon"></i>
          <span>Marketplace: <?= e($statusMarketplace) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($currencyFilter ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="currency">
          <i class="fas fa-coins filter-chip-icon"></i>
          <span>Currency: <?= e($currencyFilter) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($geoFilter ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="geo">
          <i class="fas fa-globe filter-chip-icon"></i>
          <span>Geo: <?= e($geoFilter === '__empty__' ? 'Не указано' : $geoFilter) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
        
        <?php if (($hasPasskeyParam ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="has_passkey">
          <i class="fas fa-fingerprint filter-chip-icon"></i>
          <span>Есть Passkey</span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>

        <?php
        // Chip телефона: показываем только для двух осмысленных значений.
        // Любое другое (в том числе пустое) означает «фильтр не выбран».
        $phoneRemovedLabels = ['yes' => 'Телефон удалён', 'no' => 'Телефон не удалён'];
        if (isset($phoneRemovedLabels[$phoneRemovedParam ?? ''])):
        ?>
        <div class="filter-chip" data-filter="phone_removed">
          <i class="fas fa-phone-slash filter-chip-icon"></i>
          <span><?= e($phoneRemovedLabels[$phoneRemovedParam]) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>

        <?php if (($statusRkFilter ?? '') !== ''): ?>
        <div class="filter-chip" data-filter="status_rk">
          <i class="fas fa-tag filter-chip-icon"></i>
          <span>Status RK: <?= e($statusRkFilter === '__empty__' ? 'Не указано' : $statusRkFilter) ?></span>
          <button class="filter-chip-remove" title="Удалить">&times;</button>
        </div>
        <?php endif; ?>
      </div>
    </div>

    <?php /* Объявление «обновляем / обновлено / не удалось» для экранного диктора.
             Жило внутри подписи «Активные фильтры», и с тех пор как пустой блок
             прячется целиком (06.12.2026), ошибка обновления пропала бы вместе с
             ним. Теперь отдельно: обычные объявления невидимы глазу (их и так
             видно по таблице), ошибка — видна строкой (класс is-error ставит
             modules/dashboard-refresh.js). */ ?>
    <p class="results-feedback" id="resultsFeedback" role="status" aria-live="polite"></p>

    <!-- Тело фильтров -->
    <div id="filtersBody" class="collapse show">
      <div class="filters-modern-body">
        <form method="get" id="filtersForm">
          <?php /* Первая строка фильтров: поиск, статус и размер страницы стоят
                   рядом. Раньше это были три блока друг под другом, и вместе с
                   подписями они съедали ~200px до того, как начиналось хоть
                   что-то полезное. На узком экране строка сама переносится. */ ?>
          <div class="filters-primary-row">
          <!-- Поисковая строка -->
          <div class="search-field-modern">
            <label class="search-field-modern-label">
              <i class="fas fa-search me-1"></i>Поиск по всем полям
            </label>
            <div class="search-input-wrapper">
              <input 
                type="search" 
                name="q" 
                class="search-input-modern" 
                placeholder="логин, email, имя, фамилия, id..." 
                value="<?= e($q) ?>"
                id="modernSearchInput"
                aria-label="Поиск по всем полям"
                autocapitalize="off"
                autocorrect="off"
                spellcheck="false"
                enterkeyhint="search"
                autocomplete="off">
              <i class="fas fa-search search-input-icon"></i>
              <button type="button" class="search-input-clear" onclick="clearSearch()" title="Очистить" aria-label="Очистить поиск по всем полям">
                <i class="fas fa-times" aria-hidden="true"></i>
              </button>
            </div>
          </div>
          
          <!-- Статусы (Dropdown). Поведение списка — assets/js/modules/status-filter.js:
               щелчок по названию показывает только этот статус, галочка добавляет
               к выбранным, булавка закрепляет наверху. -->
          <?php
            // Партиал не полагается на scope: без массива status_filter_label() упала бы с TypeError.
            $statusArray = isset($statusArray) && is_array($statusArray) ? $statusArray : [];
            $statuses = isset($statuses) && is_array($statuses) ? $statuses : [];
            $statusLabel = status_filter_label($statusArray, ($emptyStatusParam ?? '') !== '');
          ?>
          <div class="form-group-modern">
            <label class="search-field-modern-label">
              <i class="fas fa-tag me-1"></i>Статус
            </label>
            <div class="dropdown w-100">
              <button class="btn btn-outline-secondary dropdown-toggle w-100 text-start d-flex justify-content-between align-items-center"
                      type="button"
                      id="statusDropdown"
                      data-bs-toggle="dropdown"
                      aria-expanded="false"
                      title="<?= e($statusLabel) ?>"
                      style="height: 40px; border-radius: var(--radius-lg);">
                <span id="statusDropdownLabel" class="text-truncate"><?= e($statusLabel) ?></span>
              </button>
              <div class="dropdown-menu p-2 status-dropdown-menu" aria-labelledby="statusDropdown" style="min-width: 320px; max-height: 450px; overflow-y: auto;">
                <?php if (count($statuses) > 8): ?>
                <div class="mb-2 px-1">
                  <!-- Крестик очистки живёт ВНУТРИ поля: показывается только когда
                       в поле что-то набрано (CSS :not(:placeholder-shown)), поэтому
                       JS не нужен для его появления. -->
                  <div class="status-search-wrap">
                    <input type="text" class="form-control form-control-sm status-search-input" id="statusSearch" placeholder="Найти статус — можно по-русски" autocomplete="off" aria-label="Найти статус">
                    <button type="button" class="status-search-clear" id="statusSearchClear" aria-label="Очистить поиск по статусам" title="Очистить">
                      <i class="fas fa-times"></i>
                    </button>
                  </div>
                </div>
                <?php endif; ?>

                <div class="d-flex gap-2 mb-2 pb-2 border-bottom">
                  <button type="button" class="btn btn-sm btn-outline-primary flex-fill" id="selectAllStatusesBtn">
                    <i class="fas fa-check-double"></i> Все
                  </button>
                  <button type="button" class="btn btn-sm btn-outline-secondary flex-fill" id="clearAllStatusesBtn">
                    <i class="fas fa-times"></i> Очистить
                  </button>
                </div>

                <span id="statusPinLive" class="visually-hidden" aria-live="polite"></span>

                <!-- Чекбокс для пустых статусов -->
                <div class="form-check status-checkbox-item status-empty-item mb-2 pb-2 border-bottom">
                  <input class="form-check-input status-checkbox" type="checkbox" value="1" id="status_empty" name="empty_status" title="Добавить к выбранным" <?= ($emptyStatusParam??'')!=='' ? 'checked' : '' ?>>
                  <label class="form-check-label w-100 d-flex justify-content-between align-items-center" for="status_empty" title="Показать только аккаунты без статуса">
                    <span><i class="fas fa-exclamation-triangle text-warning me-1"></i>Пустой статус</span>
                    <span class="badge bg-secondary status-count" data-status="__empty__">
                      <?= isset($byStatus['']) ? format_count($byStatus['']) : 0 ?>
                    </span>
                  </label>
                </div>

                <!-- Разделы раскладывает modules/status-filter.js ПЕРЕНОСОМ строк:
                     каждый статус живёт одной строкой, копий нет. Закреплённые и
                     недавние хранятся в браузере, поэтому сервер кладёт всё в
                     «Все статусы», а без JS список работает как раньше. -->
                <div class="status-section" data-status-section="pinned" hidden>
                  <div class="status-section-title"><i class="fas fa-thumbtack" aria-hidden="true"></i>Закреплённые</div>
                  <p class="status-section-hint" data-status-hint hidden>Нажмите <i class="fas fa-thumbtack" aria-hidden="true"></i> у статуса — он встанет сюда</p>
                  <div class="status-section-list" role="group" aria-label="Закреплённые статусы"></div>
                </div>
                <div class="status-section" data-status-section="recent" hidden>
                  <div class="status-section-title"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i>Недавние</div>
                  <div class="status-section-list" role="group" aria-label="Недавние статусы"></div>
                </div>
                <div class="status-section" data-status-section="all">
                  <div class="status-section-title" hidden>Все статусы</div>
                  <div class="status-section-list" role="group" aria-label="Все статусы">
                <?php foreach ($statuses as $stIndex => $st):
                    // Индекс в id: у разных статусов замена символов на «_» может дать одно и то же.
                    $stId = 'status_' . $stIndex . '_' . preg_replace('/[^a-zA-Z0-9]/', '_', $st); ?>
                <div class="form-check status-checkbox-item" data-status-value="<?= e($st) ?>">
                  <input class="form-check-input status-checkbox" type="checkbox" value="<?= e($st) ?>" id="<?= e($stId) ?>" name="status[]" title="Добавить к выбранным" <?= in_array($st, $statusArray, true) ? 'checked' : '' ?>>
                  <label class="form-check-label w-100 d-flex justify-content-between align-items-center" for="<?= e($stId) ?>" title="Показать только этот статус">
                    <span class="status-name"><?= e($st) ?></span>
                    <span class="badge bg-secondary status-count" data-status="<?= e($st) ?>"><?= isset($byStatus[$st]) ? format_count($byStatus[$st]) : 0 ?></span>
                  </label>
                  <button type="button" class="status-pin-btn" aria-pressed="false" aria-label="Закрепить статус <?= e($st) ?>" title="Закрепить наверху"><i class="fas fa-thumbtack" aria-hidden="true"></i></button>
                </div>
                <?php endforeach; ?>
                  </div>
                </div>
                <p class="status-section-nothing" data-status-nothing hidden>Ничего не нашлось</p>
              </div>
            </div>
          </div>

            <!-- Записей на странице -->
            <div class="form-group-modern filters-per-page">
              <label class="search-field-modern-label" for="perPageSelect">
                <i class="fas fa-list-ol me-1"></i>На странице
              </label>
              <select name="per_page" id="perPageSelect" class="form-select">
                <?php foreach ([25,50,100,200] as $__pp): ?>
                  <option value="<?= $__pp ?>" <?= $perPage===$__pp ? 'selected' : '' ?>><?= $__pp ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div><!-- /.filters-primary-row -->

          <!-- Быстрые фильтры (Toggle Switches) -->
          <div class="quick-filters-section">
            <label class="quick-filters-label">
              <i class="fas fa-bolt me-1"></i>Быстрые фильтры
            </label>
            <div class="quick-filters-grid">
              <!-- Email -->
              <div class="toggle-switch-wrapper <?= $hasEmailParam !== '' ? 'active' : '' ?>">
                <div class="toggle-switch-label-group">
                  <i class="fas fa-envelope toggle-switch-icon"></i>
                  <span class="toggle-switch-label">Email</span>
                </div>
                <label class="toggle-switch">
                  <input type="checkbox" aria-label="Есть email" name="has_email" value="1" <?= $hasEmailParam !== '' ? 'checked' : '' ?>>
                  <span class="toggle-switch-slider"></span>
                </label>
              </div>
              
              <!-- 2FA -->
              <div class="toggle-switch-wrapper <?= $hasTwoFaParam !== '' ? 'active' : '' ?>">
                <div class="toggle-switch-label-group">
                  <i class="fas fa-shield-alt toggle-switch-icon"></i>
                  <span class="toggle-switch-label">2FA</span>
                </div>
                <label class="toggle-switch">
                  <input type="checkbox" aria-label="Есть двухфакторная аутентификация" name="has_two_fa" value="1" <?= $hasTwoFaParam !== '' ? 'checked' : '' ?>>
                  <span class="toggle-switch-slider"></span>
                </label>
              </div>
              
              <!-- Token -->
              <div class="toggle-switch-wrapper <?= ($hasTokenParam ?? '') !== '' ? 'active' : '' ?>">
                <div class="toggle-switch-label-group">
                  <i class="fas fa-key toggle-switch-icon"></i>
                  <span class="toggle-switch-label">Token</span>
                </div>
                <label class="toggle-switch">
                  <input type="checkbox" aria-label="Есть токен" name="has_token" value="1" <?= ($hasTokenParam ?? '') !== '' ? 'checked' : '' ?>>
                  <span class="toggle-switch-slider"></span>
                </label>
              </div>
              
              <!-- Fan Page: тумблер, а под ним — инлайн-диапазон года создания
                   страницы. Год живёт РЯДОМ с тумблером, а не в «Дополнительных
                   фильтрах»: раньше поля выскакивали в другом разделе, и было
                   неочевидно, откуда они взялись (правка UX 15.09.2026). -->
              <?php
              $fpHasYearCols = isset($ALL_COLUMNS['year_fan_page_1']);
              $fpActive = ($hasFanPageParam ?? '') !== '';
              $fpYearOn = $fpActive || ($fpYearFrom ?? '') !== '' || ($fpYearTo ?? '') !== '';
              ?>
              <div class="fp-quick-cell <?= ($fpHasYearCols && $fpYearOn) ? 'expanded' : '' ?>" id="fpQuickCell">
                <div class="toggle-switch-wrapper <?= $fpActive ? 'active' : '' ?>">
                  <div class="toggle-switch-label-group">
                    <i class="fas fa-flag toggle-switch-icon"></i>
                    <span class="toggle-switch-label">Fan Page</span>
                  </div>
                  <label class="toggle-switch">
                    <input type="checkbox" aria-label="Есть Fan Page" name="has_fan_page" value="1" <?= $fpActive ? 'checked' : '' ?>>
                    <span class="toggle-switch-slider"></span>
                  </label>
                </div>
                <?php if ($fpHasYearCols): ?>
                <div class="fp-year-inline" id="fpYearInline"<?= $fpYearOn ? '' : ' hidden' ?>>
                  <span class="fp-year-inline-label" title="Год создания Fan Page"><i class="fas fa-calendar-alt"></i><span class="fp-year-inline-label-text">Год создания страницы</span></span>
                  <div class="fp-year-inline-inputs">
                    <input type="number" inputmode="numeric" class="range-input-modern" name="fp_year_from" aria-label="Год создания Fan Page от" placeholder="От" min="2004" max="2100" step="1" value="<?= e($fpYearFrom ?? '') ?>">
                    <span class="range-separator">—</span>
                    <input type="number" inputmode="numeric" class="range-input-modern" name="fp_year_to" aria-label="Год создания Fan Page до" placeholder="До" min="2004" max="2100" step="1" value="<?= e($fpYearTo ?? '') ?>">
                  </div>
                </div>
                <?php endif; ?>
              </div>
              
              <?php if (isset($ALL_COLUMNS['avatar'])): ?>
              <!-- Avatar -->
              <div class="toggle-switch-wrapper <?= ($hasAvatarParam ?? '') !== '' ? 'active' : '' ?>">
                <div class="toggle-switch-label-group">
                  <i class="fas fa-user-circle toggle-switch-icon"></i>
                  <span class="toggle-switch-label">Avatar</span>
                </div>
                <label class="toggle-switch">
                  <input type="checkbox" aria-label="Есть аватар" name="has_avatar" value="1" <?= ($hasAvatarParam ?? '') !== '' ? 'checked' : '' ?>>
                  <span class="toggle-switch-slider"></span>
                </label>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['passkey'])): ?>
              <!-- Passkey -->
              <div class="toggle-switch-wrapper <?= ($hasPasskeyParam ?? '') !== '' ? 'active' : '' ?>">
                <div class="toggle-switch-label-group">
                  <i class="fas fa-fingerprint toggle-switch-icon"></i>
                  <span class="toggle-switch-label">Passkey</span>
                </div>
                <label class="toggle-switch">
                  <input type="checkbox" aria-label="Есть Passkey" name="has_passkey" value="1" <?= ($hasPasskeyParam ?? '') !== '' ? 'checked' : '' ?>>
                  <span class="toggle-switch-slider"></span>
                </label>
              </div>
              <?php endif; ?>

              <!-- Password -->
              <div class="toggle-switch-wrapper <?= ($hasPasswordParam ?? '') !== '' ? 'active' : '' ?>">
                <div class="toggle-switch-label-group">
                  <i class="fas fa-lock toggle-switch-icon"></i>
                  <span class="toggle-switch-label">Password</span>
                </div>
                <label class="toggle-switch">
                  <input type="checkbox" aria-label="Есть пароль" name="has_password" value="1" <?= ($hasPasswordParam ?? '') !== '' ? 'checked' : '' ?>>
                  <span class="toggle-switch-slider"></span>
                </label>
              </div>
              
              <!-- Избранное -->
              <div class="toggle-switch-wrapper <?= ($favoritesOnlyParam ?? '') !== '' ? 'active' : '' ?>">
                <div class="toggle-switch-label-group">
                  <i class="fas fa-star toggle-switch-icon" style="color: var(--color-warning);"></i>
                  <span class="toggle-switch-label">Избранное</span>
                </div>
                <label class="toggle-switch">
                  <input type="checkbox" aria-label="Только избранное" name="favorites_only" value="1" <?= ($favoritesOnlyParam ?? '') !== '' ? 'checked' : '' ?>>
                  <span class="toggle-switch-slider"></span>
                </label>
              </div>
            </div>
          </div>

          <!-- Дополнительные фильтры (Диапазоны) - Всегда видимые -->
          <?php 
          $hasRangeFilters = isset($ALL_COLUMNS['scenario_pharma']) || 
                            isset($ALL_COLUMNS['quantity_friends']) || 
                            isset($ALL_COLUMNS['year_created']) ||
                            isset($ALL_COLUMNS['limit_rk']) ||
                            isset($ALL_COLUMNS['currency']) ||
                            isset($ALL_COLUMNS['geo']) ||
                            isset($ALL_COLUMNS['status_rk']) ||
                            isset($ALL_COLUMNS['status_marketplace']) ||
                            isset($ALL_COLUMNS['phone_removed']) ||
                            isset($ALL_COLUMNS['bm']);
          ?>
          
          <?php
          /* Блок дополнительных фильтров открыт при загрузке страницы ВСЕГДА
             (владелец пользуется им постоянно, и закрытый по умолчанию блок
             приходилось открывать после каждой перезагрузки). Свернуть его
             по-прежнему можно кнопкой, но это состояние не запоминается.
             $rangeFiltersActive считается только ради числа на кнопке: сколько
             из этих фильтров сейчас задано. */
          $rangeFilterValues = [
              $pharmaFrom ?? '', $pharmaTo ?? '',
              $friendsFrom ?? '', $friendsTo ?? '',
              $bmFrom ?? '', $bmTo ?? '',
              $yearCreatedFrom ?? '', $yearCreatedTo ?? '',
              $limitRkFrom ?? '', $limitRkTo ?? '',
              $statusMarketplace ?? '', $currencyFilter ?? '', $geoFilter ?? '',
              $statusRkFilter ?? '',
          ];
          $bmStatusValue = $bmStatus ?? '';
          if ($bmStatusValue !== '' && $bmStatusValue !== 'any') {
              $rangeFilterValues[] = $bmStatusValue;
          }
          $phoneRemovedValue = $phoneRemovedParam ?? '';
          if ($phoneRemovedValue === 'yes' || $phoneRemovedValue === 'no') {
              $rangeFilterValues[] = $phoneRemovedValue;
          }
          $rangeFiltersActive = 0;
          foreach ($rangeFilterValues as $__v) {
              if ($__v !== '' && $__v !== null) { $rangeFiltersActive++; }
          }
          ?>
          <?php if ($hasRangeFilters): ?>
          <div class="range-filters-section">
            <button class="range-filters-toggle" type="button"
                    data-bs-toggle="collapse" data-bs-target="#rangeFiltersBody"
                    aria-expanded="true"
                    aria-controls="rangeFiltersBody">
              <?= AnimatedIcons::html('sliders') ?>
              <span>Дополнительные фильтры</span>
              <span class="range-filters-count" <?= $rangeFiltersActive > 0 ? '' : 'hidden' ?>><?= (int)$rangeFiltersActive ?></span>
              <i class="fas fa-chevron-down range-filters-chevron" aria-hidden="true"></i>
            </button>
            <div class="collapse show" id="rangeFiltersBody">
            <div class="range-filters-grid">
              <?php if (isset($ALL_COLUMNS['scenario_pharma'])): ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-pills"></i>
                  Сценарий фарма
                </div>
                <div class="range-inputs">
                  <input type="number" inputmode="numeric" class="range-input-modern" name="pharma_from" placeholder="От" min="0" max="50" step="1" value="<?= e($pharmaFrom) ?>">
                  <span class="range-separator">—</span>
                  <input type="number" inputmode="numeric" class="range-input-modern" name="pharma_to" placeholder="До" min="0" max="50" step="1" value="<?= e($pharmaTo) ?>">
                </div>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['quantity_friends'])): ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-user-friends"></i>
                  Количество друзей
                </div>
                <div class="range-inputs">
                  <input type="number" inputmode="numeric" class="range-input-modern" name="friends_from" placeholder="От" min="0" max="1000" step="1" value="<?= e($friendsFrom) ?>">
                  <span class="range-separator">—</span>
                  <input type="number" inputmode="numeric" class="range-input-modern" name="friends_to" placeholder="До" min="0" max="1000" step="1" value="<?= e($friendsTo) ?>">
                </div>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['bm'])): ?>
              <?php
              $hasBmStatusCols = isset($ALL_COLUMNS['status_bm_1']) || isset($ALL_COLUMNS['status_bm_2'])
                              || isset($ALL_COLUMNS['status_bm_3']) || isset($ALL_COLUMNS['status_bm_4']);
              $currentBmStatus = $bmStatus ?? '';
              ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-briefcase"></i>
                  Количество БМ
                </div>
                <div class="range-inputs">
                  <input type="number" inputmode="numeric" id="bm_from" class="range-input-modern" name="bm_from" placeholder="От" min="0" step="1" value="<?= e($bmFrom ?? '') ?>">
                  <span class="range-separator">—</span>
                  <input type="number" inputmode="numeric" id="bm_to" class="range-input-modern" name="bm_to" placeholder="До" min="0" step="1" value="<?= e($bmTo ?? '') ?>">
                </div>
              </div>
              <?php if ($hasBmStatusCols): ?>
              <?php
              // Статус БМ — отдельной ячейкой сетки, как все остальные фильтры.
              // Раньше он жил внутри ячейки «Количество БМ» с подписью «Статус»:
              // переносился под поля «От/До», растил строку сетки, и по подписи
              // было не понять, что это фильтр именно по БМ (жалоба владельца
              // 2026-09-26: «не вижу, где фильтр БМ, и криво отображается»).
              ?>
              <div class="range-filter-group">
                <div class="range-filter-label" id="bmStatusLabel">
                  <i class="fas fa-shield-alt"></i>
                  Статус БМ
                </div>
                <div class="range-inputs">
                  <select id="bm_status" name="bm_status" class="form-select form-select-sm w-100" aria-labelledby="bmStatusLabel">
                    <option value="any"<?= $currentBmStatus === '' || $currentBmStatus === 'any' ? ' selected' : '' ?>>Любые</option>
                    <option value="has_valid"<?= $currentBmStatus === 'has_valid'  ? ' selected' : '' ?>>Есть валидный</option>
                    <option value="has_ban"<?=   $currentBmStatus === 'has_ban'    ? ' selected' : '' ?>>Есть в бане</option>
                    <option value="only_valid"<?= $currentBmStatus === 'only_valid' ? ' selected' : '' ?>>Только валидные</option>
                  </select>
                </div>
              </div>
              <?php endif; ?>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['phone_removed'])): ?>
              <?php
              // Трёхпозиционный, потому что нужны оба направления: «удалён» и
              // «не удалён». Тумблером, как у соседних быстрых фильтров, второе
              // направление не выразить — чекбокс умеет сказать только «есть».
              $currentPhoneRemoved = $phoneRemovedParam ?? '';
              ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-phone-slash"></i>
                  Телефон
                </div>
                <div class="range-inputs">
                  <select id="phone_removed" name="phone_removed" class="form-select form-select-sm w-100" aria-label="Фильтр по удалению номера телефона">
                    <option value=""<?= $currentPhoneRemoved !== 'yes' && $currentPhoneRemoved !== 'no' ? ' selected' : '' ?>>Любые</option>
                    <option value="yes"<?= $currentPhoneRemoved === 'yes' ? ' selected' : '' ?>>Удалён</option>
                    <option value="no"<?= $currentPhoneRemoved === 'no' ? ' selected' : '' ?>>Не удалён</option>
                  </select>
                </div>
              </div>
              <?php endif; ?>

              <?php if (isset($ALL_COLUMNS['year_created'])): ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-calendar"></i>
                  Год создания
                </div>
                <div class="range-inputs">
                  <input type="number" inputmode="numeric" class="range-input-modern" name="year_created_from" placeholder="От" min="1900" max="2100" step="1" value="<?= e($yearCreatedFrom ?? '') ?>">
                  <span class="range-separator">—</span>
                  <input type="number" inputmode="numeric" class="range-input-modern" name="year_created_to" placeholder="До" min="1900" max="2100" step="1" value="<?= e($yearCreatedTo ?? '') ?>">
                </div>
              </div>
              <?php endif; ?>

              
              <?php if (isset($ALL_COLUMNS['limit_rk'])): ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-chart-line"></i>
                  Limit RK
                </div>
                <div class="range-inputs">
                  <input type="number" inputmode="numeric" class="range-input-modern" name="limit_rk_from" placeholder="От" min="0" step="1" value="<?= e($limitRkFrom ?? '') ?>">
                  <span class="range-separator">—</span>
                  <input type="number" inputmode="numeric" class="range-input-modern" name="limit_rk_to" placeholder="До" min="0" step="1" value="<?= e($limitRkTo ?? '') ?>">
                </div>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['status_marketplace']) && (!empty($statusesMarketplace) || $emptyMarketplaceStatusCount > 0)): ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-store"></i>
                  Статус Marketplace
                </div>
                <div class="range-inputs">
                  <div class="dropdown w-100">
                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle w-100 text-start d-flex justify-content-between align-items-center" 
                            type="button" 
                            id="statusMarketplaceDropdown" 
                            data-bs-toggle="dropdown" 
                            aria-expanded="false"
                            style="font-size: 0.875rem;">
                      <span id="statusMarketplaceDropdownLabel">
                        <?php 
                        if (($statusMarketplace ?? '') === '') {
                          echo 'Все статусы';
                        } elseif (($statusMarketplace ?? '') === '__empty__') {
                          echo 'Не указан';
                        } else {
                          echo e($statusMarketplace);
                        }
                        ?>
                      </span>
                    </button>
                    <ul class="dropdown-menu status-marketplace-dropdown-menu w-100" style="max-height: 300px; overflow-y: auto;">
                      <!-- Все статусы -->
                      <li>
                        <div class="status-marketplace-item <?= ($statusMarketplace ?? '') === '' ? 'active' : '' ?>" data-value="">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span>Все статусы</span>
                            <span class="badge bg-secondary rounded-pill"><?= array_sum($statusesMarketplace) + $emptyMarketplaceStatusCount ?></span>
                          </label>
                        </div>
                      </li>
                      
                      <!-- Статусы из базы -->
                      <?php foreach ($statusesMarketplace as $statusMkt => $count): ?>
                      <li>
                        <div class="status-marketplace-item <?= ($statusMarketplace ?? '') === $statusMkt ? 'active' : '' ?>" data-value="<?= e($statusMkt) ?>">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span><?= e($statusMkt) ?></span>
                            <span class="badge bg-primary rounded-pill"><?= (int)$count ?></span>
                          </label>
                        </div>
                      </li>
                      <?php endforeach; ?>
                      
                      <!-- Пустые статусы -->
                      <?php if ($emptyMarketplaceStatusCount > 0): ?>
                      <li>
                        <div class="status-marketplace-item <?= ($statusMarketplace ?? '') === '__empty__' ? 'active' : '' ?>" data-value="__empty__">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span class="text-muted fst-italic">Не указан</span>
                            <span class="badge bg-secondary rounded-pill"><?= (int)$emptyMarketplaceStatusCount ?></span>
                          </label>
                        </div>
                      </li>
                      <?php endif; ?>
                    </ul>
                    <input type="hidden" name="status_marketplace" id="statusMarketplaceInput" value="<?= e($statusMarketplace ?? '') ?>">
                  </div>
                </div>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['currency']) && (!empty($currenciesList) || $emptyCurrencyCount > 0)): ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-coins"></i>
                  Валюта
                </div>
                <div class="range-inputs">
                  <div class="dropdown w-100">
                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle w-100 text-start d-flex justify-content-between align-items-center" 
                            type="button" 
                            id="currencyDropdown" 
                            data-bs-toggle="dropdown" 
                            aria-expanded="false"
                            style="font-size: 0.875rem;">
                      <span id="currencyDropdownLabel">
                        <?php 
                        if (($currencyFilter ?? '') === '') {
                          echo 'Все валюты';
                        } elseif (($currencyFilter ?? '') === '__empty__') {
                          echo 'Не указана';
                        } else {
                          echo e($currencyFilter);
                        }
                        ?>
                      </span>
                    </button>
                    <ul class="dropdown-menu currency-dropdown-menu w-100" style="max-height: 300px; overflow-y: auto;">
                      <!-- Все валюты -->
                      <li>
                        <div class="currency-item <?= ($currencyFilter ?? '') === '' ? 'active' : '' ?>" data-value="">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span>Все валюты</span>
                            <span class="badge bg-secondary rounded-pill"><?= array_sum($currenciesList) + $emptyCurrencyCount ?></span>
                          </label>
                        </div>
                      </li>
                      
                      <!-- Валюты из базы -->
                      <?php foreach ($currenciesList as $code => $count): ?>
                      <li>
                        <div class="currency-item <?= ($currencyFilter ?? '') === $code ? 'active' : '' ?>" data-value="<?= e($code) ?>">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span><?= e($code) ?></span>
                            <span class="badge bg-primary rounded-pill"><?= (int)$count ?></span>
                          </label>
                        </div>
                      </li>
                      <?php endforeach; ?>
                      
                      <!-- Пустые валюты -->
                      <?php if ($emptyCurrencyCount > 0): ?>
                      <li>
                        <div class="currency-item <?= ($currencyFilter ?? '') === '__empty__' ? 'active' : '' ?>" data-value="__empty__">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span class="text-muted fst-italic">Не указана</span>
                            <span class="badge bg-secondary rounded-pill"><?= (int)$emptyCurrencyCount ?></span>
                          </label>
                        </div>
                      </li>
                      <?php endif; ?>
                    </ul>
                    <input type="hidden" name="currency" id="currencyInput" value="<?= e($currencyFilter ?? '') ?>">
                  </div>
                </div>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['geo']) && (!empty($geosList) || $emptyGeoCount > 0)): ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-globe"></i>
                  Гео аккаунта
                </div>
                <div class="range-inputs">
                  <div class="dropdown w-100">
                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle w-100 text-start d-flex justify-content-between align-items-center" 
                            type="button" 
                            id="geoDropdown" 
                            data-bs-toggle="dropdown" 
                            aria-expanded="false"
                            style="font-size: 0.875rem;">
                      <span id="geoDropdownLabel">
                        <?php 
                        if (($geoFilter ?? '') === '') {
                          echo 'Все geo';
                        } elseif (($geoFilter ?? '') === '__empty__') {
                          echo 'Не указано';
                        } else {
                          echo e($geoFilter);
                        }
                        ?>
                      </span>
                    </button>
                    <ul class="dropdown-menu geo-dropdown-menu w-100" style="max-height: 300px; overflow-y: auto;">
                      <!-- Все geo -->
                      <li>
                        <div class="geo-item <?= ($geoFilter ?? '') === '' ? 'active' : '' ?>" data-value="">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span>Все geo</span>
                            <span class="badge bg-secondary rounded-pill"><?= array_sum($geosList) + $emptyGeoCount ?></span>
                          </label>
                        </div>
                      </li>
                      
                      <!-- Geo из базы -->
                      <?php foreach ($geosList as $geoValue => $count): ?>
                      <li>
                        <div class="geo-item <?= ($geoFilter ?? '') === $geoValue ? 'active' : '' ?>" data-value="<?= e($geoValue) ?>">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span><?= e($geoValue) ?></span>
                            <span class="badge bg-primary rounded-pill"><?= (int)$count ?></span>
                          </label>
                        </div>
                      </li>
                      <?php endforeach; ?>
                      
                      <!-- Пустые geo -->
                      <?php if ($emptyGeoCount > 0): ?>
                      <li>
                        <div class="geo-item <?= ($geoFilter ?? '') === '__empty__' ? 'active' : '' ?>" data-value="__empty__">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span class="text-muted fst-italic">Не указано</span>
                            <span class="badge bg-secondary rounded-pill"><?= (int)$emptyGeoCount ?></span>
                          </label>
                        </div>
                      </li>
                      <?php endif; ?>
                    </ul>
                    <input type="hidden" name="geo" id="geoInput" value="<?= e($geoFilter ?? '') ?>">
                  </div>
                </div>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['status_rk']) && (!empty($statusRkList) || $emptyStatusRkCount > 0)): ?>
              <div class="range-filter-group">
                <div class="range-filter-label">
                  <i class="fas fa-tag"></i>
                  Status RK
                </div>
                <div class="range-inputs">
                  <div class="dropdown w-100">
                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle w-100 text-start d-flex justify-content-between align-items-center" 
                            type="button" 
                            id="statusRkDropdown" 
                            data-bs-toggle="dropdown" 
                            aria-expanded="false"
                            style="font-size: 0.875rem;">
                      <span id="statusRkDropdownLabel">
                        <?php 
                        if (($statusRkFilter ?? '') === '') {
                          echo 'Все статусы RK';
                        } elseif (($statusRkFilter ?? '') === '__empty__') {
                          echo 'Не указано';
                        } else {
                          echo e($statusRkFilter);
                        }
                        ?>
                      </span>
                    </button>
                    <ul class="dropdown-menu status-rk-dropdown-menu w-100" style="max-height: 300px; overflow-y: auto;">
                      <!-- Все статусы RK -->
                      <li>
                        <div class="status-rk-item <?= ($statusRkFilter ?? '') === '' ? 'active' : '' ?>" data-value="">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span>Все статусы RK</span>
                            <span class="badge bg-secondary rounded-pill"><?= array_sum($statusRkList) + $emptyStatusRkCount ?></span>
                          </label>
                        </div>
                      </li>
                      
                      <!-- Статусы RK из базы -->
                      <?php foreach ($statusRkList as $statusRkValue => $count): ?>
                      <li>
                        <div class="status-rk-item <?= ($statusRkFilter ?? '') === $statusRkValue ? 'active' : '' ?>" data-value="<?= e($statusRkValue) ?>">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span><?= e($statusRkValue) ?></span>
                            <span class="badge bg-primary rounded-pill"><?= (int)$count ?></span>
                          </label>
                        </div>
                      </li>
                      <?php endforeach; ?>
                      
                      <!-- Пустые статусы RK -->
                      <?php if ($emptyStatusRkCount > 0): ?>
                      <li>
                        <div class="status-rk-item <?= ($statusRkFilter ?? '') === '__empty__' ? 'active' : '' ?>" data-value="__empty__">
                          <label class="w-100 m-0 d-flex justify-content-between align-items-center">
                            <span class="text-muted fst-italic">Не указано</span>
                            <span class="badge bg-secondary rounded-pill"><?= (int)$emptyStatusRkCount ?></span>
                          </label>
                        </div>
                      </li>
                      <?php endif; ?>
                    </ul>
                    <input type="hidden" name="status_rk" id="statusRkInput" value="<?= e($statusRkFilter ?? '') ?>">
                  </div>
                </div>
              </div>
              <?php endif; ?>
            </div>
            </div>
          </div>
          <?php endif; ?>

          <?php /* Подвал блока: одна строка вместо прежних двух с разделителем.
                   Выбор «сколько записей на странице» переехал наверх, в первую
                   строку, поэтому здесь остаётся только ручное обновление и
                   пояснение, что обычно оно не нужно. */ ?>
          <div class="filters-footer-row">
            <span class="filters-footer-hint">
              <i class="fas fa-magic" aria-hidden="true"></i>Фильтры применяются автоматически
            </span>
            <button type="submit" class="btn btn-sm btn-outline-primary" title="Принудительное обновление страницы" id="applyFiltersBtn">
              <?= AnimatedIcons::html('refresh', 'me-1') ?>
              Обновить
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
