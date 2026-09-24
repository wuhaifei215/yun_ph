# Telegram 安全修复部署

本次将“Telegram问题修改”会话已实施的修复迁移到本系统的 `api/open/glht/user`，覆盖全部 8 个 `ApiNew/Api2/ApiOld` 控制器。业务消息、订单审核及后台 `R()` 调用沿用原逻辑。

## 修复内容

- 删除源码中的 Bot Token，配置缺失时停止机器人操作。
- HTTP 仅开放 `receive` 与已有的 `qunfa`；发送、余额查询、管理方法及其他公开方法拒绝直接访问。
- 回调验证独立密钥、POST 方法和整数 `update_id`，认证失败不会进入业务处理。
- 注册、删除、查询 Webhook 仅允许 CLI。注册保留待处理消息，订阅消息与按钮回调。
- 群发首批和续批携带独立用途的内部认证头；接收端只读取 POST 数据，忽略查询参数与 Cookie。
- Telegram 所有发送路径统一使用验证 HTTPS 证书和主机名的传输方法，包括原先调用全局 `curlPost()` 的路径。
- 查询输出及网络错误避免暴露 Token 和回调密钥；`.env` 加入 Git 忽略规则。
- 四个站点各自包含相同的 `TelegramSecurityTrait.class.php`，支持独立部署；必须与控制器一并上传。

## 上线步骤

1. 在 BotFather 撤销此前写在源码中的 Token，取得新 Token。删除源码不会使 Git 历史中的旧 Token 失效。
2. 在每个实际使用机器人的站点根目录（与 `index.php` 同级）创建或更新 `.env`：

   ```dotenv
   TELEGRAM_TOKEN="填写新的主机器人Token"
   TELEGRAM_WEBHOOK_SECRET="填写独立生成的64位随机十六进制字符串"
   ```

   可以在宝塔终端生成密钥：

   ```bash
   /www/server/php/74/bin/php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
   ```

   `Api2` 使用 `TELEGRAM_API2_TOKEN`、`TELEGRAM_API2_WEBHOOK_SECRET`；`ApiOld` 使用 `TELEGRAM_APIOLD_TOKEN`、`TELEGRAM_APIOLD_WEBHOOK_SECRET`。仅配置实际使用的版本，不启用的旧版保持未配置。主机器人的后台发送站点也需要配置 `TELEGRAM_TOKEN`。进程环境变量优先于 `.env`。

3. 同步上传各站点的修改后控制器及安全 Trait 文件，并按部署流程清除 ThinkPHP/OPcache 的旧代码缓存。不要上传 `tests` 目录。
4. 确认所选回调站点的 `C('DOMAIN')` 配置正确；本系统现有域名配置仍由原配置文件加载，不会自动读取 `.env` 的 `DOMAIN`。
5. 在选定回调站点的根目录执行（PHP 路径按实际安装版本调整）：

   ```bash
   /www/server/php/74/bin/php index.php Telegram_ApiNew_setWebhook
   /www/server/php/74/bin/php index.php Telegram_ApiNew_getWebhookInfo
   ```

   预期注册输出“域名绑定成功！”，查询输出 `matches_expected_url: true`，回调地址为 `https://所选域名/Telegram_ApiNew_receive.html`。本项目方法名是 `setWebhook/getWebhookInfo`，与参考会话的 `buildWebhook/getInfo` 不同。

   同一个机器人仅在一个选定站点、一个控制器注册；其他部署再次注册会覆盖地址。使用旧版或测试机器人时替换控制器名，并使用对应独立配置。

6. 确保反向代理转发 `X-Telegram-Bot-Api-Secret-Token`、`X-Telegram-Internal-Secret` 请求头，并禁止 Web 下载 `.env`。服务器需有有效 CA 证书配置。

**配置与重新注册必须随部署完成，否则回调会返回 403/503，机器人发送也可能因缺少 Token 停止。** 本次未修改真实凭据、未调用线上 Telegram、未部署。

## 本地验证

PHP 7.4 执行：

```bash
php tests/telegram/run.php
```

205 项 HTTP/CLI 检查通过，覆盖 8 个控制器的直接访问拒绝、回调认证、缺失配置、非法请求、群发凭据隔离、POST 参数来源、后台内部发送及命令行管理。使用假凭据和替代网络/数据库实现，不发送真实消息。控制器及安全 Trait 的 PHP 语法检查通过。

本次迁移范围是参考会话已经实施的 Telegram 修复，不包含该会话审计中仅提出、尚未实施的全站 UEditor、调试模式及服务器访问规则整改。
