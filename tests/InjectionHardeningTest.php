<?php
// No database/network access. Run once for each app: php tests/InjectionHardeningTest.php glht
$app = $argv[1] ?? 'glht';
if (!in_array($app, ['glht', 'user', 'api', 'open'], true)) { exit(2); }
$root = dirname(__DIR__);
require $root . '/' . $app . '/core/Common/functions.php';
require $root . '/' . $app . '/core/Library/Think/Db/Driver.class.php';
require $root . '/' . $app . '/core/Library/Think/Template.class.php';
require $root . '/' . $app . '/core/Library/Think/Dispatcher.class.php';
use YunPh\Security\InjectionSecurity;
function verify($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
class SecurityTestDriver extends \Think\Db\Driver {
    public function optionsFor($config) { return $this->connectionOptions($config); }
}
$driver = new SecurityTestDriver(['params' => [
    PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
    PDO::MYSQL_ATTR_LOCAL_INFILE => true,
    PDO::ATTR_EMULATE_PREPARES => true,
]]);
foreach ([['type' => 'mysql'], ['dsn' => 'mysql:host=localhost']] as $config) {
    $options = $driver->optionsFor($config);
    foreach ([PDO::MYSQL_ATTR_MULTI_STATEMENTS, PDO::MYSQL_ATTR_LOCAL_INFILE, PDO::ATTR_EMULATE_PREPARES] as $key) {
        verify($options[$key] === false, 'Unsafe MySQL option can be overridden');
    }
}
C('DEFAULT_FILTER', '');
C('DEFAULT_MODULE', 'Home');
C('DEFAULT_CONTROLLER', 'Index');
C('DEFAULT_ACTION', 'index');
$routeCases = 0;
foreach (['getModule', 'getController', 'getAction'] as $methodName) {
    $method = new ReflectionMethod('Think\\Dispatcher', $methodName);
    $method->setAccessible(true);
    foreach (['../Application/Common', '..\\Common', 'php://input', '<svg/onload=alert(1)>', ['Home'], "Home\0"] as $route) {
        $_GET = ['route' => $route]; $_POST = [];
        $blocked = false;
        try { $method->invoke(null, 'route', false); } catch (InvalidArgumentException $e) { $blocked = true; }
        verify($blocked, 'Invalid route accepted by ' . $methodName);
        $routeCases++;
    }
    $_GET = ['route' => 'Index']; $_POST = [];
    verify(is_string($method->invoke(null, 'route', false)), 'Valid route rejected');
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$bad = [
    ['exp', '1 OR 1=1'], [' EXP ', '1'], ['bind', 'p'],
    ['_string' => '1 OR 1=1'], ['x' => ['_query' => 'a=1']],
    ['nested' => ['_complex' => ['id' => 1]]], ['_logic' => 'OR'],
];
$inputCases = 0;
foreach ($bad as $value) {
    $_POST = $_GET = $_REQUEST = ['input' => $value];
    foreach (['post.input', 'post.', 'get.input', 'request.input', 'input'] as $name) {
        $blocked = false;
        try { I($name, null, false); } catch (InvalidArgumentException $e) { $blocked = true; }
        verify($blocked, 'Request SQL operator accepted: ' . $name);
        $inputCases++;
    }
}
InjectionSecurity::assertRequestShape(['name' => 'exp']); // Scalar keywords are ordinary text.
$_POST = ['input' => ['id' => ['1', '2'], 'u' => ['username' => "O'Reilly"], 'name' => 'sample']];
verify(I('post.input', null, false) === $_POST['input'], 'Ordinary nested form changed');
foreach (['0.0001', '123.4567', '99999999999.9999'] as $amount) {
    verify(InjectionSecurity::positiveAmount($amount) === $amount, 'Valid amount changed');
}
foreach (['0', '-1', '1e3', '1.00001', '100000000000', "1\n", '0;SELECT 1', ['exp', '1'], null] as $amount) {
    $blocked = false;
    try { InjectionSecurity::positiveAmount($amount); } catch (InvalidArgumentException $e) { $blocked = true; }
    verify($blocked, 'Invalid money accepted');
}
$template = (new ReflectionClass('Think\\Template'))->newInstanceWithoutConstructor();
$payloads = [
    '<svg/onload=alert(1)>', "\"'><img src=x onerror=alert(1)>",
    "');globalThis.injected=true;//", '</script><script>alert(1)</script>',
    "\\\"\n\r&\u{2028}\u{2029}", '普通商户 O\'Reilly',
];
$templateCases = 0;
foreach ($payloads as $value) {
    verify(strpos(security_json(['name' => $value]), '<') === false, 'Inline JSON closes script element');
    foreach (["htmlspecialchars=###,ENT_QUOTES,'UTF-8'", 'security_js_string', 'security_js_html'] as $filter) {
        $compiled = $template->parseVarFunction('$value', [$filter]);
        $rendered = eval('return ' . $compiled . ';');
        if ($filter === 'security_js_string' || $filter === 'security_js_html') {
            verify(strpbrk($rendered, "<>\"'\n\r") === false, 'JS/attribute context escaped');
            $decoded = json_decode('"' . $rendered . '"', true);
            verify(json_last_error() === JSON_ERROR_NONE, 'Malformed JS string escape');
            if ($filter === 'security_js_string') { verify($decoded === $value, 'JS value changed'); }
            else { verify(htmlspecialchars_decode($decoded, ENT_QUOTES) === $value, 'Nested HTML value changed'); }
        } else {
            verify(strpbrk($rendered, "<>\"'") === false, 'HTML context escaped');
        }
        $templateCases++;
    }
    // Verify the second HTML parsing step used by dynamic bank lists/modal titles.
    $html = json_decode('"' . security_js_html($value) . '"', true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<html><body><div id="test">' . $html . '</div></body></html>');
    foreach (['svg', 'script', 'img'] as $tag) { verify($dom->getElementsByTagName($tag)->length === 0, 'Executable nested HTML element'); }
}
foreach (['javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', '//evil.example/x', "https://safe.example/\nfoo"] as $url) {
    verify(security_html_url($url) === '', 'Unsafe URL accepted');
}
foreach (['/Uploads/a.png', 'Uploads/a.png', 'https://safe.example/a.png?x=1&y=2'] as $url) {
    verify(htmlspecialchars_decode(security_html_url($url), ENT_QUOTES) === $url, 'Safe URL rejected');
}
echo "PASS $app: MySQL safeguards, $inputCases malicious input cases, $routeCases route cases, money validation, $templateCases encoding cases\n";
