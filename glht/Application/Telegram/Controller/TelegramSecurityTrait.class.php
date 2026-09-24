<?php
namespace Telegram\Controller;

// 每个站点独立部署，需同步此文件和对应控制器。
trait TelegramSecurityTrait
{
    protected $webhookSecret = '';

    private function initializeTelegramSecurity($controller)
    {
        // R() 内部调用保留调用方模块；外部 Telegram 路由只开放认证入口。
        if (PHP_SAPI !== 'cli' && (!defined('MODULE_NAME')
                || strcasecmp(MODULE_NAME, 'Telegram') === 0)) {
            if (!defined('ACTION_NAME') || !in_array(strtolower(ACTION_NAME), ['receive', 'qunfa'], true)) {
                http_response_code(403);
                exit('Forbidden');
            }
        }
        $file = dirname(__DIR__, 3) . '/.env';
        $env = is_file($file) ? @parse_ini_file($file, false, INI_SCANNER_RAW) : [];
        if (!is_array($env)) {
            throw new \RuntimeException('无法读取 Telegram 配置');
        }
        $name = substr(strrchr($controller, '\\'), 1, -10);
        // 旧版及测试机器人必须显式配置，不能误用主机器人的 Token。
        $prefix = $name === 'ApiNew' ? 'TELEGRAM_' : 'TELEGRAM_' . strtoupper($name) . '_';
        $read = function ($key) use ($env) {
            $value = getenv($key);
            return trim((string) ($value !== false ? $value : ($env[$key] ?? '')));
        };
        $this->token = $read($prefix . 'TOKEN');
        $this->webhookSecret = $read($prefix . 'WEBHOOK_SECRET');
        if ($this->token === '') {
            if (PHP_SAPI !== 'cli') {
                http_response_code(503);
                exit('Telegram configuration unavailable');
            }
            throw new \RuntimeException('缺少 ' . $prefix . 'TOKEN 配置');
        }
    }

    private function requireTelegramCli()
    {
        if (PHP_SAPI !== 'cli') {
            http_response_code(403);
            exit('Forbidden');
        }
    }

    private function requireWebhookSecret()
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{32,256}\z/', $this->webhookSecret)) {
            if (PHP_SAPI !== 'cli') {
                http_response_code(503);
                exit('Telegram configuration unavailable');
            }
            throw new \RuntimeException('WEBHOOK_SECRET 必须为 32 至 256 位字母、数字、下划线或连字符');
        }
    }

    private function internalBroadcastSecret()
    {
        $this->requireWebhookSecret();
        return hash_hmac('sha256', 'telegram-internal-broadcast-v1:' . $this->code, $this->webhookSecret);
    }

    private function requireInternalBroadcast()
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $this->requireAuthenticatedPost('HTTP_X_TELEGRAM_INTERNAL_SECRET', $this->internalBroadcastSecret());
        $_REQUEST = $_POST;
    }

    private function requireAuthenticatedPost($header, $secret)
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
            exit;
        }
        $provided = $_SERVER[$header] ?? '';
        if (!is_string($provided) || !hash_equals($secret, $provided)) {
            http_response_code(403);
            exit('Forbidden');
        }
    }

    public function setWebhook()
    {
        $this->requireTelegramCli();
        $this->requireWebhookSecret();
        $this->telegramManagementRequest('setWebhook', [
            'url' => $this->callback,
            'secret_token' => $this->webhookSecret,
            'allowed_updates' => json_encode(array('message', 'edited_message', 'channel_post', 'edited_channel_post', 'callback_query'))
        ]);
        echo "域名绑定成功！\n";
    }

    public function deleteWebhook()
    {
        $this->requireTelegramCli();
        $this->telegramManagementRequest('deleteWebhook', []);
        echo "删除回调成功！\n";
    }

    public function getWebhookInfo()
    {
        $this->requireTelegramCli();
        $info = $this->telegramManagementRequest('getWebhookInfo', []);
        $safe = array_intersect_key((array) $info, array_flip([
            'pending_update_count', 'last_error_date', 'max_connections', 'allowed_updates',
        ]));
        $safe['matches_expected_url'] = ($info['url'] ?? '') === $this->callback;
        $safe['url'] = preg_replace('/[?#].*$/', '', $info['url'] ?? '');
        $safe['url'] = str_replace([$this->token, $this->webhookSecret], '[REDACTED]', $safe['url']);
        echo json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    private function telegramManagementRequest($method, $data)
    {
        $result = json_decode($this->curlPost('https://api.telegram.org/bot' . $this->token . '/' . $method, $data), true);
        if (!is_array($result) || empty($result['ok'])) {
            throw new \RuntimeException('Telegram 管理请求失败，请检查配置及网络');
        }
        return $result['result'];
    }

    public function receive()
    {
        $this->requireWebhookSecret();
        $this->requireAuthenticatedPost('HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN', $this->webhookSecret);
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input) || !isset($input['update_id']) || !is_int($input['update_id'])) {
            http_response_code(400);
            exit;
        }
        if (isset($input['message']) || isset($input['callback_query'])) {
            $this->to_do($input);
        }
        http_response_code(200);
        echo 'OK';
    }

    protected function curlPost($url, $data)
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 299,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $result = curl_exec($ch);
        if (curl_errno($ch)) {
            // 错误文本可能包含请求 URL（含 Token），仅记录错误码。
            log_place_order($this->code . '_curlPostError', 'curlcode', curl_errno($ch));
        }
        curl_close($ch);
        return $result;
    }
}
