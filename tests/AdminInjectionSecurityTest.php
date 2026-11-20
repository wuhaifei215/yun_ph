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
        if ($name === 'post.') { return $GLOBALS['post']; }
        $key = preg_replace('/^(post|request|GET|get)\./', '', $name);
        $value = $GLOBALS['post'][$key] ?? $default;
        return $filter === 'intval' ? (int) $value : $value;
    }
    function C($name) { return 'trusted.example'; }
    function session($name) { return ['uid' => 1]; }
    function smsStatus() { return false; }
    function adminGoogleBind($uid) { return false; }
    function M(...$args) { throw new RuntimeException('Invalid input reached database'); }
    define('IS_POST', true);
    require dirname(__DIR__) . '/glht/Application/Admin/Controller/AgentController.class.php';
    require dirname(__DIR__) . '/glht/Application/Admin/Controller/UserController.class.php';
    require dirname(__DIR__) . '/glht/Application/Admin/Controller/JavaHTController.class.php';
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
    class ClientModel {
        public $conditions = [];
        public $saved;
        public $added;
        public $committed = false;
        public function where($where) { verify(is_array($where), 'Raw SQL predicate'); $this->conditions[] = $where; return $this; }
        public function getField($field) { return null; }
        public function save($data) { $this->saved = $data; return 1; }
        public function add($data) { $this->added = $data; return 1; }
        public function startTrans() {}
        public function commit() { $this->committed = true; }
        public function rollback() {}
    }
    $controller = (new ReflectionClass('Admin\\Controller\\JavaHTController'))->newInstanceWithoutConstructor();
    foreach (['user', 'merchant'] as $property) {
        $p = new ReflectionProperty($controller, $property); $p->setAccessible(true);
        $models[$property] = new ClientModel(); $p->setValue($controller, $models[$property]);
    }
    $_SERVER['HTTP_REFERER'] = 'https://trusted.example/';
    $post = ['userid' => '42', 'id' => 1, 'authtoken' => '";DROP TABLE payUser;--', 'expiredate' => '2027-01-01', 'unexpected' => ['exp', '1']];
    try { $controller->editclient(); } catch (AdminResponse $e) { verify($e->data['status'] === 1, 'Client edit failed'); }
    verify($models['user']->saved === array_intersect_key($post, array_flip(['userid', 'authtoken', 'expiredate'])), 'Client data interpolated or unexpected columns saved');
    verify($models['user']->conditions === [['id' => 1]], 'Client scope changed');
    try { $controller->addclient(); } catch (AdminResponse $e) { verify($e->data['status'] === true, 'Client add failed'); }
    verify($models['user']->committed && $models['merchant']->added['userid'] === '42', 'Client creation not committed together');
    verify($models['user']->added['authtoken'] === $post['authtoken'], 'Quoted token not treated as a value');
    echo "PASS: $cases admin money rejection cases; client edits/adds keep hostile strings as bound values\n";
}
