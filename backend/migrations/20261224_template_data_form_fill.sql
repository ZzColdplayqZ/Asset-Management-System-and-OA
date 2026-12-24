-- v1.40：审批模板可选择审批通过写入数据表单时是否自动填入申请人基础信息（姓名 / 组织 / 审批单号）
ALTER TABLE oa_templates
  ADD COLUMN data_form_fill_json VARCHAR(255) NOT NULL DEFAULT ''
  COMMENT '数据表单自动填入申请人基础信息开关 JSON（name/dept/requestId）'
  AFTER data_form_id;
