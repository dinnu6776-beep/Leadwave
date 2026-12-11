<?php
// Copy this file to config.php and fill in the values. Never commit config.php.
return [
    'app_name'      => 'LeadWave',
    'base_url'      => 'https://app.leadwave.in',     // no trailing slash
    'timezone'      => 'Asia/Kolkata',

    // MySQL (Hostinger: Websites > Databases > Management)
    'db_host'       => 'localhost',
    'db_name'       => 'u000000000_leadwave',
    'db_user'       => 'u000000000_leadwave',
    'db_pass'       => 'CHANGE_ME',

    // 64 hex chars. Generate once: php -r "echo bin2hex(random_bytes(32));"
    // Encrypts stored WhatsApp access tokens. Do not change after clients connect.
    'app_key'       => 'CHANGE_ME_64_HEX_CHARS',

    // Meta app (developers.facebook.com > LeadWave > App settings > Basic)
    'meta_app_id'     => '4117195161919234',
    'meta_app_secret' => 'CHANGE_ME',                 // used to verify webhook signatures
    'graph_version'   => 'v25.0',

    // Any random string; paste the same value in Meta > WhatsApp > Configuration > Verify token
    'webhook_verify_token' => 'CHANGE_ME_RANDOM',

    // Embedded Signup (fill after Tech Provider App Review; leave '' to hide the button)
    'embedded_signup_config_id' => '',
];
