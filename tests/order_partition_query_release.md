# 代收/代付日分表查询保护改造

## 背景

2026-09-15 11:32 左右，后台订单列表按系统订单号查询时，同时携带了 2026-08-01 至 2026-09-15 的创建时间范围。现有 `OrderModel::getOrderByDateRange()` 按日期逐日拼接 SQL，最终在生产从库执行了包含 46 张 `pay_orderMMDD` 日表的 `UNION ALL`。

同一后台请求先执行跨表 `COUNT`，耗时约 21 秒；随后执行跨表明细查询，MySQL 端持续约 1831 秒。PHP-FPM 在请求运行约 103 秒后终止客户端，但服务端 SQL 未立即取消，继续占用从库并放大复制延迟。

## 修改目标

1. 精确系统订单号查询只能访问订单号日期对应的一张日表。
2. 后台及商户在线订单列表在没有精确系统订单号时，最多查询 7 个自然日。
3. 在线订单列表 SQL 最长执行 30 秒，PHP 请求终止后不允许 SQL继续运行数十分钟。
4. 消除 `rtrim($sql, 'UNION All ')` 将第二个参数误作字符串后缀的隐患，使用数组和 `implode()` 生成 `UNION ALL`。
5. 保持现有未使用查询保护参数的调用兼容，不改变全局读写分离和数据库路由。
6. 代付日期范围只能生成实际包含的自然日，修复原实现额外多生成一天的问题。

## 开发约束

- 系统订单号沿用项目现有约定：前 8 位为 `YYYYMMDD`。必须用正则及 `checkdate()` 验证，禁止让 `strtotime()` 自动纠正非法日期。
- 代付系统订单号沿用项目现有约定：1 位大写年份字母后紧跟 `YYYYMMDD`。日期从第 2 位开始提取，同样必须严格校验。
- 精确订单号查询通过 `pay_orderid` 唯一索引访问单表。历史日期早于 `OrderModel::$expire_date` 时仍使用原始 `pay_order` 表。
- 精确代付订单号查询通过 `orderid` 索引访问单表。历史日期早于 `WttklistModel::$expire_date` 时仍使用原始 `pay_wttklist` 表。
- 后台订单查询继续保留后台原有过滤条件；商户订单查询必须保留 `pay_memberid`，不得因为单表直查而绕过商户数据隔离。
- `getOrderByDateRange()` 新增的保护选项必须是可选参数。未传参数时保持原有日期范围和超时行为，避免影响导出、Telegram 统计及其他现存调用。
- `max_days` 按实际生成的日分表日期数判断；超过限制时在执行 SQL 前失败。
- `max_execution_time` 单位为毫秒，只允许 `0` 至 `60000`。通过 MySQL 5.7 `MAX_EXECUTION_TIME` SELECT 提示作用于单次语句，不修改连接级或全局数据库变量。
- 在线页面固定使用 `max_days = 7`、`max_execution_time = 30000`。
- 不修改 `Think\Db\Driver`，不设置 `DB_RW_SEPARATE=false`，不把后台报表流量整体切换到主库。
- 不增加数据库索引；日表已经存在 `pay_orderid` 唯一索引。
- 不记录完整订单号、商户号、SQL 参数或数据库凭据到新增日志及测试输出。

## 代码改动

### `glht/Application/Common/Model/OrderModel.class.php`

- 新增 `getDateFromOrderId()`，验证并提取订单日期。
- 新增 `findByOrderId()`，在订单号对应的单表上执行查询。
- `getCount()`、`getSum()` 支持向下传递可选查询保护参数。
- `getOrderByDateRange()` 新增 `$queryOptions` 参数，支持 `max_days` 与 `max_execution_time`。
- 使用 SQL 数组和 `implode(' UNION ALL ', ...)` 代替字符串尾部裁剪。

### `glht/Application/Admin/Controller/OrderController.class.php`

- `index()`：系统订单号查询调用 `findByOrderId()`，跳过跨表 `COUNT` 和 `UNION ALL`；其他在线查询应用 7 天和 30 秒限制。
- `frozenOrder()`：应用同样的精确订单号单表查询和在线查询限制。
- `indexCount()`：保留现有统计范围，增加 30 秒 SQL 上限，避免统计请求在客户端退出后长期运行。
- 重查询前关闭 Session 写锁；关闭后 Session 数据仍可读，但当前动作不得再依赖写入 Session。

### `glht/Application/User/Controller/OrderController.class.php`

- 商户订单列表按系统订单号单表查询，同时保留 `pay_memberid` 条件。
- 精确订单号场景的成功/失败汇总复用单表查询结果，不得在列表查询后再次执行跨表 `getSum()` 或 `getCount()`。
- 其他在线列表查询应用 7 天和 30 秒限制。
- 重查询前关闭 Session 写锁。

### `glht/Application/Common/Model/WttklistModel.class.php`

- 新增严格的代付订单号日期解析和 `findByOrderId()` 单表查询。
- `getCount()`、`getSum()`、`getOrderByDateRange()` 接入同样的 `max_days` 与 `max_execution_time` 保护。
- 使用数组和 `implode()` 生成 `UNION ALL`。
- 修正 `getDateRange()` 多计算一天的问题。

### `glht/Application/Admin/Controller/WithdrawalController.class.php`

- 后台代付列表按系统代付订单号直接查询对应日表，跳过跨表 `COUNT` 和 `UNION ALL`。
- 其他在线查询应用 7 天和 30 秒限制，并在重查询前关闭 Session 写锁。

### `glht/Application/User/Controller/WithdrawalController.class.php`

- 商户代付列表按系统代付订单号单表查询，同时保留 `userid` 数据隔离。
- 精确订单号的区间汇总复用单表查询结果，后续今日统计保持单日查询并应用 30 秒限制。
- 其他在线列表和区间统计应用 7 天和 30 秒限制。

### 独立应用副本同步

以下三个部署目录拥有各自独立的公共模型，必须与 `glht` 同步查询保护逻辑：

- `api/Application/Common/Model/OrderModel.class.php`
- `api/Application/Common/Model/WttklistModel.class.php`
- `open/Application/Common/Model/OrderModel.class.php`
- `open/Application/Common/Model/WttklistModel.class.php`
- `user/Application/Common/Model/OrderModel.class.php`
- `user/Application/Common/Model/WttklistModel.class.php`

`user` 目录还拥有独立的商户页面控制器，必须同步单表查询、汇总复用、Session 解锁及在线查询限制：

- `user/Application/User/Controller/OrderController.class.php`
- `user/Application/User/Controller/WithdrawalController.class.php`

`api` 与 `open` 没有后台/商户在线列表控制器。本次仅同步模型的可选保护能力，不给现有支付接口、回调、CLI 和 Telegram 调用强制增加 7 天限制，防止改变业务任务语义。

## 验收标准

1. 输入合法系统订单号并同时选择 46 天范围时，只访问订单号日期对应的一张表，生成 SQL 中不含 `UNION ALL`。
2. 精确订单号查询不再执行额外的跨表 `COUNT`。
3. 非订单号在线查询范围为 1 至 7 天时正常执行；8 天及以上在发送 SQL 前失败。
4. 非订单号在线查询 SQL 包含 `MAX_EXECUTION_TIME(30000)`。
5. 非法日期订单号不执行 SQL并返回格式错误。
6. 商户精确订单号查询仍包含当前商户的 `pay_memberid` 条件。
7. 历史订单号仍路由至 `pay_order`，新订单路由至 `pay_orderMMDD`。
8. 修改后的 PHP 文件通过语法检查。
9. 测试不连接真实 MySQL、Redis或支付通道。
10. 合法代付订单号只访问 `pay_wttklistMMDD`；非法前缀或非法日期不执行 SQL。
11. 代付同一天范围只生成一张表，连续 7 天只生成 7 张表，不再额外多一天。
12. 商户代付单表查询必须保留当前用户的 `userid` 条件。
13. `glht`、`api`、`open`、`user` 四套 `OrderModel`/`WttklistModel` 均包含相同查询保护逻辑；允许保留各应用原有表结构字段差异。
14. `glht` 与独立 `user` 应用的商户订单及代付控制器行为一致。

本地验证命令：

```bash
php -n tests/order_partition_query_test.php
```

## 上线步骤

1. 发布代码前确认从库无残留长查询，复制 SQL/IO 线程正常。
2. 发布四个应用目录中的八个分表模型及六个订单/代付控制器，共十四个 PHP 文件。
3. 平滑重载 PHP-FPM，使 OPcache 使用新代码。
4. 使用脱敏测试订单分别验证后台、商户端单表查询和 7 天限制。
5. 观察至少 30 分钟：从库复制延迟、慢查询、Nginx 502、PHP-FPM 超时及订单回调速率。

本次改造不需要执行 SQL 迁移，不需要重启 MySQL。

## 回滚

代码修改不涉及表结构和数据迁移，可整体回滚十四个 PHP 文件。回滚时四套公共模型必须保持版本一致；回滚后应临时关闭后台大范围订单和代付查询入口，避免重新产生跨大量日表的同步查询。
