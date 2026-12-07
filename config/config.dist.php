<?php
/**
 * Moodle Migrate - application configuration.
 *
 * Copy this file to config.php and adjust the values.  config.php is ignored
 * by version control and blocked from web access by .htaccess.
 */

return [
    // Human readable application title.
    'app_name' => 'Moodle Migrate',

    // Absolute path to the SQLite database file. Keep it inside data/.
    'db_path' => __DIR__ . '/../data/app.sqlite',

    // 32 random bytes, base64 encoded. Used to encrypt stored secrets.
    // Generate with: php -r 'echo base64_encode(random_bytes(32));'
    'app_secret' => 'CHANGE_ME_WITH_A_BASE64_SECRET',

    // Built-in administrator account. The password can be changed from the
    // Settings screen after the first login.
    'admin_user' => 'admin',
    'admin_password_hash' => '$2y$12$FTcIU.Qbs058FOd1PGBpoOtfEqOrqtsS2tt6elpPb/pBJr4poKXuu',

    // Directory used for temporary .mbz transfers and logs.
    'data_dir' => __DIR__ . '/../data',

    // Browser session lifetime in seconds.
    'session_lifetime' => 8 * 60 * 60,

    // Default timezone for displayed dates.
    'timezone' => 'UTC',
];
