<?php
// Содержимое примера перенесите в platform_priorities файла config/ksan.php.
// market_alpha / market_beta — примеры platforms.code из БД. Любые другие площадки задаются аналогично.
return [
    'market_alpha' => ['priority' => 70, 'sponsored' => false],
    'market_beta'  => ['priority' => 30, 'sponsored' => true],
];
// 70/30 — сравнительные веса. Это не квота 70% показов и не изменение рейтинга.
