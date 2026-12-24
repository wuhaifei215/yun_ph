<?php
namespace YunPh\Security;

require_once __DIR__ . '/ExportTask.php';

final class ExportArchive
{
    private const PREFIXES = [1 => 'order', 2 => 'order', 3 => 'dforder', 4 => 'dforder',
        5 => 'change', 6 => 'change', 7 => 'utrOrder'];

    private $root;

    public function __construct($root = null)
    {
        $this->root = $root ?? dirname(__DIR__);
    }

    // 只使用已通过 ExportTask::validate 的任务生成文件名，路径不接收浏览器输入。
    private function name($key, $job)
    {
        return $job['uid'] . '_' . self::PREFIXES[$job['type']] . $job['time'] . '_'
            . substr(hash('sha256', $key), 0, 32);
    }

    private function directory($parts, $create = false)
    {
        $dir = $this->root;
        foreach ($parts as $part) {
            $dir .= '/' . $part;
            if (is_link($dir)) { return null; }
            if ($create && !is_dir($dir)) { @mkdir($dir, 0750); }
            if (!is_dir($dir)) { return null; }
        }
        return $dir;
    }

    public function outputBase($key, $job)
    {
        $dir = $this->directory(['private-exports', gmdate('Ymd', $job['time'])], true);
        if (!$dir) { throw new \RuntimeException('无法创建导出目录'); }
        $base = $dir . '/' . $this->name($key, $job);
        if (is_link($base . '.zip') || is_link($base . '.zip.partial')) {
            throw new \RuntimeException('导出文件路径不合法');
        }
        return $base;
    }

    private function locate($key, $job)
    {
        $name = $this->name($key, $job) . '.zip';
        if ($job['url'] === 'private') {
            $paths = [['private-exports', gmdate('Ymd', $job['time'])]];
        } else {
            // 兼容旧版签名任务。只提取八位日期，绝不请求 URL 或读取 URL 指定的路径。
            $path = parse_url($job['url'], PHP_URL_PATH);
            if (!is_string($path) || !preg_match('~/Uploads/download/([0-9]{8})/([^/]+)$~D', $path, $m)
                || $m[2] !== $name) {
                return null;
            }
            $paths = [];
            foreach (['api', 'glht', 'open'] as $site) {
                $paths[] = [$site, 'Uploads', 'download', $m[1]];
            }
        }
        foreach ($paths as $parts) {
            $dir = $this->directory($parts);
            if ($dir && !is_link($dir . '/' . $name) && is_file($dir . '/' . $name)) {
                return $dir . '/' . $name;
            }
        }
        return null;
    }

    public static function ownedKey($key, $kind, $uid)
    {
        return ExportTask::validKey($key) && strpos($key, 'download_' . $kind . '_' . ExportTask::positiveId($uid) . '_') === 0;
    }

    public function downloadPath($redis, $kind, $uid, $post)
    {
        ExportTask::checkCsrf($post['export_token'] ?? null);
        $key = $post['export_key'] ?? null;
        if (!self::ownedKey($key, $kind, $uid)) { return null; }
        $job = json_decode($redis->get($key), true);
        if (($job['version'] ?? null) !== 2 || ($job['status'] ?? null) !== 2 ||
            !is_string($job['url'] ?? null) || $job['url'] === 'noData') {
            return null;
        }
        $job = ExportTask::validate($key, $job, ExportTask::secret());
        if ($kind === 'user' && $job['scope_memberid'] !== (int)$uid) {
            $where = ['id' => $job['scope_memberid'] - 10000, 'parentid' => $uid - 10000, 'status' => 1];
            if (!M('Member')->where($where)->count()) { return null; }
        }
        return $this->locate($key, $job);
    }

    public function download($redis, $kind, $uid)
    {
        try {
            $path = $this->downloadPath($redis, $kind, $uid, $_POST);
        } catch (\InvalidArgumentException $e) {
            $path = null;
        }
        $file = $path ? @fopen($path, 'rb') : false;
        if (!$file) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            exit('下载不可用，请刷新页面或重新导出');
        }
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        while (ob_get_level() && @ob_end_clean()) {}
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . fstat($file)['size']);
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        fpassthru($file);
        fclose($file);
        exit;
    }
}
