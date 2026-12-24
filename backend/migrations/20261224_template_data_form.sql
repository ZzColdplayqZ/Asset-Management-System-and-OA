-- v1.38：审批模板新增目标数据表单字段（审批最终通过后按字段映射写入数据表单）
-- 数据表单本身保存在 app_settings 的 data_forms 键中，无需单独建表。
ALTER TABLE `oa_templates`
  ADD COLUMN `data_form_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '审批通过后写入的数据表单 ID' AFTER `initiators_json`;
