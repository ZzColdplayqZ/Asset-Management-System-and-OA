-- AMS·OA 后端数据库表结构（MySQL 5.7+ / MariaDB 10.2+，字符集 utf8mb4）
-- 导入方式：mysql -u root -p < schema.sql（详见 docs/deploy.md）

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS `asset_oa` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `asset_oa`;

-- ---------- 组织管理 ----------
DROP TABLE IF EXISTS `member_roles`;
DROP TABLE IF EXISTS `members`;
CREATE TABLE `members` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uid` VARCHAR(64) NOT NULL COMMENT '飞书 UID（业务主键）',
  `name` VARCHAR(100) NOT NULL,
  `dept` VARCHAR(100) NOT NULL DEFAULT '',
  `title` VARCHAR(120) NOT NULL DEFAULT '',
  `status` VARCHAR(20) NOT NULL DEFAULT '在职',
  `portal_account` VARCHAR(128) NULL COMMENT 'Portal 认证账号（拼音，与网络准入账号一致，用于单点登录绑定）',
  `phone` VARCHAR(128) NULL COMMENT 'Portal 网络账号密码（同名/同网络账号成员区分，登录时自动更新）',
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_members_uid` (`uid`),
  KEY `idx_members_portal` (`portal_account`),
  KEY `idx_members_phone` (`phone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `member_roles` (
  `member_id` INT UNSIGNED NOT NULL,
  `role` VARCHAR(40) NOT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`member_id`, `role`),
  KEY `idx_member_role` (`role`),
  CONSTRAINT `fk_member_roles_member` FOREIGN KEY (`member_id`) REFERENCES `members` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- OA 模板（表单 + 流程，版本化） ----------
DROP TABLE IF EXISTS `oa_template_versions`;
CREATE TABLE `oa_template_versions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `template_id` VARCHAR(64) NOT NULL,
  `version` VARCHAR(32) NOT NULL,
  `name` VARCHAR(160) NOT NULL,
  `description` VARCHAR(500) NOT NULL DEFAULT '',
  `status` VARCHAR(20) NOT NULL DEFAULT 'published',
  `fields_json` LONGTEXT NOT NULL,
  `flow_json` LONGTEXT NOT NULL,
  `published_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tpl_version` (`template_id`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `oa_templates`;
CREATE TABLE `oa_templates` (
  `id` VARCHAR(64) NOT NULL,
  `name` VARCHAR(160) NOT NULL,
  `description` VARCHAR(500) NOT NULL DEFAULT '',
  `category` VARCHAR(80) NOT NULL DEFAULT '' COMMENT '审批分类（员工发起审批对话框分类栏）',
  `version` VARCHAR(32) NOT NULL DEFAULT 'v1.0',
  `status` VARCHAR(20) NOT NULL DEFAULT 'draft' COMMENT 'draft | published | disabled',
  `fields_json` LONGTEXT NOT NULL,
  `flow_json` LONGTEXT NOT NULL,
  `initiators_json` LONGTEXT NULL COMMENT '可发起范围（人员/部门/角色，空=所有人）',
  `data_form_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '审批通过后写入的数据表单 ID',
  `data_form_fill_json` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '数据表单自动填入申请人基础信息开关 JSON（name/dept/requestId）',
  `updated_date` DATE NOT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- OA 申请单 / 审批单 ----------
DROP TABLE IF EXISTS `oa_request_logs`;
CREATE TABLE `oa_request_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` VARCHAR(64) NOT NULL,
  `log_time` VARCHAR(32) NOT NULL DEFAULT '',
  `actor` VARCHAR(100) NOT NULL DEFAULT '',
  `action` VARCHAR(255) NOT NULL DEFAULT '',
  `sort_order` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_req_logs_request` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `oa_requests`;
CREATE TABLE `oa_requests` (
  `id` VARCHAR(64) NOT NULL,
  `template_id` VARCHAR(64) NULL,
  `template_name` VARCHAR(160) NOT NULL DEFAULT '',
  `type` VARCHAR(100) NOT NULL DEFAULT '',
  `title` VARCHAR(255) NOT NULL,
  `applicant_name` VARCHAR(100) NOT NULL DEFAULT '',
  `applicant_uid` VARCHAR(64) NOT NULL DEFAULT '',
  `applicant_dept` VARCHAR(100) NOT NULL DEFAULT '',
  `summary` TEXT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending | processed',
  `result` VARCHAR(32) NULL COMMENT '已同意 | 已驳回 | NULL',
  `current_node` VARCHAR(160) NOT NULL DEFAULT '',
  `submitted_at` VARCHAR(32) NOT NULL DEFAULT '',
  `detail_json` LONGTEXT NULL COMMENT '[[label,value]]',
  `form_data_json` LONGTEXT NULL,
  `ticket_json` LONGTEXT NULL COMMENT '员工端票据展示：pill/progress/steps/meta/rejectReason 等',
  `visible_in_approvals` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=管理员「我的审批」可见，0=员工个人 OA 单',
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_requests_visible` (`visible_in_approvals`),
  KEY `idx_requests_applicant` (`applicant_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 资产管理 ----------
DROP TABLE IF EXISTS `assets`;
CREATE TABLE `assets` (
  `id` VARCHAR(64) NOT NULL COMMENT '资产编号（锁定主键）',
  `name` VARCHAR(255) NOT NULL DEFAULT '',
  `status` VARCHAR(40) NOT NULL DEFAULT '',
  `type` VARCHAR(80) NOT NULL DEFAULT '',
  `team` VARCHAR(120) NOT NULL DEFAULT '',
  `user_name` VARCHAR(120) NOT NULL DEFAULT '' COMMENT '使用人（关联组织管理成员姓名）',
  `supplier` VARCHAR(160) NOT NULL DEFAULT '',
  `cost` DECIMAL(14,2) NULL COMMENT '设备成本（元）',
  `serial` VARCHAR(160) NOT NULL DEFAULT '',
  `brand` VARCHAR(120) NOT NULL DEFAULT '',
  `model` TEXT NULL,
  `inbound` VARCHAR(32) NOT NULL DEFAULT '',
  `mac` VARCHAR(64) NOT NULL DEFAULT '',
  `note` TEXT NULL,
  `extra_json` LONGTEXT NULL COMMENT '自定义列 {key: value}',
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `asset_history`;
CREATE TABLE `asset_history` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `asset_id` VARCHAR(64) NOT NULL,
  `kind` VARCHAR(12) NOT NULL COMMENT 'modify | usage',
  `time` VARCHAR(32) NOT NULL DEFAULT '',
  `actor` VARCHAR(100) NOT NULL DEFAULT '',
  `field_label` VARCHAR(160) NOT NULL DEFAULT '',
  `before_val` TEXT NULL,
  `after_val` TEXT NULL,
  `action` VARCHAR(255) NOT NULL DEFAULT '',
  `note` TEXT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_asset_history_asset` (`asset_id`, `kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `asset_custom_fields`;
CREATE TABLE `asset_custom_fields` (
  `field_key` VARCHAR(64) NOT NULL,
  `label` VARCHAR(160) NOT NULL,
  `type` VARCHAR(20) NOT NULL DEFAULT 'text',
  `options_json` LONGTEXT NULL,
  `pos` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`field_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `asset_field_overrides`;
CREATE TABLE `asset_field_overrides` (
  `field_key` VARCHAR(64) NOT NULL,
  `label` VARCHAR(160) NOT NULL,
  `type` VARCHAR(20) NOT NULL DEFAULT 'text',
  `options_json` LONGTEXT NULL,
  PRIMARY KEY (`field_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 抄送接收记录（抄送节点到达后写入，员工端进行中保留 1 天后归入已结束） ----------
DROP TABLE IF EXISTS `oa_cc_receipts`;
CREATE TABLE `oa_cc_receipts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` VARCHAR(64) NOT NULL,
  `recipient` VARCHAR(100) NOT NULL COMMENT '抄送接收人姓名',
  `step_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '抄送节点 ID',
  `created_at` DATETIME NOT NULL COMMENT '抄送时间',
  `expire_at` DATETIME NOT NULL COMMENT '历史兼容字段（抄送时间 + 1 天，不再用于自动归档）',
  `read_at` DATETIME NULL COMMENT '管理员端已读时间',
  `comment` TEXT NULL COMMENT '管理员端抄送审批意见',
  `commented_at` DATETIME NULL COMMENT '抄送意见发表时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cc_req_recipient` (`request_id`, `recipient`),
  KEY `idx_cc_recipient` (`recipient`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 资产借用记录（截止时间字段选择存入资产借用，审批通过后自动生成） ----------
DROP TABLE IF EXISTS `asset_loan_records`;
CREATE TABLE `asset_loan_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` VARCHAR(64) NOT NULL COMMENT '来源审批单编号',
  `name` VARCHAR(100) NOT NULL DEFAULT '',
  `org` VARCHAR(120) NOT NULL DEFAULT '',
  `asset_code` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '资产编号（多个用、分隔）',
  `start_time` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '开始时间（精确到秒）',
  `deadline` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '截止时间（精确到秒）或 长期',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_asset_loan_record_request` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 权限管理记录（审批通过后由含「截止时间」字段的审批流自动生成） ----------
DROP TABLE IF EXISTS `permission_records`;
CREATE TABLE `permission_records` (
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

-- ---------- 通用配置（可见字段 / 隐藏值 / 列宽 / 可申请模板） ----------
DROP TABLE IF EXISTS `app_settings`;
CREATE TABLE `app_settings` (
  `setting_key` VARCHAR(80) NOT NULL,
  `value_json` LONGTEXT NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- OA 表单附件 ----------
DROP TABLE IF EXISTS `attachments`;
CREATE TABLE `attachments` (
  `id` VARCHAR(64) NOT NULL,
  `request_id` VARCHAR(64) NULL,
  `original_name` VARCHAR(255) NOT NULL,
  `stored_name` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(120) NOT NULL DEFAULT '',
  `size_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_attachments_request` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Portal 认证一次性票据（Portal 认证成功 → AMS 登录） ----------
DROP TABLE IF EXISTS `portal_tickets`;
CREATE TABLE `portal_tickets` (
  `ticket` VARCHAR(64) NOT NULL,
  `username` VARCHAR(128) NOT NULL COMMENT 'Portal 认证账号',
  `phone` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '入职手机号（登录页填写）',
  `client_ip` VARCHAR(64) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used` TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`ticket`),
  KEY `idx_portal_tickets_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 内网 IP 免登确认令牌（进入入口时生成，确认/拒绝后一次性失效） ----------
DROP TABLE IF EXISTS `ip_login_tokens`;
CREATE TABLE `ip_login_tokens` (
  `token` VARCHAR(64) NOT NULL,
  `portal_user` VARCHAR(128) NOT NULL COMMENT 'Portal 在线账号',
  `member_uid` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '匹配到的成员 UID（未绑定为空）',
  `client_ip` VARCHAR(64) NOT NULL,
  `next_url` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used` TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`token`),
  KEY `idx_ip_login_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 登录会话 ----------
DROP TABLE IF EXISTS `sessions`;
CREATE TABLE `sessions` (
  `session_id` VARCHAR(64) NOT NULL,
  `member_uid` VARCHAR(64) NOT NULL,
  `portal_account` VARCHAR(128) NOT NULL DEFAULT '',
  `client_ip` VARCHAR(64) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  PRIMARY KEY (`session_id`),
  KEY `idx_sessions_expires` (`expires_at`),
  KEY `idx_sessions_client_ip` (`client_ip`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
