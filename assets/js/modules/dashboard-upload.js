/**
 * Модуль загрузки аккаунтов (импорт CSV/TXT)
 * Включает клиентскую валидацию CSV перед отправкой на сервер
 * Экспортирует handleUploadAccountsGlobal и привязывает обработчики к форме
 */
(function() {
  const cache = (typeof domCache !== 'undefined' && domCache.getById)
    ? domCache
    : {
        getById: (id) => document.getElementById(id),
        get: (sel) => document.querySelector(sel)
      };

  const log = (typeof logger !== 'undefined' && logger) ? logger : { 
    debug: function() { console.log('[DEBUG]', ...arguments); }, 
    warn: function() { console.warn('[WARN]', ...arguments); }, 
    error: function() { console.error('[ERROR]', ...arguments); },
    info: function() { console.info('[INFO]', ...arguments); }
  };
  
  // Конфигурация (загружается с сервера или используется fallback)
  let config = {
    MAX_IMPORT_FILE_SIZE: 20 * 1024 * 1024,
    MAX_IMPORT_ROWS: 10000
  };
  
  /**
   * Загружает конфигурацию с сервера
   */
  async function loadConfig() {
    try {
      const response = await fetch('api/config.php');
      if (response.ok) {
        const data = await response.json();
        if (data.success && data.config) {
          config = { ...config, ...data.config };
          log.debug('[CONFIG] Конфигурация загружена с сервера:', config);
          
          // НОВОЕ: Используем REQUIRED_CSV_FIELDS из сервера
          if (config.REQUIRED_CSV_FIELDS) {
            log.debug('[CONFIG] Обязательные поля:', config.REQUIRED_CSV_FIELDS);
          }
        }
      }
    } catch (err) {
      log.warn('[CONFIG] Не удалось загрузить конфигурацию, используется fallback:', err);
    }
  }
  
  // Загружаем конфигурацию при инициализации модуля
  loadConfig();
  
  /**
   * Валидация CSV файла на клиенте перед отправкой
   * Проверяет заголовки, обязательные поля и первые строки
   * 
   * @param {File} file - CSV файл для валидации
   * @returns {Promise<{valid: boolean, errors: string[], warnings: string[], preview: object}>}
   */
  async function validateCsvFile(file) {
    return new Promise((resolve, reject) => {
      // Проверка размера файла перед чтением
      const maxValidationSize = 10 * 1024 * 1024; // 10 MB для валидации (увеличено с 5 MB)
      const fileSize = file.size;
      
      if (fileSize > maxValidationSize) {
        log.warn('[CSV VALIDATION] Файл слишком большой для полной валидации, проверяем только начало');
        // Для больших файлов читаем только первые 5 МБ
        const blob = file.slice(0, maxValidationSize);
        const reader = new FileReader();
        
        reader.onload = (e) => {
          try {
            const text = e.target.result;
            const result = parseAndValidate(text, true, fileSize);
            resolve(result);
          } catch (parseError) {
            log.error('[CSV VALIDATION] Ошибка парсинга:', parseError);
            reject(new Error('Ошибка чтения файла: ' + parseError.message));
          }
        };
        
        reader.onerror = () => {
          reject(new Error('Ошибка чтения файла'));
        };
        
        reader.readAsText(blob, 'UTF-8');
        return;
      }
      
      // Для обычных файлов читаем полностью
      const reader = new FileReader();
      
      reader.onload = (e) => {
        try {
          const text = e.target.result;
          const result = parseAndValidate(text, false, fileSize);
          resolve(result);
        } catch (parseError) {
          log.error('[CSV VALIDATION] Ошибка парсинга:', parseError);
          reject(new Error('Ошибка чтения файла: ' + parseError.message));
        }
      };
      
      reader.onerror = () => {
        reject(new Error('Ошибка чтения файла'));
      };
      
      reader.readAsText(file, 'UTF-8');
    });
  }
  
  /**
   * Нормализует заголовок CSV
   * ВАЖНО: Логика должна быть ИДЕНТИЧНА CsvParser::normalizeHeader()
   * 
   * @param {string} header - Исходный заголовок
   * @returns {string} Нормализованный заголовок
   */
  function normalizeHeader(header) {
    // 1. Trim
    let clean = header.trim();
    
    // 2. toLowerCase
    clean = clean.toLowerCase();
    
    // 3. Удалить BOM (везде)
    clean = clean.replace(/\uFEFF/g, '');
    
    // 4. Удалить все звёздочки
    clean = clean.replace(/\*/g, '');
    
    // 5. Удалить непечатаемые символы (ASCII 0x00-0x1F, 0x7F)
    clean = clean.replace(/[\x00-\x1F\x7F]/g, '');
    
    // 6. НЕ заменяем пробелы
    
    // 7. Финальный trim
    return clean.trim();
  }
  
  /**
   * Определяет разделитель CSV по первой строке
   * Подсчитывает количество ; и , и выбирает тот, которого больше
   * 
   * @param {string} text - Текст CSV файла
   * @returns {string} Разделитель (';' или ',')
   */
  function detectDelimiter(text) {
    const lines = text.split('\n');
    let firstDataLine = null;
    
    // Ищем первую непустую строку без комментария
    for (const line of lines) {
      const trimmed = line.trim();
      if (trimmed && !trimmed.startsWith('#')) {
        firstDataLine = line;
        break;
      }
    }
    
    if (!firstDataLine) return ',';
    
    const semicolonCount = (firstDataLine.match(/;/g) || []).length;
    const commaCount = (firstDataLine.match(/,/g) || []).length;
    
    return semicolonCount > commaCount ? ';' : ',';
  }
  
  /**
   * Парсит строку CSV с учётом кавычек и escaped символов (RFC 4180)
   * Обрабатывает случаи, когда внутри кавычек есть разделители
   * 
   * @param {string} line - Строка CSV для парсинга
   * @param {string} delimiter - Разделитель (обычно ',' или ';')
   * @returns {string[]} Массив значений колонок
   */
  function parseCsvLine(line, delimiter) {
    const result = [];
    let current = '';
    let inQuotes = false;
    let i = 0;
    
    while (i < line.length) {
      const char = line[i];
      const nextChar = line[i + 1];
      
      if (char === '"') {
        if (inQuotes && nextChar === '"') {
          // Escaped quote ("") - добавляем одну кавычку
          current += '"';
          i += 2;
          continue;
        } else {
          // Переключаем состояние (начало/конец quoted field)
          inQuotes = !inQuotes;
          i++;
          continue;
        }
      }
      
      if (char === delimiter && !inQuotes) {
        // Разделитель вне кавычек - сохраняем текущее значение
        result.push(current);
        current = '';
        i++;
        continue;
      }
      
      // Обычный символ - добавляем к текущему значению
      current += char;
      i++;
    }
    
    // Добавляем последнее значение
    result.push(current);
    
    return result;
  }
  
  /**
   * Внутренняя функция для парсинга и валидации CSV текста
   * 
   * @param {string} text - Текст CSV файла
   * @param {boolean} isPartial - Является ли текст частью большого файла
   * @param {number} fileSize - Размер оригинального файла
   * @returns {{valid: boolean, errors: string[], warnings: string[], preview: object}}
   */
  function parseAndValidate(text, isPartial, fileSize) {
    const errors = [];
    const warnings = [];
    let validDataLines = [];
    
    log.debug('[parseAndValidate] Начало парсинга:', {
      textLength: text.length,
      isPartial,
      fileSize,
      fileSizeMB: Math.round(fileSize / 1024 / 1024 * 100) / 100
    });
    
    // Если файл был частично прочитан, добавляем предупреждение
    if (isPartial) {
      warnings.push(`Файл очень большой (${Math.round(fileSize / 1024 / 1024)} МБ). Валидация выполнена только для первых 10 МБ. Полная валидация будет выполнена на сервере.`);
    }
    
    const lines = text.split('\n');
          
          // Фильтруем пустые строки и комментарии
          const nonEmptyLines = lines.filter(line => {
            const trimmed = line.trim();
            return trimmed !== '' && !trimmed.startsWith('#');
          });
          
          if (nonEmptyLines.length < 2) {
            errors.push('Файл пустой или содержит только заголовки');
            return { valid: false, errors, warnings, preview: null };
          }
          
          // Определяем разделитель
          const delimiter = detectDelimiter(text);
          
          // Парсим заголовки
          const headerLine = nonEmptyLines[0];
          log.debug('[CSV VALIDATION] Исходная строка заголовков:', {
            length: headerLine.length,
            preview: headerLine.substring(0, 200)
          });
          
          const headers = parseCsvLine(headerLine, delimiter).map(h => normalizeHeader(h));
          
          log.debug('[CSV VALIDATION] Заголовки после нормализации:', headers);
          log.debug('[CSV VALIDATION] Проверяем наличие обязательных полей:', {
            hasLogin: headers.includes('login'),
            hasStatus: headers.includes('status'),
            loginIndex: headers.indexOf('login'),
            statusIndex: headers.indexOf('status')
          });
          
          // Проверяем обязательные поля (используем динамическую конфигурацию)
          const requiredFields = config.REQUIRED_CSV_FIELDS || ['login', 'status'];
          const missingFields = requiredFields.filter(field => !headers.includes(field));
          
          if (missingFields.length > 0) {
            errors.push(`В файле отсутствуют обязательные поля: ${missingFields.join(', ')}`);
            log.warn('[CSV VALIDATION] Отсутствующие поля:', missingFields, 'Найденные заголовки:', headers);
          }
          
          // Находим индексы обязательных полей
          const loginIdx = headers.indexOf('login');
          const statusIdx = headers.indexOf('status');
          
          // Проверяем первые 10 строк данных (или все, если меньше)
          const maxLinesToCheck = Math.min(11, nonEmptyLines.length);
          
          // НОВОЕ: Предупреждение о частичной проверке
          if (nonEmptyLines.length > maxLinesToCheck) {
            warnings.push(`Проверены только первые ${maxLinesToCheck - 1} строк из ${nonEmptyLines.length - 1}. Остальные строки будут проверены на сервере.`);
          }
          
          const rowErrors = [];
          
          for (let i = 1; i < maxLinesToCheck; i++) {
            const line = nonEmptyLines[i];
            const values = parseCsvLine(line, delimiter);
            
            const rowNum = i + 1;
            
            // Создаём объект со всеми данными
            const rowDataFull = {};
            headers.forEach((header, idx) => {
              rowDataFull[header] = values[idx]?.trim() || '';
            });
            
            const rowData = {
              rowNum,
              login: values[loginIdx]?.trim() || '',
              status: values[statusIdx]?.trim() || '',
              data: rowDataFull,  // ← НОВОЕ: все данные строки
              valid: true,
              errors: []
            };
            
            // Проверка login (обязательное поле — уникальный идентификатор аккаунта)
            if (!rowData.login) {
              rowData.valid = false;
              rowData.errors.push('отсутствует login');
              rowErrors.push(`Строка ${rowNum}: отсутствует login (заполните 1-ю колонку)`);
            }
            
            // Проверка status
            if (!rowData.status) {
              rowData.valid = false;
              rowData.errors.push('отсутствует status');
              rowErrors.push(`Строка ${rowNum}: отсутствует status`);
            }
            // Любое непустое значение status принимается без валидации
            
            // Проверка количества колонок
            if (values.length !== headers.length) {
              rowData.valid = false;
              rowData.errors.push(`неверное количество колонок (${values.length} вместо ${headers.length})`);
              warnings.push(`Строка ${rowNum}: количество колонок не совпадает`);
            }
            
            validDataLines.push(rowData);
          }
          
          // Добавляем ошибки строк в общий список
          if (rowErrors.length > 0) {
            errors.push(...rowErrors.slice(0, 5)); // Показываем только первые 5 ошибок
            if (rowErrors.length > 5) {
              warnings.push(`... и ещё ${rowErrors.length - 5} ошибок в других строках`);
            }
          }
          
          // Предупреждения
          const totalDataLines = nonEmptyLines.length - 1;
          const maxRows = config.MAX_IMPORT_ROWS || 10000;
          
          if (totalDataLines > 1000) {
            warnings.push(`Файл содержит ${totalDataLines} строк. Импорт может занять несколько минут.`);
          }
          
          if (totalDataLines > maxRows) {
            errors.push(`Файл содержит ${totalDataLines} строк, что превышает максимум (${maxRows}). Файл будет обрезан.`);
          }
          
          const result = {
            valid: errors.length === 0,
            errors,
            warnings,
            preview: {
              headers,
              rows: validDataLines,
              totalRows: isPartial ? '~' + totalDataLines + '+' : totalDataLines,
              delimiter,
              isPartial
            }
          };
          
          log.debug('[CSV VALIDATION] Результат валидации:', result);
          return result;
  }
  
  /**
   * Показывает предпросмотр CSV в модальном окне
   * 
   * @param {object} preview - Данные предпросмотра из validateCsvFile
   */
  function showCsvPreview(preview) {
    const previewContainer = cache.getById('csvPreviewContainer');
    if (!previewContainer) {
      log.warn('[CSV PREVIEW] Контейнер предпросмотра не найден');
      return;
    }
    
    const { headers, rows, totalRows } = preview;
    
    // Создаём таблицу предпросмотра
    let html = '<div class="csv-preview">';
    html += '<h6 class="mb-3"><i class="fas fa-eye me-2"></i>Предпросмотр (первые 10 строк из ' + totalRows + '):</h6>';
    html += '<div class="table-responsive">';
    html += '<table class="table table-sm table-bordered table-hover">';
    
    // Заголовки
    html += '<thead class="table-light"><tr>';
    headers.forEach(h => {
      const isRequired = h === 'login' || h === 'status';
      html += '<th class="text-nowrap">' + h + (isRequired ? '<span class="text-danger">*</span>' : '') + '</th>';
    });
    html += '</tr></thead>';
    
    // Данные
    html += '<tbody>';
    rows.forEach(row => {
      const rowClass = row.valid ? '' : 'table-danger';
      const title = row.errors.length > 0 ? 'title="' + row.errors.join(', ') + '"' : '';
      html += '<tr class="' + rowClass + '" ' + title + '>';
      
      // Показываем ВСЕ колонки (не только login и status)
      headers.forEach(header => {
        let value = '';
        
        // Специальная обработка для login и status (они хранятся отдельно в объекте row)
        if (header === 'login') {
          value = row.login || '';
        } else if (header === 'status') {
          value = row.status || '';
        } else {
          // Остальные поля получаем из data
          value = row.data?.[header] || '';
        }
        
        // Обрезаем длинные значения для читаемости
        const maxLength = 50;
        let displayValue = value;
        if (value.length > maxLength) {
          displayValue = value.substring(0, maxLength) + '...';
        }
        
        html += '<td>' + (displayValue || '<em class="text-muted">пусто</em>') + '</td>';
      });
      
      html += '</tr>';
    });
    html += '</tbody></table></div>';
    
    // Легенда
    html += '<div class="mt-2 small text-muted">';
    html += '<i class="fas fa-info-circle me-1"></i>';
    html += 'Строки с ошибками подсвечены красным. Наведите курсор для деталей. ';
    html += 'Длинные значения обрезаны для читаемости.';
    html += '</div>';
    html += '</div>';
    
    previewContainer.innerHTML = html;
    // Число строк отдаём отдельным атрибутом, а не оставляем вылавливать из
    // текста: заголовок предпросмотра начинается с «первые 10 строк из N»,
    // и регулярка по первому числу доставала 10 вместо N (см. handleUpload).
    previewContainer.setAttribute('data-total-rows', String(totalRows));
    previewContainer.classList.remove('d-none');
  }
  
  // Зелёная галочка «валидного» (как в окне проверки, validate-motion.js):
  // рисуется штрихом — pathLength 1, отступ штриха 1 → 0. Вид — стили
  // .vld-mark/.vld-mark--valid главной и import-results-modal.php.
  const OK_MARK_SVG = '<svg class="vld-mark vld-mark--valid" viewBox="0 0 16 16" focusable="false">' +
    '<path pathLength="1" d="M3.5 8.5l3 3 6-7"/></svg>';

  /**
   * Показывает модальное окно с детальными результатами импорта
   * 
   * @param {object} result - Результаты импорта от сервера
   */
  function showImportResults(result) {
    const modal = cache.getById('importResultsModal');
    const body = cache.getById('importResultsBody');
    
    if (!modal || !body) {
      log.warn('[IMPORT RESULTS] Модальное окно не найдено');
      return;
    }
    
    const { created = 0, updated = 0, skipped = 0, skipped_details = [], errors = [], total = 0 } = result;
    const warnings = Array.isArray(result.warnings) ? result.warnings : [];
    const hasErrors = errors.length > 0;
    const hasSkipped = skipped_details.length > 0;

    let html = '<div class="import-results-summary">';

    // Предупреждения разбора файла — первым делом, до цифр: это про то, что
    // часть файла вообще не дошла до импорта. Тост исчезает, а разбираться
    // пользователь будет здесь, поэтому дублируем сюда.
    if (warnings.length) {
      html += '<div class="alert alert-warning" role="alert">';
      html += '<i class="fas fa-triangle-exclamation me-2"></i><strong>Не весь файл попал в импорт:</strong>';
      html += '<ul class="mb-0 mt-2">';
      warnings.forEach(w => {
        const div = document.createElement('div');
        div.textContent = w;                 // экранирование: текст приходит с сервера
        html += '<li>' + div.innerHTML + '</li>';
      });
      html += '</ul></div>';
    }
    
    // Общая статистика
    html += '<div class="row g-3 mb-4 imp-tiles">';
    
    // «Добавлено» — та же рисованная зелёная галочка, что у «Валидных» в окне
    // проверки (просьба владельца 08.12.2026); дорисовывает её marks.drawIn
    // ниже. Был шрифтовой кружок цвета «успеха» — на главной он графитовый.
    if (created > 0) {
      html += '<div class="col-md-3"><div class="card border-success imp-tile imp-tile--ok"><div class="card-body text-center">';
      html += '<span class="imp-tile__icon vld-icon" aria-hidden="true">' + OK_MARK_SVG + '</span>';
      html += '<h3 class="mb-0 imp-tile__num">' + created + '</h3>';
      html += '<small class="text-muted">Добавлено</small>';
      html += '</div></div></div>';
    }
    
    if (updated > 0) {
      html += '<div class="col-md-3"><div class="card border-info"><div class="card-body text-center">';
      html += '<i class="fas fa-sync fa-2x text-info mb-2"></i>';
      html += '<h3 class="mb-0">' + updated + '</h3>';
      html += '<small class="text-muted">Обновлено</small>';
      html += '</div></div></div>';
    }
    
    if (skipped > 0) {
      html += '<div class="col-md-3"><div class="card border-info"><div class="card-body text-center">';
      html += '<i class="fas fa-copy fa-2x text-info mb-2"></i>';
      html += '<h3 class="mb-0">' + skipped + '</h3>';
      html += '<small class="text-muted">Дубликатов</small>';
      html += '</div></div></div>';
    }
    
    if (hasErrors) {
      html += '<div class="col-md-3"><div class="card border-danger"><div class="card-body text-center">';
      html += '<i class="fas fa-times-circle fa-2x text-danger mb-2"></i>';
      html += '<h3 class="mb-0">' + errors.length + '</h3>';
      html += '<small class="text-muted">Ошибок</small>';
      html += '</div></div></div>';
    }
    
    html += '</div>'; // Конец row
    
    // Информация об ошибках валидации
    if (hasErrors) {
      // Группируем ошибки по типу
      const errorGroups = {};
      errors.forEach(err => {
        const msg = err.message || 'Неизвестная ошибка';
        if (!errorGroups[msg]) {
          errorGroups[msg] = { message: msg, count: 0 };
        }
        errorGroups[msg].count++;
      });
      
      // Отображаем каждую группу ошибок
      Object.values(errorGroups).forEach(group => {
        html += '<div class="alert alert-danger">';
        html += '<div class="d-flex align-items-center">';
        html += '<i class="fas fa-exclamation-circle fa-2x text-danger me-3"></i>';
        html += '<div>';
        
        // Формируем понятное сообщение
        let userMessage = '';
        if (group.message === 'Login is required') {
          userMessage = 'Не заполнено обязательное поле <strong>Login</strong>';
        } else if (group.message === 'Status is required') {
          userMessage = 'Не заполнено обязательное поле <strong>Status</strong>';
        } else if (group.message.includes('already exists')) {
          userMessage = 'Дубликаты логинов';
        } else {
          userMessage = group.message;
        }
        
        html += '<h6 class="mb-1">' + userMessage + ': ' + group.count + ' ' + (group.count === 1 ? 'строка' : group.count < 5 ? 'строки' : 'строк') + '</h6>';
        html += '<small class="text-muted">Проверьте CSV файл и исправьте ошибки в указанных строках</small>';
        html += '</div>';
        html += '</div>';
        html += '</div>';
      });
    }
    
    // Информация о пропущенных аккаунтах (дубликаты) — со списком логинов и кнопкой копирования
    if (hasSkipped) {
      var dupLogins = skipped_details
        .map(function (d) { return (d && d.login != null) ? String(d.login) : ''; })
        .filter(function (s) { return s !== ''; });
      var loginsText = dupLogins.join('\n');
      var loginsAttr = loginsText.replace(/&/g, '&amp;').replace(/"/g, '&quot;');
      var escapeHtml = function (s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
      };

      html += '<div id="skippedDetailsSection" class="alert alert-info">';
      html += '  <div class="d-flex align-items-start">';
      html += '    <i class="fas fa-info-circle fa-2x text-info me-3 mt-1"></i>';
      html += '    <div class="flex-grow-1">';
      html += '      <div class="d-flex justify-content-between align-items-center mb-2">';
      html += '        <h6 class="mb-0">Обнаружено ' + skipped + ' ' + (skipped === 1 ? 'дубликат' : skipped < 5 ? 'дубликата' : 'дубликатов') + '</h6>';
      if (dupLogins.length > 0) {
        html += '        <button type="button" class="btn btn-sm btn-outline-info" id="copyDupLoginsBtn" data-logins="' + loginsAttr + '">';
        html += '          <i class="fas fa-copy"></i> Копировать логины';
        html += '        </button>';
      }
      html += '      </div>';
      html += '      <small class="text-muted d-block mb-2">Аккаунты с такими логинами уже существуют в базе и не были загружены повторно.</small>';
      if (dupLogins.length > 0) {
        html += '      <details>';
        html += '        <summary class="text-info" style="cursor:pointer">Показать список логинов (' + dupLogins.length + ')</summary>';
        html += '        <pre class="mb-0 mt-2 p-2 bg-light border rounded" style="max-height:240px;overflow:auto;font-size:.85rem">' + escapeHtml(loginsText) + '</pre>';
        html += '      </details>';
      }
      html += '    </div>';
      html += '  </div>';
      html += '</div>';
    }
    
    // Сообщение об успехе. Крупная зелёная галочка празднует только здесь —
    // при ошибках этой строки нет, и праздновать нечего.
    const allGood = !hasErrors && (created > 0 || updated > 0);
    if (allGood) {
      html += '<div class="alert alert-success text-center imp-done">';
      html += '<div class="imp-done__badge" aria-hidden="true"><span class="vld-ripple"></span>' + OK_MARK_SVG +
        '<canvas class="imp-done__sparks"></canvas></div>';
      html += '<h5>Импорт завершён успешно!</h5>';
      html += '<p class="mb-0">Все аккаунты были обработаны без ошибок.</p>';
      html += '</div>';
    }
    
    html += '</div>'; // Конец import-results-summary
    
    body.innerHTML = html;

    // Кнопка копирования списка логинов-дубликатов в буфер обмена
    var copyBtn = body.querySelector('#copyDupLoginsBtn');
    if (copyBtn) {
      copyBtn.addEventListener('click', function () {
        var text = copyBtn.getAttribute('data-logins') || '';
        text = text.replace(/&quot;/g, '"').replace(/&amp;/g, '&');
        var done = function () {
          var orig = copyBtn.innerHTML;
          copyBtn.innerHTML = '<i class="fas fa-check"></i> Скопировано';
          copyBtn.classList.add('btn-success');
          copyBtn.classList.remove('btn-outline-info');
          setTimeout(function () {
            copyBtn.innerHTML = orig;
            copyBtn.classList.remove('btn-success');
            copyBtn.classList.add('btn-outline-info');
          }, 1500);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(done).catch(function () {
            var ta = document.createElement('textarea');
            ta.value = text; document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
            document.body.removeChild(ta);
          });
        } else {
          var ta = document.createElement('textarea');
          ta.value = text; document.body.appendChild(ta); ta.select();
          try { document.execCommand('copy'); done(); } catch (e) {}
          document.body.removeChild(ta);
        }
      });
    }

    // Движение заводим ДО показа: задержки рассчитаны на проявление окна
    // (~0,2 с), а конечный вид у галочек уже стоит в разметке — без кадров
    // (скрытая вкладка) человек всё равно видит итог. «Меньше движения»
    // проверяет сам модуль. Нет модуля — окно просто без движения.
    const M = window.DashboardValidateMotion;
    if (M && M.marks) {
      if (created > 0 && typeof M.marks.drawIn === 'function') M.marks.drawIn(body.querySelector('.imp-tiles'), 260);
      if (allGood && typeof M.marks.cheer === 'function') M.marks.cheer(body.querySelector('.imp-done__badge'), 320);
    }

    // Показываем модальное окно
    if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
      const modalInstance = bootstrap.Modal.getOrCreateInstance(modal);
      modalInstance.show();
    }
  }
  
  /**
   * Симулирует прогресс загрузки
   * @param {number} estimatedDuration - Оценочная длительность в мс
   * @returns {object} - Объект с функциями для управления прогрессом
   */
  function simulateProgress(estimatedDuration) {
    const progressContainer = cache.getById('importProgressContainer');
    const progressBar = cache.getById('importProgressBar');
    const progressPercent = cache.getById('importProgressPercent');
    
    if (!progressContainer || !progressBar) return { complete: () => {}, cancel: () => {} };
    
    progressContainer.classList.remove('d-none');
    
    let currentProgress = 0;
    const step = 100 / (estimatedDuration / 500); // Обновление каждые 500ms
    
    const interval = setInterval(() => {
      currentProgress += step;
      if (currentProgress >= 95) {
        currentProgress = 95; // Останавливаемся на 95%, пока не придёт ответ
        clearInterval(interval);
      }
      
      progressBar.style.width = currentProgress + '%';
      progressBar.setAttribute('aria-valuenow', Math.round(currentProgress));
      if (progressPercent) {
        progressPercent.textContent = Math.round(currentProgress) + '%';
      }
    }, 500);
    
    return {
      complete: () => {
        clearInterval(interval);
        progressBar.style.width = '100%';
        progressBar.setAttribute('aria-valuenow', 100);
        if (progressPercent) {
          progressPercent.textContent = '100%';
        }
        setTimeout(() => {
          progressContainer.classList.add('d-none');
        }, 1000);
      },
      cancel: () => {
        clearInterval(interval);
        progressContainer.classList.add('d-none');
      }
    };
  }
  
  // Глобальный контроллер для отмены запроса
  let currentAbortController = null;
  
  async function handleUpload(e) {
    if (e && typeof e.preventDefault === 'function') e.preventDefault();

    const form = cache.getById('uploadAccountsForm');
    const submitBtn = cache.getById('uploadAccountsBtn');
    const errorsDiv = cache.getById('addAccountErrors');
    const successDiv = cache.getById('addAccountSuccess');
    const fileInput = cache.getById('accountsFile');
    const previewContainer = cache.getById('csvPreviewContainer');
    
    let progressControl = null;
    
    // Создаём новый AbortController для этого запроса
    currentAbortController = new AbortController();

    if (errorsDiv) errorsDiv.classList.add('d-none');
    if (successDiv) successDiv.classList.add('d-none');
    if (previewContainer) previewContainer.classList.add('d-none');

    if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
      if (errorsDiv) { errorsDiv.textContent = 'Пожалуйста, выберите файл для загрузки'; errorsDiv.classList.remove('d-none'); }
      return;
    }

    const file = fileInput.files[0];
    const maxSize = config.MAX_IMPORT_FILE_SIZE || (20 * 1024 * 1024);
    if (file.size > maxSize) {
      if (errorsDiv) { errorsDiv.textContent = `Файл слишком большой. Максимальный размер: ${Math.round(maxSize / 1024 / 1024)} MB`; errorsDiv.classList.remove('d-none'); }
      return;
    }

    const allowedExtensions = ['.csv', '.txt'];
    const hasValidExt = allowedExtensions.some(ext => file.name.toLowerCase().endsWith(ext));
    if (!hasValidExt) {
      if (errorsDiv) { errorsDiv.textContent = 'Поддерживаются только файлы CSV или TXT'; errorsDiv.classList.remove('d-none'); }
      return;
    }
    
    // НОВОЕ: Клиентская валидация CSV перед отправкой
    log.debug('[UPLOAD] Начало валидации CSV файла...');
    
    try {
      const validation = await validateCsvFile(file);
      
      // Показываем предпросмотр
      if (validation.preview) {
        showCsvPreview(validation.preview);
      }
      
      // Показываем предупреждения (не блокируют загрузку)
      if (validation.warnings.length > 0) {
        const warningMsg = '<div class="mb-2"><strong><i class="fas fa-exclamation-triangle me-1" aria-hidden="true"></i>Предупреждения:</strong></div>' + 
                          validation.warnings.map(w => '• ' + w).join('<br>');
        if (errorsDiv) {
          errorsDiv.innerHTML = warningMsg;
          errorsDiv.classList.remove('d-none', 'alert-danger');
          errorsDiv.classList.add('alert-warning');
        }
      }
      
      // Показываем ошибки (блокируют загрузку)
      if (!validation.valid) {
        const hasLoginErrors = validation.errors.some(e => e.toLowerCase().includes('login'));
        const hint = hasLoginErrors
          ? '<div class="mt-3"><small class="text-muted"><strong>Подсказка:</strong> Колонка <code>login</code> (первая колонка) — обязательна. Каждый аккаунт должен иметь уникальный логин. Заполните её в Excel/Sheets и сохраните файл.</small></div>'
          : '';
        const errorMsg = '<div class="mb-2"><strong><i class="fas fa-times-circle me-1" aria-hidden="true"></i>Ошибки валидации:</strong></div>' + 
                        validation.errors.map(e => '• ' + e).join('<br>') +
                        '<div class="mt-3"><small>Исправьте ошибки в CSV файле и попробуйте снова.</small></div>' +
                        hint;
        if (errorsDiv) {
          errorsDiv.innerHTML = errorMsg;
          errorsDiv.classList.remove('d-none', 'alert-warning');
          errorsDiv.classList.add('alert-danger');
        }
        log.warn('[UPLOAD] Валидация не прошла:', validation.errors);
        return; // Останавливаем загрузку
      }
      
      log.debug('[UPLOAD] Валидация успешна');
      
    } catch (validationError) {
      log.error('[UPLOAD] Ошибка валидации:', validationError);
      if (errorsDiv) {
        errorsDiv.textContent = 'Ошибка при проверке файла: ' + validationError.message;
        errorsDiv.classList.remove('d-none');
      }
      return;
    }

    const formData = new FormData(form);

    // Режим «Обновить» перезаписывает данные существующих аккаунтов, а импорт НЕ
    // пишет в журнал отмены — откатить нечем. Поэтому спрашиваем явно, и только
    // для этого режима: «Пропустить» и «Показать ошибку» ничего не портят.
    if (formData.get('duplicate_action') === 'update') {
      // Своё окно (modules/dialogs.js), «опасное»: фокус стоит на «Отмена».
      const ok = await window.DashboardDialogs.confirm({
        title: 'Перезаписать существующие аккаунты данными из файла?',
        message: 'Режим «Обновить»: данные существующих аккаунтов будут перезаписаны значениями из файла.\n' +
          'Пустые ячейки не тронут поле, но заполненные заменят текущие значения.\n' +
          'Отменить импорт нельзя — он не попадает в журнал отмены.',
        confirmText: 'Продолжить',
        danger: true
      });
      if (!ok) {
        if (submitBtn) submitBtn.disabled = false;
        return;
      }
    }

    if (submitBtn) {
      submitBtn.disabled = true;
      const originalText = submitBtn.innerHTML;
      submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Загрузка...';

      try {
        // Оценка длительности импорта: 1000 строк ≈ 10 секунд.
        // Число строк берём из data-total-rows, который проставляет
        // showCsvPreview. Раньше здесь стоял match(/\d+/) по тексту контейнера,
        // а заголовок предпросмотра — «первые 10 строк из N»: регулярка всегда
        // доставала 10, оценка выходила 100 мс, и полоса на первом же тике
        // прыгала с 0% сразу на 95% независимо от размера файла.
        // (проверено в браузере 2026-08-10 на файле из 4000 строк)
        const previewEl = cache.getById('csvPreviewContainer');
        const rowCount = parseInt((previewEl && previewEl.getAttribute('data-total-rows')) || '100', 10) || 100;
        const estimatedDuration = Math.min(rowCount * 10, 30000); // Максимум 30 секунд
        progressControl = simulateProgress(estimatedDuration);
        
        const response = await fetch(window.getTableAwareUrl('import_accounts.php'), {
          method: 'POST',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          body: formData,
          signal: currentAbortController.signal  // ← Поддержка отмены
        });

        const ct = response.headers.get('content-type') || '';
        const isJson = ct.includes('application/json');

        if (!response.ok) {
          if (isJson) {
            const errData = await response.json();
            throw new Error(errData.error || `Ошибка ${response.status}: ${response.statusText}`);
          }
          const errText = await response.text().catch(() => '');
          throw new Error(errText || `Ошибка ${response.status}: ${response.statusText}`);
        }

        const result = isJson ? await response.json() : null;
        if (!result || !result.success) throw new Error(result?.error || 'Ошибка при загрузке файла');

        // Показываем детальные результаты в модальном окне
        showImportResults(result);
        
        const created = result.created || 0;
        const updated = result.updated || 0;
        const duplicates = result.skipped || 0;
        const errorsCount = result.errors ? result.errors.length : 0;
        const errorGroups = {};
        if (result.errors && result.errors.length > 0) {
          result.errors.forEach(err => {
            const msg = err.message || 'Неизвестная ошибка';
            if (!errorGroups[msg]) errorGroups[msg] = { message: msg, count: 0, examples: [] };
            errorGroups[msg].count++;
            if (errorGroups[msg].examples.length < 5) errorGroups[msg].examples.push(err.row);
          });
        }

        if (typeof window.showToast === 'function') {
          let toastMsg = '';
          if (created > 0) toastMsg += `Добавлено: ${created}`;
          if (updated > 0) toastMsg += (toastMsg ? '\n' : '') + `Обновлено: ${updated}`;
          if (duplicates > 0) toastMsg += (toastMsg ? '\n' : '') + `Пропущено (дубликаты): ${duplicates}`;
          // Предупреждения разбора файла: строки, которые вообще не дошли до
          // импорта (обрезанный файл, строки-«комментарии», несовпадение колонок).
          // Показываем обязательно: раньше они были только в логе, и пользователь
          // считал, что залил весь файл целиком.
          const warnings = Array.isArray(result.warnings) ? result.warnings : [];
          warnings.forEach(w => { toastMsg += (toastMsg ? '\n' : '') + w; });
          if (errorsCount > 0) {
            const keys = Object.keys(errorGroups);
            const hr = keys[0] === 'Status is required' ? 'отсутствует статус' : keys[0] === 'Login is required' ? 'отсутствует логин' : keys[0].toLowerCase();
            toastMsg += (toastMsg ? '\n' : '') + `Не добавлено (${hr}): ${errorsCount}`;
          }
          if (!toastMsg) toastMsg = 'Импорт завершён';
          window.showToast(toastMsg, (errorsCount > 0 || duplicates > 0) ? 'warning' : 'success');
        }

        if (errorsDiv) {
          if (errorsCount > 0) {
            let html = '<div class="import-result-details"><h6 class="mb-3"><i class="fas fa-exclamation-triangle text-warning me-2"></i>Детали ошибок импорта:</h6>';
            Object.values(errorGroups).forEach(g => {
              let title = g.message;
              if (g.message === 'Status is required') title = 'Отсутствует статус';
              else if (g.message === 'Login is required') title = 'Отсутствует логин';
              else if (g.message.includes('already exists')) title = 'Дубликат логина';
              html += `<div class="mb-3"><div class="fw-semibold mb-1">${title} <span class="badge bg-danger">${g.count}</span></div>`;
              if (g.examples.length > 0) html += `<div class="text-muted small">Примеры строк: ${g.examples.join(', ')}</div>`;
              html += '</div>';
            });
            html += '<div class="mt-3 p-2 bg-light rounded"><small class="text-muted"><strong>Рекомендации:</strong><br>';
            if (errorGroups['Status is required']) html += '• Заполните поле "status" для всех строк<br>';
            if (errorGroups['Login is required']) html += '• Заполните поле "login" для всех строк<br>';
            if (duplicates > 0) html += '• Проверьте, не дублируются ли логины в файле<br>';
            html += '• Исправьте ошибки в файле и попробуйте снова</small></div></div>';
            errorsDiv.innerHTML = html;
            errorsDiv.classList.remove('d-none');
          } else { errorsDiv.classList.add('d-none'); errorsDiv.innerHTML = ''; }
        }

        if (form) form.reset();
        if (successDiv) { successDiv.classList.add('d-none'); successDiv.innerHTML = ''; }

        if (errorsCount === 0) {
          const modal = cache.getById('addAccountModal');
          if (modal && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            const inst = bootstrap.Modal.getInstance(modal) || bootstrap.Modal.getOrCreateInstance(modal);
            if (inst) inst.hide();
            else { const btn = modal.querySelector('[data-bs-dismiss="modal"]'); if (btn) btn.click(); }
          }
        } else if (errorsDiv) {
          setTimeout(() => errorsDiv.scrollIntoView({ behavior: 'smooth', block: 'nearest' }), 100);
        }

        setTimeout(() => {
          if (typeof window.refreshDashboardData === 'function') {
            window.refreshDashboardData().catch(err => { if (err.name !== 'AbortError') window.location.reload(); });
          } else window.location.reload();
        }, 400);
      } catch (err) {
        if (progressControl) progressControl.cancel();
        
        // Обработка отмены запроса пользователем
        if (err.name === 'AbortError') {
          log.info('[UPLOAD] Запрос отменён пользователем');
          return; // Не показываем ошибку при отмене
        }
        
        const msg = (err instanceof Error ? err.message : String(err)) || 'Ошибка при загрузке файла';
        const safe = document.createElement('div');
        safe.textContent = msg;
        const safeMsg = safe.textContent || msg;
        if (errorsDiv) { errorsDiv.textContent = safeMsg; errorsDiv.classList.remove('d-none'); }
        if (typeof window.showToast === 'function') window.showToast(safeMsg, 'error');
      } finally {
        if (progressControl) progressControl.complete();
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = originalText; }
      }
    }
  }

  window.handleUploadAccountsGlobal = handleUpload;
  let initialized = false;
  function initialize() {
    if (initialized) return;
    bindForm();
    bindCancelImport();
    initialized = true;
  }
  window.DashboardUpload = { 
    init: initialize,
    handleUpload,
    validateCsvFile,
    showCsvPreview,
    showImportResults
  };

  function bindForm() {
    const uploadForm = cache.getById('uploadAccountsForm');
    const uploadBtn = cache.getById('uploadAccountsBtn');
    const fileInput = cache.getById('accountsFile');
    
    if (uploadForm) uploadForm.addEventListener('submit', e => { e.preventDefault(); handleUpload(e); });

    // Имя выбранного файла пишем сами, по-русски: системное поле выбора
    // спрятано (оно пишет «Choose File / No file chosen» на языке браузера).
    // form.reset() после загрузки событие change не шлёт — поэтому и на reset;
    // значения формы сбрасываются ПОСЛЕ события, отсюда setTimeout.
    const fileName = cache.getById('accountsFileName');
    const showFileName = function () {
      if (!fileName || !fileInput) return;
      const file = fileInput.files && fileInput.files[0];
      fileName.textContent = file ? file.name : 'Файл не выбран';
      fileName.classList.toggle('is-empty', !file);
    };
    if (uploadForm) uploadForm.addEventListener('reset', function () { setTimeout(showFileName, 0); });
    
    if (uploadBtn) {
      uploadBtn.addEventListener('click', function(e) {
        log.debug('[UPLOAD BTN] Клик по кнопке загрузки');
        
        // Проверяем, не заблокирована ли кнопка
        if (uploadBtn.disabled || uploadBtn.classList.contains('disabled')) {
          log.warn('[UPLOAD BTN] Кнопка заблокирована, игнорируем клик');
          e.preventDefault();
          e.stopPropagation();
          return;
        }
        
        e.preventDefault();
        e.stopPropagation();
        
        const form = cache.getById('uploadAccountsForm');
        const fileInput = cache.getById('accountsFile');
        
        if (form && fileInput && fileInput.files && fileInput.files.length > 0) {
          log.debug('[UPLOAD BTN] Файл выбран, начинаем загрузку');
          handleUpload({ preventDefault: () => {} });
        } else {
          log.warn('[UPLOAD BTN] Файл не выбран');
          const errorsDiv = cache.getById('addAccountErrors');
          if (errorsDiv) { 
            errorsDiv.textContent = 'Пожалуйста, выберите файл для загрузки'; 
            errorsDiv.classList.remove('d-none'); 
          }
        }
      });
    }
    
    // НОВОЕ: Автоматическая валидация при выборе файла
    if (fileInput) {
      fileInput.addEventListener('change', async function(e) {
        showFileName();
        const errorsDiv = cache.getById('addAccountErrors');
        const previewContainer = cache.getById('csvPreviewContainer');
        
        if (errorsDiv) errorsDiv.classList.add('d-none');
        if (previewContainer) previewContainer.classList.add('d-none');
        
        // Разблокируем кнопку по умолчанию
        if (uploadBtn) {
          uploadBtn.disabled = false;
          uploadBtn.classList.remove('disabled');
        }
        
        if (!e.target.files || e.target.files.length === 0) {
          return;
        }
        
        const file = e.target.files[0];
        
        log.debug('[FILE CHANGE] Начало автоматической валидации...', {
          fileName: file.name,
          fileSize: file.size,
          fileType: file.type
        });
        
        // Показываем индикатор загрузки
        if (uploadBtn) {
          const originalText = uploadBtn.innerHTML;
          uploadBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Проверка файла...';
          uploadBtn.disabled = true;
          uploadBtn.dataset.originalText = originalText;
        }
        
        try {
          const validation = await validateCsvFile(file);
          
          // Показываем предпросмотр
          if (validation.preview) {
            showCsvPreview(validation.preview);
          }
          
          // Показываем предупреждения (НЕ блокируют кнопку)
          if (validation.warnings.length > 0) {
            const warningMsg = '<div class="mb-2"><strong><i class="fas fa-exclamation-triangle me-1" aria-hidden="true"></i>Предупреждения:</strong></div>' + 
                              validation.warnings.map(w => '• ' + w).join('<br>');
            if (errorsDiv) {
              errorsDiv.innerHTML = warningMsg;
              errorsDiv.classList.remove('d-none', 'alert-danger');
              errorsDiv.classList.add('alert-warning');
            }
          }
          
          // Показываем ошибки
          if (!validation.valid) {
            const hasLoginErrors = validation.errors.some(err => err.toLowerCase().includes('login'));
            const loginHint = hasLoginErrors
              ? '<div class="mt-2"><small class="text-muted"><strong>Подсказка:</strong> Колонка <code>login</code> (1-я колонка) обязательна. Укажите уникальный логин для каждого аккаунта.</small></div>'
              : '';
            const errorMsg = '<div class="mb-2"><strong><i class="fas fa-times-circle me-1" aria-hidden="true"></i>Ошибки валидации:</strong></div>' + 
                            validation.errors.map(e => '• ' + e).join('<br>') +
                            '<div class="mt-3"><small>' + 
                            (validation.preview && validation.preview.isPartial 
                              ? 'Файл большой, проверена только часть. Полная валидация будет на сервере. Вы можете продолжить загрузку.' 
                              : 'Исправьте ошибки в CSV файле и выберите файл заново.') +
                            '</small></div>' + loginHint;
            if (errorsDiv) {
              errorsDiv.innerHTML = errorMsg;
              errorsDiv.classList.remove('d-none', 'alert-warning');
              errorsDiv.classList.add('alert-danger');
            }
            
            // НОВАЯ ЛОГИКА БЛОКИРОВКИ:
            if (uploadBtn) {
              const isPartialValidation = validation.preview && validation.preview.isPartial;
              const hasCriticalError = validation.errors.some(err => 
                err.includes('отсутствуют обязательные поля') || 
                err.includes('Файл пустой') ||
                (err.toLowerCase().includes('login') && err.includes('отсутствует'))
              );
              
              if (isPartialValidation) {
                // Partial validation - ВСЕГДА разблокируем (серверная валидация сделает финальную проверку)
                uploadBtn.disabled = false;
                uploadBtn.classList.remove('disabled');
                log.debug('[FILE CHANGE] Partial validation - кнопка разблокирована');
              } else if (hasCriticalError) {
                // Критическая ошибка в маленьком файле - блокируем
                uploadBtn.disabled = true;
                uploadBtn.classList.add('disabled');
                log.debug('[FILE CHANGE] Критическая ошибка - кнопка заблокирована');
              } else {
                // Некритические ошибки (неверное кол-во строк и т.п.) - разблокируем
                uploadBtn.disabled = false;
                uploadBtn.classList.remove('disabled');
                log.debug('[FILE CHANGE] Некритическая ошибка - кнопка разблокирована');
              }
            }
          } else {
            // Если нет ошибок - разблокируем кнопку
            if (uploadBtn) {
              uploadBtn.disabled = false;
              uploadBtn.classList.remove('disabled');
              log.debug('[FILE CHANGE] Кнопка разблокирована - валидация успешна');
            }
          }
          
        } catch (validationError) {
          log.error('[FILE CHANGE] Ошибка валидации:', validationError);
          // При ошибке валидации - разблокируем кнопку (пусть попробует отправить)
          if (uploadBtn) {
            uploadBtn.disabled = false;
            uploadBtn.classList.remove('disabled');
          }
        } finally {
          // Восстанавливаем текст кнопки
          if (uploadBtn && uploadBtn.dataset.originalText) {
            uploadBtn.innerHTML = uploadBtn.dataset.originalText;
            delete uploadBtn.dataset.originalText;
          }
        }
      });
    }
  }
  
  /**
   * Привязывает обработчик кнопки отмены импорта
   */
  function bindCancelImport() {
    const cancelBtn = cache.getById('cancelImportBtn');
    if (cancelBtn) {
      cancelBtn.addEventListener('click', function() {
        if (currentAbortController) {
          currentAbortController.abort();
          log.info('[IMPORT] Импорт отменён пользователем');
          
          const progressContainer = cache.getById('importProgressContainer');
          if (progressContainer) {
            progressContainer.classList.add('d-none');
          }
          
          if (typeof window.showToast === 'function') {
            window.showToast('Импорт отменён', 'warning');
          }
          
          // Сбрасываем контроллер
          currentAbortController = null;
        }
      });
    }
  }

  // Инициализация с обработкой ошибок
  try {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function() {
        try {
          initialize();
        } catch (err) {
          console.error('[DASHBOARD-UPLOAD] Ошибка при инициализации после DOMContentLoaded:', err);
        }
      });
    } else {
      initialize();
    }
  } catch (err) {
    console.error('[DASHBOARD-UPLOAD] Критическая ошибка при загрузке модуля:', err);
  }
})();
