<?php
// Run: php tests/MerchantTransferSecurityTest.php glht|user
namespace Org\Net {
    class UserLogService { public static function write(...$args) {} }
}
namespace Org\Util {
    class GoogleAuthenticator { public function verifyCode(...$args) { return true; } }
}
namespace Think {
    class Log { public static function write(...$args) {} }
}
namespace User\Controller {
    class UserController {
        protected $fans;
        public function __construct() { $this->fans = $GLOBALS['fans']; }
        public function ajaxReturn($result) { throw new \Response($result); }
    }
}
namespace {
    class Response extends \Exception {
        public $result;
        public function __construct($result) { $this->result = $result; }
    }
    function check($condition, $message) {
        if (!$condition) { throw new \RuntimeException($message); }
    }
    function I($key) { return $key === 'post.' ? $GLOBALS['post'] : ($GLOBALS['post'][substr($key, 5)] ?? null); }
    function session($key) { return $GLOBALS['sessionId']; }
    function C($key) { return $key === 'TMPL_VAR_IDENTIFY' ? 'array' : ''; }
    function R(...$args) { return null; } // Never send real notifications from tests.
    function check_auth_error(...$args) { return ['status' => 1]; }
    function clear_auth_error(...$args) {}
    function log_auth_error(...$args) {}
    function M($name = '') { return new Model(); }
    function moneychangeadd($row) {
        $GLOBALS['ledger'][] = $row;
        return $GLOBALS['fault'] === 'ledger' ? false : 1;
    }
    class Model {
        private $where = [];
        private $locked = false;
        public function where($where) { $this->where = $where; return $this; }
        public function field($fields) { return $this; }
        public function lock($lock) { $this->locked = true; return $this; }
        public function find() {
            foreach ($GLOBALS['accounts'] as $id => $row) {
                $match = true;
                foreach ($this->where as $k => $v) { if ($row[$k] != $v) { $match = false; } }
                if ($match) {
                    if ($this->locked) { $GLOBALS['lockIds'][] = $id; }
                    return $row + ['uid' => $id];
                }
            }
            return null;
        }
        public function save($data) {
            check(is_string($data['balance_php']), 'Balance must be scalar, never SQL exp');
            check(preg_match('/\A[0-9]+\.[0-9]{4}\z/', $data['balance_php']), 'Balance must retain decimal precision');
            if ($GLOBALS['fault'] === 'exception') { throw new \RuntimeException('simulated write failure'); }
            $GLOBALS['accounts'][$this->where['id']]['balance_php'] = $data['balance_php'];
            return 1;
        }
        public function startTrans() {
            $GLOBALS['starts']++;
            $GLOBALS['snapshot'] = $GLOBALS['accounts'];
        }
        public function commit() { $GLOBALS['commits']++; }
        public function rollback() {
            $GLOBALS['accounts'] = $GLOBALS['snapshot'];
            $GLOBALS['ledger'] = [];
        }
    }
    define('IS_POST', true);
    $root = $argv[1] ?? 'glht';
    check(in_array($root, ['glht', 'user'], true), 'Unknown app');
    require dirname(__DIR__) . '/' . $root . '/Application/User/Controller/AccountController.class.php';
    $cases = [
        ['0.0001', '', true], ['10.1234', '', true], ['100', '', true],
        ['0;INSERT INTO pay_member VALUES(1)', '', false],
        [['exp', '1'], '', false], ['-1', '', false], ['0', '', false],
        ['1e2', '', false], ['1.00001', '', false], ['100000000000', '', false],
        ["1\n", '', false], [null, '', false],
        ['100.0001', '', false], ['1', 'ledger', false], ['1', 'exception', false],
        ['1', 'overflow', false], ['1', 'same', false], ['1', 'outside-parent', false],
    ];
    $total = 0;
    foreach (['b2Btransfer', 'b2Btransfer2'] as $action) {
        foreach ($cases as [$amount, $fault, $success]) {
            if ($fault === 'outside-parent' && $action === 'b2Btransfer') { continue; }
            $common = ['google_secret_key' => 'test', 'google_auth' => 1, 'telegram_id' => '', 'parentid' => 9];
            $accounts = [
                2 => ['id' => 2, 'username' => 'sender', 'balance_php' => '100.0000'] + $common,
                1 => ['id' => 1, 'username' => 'recipient', 'balance_php' => $fault === 'overflow' ? '99999999999.9999' : '0.0000'] + $common,
            ];
            if ($fault === 'outside-parent') { $accounts[1]['parentid'] = 99; }
            $before = $accounts;
            $sessionId = $action === 'b2Btransfer' ? 2 : 9;
            $fans = ['groupid' => $action === 'b2Btransfer' ? 4 : 5, 'username' => 'sender'] + $common;
            $post = ['money' => $amount, 'fromUsername' => 'sender', 'toUsername' => $fault === 'same' ? 'sender' : 'recipient', 'google_code' => '123456', 'google_code2' => '123456'];
            $ledger = []; $lockIds = []; $starts = 0; $commits = 0;
            try { (new \User\Controller\AccountController())->$action(); throw new \RuntimeException('No response'); }
            catch (Response $r) { check((bool) $r->result['status'] === $success, "$root $action unexpected response for $fault " . json_encode($amount)); }
            if ($success) {
                check($commits === 1 && count($ledger) === 2, 'Both balances and ledgers must commit');
                check($lockIds === [1, 2], 'Accounts must be locked in ID order');
                check($accounts[2]['balance_php'] === bcsub('100.0000', $amount, 4), 'Incorrect debit');
                check($accounts[1]['balance_php'] === bcadd('0', $amount, 4), 'Incorrect credit');
                check($ledger[0]['gmoney'] === $accounts[2]['balance_php'] && $ledger[1]['gmoney'] === $accounts[1]['balance_php'], 'Ledger balances differ');
            } else {
                check($accounts === $before && !$ledger && !$commits, 'Rejected/failed transfer changed funds');
                if (!in_array($fault, ['ledger', 'exception', 'overflow'], true) && $amount !== '100.0001') { check($starts === 0, 'Invalid input started a transaction'); }
            }
            $total++;
        }
    }
    echo "PASS $root: $total transfer security cases\n";
    // Compile the actual template expressions with ThinkPHP, then render hostile names.
    require dirname(__DIR__) . '/' . $root . '/core/Library/Think/Template.class.php';
    $template = (new \ReflectionClass('Think\\Template'))->newInstanceWithoutConstructor();
    $source = file_get_contents(dirname(__DIR__) . '/glht/Application/Admin/View/User/index.html');
    function getParentName($id) { return '<svg/onload=alert(1)>'; }
    foreach (["<svg/onload=alert(1)>", "\"'><img src=x onerror=alert(1)>", "');alert(1);//"] as $payload) {
        $vo = ['username' => $payload, 'agency' => $payload, 'parentid' => 1];
        foreach (["vo.username", "vo.agency", "vo['parentid']|getParentName=###"] as $field) {
            $expression = $field . "|htmlspecialchars=###,ENT_QUOTES,'UTF-8'";
            check(strpos($source, '<{$' . $expression . '}>') !== false, 'Missing escaped template field');
            ob_start();
            eval('?>' . $template->parseVar($expression));
            $html = ob_get_clean();
            check(strpos($html, '<') === false && strpos($html, '"') === false && strpos($html, "'") === false, 'Rendered name contains executable markup/quotes');
        }
    }
    foreach (explode("\n", $source) as $line) {
        check(!(strpos($line, 'onclick=') !== false && strpos($line, 'vo.username') !== false), 'Username interpolated into inline JavaScript');
    }
    echo "PASS $root: 9 compiled template XSS cases\n";
}
