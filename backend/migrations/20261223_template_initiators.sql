-- 2026-12-23 审批模板可发起范围（指定人员 / 部门 / 角色，空=所有人可见可发起）：在已有数据库上增量升级
-- 说明：后端 Store 首次请求时会自动检测并补齐该列，无 DDL 权限的场景可手动执行本 SQL。
ALTER TABLE `oa_templates`
  ADD COLUMN `initiators_json` LONGTEXT NULL COMMENT '可发起范围（人员/部门/角色，空=所有人）' AFTER `flow_json`;
