<?php
// Run for each app. Test the actual helper and actual ThinkPHP template compiler.
$app = $argv[1] ?? 'glht';
if (!in_array($app, ['glht', 'user', 'api', 'open'], true)) { exit(2); }
function M($name) { return new ParentMemberModel(); }
function U($route, $params) { return '/sysadmin_User_index.html?' . http_build_query($params) . '&page=1'; }
function C($key) { return $key === 'TMPL_VAR_IDENTIFY' ? 'array' : ''; }
class ParentMemberModel {
    public function where($where) { return $this; }
    public function field($fields) { return $this; }
    public function find() { return ['id' => 259, 'groupid' => 5, 'username' => $GLOBALS['parentName']]; }
}
require dirname(__DIR__) . '/' . $app . '/Application/Common/Common/function.php';
require dirname(__DIR__) . '/' . $app . '/core/Library/Think/Template.class.php';
$template = (new ReflectionClass('Think\\Template'))->newInstanceWithoutConstructor();
$source = file_get_contents(dirname(__DIR__) . '/glht/Application/Admin/View/User/index.html');
$expression = "vo['parentid']|getParentName=###";
if (strpos($source, '<{$' . $expression . '}>') === false) { throw new RuntimeException('Parent link is escaped as text'); }
foreach (['xingxing', '<svg/onload=alert(1)>', "\"'><img src=x onerror=alert(1)>"] as $parentName) {
    $vo = ['parentid' => 259];
    ob_start(); eval('?>' . $template->parseVar($expression)); $html = ob_get_clean();
    $doc = new DOMDocument(); @$doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>');
    $links = $doc->getElementsByTagName('a');
    if ($links->length !== 1 || $links->item(0)->textContent !== $parentName) { throw new RuntimeException('Parent link/name not rendered correctly'); }
    if ($doc->getElementsByTagName('svg')->length || $doc->getElementsByTagName('img')->length) { throw new RuntimeException('Parent name executed markup'); }
    $query = parse_url($links->item(0)->getAttribute('href'), PHP_URL_QUERY); parse_str($query, $params);
    if ($params['username'] !== $parentName) { throw new RuntimeException('Link target changed'); }
    if (getParentName(259, 1) !== $parentName) { throw new RuntimeException('Plain export name changed'); }
}
echo "PASS $app: parent links render normally and malicious names remain text\n";
