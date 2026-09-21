# 订单存储入口清单

## 1. 静态扫描基线

扫描日期：2026-09-16。范围为 `glht`、`api`、`open`、`user` 四套应用中的 PHP 文件，包含仍在仓库中的历史副本和注释，因此数值是用于防扩散的保守上限。

| 应用 | `M/D(Order|Wttklist)` | 物理路由调用 | 范围查询调用 |
| --- | ---: | ---: | ---: |
| `glht/Application` | 405 | 212 | 32 |
| `api/Application` | 285 | 278 | 21 |
| `open/Application` | 68 | 68 | 12 |
| `user/Application` | 106 | 69 | 27 |
| 合计 | 864 | 627 | 92 |

`tests/order_storage_architecture_guard_test.php` 将这些数字作为只减不增的 CI 基线，并禁止共享组件出现物理日表字面量、手写 `UNION ALL`，或在 Legacy Repository 以外调用物理路由方法。

## 2. 入口分类与迁移状态

| 类别 | 主要入口 | 当前状态 | 目标 |
| --- | --- | --- | --- |
| 后台代收明细 | `Admin/Order::index`、`frozenOrder` | 已接入 Order Query Service | Online Replica 游标读取 |
| 后台代付明细 | `Admin/Withdrawal::payment` | 已接入 Payout Query Service | Online Replica 游标读取 |
| 商户代收明细 | 两套 `User/Order::index` | 已接入 Order Query Service，认证商户号由服务注入 | Online Replica 游标读取 |
| 代理下级代收明细 | 两套 `User/Agent::childord`、`order` | 已接入 Order Query Service，直属关系校验后由服务注入商户号或授权商户号集合 | Online Replica 游标读取 |
| 商户代付明细 | 两套 `User/Withdrawal::payment` | 已接入 Payout Query Service，认证用户 ID 由服务注入 | Online Replica 游标读取 |
| 统计页明细 | `Admin/Statistics::index` | 明细列表已接入 Query Service | 在线只读，最长 7 天 |
| 实时统计 | `StatisticsController`、`payment1/payment1U`、Telegram 统计 | 仍读取 Legacy 明细 | Reporting Store 预聚合；异常时暂停，不回退 Primary |
| 同步导出 | Admin/User 的 `export*` 动作 | 仍按日表同步扫描 | Reporting Store + Job Queue |
| 代收创建/回调 | `api/Application/Pay/Controller`、`open` 对应入口、`Pay::completeOrder` | 集中创建、标准回调精确读取、入账状态迁移、补发、商户查单、CLI 通知及两轮自动查单已接入；其他特殊入口待收口 | Order Application Service，Primary 强一致 |
| 代付创建/回调 | `api/Application/Payment/Controller`、`glht/Application/Payment/Controller`、商户代付申请 | 集中创建、标准回调状态、第三方订单号写入、凭证、商户查单、CLI 通知、执行队列及自动查单已接入 | Payout Application Service，Primary 强一致 |
| 补单/通知/任务 | Repost、补发通知、Telegram、自动代付任务 | 代收通知与两轮查单、代付通知、补发通知、执行与查单、自动代付主任务，以及 Telegram 审核、通知和各版本查单已接入；自动代付固定表旧实现已删除 | Application Service，幂等状态迁移 |
| 后台人工状态 | 设置失败、冻结、解冻 | 已接入 Application Service；复杂成功入账仍由原 Pay 服务处理 | 保持余额与状态同事务 |

## 3. 收口顺序

1. 先迁移集中创建入口，保持 `ORDER_STORAGE_WRITE_MODE=legacy`。
2. 再迁移支付回调和代付通道状态更新，使用期望状态条件更新。
3. 迁移补单、通知、Telegram 和定时任务。
4. 使用生产 SQL digest 补齐动态入口；当前仓库无法取得该外部数据，此项是阶段 1C 的发布门禁。
5. 全部写入口完成前禁止启用 `dual` 或 `v2`。

## 4. 不属于本项目的入口

`MoneychangeModel` 继续作为独立账务项目处理。本项目只要求迁移订单状态时不拆散原有订单、余额和流水事务。
