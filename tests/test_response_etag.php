<?php
require_once __DIR__ . '/../includes/ResponseHeaders.php';
$tag = hash('sha256', 'dashboard');
foreach (['"' . $tag . '"', '"' . $tag . '-gzip"', 'W/"' . $tag . '-gzip"', 'W/"' . $tag . '"'] as $candidate) {
    if (!ResponseHeaders::matchesETag($tag, $candidate)) {
        throw new RuntimeException('Не распознана метка неизменившегося ответа');
    }
}
foreach (['', '*', $tag, '"other-gzip"', '"' . $tag . '-gzip-gzip"', '"' . $tag . '-other"'] as $candidate) {
    if (ResponseHeaders::matchesETag($tag, $candidate)) {
        throw new RuntimeException('Ложное совпадение метки страницы');
    }
}
echo "OK: ETag и сжатие на прокси\n";
