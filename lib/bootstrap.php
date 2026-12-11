<?php
declare(strict_types=1);

if (!defined('LW_ROOT')) define('LW_ROOT', dirname(__DIR__));

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/Graph.php';
require_once __DIR__ . '/plans.php';
require_once __DIR__ . '/Phase2.php';
require_once __DIR__ . '/Queue.php';
require_once __DIR__ . '/Segments.php';
require_once __DIR__ . '/Commerce.php';
require_once __DIR__ . '/WorkflowEngine.php';
require_once __DIR__ . '/AutomationEngine.php';
require_once __DIR__ . '/Outcomes.php';

$cfgFile = LW_ROOT . '/config.php';
if (!is_file($cfgFile)) {
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'setup.php') {
        header('Location: setup.php');
        exit;
    }
    $GLOBALS['LW_CONFIG'] = null;
} else {
    $GLOBALS['LW_CONFIG'] = require $cfgFile;
}
date_default_timezone_set((string)cfg('timezone', 'Asia/Kolkata'));

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_name('lwsess');
    session_start();
}
