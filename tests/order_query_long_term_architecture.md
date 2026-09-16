# 代收与代付订单长期架构改造开发文档

## 1. 结论

当前已经完成的以下修改必须保留：

- 精确系统订单号只查询订单日期对应的一张表。
- 在线列表最多查询 7 天。
- 在线 SQL 设置 30 秒上限。
- 查询前释放 PHP Session 写锁。

这些修改是生产止血措施，不是长期架构。长期方案不得继续优化 PHP 动态拼接多张日表的 `UNION ALL`，而应改为：

1. 代收使用一张逻辑表 `pay_order_v2`，代付使用一张逻辑表 `pay_wttklist_v2`。
2. 两张表使用 InnoDB 和 MySQL 原生按月 RANGE 分区，业务代码只访问逻辑表名。
3. 所有读写通过统一 Repository，控制器、支付通道和回调不得选择物理表。
4. 支付创建、回调、状态迁移、余额处理只访问 OLTP Primary。
5. 在线列表访问专用只读实例；跨月统计和大范围导出访问独立报表库并异步执行。
6. `glht`、`api`、`open`、`user` 使用同一份订单存储组件，不再维护四份核心 SQL。

目标不是让 46 张表的 SQL 执行得更快，而是让在线请求永远不再生成这种 SQL。

## 2. 适用范围

本次长期改造覆盖：

- 代收订单 `Order`。
- 代付订单 `Wttklist`。
- 管理后台订单列表及统计。
- 商户端订单列表及统计。
- 支付 API、支付回调、补单、自动代付和通知任务。
- `glht`、`api`、`open`、`user` 四套应用。

暂不同时改造 `MoneychangeModel`。该模型可以复用本方案，但必须作为独立项目完成调用盘点和账务核对，不能顺带修改。

## 3. 当前架构的长期问题

### 3.1 PHP 管理物理分表

当前 `OrderModel` 和 `WttklistModel` 根据日期生成物理表名，日期范围查询逐日拼接 `UNION ALL`。这会导致：

- 查询范围越长，SQL 文本和执行计划越大。
- `COUNT`、列表、`SUM` 分别扫描同一批表，单次页面请求重复消耗资源。
- 客户端超时后 MySQL 查询可能继续运行。
- 控制器必须理解分表规则，查询逻辑持续扩散。
- 新增字段或索引时需要维护大量物理表的一致性。

### 3.2 `MMDD` 表名不能唯一表示年份

当前后缀只使用 `date('md')`。例如不同年份的 9 月 15 日都会路由到同一个 `pay_order0915`。这不是严格意义上的每日分表，会带来：

- 跨年后同一物理表混合多个年份的数据。
- 表容量和索引深度逐年增长。
- 仅凭表名无法判断数据年份。
- 归档、删除和容量预测困难。

长期方案必须取消业务可见的 `MMDD` 物理表，不允许改成 `YYYYMMDD` 后继续无限创建日表。

### 3.3 Web 请求承担 DDL 和元数据扫描

当前模型构造时调用 `createTable()`，业务请求可能检查表清单并创建当天表。DDL、分区创建和表结构校验不应由支付请求触发。长期必须迁移到独立部署任务。

### 3.4 四套应用复制同一模型

`glht`、`api`、`open`、`user` 各自维护 `OrderModel`、`WttklistModel`，已经存在字段长度等差异。继续复制修改会造成：

- 某套应用漏改或晚发布。
- 相同订单在不同入口出现不同查询行为。
- 数据表结构逐渐漂移。
- 回滚时无法保证版本一致。

### 3.5 主从分离不等于业务隔离

慢查询即使发生在从库、主库 CPU 很低，也可能通过以下资源影响订单业务：

- PHP-FPM 工作进程耗尽。
- 应用数据库连接耗尽。
- PHP Session 锁阻塞同账号请求。
- 从库磁盘 I/O 争用导致复制延迟。
- 应用读取旧订单状态后做出错误判断。
- 后台、支付 API 和回调共享进程池或连接配额。

长期方案必须同时隔离数据库、连接、PHP-FPM 和查询入口，不能只增加一台从库。

## 4. 目标架构

```text
                          +----------------------+
支付创建 / 回调 / 补单 --->| OrderApplicationSvc  |
自动代付 / 状态迁移  --->  | PayoutApplicationSvc |
                          +----------+-----------+
                                     |
                                     v
                          +----------------------+
                          | Repository           |
                          | 明确 strong/eventual |
                          +----+-------------+---+
                               |             |
                     强一致读写 |             | 在线只读
                               v             v
                        OLTP Primary     Online Replica
                        统一月分区表      统一月分区表
                               |
                               | binlog/CDC
                               v
                         Reporting Store
                         汇总表 + 导出明细
```

### 4.1 三类数据访问

| 用例 | 数据源 | 一致性 | 说明 |
| --- | --- | --- | --- |
| 创建订单、回调、状态更新、余额变化、幂等判断 | OLTP Primary | 强一致 | 必须短事务，禁止读取普通从库后决定状态迁移 |
| 创建后立即查询、精确订单号业务处理 | OLTP Primary | 强一致 | 使用业务键和 `biz_date` 点查 |
| 后台/商户在线列表 | Online Replica | 最终一致 | 默认 1 天，最大 31 天，必须游标分页 |
| 首页统计、运营报表、跨月汇总 | Reporting Store | 最终一致 | 查询预聚合表，不实时扫描 OLTP 明细 |
| 大范围导出 | Reporting Store + Job Queue | 最终一致 | Web 只创建任务，不同步生成文件 |

### 4.2 故障隔离原则

- Online Replica 故障时，只允许精确系统订单号回退到 Primary 点查。
- 日期范围、模糊查询、统计和导出不得回退到 Primary。
- Reporting Store 故障不得影响创建订单、支付回调和自动代付。
- 支付 API、回调、后台管理、导出 Worker 使用不同 PHP-FPM/Worker Pool 和不同数据库账号。
- 每个数据库账号设置独立最大连接数、语句超时和权限范围。

## 5. OLTP 数据表设计

### 5.1 基本选择

- 引擎：InnoDB。
- 字符集：上线前统一确认，v2 表不得继续混用不同字符集。
- 分区键：`biz_date DATE NOT NULL`。
- 分区粒度：自然月。
- 时间存储：保留当前 Unix 时间字段以兼容旧代码，同时新增 `biz_date` 作为路由和分区字段。
- 分区创建：独立 CLI/部署任务提前创建未来 3 个月分区。
- 表结构变更：只操作两个逻辑表，不由应用逐日建表。

### 5.2 为什么选择月分区

- 日期范围查询由 MySQL 自动进行 partition pruning，不再拼接 `UNION ALL`。
- 每年只增加 12 个分区，元数据数量可控。
- 1 至 31 天的在线查询通常只访问 1 至 2 个分区。
- 历史数据可以按月归档并 `DROP PARTITION`，避免大批量 `DELETE`。
- 相比立即引入分布式数据库，对当前 ThinkPHP 项目改动更可控。

### 5.3 MySQL 唯一键约束

MySQL 分区表要求每个唯一键都包含分区字段。因此：

- 主键使用 `(id, biz_date)`。
- 代收业务唯一键使用 `(pay_orderid, biz_date)`。
- 代付业务唯一键使用 `(orderid, biz_date)`。
- Repository 必须从订单号或 locator 取得 `biz_date`，并在精确查询中同时传入。

订单号日期规则只能作为兼容路由规则，不能散落在控制器中。解析失败时不得扫描全部分区。

### 5.4 代收表示意

以下 DDL 只定义长期架构关键字段和索引。正式迁移 SQL 必须补齐当前全部业务字段，并通过线上同版本 MySQL 验证后才能执行。

```sql
CREATE TABLE pay_order_v2 (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    biz_date            DATE NOT NULL,
    pay_orderid         VARCHAR(100) NOT NULL,
    pay_memberid        INT UNSIGNED NOT NULL,
    out_trade_id        VARCHAR(100) NOT NULL,
    pay_applydate       INT UNSIGNED NOT NULL,
    pay_successdate     INT UNSIGNED NOT NULL DEFAULT 0,
    pay_status          TINYINT UNSIGNED NOT NULL DEFAULT 0,
    pay_amount          DECIMAL(15,4) UNSIGNED NOT NULL DEFAULT 0,
    pay_poundage        DECIMAL(15,4) UNSIGNED NOT NULL DEFAULT 0,
    pay_actualamount    DECIMAL(15,4) UNSIGNED NOT NULL DEFAULT 0,
    cost                DECIMAL(15,4) UNSIGNED NOT NULL DEFAULT 0,
    channel_id          INT UNSIGNED NOT NULL DEFAULT 0,
    account_id          INT UNSIGNED NOT NULL DEFAULT 0,
    created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                                        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id, biz_date),
    UNIQUE KEY uk_order_date (pay_orderid, biz_date),
    KEY idx_member_apply (pay_memberid, pay_applydate, id),
    KEY idx_member_trade (pay_memberid, out_trade_id, biz_date),
    KEY idx_status_apply (pay_status, pay_applydate, id),
    KEY idx_channel_apply (channel_id, pay_applydate, id)
) ENGINE=InnoDB
PARTITION BY RANGE COLUMNS (biz_date) (
    PARTITION p202609 VALUES LESS THAN ('2026-10-01'),
    PARTITION pmax VALUES LESS THAN (MAXVALUE)
);
```

### 5.5 代付表示意

```sql
CREATE TABLE pay_wttklist_v2 (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    biz_date            DATE NOT NULL,
    orderid             VARCHAR(100) NOT NULL,
    userid              INT UNSIGNED NOT NULL,
    out_trade_no        VARCHAR(100) NOT NULL DEFAULT '',
    sqdatetime          DATETIME NOT NULL,
    cldatetime          DATETIME DEFAULT NULL,
    status              TINYINT UNSIGNED NOT NULL DEFAULT 0,
    tkmoney             DECIMAL(15,4) NOT NULL DEFAULT 0,
    sxfmoney            DECIMAL(15,4) UNSIGNED NOT NULL DEFAULT 0,
    money               DECIMAL(15,4) UNSIGNED NOT NULL DEFAULT 0,
    cost                DECIMAL(15,4) UNSIGNED NOT NULL DEFAULT 0,
    df_id               INT UNSIGNED NOT NULL DEFAULT 0,
    created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                                        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id, biz_date),
    UNIQUE KEY uk_order_date (orderid, biz_date),
    KEY idx_user_apply (userid, sqdatetime, id),
    KEY idx_user_trade (userid, out_trade_no, biz_date),
    KEY idx_status_apply (status, sqdatetime, id),
    KEY idx_channel_apply (df_id, sqdatetime, id)
) ENGINE=InnoDB
PARTITION BY RANGE COLUMNS (biz_date) (
    PARTITION p202609 VALUES LESS THAN ('2026-10-01'),
    PARTITION pmax VALUES LESS THAN (MAXVALUE)
);
```

### 5.6 Locator 表

系统订单号当前包含日期，可直接解析 `biz_date`。对于不能从业务键推导日期的查询，例如仅输入商户订单号，应使用窄 locator 表，禁止扫描所有月份。

```sql
CREATE TABLE pay_order_locator (
    pay_orderid      VARCHAR(100) NOT NULL,
    biz_date         DATE NOT NULL,
    pay_memberid     INT UNSIGNED NOT NULL,
    out_trade_id     VARCHAR(100) NOT NULL,
    PRIMARY KEY (pay_orderid),
    KEY idx_member_trade (pay_memberid, out_trade_id)
) ENGINE=InnoDB;

CREATE TABLE pay_wttklist_locator (
    orderid          VARCHAR(100) NOT NULL,
    biz_date         DATE NOT NULL,
    userid           INT UNSIGNED NOT NULL,
    out_trade_no     VARCHAR(100) NOT NULL,
    PRIMARY KEY (orderid),
    KEY idx_user_trade (userid, out_trade_no)
) ENGINE=InnoDB;
```

locator 与订单必须在同一 OLTP 事务中写入。`biz_date` 只能由服务端生成，不能信任请求参数。

## 6. Repository 与 Service 设计

### 6.1 代码边界

建议建立版本化共享组件：

```text
packages/order-storage/
  src/Contract/OrderRepositoryInterface.php
  src/Contract/PayoutRepositoryInterface.php
  src/Repository/LegacyDailyOrderRepository.php
  src/Repository/LegacyDailyPayoutRepository.php
  src/Repository/PartitionedOrderRepository.php
  src/Repository/PartitionedPayoutRepository.php
  src/Service/OrderApplicationService.php
  src/Service/PayoutApplicationService.php
  src/Service/OrderQueryService.php
  src/Service/PayoutQueryService.php
  src/ValueObject/OrderQueryCriteria.php
  src/ValueObject/PayoutQueryCriteria.php
```

四套应用通过构建流程引用同一版本。可以在四个应用内保留薄适配器，但核心 SQL 和路由规则只能有一个实现源。

### 6.2 Repository 接口

```text
OrderRepositoryInterface
  create(orderData)
  findBySystemOrderId(orderId, merchantId = null, consistency = strong)
  findByMerchantOrderId(merchantId, outTradeId, consistency = strong)
  updateStatus(orderId, expectedStatus, targetStatus, changes)
  search(criteria, cursor, limit, consistency = eventual)

PayoutRepositoryInterface
  create(payoutData)
  findBySystemOrderId(orderId, userId = null, consistency = strong)
  findByMerchantOrderId(userId, outTradeNo, consistency = strong)
  updateStatus(orderId, expectedStatus, targetStatus, changes)
  search(criteria, cursor, limit, consistency = eventual)
```

### 6.3 强制约束

- 商户端查询必须由 Service 注入当前 `pay_memberid` 或 `userid`，不能使用客户端提交的租户值。
- 回调和状态迁移固定 `consistency=strong`，Repository 强制走 Primary。
- 状态更新必须带 `expectedStatus` 条件，根据影响行数处理并发冲突。
- 余额变化和订单状态变化必须放在同一事务。
- Repository 内部不得接受任意物理表名。
- 新代码不得调用 `getOrderByDateRange()`。
- 新代码不得出现 `pay_orderMMDD`、`pay_wttklistMMDD` 或手工 `UNION ALL`。

## 7. 在线查询规范

### 7.1 列表查询

- 默认范围：当天。
- 最大范围：31 个自然日。
- 默认每页：20 条。
- 最大每页：100 条。
- 排序：`created_time DESC, id DESC`。
- 分页：使用 `(created_time, id)` 游标，不使用深分页 OFFSET。
- 字段：显式字段列表，禁止 `SELECT *`。
- SQL 硬超时：30 秒。
- 性能目标：P95 小于 1 秒，P99 小于 3 秒。

示例游标条件：

```sql
WHERE biz_date BETWEEN :start_date AND :end_date
  AND pay_memberid = :merchant_id
  AND (
        pay_applydate < :last_applydate
        OR (pay_applydate = :last_applydate AND id < :last_id)
      )
ORDER BY pay_applydate DESC, id DESC
LIMIT 21;
```

请求 20 条时实际读取 21 条，用第 21 条判断 `has_more`，不为每页执行全范围 `COUNT(*)`。

### 7.2 精确查询

- 系统订单号：解析或 locator 获取 `biz_date`，只访问一个月分区。
- 商户订单号：先查询 locator，再带 `biz_date + tenant` 查询订单。
- 解析失败或 locator 不存在时直接返回未找到，不扫描所有分区。
- 强一致业务点查访问 Primary；页面查看可以访问 Online Replica。

### 7.3 统计与导出

- 在线列表不同时执行多次全范围 `COUNT` 和 `SUM`。
- 首页统计读取小时/日汇总表。
- 31 天以上查询必须创建异步导出任务。
- 导出任务访问 Reporting Store，不访问 OLTP Primary。
- 导出必须限制单用户、单商户和全局并发。
- 导出文件必须有有效期和访问鉴权。

## 8. 报表数据设计

Reporting Store 通过 binlog CDC 从 OLTP 同步，禁止 Web 请求同步写两个数据库。

至少建立：

```text
pay_order_stat_hourly
  stat_hour, pay_memberid, channel_id, pay_status,
  order_count, pay_amount, pay_poundage, pay_actualamount, cost

pay_wttklist_stat_hourly
  stat_hour, userid, df_id, status,
  order_count, tkmoney, sxfmoney, money, cost
```

CDC 要求：

- 使用 ROW 格式 binlog。
- 按系统订单号幂等 UPSERT。
- 保存消费位点，支持断点恢复和事件重放。
- 同一订单的旧事件不得覆盖新状态。
- 监控源事件时间与已应用事件时间的差值。
- P99 同步延迟目标小于 10 秒。

Reporting Store 延迟超过 60 秒时暂停统计和导出，只提示数据同步延迟，不回退 OLTP 扫描。

## 9. 进程与连接隔离

至少拆分四类运行池：

| 运行池 | 包含请求 | 数据库权限 |
| --- | --- | --- |
| pay-api | 下单接口 | OLTP 必要读写 |
| pay-callback | 支付/代付回调、补单 | OLTP 必要读写 |
| admin-user | 后台和商户页面 | Online Replica 只读；仅精确受控点查可访问 Primary |
| export-worker | 导出和重统计 | Reporting Store 只读 |

约束：

- 四类池分别设置最大进程数和数据库最大连接数。
- 后台流量不能耗尽支付 API 的进程和连接。
- Web Session 优先迁移 Redis；迁移前所有重查询必须先 `session_write_close()`。
- 数据库账号按最小权限配置，查询账号无 DDL 和写权限。

## 10. 具体代码改造范围

### 10.1 第一批：建立统一访问层

新增共享 Repository/Service 后，以下模型改为薄适配器：

- `glht/Application/Common/Model/OrderModel.class.php`
- `glht/Application/Common/Model/WttklistModel.class.php`
- `api/Application/Common/Model/OrderModel.class.php`
- `api/Application/Common/Model/WttklistModel.class.php`
- `open/Application/Common/Model/OrderModel.class.php`
- `open/Application/Common/Model/WttklistModel.class.php`
- `user/Application/Common/Model/OrderModel.class.php`
- `user/Application/Common/Model/WttklistModel.class.php`

Legacy Repository 初期仍访问现有日表，保证这一步不改变生产数据位置。

### 10.2 第二批：替换在线查询入口

- `glht/Application/Admin/Controller/OrderController.class.php`
- `glht/Application/Admin/Controller/WithdrawalController.class.php`
- `glht/Application/User/Controller/OrderController.class.php`
- `glht/Application/User/Controller/WithdrawalController.class.php`
- `user/Application/User/Controller/OrderController.class.php`
- `user/Application/User/Controller/WithdrawalController.class.php`
- `glht/Application/Admin/Controller/StatisticsController.class.php`

### 10.3 第三批：替换交易写入口

必须通过静态扫描和运行时 SQL digest 完整盘点：

- `api/Application/Pay/Controller` 下所有代收创建、查询和回调。
- `api/Application/Payment/Controller` 下所有代付创建和处理。
- `open` 中对应支付和代付入口。
- 公共函数、CLI、Telegram、自动代付、通知、补单任务。
- 所有 `M('Order')`、`D('Order')`、`M('Wttklist')`、`D('Wttklist')` 的直接写操作。

未完成写入口收口前禁止开启 v2 双写。

### 10.4 最终删除

- 模型构造函数中的自动建表。
- `createTable()` 对订单日表的调用。
- 控制器中的订单号日期解析。
- 业务代码中的物理表后缀。
- `getOrderByDateRange()` 及跨日表 `UNION ALL` 实现。

## 11. 迁移方案

### 阶段 0：生产保护

保持现有 7 天限制、30 秒 SQL 上限和精确订单号单表查询。后续任一阶段回滚后仍必须保留这些保护。

### 阶段 1：只做代码收口，不迁数据

1. 建立共享 Repository 接口。
2. 实现 `LegacyDailyOrderRepository` 和 `LegacyDailyPayoutRepository`。
3. 将六个在线控制器迁移到 Query Service。
4. 逐步迁移支付、回调和任务写入口。
5. 增加 CI 规则，禁止新增日表名和直接订单写 SQL。

验收：行为与当前生产一致，所有新增代码不感知日表。

### 阶段 2：创建 v2 表和分区维护任务

1. 确认线上 MySQL 精确版本、字符集、SQL mode 和分区限制。
2. 从实际线上日表生成完整 v2 DDL，不能直接使用本文示意 DDL。
3. 创建当前月、历史迁移月份和未来 3 个月分区。
4. 开发 CLI 分区维护任务，重复执行必须幂等。
5. 在同版本、同数量级测试库压测建表、查询、备份和恢复。

### 阶段 3：历史回填

1. 按日期从旧到新分批复制，每批使用主键范围，不使用大 OFFSET。
2. 回填任务设置 QPS、I/O 和执行时段限制。
3. 回填写入必须幂等。
4. 每日按租户和状态核对笔数、金额及唯一订单数。
5. 任何金额差异阻止进入下一阶段。

历史 MyISAM 表只能读取回填，不能假设它参与事务。

### 阶段 4：同库事务双写

只有所有新订单写入口均已通过 Repository 后才能开始。

1. Repository 增加 `legacy`、`dual`、`v2` 三种存储模式。
2. `dual` 模式在同一 OLTP 实例、同一 InnoDB 事务内写旧日表、v2 表和 locator。
3. 若任一写入失败，整个事务回滚。
4. 后台运行差异核对，连续 7 天无差异后才允许读灰度。

配置开关：

```text
ORDER_STORAGE_WRITE_MODE=legacy|dual|v2
ORDER_STORAGE_READ_MODE=legacy|v2
ORDER_STORAGE_SHADOW_COMPARE=0|1
```

禁止在配置中写服务器 IP、数据库密码或证书路径；只引用部署环境提供的连接名称。

### 阶段 5：影子读和灰度读

1. 主结果仍读 legacy，同时异步读取 v2 做脱敏差异比较。
2. 影子比较不得延长用户请求，可采样并投递到后台任务。
3. 精确查询先灰度，再灰度 1 天、7 天、31 天列表。
4. 按应用从 5%、20%、50% 到 100% 放量。
5. 每次放量至少观察一个业务高峰。

回滚：立即将 `ORDER_STORAGE_READ_MODE` 切回 `legacy`，无需删除 v2 数据。

### 阶段 6：切换写入并停止日表增长

1. `ORDER_STORAGE_WRITE_MODE` 切换为 `v2`。
2. 保持旧表 CDC/补偿写一个观察周期，确保紧急回切能力。
3. 确认所有调用均不再写旧日表。
4. 禁用 Web 自动创建日表。
5. 至少经过一个完整结算周期后，将旧日表设置为只读归档。

### 阶段 7：报表与导出隔离

1. 上线 CDC 和 Reporting Store。
2. 回填小时/日汇总。
3. 切换管理后台统计。
4. 切换 Telegram 统计。
5. 将大范围导出改为异步任务。
6. 验证报表库故障不影响交易链路。

## 12. 数据核对规则

每个 `biz_date + tenant + status` 必须核对：

- 订单笔数。
- 系统订单号去重数。
- 请求金额。
- 手续费。
- 实付金额或实际到账金额。
- 成本。
- 最早和最晚业务时间。

金额使用数据库 `DECIMAL` 或字符串定点数比较，禁止 PHP 浮点数直接比较。

抽样核对还应覆盖：

- 未支付、处理中、成功未通知、成功已通知、失败和驳回状态。
- 跨日回调和跨月状态更新。
- 相同商户订单号的租户隔离。
- 旧历史表与新日表边界日期。
- 跨年且 `MMDD` 相同的数据。

## 13. 测试与验收

### 13.1 单元测试

- 合法和非法系统订单号的 `biz_date` 解析。
- locator 查询和租户校验。
- 状态条件更新的并发冲突。
- 游标分页无重复、无遗漏。
- legacy、dual、v2 三种模式路由。
- 不允许任意物理表名进入 SQL。

### 13.2 集成测试

- 订单、locator 和余额事务同时成功或同时回滚。
- 创建后立即查询固定访问 Primary。
- 人为制造复制延迟时，回调状态机仍正确。
- Online Replica 故障时范围查询不回退 Primary。
- Reporting Store 故障时下单和回调不受影响。
- 分区维护任务可重复执行，且提前存在未来分区。

### 13.3 性能验收

- 交易写入 P99 相比当前基线增加不超过 10%。
- 强一致精确点查 P99 小于 300 ms。
- 在线列表 P95 小于 1 秒，P99 小于 3 秒。
- 在线 SQL 不包含跨物理表 `UNION ALL`。
- `EXPLAIN PARTITIONS` 显示日期查询只访问对应月份分区。
- 100 个并发后台查询使支付 API P99 增幅不超过 10%。
- 任意后台查询不能占满支付 API 的 PHP-FPM Pool 或数据库连接额度。

## 14. 监控与告警

必须监控：

- OLTP Primary：连接数、活跃事务、锁等待、慢查询、磁盘延迟。
- Online Replica：复制延迟、查询 P95/P99、超时、扫描行数、临时表。
- Reporting Store：查询耗时、任务积压、CDC 延迟和位点。
- PHP-FPM：各 Pool 的 active、idle、listen queue、max children reached。
- 业务：下单成功率、回调处理延迟、订单状态停留时长、自动代付失败率。

告警分级：

- 交易链路告警触发最高优先级。
- Online Replica 异常只降级列表和搜索。
- Reporting Store 异常只暂停统计和导出。
- 禁止通过把查询流量切回 Primary 来“恢复”后台功能。

## 15. 发布、回滚与安全约束

- 所有 DDL 通过独立 SQL 变更单执行，不在 Web 请求执行。
- 每次只发布一个可回滚阶段，不把代码收口、回填和切库放在同一版本。
- 发布顺序：兼容代码 -> v2 表 -> 回填 -> 双写 -> 影子读 -> 灰度读 -> v2 写 -> 报表隔离。
- 回滚只切配置开关，不删除新表、不清空新数据。
- 旧表归档前必须完成全量备份和实际恢复演练。
- 日志只记录 trace id、耗时、结果码和脱敏业务键，不记录完整 SQL 参数。
- 证书、私钥、数据库密码、服务器 IP、完整银行卡信息不得进入代码、文档、测试数据或 Git。

## 16. 完成定义

只有同时满足以下条件，长期架构改造才算完成：

1. 代收和代付新数据只写统一 v2 表。
2. 在线订单 SQL 不再引用两个及以上日表。
3. 所有订单读写均经过统一 Repository/Service。
4. 四套应用使用同一版本核心存储组件。
5. Web 请求不再检查、创建或修改订单物理表。
6. 强一致业务读取不会被路由到延迟从库。
7. 后台、统计和导出故障不会影响下单与回调。
8. legacy 与 v2 的逐日、逐租户、逐状态笔数和金额完全一致。
9. v2 表完成备份与恢复演练，分区维护任务连续运行正常。
10. 旧日表经过完整结算观察周期后进入只读归档。
