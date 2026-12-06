<?php
/**
 * Анимированные значки кнопок панели.
 *
 * Чертежи — набор Lucide Animated (каталог 21st.dev, github.com/pqoqubbw/icons,
 * лицензия MIT). Там значки — компоненты React с библиотекой motion; React в
 * панели нет, поэтому перенесена только геометрия (те же пути SVG), а движение
 * переписано на CSS — assets/css/animated-icons.css. Части, которые двигаются,
 * помечены классами ai-*.
 *
 * Почему SVG лежит внутри <i>: правила кнопок панели задают значкам размер и
 * цвет селектором «.btn i» (в узком окне подпись кнопки гасится font-size: 0,
 * а значку возвращается свой размер). Обёртка <i> получает те же правила, SVG
 * внутри занимает 1em и красится currentColor — новые значки встают на место
 * шрифтовых без правки этих правил.
 *
 * Значки без движения в наборе Lucide Animated (стрелки переноса, ярлык,
 * лист таблицы) взяты из обычного Lucide того же рисунка, движение для них
 * придумано здесь в том же духе.
 *
 * Где стоят: кнопки главной, а с 06.12.2026 и других страниц (избранное,
 * корзина, страница аккаунта, история, журналы, дубли, связки, вход).
 * Значки в пагинации, звёздочки избранного (их класс меняет скрипт),
 * логотипы (Facebook) и значки-украшения в карточках остаются шрифтовыми.
 *
 * Чего здесь нет: значков, которые рисует JavaScript (свои карточки, журнал
 * главной) — они остаются шрифтовыми. Исключения — кнопка «Сохранённые
 * фильтры» (assets/js/saved-filters.js) и кнопки окна подробностей журнала
 * действий (admin_logs.php): разметка повторена там дословно, совпадение
 * стережёт тест.
 */
class AnimatedIcons
{
    /**
     * Внутренность SVG для каждого значка (viewBox 0 0 24 24).
     * pathLength="1" нужен линиям, которые «рисуются»: длина считается
     * единицей, и одно правило CSS подходит к любой линии.
     */
    const SHAPES = array(
        // refresh-cw: поворот на 50° при наведении
        'refresh' => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
        // settings: шестерёнка поворачивается на пол-оборота
        'settings' => '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>',
        // delete: крышка приподнимается, перегородки чуть опускаются
        'trash' => '<g class="ai-lid"><path d="M3 6h18"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></g><path d="M19 8v12c0 1-1 2-2 2H7c-1 0-2-1-2-2V8"/><g class="ai-ribs"><line x1="10" x2="10" y1="11" y2="17"/><line x1="14" x2="14" y1="11" y2="17"/></g>',
        // plus: пол-оборота
        'plus' => '<path d="M5 12h14"/><path d="M12 5v14"/>',
        // check-check: обе галочки рисуются заново, вторая чуть позже
        'check-check' => '<path class="ai-draw" pathLength="1" d="M2 12 7 17L18 6"/><path class="ai-draw ai-draw--late" pathLength="1" d="M13 16L14.5 17.5L22 10"/>',
        // undo: остриё стрелки качается назад, дуга на миг укорачивается
        'undo' => '<path class="ai-undo-head" d="M3 7v6h6"/><path class="ai-undo-arc" pathLength="1" d="M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13"/>',
        // history: стрелка отводится назад, стрелки часов проворачиваются
        'history' => '<g class="ai-hist-arrow"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></g><line class="ai-hist-hour" x1="12" x2="12" y1="12" y2="7"/><line class="ai-hist-min" x1="12" x2="16" y1="12" y2="14"/>',
        // sliders-horizontal: ползунки разъезжаются, дорожки тянутся за ними.
        // Дорожка — линия на всю свою наибольшую длину, видимая часть задаётся
        // штрихом (stroke-dasharray в долях длины): CSS не умеет двигать x1/x2
        // у <line>, а растягивание scaleX раздувало бы скруглённые концы.
        'sliders' => '<line class="ai-sl ai-sl-1l" pathLength="1" stroke-dasharray="1 1" x1="3" x2="10" y1="4" y2="4"/><line class="ai-sl ai-sl-1r" pathLength="1" stroke-dasharray=".6364 1" x1="21" x2="10" y1="4" y2="4"/><line class="ai-sl ai-sl-2l" pathLength="1" stroke-dasharray=".5 1" x1="3" x2="13" y1="12" y2="12"/><line class="ai-sl ai-sl-2r" pathLength="1" stroke-dasharray="1 1" x1="21" x2="12" y1="12" y2="12"/><line class="ai-sl ai-sl-3l" pathLength="1" stroke-dasharray="1 1" x1="3" x2="12" y1="20" y2="20"/><line class="ai-sl ai-sl-3r" pathLength="1" stroke-dasharray=".3846 1" x1="21" x2="8" y1="20" y2="20"/><line class="ai-knob ai-knob-1" x1="14" x2="14" y1="2" y2="6"/><line class="ai-knob ai-knob-2" x1="8" x2="8" y1="10" y2="14"/><line class="ai-knob ai-knob-3" x1="16" x2="16" y1="18" y2="22"/>',
        // arrow-right-left (в наборе без движения): стрелки расходятся навстречу своим остриям
        'transfer' => '<g class="ai-arr-top"><path d="m16 3 4 4-4 4"/><path d="M20 7H4"/></g><g class="ai-arr-bot"><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/></g>',
        // clipboard-check: галочка рисуется заново
        'clipboard-check' => '<rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path class="ai-draw" pathLength="1" d="m9 14 2 2 4-4"/>',
        // tag (в наборе без движения): ярлык качается на дырочке
        'tag' => '<g class="ai-tag-body"><path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.432 0l6.568-6.568a2.426 2.426 0 0 0 0-3.432z"/><circle cx="7.5" cy="7.5" r=".5" fill="currentColor"/></g>',
        // square-pen: карандаш чиркает
        'square-pen' => '<path d="M12 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path class="ai-pen" d="M18.375 2.625a1 1 0 0 1 3 3l-9.013 9.014a2 2 0 0 1-.853.505l-2.873.84a.5.5 0 0 1-.62-.62l.84-2.873a2 2 0 0 1 .506-.852z"/>',
        // file-text: строки листа переписываются по очереди
        'file-text' => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path class="ai-row ai-row-1" pathLength="1" d="M10 9H8"/><path class="ai-row ai-row-2" pathLength="1" d="M16 13H8"/><path class="ai-row ai-row-3" pathLength="1" d="M16 17H8"/>',
        // file-spreadsheet (в наборе без движения) — то же движение, что у file-text
        'file-sheet' => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path class="ai-row ai-row-1" pathLength="1" d="M8 13h2"/><path class="ai-row ai-row-2" pathLength="1" d="M14 13h2"/><path class="ai-row ai-row-3" pathLength="1" d="M8 17h2"/><path class="ai-row ai-row-4" pathLength="1" d="M14 17h2"/>',
        // x: штрихи рисуются заново, второй позже
        'x' => '<path class="ai-draw" pathLength="1" d="M18 6 6 18"/><path class="ai-draw ai-draw--later" pathLength="1" d="m6 6 12 12"/>',
        // bookmark: закладка коротко вздрагивает
        'bookmark' => '<path class="ai-bm" d="m19 21-7-4-7 4V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16z"/>',
        // moon + sun: кнопка темы. Оба рисунка в одном значке, видимый
        // выбирает CSS по data-bs-theme на <html> — theme-toggle.js значок не
        // подменяет. При смене темы луна уходит поворотом, солнце выходит;
        // при наведении луна покачивается, у солнца по очереди вспыхивают лучи.
        'theme' => '<g class="ai-moon"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></g><g class="ai-sun"><circle cx="12" cy="12" r="4"/><path class="ai-ray ai-ray-1" d="M12 2v2"/><path class="ai-ray ai-ray-2" d="m19.07 4.93-1.41 1.41"/><path class="ai-ray ai-ray-3" d="M20 12h2"/><path class="ai-ray ai-ray-4" d="m17.66 17.66 1.41 1.41"/><path class="ai-ray ai-ray-5" d="M12 20v2"/><path class="ai-ray ai-ray-6" d="m6.34 17.66-1.41 1.41"/><path class="ai-ray ai-ray-7" d="M2 12h2"/><path class="ai-ray ai-ray-8" d="m4.93 4.93 1.41 1.41"/></g>',
        // ── Значки других страниц (с 06.12.2026) ──
        // arrow-left: «Назад» — остриё подаётся вперёд, древко на миг короче
        'arrow-left' => '<path class="ai-al-head" d="m12 19-7-7 7-7"/><path class="ai-al-shaft" pathLength="1" d="M19 12H5"/>',
        // arrow-right: «Открыть» — то же в другую сторону
        'arrow-right' => '<path class="ai-ar-shaft" pathLength="1" d="M5 12h14"/><path class="ai-ar-head" d="m12 5 7 7-7 7"/>',
        // search: лупа описывает маленький круг «ищу»
        'search' => '<g class="ai-lens"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></g>',
        // download: стрелка опускается в лоток
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><g class="ai-dl-arrow"><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></g>',
        // copy: два листа расходятся
        'copy' => '<rect class="ai-copy-front" width="14" height="14" x="8" y="8" rx="2" ry="2"/><path class="ai-copy-back" d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
        // copy-plus (в наборе без движения): листы расходятся, как у copy, плюс поворачивается
        'copy-plus' => '<g class="ai-copy-front"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><g class="ai-cp-plus"><line x1="15" x2="15" y1="12" y2="18"/><line x1="12" x2="18" y1="15" y2="15"/></g></g><path class="ai-copy-back" d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
        // check: галочка рисуется (и когда появляется «Скопировано» под мышью)
        'check' => '<path class="ai-draw" pathLength="1" d="M4 12 9 17L20 6"/>',
        // eye: глаз моргает
        'eye' => '<path class="ai-eye-lid" d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle class="ai-eye-pupil" cx="12" cy="12" r="3"/>',
        // external-link: стрелка выпрыгивает из рамки вверх-вправо
        'external-link' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><g class="ai-ext-arrow"><path d="M15 3h6v6"/><path d="M10 14 21 3"/></g>',
        // key: ключ поворачивается в замке
        'key' => '<g class="ai-key-body"><path d="m15.5 7.5 2.3 2.3a1 1 0 0 0 1.4 0l2.1-2.1a1 1 0 0 0 0-1.4L19 4"/><path d="m21 2-9.6 9.6"/><circle cx="7.5" cy="15.5" r="5.5"/></g>',
        // sparkles: «Очистить старое» — звезда наливается цветом, искорки мигают
        'sparkles' => '<path class="ai-spark-main" d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z"/><g class="ai-spark-dots"><path d="M20 3v4"/><path d="M22 5h-4"/><path d="M4 17v2"/><path d="M5 18H3"/></g>',
        // flame: «Очистить всё» — пламя разгорается (контур рисуется заново)
        'flame' => '<path class="ai-draw" pathLength="1" d="M8.9 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>',
        // server: «Системные логи» — блоки меняются местами
        'server' => '<g class="ai-srv-top"><rect width="20" height="8" x="2" y="2" rx="2" ry="2"/><line x1="6" x2="10" y1="6" y2="6"/></g><g class="ai-srv-bot"><rect width="20" height="8" x="2" y="14" rx="2" ry="2"/><line x1="6" x2="10" y1="18" y2="18"/></g>',
        // logout: «Выйти» — стрелка выходит за дверь
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><g class="ai-out-arrow"><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></g>',
        // code (в наборе без движения): «Показать JSON» — скобки расходятся
        'code' => '<polyline class="ai-code-r" points="16 18 22 12 16 6"/><polyline class="ai-code-l" points="8 6 2 12 8 18"/>',
        // funnel: подпись «Фильтры» на главной (стоит, не кнопка) и «Применить»
        // в корзине и журналах — там воронка коротко «процеживает»
        'funnel' => '<path d="M10 20a1 1 0 0 0 .553.895l2 1A1 1 0 0 0 14 21v-7a2 2 0 0 1 .517-1.341L21.74 4.67A1 1 0 0 0 21 3H3a1 1 0 0 0-.742 1.67l7.225 7.989A2 2 0 0 1 10 14z"/>',
    );

    /**
     * Значки без движения. Пока пуст: воронка с 06.12.2026 двигается на
     * кнопках «Применить»; подпись «Фильтры» на главной стоит сама собой —
     * движение запускает только кнопка или ссылка вокруг значка.
     */
    const STILL = array();

    /**
     * Имена всех значков набора.
     *
     * @return string[]
     */
    public static function names()
    {
        return array_keys(self::SHAPES);
    }

    /**
     * Разметка значка.
     *
     * Неизвестное имя даёт пустую строку, а не фатал: опечатка в шаблоне не
     * должна ронять страницу на проде. Ловит её tests/test_animated_icons.php.
     *
     * @param string $name  имя из names()
     * @param string $class дополнительные классы обёртки (например, «me-1»)
     * @return string HTML: <i class="ai ai-имя …" aria-hidden="true"><svg …>…</svg></i>
     */
    public static function html($name, $class = '')
    {
        if (!is_string($name) || !array_key_exists($name, self::SHAPES)) {
            return '';
        }
        $cls = 'ai ai-' . $name . ($class !== '' ? ' ' . $class : '');
        return '<i class="' . htmlspecialchars($cls, ENT_QUOTES, 'UTF-8') . '" aria-hidden="true">'
            . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">'
            . self::SHAPES[$name]
            . '</svg></i>';
    }
}
