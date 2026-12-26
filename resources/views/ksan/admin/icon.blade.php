<?php
$paths=[
    'clock'=>'M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18M12 7v5l3 2',
    'search'=>'M10 3a7 7 0 1 1 0 14 7 7 0 1 1 0-14M15 15l6 6',
    'alert'=>'M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18M12 7v6M12 16v.2',
    'platforms'=>'M3 8l9-5 9 5-9 5zM3 12l9 5 9-5M3 16l9 5 9-5',
    'sellers'=>'M9 4a3.5 3.5 0 1 1 0 7 3.5 3.5 0 1 1 0-7M2 20v-1a7 5 0 0 1 14 0v1M16 4a3.5 3.5 0 0 1 0 7M18 14q4 1 4 6',
    'seller_cards'=>'M3 10l2-6h14l2 6q-2.25 4-4.5 0-2.25 4-4.5 0-2.25 4-4.5 0Q5.25 14 3 10M5 12v8h14v-8M10 20v-5h4v5',
    'offers'=>'M3 4h9l9 9-8 8-10-10zM7 8h.1',
    'views'=>'M2 12Q12 -3 22 12 12 27 2 12ZM12 9a3 3 0 1 1 0 6 3 3 0 1 1 0-6',
    'clicks'=>'M8 8l13 5-6 2-2 6zM4 4l1 1M9 2v2M2 9h2M4 14l1-1M13 5l1-1',
    'messages'=>'M4 4h16v13H9l-5 4zM8 9h8M8 13h5',
    'support'=>'M4 15v-4a8 8 0 0 1 16 0v5q0 5-7 5M4 11h3v6H5q-2 0-2-2v-2q0-2 1-2M20 11h-3v6h2q2 0 2-2v-2q0-2-1-2',
    'image'=>'M3 4h18v16H3zM3 17l5-5 4 4 4-5 5 5M8 8h.1',
    'menu'=>'M3 6h18M3 12h18M3 18h18',
    'arrow'=>'M4 12h16M14 6l6 6-6 6',
    'logout'=>'M10 4H4v16h6M9 12h12M16 7l5 5-5 5',
    'plus'=>'M12 4v16M4 12h16',
    'user'=>'M12 3a4 4 0 1 1 0 8 4 4 0 1 1 0-8M4 21a8 7 0 0 1 16 0',
];
?>
<svg class="ui-icon" viewBox="0 0 24 24" fill="none" width="18" height="18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?= e($paths[$name]??'') ?>"/></svg>
