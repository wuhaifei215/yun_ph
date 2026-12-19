-- ============================================
-- 策略路由功能数据库表（新安装使用；已有数据库请执行增量迁移脚本）
-- 执行时间: 2026-04-10
-- ============================================

-- ----------------------------
-- 1. 策略主表
-- ----------------------------
CREATE TABLE IF NOT EXISTS `pay_strategy` (
  `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL COMMENT '策略名称',
  `productid` INT(11) UNSIGNED DEFAULT NULL COMMENT '产品ID；旧策略保留NULL，不参与产品路由',
  `currency` VARCHAR(10) NOT NULL COMMENT '国家货币',
  `type` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1:代收 2:代付',
  `status` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '状态 0关闭 1开启',
  `createtime` DATETIME DEFAULT NULL,
  `updatetime` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_type_status` (`type`, `status`),
  KEY `idx_currency` (`currency`),
  KEY `idx_product_type_status` (`productid`, `type`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COMMENT='策略主表';

-- ----------------------------
-- 2. 策略金额档位表
-- ----------------------------
CREATE TABLE IF NOT EXISTS `pay_strategy_tier` (
  `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `strategyid` INT(11) UNSIGNED NOT NULL COMMENT '策略ID',
  `tier_name` VARCHAR(50) DEFAULT NULL COMMENT '档位名称，如：小额、大额',
  `tier_min` DECIMAL(12,2) NOT NULL COMMENT '档位最小金额',
  `tier_max` DECIMAL(12,2) NOT NULL COMMENT '档位最大金额',
  `channel_ids` VARCHAR(500) DEFAULT NULL COMMENT '通道ID列表，逗号分隔或JSON权重配置',
  `channel_config` TEXT COMMENT '通道配置JSON，格式: [{"channel_id":1,"weight":10},{"channel_id":2,"weight":5}]',
  `sort` INT(11) DEFAULT 100 COMMENT '排序，数字越小越优先匹配',
  `status` TINYINT(1) DEFAULT 1 COMMENT '档位状态 0关闭 1开启',
  `createtime` DATETIME DEFAULT NULL,
  `updatetime` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_strategyid` (`strategyid`),
  KEY `idx_tier_range` (`tier_min`, `tier_max`),
  KEY `idx_sort` (`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COMMENT='策略金额档位表';

-- ----------------------------
-- 3. 商户策略关联表
-- ----------------------------
CREATE TABLE IF NOT EXISTS `pay_member_strategy` (
  `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `userid` INT(11) UNSIGNED NOT NULL COMMENT '商户ID',
  `productid` INT(11) UNSIGNED DEFAULT NULL COMMENT '产品ID；旧关联保留NULL，不参与产品路由',
  `strategyid` INT(11) UNSIGNED NOT NULL COMMENT '策略ID',
  `type` TINYINT(1) NOT NULL COMMENT '1:代收 2:代付',
  `status` TINYINT(1) DEFAULT 1 COMMENT '是否启用 0不启用 1启用',
  `createtime` DATETIME DEFAULT NULL,
  `updatetime` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_userid_productid_type` (`userid`, `productid`, `type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COMMENT='商户策略关联表';

-- ----------------------------
-- 4. 策略通道日志表（可选，用于调试和问题排查）
-- ----------------------------
CREATE TABLE IF NOT EXISTS `pay_strategy_log` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `userid` INT(11) UNSIGNED DEFAULT NULL COMMENT '商户ID',
  `productid` INT(11) UNSIGNED DEFAULT NULL COMMENT '产品ID',
  `out_trade_no` varchar(100) NOT NULL COMMENT '外部订单号',
  `type` TINYINT(1) DEFAULT NULL COMMENT '1:代收 2:代付',
  `amount` DECIMAL(12,2) DEFAULT NULL COMMENT '交易金额',
  `strategyid` INT(11) UNSIGNED DEFAULT NULL COMMENT '匹配到的策略ID',
  `tier_id` INT(11) UNSIGNED DEFAULT NULL COMMENT '匹配到的档位ID',
  `channel_id` INT(11) UNSIGNED DEFAULT NULL COMMENT '最终分配的通道ID',
  `match_result` VARCHAR(50) DEFAULT NULL COMMENT '匹配结果：strategy_match/tier_match/channel_found/default_fallback',
  `currency` VARCHAR(10) DEFAULT NULL COMMENT '国家货币',
  `strategy_source` VARCHAR(20) NOT NULL DEFAULT 'none' COMMENT 'product/none',
  `createtime` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_userid_type` (`userid`, `type`),
  KEY `idx_createtime` (`createtime`),
  KEY `idx_out_trade_no` (`out_trade_no`),
  KEY `idx_productid` (`productid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COMMENT='策略路由日志表';

-- ============================================
-- 预置数据
-- ============================================

-- 仅在空表首次初始化示例策略；旧数据不会被覆盖，示例 productid 为空且不参与路由。
SET @seed_strategy = (SELECT COUNT(*) = 0 FROM `pay_strategy`);
INSERT INTO `pay_strategy` (`id`, `name`, `currency`, `type`, `status`, `createtime`)
SELECT id, name, currency, type, 1, NOW() FROM (
  SELECT 1 AS id, '代收策略-PHP' AS name, 'PHP' AS currency, 1 AS type UNION ALL
  SELECT 2, '代收策略-PKR', 'PKR', 1 UNION ALL
  SELECT 3, '代收策略-BRL', 'BRL', 1 UNION ALL
  SELECT 4, '代收策略-VND', 'VND', 1 UNION ALL
  SELECT 5, '代付策略-PHP', 'PHP', 2 UNION ALL
  SELECT 6, '代付策略-PKR', 'PKR', 2 UNION ALL
  SELECT 7, '代付策略-BRL', 'BRL', 2 UNION ALL
  SELECT 8, '代付策略-VND', 'VND', 2
) AS seed WHERE @seed_strategy = 1;

-- 仅在全新空库初始化；同时核对固定 ID 的示例策略，避免关联到旧库的其他策略。
SET @seed_tier = (SELECT COUNT(*) = 0 FROM `pay_strategy_tier`);
INSERT INTO `pay_strategy_tier` (`strategyid`, `tier_name`, `tier_min`, `tier_max`, `sort`, `createtime`)
SELECT seed.strategyid, seed.tier_name, seed.tier_min, seed.tier_max, seed.sort, NOW()
FROM (
  SELECT 1 AS strategyid, 'PHP' AS currency, 1 AS type, '小额档' AS tier_name, 5.00 AS tier_min, 100.00 AS tier_max, 1 AS sort UNION ALL
  SELECT 1, 'PHP', 1, '中额档', 101.00, 4999.00, 2 UNION ALL
  SELECT 1, 'PHP', 1, '大额档', 5000.00, 15000.00, 3 UNION ALL
  SELECT 1, 'PHP', 1, '超额档', 15001.00, 50000.00, 4 UNION ALL
  SELECT 2, 'PKR', 1, '小额档', 5.00, 100.00, 1 UNION ALL
  SELECT 2, 'PKR', 1, '中额档', 101.00, 4999.00, 2 UNION ALL
  SELECT 2, 'PKR', 1, '大额档', 5000.00, 15000.00, 3 UNION ALL
  SELECT 2, 'PKR', 1, '超额档', 15001.00, 50000.00, 4 UNION ALL
  SELECT 3, 'BRL', 1, '小额档', 5.00, 100.00, 1 UNION ALL
  SELECT 3, 'BRL', 1, '中额档', 101.00, 4999.00, 2 UNION ALL
  SELECT 3, 'BRL', 1, '大额档', 5000.00, 15000.00, 3 UNION ALL
  SELECT 3, 'BRL', 1, '超额档', 15001.00, 50000.00, 4 UNION ALL
  SELECT 4, 'VND', 1, '小额档', 5.00, 100.00, 1 UNION ALL
  SELECT 4, 'VND', 1, '中额档', 101.00, 4999.00, 2 UNION ALL
  SELECT 4, 'VND', 1, '大额档', 5000.00, 15000.00, 3 UNION ALL
  SELECT 4, 'VND', 1, '超额档', 15001.00, 50000.00, 4 UNION ALL
  SELECT 5, 'PHP', 2, '小额档', 10.00, 100.00, 1 UNION ALL
  SELECT 5, 'PHP', 2, '中额档', 101.00, 4999.00, 2 UNION ALL
  SELECT 5, 'PHP', 2, '大额档', 5000.00, 15000.00, 3 UNION ALL
  SELECT 6, 'PKR', 2, '小额档', 10.00, 100.00, 1 UNION ALL
  SELECT 6, 'PKR', 2, '中额档', 101.00, 4999.00, 2 UNION ALL
  SELECT 6, 'PKR', 2, '大额档', 5000.00, 15000.00, 3 UNION ALL
  SELECT 7, 'BRL', 2, '小额档', 10.00, 100.00, 1 UNION ALL
  SELECT 7, 'BRL', 2, '中额档', 101.00, 4999.00, 2 UNION ALL
  SELECT 7, 'BRL', 2, '大额档', 5000.00, 15000.00, 3 UNION ALL
  SELECT 8, 'VND', 2, '小额档', 10.00, 100.00, 1 UNION ALL
  SELECT 8, 'VND', 2, '中额档', 101.00, 4999.00, 2 UNION ALL
  SELECT 8, 'VND', 2, '大额档', 5000.00, 15000.00, 3
) AS seed
WHERE @seed_strategy = 1 AND @seed_tier = 1
  AND EXISTS (
    SELECT 1 FROM `pay_strategy` s
    WHERE s.id = seed.strategyid AND s.currency = seed.currency AND s.type = seed.type
      AND s.name = CONCAT(IF(seed.type = 1, '代收策略-', '代付策略-'), seed.currency)
  );
