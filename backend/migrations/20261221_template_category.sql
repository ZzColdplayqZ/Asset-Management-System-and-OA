-- 2026-12-21 审批流程模板分类（员工发起审批对话框分类栏）：在已有数据库上增量升级（不删除任何业务数据）
-- 说明：后端 Store 首次请求时会自动检测并补齐该列，无 DDL 权限的场景可手动执行本 SQL。
ALTER TABLE `oa_templates`
  ADD COLUMN `category` VARCHAR(80) NOT NULL DEFAULT '' COMMENT '审批分类（员工发起审批对话框分类栏）' AFTER `description`;

UPDATE `oa_templates` SET `category` = '资产' WHERE `name` IN ('资产借用申请', '资产归还申请') AND (`category` IS NULL OR `category` = '');
UPDATE `oa_templates` SET `category` = '权限' WHERE `name` = '权限申请' AND (`category` IS NULL OR `category` = '');
UPDATE `oa_templates` SET `category` = '数据' WHERE `name` = '数据查询申请' AND (`category` IS NULL OR `category` = '');
