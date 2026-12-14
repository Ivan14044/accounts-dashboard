/**
 * Главный модуль инициализации дашборда
 * Координирует инициализацию всех модулей дашборда
 */

class DashboardMain {
  constructor() {
    this.selection = null;
    this.filters = null;
    this.stats = null;
    this.modals = null;
    this.initialized = false;
  }
  
  /**
   * Инициализация всех модулей дашборда
   */
  init() {
    if (this.initialized) {
      if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Dashboard уже инициализирован');
      }
      return;
    }
    
    try {
      // Инициализация модуля выбора строк
      if (typeof window.DashboardSelection !== 'undefined') {
        window.DashboardSelection.init();
        this.selection = window.DashboardSelection;
        if (typeof logger !== 'undefined') {
          logger.debug('✅ Модуль выбора строк инициализирован');
        }
      } else {
        if (typeof logger !== 'undefined') {
          logger.warn('⚠️ Модуль DashboardSelection не найден');
        }
      }

      // Панель выбранных уходит, пока раскрытый список лежит на ней
      if (typeof window.DashboardSelectionDock !== 'undefined') {
        window.DashboardSelectionDock.init();
      } else if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Модуль DashboardSelectionDock не найден');
      }
      
      // Инициализация модуля фильтров
      if (typeof window.DashboardFilters !== 'undefined') {
        window.DashboardFilters.init();
        this.filters = window.DashboardFilters;
        if (typeof logger !== 'undefined') {
          logger.debug('✅ Модуль фильтров инициализирован');
        }
      } else {
        if (typeof logger !== 'undefined') {
          logger.warn('⚠️ Модуль DashboardFilters не найден');
        }
      }
      
      // Список статусов: закреплённые, недавние, «только этот», поиск
      if (typeof window.DashboardStatusFilter !== 'undefined') {
        window.DashboardStatusFilter.init();
      } else if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Модуль DashboardStatusFilter не найден');
      }

      // На телефоне списки фильтров кончаются над нижними вкладками
      if (typeof window.DashboardFilterMenuFit !== 'undefined') {
        window.DashboardFilterMenuFit.init();
      } else if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Модуль DashboardFilterMenuFit не найден');
      }

      // Кнопка «Свернуть статусы» над карточками
      if (typeof window.DashboardStatusCards !== 'undefined') {
        window.DashboardStatusCards.init();
      } else if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Модуль DashboardStatusCards не найден');
      }

      // Плавность внутри окон: блоки раскрываются, окно доезжает до новой высоты
      if (typeof window.DashboardWindowMotion !== 'undefined') {
        window.DashboardWindowMotion.init();
      } else if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Модуль DashboardWindowMotion не найден');
      }

      // Журнал действий: список операций, отмена любой из них
      if (typeof window.DashboardActionJournal !== 'undefined') {
        window.DashboardActionJournal.init();
      } else if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Модуль DashboardActionJournal не найден');
      }

      // «Что изменилось с прошлого захода»: значки +/− на карточках статусов
      if (typeof window.DashboardStatusChanges !== 'undefined') {
        window.DashboardStatusChanges.init();
      } else if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Модуль DashboardStatusChanges не найден');
      }

      // Боковая колонка: после списка статусов и «что изменилось» — берёт у них
      // закреплённые и значки
      if (typeof window.DashboardSidebar !== 'undefined') {
        window.DashboardSidebar.init();
      } else if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Модуль DashboardSidebar не найден');
      }

      // Выпадающий список статусов своей карточки — по тем же папкам, что
      // колонка. В окнах смены статуса и переноса с 07.12.2026 вместо списка
      // поле с подсказками (status-picker.js), оно раскладывает по папкам само.
      if (window.DashboardStatusPicker && typeof window.DashboardStatusPicker.initSelects === 'function') {
        window.DashboardStatusPicker.initSelects();
      }

      // «Найти по списку»: вставленные строки → отмеченные аккаунты
      if (typeof window.DashboardFindByList !== 'undefined') {
        window.DashboardFindByList.init();
      } else if (typeof logger !== 'undefined') {
        logger.warn('⚠️ Модуль DashboardFindByList не найден');
      }

      // Инициализация модуля статистики
      if (typeof window.DashboardStats !== 'undefined') {
        window.DashboardStats.init();
        this.stats = window.DashboardStats;
        if (typeof logger !== 'undefined') {
          logger.debug('✅ Модуль статистики инициализирован');
        }
      } else {
        if (typeof logger !== 'undefined') {
          logger.warn('⚠️ Модуль DashboardStats не найден');
        }
      }
      
      // Инициализация модуля модальных окон
      if (typeof window.DashboardModals !== 'undefined') {
        window.DashboardModals.init();
        this.modals = window.DashboardModals;
        if (typeof logger !== 'undefined') {
          logger.debug('✅ Модуль модальных окон инициализирован');
        }
      } else {
        if (typeof logger !== 'undefined') {
          logger.warn('⚠️ Модуль DashboardModals не найден');
        }
      }
      
      // Инициализация таблицы (если доступна)
      if (window.tableModule && typeof window.tableModule.init === 'function') {
        window.tableModule.init();
        if (typeof logger !== 'undefined') {
          logger.debug('✅ Модуль таблицы инициализирован');
        }
      }

      // Закреплённые ячейки — только у строк рядом с экраном (иначе 400
      // слоёв у браузера и ~40 мс на каждое наведение и щелчок).
      if (window.DashboardPinnedRows && typeof window.DashboardPinnedRows.init === 'function') {
        window.DashboardPinnedRows.init();
      }

      // Во время прокрутки строки под неподвижной мышкой не подсвечиваются и
      // не получают панельку кнопок — иначе под курсором мелькает полоска.
      if (window.DashboardScrollCalm && typeof window.DashboardScrollCalm.init === 'function') {
        window.DashboardScrollCalm.init();
      }

      this.initialized = true;
      
      if (typeof logger !== 'undefined') {
        logger.debug('✅ Dashboard полностью инициализирован');
      }
    } catch (error) {
      if (typeof logger !== 'undefined') {
        logger.error('❌ Ошибка инициализации Dashboard:', error);
      }
      (typeof logger !== 'undefined' ? logger.error : console.error)('Dashboard initialization error:', error);
    }
  }
  
  /**
   * Получение модуля выбора строк
   */
  getSelection() {
    return this.selection;
  }
  
  /**
   * Получение модуля фильтров
   */
  getFilters() {
    return this.filters;
  }
  
  /**
   * Получение модуля статистики
   */
  getStats() {
    return this.stats;
  }
  
  /**
   * Получение модуля модальных окон
   */
  getModals() {
    return this.modals;
  }
  
  /**
   * Проверка, инициализирован ли дашборд
   */
  isInitialized() {
    return this.initialized;
  }
}

// Инициализация при загрузке DOM
document.addEventListener('DOMContentLoaded', () => {
  window.dashboard = new DashboardMain();
  window.dashboard.init();
});

// Экспорт для глобального использования
window.DashboardMain = DashboardMain;
