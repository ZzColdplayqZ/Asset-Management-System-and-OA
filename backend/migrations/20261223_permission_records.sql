-- 权限管理记录表：审批流含「截止时间」字段且最终审批通过后写入一条记录
CREATE TABLE IF NOT EXISTS `permission_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` VARCHAR(64) NOT NULL COMMENT '来源审批单编号',
  `name` VARCHAR(100) NOT NULL DEFAULT '',
  `org` VARCHAR(120) NOT NULL DEFAULT '',
  `permission_type` VARCHAR(160) NOT NULL DEFAULT '',
  `start_time` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '开始时间（精确到秒）',
  `deadline` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '截止时间（精确到秒）或 长期',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_permission_record_request` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
