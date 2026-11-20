<?php
namespace Org\Net {
    class UserLogService { public static function HTwrite(...$args) {} }
}
namespace Admin\Controller {
    class BaseController {
        public function __construct() {}
        public function assign(...$args) {}
        public function ajaxReturn($data) { throw new \AdminResponse($data); }
    }
}
namespace {
    require dirname(__DIR__) . '/shared/InjectionSecurity.php';
    class AdminResponse extends Exception {
        public $data;
        public function __construct($data) { $this->data = $data; }
    }
    function verify($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
    function I($name, $default = null, $filter = null) {
        $key = preg_replace('/^(post|request|GET|get)\./', '', $name);
        $value = $GLOBALS['post'][$key] ?? $default;
        return $filter === 'intval' ? (int) $value : $value;
    }
    function session($name) { return ['uid' => 1]; }
    function smsStatus() { return false; }
    function adminGoogleBind($uid) { return false; }
    function M(...$args) { throw new RuntimeException('Invalid input reached database'); }
    define('IS_POST', true);
    require dirname(__DIR__) . '/glht/Application/Admin/Controller/AgentController.class.php';
    require dirname(__DIR__) . '/glht/Application/Admin/Controller/UserController.class.php';
    $cases = 0;
    foreach ([['AgentController', 'incrMoney'], ['AgentController', 'frozenMoney'], ['UserController', 'incrMoney'], ['UserController', 'frozenMoney']] as [$class, $method]) {
        $class = 'Admin\\Controller\\' . $class;
        $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        foreach (['0;INSERT INTO pay_member VALUES(1)', '-1', '1e3', ['exp', '1'], '0', '1.00001'] as $amount) {
            $post = ['bgmoney' => $amount, 'uid' => 1];
            try { $controller->$method(); throw new RuntimeException('No error response'); }
            catch (AdminResponse $e) { verify($e->data['status'] === 0, 'Invalid admin amount accepted'); }
            $cases++;
        }
    }
    echo "PASS: $cases admin money rejection cases\n";
}
