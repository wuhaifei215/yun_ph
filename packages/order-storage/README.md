# Order Storage

订单存储共享组件是 `glht`、`api`、`open`、`user` 四套应用的唯一订单访问层实现源。

当前处于迁移阶段 1A：

- 已定义代收、代付 Repository 契约。
- 已定义一致性选项和最长 31 天的不可变查询条件。
- 已提供 Legacy 日表 Repository 与 Query Service 的第一批实现。
- 当前 Legacy 搜索只实现首屏 `limit + 1`；传入游标会明确拒绝。游标网关完成前不得接入生产列表。
- 当前不创建 v2 表、不双写、不改变生产数据位置。

测试命令：

```bash
php -n tests/order_storage_foundation_test.php
```
