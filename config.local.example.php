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
    // Çat-bot (AI cavabları): Anthropic API açarı. Ayarlar: mesajlar.php
    // 'AI_API_KEY' => 'sk-ant-...',
    // 'AI_MODEL' => 'claude-haiku-5-5',
    // Şkaf Cızım AI render: Claude 3D şəklə baxıb foto-real render üçün prompt yazır (eyni AI_API_KEY)
    // 'AI_RENDER_MODEL' => 'claude-opus-5-5',
    // Foto-real şəkli çəkən xidmətin açarı (tətbiqdə «Açar: ERP serverində» seçiləndə; telefonlara yazmaq lazım olmur)
    // 'OPENAI_API_KEY' => 'sk-proj-...',
    // 'STABILITY_API_KEY' => 'sk-...',
    // Telegram bot (yalnız bir admin söhbəti): BotFather tokeni, webhook gizli sözü, admin chat ID-si, bağlı users.id
    'TG_BOT_TOKEN' => '',
    'TG_WEBHOOK_SECRET' => '',
    'TG_ADMIN_CHAT_ID' => '',
    'TG_USER_ID' => '',
    // Şkaf Cızım (ölçü/eskiz tətbiqi) ilə əlaqə: uzun gizli açar (ən azı 16 simvol). Eyni açar tətbiqin Ayarlar → ERP bölməsinə yazılır.
    'SKAF_API_KEY' => '',
    // 'SKAF_APP_URL' => 'https://skaf-sex.web.app',
    // axca.az satış saytı: eyni SKAF_API_KEY ilə sifariş göndərir (skaf_api.php?a=weborder). Telegram mesajındakı ERP linki üçün ERP-nin ünvanı:
    // 'ERP_URL' => 'https://axcaerp.online',
    // Sayt sifarişləri başqa Telegram söhbətinə getsin (boşdursa TG_ADMIN_CHAT_ID):
    // 'WEB_TG_CHAT_ID' => '',
    // Fabrikin koordinatı (xəritə və məsafə üçün): Google Maps-dan sağ klik ilə götürün
    'FABRIK_LAT' => '',
    'FABRIK_LNG' => '',
];
