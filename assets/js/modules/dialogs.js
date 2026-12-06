/**
 * Свои окна вопросов вместо системных окошек браузера
 * (confirm / alert / prompt) — для главной, избранного и корзины, а с
 * 06.12.2026 и для страницы аккаунта (view.php подключает модуль сам,
 * раньше account-view.js).
 *
 * Зачем. Страницы оформлены «как Почта на Маке», а вопросы «Вы уверены?»
 * задавались серыми системными окошками: их вид задаёт браузер, покрасить
 * их нельзя. Владелец: «нужно абсолютно всё сделать под наш стиль»
 * (06.12.2026).
 *
 * Как пользоваться (всё возвращает Promise):
 *   if (!(await DashboardDialogs.confirm({ title: 'Удалить?', danger: true }))) return;
 *   await DashboardDialogs.alert({ title: 'Готово', message: '…' });
 *   const name = await DashboardDialogs.prompt({ title: 'Название фильтра' }); // null — отмена
 * Вместо объекта можно передать строку — она станет заголовком.
 *
 * Параметры: title, message (переводы строк сохраняются), confirmText,
 * cancelText, danger (необратимое: красная кнопка, фокус на «Отмена»),
 * а для prompt ещё label, value, placeholder, maxLength.
 *
 * Почему <dialog>.showModal(), а не окно Bootstrap:
 *   - вопрос часто задаётся ИЗ открытого окна (проверка на валидность,
 *     загрузка файла, перенос). Второе окно Bootstrap поверх первого
 *     спорит с ним за фокус: первое возвращает фокус себе, и Esc закрывает
 *     не то окно. <dialog> живёт в верхнем слое браузера: он поверх всего,
 *     остальная страница на время вопроса не принимает ни щелчков, ни
 *     клавиш, фокус возвращается сам;
 *   - не нужны ни z-index, ни своя «ловушка фокуса».
 *
 * Чего здесь осознанно НЕТ:
 *   - разметки в тексте: всё вставляется как текст (textContent). В вопросе
 *     об отмене стоит описание действия из базы — разметкой оно стать не
 *     должно. Стережёт tests/test_app_dialogs.php;
 *   - очереди: второй вопрос поверх первого браузер покажет сам.
 *
 * Системное окошко остаётся только запасным путём — для браузера, который
 * не умеет <dialog> (Safari старше 15.4).
 */
(function () {
  'use strict';

  var counter = 0;
  var openCount = 0;

  /** Умеет ли браузер показать <dialog> в верхнем слое. */
  function supported() {
    return typeof window.HTMLDialogElement === 'function' &&
      typeof window.HTMLDialogElement.prototype.showModal === 'function';
  }

  function node(tag, className, text) {
    var el = document.createElement(tag);
    if (className) el.className = className;
    if (text !== undefined && text !== null) el.textContent = String(text);
    return el;
  }

  /** Строка → { title }, пусто → {}. */
  function normalize(opts) {
    if (typeof opts === 'string') return { title: opts };
    return opts && typeof opts === 'object' ? opts : {};
  }

  /** Заголовок и пояснение одним текстом — для системного окошка. */
  function plainText(opts) {
    return [opts.title, opts.message].filter(Boolean).join('\n\n');
  }

  /** Запасной путь: системное окошко (браузер без <dialog>). */
  function nativeFallback(kind, opts) {
    if (kind === 'confirm') return window.confirm(plainText(opts));
    if (kind === 'prompt') return window.prompt(plainText(opts) || opts.label || '', opts.value || '');
    window.alert(plainText(opts));
    return undefined;
  }

  /**
   * Показать окно и дождаться ответа.
   *
   * @param {'confirm'|'alert'|'prompt'} kind
   * @param {Object|string} rawOpts
   * @returns {Promise<boolean|string|null|undefined>} confirm — true/false,
   *   prompt — введённая строка или null при отмене, alert — undefined.
   */
  function show(kind, rawOpts) {
    var opts = normalize(rawOpts);
    if (!supported() || !document.body) return Promise.resolve(nativeFallback(kind, opts));

    return new Promise(function (resolve) {
      var id = 'appDialog' + (++counter);
      var cancelValue = kind === 'prompt' ? null : (kind === 'confirm' ? false : undefined);

      var dlg = node('dialog', 'app-dialog' + (opts.danger ? ' is-danger' : ''));
      // Вопрос с «да/нет» и сообщение — alertdialog: читалка сразу прочтёт текст.
      if (kind !== 'prompt') dlg.setAttribute('role', 'alertdialog');

      var form = node('form', 'app-dialog__sheet');
      form.noValidate = true;

      var title = null;
      if (opts.title) {
        title = node('h2', 'app-dialog__title', opts.title);
        title.id = id + 'Title';
        form.appendChild(title);
      }
      var message = null;
      if (opts.message) {
        message = node('p', 'app-dialog__message', opts.message);
        message.id = id + 'Message';
        form.appendChild(message);
      }
      if (title) dlg.setAttribute('aria-labelledby', title.id);
      else if (message) dlg.setAttribute('aria-labelledby', message.id);
      if (title && message) dlg.setAttribute('aria-describedby', message.id);

      var input = null;
      if (kind === 'prompt') {
        input = node('input', 'form-control app-dialog__input');
        input.type = 'text';
        input.id = id + 'Input';
        input.value = opts.value || '';
        input.autocomplete = 'off';
        if (opts.placeholder) input.placeholder = opts.placeholder;
        if (opts.maxLength) input.maxLength = opts.maxLength;
        if (opts.label) {
          var label = node('label', 'app-dialog__label', opts.label);
          label.htmlFor = input.id;
          form.appendChild(label);
        } else if (title) {
          input.setAttribute('aria-labelledby', title.id);
        }
        form.appendChild(input);
      }

      var actions = node('div', 'app-dialog__actions');
      var cancelBtn = null;
      if (kind !== 'alert') {
        cancelBtn = node('button', 'btn btn-outline-secondary', opts.cancelText || 'Отмена');
        cancelBtn.type = 'button';
        actions.appendChild(cancelBtn);
      }
      var okBtn = node('button', 'btn ' + (opts.danger ? 'btn-danger' : 'btn-primary'),
        opts.confirmText || (kind === 'alert' ? 'Понятно' : 'ОК'));
      okBtn.type = 'submit';
      actions.appendChild(okBtn);
      form.appendChild(actions);
      dlg.appendChild(form);

      // Куда встаёт фокус: в поле ввода; у необратимого — на «Отмена», чтобы
      // случайный Enter ничего не удалил; иначе — на главную кнопку.
      var focusTarget = input || (opts.danger && cancelBtn ? cancelBtn : okBtn);
      focusTarget.setAttribute('autofocus', '');

      var settled = false;
      function finish(value) {
        if (settled) return;
        settled = true;
        openCount = Math.max(0, openCount - 1);
        if (dlg.open) dlg.close();   // браузер сам вернёт фокус туда, где он был
        dlg.remove();
        resolve(value);
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        finish(kind === 'prompt' ? input.value : (kind === 'confirm' ? true : undefined));
      });
      if (cancelBtn) cancelBtn.addEventListener('click', function () { finish(cancelValue); });

      // Esc: браузер шлёт cancel и закрывает окно сам — нам остаётся ответить.
      dlg.addEventListener('cancel', function (e) {
        e.preventDefault();
        finish(cancelValue);
      });

      // Щелчок по затемнению — отмена. Смотрим и на то, где кнопку мыши
      // нажали: если текст в поле выделяли и отпустили мышь за окном, это не
      // щелчок по затемнению.
      var pressedOnBackdrop = false;
      dlg.addEventListener('mousedown', function (e) { pressedOnBackdrop = (e.target === dlg); });
      dlg.addEventListener('click', function (e) {
        if (e.target === dlg && pressedOnBackdrop) finish(cancelValue);
        pressedOnBackdrop = false;
      });

      // Клавиши не уходят на страницу: под окном живут горячие клавиши
      // (быстрый поиск, отмена действия), а системное окошко их блокировало.
      ['keydown', 'keyup', 'keypress'].forEach(function (type) {
        dlg.addEventListener(type, function (e) { e.stopPropagation(); });
      });

      document.body.appendChild(dlg);
      openCount++;
      try {
        dlg.showModal();
      } catch (err) {
        // Окно не открылось (например, документ не активен) — не оставляем
        // вопрос без ответа: спрашиваем системным окошком.
        settled = true;
        openCount = Math.max(0, openCount - 1);
        dlg.remove();
        resolve(nativeFallback(kind, opts));
        return;
      }
      if (input) input.select();
    });
  }

  window.DashboardDialogs = {
    /** Вопрос «да / нет». @returns {Promise<boolean>} */
    confirm: function (opts) { return show('confirm', opts); },
    /** Сообщение с одной кнопкой. @returns {Promise<void>} */
    alert: function (opts) { return show('alert', opts); },
    /** Вопрос с полем ввода. @returns {Promise<string|null>} null — отмена. */
    prompt: function (opts) { return show('prompt', opts); },
    /** Открыто ли сейчас хоть одно такое окно. */
    isOpen: function () { return openCount > 0; }
  };
})();
