<?php

namespace YunPh\Security;

final class PaymentDispatchGuardBehavior
{
    // 非通道入口单独列出。新增代付通道默认只能通过 HTTP 接收 notifyurl。
    private const BUSINESS_ACTIONS = [
        'createdf' => ['index', 'payoutbrl', 'payoutpak', 'payoutphp', 'payoutvn', 'payoutmxn', 'payoutmmk', 'payoutind', 'payoutbd'],
        'trade'    => ['query', 'balance', 'balancemxn', 'balancepak', 'balanceind', 'balancevn', 'balancebd', 'voucher'],
        'dfpay'    => ['add', 'query', 'balance'],
        'index'    => ['index', 'batchquery', 'voucher'],
        'repost'   => ['posturl'],
    ];

    public function run(&$params)
    {
        // 内部 R()/A() 不经过 HTTP 分发。请求头、会话和请求参数都不能授予通道直调权限。
        if (IS_CLI) {
            return;
        }

        $controller = strtolower(CONTROLLER_NAME);
        $action = strtolower(ACTION_NAME . C('ACTION_SUFFIX'));
        if ($action === 'notifyurl') {
            return;
        }

        if (strcasecmp(MODULE_NAME, 'Payment') === 0) {
            if (in_array($action, self::BUSINESS_ACTIONS[$controller] ?? [], true)) {
                return;
            }
        } elseif (strcasecmp(MODULE_NAME, 'Pay') === 0) {
            // 代收模块也有同名余额方法。保留其他代收业务原有路由。
            if (!in_array(strtolower(parse_name(CONTROLLER_NAME, 1)), ['pkpaypakep', 'pkpaypakjz'], true)
                && !in_array($action, ['paymentexec', 'paymentquery', 'querybalance', 'querybalance2'], true)) {
                return;
            }
        }

        http_response_code(403);
        exit;
    }
}
