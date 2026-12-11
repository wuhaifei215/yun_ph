CREATE TABLE IF NOT EXISTS `pay_merchant_dormancy_log` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `merchant_id` int unsigned NOT NULL,
    `cutoff_at` int unsigned NOT NULL,
    `last_login_at` int unsigned NOT NULL,
    `created_at` int unsigned NOT NULL,
    `actions` varchar(255) NOT NULL,
    `collection_products_closed` int unsigned NOT NULL,
    `payout_products_closed` int unsigned NOT NULL,
    PRIMARY KEY (`id`),
    KEY `merchant_created_at` (`merchant_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
