<?php

namespace Payment\Controller;

if (PHP_SAPI !== 'cli') {
    exit;
}

// 使用真实的 ThinkPHP 分发器和模块钩子，模拟通道，避免访问数据库和上游。
class ProbeController
{
    public function __construct()
    {
        echo 'init ';
    }

    public function PaymentExec($order, $channel)
    {
        return $order['id'] . '-' . $channel['code'];
    }

    public function PaymentQuery() { return 'query'; }
    public function queryBalance() { return 'balance'; }
    public function queryBalance2() { return 'balance2'; }
    public function futureAction() { echo 'unexpected'; }
    public function notifyurl() { echo 'callback'; }
}

class CreateDFController
{
    public function payoutMXN() { echo 'mxn'; }
    public function payoutMMK() { echo 'mmk'; }
    public function payoutPHP()
    {
        echo R('Payment/Probe/PaymentExec', [['id' => 1], ['code' => 'Probe']]);
        echo R('Payment/Probe/PaymentQuery');
        echo R('Payment/Probe/queryBalance');
        echo A('Payment/Probe')->queryBalance2();
    }
}

class DfpayController
{
    public function add() { echo 'add'; }
}

class TradeController
{
    public function balancePAK() { echo 'pak'; }
    public function query() { echo 'trade'; }
}

class IndexController
{
    public function batchQuery() { echo 'batch'; }
}

class_alias(ProbeController::class, 'Pay\Controller\PkPayPakEPController');
class_alias(ProbeController::class, 'Pay\Controller\ProbeController');

$sites = ['api', 'glht', 'open', 'user'];
$cases = [
    'direct'   => ['GET', 'Probe', 'PaymentExec', '[403]'],
    'mixed'    => ['POST', 'Probe', 'pAyMeNtExEc', '[403]'],
    'alias'    => ['POST', 'Probe', 'mapped', '[403]'],
    'balance'  => ['GET', 'Probe', 'queryBalance', '[403]'],
    'balance2' => ['POST', 'Probe', 'queryBalance2', '[403]'],
    'query'    => ['POST', 'Probe', 'PaymentQuery', '[403]'],
    'other'    => ['POST', 'Probe', 'futureAction', '[403]'],
    'internal' => ['POST', 'CreateDF', 'payoutPHP', 'init 1-Probequerybalancebalance2[200]'],
    'mxn'      => ['POST', 'CreateDF', 'payoutMXN', 'mxn[200]'],
    'mmk'      => ['POST', 'CreateDF', 'payoutMMK', 'mmk[200]'],
    'pak'      => ['POST', 'Trade', 'balancePAK', 'pak[200]'],
    'dfpay'    => ['POST', 'Dfpay', 'add', 'add[200]'],
    'merchant' => ['POST', 'Trade', 'query', 'trade[200]'],
    'batch'    => ['POST', 'Index', 'batchQuery', 'batch[200]'],
    'callback' => ['POST', 'Probe', 'notifyurl', 'init callback[200]'],
    'get_cb'   => ['GET', 'Probe', 'NotifyUrl', 'init callback[200]'],
    'cli'      => ['GET', 'Probe', 'futureAction', 'init unexpected[200]'],
];
foreach (['PaymentExec', 'queryBalance', 'queryBalance2', 'PaymentQuery'] as $action) {
    $cases['ajax_' . $action] = ['POST', 'Probe', strtoupper($action), '[403]'];
}
$payCases = [
    'pay_balance' => ['POST', 'PkPayPakEP', 'queryBalance', '[403]'],
    'pay_second'  => ['POST', 'Probe', 'queryBalance2', '[403]'],
    'pay_cb'      => ['POST', 'PkPayPakEP', 'notifyurl', 'init callback[200]'],
];
// 每次分发都会定义请求常量，且拒绝请求时会 exit，故每个用例运行在独立进程中。
if ($argc === 1) {
    foreach ($sites as $site) {
        $suite = in_array($site, ['api', 'glht'], true) ? $cases + $payCases : $cases;
        foreach ($suite as $name => $case) {
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " $site $name 2>&1", $output, $status);
            if ($status !== 0 || $output !== [$case[3]]) {
                fwrite(STDERR, "$site/$name failed: " . implode("\n", $output) . PHP_EOL);
                exit(1);
            }
        }
        echo "$site OK " . count($suite) . PHP_EOL;
    }
    exit;
}

$cases += $payCases;
if ($argc !== 3 || !in_array($argv[1], $sites, true) || !isset($cases[$argv[2]])) {
    exit(1);
}
[$method, $controller, $action] = $cases[$argv[2]];
$module = isset($payCases[$argv[2]]) ? 'Pay' : 'Payment';
$root = dirname(__DIR__, 2);
$sitePath = $root . '/' . $argv[1];
define('THINK_PATH', $sitePath . '/core/');
define('APP_PATH', $sitePath . '/Application/');
define('COMMON_PATH', APP_PATH . 'Common/');
define('APP_MODE', 'common');
define('APP_DEBUG', $argv[1] !== 'open');
define('MEMORY_LIMIT_ON', false);
define('APP_STATUS', '');
define('IS_CLI', $argv[2] === 'cli');
define('TEMP_PATH', sys_get_temp_dir() . '/');
define('CACHE_PATH', TEMP_PATH);
define('LOG_PATH', TEMP_PATH);
define('CONF_EXT', '.php');
define('CONF_PARSE', '');
define('URL_COMPAT', 3);
define('URL_REWRITE', 2);
define('_PHP_FILE_', '/index.php');

require $root . '/shared/InjectionSecurity.php';
require THINK_PATH . 'Common/functions.php';
require THINK_PATH . 'Library/Think/Think.class.php';
require THINK_PATH . 'Library/Think/Hook.class.php';
require THINK_PATH . 'Library/Think/Dispatcher.class.php';
require THINK_PATH . 'Library/Think/App.class.php';
C(require THINK_PATH . 'Conf/convention.php');
C('SHOW_PAGE_TRACE', true);
C('URL_CASE_INSENSITIVE', false);
C('URL_PATHINFO_DEPR', '_');
C('URL_ACTION_MAP', ['probe' => ['mapped' => 'PaymentQuery']]);

$_SERVER['REQUEST_METHOD'] = $method;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['PATH_INFO'] = '';
$_GET = ['m' => $module, 'c' => $controller];
if (strpos($argv[2], 'ajax_') === 0) {
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    $_POST['a'] = $action;
} elseif ($argv[2] === 'mixed') {
    $_POST['a'] = $action;
} elseif (IS_CLI) {
    $_SERVER['argv'] = ['index.php', 'Payment_Probe_futureAction'];
} elseif ($argv[2] === 'direct') {
    $_GET['a'] = $action;
} else {
    $_GET = [];
    $_SERVER['PATH_INFO'] = $module . '_' . $controller . '_' . $action;
}

http_response_code(200);
register_shutdown_function(function () {
    echo '[' . http_response_code() . ']';
});
\Think\App::init();
\Think\App::exec();
