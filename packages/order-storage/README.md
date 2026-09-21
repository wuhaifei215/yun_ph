# Order Storage

订单存储共享组件是 `glht`、`api`、`open`、`user` 四套应用的唯一订单访问层实现源。

当前已完成阶段 1A 基础，并开始阶段 1B 的在线查询入口迁移：

- 已定义代收、代付 Repository 契约。
- 已定义一致性选项和最长 31 天的不可变查询条件。
- 已提供 Legacy 日表 Repository 与 Query Service 的第一批实现。
- 已提供 Order/Payout Application Service 与写模式门禁；当前仅允许 `ORDER_STORAGE_WRITE_MODE=legacy`。
- 后台“设置订单失败”已通过 Order Application Service 执行按系统订单号路由的条件状态迁移。
- 后台冻结与解冻通过 Repository 加锁读取和条件更新，订单、余额和流水继续处于原数据库事务中。
- `api` 集中代收创建入口已通过 Order Application Service 写入 Legacy Repository。
- `api` 两个集中代付创建入口已通过 Payout Application Service 写入，并保留原余额事务。
- `open` 与 `glht` 的四个同类代付创建入口已同步接入 Payout Application Service。
- 两套商户端单笔与批量代付申请已接入 Payout Application Service；批量写入由 Repository 按申请日期分组。
- 两套商户端代付创建与审核的单日限额统计已接入 Payout Query Service，并强制注入认证用户 ID。
- 独立 `user` 的 `Payment/Dfpay` 创建动作已接入 Payout Application Service；后续上游状态处理仍列入状态链路迁移。
- Legacy 搜索使用 `(业务时间, id)` 游标和 `limit + 1`，不执行列表总数统计或深分页 OFFSET。
- `glht` 后台代收订单列表是首个接入入口，Legacy 阶段继续保留 7 天和 30 秒保护。
- `glht` 后台冻结订单列表已接入同一 Order Query Service，并保留冻结状态筛选。
- `glht` 后台交易统计页的明细列表已接入 Order Query Service；实时汇总仍登记为 Reporting Store 迁移项。
- `glht` 后台普通代付和 U 下发列表已接入 Payout Query Service，并使用相同保护。
- `glht` 与独立 `user` 商户代收列表已接入 Order Query Service；普通商户由服务层注入认证商户号，通道代理保留原通道范围。
- `glht` 与独立 `user` 商户代付记录已接入 Payout Query Service，由服务层注入认证用户 ID。
- `glht` 与独立 `user` 代理直属下级流水列表已接入 Order Query Service，由控制器校验直属关系后由服务层注入商户号。
- `glht` 与独立 `user` 代理下级订单总览已接入 Order Query Service，由服务层注入经授权的直属商户号集合。
- 四套公共代付驳回函数均要求系统订单号，并通过 Payout Application Service 加锁和条件更新。
- 当前不创建 v2 表、不双写、不改变生产数据位置。

测试命令：

```bash
php -n tests/order_storage_foundation_test.php
php -n tests/order_storage_architecture_guard_test.php
```
