-- 2026-12-17 Portal 认证 → AMS·OA 自动登录：在已有数据库上增量升级（不删除任何业务数据）
-- 用法：mysql -u asset_oa -p asset_oa < backend/migrations/20261217_portal_sso.sql
-- 全新安装仍直接使用 backend/schema.sql + backend/seed.php --fresh

USE `asset_oa`;

-- 1) 成员表新增 Portal 账号字段（与网络准入账号一致）
ALTER TABLE `members`
  ADD COLUMN `portal_account` VARCHAR(128) NULL COMMENT 'Portal 认证账号（与网络准入账号一致，用于单点登录绑定）' AFTER `status`,
  ADD KEY `idx_members_portal` (`portal_account`);

-- 2) Portal 一次性票据表
CREATE TABLE IF NOT EXISTS `portal_tickets` (
  `ticket` VARCHAR(64) NOT NULL,
  `username` VARCHAR(128) NOT NULL COMMENT 'Portal 认证账号',
  `client_ip` VARCHAR(64) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used` TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`ticket`),
  KEY `idx_portal_tickets_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) 登录会话表
CREATE TABLE IF NOT EXISTS `sessions` (
  `session_id` VARCHAR(64) NOT NULL,
  `member_uid` VARCHAR(64) NOT NULL,
  `portal_account` VARCHAR(128) NOT NULL DEFAULT '',
  `client_ip` VARCHAR(64) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  PRIMARY KEY (`session_id`),
  KEY `idx_sessions_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) 为已有成员回填 Portal 账号（按姓名拼音示例，按实际账号改动；已有账号则跳过）
UPDATE `members` SET `portal_account` = 'zhouzijian' WHERE `name` = '周子健' AND (`portal_account` IS NULL OR `portal_account` = '');
UPDATE `members` SET `portal_account` = 'liming'     WHERE `name` = '李明'   AND (`portal_account` IS NULL OR `portal_account` = '');
UPDATE `members` SET `portal_account` = 'wangfang'   WHERE `name` = '王芳'   AND (`portal_account` IS NULL OR `portal_account` = '');
UPDATE `members` SET `portal_account` = 'zhangwei'   WHERE `name` = '张伟'   AND (`portal_account` IS NULL OR `portal_account` = '');
UPDATE `members` SET `portal_account` = 'chenchen'   WHERE `name` = '陈晨'   AND (`portal_account` IS NULL OR `portal_account` = '');
UPDATE `members` SET `portal_account` = 'zhaolei'    WHERE `name` = '赵磊'   AND (`portal_account` IS NULL OR `portal_account` = '');
UPDATE `members` SET `portal_account` = 'sunli'      WHERE `name` = '孙丽'   AND (`portal_account` IS NULL OR `portal_account` = '');
UPDATE `members` SET `portal_account` = 'liuyang'    WHERE `name` = '刘洋'   AND (`portal_account` IS NULL OR `portal_account` = '');
UPDATE `members` SET `portal_account` = 'hejing'     WHERE `name` = '何静'   AND (`portal_account` IS NULL OR `portal_account` = '');

-- 5) 成员表新增入职手机号（2026-12-17 追加）
ALTER TABLE `members`
  ADD COLUMN `phone` VARCHAR(32) NULL COMMENT '入职手机号（Portal 登录识别媒介之一）' AFTER `portal_account`,
  ADD KEY `idx_members_phone` (`phone`);

UPDATE `members` SET `phone` = '13800000001' WHERE `name` = '周子健' AND (`phone` IS NULL OR `phone` = '');
UPDATE `members` SET `phone` = '13800000002' WHERE `name` = '李明'   AND (`phone` IS NULL OR `phone` = '');
UPDATE `members` SET `phone` = '13800000003' WHERE `name` = '王芳'   AND (`phone` IS NULL OR `phone` = '');
UPDATE `members` SET `phone` = '13800000004' WHERE `name` = '张伟'   AND (`phone` IS NULL OR `phone` = '');
UPDATE `members` SET `phone` = '13800000005' WHERE `name` = '陈晨'   AND (`phone` IS NULL OR `phone` = '');
UPDATE `members` SET `phone` = '13800000006' WHERE `name` = '赵磊'   AND (`phone` IS NULL OR `phone` = '');
UPDATE `members` SET `phone` = '13800000007' WHERE `name` = '孙丽'   AND (`phone` IS NULL OR `phone` = '');
UPDATE `members` SET `phone` = '13800000008' WHERE `name` = '刘洋'   AND (`phone` IS NULL OR `phone` = '');
UPDATE `members` SET `phone` = '13800000009' WHERE `name` = '何静'   AND (`phone` IS NULL OR `phone` = '');

-- 6) Portal 票据表新增手机号
ALTER TABLE `portal_tickets`
  ADD COLUMN `phone` VARCHAR(32) NOT NULL DEFAULT '' AFTER `username`;

-- 7) 组织成员新增导出的拼音/手机号列无需额外建表，均落在 members.portal_account / members.phone
