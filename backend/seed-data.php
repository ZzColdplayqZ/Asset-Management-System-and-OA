<?php
/**
 * AMS·OA 初始演示数据（与 prototype 原型内容一致）。
 * 由 seed.php 写入 MySQL；修改业务数据后请直接通过前端/API 维护，不再依赖本文件。
 */

return array(
    'members' => array(
        array('name' => '周子健', 'uid' => 'ou_7f3c2b9e8a41', 'dept' => '研发中心', 'title' => '前端工程师', 'roles' => array('员工', '管理员'), 'portalAccount' => 'zhouzijian', 'phone' => '13800000001', 'status' => '在职'),
        array('name' => '李明', 'uid' => 'ou_2a91c4d7b3e0', 'dept' => '研发中心', 'title' => '部门负责人', 'roles' => array('员工'), 'portalAccount' => 'liming', 'phone' => '13800000002', 'status' => '在职'),
        array('name' => '王芳', 'uid' => 'ou_5c83e1f6a2d9', 'dept' => '行政部', 'title' => '资产管理员', 'roles' => array('员工', '管理员'), 'portalAccount' => 'wangfang', 'phone' => '13800000003', 'status' => '在职'),
        array('name' => '张伟', 'uid' => 'ou_9e17b5a0c6f2', 'dept' => '运维部', 'title' => '运维工程师', 'roles' => array('员工'), 'portalAccount' => 'zhangwei', 'phone' => '13800000004', 'status' => '在职'),
        array('name' => '陈晨', 'uid' => 'ou_3d44f8c1e7a6', 'dept' => '测试中心', 'title' => '测试工程师', 'roles' => array('员工'), 'portalAccount' => 'chenchen', 'phone' => '13800000005', 'status' => '在职'),
        array('name' => '赵磊', 'uid' => 'ou_6b20a9d3f5c8', 'dept' => '数据平台部', 'title' => '数据工程师', 'roles' => array('员工'), 'portalAccount' => 'zhaolei', 'phone' => '13800000006', 'status' => '在职'),
        array('name' => '孙丽', 'uid' => 'ou_8f61c2e4b9d7', 'dept' => '行政部', 'title' => '行政专员', 'roles' => array('员工'), 'portalAccount' => 'sunli', 'phone' => '13800000007', 'status' => '离职'),
        array('name' => '刘洋', 'uid' => 'ou_1a95d7b3e2c4', 'dept' => '研发中心', 'title' => '后端工程师', 'roles' => array('员工'), 'portalAccount' => 'liuyang', 'phone' => '13800000008', 'status' => '在职'),
        array('name' => '何静', 'uid' => 'ou_4c38f1e9a6b2', 'dept' => '审计部', 'title' => '审计专员', 'roles' => array('员工'), 'portalAccount' => 'hejing', 'phone' => '13800000009', 'status' => '在职'),
    ),

    'templates' => array(
        array(
            'id' => 'tpl-asset-borrow', 'name' => '资产借用申请', 'desc' => '笔记本、测试机等设备的借用与归还', 'category' => '资产', 'version' => 'v2.3', 'status' => 'published', 'updated' => '2026-12-08',
            'fields' => array(
                array('name' => '借用原因', 'type' => '多行文本', 'required' => true),
                array('name' => '关联资产编号', 'type' => '资产选择', 'required' => true, 'multi' => true, 'statuses' => array('使用中', '借出', '在库', '维修中', '已报废')),
                array('name' => '预计归还日期', 'type' => '日期', 'required' => true),
                array('name' => '借用部门', 'type' => '部门', 'required' => false),
                array('name' => '设备照片', 'type' => '图片', 'required' => false),
                array('name' => '附件 / 凭证', 'type' => '附件', 'required' => false),
            ),
            'flow' => array('nodes' => array(
                array('id' => 'ab-1', 'type' => 'approval', 'title' => '部门负责人审批', 'approverType' => 'deptLeader', 'approvers' => array(), 'mode' => 'or'),
                array('id' => 'ab-2', 'type' => 'condition', 'title' => '按申请说明分支', 'branches' => array(
                    array('id' => 'ab-2-a', 'label' => '申请说明包含「长期」', 'field' => 'subject', 'op' => 'contains', 'value' => '长期', 'isDefault' => false, 'nodes' => array(
                        array('id' => 'ab-2-a-1', 'type' => 'approval', 'title' => '财务负责人审批', 'approverType' => 'members', 'approvers' => array('王芳', '周子健'), 'mode' => 'all'),
                    )),
                    array('id' => 'ab-2-b', 'label' => '其他情况', 'isDefault' => true, 'nodes' => array()),
                )),
                array('id' => 'ab-op', 'type' => 'assetOp', 'title' => '资产操作'),
                array('id' => 'ab-3', 'type' => 'handle', 'title' => '资产管理员执行', 'assignee' => '资产管理员'),
                array('id' => 'ab-4', 'type' => 'cc', 'title' => '抄送', 'recipients' => '申请人、部门负责人'),
            )),
        ),
        array(
            'id' => 'tpl-asset-return', 'name' => '资产归还申请', 'desc' => '预约归还设备并完成验收', 'category' => '资产', 'version' => 'v1.4', 'status' => 'published', 'updated' => '2026-11-26',
            'fields' => array(
                array('name' => '关联资产编号', 'type' => '资产选择', 'required' => true, 'multi' => true, 'statuses' => array('在库', '使用中', '借出', '维修中', '已报废')),
                array('name' => '归还日期', 'type' => '日期', 'required' => true),
                array('name' => '设备状况说明', 'type' => '多行文本', 'required' => false),
                array('name' => '现场照片', 'type' => '图片', 'required' => false),
                array('name' => '验收单附件', 'type' => '附件', 'required' => false),
            ),
            'flow' => array('nodes' => array(
                array('id' => 'ar-1', 'type' => 'approval', 'title' => '部门负责人审批', 'approverType' => 'deptLeader', 'approvers' => array(), 'mode' => 'or'),
                array('id' => 'ar-op', 'type' => 'assetOp', 'title' => '资产操作'),
                array('id' => 'ar-2', 'type' => 'handle', 'title' => '归还验收', 'assignee' => '资产管理员'),
                array('id' => 'ar-3', 'type' => 'cc', 'title' => '抄送', 'recipients' => '申请人、部门负责人'),
            )),
        ),
        array(
            'id' => 'tpl-permission', 'name' => '权限申请', 'desc' => '软件、门禁、Windows 域权限开通与回收', 'category' => '权限', 'version' => 'v3.2', 'status' => 'published', 'updated' => '2026-12-23',
            'fields' => array(
                array('name' => '权限类型', 'type' => '单选', 'required' => true, 'options' => array('软件权限', '门禁权限', 'Windows 域权限')),
                array('name' => '目标系统 / 区域', 'type' => '单行文本', 'required' => true),
                array('name' => '申请理由', 'type' => '多行文本', 'required' => true),
                array('name' => '截止时间', 'type' => '截止时间', 'required' => true),
                array('name' => '证明材料', 'type' => '图片', 'required' => false),
                array('name' => '附件', 'type' => '附件', 'required' => false),
            ),
            'flow' => array('nodes' => array(
                array('id' => 'pm-1', 'type' => 'approval', 'title' => '部门负责人审批', 'approverType' => 'deptLeader', 'approvers' => array(), 'mode' => 'or'),
                array('id' => 'pm-2', 'type' => 'condition', 'title' => '按申请内容分支', 'branches' => array(
                    array('id' => 'pm-2-a', 'label' => '涉及门禁权限', 'field' => 'subject', 'op' => 'contains', 'value' => '门禁', 'isDefault' => false, 'nodes' => array(
                        array('id' => 'pm-2-a-1', 'type' => 'handle', 'title' => '执行开通', 'assignee' => '系统管理员'),
                    )),
                    array('id' => 'pm-2-b', 'label' => '其他权限', 'isDefault' => true, 'nodes' => array(
                        array('id' => 'pm-2-b-1', 'type' => 'approval', 'title' => '系统管理员审批', 'approverType' => 'role', 'roleValue' => '管理员', 'approvers' => array(), 'mode' => 'seq'),
                    )),
                )),
                array('id' => 'pm-3', 'type' => 'cc', 'title' => '抄送', 'recipients' => '申请人、系统管理员'),
            )),
        ),
        array(
            'id' => 'tpl-data-query', 'name' => '数据查询申请', 'desc' => '门禁数据、监控等敏感数据的脱敏查询', 'category' => '数据', 'version' => 'v1.2', 'status' => 'draft', 'updated' => '2026-12-12',
            'fields' => array(
                array('name' => '查询范围', 'type' => '单行文本', 'required' => true),
                array('name' => '查询用途', 'type' => '多行文本', 'required' => true),
                array('name' => '有效期', 'type' => '日期范围', 'required' => true),
                array('name' => '审批级别', 'type' => '单选', 'required' => true, 'options' => array('普通查询', '敏感查询')),
                array('name' => '附件', 'type' => '附件', 'required' => false),
            ),
            'flow' => array('nodes' => array(
                array('id' => 'dq-1', 'type' => 'approval', 'title' => '部门负责人审批', 'approverType' => 'deptLeader', 'approvers' => array(), 'mode' => 'or'),
                array('id' => 'dq-2', 'type' => 'approval', 'title' => '数据负责人审批', 'approverType' => 'members', 'approvers' => array('赵磊', '何静'), 'mode' => 'all'),
                array('id' => 'dq-3', 'type' => 'condition', 'title' => '按查询内容分支', 'branches' => array(
                    array('id' => 'dq-3-a', 'label' => '涉及监控数据', 'field' => 'subject', 'op' => 'contains', 'value' => '监控', 'isDefault' => false, 'nodes' => array(
                        array('id' => 'dq-3-a-1', 'type' => 'approval', 'title' => '审计负责人复核', 'approverType' => 'role', 'roleValue' => '管理员', 'approvers' => array(), 'mode' => 'seq'),
                    )),
                    array('id' => 'dq-3-b', 'label' => '其他情况', 'isDefault' => true, 'nodes' => array()),
                )),
                array('id' => 'dq-4', 'type' => 'handle', 'title' => '数据脱敏交付', 'assignee' => '数据负责人'),
                array('id' => 'dq-5', 'type' => 'cc', 'title' => '抄送', 'recipients' => '申请人、审计员'),
            )),
        ),
    ),

    'approvals' => array(
        array(
            'id' => 'AP-20261215-003', 'type' => '权限申请', 'title' => '门禁权限申请 · 研发区门禁', 'applicant' => '陈晨', 'dept' => '测试中心',
            'submitted' => '2026-12-15 09:12', 'node' => '负责人审批', 'status' => 'pending', 'urgent' => true,
            'summary' => '申请研发区门禁权限，有效期至 2027-03-15，用于测试设备调试。',
            'detail' => array(
                array('权限类型', '门禁权限'), array('目标区域', '研发区 3F 门禁'), array('授权期限', '2026-12-15 至 2027-03-15'), array('申请理由', '测试设备调试与现场验证'),
            ),
            'history' => array(array('2026-12-15 09:12', '陈晨', '提交申请')),
        ),
        array(
            'id' => 'AP-20261215-002', 'type' => '资产归还', 'title' => '资产归还验收 · 便携投影仪', 'applicant' => '赵磊', 'dept' => '数据平台部',
            'submitted' => '2026-12-15 08:40', 'node' => '归还验收', 'status' => 'pending', 'urgent' => false,
            'summary' => '项目路演结束，申请归还便携投影仪（AMS-PR-0015），预约今日上午验收。',
            'detail' => array(
                array('关联资产', 'AMS-PR-0015 · 便携投影仪'), array('归还日期', '2026-12-15'), array('设备状况', '外观完好，配件齐全'), array('验收人', '系统管理员（周子健）'),
            ),
            'history' => array(array('2026-12-15 08:40', '赵磊', '提交归还申请'), array('2026-12-15 08:52', '李明', '负责人审批通过')),
        ),
        array(
            'id' => 'AP-20261214-011', 'type' => '数据查询', 'title' => '数据查询申请 · 上周访客通行记录', 'applicant' => '何静', 'dept' => '审计部',
            'submitted' => '2026-12-14 16:25', 'node' => '负责人审批', 'status' => 'pending', 'urgent' => false,
            'summary' => '审计抽样需要查询 12-08 至 12-12 访客通行记录，用途为内控审计，需脱敏交付。',
            'detail' => array(
                array('查询范围', '访客通行记录（2026-12-08 至 2026-12-12）'), array('查询用途', '内控审计抽样'), array('有效期', '2026-12-15 至 2026-12-22'), array('交付方式', '脱敏结果 + 审计留痕'),
            ),
            'history' => array(array('2026-12-14 16:25', '何静', '提交申请'), array('2026-12-14 17:10', '王芳', '部门负责人加签同意')),
        ),
        array(
            'id' => 'AP-20261213-007', 'type' => '资产借用', 'title' => '资产借用申请 · ThinkPad T14 备用机', 'applicant' => '刘洋', 'dept' => '研发中心',
            'submitted' => '2026-12-13 10:05', 'node' => '负责人审批', 'status' => 'processed', 'result' => '已同意',
            'summary' => '临时项目需要借用 ThinkPad T14 备用机 14 天，用于接口联调。',
            'detail' => array(
                array('关联资产', 'AMS-LT-0061 备用机'), array('借用期限', '2026-12-13 至 2026-12-27'), array('借用原因', '项目接口联调'), array('审批人', '周子健'),
            ),
            'history' => array(array('2026-12-13 10:05', '刘洋', '提交申请'), array('2026-12-13 11:20', '周子健', '审批同意')),
        ),
        array(
            'id' => 'AP-20261212-005', 'type' => '资产报废', 'title' => '资产报废申请 · ThinkPad T14 Gen 4', 'applicant' => '张伟', 'dept' => '运维部',
            'submitted' => '2026-12-12 15:10', 'node' => '资产管理员审批', 'status' => 'processed', 'result' => '已同意',
            'summary' => '该设备主板损坏无法修复，申请走报废处置流程。',
            'detail' => array(
                array('关联资产', 'AMS-LT-0061'), array('报废原因', '主板损坏，维修成本过高'), array('处置方式', '数据擦除后报废'), array('审批人', '周子健'),
            ),
            'history' => array(array('2026-12-12 15:10', '张伟', '提交报废申请'), array('2026-12-12 16:02', '周子健', '审批同意')),
        ),
    ),

    'tickets' => array(
        array(
            'id' => 'OA-20261215-0007', 'type' => '资产借用', 'title' => '资产借用申请 · iPad Pro 测试机', 'applicant' => '周子健', 'applicantUid' => 'ou_7f3c2b9e8a41', 'dept' => '研发中心',
            'submitted' => '2026-12-14 10:22', 'status' => 'pending', 'result' => null, 'currentNode' => '负责人审批',
            'summary' => '项目演示借用 iPad Pro 测试机 7 天。',
            'detail' => array(array('关联资产', 'AMS-TS-0007'), array('借用期限', '2026-12-14 至 2026-12-21')),
            'history' => array(array('2026-12-14 10:22', '周子健', '提交申请'), array('2026-12-14 10:40', '李明', '负责人审批通过')),
            'ticket' => array(
                'updatedText' => '更新于 12-15 09:05', 'ticketStatus' => 'active', 'pill' => '审批中', 'pillClass' => 'pill-accent',
                'progress' => array('prefix' => '当前节点：', 'node' => '负责人审批', 'accent' => false, 'suffix' => ' · 进度 2 / 4'),
                'steps' => array(
                    array('name' => '提交申请', 'state' => 'done', 'time' => '12-14 10:22'),
                    array('name' => '负责人审批', 'state' => 'current', 'time' => '待 李明 处理', 'stateTag' => '进行中'),
                    array('name' => '资产执行', 'state' => 'todo', 'time' => '待处理'),
                    array('name' => '归档完成', 'state' => 'todo', 'time' => '待处理'),
                ),
                'meta' => array(array('申请人', '周子健'), array('审批人', '李明 · 部门负责人'), array('提交时间', '2026-12-14 10:22'), array('预计归还', '2026-12-21')),
                'rejectReason' => null,
            ),
        ),
        array(
            'id' => 'OA-20261212-0031', 'type' => '权限申请', 'title' => '门禁权限申请 · 研发区门禁', 'applicant' => '周子健', 'applicantUid' => 'ou_7f3c2b9e8a41', 'dept' => '研发中心',
            'submitted' => '2026-12-12 14:08', 'status' => 'pending', 'result' => null, 'currentNode' => '执行开通',
            'summary' => '申请研发区门禁权限，有效期至 2027-03-15。',
            'detail' => array(array('权限类型', '门禁权限'), array('授权期限', '2026-12-15 至 2027-03-15')),
            'history' => array(array('2026-12-12 14:08', '周子健', '提交申请'), array('2026-12-12 16:40', '李明', '负责人审批通过')),
            'ticket' => array(
                'updatedText' => '更新于 12-15 09:05', 'ticketStatus' => 'active', 'pill' => '待执行', 'pillClass' => 'pill-ok',
                'progress' => array('prefix' => '当前节点：', 'node' => '执行开通', 'accent' => true, 'suffix' => ' · 进度 3 / 4'),
                'steps' => array(
                    array('name' => '提交申请', 'state' => 'done', 'time' => '12-12 14:08'),
                    array('name' => '负责人审批', 'state' => 'done', 'time' => '12-12 16:40'),
                    array('name' => '执行开通', 'state' => 'current', 'time' => '系统管理员处理', 'stateTag' => '进行中'),
                    array('name' => '归档完成', 'state' => 'todo', 'time' => '待处理'),
                ),
                'meta' => array(array('申请人', '周子健'), array('审批人', '李明 · 部门负责人'), array('执行人', '系统管理员'), array('授权期限', '2026-12-15 至 2027-03-15')),
                'rejectReason' => null,
            ),
        ),
        array(
            'id' => 'OA-20261128-0012', 'type' => '资产归还', 'title' => '资产归还申请 · 便携投影仪', 'applicant' => '周子健', 'applicantUid' => 'ou_7f3c2b9e8a41', 'dept' => '研发中心',
            'submitted' => '2026-11-28 09:15', 'status' => 'processed', 'result' => '已同意', 'currentNode' => '归档完成',
            'summary' => '归还便携投影仪 AMS-PR-0015，预约验收。',
            'detail' => array(array('关联资产', 'AMS-PR-0015'), array('归还日期', '2026-12-01')),
            'history' => array(array('2026-11-28 09:15', '周子健', '提交申请'), array('2026-11-28 11:02', '李明', '负责人审批通过'), array('2026-12-01 10:48', '王芳', '归还验收通过'), array('2026-12-01 11:30', '系统', '归档完成')),
            'ticket' => array(
                'updatedText' => '完成于 12-01 11:30', 'ticketStatus' => 'ended', 'pill' => '已完成', 'pillClass' => 'pill-done',
                'progress' => array('plain' => '归还验收通过 · 进度 4 / 4'),
                'steps' => array(
                    array('name' => '提交申请', 'state' => 'done', 'time' => '11-28 09:15'),
                    array('name' => '负责人审批', 'state' => 'done', 'time' => '11-28 11:02'),
                    array('name' => '归还验收', 'state' => 'done', 'time' => '12-01 10:48'),
                    array('name' => '归档完成', 'state' => 'done', 'time' => '12-01 11:30'),
                ),
                'meta' => array(array('申请人', '周子健'), array('验收人', '王芳 · 资产管理员'), array('关联资产', 'AMS-PR-0015'), array('完成时间', '2026-12-01 11:30')),
                'rejectReason' => null,
            ),
        ),
        array(
            'id' => 'OA-20261209-0004', 'type' => '数据查询', 'title' => '数据查询申请 · 上周门禁通行记录', 'applicant' => '周子健', 'applicantUid' => 'ou_7f3c2b9e8a41', 'dept' => '研发中心',
            'submitted' => '2026-12-09 13:40', 'status' => 'processed', 'result' => '已驳回', 'currentNode' => '负责人审批',
            'summary' => '查询上周门禁通行记录用于项目复盘。',
            'detail' => array(array('查询范围', '上周门禁通行记录'), array('查询用途', '项目复盘')),
            'history' => array(array('2026-12-09 13:40', '周子健', '提交申请'), array('2026-12-09 16:20', '李明', '审批驳回：查询范围过大')),
            'ticket' => array(
                'updatedText' => '驳回于 12-09 16:20', 'ticketStatus' => 'ended', 'pill' => '已驳回', 'pillClass' => 'pill-dashed',
                'progress' => array('prefix' => '当前节点：', 'node' => '负责人审批 · 已驳回', 'accent' => true, 'suffix' => ' · 可修改后重提'),
                'steps' => array(
                    array('name' => '提交申请', 'state' => 'done', 'time' => '12-09 13:40'),
                    array('name' => '负责人审批 · 已驳回', 'state' => 'rejected', 'time' => '12-09 16:20'),
                    array('name' => '数据交付', 'state' => 'todo', 'time' => '未到达'),
                    array('name' => '归档完成', 'state' => 'todo', 'time' => '未到达'),
                ),
                'meta' => array(array('申请人', '周子健'), array('审批人', '李明 · 部门负责人'), array('提交时间', '2026-12-09 13:40'), array('操作', '修改后重提')),
                'rejectReason' => '查询范围过大，请补充具体用途与有效期后重新提交。',
            ),
        ),
    ),

    'assets' => array(
        array('id' => 'AMS-LT-0042', 'name' => 'ThinkPad X1 Carbon Gen 12', 'status' => '使用中', 'type' => '笔记本', 'team' => '研发中心', 'user' => '周子健', 'supplier' => '联想', 'cost' => '¥12,800', 'serial' => 'PF4X2K9Q', 'brand' => 'Lenovo', 'model' => 'i7-1365U / 32GB / 1TB SSD', 'inbound' => '2026-10-28', 'mac' => '8C:16:45:A1:2F:7B', 'note' => '已安装开发环境，工位 3F-B12',
            'modifyHistory' => array(
                array('time' => '2026-10-28 09:15', 'by' => '王芳', 'field' => '入库时间', 'before' => '—', 'after' => '2026-10-28'),
                array('time' => '2026-11-02 10:05', 'by' => '王芳', 'field' => '使用状态', 'before' => '在库', 'after' => '使用中'),
                array('time' => '2026-11-02 10:05', 'by' => '王芳', 'field' => '使用人', 'before' => '—', 'after' => '周子健'),
            ),
            'usageHistory' => array(array('time' => '2026-11-02 10:20', 'by' => '周子健', 'action' => '领用', 'note' => '笔记本，工位 3F-B12'))),
        array('id' => 'AMS-MN-0118', 'name' => 'Dell U2723QE 27 英寸显示器', 'status' => '使用中', 'type' => '显示器', 'team' => '研发中心', 'user' => '周子健', 'supplier' => '戴尔', 'cost' => '¥3,299', 'serial' => 'CN0H7F2-74261-3A8L', 'brand' => 'Dell', 'model' => '27 英寸 4K IPS / USB-C 90W', 'inbound' => '2026-09-12', 'mac' => '—', 'note' => '工位 3F-B12',
            'modifyHistory' => array(),
            'usageHistory' => array(array('time' => '2026-09-15 11:00', 'by' => '周子健', 'action' => '领用', 'note' => '显示器，工位 3F-B12'))),
        array('id' => 'AMS-TS-0007', 'name' => 'iPad Pro 11 英寸 · 测试机', 'status' => '借出', 'type' => '测试机', 'team' => '研发中心', 'user' => '周子健', 'supplier' => '苹果', 'cost' => '¥8,999', 'serial' => 'DMPX3K9LQ1GC', 'brand' => 'Apple', 'model' => 'M4 / 256GB / Wi-Fi', 'inbound' => '2026-08-20', 'mac' => 'A4:83:E7:5C:11:D9', 'note' => '项目演示借用，预计 2026-12-20 归还',
            'modifyHistory' => array(
                array('time' => '2026-12-06 14:20', 'by' => '王芳', 'field' => '使用状态', 'before' => '在库', 'after' => '借出'),
                array('time' => '2026-12-06 14:20', 'by' => '王芳', 'field' => '使用人', 'before' => '—', 'after' => '周子健'),
            ),
            'usageHistory' => array(array('time' => '2026-12-06 15:10', 'by' => '周子健', 'action' => '借用', 'note' => '项目演示借用，预计 2026-12-20 归还'))),
        array('id' => 'AMS-LT-0087', 'name' => 'MacBook Pro 14 · M3', 'status' => '在库', 'type' => '笔记本', 'team' => '研发中心', 'user' => '—', 'supplier' => '苹果', 'cost' => '¥16,999', 'serial' => 'C02XK1L2MD6T', 'brand' => 'Apple', 'model' => 'M3 Pro / 18GB / 512GB', 'inbound' => '2026-11-18', 'mac' => 'A4:83:E7:5C:11:D9', 'note' => '库房 A-01，未领用',
            'modifyHistory' => array(), 'usageHistory' => array()),
        array('id' => 'AMS-BD-0023', 'name' => '研发区门禁卡', 'status' => '在库', 'type' => '门禁卡', 'team' => '行政部', 'user' => '—', 'supplier' => '定制', 'cost' => '¥15', 'serial' => 'BD-2026-0023', 'brand' => '自定义', 'model' => '13.56MHz IC 卡 / 空白卡', 'inbound' => '2026-08-05', 'mac' => '—', 'note' => '库房 B-02，备用 8 张',
            'modifyHistory' => array(), 'usageHistory' => array()),
        array('id' => 'AMS-TS-0011', 'name' => 'Android 测试机 · Pixel 8', 'status' => '在库', 'type' => '测试机', 'team' => '测试中心', 'user' => '—', 'supplier' => '谷歌', 'cost' => '¥5,499', 'serial' => '25041FDEE00123', 'brand' => 'Google', 'model' => '8GB / 128GB / Android 15', 'inbound' => '2026-11-20', 'mac' => '3C:28:6D:0B:9E:41', 'note' => '库房 A-02',
            'modifyHistory' => array(), 'usageHistory' => array()),
        array('id' => 'AMS-WS-0210', 'name' => '戴尔 Precision 3680 工作站', 'status' => '使用中', 'type' => '工作站', 'team' => '数据平台部', 'user' => '李明', 'supplier' => '戴尔', 'cost' => '¥21,500', 'serial' => 'DLP3680X2209', 'brand' => 'Dell', 'model' => 'i9-14900K / 64GB / 2TB', 'inbound' => '2026-07-15', 'mac' => '10:FF:E0:44:7A:02', 'note' => '数据建模与渲染',
            'modifyHistory' => array(),
            'usageHistory' => array(array('time' => '2026-07-20 14:00', 'by' => '李明', 'action' => '领用', 'note' => '数据建模与渲染'))),
        array('id' => 'AMS-PR-0015', 'name' => '便携投影仪', 'status' => '在库', 'type' => '投影仪', 'team' => '行政部', 'user' => '—', 'supplier' => '明基', 'cost' => '¥4,299', 'serial' => 'BQPROJ0015C', 'brand' => 'BenQ', 'model' => '1080P / 3000 流明', 'inbound' => '2026-05-09', 'mac' => '—', 'note' => '2026-12-01 已验收归还',
            'modifyHistory' => array(),
            'usageHistory' => array(
                array('time' => '2026-05-20 09:30', 'by' => '赵磊', 'action' => '借用', 'note' => '项目路演使用'),
                array('time' => '2026-12-01 10:48', 'by' => '王芳', 'action' => '归还验收', 'note' => '验收通过，回库房 A-01'),
            )),
        array('id' => 'AMS-NW-0033', 'name' => '华三 S5130S 交换机', 'status' => '维修中', 'type' => '网络设备', 'team' => '运维部', 'user' => '张伟', 'supplier' => '华三', 'cost' => '¥2,750', 'serial' => '210235A3X2H192000512', 'brand' => 'H3C', 'model' => '24 口千兆 / 二层网管', 'inbound' => '2026-06-21', 'mac' => '00:23:89:1A:44:C5', 'note' => '部分端口故障，送修中',
            'modifyHistory' => array(
                array('time' => '2026-12-10 09:40', 'by' => '张伟', 'field' => '使用状态', 'before' => '使用中', 'after' => '维修中'),
                array('time' => '2026-12-10 09:40', 'by' => '张伟', 'field' => '备注', 'before' => '正常使用', 'after' => '部分端口故障，送修中'),
            ),
            'usageHistory' => array()),
        array('id' => 'AMS-LT-0061', 'name' => 'ThinkPad T14 Gen 4', 'status' => '已报废', 'type' => '笔记本', 'team' => '研发中心', 'user' => '—', 'supplier' => '联想', 'cost' => '¥8,600', 'serial' => 'PF3T9M2L', 'brand' => 'Lenovo', 'model' => 'i5-1340P / 16GB / 512GB', 'inbound' => '2024-03-18', 'mac' => '54:E1:AD:22:6B:F0', 'note' => '主板损坏，已走报废流程',
            'modifyHistory' => array(array('time' => '2026-12-12 16:05', 'by' => '张伟', 'field' => '使用状态', 'before' => '维修中', 'after' => '已报废')),
            'usageHistory' => array()),
    ),

    'config' => array(
        'customFields' => array(),
        'fieldOverrides' => array(),
        'visibleFields' => array('id', 'status', 'type', 'team', 'user', 'serial', 'brand', 'model', 'inbound', 'note'),
        'hiddenValues' => array(),
        'colWidths' => array(),
        'oaTemplates' => array('资产借用申请', '资产归还申请'),
    ),
);
