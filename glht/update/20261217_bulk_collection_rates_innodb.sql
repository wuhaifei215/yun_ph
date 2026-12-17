-- 在应用数据库中执行。仅转换产品和商户费率两张配置表的存储引擎。
-- 已是 InnoDB 的表会跳过，避免重复重建。
SET @fee_engine_sql = IF(
    EXISTS (SELECT 1 FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_product' AND ENGINE <> 'InnoDB'),
    'ALTER TABLE pay_product ENGINE=InnoDB',
    'DO 0'
);
PREPARE fee_engine_stmt FROM @fee_engine_sql;
EXECUTE fee_engine_stmt;
DEALLOCATE PREPARE fee_engine_stmt;

SET @fee_engine_sql = IF(
    EXISTS (SELECT 1 FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pay_userrate' AND ENGINE <> 'InnoDB'),
    'ALTER TABLE pay_userrate ENGINE=InnoDB',
    'DO 0'
);
PREPARE fee_engine_stmt FROM @fee_engine_sql;
EXECUTE fee_engine_stmt;
DEALLOCATE PREPARE fee_engine_stmt;
