<?php
// Run with php -n tests/order_storage_architecture_guard_test.php.

error_reporting(E_ALL);
set_error_handler(function ($level, $message) {
    throw new RuntimeException($message);
});

$workspace = realpath(__DIR__ . '/..');
$baselines = array(
    'glht/Application' => array('factories' => 405, 'routing' => 212, 'ranges' => 32),
    'api/Application' => array('factories' => 285, 'routing' => 278, 'ranges' => 21),
    'open/Application' => array('factories' => 68, 'routing' => 68, 'ranges' => 12),
    'user/Application' => array('factories' => 106, 'routing' => 69, 'ranges' => 27),
);
$patterns = array(
    'factories' => '/\b[DM]\(\s*[\'\"](?:Order|Wttklist)[\'\"]\s*\)/i',
    'routing' => '/(?:getRealTableName|getTables)\s*\(/i',
    'ranges' => '/getOrderByDateRange\s*\(/i',
);

function architecturePhpFiles($directory)
{
    $files = array();
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $files[] = $file->getPathname();
        }
    }
    return $files;
}

function architectureCheck($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$summary = array();
foreach ($baselines as $relativeRoot => $limits) {
    $files = architecturePhpFiles($workspace . '/' . $relativeRoot);
    $actual = array_fill_keys(array_keys($patterns), 0);
    foreach ($files as $file) {
        $source = file_get_contents($file);
        foreach ($patterns as $name => $pattern) {
            $actual[$name] += preg_match_all($pattern, $source, $matches);
        }
    }
    foreach ($limits as $name => $limit) {
        architectureCheck(
            $actual[$name] <= $limit,
            $relativeRoot . ' increased direct order storage ' . $name
                . ' from baseline ' . $limit . ' to ' . $actual[$name]
        );
    }
    $summary[] = $relativeRoot . ': ' . json_encode($actual);
}

$packageRoot = $workspace . '/packages/order-storage';
foreach (architecturePhpFiles($packageRoot) as $file) {
    $source = file_get_contents($file);
    architectureCheck(!preg_match('/pay_(?:order|wttklist)\d{4}/i', $source),
        'Shared package contains a physical daily table literal: ' . $file);
    architectureCheck(!preg_match('/\bUNION\s+ALL\b/i', $source),
        'Shared package contains hand-written UNION ALL: ' . $file);
    if (preg_match('/(?:getRealTableName|getTables)\s*\(/', $source)) {
        architectureCheck(strpos(basename($file), 'LegacyDaily') === 0,
            'Physical routing escaped a LegacyDaily repository: ' . $file);
    }
}

echo "order storage architecture guard passed\n" . implode("\n", $summary) . "\n";
