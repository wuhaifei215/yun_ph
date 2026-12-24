<?php

namespace Admin\Controller;

if (PHP_SAPI !== 'cli') {
    exit;
}

// 模拟已通过 BaseController 权限检查的后台请求，不访问数据库或上游。
class BaseController
{
    public function __construct() {}
    public function assign($name, $value) {}
    protected function ajaxReturn($data) { return $data['status']; }
}

function C($key) { return []; }
function session($key, $value = null)
{
    static $values = [];
    if ($value !== null) {
        $values[$key] = $value;
    }
    return $values[$key] ?? null;
}

class ModelStub
{
    public function select() { return []; }
    public function where($where) { $this->id = $where['id']; return $this; }
    public function getField($name) { return $this->id === 7 ? 'Probe' : null; }
    private $id;
}

function M($name) { return new ModelStub(); }
function D($name) { return new ModelStub(); }
function A($name)
{
    if ($name !== 'Payment/Probe') {
        throw new \RuntimeException('通道必须来自数据库');
    }
    return new class {
        public function queryBalance() { $GLOBALS['calls']++; }
    };
}

define('IS_POST', true);
define('IS_AJAX', true);
require dirname(__DIR__, 2) . '/glht/Application/Admin/Controller/PayForAnotherController.class.php';
$admin = new PayForAnotherController();
$token = session('payout_balance_token');
if (!is_string($token) || strlen($token) !== 64) {
    exit(1);
}
$calls = 0;
foreach ([
    [7, null, 403, 0],
    [7, 'invalid', 403, 0],
    [[7], $token, 200, 0],
    [99, $token, 200, 0],
    ['7', $token, 200, 1],
] as [$id, $submitted, $status, $expected]) {
    http_response_code(200);
    $_POST = ['balance_query' => 1, 'id' => $id, 'balance_token' => $submitted, 'code' => 'Ignored'];
    $admin->index();
    if (http_response_code() !== $status || $calls !== $expected) {
        throw new \RuntimeException('后台余额查询校验失败');
    }
}
echo "Admin balance OK 5\n";
