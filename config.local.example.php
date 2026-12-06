<?php
/**
 * Serverde "config.local.php" adi ile kopyalayin ve doldurun.
 * Bu fayl GitHub-a getmir (.gitignore) ve veb-den acilmir (.htaccess).
 */
return [
    'DB_HOST' => 'localhost',
    'DB_USER' => 'cpanelad_istifadeci',
    'DB_PASS' => 'PAROL',
    'DB_NAME' => 'cpanelad_baza',
    'DB_PORT' => 3306,
    // WhatsApp Business (Meta Cloud API) - avtomatik mesajlar. Qurulum: wa_ayar.php
    // 'WA_TOKEN' => 'daimi sistem istifadəçi tokeni',
    // 'WA_PHONE_ID' => 'WhatsApp Phone number ID',
    // 'WA_VERIFY_TOKEN' => 'webhook üçün özünüzün uydurduğunuz söz',
    // 'WA_APP_SECRET' => 'App Secret (webhook imzasını yoxlamaq üçün, istəyə bağlı)',
];
