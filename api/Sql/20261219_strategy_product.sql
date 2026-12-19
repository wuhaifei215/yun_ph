-- 将已有策略表迁移为按产品、代收/代付类型路由（MySQL 5.7/8.0）。
-- 部署顺序：先备份 pay_strategy、pay_member_strategy、pay_strategy_log，执行本脚本，
-- 再发布服务/入口/管理端代码，最后在管理端为产品建立策略及商户关联。
-- 旧策略与旧关联的 productid 保持 NULL，仅供审计；运行时不会猜测其产品归属。
-- 本脚本可重复执行，不删除表或历史记录。

SET @strategy_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_strategy' AND COLUMN_NAME = 'productid') = 0,
  'ALTER TABLE `pay_strategy` ADD COLUMN `productid` INT(11) UNSIGNED NULL COMMENT ''产品ID'' AFTER `name`',
  'SELECT 1'
);
PREPARE strategy_stmt FROM @strategy_ddl;
EXECUTE strategy_stmt;
DEALLOCATE PREPARE strategy_stmt;

SET @strategy_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_strategy' AND INDEX_NAME = 'idx_product_type_status') = 0,
  'ALTER TABLE `pay_strategy` ADD KEY `idx_product_type_status` (`productid`, `type`, `status`)',
  'SELECT 1'
);
PREPARE strategy_stmt FROM @strategy_ddl;
EXECUTE strategy_stmt;
DEALLOCATE PREPARE strategy_stmt;

SET @strategy_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_member_strategy' AND COLUMN_NAME = 'productid') = 0,
  'ALTER TABLE `pay_member_strategy` ADD COLUMN `productid` INT(11) UNSIGNED NULL COMMENT ''产品ID；旧关联不参与新路由'' AFTER `userid`',
  'SELECT 1'
);
PREPARE strategy_stmt FROM @strategy_ddl;
EXECUTE strategy_stmt;
DEALLOCATE PREPARE strategy_stmt;

-- 先添加新唯一键，成功后再移除旧约束；若已有重复数据，迁移会在此处停止而不丢数据。
SET @strategy_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_member_strategy' AND INDEX_NAME = 'uk_userid_productid_type') = 0,
  'ALTER TABLE `pay_member_strategy` ADD UNIQUE KEY `uk_userid_productid_type` (`userid`, `productid`, `type`)',
  'SELECT 1'
);
PREPARE strategy_stmt FROM @strategy_ddl;
EXECUTE strategy_stmt;
DEALLOCATE PREPARE strategy_stmt;

SET @strategy_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_member_strategy' AND INDEX_NAME = 'uk_userid_type') > 0,
  'ALTER TABLE `pay_member_strategy` DROP INDEX `uk_userid_type`',
  'SELECT 1'
);
PREPARE strategy_stmt FROM @strategy_ddl;
EXECUTE strategy_stmt;
DEALLOCATE PREPARE strategy_stmt;

-- 兼容只执行过 dhpay2 第一阶段迁移的数据库。
SET @strategy_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_member_strategy' AND INDEX_NAME = 'uk_userid_productid') > 0,
  'ALTER TABLE `pay_member_strategy` DROP INDEX `uk_userid_productid`',
  'SELECT 1'
);
PREPARE strategy_stmt FROM @strategy_ddl;
EXECUTE strategy_stmt;
DEALLOCATE PREPARE strategy_stmt;

SET @strategy_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_strategy_log' AND COLUMN_NAME = 'productid') = 0,
  'ALTER TABLE `pay_strategy_log` ADD COLUMN `productid` INT(11) UNSIGNED NULL COMMENT ''产品ID'' AFTER `userid`',
  'SELECT 1'
);
PREPARE strategy_stmt FROM @strategy_ddl;
EXECUTE strategy_stmt;
DEALLOCATE PREPARE strategy_stmt;

SET @strategy_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_strategy_log' AND COLUMN_NAME = 'strategy_source') = 0,
  'ALTER TABLE `pay_strategy_log` ADD COLUMN `strategy_source` VARCHAR(20) NOT NULL DEFAULT ''none'' COMMENT ''product/none'' AFTER `currency`',
  'SELECT 1'
);
PREPARE strategy_stmt FROM @strategy_ddl;
EXECUTE strategy_stmt;
DEALLOCATE PREPARE strategy_stmt;

SET @strategy_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_strategy_log' AND INDEX_NAME = 'idx_productid') = 0,
  'ALTER TABLE `pay_strategy_log` ADD KEY `idx_productid` (`productid`)',
  'SELECT 1'
);
PREPARE strategy_stmt FROM @strategy_ddl;
EXECUTE strategy_stmt;
DEALLOCATE PREPARE strategy_stmt;

-- 核对历史未绑定产品的记录；这些记录不会命中新路由。
SELECT id, userid, type, strategyid FROM pay_member_strategy WHERE productid IS NULL;
-- 核对已绑定产品的关联是否指向同一产品、同一类型的策略；结果应为空。
SELECT ms.id, ms.userid, ms.productid, ms.type, ms.strategyid
FROM pay_member_strategy ms
LEFT JOIN pay_strategy s ON s.id = ms.strategyid
WHERE ms.productid IS NOT NULL
  AND (s.id IS NULL OR s.productid IS NULL OR s.productid <> ms.productid OR s.type <> ms.type);
