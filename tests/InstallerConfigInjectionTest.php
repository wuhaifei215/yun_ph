<?php
// Generated PHP configuration must preserve hostile passwords as data.
$dir = sys_get_temp_dir() . '/yunph-config-test-' . bin2hex(random_bytes(8)) . '/';
mkdir($dir, 0700);
define('CONF_PATH', $dir);
define('MODULE_PATH', dirname(__DIR__) . '/glht/Application/Install/');
require MODULE_PATH . 'Common/function.php';
ob_start();
ob_start(); // Installer output flushes one buffer.
try {
    $password = "');\$GLOBALS['config_executed']=true;//\\\n\"";
    $config = ['DB_TYPE' => 'mysql', 'DB_HOST' => 'localhost', 'DB_NAME' => 'yunphp',
        'DB_USER' => 'user', 'DB_PWD' => $password, 'DB_PREFIX' => 'pay_'];
    write_config($config);
    $loaded = include $dir . 'db.php';
    if ($loaded['DB_PWD'] !== $password || isset($GLOBALS['config_executed'])) {
        throw new RuntimeException('Configuration PHP injection');
    }
} finally {
    while (ob_get_level()) { ob_end_clean(); }
    if (is_file($dir . 'db.php')) { unlink($dir . 'db.php'); }
    rmdir($dir);
}
echo "PASS: Installer preserves quotes, backslashes and PHP syntax as password data\n";
