<?php
namespace Think {
    if (PHP_SAPI !== 'cli') { exit; }
    class Controller {}
}

namespace {
    use YunPh\Security\ExportArchive;
    use YunPh\Security\ExportTask;

    require dirname(__DIR__, 2) . '/api/Application/Cli/Controller/ExportController.class.php';

    function C($key) { return $key === 'EXPORT_TASK_SECRET' ? str_repeat('t', 32) : null; }
    function session($key) { return $key === 'export_csrf_token' ? str_repeat('c', 64) : null; }
    function M($model) {
        return new class {
            public function where($scope) { $this->scope = $scope; return $this; }
            public function count() {
                return $GLOBALS['allowed'] && $this->scope === ['id' => 2, 'parentid' => 1, 'status' => 1] ? 1 : 0;
            }
            private $scope;
        };
    }
    class ArchiveWorker extends \Cli\Controller\ExportController {
        public function __construct() {}
        public function pack($name, $csv) { return $this->packExport($name, [$csv]); }
    }
    function checkArchive($condition, $case) {
        if (!$condition) { throw new RuntimeException($case); }
        $GLOBALS['checks']++;
    }

    $checks = 0;
    $root = sys_get_temp_dir() . '/yunph-' . bin2hex(random_bytes(12));
    if (!mkdir($root, 0700)) { throw new RuntimeException('temp'); }
    $archive = new ExportArchive($root);
    $worker = new ArchiveWorker();
    $redis = new class {
        public $data = [];
        public function get($key) { return isset($this->data[$key]) ? json_encode($this->data[$key]) : false; }
    };
    $day = gmdate('Ymd');
    $csv = $root . '/fixture.csv';
    $paths = [];
    try {
        foreach ([1 => 'order', 2 => 'order', 3 => 'dforder', 4 => 'dforder', 5 => 'change', 6 => 'change', 7 => 'utrOrder'] as $t => $prefix) {
            $kind = $t % 2 ? 'admin' : 'user';
            $id = $t % 2 ? 1 : 10001;
            $filters = ['createtime' => '2026-12-01|2026-12-02', 'memberid' => $t === 6 ? '10002' : '10001'];
            [$key, $job] = ExportTask::create($kind, $id, $t, $filters, ExportTask::secret());
            $post = ['export_key' => $key, 'export_token' => session('export_csrf_token')];
            $job['status'] = 2;
            $job['url'] = 'private';
            $redis->data[$key] = $job;
            $read = function () use ($archive, $redis, $kind, $id, $post) {
                return $archive->downloadPath($redis, $kind, $id, $post);
            };
            $allowed = true;
            checkArchive($read() === null, 'missing');
            $base = $archive->outputBase($key, $job);
            $name = $id . '_' . $prefix . $job['time'] . '_' . substr(hash('sha256', $key), 0, 32) . '.zip';
            $day = gmdate('Ymd', $job['time']);
            checkArchive($base . '.zip' === "$root/private-exports/$day/$name", 'filename');
            file_put_contents($csv, "id,value\n1,fixture\n");
            $paths[] = $path = $worker->pack($base, $csv);
            $zip = new ZipArchive();
            checkArchive($read() === $path && $zip->open($path) === true && $zip->getFromIndex(0) === "id,value\n1,fixture\n", 'archive');
            $zip->close();
            checkArchive(!$archive->downloadPath($redis, $kind, $id + 1, $post), 'wrong owner');
            checkArchive(!$archive->downloadPath($redis, $kind === 'admin' ? 'user' : 'admin', $id, $post), 'wrong role');
            if ($t === 6) {
                $allowed = false;
                checkArchive(!$read(), 'removed child');
                $allowed = true;
            }
            foreach (['status' => 1, 'version' => 1, 'url' => 'noData', 'signature' => 'invalid', 'time' => time() - ExportTask::TTL - 1] as $field => $value) {
                $redis->data[$key] = [$field => $value] + $job;
                try { $result = $read(); } catch (InvalidArgumentException $e) { $result = null; }
                checkArchive(!$result, $field);
            }
            $redis->data[$key] = $job;
            try {
                $archive->downloadPath($redis, $kind, $id, ['export_token' => 'wrong'] + $post);
                throw new RuntimeException('csrf');
            } catch (InvalidArgumentException $e) { $checks++; }
            $dir = "$root/api/Uploads/download/$day";
            if (!is_dir($dir)) { mkdir($dir, 0700, true); }
            $paths[] = $legacy = "$dir/$name";
            copy($path, $legacy);
            $redis->data[$key]['url'] = "https://example.invalid/./Uploads/download/$day/$name";
            checkArchive($read() === $legacy, 'signed legacy archive');
            $redis->data[$key]['url'] = "https://example.invalid/./Uploads/download/$day/other.zip";
            checkArchive(!$read(), 'wrong file');
        }
    } finally {
        foreach (array_merge($paths, [$csv]) as $file) {
            if (is_file($file)) { unlink($file); }
        }
        foreach (["/api/Uploads/download/$day", '/api/Uploads/download', '/api/Uploads', '/api', "/private-exports/$day", '/private-exports', ''] as $part) {
            if (is_dir($root . $part)) { rmdir($root . $part); }
        }
    }
    echo "Export archive OK $checks\n";
}
