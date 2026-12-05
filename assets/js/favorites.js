/**
 * Управление избранными аккаунтами
 * Добавление/удаление избранного с сохранением в БД
 */
class FavoritesManager {
    constructor() {
        this.favorites = new Set();
        this.userId = null;
        this.loaded = false;
        this.processingIds = new Set(); // Защита от множественных кликов
        this.updateDebounceTimer = null; // Debounce для обновления UI
        this.tableObserver = null; // MutationObserver для отслеживания изменений таблицы
        this.observerDebounceTimer = null; // Debounce для observer
        
        this.init();
    }
    
    async init() {
        // Загружаем список избранных при загрузке страницы
        await this.loadFavorites();
        
        // Обработка кликов на кнопки избранного
        document.addEventListener('click', (e) => {
            const favoriteBtn = e.target.closest('.favorite-btn');
            if (favoriteBtn) {
                e.preventDefault();
                const accountId = parseInt(favoriteBtn.dataset.accountId || favoriteBtn.closest('[data-account-id]')?.dataset.accountId, 10);
                if (accountId) {
                    this.toggleFavorite(accountId);
                }
            }
        });
    }
    
    /**
     * Загрузка списка избранных аккаунтов
     */
    async loadFavorites() {
        try {
            const response = await fetch('/api/favorites', {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });
            
            if (!response.ok) {
                let errorMessage = 'Ошибка загрузки избранного';
                try {
                    const errorData = await response.json();
                    errorMessage = errorData.error || errorMessage;
                } catch (e) {
                    errorMessage = `HTTP ${response.status}: ${response.statusText}`;
                }
                throw new Error(errorMessage);
            }
            
            let data;
            try {
                const text = await response.text();
                data = JSON.parse(text);
            } catch (e) {
                (typeof logger !== 'undefined' ? logger.error : console.error)('JSON parse error when loading favorites:', e);
                throw new Error('Некорректный ответ сервера');
            }
            
            if (data.success && Array.isArray(data.favorites)) {
                this.favorites = new Set(data.favorites.map(id => parseInt(id, 10)));
                this.updateFavoritesUI();
                this.loaded = true;
            } else {
                (typeof logger !== 'undefined' ? logger.warn : console.warn)('Invalid favorites response:', data);
                // Устанавливаем пустой список, чтобы не блокировать работу
                this.favorites = new Set();
                this.loaded = true;
            }
        } catch (error) {
            (typeof logger !== 'undefined' ? logger.error : console.error)('Error loading favorites:', error);
            // Устанавливаем пустой список, чтобы не блокировать работу
            this.favorites = new Set();
            this.loaded = true;
        }
    }
    
    /**
     * Переключение избранного (добавить/удалить)
     */
    async toggleFavorite(accountId) {
        // Защита от множественных кликов
        if (this.processingIds.has(accountId)) {
            if (typeof logger !== 'undefined') logger.debug('Favorite toggle already in progress for account:', accountId);
            return;
        }
        
        const listPage = document.body.classList.contains('favorites-page');
        if (listPage && this.listBusy) return;
        const listMain = listPage ? document.querySelector('main[data-list-page="favorites"]') : null;
        if (listPage) {
            this.listBusy = true;
            document.getElementById('listRefreshRetry')?.remove();
        }
        if (listMain) listMain.inert = true;
        const isFavorite = this.favorites.has(accountId);
        this.processingIds.add(accountId);
        
        // Оптимистичное обновление UI (сразу меняем состояние)
        const originalState = isFavorite;
        if (isFavorite) {
            this.favorites.delete(accountId);
        } else {
            this.favorites.add(accountId);
        }
        this.updateFavoritesUI(accountId);
        
        try {
            const method = isFavorite ? 'DELETE' : 'POST';
            // CSRF-токен обязателен для POST/DELETE — без него /api/favorites вернёт 403
            const csrfToken = (window.DashboardConfig && window.DashboardConfig.csrfToken) || '';
            const response = await fetch('/api/favorites', {
                method: method,
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ account_id: accountId, csrf: csrfToken })
            });
            
            // Проверяем статус ответа
            if (!response.ok) {
                let errorMessage = 'Ошибка сервера';
                try {
                    const errorData = await response.json();
                    errorMessage = errorData.error || errorMessage;
                } catch (e) {
                    errorMessage = `HTTP ${response.status}: ${response.statusText}`;
                }
                throw new Error(errorMessage);
            }
            
            // Парсим JSON ответ
            let data;
            try {
                const text = await response.text();
                data = JSON.parse(text);
            } catch (e) {
                (typeof logger !== 'undefined' ? logger.error : console.error)('JSON parse error:', e, 'Response:', text);
                throw new Error('Некорректный ответ сервера');
            }
            
            // Проверяем успешность операции
            if (!data.success) {
                // Откатываем оптимистичное обновление
                if (originalState) {
                    this.favorites.add(accountId);
                } else {
                    this.favorites.delete(accountId);
                }
                this.updateFavoritesUI(accountId);
                throw new Error(data.error || 'Неизвестная ошибка');
            }
            
            // Состояние уже обновлено оптимистично, только показываем уведомление
            if (typeof window.showToast === 'function') {
                window.showToast(
                    originalState ? 'Удалено из избранного' : 'Добавлено в избранное',
                    'success'
                );
            }

            // На странице избранного: убираем строку из таблицы при снятии звёздочки
            if (originalState && document.body.classList.contains('favorites-page')) {
                const row = document.querySelector(`#accountsTable tbody tr[data-id="${accountId}"]`);
                if (row) {
                    const motion = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                    const positions = motion ? Array.from(row.parentElement.children).filter(el => el !== row).map(el => [el, el.getBoundingClientRect().top]) : [];
                    row.remove();
                    const moves = positions.map(([el, top]) => [el, top - el.getBoundingClientRect().top]);
                    moves.forEach(([el, dy]) => {
                        if (dy && el.animate) el.animate([{ transform: `translateY(${dy}px)` }, { transform: 'none' }], { duration: 360, easing: 'cubic-bezier(.16,1,.3,1)' });
                    });
                }
                await window.refreshAccountList('favorites');
            }
        } catch (error) {
            (typeof logger !== 'undefined' ? logger.error : console.error)('Error toggling favorite:', error);
            
            // Откатываем оптимистичное обновление при ошибке
            if (originalState) {
                this.favorites.add(accountId);
            } else {
                this.favorites.delete(accountId);
            }
            this.updateFavoritesUI(accountId);
            
            const errorMessage = error.message || 'Ошибка при обновлении избранного';
            // На главной и на странице аккаунта есть showToast, в избранном —
            // только экземпляр window.Toast (toast.js). Системного окошка нет.
            if (typeof window.showToast === 'function') {
                window.showToast(errorMessage, 'error');
            } else if (window.Toast && typeof window.Toast.show === 'function') {
                window.Toast.show(errorMessage, { type: 'error' });
            } else if (window.DashboardDialogs) {
                window.DashboardDialogs.alert({ title: errorMessage });
            }
        } finally {
            // Убираем из списка обрабатываемых
            this.processingIds.delete(accountId);
            if (listPage) this.listBusy = false;
            if (listMain) listMain.inert = false;
        }
    }
    
    /**
     * Проверка, является ли аккаунт избранным
     */
    isFavorite(accountId) {
        return this.favorites.has(parseInt(accountId, 10));
    }
    
    /**
     * Обновление UI кнопок избранного
     */
    updateFavoritesUI(accountId = null) {
        // Debounce для предотвращения множественных обновлений
        if (this.updateDebounceTimer) {
            clearTimeout(this.updateDebounceTimer);
        }
        
        this.updateDebounceTimer = setTimeout(() => {
            this._updateFavoritesUIInternal(accountId);
        }, 50);
    }
    
    /**
     * Внутренний метод обновления UI (без debounce)
     */
    _updateFavoritesUIInternal(accountId = null) {
        // Обновляем все кнопки избранного или только конкретную
        const buttons = accountId
            ? document.querySelectorAll(`[data-account-id="${accountId}"] .favorite-btn, .favorite-btn[data-account-id="${accountId}"]`)
            : document.querySelectorAll('.favorite-btn');
        
        buttons.forEach(btn => {
            const id = parseInt(btn.dataset.accountId || btn.closest('[data-account-id]')?.dataset.accountId, 10);
            if (!id) return;
            
            const isFavorite = this.favorites.has(id);
            const icon = btn.querySelector('i');
            
            // Обновляем состояние
            if (isFavorite) {
                btn.classList.add('active');
                btn.title = 'Удалить из избранного';
                // Обновляем только иконку, сохраняя стили
                if (icon) {
                    icon.className = 'fas fa-star';
                } else {
                    // Создаём иконку безопасным методом
                    const newIcon = document.createElement('i');
                    newIcon.className = 'fas fa-star';
                    btn.innerHTML = '';
                    btn.appendChild(newIcon);
                }
                // Убеждаемся, что цвет правильный
                if (!btn.style.color) {
                    // Убираем inline стили - используем CSS классы
                    btn.style.color = '';
                }
            } else {
                btn.classList.remove('active');
                btn.title = 'Добавить в избранное';
                // Обновляем только иконку, сохраняя стили
                if (icon) {
                    icon.className = 'far fa-star';
                } else {
                    // Создаём иконку безопасным методом
                    const newIcon = document.createElement('i');
                    newIcon.className = 'far fa-star';
                    btn.innerHTML = '';
                    btn.appendChild(newIcon);
                }
                // Убеждаемся, что цвет правильный
                if (!btn.style.color) {
                    // Убираем inline стили - используем CSS классы
                    btn.style.color = '';
                }
            }
        });
        
        // Обновляем иконки в таблице
        this.updateTableFavorites();
    }
    
    /**
     * Обновление иконок избранного в таблице
     */
    updateTableFavorites() {
        const rows = document.querySelectorAll('#accountsTable tbody tr[data-id]');
        if (rows.length === 0) return;
        
        rows.forEach(row => {
            const accountId = parseInt(row.dataset.id, 10);
            if (!accountId) return;
            
            // Ищем ячейку избранного (должна быть сразу после ID)
            let favoriteCell = row.querySelector('.favorite-cell');
            
            // Если ячейки нет, находим ячейку с ID и создаём после неё
            if (!favoriteCell) {
                const idCell = row.querySelector('td[data-col="id"]');
                if (idCell) {
                    // Проверяем, нет ли уже ячейки избранного
                    const nextCell = idCell.nextElementSibling;
                    if (!nextCell || !nextCell.classList.contains('favorite-cell')) {
                        favoriteCell = document.createElement('td');
                        favoriteCell.className = 'favorite-cell text-center';
                        favoriteCell.setAttribute('data-account-id', accountId);
                        row.insertBefore(favoriteCell, nextCell || idCell.nextSibling);
                    } else {
                        favoriteCell = nextCell;
                    }
                } else {
                    // Fallback: находим первую ячейку данных и вставляем после неё
                    const firstDataCell = row.querySelector('td:not(.checkbox-cell)');
                    if (firstDataCell) {
                        favoriteCell = document.createElement('td');
                        favoriteCell.className = 'favorite-cell text-center';
                        favoriteCell.setAttribute('data-account-id', accountId);
                        firstDataCell.parentNode.insertBefore(favoriteCell, firstDataCell.nextElementSibling);
                    }
                }
            }
            
            if (!favoriteCell) return;
            
            // Обновляем атрибут data-account-id
            favoriteCell.setAttribute('data-account-id', accountId);
            
            const isFavorite = this.favorites.has(accountId);
            let favoriteBtn = favoriteCell.querySelector('.favorite-btn');
            
            if (!favoriteBtn) {
                // Создаём кнопку, если её нет
                favoriteBtn = document.createElement('button');
                favoriteBtn.type = 'button';
                favoriteBtn.className = 'btn btn-sm btn-link favorite-btn p-0';
                favoriteBtn.setAttribute('data-account-id', accountId);
                favoriteCell.appendChild(favoriteBtn);
            }
            
            // Обновляем состояние кнопки, сохраняя структуру
            favoriteBtn.setAttribute('data-account-id', accountId);
            favoriteBtn.title = isFavorite ? 'Удалить из избранного' : 'Добавить в избранное';
            
            const icon = favoriteBtn.querySelector('i');
            if (icon) {
                // Обновляем только иконку
                icon.className = isFavorite ? 'fas fa-star' : 'far fa-star';
                if (isFavorite) {
                    favoriteBtn.classList.add('active');
                } else {
                    favoriteBtn.classList.remove('active');
                }
            } else {
                // Создаём иконку, если её нет (безопасный метод)
                const icon = document.createElement('i');
                icon.className = isFavorite ? 'fas fa-star' : 'far fa-star';
                favoriteBtn.innerHTML = '';
                favoriteBtn.appendChild(icon);
                if (isFavorite) {
                    favoriteBtn.classList.add('active');
                } else {
                    favoriteBtn.classList.remove('active');
                }
            }
            
            // Убираем inline стили - теперь используем CSS классы
            favoriteBtn.style.color = '';
            favoriteBtn.style.fontSize = '';
        });
    }
    
    /**
     * Получение списка избранных аккаунтов
     */
    getFavoritesList() {
        return Array.from(this.favorites);
    }
    
    /**
     * Очистка ресурсов и отключение observers
     */
    cleanup() {
        // Отключаем MutationObserver
        if (this.tableObserver) {
            this.tableObserver.disconnect();
            this.tableObserver = null;
        }
        
        // Очищаем таймеры
        if (this.updateDebounceTimer) {
            clearTimeout(this.updateDebounceTimer);
            this.updateDebounceTimer = null;
        }
        
        if (this.observerDebounceTimer) {
            clearTimeout(this.observerDebounceTimer);
            this.observerDebounceTimer = null;
        }
        
        // Очищаем множества
        this.favorites.clear();
        this.processingIds.clear();
    }
}

// Инициализация при загрузке страницы
document.addEventListener('DOMContentLoaded', () => {
    window.favoritesManager = new FavoritesManager();
    
    // Обновляем UI избранного после загрузки таблицы
    const updateFavoritesAfterTableUpdate = () => {
        if (window.favoritesManager && window.favoritesManager.loaded) {
            setTimeout(() => {
                // Обновляем таблицу (если она есть на странице)
                window.favoritesManager.updateTableFavorites();
                // Обновляем все кнопки избранного (включая view.php)
                window.favoritesManager._updateFavoritesUIInternal();
            }, 100);
        }
    };
    
    // Обновляем избранное на странице view.php после загрузки списка
    // (только если мы на странице view.php, где нет таблицы #accountsTable)
    if (!document.querySelector('#accountsTable') && window.favoritesManager) {
        // Ждём загрузки избранного и обновляем кнопку на view.php
        let checkLoaded = null;
        const maxWait = setTimeout(() => {
            if (checkLoaded) {
                clearInterval(checkLoaded);
                checkLoaded = null;
            }
        }, 5000);
        
        checkLoaded = setInterval(() => {
            if (window.favoritesManager && window.favoritesManager.loaded) {
                clearInterval(checkLoaded);
                clearTimeout(maxWait);
                checkLoaded = null;
                // Небольшая задержка для гарантии, что DOM готов
                setTimeout(() => {
                    if (window.favoritesManager) {
                        window.favoritesManager._updateFavoritesUIInternal();
                    }
                }, 200);
            }
        }, 100);
    }
    
    // Наблюдаем за изменениями в таблице (с debounce)
    const accountsTable = document.querySelector('#accountsTable tbody');
    if (accountsTable && window.favoritesManager) {
        window.favoritesManager.tableObserver = new MutationObserver(() => {
            // Debounce для предотвращения множественных обновлений
            if (window.favoritesManager.observerDebounceTimer) {
                clearTimeout(window.favoritesManager.observerDebounceTimer);
            }
            window.favoritesManager.observerDebounceTimer = setTimeout(() => {
                updateFavoritesAfterTableUpdate();
            }, 200);
        });
        
        window.favoritesManager.tableObserver.observe(accountsTable, {
            childList: true,
            subtree: false // Отключаем subtree для оптимизации
        });
    }
    
    // Обновляем звёздочки после каждого обновления таблицы.
    // Подписка, а не обёртка над window.refreshDashboardData: прежняя обёртка
    // глотала AbortError всей цепочки обёрток (в том числе чужих) и зависела от
    // порядка подключения скриптов. Обработчик подписки изолирован — его падение
    // не влияет ни на refresh, ни на других подписчиков.
    if (window.DashboardRefresh && typeof window.DashboardRefresh.onAfterRefresh === 'function') {
        window.DashboardRefresh.onAfterRefresh(updateFavoritesAfterTableUpdate);
    }
    
    // Обновляем при изменении фильтров/пагинации
    setTimeout(() => {
        updateFavoritesAfterTableUpdate();
    }, 500);
    
    // Очистка при закрытии страницы
    window.addEventListener('beforeunload', () => {
        if (window.favoritesManager && typeof window.favoritesManager.cleanup === 'function') {
            window.favoritesManager.cleanup();
        }
    });
});
