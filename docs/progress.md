# 交接文档 · AMS·OA 原型开发进度

> 用途：对话上下文交接（配合 `/summarize` 或新建会话使用）。新会话请先 `@docs/progress.md` 再继续工作。
> 最后更新：2026-12-16

---

## 1. 项目与仓库

- 仓库：`https://github.com/ZzColdplayqZ/Asset-Management-System-and-OA`（`main` 分支）
- 本地目录：`C:\Users\周子健\CodeBuddy\20260911141708\Asset-Management-System-and-OA`
- 已推送提交：
  - `bfb9fde` docs: interactive system flow & roadmap page（`docs/index.html`，GitHub Pages `/docs` 已发布）
  - `677c443` docs: Feishu login/UID identity + highly customizable OA workflow
  - `d73feea` docs: first-login admin bootstrap + local RBAC
  - `d390429` feat(prototype): add employee home, asset search, and admin console prototypes（3 个原型页面首次提交）
- 本地预览：在 `prototype/` 目录运行 `python -m http.server 8765`，访问 `http://127.0.0.1:8765/{index,assets,admin}.html`
- 环境：Git Bash 下 Python 用 `/c/Users/周子健/AppData/Local/Programs/Python/Python311/python.exe`；Chrome 用 `C:/Program Files/Google/Chrome/Application/chrome.exe`（Playwright `executablePath`）

## 1.1 部署约定

- 内网服务器：`192.168.1.86`（宝塔面板，Nginx 站点名 `192.168.1.87`，根目录 `/www/wwwroot/192.168.1.87`，监听 `18082`）；公网入口：阿里云 `121.40.174.152`（frps 7000/18082）
- 访问链路：公网 `http://121.40.174.152:18082` → frps → frpc（`[asset-oa]` 18082→18082）→ 内网 Nginx → 静态页面 + `/backend/index.php`
- 更新方式：Git 部署（服务器上 `git pull`），配置文件见 `docs/deploy.md`、`deploy/`（`deploy-backend.sh` 后端初始化、`nginx/asset-oa.conf` 等价参考配置）
- 访问：`http://121.40.174.152:18082/prototype/{index,assets,admin}.html`、`http://121.40.174.152:18082/docs/`、`http://121.40.174.152:18082/backend/index.php?action=health`
- 访问前提（如外网打不开）：入口机安全组放行 TCP 18082、ufw `allow 18082/tcp`、内网宝塔防火墙放行 18082

## 2. 已确认的产品决策（务必遵守，后续同步进真实系统）

- **登录与身份**：飞书 OAuth 2.0 曾作为首选方案，但因涉及组织过多已标记**不可行**（2026-12-17）。现采用 **H3C Portal 认证 → AMS·OA 自动登录**：改造 Portal 成功页，认证成功后用 Portal 账号换一次性票据（`auth.portal_ticket` → `auth.portal_login`），后端核验票据 + 设备在线表 + `members.portal_account` 绑定后建立 `ams_session` 会话。用户唯一标识 = **飞书用户 UID**（`open_id`，本地演示 `ou_...`）；UID 统一口径待定，全系统需一致。
- **管理员判定**：**首次登录引导**（系统无超级管理员时首位飞书登录用户被引导创建，完成后入口关闭）+ **本地 RBAC**（唯一判定依据，角色绑定飞书 UID）；角色：超级管理员 / 系统管理员 / 资产管理员 / 审批人 / 审计员 / 员工，一人可多角色。
- **OA 流程**：高度自定义。可视化表单设计器（12 种控件：单行/多行文本、数字、日期、日期范围、单选、多选、成员、部门、资产选择、图片、附件）+ 可视化流程设计（节点式流程图：提交 → 审批 / 条件分支 / 抄送 / 办理节点 → 结束；或签 / 会签 / 依次审批；动态审批人：部门负责人 / 直属上级 / 指定成员 / 角色 / Portal 账号；模板版本化发布）。已发起单据按发起时版本流转。
- **图片 / 文件上传**：表单控件支持图片（JPG/PNG/GIF，≤9 张，单张 ≤10MB）与附件（PDF/Word/Excel/ZIP，≤20 个，单个 ≤20MB）；员工端 OA 申请对话框可上传并展示文件列表。
- **资产 13 个字段**：资产编号(id,锁定)、使用状态(status,单选)、设备类型(type,单选)、归属团队(team)、使用人(user,人员)、供应商(supplier)、设备成本(cost,金额)、序列号(serial)、品牌(brand)、设备型号或配置(model,长文本)、入库时间(inbound,日期)、MAC地址(mac)、备注(note,长文本)。

## 3. 页面现状（3 个单文件原型，无构建依赖）

### `prototype/index.html` 员工工作台
- 顶栏：品牌 / 模式切换（员工模式↔管理员模式）/ 飞书已登录 / 主题切换 / 用户（`ou_7f3c2b9e8a41 · 员工`）。品牌后不再显示「/ 工作台」面包屑；卡片与对话框不显示英文小标题（User Home / My devices / OA entry / OA progress / Asset search / New OA request 均已移除），页面底部无 footer 文案。
- 内容（v1.05 起）：仅保留「已申请使用设备」（3 台，含即将到期高亮）与「OA 单进度」（4 张单，进行中/已结束筛选，可展开步骤条与审批历史、驳回意见）两张卡片，单列上下排列（首屏由顶部操作区「发起 OA 申请」「资产检索」按钮进入申请对话框与 assets.html）；OA 入口卡片与资产检索入口卡片已删除；首页不再一次性渲染资产检索列表。
- 注意：员工端**不含任何管理员设置**（已移除管理员预览/字段配置入口）。

### `prototype/assets.html` 员工端资产检索
- 与管理员端同一 Excel 风格表格：排序（点击列头）、列头漏斗筛选（列值多选 + 搜索 + 全选）、列字母、行号、名称框/状态栏（选中统计、成本列求和）、拖动选区、方向键/Tab 移动、Shift 扩展、Ctrl+C 复制 TSV、Ctrl+A 全选、右键菜单（申请使用模板 / 复制）。
- 读 `localStorage` 同步管理员配置：
  - `ams-asset-visible-fields-v1`：员工可见字段集合（未授权字段整列不显示）
  - `ams-asset-hidden-values-v1`：值级隐藏（隐藏值显示「已隐藏」，不参与搜索/筛选，状态序末尾）
  - `ams-asset-col-widths-v1`：列宽（按 `<colgroup>` 渲染，作为表格 min-width，列宽总和小于容器时自动拉宽铺满）
  - `ams-asset-oa-templates-v1`：可申请 OA 模板列表
- 每行最后「操作」列固定右侧：`申请使用` 按钮 → 弹出申请对话框（列出管理员配置的 OA 模板单选 → 提交演示提示）。
- **无导出按钮**（已移至管理员端）；无管理员配置入口。
- 页面已去掉大标题与说明，搜索栏与结果表格合并为一张卡片；表格填满窗口高度（卡片 `min-height: calc(100vh - 120px)`）。
- **已同步自定义列**：字段列表由后端配置动态生成（内置 13 列 + `customFields` 按 pos 插入 + `fieldOverrides` 改名），配置与资产数据来自后端 MySQL（接口不可用时回退内置演示数据）。

### `prototype/admin.html` 管理员控制台
- 顶栏登录行：`AMS·OA` 品牌 + 四个入口（01 组织管理 / 02 OA配置 / 03 我的审批 带待办徽标 / 04 资产管理）+ 右侧模式切换、飞书已登录、主题、用户（系统管理员）。页脚含身份说明（飞书 UID 主键、本地 RBAC、当前登录人）。
- 各面板**无左上角大标题与说明**；≤1280px 入口换到第二行；≤760px 隐藏编号、≤420px 单列。
- **组织管理**：无顶部统计；部门列表（点击筛选）+ 成员表（姓名+飞书 UID / 部门 / 岗位 / 系统角色胶囊 / 状态 / 编辑角色对话框）；按姓名/UID/岗位搜索；编辑角色：员工为禁用基础角色，其余多选；`同步飞书通讯录` 为演示提示。
- **OA配置**：左列模板列表（4 个预设：资产借用申请/资产归还申请/权限申请/数据查询）+ 审批能力架构卡片；右侧模板详情 + 双标签设计器：
  - ① 表单设计：字段卡片（改名、切换 12 种控件、必填、上移/下移/删除）、添加字段、图片/附件字段带上传预览；模板「保存草稿 / 发布·停用（发布升版本号）/ 新建模板」。
  - ② 流程设计（节点式可视化流程图，v1.06）：画布为「提交」端点 → 节点链（连接线箭头串联）→「结束」端点；根链与条件分支内的子链均可编排节点。节点类型：审批 / 条件分支 / 抄送 / 办理。「添加节点」默认插入到选中节点之后，未选中时追加到流程末尾；节点可上移/下移/删除。
  - 流程数据结构：`tpl.flow = { nodes: [...] }`，旧版线性数组自动规范化为节点图。审批节点字段 `approverType`（`deptLeader` 部门负责人 / `superior` 直属上级 / `members` 指定成员（在职成员多选）/ `role` 角色 / `portalAccount` Portal 账号）、`approvers`、`roleValue`、`portalAccounts`、`mode`（`or` 或签 / `all` 会签 / `seq` 依次审批）；条件分支节点 `branches: [{ label, field, op, value, isDefault, nodes }]`（字段可选资产上下文 `assetCost/assetType/assetTeam/assetStatus/subject/type/asset/date/applicantDept/applicantName` 或模板表单字段 `field:字段名`；比较符 eq/ne/gt/gte/lt/lte/contains/not_contains/empty/not_empty）。
  - 属性面板：选中节点后在画布下方配置名称、动态审批人类型（指定成员多选/角色下拉/Portal 账号输入）、审批方式（或签/会签/依次审批带说明）；条件分支可添加/删除分支、设默认分支、实时编辑字段/比较符/比较值，画布分支标签即时更新。
  - 流程运行时（后端 `backend/src/Store.php` + `backend/index.php` 的 `requests.decide`）：`createRequest` 按模板节点图解析动态审批人并选路（条件分支按申请人部门/资产成本/申请说明/表单字段求值，先匹配普通分支再走默认分支），生成 `_runtime.steps` 与员工票单；审批节点支持或签（任一通过即进入下一节点）、会签（全部通过才推进）、依次审批（按顺序逐个通过，支持重复点击顺延未签审批人）；办理节点办理即完成；抄送自动通过；驳回标记 rejected 并写入驳回意见。流转后同步 `oa_requests` 状态/当前节点/`ticket_json` 与审批历史日志；`state.approvals` 包含流程运行时单及当前审批人/审批方式/已签人数。`admin.html` 我的审批「同意/驳回」调用 `requests.decide` 并刷新本地卡片。
  - 提示：新建模板、编辑设计器打开的是页内设计器（真实可用），无后端。
- **我的审批**：单行紧凑统计条（待我审批/我已审批/今日新增/平均处理时长），待审批/我已审批分段筛选，审批卡片（加急标记、类型标签、申请人/部门/提交时间、同意/驳回/转交/展开详情 + 审批历史），同意/驳回后统计、徽标、筛选即时刷新。
- **资产管理**（当前最活跃区域）：
  - 统计：单行紧凑统计条（总数/使用中/在库/借出/维修中/已报废，38px 高）。
  - 工具栏：搜索框 + `删除选中 N`（勾选后出现）+ `配置可见字段` + `可申请 OA 模板` + `导入表格` + `导出 Excel`（**已无撤销/重做按钮**）。
  - 资产台账（`card.is-ledger`，撑满窗口）：Excel 风格表格
    - 首列复选框（全选/半选）+ 行号 + 列字母 + 字段类型标记；资产编号列粘性，操作列（记录/详情）固定右侧。
    - 行：每行前复选框；操作列 `记录`（历史记录对话框：修改记录 / 使用记录两标签）、`详情`（详情对话框，使用人显示为 姓名（部门·岗位·UID））。
    - 排序（成本/数字/金额按数值）、列头漏斗筛选（列值多选 + 搜索 + 全选）、列宽拖拽（表头右边界把手，键盘 ←/→ 调整，min 36 max 560，保存 `ams-asset-col-widths-v1` 并同步员工端）。
    - 单元格直接编辑：点击单元格选中，双击/Enter/F2 编辑，直接键入替换；类型感知编辑器：文本/长文本/数字(number 校验)/金额(¥ 格式化)/日期(date)/单选(下拉)/多选(弹出多选面板，可「+ 新选项」)/人员(人员选择面板)。
    - **人员选择器（使用人已链接组织管理 `MEMBERS`）**：弹出面板，标题「选择使用人（组织管理）」，搜索姓名/部门/岗位/飞书 UID，在职优先、离职置灰不可选；选中后胶囊带 `data-person-uid`，悬停提示 姓名·部门·岗位·UID；清空使用人；不在成员中的值显示虚线未关联胶囊。任意「人员」类型自定义列同样走此选择器。
    - 选区与键盘：单击/拖动/shift+点击矩形选区，方向键、Tab、`Ctrl+A` 全选，`Esc` 取消，`Delete/Backspace` 清空选中（写修改记录）；`Ctrl+C` 复制选区 TSV、`Ctrl+X` 剪切、**`Ctrl+V` 直接读剪贴板并粘贴（无对话框）**，超出范围自动忽略；右键菜单含「粘贴到此处」；名称框/状态栏显示地址与选区统计，成本列显示求和与计数。
    - **已移除撤销/重做**（按钮、快捷键 Ctrl+Z/Ctrl+Y、相关提示文案均删除；`undoRedo` 函数已无入口调用）。
    - 行内新增：表格底部一整行「＋ 新增行」；行右键菜单：`编辑备注 / 查看详情 / 历史记录 / 复制资产编号 / 在上方插入行 / 在下方插入行 / 插入数量[数字框 1–100] / 复制选中区域 / 粘贴到此处 / 删除该资产`。
    - 列新增（多维表格风格）：表头末尾「＋」窄列直接**插入空白列**（不弹对话框，自动聚焦表头内联列名输入框，Enter 保存、Esc 取消）；列右键菜单：`编辑列（列名 / 字段类型）`（内置列与自定义列都可编辑，内置列修改存入 `ams-asset-field-overrides-v1`，自定义列存 `ams-asset-custom-fields-v1`）、`在左侧插入列`、`在右侧插入列`、`插入数量[数字框 1–20]`（同样**不弹对话框直接插入空白列**）、`删除列`（所有列含内置列均可删除；内置列删除记录在 `ams-asset-deleted-fields-v1` 并同步后端 `config.deletedFields`，管理员端与员工端均不再显示该列，原始数据保留）。空白列显示灰斜体「未命名列」，类型默认文本。
    - 字段类型：`text / longText / number / currency / single / multi / person / date`；表头类型标记：文/段/数/¥/选/多/人/日。
    - 字段位置持久化：自定义列存 `pos`，刷新保持顺序。
    - 配置可见字段对话框：列出全部字段（含自定义列，标类型），每行右侧「值可见 x/y」按钮 → 值可见性配置对话框（勾选哪些值对员工可见，未勾选写 `ams-asset-hidden-values-v1`，员工端显示「已隐藏」）；分母/计数动态显示字段总数。
    - 可申请 OA 模板对话框：列表为 OA 模板 + 可新增自定义模板名，保存到 `ams-asset-oa-templates-v1`（员工端「申请使用」读取）。
    - 导入表格：CSV / TSV / TEXT / JSON / **XLSX·XLS（SheetJS CDN 解析，离线提示另存 CSV）**，表头别名映射，追加到现有资产（编号冲突或缺失自动生成 `AMS-IMP-0000`），写「导入」修改记录。
    - 导出 Excel：当前筛选结果导出 `.xlsx`（SheetJS CDN 加载，失败回退 CSV），文件名 `资产台账_YYYYMMDD.xlsx`。
    - 详情/历史对话框、右键菜单（编辑备注/查看详情/历史记录/复制资产编号/复制选中区域/粘贴到此处/删除该资产）等均存在。
    - 备注：行数据、自定义列的单元格数据、历史记录以及列结构/覆盖/列宽/可见字段/隐藏值/模板配置均已通过 `prototype/api.js` 自动同步到后端 MySQL（`backend/`）；同时仍写 localStorage 作为离线缓存。

## 3.1 后端与数据库（PHP + MySQL，2026-12-16 新增）

- `backend/`：PHP 7.4+ / PDO MySQL 后端（无框架、无 Composer 依赖），`index.php?action=...` 提供 `state`、`members.save`、`templates.save`、`approvals.save`、`assets.save`、`config.save`、`requests.create`、`uploads.create/get`、`health`。
- 数据表（`backend/schema.sql`）：`members` + `member_roles`、`oa_templates` + `oa_template_versions`（发布版本快照）、`oa_requests` + `oa_request_logs`（管理员审批单与员工个人 OA 单通过 `visible_in_approvals` 区分）、`assets`（13 内置列 + `extra_json` 自定义列 + 历史表 `asset_history`）、`asset_custom_fields`、`asset_field_overrides`、`app_settings`（可见字段/隐藏值/列宽/可申请模板）、`attachments`。
- `backend/seed.php`：`--fresh` 重建表并写入 `seed-data.php` 演示数据；无参数时仅补空表；`--force` 覆盖业务数据。
- 前端适配层 `prototype/api.js`：页面加载时同步 `GET state` 填入 `window.__AMS_STATE__`（后端不可用时为 null，页面自动回退内置演示数据/ localStorage）；管理员端通过 `AMS.startAutoSync` 比较快照差异自动把变化域（members/templates/approvals/assets/config）POST 到后端；员工端 `AMS.createRequest` / `AMS.uploadFile` 提交申请与附件。
- `admin.html`：组织角色、OA 模板/设计器保存、我的审批同意/驳回/转交、资产台账全部编辑（单元格/新增行/插入行/删除/导入/粘贴/列配置/可见字段/隐藏值/列宽/可申请模板）均自动落库；`assets` 保存为「按 id upsert + 删除缺失 + 重写历史」。
- `assets.html`：字段列表改为「内置 13 列 + `config.customFields`（按 pos 插入）+ `config.fieldOverrides` 改名」，可见字段/隐藏值/列宽/可申请模板读取后端配置；「申请使用」调用 `requests.create` 生成真实 OA 单并写日志。
- `index.html`：已申请设备（使用人=周子健的资产）、OA 单进度（后端 `tickets`，支持动态渲染/筛选/折叠/进度条）、资产检索列表均由后端渲染；发起 OA 申请会先上传附件（`uploads.create`，存 `backend/storage/uploads`，≤20MB，白名单扩展名）再创建申请单并即时插入列表。
- 部署：`deploy/deploy-backend.sh`（宝塔环境一键建库建表/写 config/设置上传目录权限/健康自检）；Nginx 需让 `/backend/index.php` 走 PHP-FPM 并禁止访问 `backend/src`、`storage`、`seed.php`、`config.php` 等内部文件（见 `deploy/nginx/asset-oa.conf`）。

## 3.2 Portal 认证 → AMS·OA 登录（2026-12-17 新增）

- 登录链路：H3C Portal 登录页（`deploy/portal/logon.htm`，GBK）→ 设备 `logon.cgi` 认证 → `logonSuccess.htm` 从 `sessionStorage.ams_portal_user` 取账号 → `POST auth.portal_ticket` → 302 到 `<AMS>/prototype/login.html?ticket=...&next=/prototype/index.html` → `login.html` 自动跳到 `GET auth.portal_login?ticket=&next=` → 核验票据 + 在线表 + 成员匹配 → 写 `sessions` 表、种 `HttpOnly/SameSite=Lax` Cookie `ams_session` → 302 `/prototype/index.html`；失败回 `login.html?error=...&next=...` 并显示原因。`deploy/portal/logonSuccess.htm` 默认指向生产 `http://121.40.174.152:18082`。
- 数据表：`members.portal_account`（Portal 账号，seed 中为拼音：zhouzijian / liming / wangfang / zhangwei / chenchen / zhaolei / sunli / liuyang / hejing）、`portal_tickets`（一次性 ticket，60s、绑定来源 IP）、`sessions`（会话，8h）。
- 后端接口：`auth.portal_ticket`、`auth.portal_login`、`auth.me`、`auth.logout`；`state` 返回 `session` / `authRequired` / `portalLoginUrl`；开启 `auth_required` 后未登录时 `state` 只返回登录配置，写接口 401（`ams_require_login`）。
- 在线表核验：`portal_online_file`（JSON `{"IP":"账号"}`），本地由模拟 Portal 服务写入；生产需用 H3C 查询 / RADIUS / syslog 定时生成；`portal_skip_online_check` 仅供本地无设备模拟时使用。
- 前端：`prototype/api.js` 启动检测未登录跳 `prototype/login.html?next=...`，暴露 `AMS.session`；三个页面顶栏/头像/问候语与员工端 `CURRENT_USER`、申请单申请人改为会话用户；`login.html` 展示失败原因与「前往 Portal 认证」入口。
- 配置项（`backend/config.example.php`）：`auth_required`、`portal_origin`（CORS 允许的 Portal 来源）、`portal_login_url`、`portal_online_file`、`portal_ticket_ttl`、`session_cookie`、`session_ttl`。
- 认证模式：飞书认证因涉及组织过多已取消（前端「飞书已登录」「同步飞书通讯录」「飞书 UID」等文案与入口已移除，徽标改为「Portal 已认证」）；`auth_required` 默认 true，AMS·OA 只保留 Portal 认证。
- Portal 账号 ↔ 姓名匹配（`backend/src/PortalMatcher.php` + `Store::resolvePortalMember`）：① `members.portal_account` 精确匹配（管理员在「编辑角色」对话框的 Portal 账号输入框维护，重名/重复校验）→ ② 成员姓名与 Portal 账号完全相同 → ③ 姓名无声调拼音（字典 `backend/data/pinyin.json`，由 pinyin-pro 离线生成，含姓氏多音字、多音字候选、ü→lv/lu、首字母缩写优先在完整拼音之后）对比账号（去掉 @域名、分隔符、结尾数字）；唯一命中自动回填 `portal_account`，多个候选（重名）报错并在登录页提示，资产「使用人」中尚未建成员的人会按拼音唯一命中自动补建成员（员工角色、部门取资产最多归属团队）。
- 入职手机号（2026-12-17）：`members.phone`、`portal_tickets.phone`；Portal 登录页在「账户」上方增加 `PtPhone`（必填，11 位校验），`logonSuccess.htm` 提交 `{username, phone}`；`Store::resolvePortalMember($username, $phone)` 匹配顺序为 入职手机号定位成员并校验用户名一致 → portal_account（拼音）精确 → 姓名 → 拼音自动匹配，手机号与已登记不一致或与用户名不匹配时拒绝登录；在线表 `portal_online.json` 兼容 `"账号"` 与 `{"user","phone"}` 两种格式。
- 组织管理批量操作与导入导出（2026-12-17）：成员表增加复选框、入职手机号、拼音（Portal 账号）列；勾选后批量改部门/移动、批量改角色、批量删除；「下载导入模板」生成 CSV（姓名,拼音,手机号,部门），「导入成员」解析 CSV/TSV 后按 手机号 → 姓名 → 拼音 优先级自动覆盖已有成员，未命中则新增（uid=import:手机号，员工角色），结果 toast 汇总 更新/新增/跳过 数量。
- 管理员入口权限（2026-12-17）：只有拥有「系统管理员」或「资产管理员」角色的登录用户可见「管理员模式」入口（`index.html`/`assets.html` 的 mode-switch 中 admin 链接对其它角色隐藏）；直接访问 `admin.html` 时前端检测会话角色，不满足会被重定向回 `index.html`；后端接口仍仅校验已登录，未做细粒度 RBAC。
- 资产导入组织匹配（2026-12-17）：导入表格（CSV/TSV/JSON/XLSX）时按「使用人」姓名匹配组织成员（`MEMBERS`）——组织内姓名唯一 → 直接匹配并把该资产「归属团队」更新为成员部门；若存在多个同名成员 → 弹出「选择要绑定的同名成员」对话框，逐个下拉选择成员（也可选不绑定），确认后按所选成员部门更新归属团队；组织内无该姓名 → 保留导入的归属团队；取消对话框则不写入任何资产。
- 超级管理员（2026-12-18）：`prototype/login.html` 增加「超级管理员登录」表单（账号/密码），调用 `POST auth.local_login`（默认 `admin / admin123`，密码 bcrypt 存于 `app_settings.super_admin` 并首次请求自动创建；可用环境变量 `AMS_SUPER_ADMIN` / `AMS_SUPER_ADMIN_PASSWORD` 或 `backend/config.php` 的 `super_admin_username` / `super_admin_password` 调整）。该账号不写入 `members` 表，因此「组织管理」不可见；会话角色包含「超级管理员 / 员工 / 审批人 / 资产管理员 / 审计员 / 系统管理员」，管理端入口与权限全部可见；可跳过 Portal 认证直接登录。
- 组织管理增强（2026-12-18）：可手动「添加部门」（写入 `org_depts`）、勾选多个部门批量删除（写入 `org_hidden_depts`，部门下成员变未分配）；成员行可拖动到部门上更换部门（写入 `org_dept_overrides` 覆盖部门）；成员可手动「添加成员」（姓名/拼音/手机号/部门/管理员勾选）；成员表去掉「岗位」列；系统角色简化为 员工 / 管理员（旧角色在后端与前端加载时自动归一化），admin 入口按「管理员 / 超级管理员」判断。
- 已知限制：RBAC 只做到「已登录」校验，尚未按角色限制各写接口/页面面板；生产需保证后端可见客户端真实 IP（不能用 frp TCP 转发）；`deploy/portal/logonSuccess.htm` 的 `AMS_API` 需按环境修改；既有线上 `backend/config.php` 需补充 `portal_*` 配置（`auth_required` 默认已为 true）。
- 管理员端页眉（2026-12-19，v1.03）：去掉左上角 `Admin console` 字样及其前的 `/` 分隔符，品牌 AMS·OA 后直接接 01–04 管理导航；资产台账所有列（含内置列）均支持右键「删除列」。
- 员工端文案与组织管理 UI（2026-12-19，v1.04）：`index.html` 去掉页眉「工作台」及页面底部 `AMS·OA 用户主界面 · Portal 认证登录 / prototype / user-home` footer，移除各卡片与对话框英文小标题（User Home / My devices / OA entry / OA progress / Asset search / New OA request）；`assets.html` 移除 `Request to use` 小标题；「添加部门」按钮改为橙色主按钮带加号图标，点击弹出应用内对话框（`#add-dept-dialog`，输入名称后回车/点击添加，校验空名称/系统保留/重复）；「添加成员」对话框部门字段改为自定义下拉选择器（`.dept-picker`，可输入过滤、点击选项、↑↓ + 回车、Esc 关闭，也可直接输入新部门名）。
- 资产借用管理与截止时间存入目标、表格筛选查找（v1.31）：
  - 管理端在权限管理前新增第 5 个入口「资产借用」（权限管理顺延为 06、审批日志顺延为 07）；「资产借用」面板表格采用与资产管理台账一致的 Excel 风格 `.sheet` 表格，表头为姓名、组织、资产编号、开始时间、截止时间。
  - 表单设计器「截止时间」字段新增「审批通过后存入」下拉选项（权限管理 / 资产借用，默认权限管理）；字段配置保存到 `fields_json[*].deadlineStore`。后端 `createRequest` 读取该配置并记录 `_permission` 或 `_asset_loan` 元数据；审批最终通过后按目标写入 `permission_records` 或新增的 `asset_loan_records` 表（姓名、组织、资产编号、开始时间、截止时间，`request_id` 唯一；资产编号自动取资产选择字段、关联资产或含「资产」字段的值），`decideRequest` 返回 `permissionRecord` / `assetLoanRecord`，`state` 与 `requests.poll` 返回 `assetLoans`；新增 `backend/migrations/20261223_asset_loan_records.sql`。
  - 资产借用、权限管理、审批日志三张表格所有表头均增加筛选按钮：点击弹出列筛选面板，可查找列值、多选/全选、清除、确定；并新增顶部全局搜索框（跨列关键字查找），表头筛选与搜索可组合过滤，计数显示「筛选 X / 共 Y 条」，无结果时提示调整筛选条件；资产台账原有表头筛选/搜索保持兼容。
- 抄送已读归档与员工撤销审批单（v1.30）：
  - 抄送接收人在员工模式的「进行中」持续显示（不再按 1 天自动归档），单据进度提示「待查阅（点击「已读」后归入已结束）」；卡片操作区新增「已读」按钮，点击调用 `requests.cc_read`（标记已读后返回最新员工票单），抄送单立即归入「已结束」，胶囊显示「已读」、进度显示「抄送 · 已读并归档」，管理员端抄送已读状态同步；审批单被撤销后抄送单同步结束显示「已撤销」。
  - 员工可在「进行中」随时撤销本人提交的审批单：票单操作区新增「撤销申请」按钮，点击弹出应用内确认对话框（说明流程终止、记录保留在审批日志）；确认后调用新增接口 `requests.cancel`（`Store::cancelRequest`），校验仅申请人本人且审批单为进行中，将流程当前步骤标记为「已撤销」、流程终止、请求状态置为已处理/结果「已撤销」/当前节点「已撤销」，并写入审批历史日志 `撤销申请（审批流程终止，记录保留）`；员工端单据归入「已结束」显示「已撤销」，管理员端「我的审批」已审批列表与「审批日志」保留该记录（结果列显示「已撤销」及撤销历史）；已结束/已撤销审批单不可重复撤销，他人不可撤销。
- 审批列表完整申请信息与卡片美化（v1.29）：
  - 后端 `fetchRequests(true)` 为每个审批单返回模板字段定义 `formFields`（名称/类型/必填/选项顺序）、`fields`（申请人填写的全部字段值）与 `templateName`；无模板字段的静态审批单由前端回退展示 `detail` 详情。
  - 管理端「我的审批」卡片直接展示「申请信息」区块：按模板字段顺序渲染全部字段（含未填写占位、必填标记、多行文本完整换行、截止时间 `T` 格式化及长期显示），并补充模板外字段与基础详情，无需展开详情即可看到申请人填写的全部内容；展开详情仅保留审批历史。
  - 审批单卡片 UI 美化：申请人首字头像、标题/分类/状态标签头部、浅底头部与分隔线、字段网格卡片（响应式多列、长文本跨列）、申请说明提示条、图片/附件区块标题与数量、操作栏分隔；抄送提示、资产操作面板、审批意见与图片预览保持兼容。
- 模板复制与可发起范围（v1.28）：
  - 审批模板支持复制：模板列表项新增复制按钮、详情操作区新增「复制模板」，复制完整表单字段、流程节点、分类、说明及可发起范围，生成独立 ID 的「原名 副本」草稿模板并自动同步落库。
  - 审批模板新增「可发起人」配置：详情区展示可发起范围标签并可移除；「设置可发起范围」对话框支持按「指定人员 / 部门 / 角色」多选（可搜索、可多选、可混合同时存在、可清空为所有人可见）；模板列表展示「所有人可发起 / 限定可发起」标记。未选择任何范围时所有人可见可发起，选择后仅匹配人员、部门或角色的用户可见。模板新增 `initiators` 字段并落库到 `oa_templates.initiators_json`（`schema.sql`、`ensureAuthSchema` 自动补列及迁移 `backend/migrations/20261223_template_initiators.sql`）。
  - 员工端可见性过滤：`state` 按当前会话返回 `employeeTemplates`（仅已发布且匹配可发起范围的模板）、`hiddenTemplateNames`，员工页面请求 `state&view=employee` 时 `templates` 也仅返回可见模板；员工端「选择审批」分类与列表、资产检索「申请使用」模板列表均隐藏无权限模板；后端 `createRequest` 校验可发起范围，越权发起返回 403。
- 抄送节点增强（v1.27）：
  - 流程设计器抄送节点改为抄送人选择器：默认抄送「申请人」（可勾选/取消），可通过「+ 添加角色 / + 添加部门 / + 添加指定人」分别打开角色（含自定义角色）、部门、成员多选对话框添加抄送人，角色/部门/指定人可同时存在，芯片展示并可单独移除；节点模型新增 `ccTargets`（`applicant/role/dept/person/deptLeader`），保留 `recipients` 文案兼容旧数据；后端 `normalizeFlowNode`、`resolveFlowCcRecipients` 同步解析抄送人（角色抄送包含管理员角色与本地超级管理员，自动去重并排除离职成员）。
  - 新增 `oa_cc_receipts` 表记录每条申请对每个抄送人的接收记录（`step_id`、`created_at`、`expire_at = created_at + 1 天`、`read_at`、`comment`、`commented_at`）；新增申请时按流程运行时中的抄送节点写入接收记录。
  - 员工端：仅展示本人提交及抄送给本人的审批单；收到抄送（非申请人本人）的审批单在「进行中」显示 1 天，胶囊「已抄送」、显示剩余时间与抄送有效期，超时后自动归入「已结束」（后端按 `expire_at` 判定，前端每 30 秒同步刷新）。
  - 管理员端：抄送接收人在「我的审批」看到该审批单（「抄送」标签），卡片仅提供「审批意见」输入框、「发表意见」与「已读」按钮，不能同意/驳回/转交；发表意见/已读写入审批历史、流程步骤与 `oa_request_logs`，已读后移入「已审批」；后端 `decideRequest` 同步拦截抄送人越权审批。新增接口 `requests.cc_comment`、`requests.cc_read`，`state`/`requests.poll` 返回当前会话的 `ccForMe/ccOnly/ccRead/ccComment` 等字段。
- 条件分支比较值多选/自定义（v1.26）：条件分支选择选项类字段（单选/多选）时，「选择选项」由单选下拉改为可多选并支持自定义值的选择器：可勾选多个选项，也可在菜单内输入自定义值后回车或点击「添加」，已选自定义值以胶囊展示并可单独移除；分支模型新增 `values` 数组（保留 `value` 兼容旧数据），画布摘要展示多个比较值；后端 `normalizeFlowNode` 与 `evalFlowCondition` 支持多比较值求值（等于/包含任一匹配，不等于/不包含全部不匹配，数值比较取首个值）。
- 权限管理/审批日志表格统一（v1.25）：
  - 权限管理表格改用与资产管理台账一致的 Excel 风格 `.sheet` 表格（列字母、字段类型标识、表头、单元格网格线、首列固定、空状态行、底部统计条）。
  - 新增管理员第 6 个入口「审批日志」（06）：表格记录所有已处理（`status=processed`，含同意 / 驳回）的审批，按字段展示审批单号、类型、标题、申请人、组织、提交时间、审批结果、当前节点、审批记录，默认按最后处理时间倒序；表格样式与资产管理台账一致。
  - 审批日志与权限管理列表随本地审批和实时轮询自动刷新。
- 条件分支判断字段多选（v1.24）：流程设计器条件分支的「判断字段」改为自定义多选下拉（带复选框，支持展开/收起、点击外部与 Esc 关闭），可选择内置申请人/资产/日期字段及模板表单字段；多选时按「任一字段满足条件」命中分支；分支模型新增 `fields` 数组（保留 `field` 兼容旧数据）与 `logic` 字段（`any`/`all`），画布分支摘要显示所选字段及（任一字段）标识；后端 `normalizeFlowNode` 与 `evalFlowCondition` 同步支持多字段求值。
- 审批附件预览与实时提醒（v1.23）：
  - 我的审批卡片直接展示申请人上传的图片和文件：图片显示缩略图，点击弹出图片预览对话框（可新窗口打开）；其他文件显示为可点击打开/下载的附件项。后端 `fetchRequests(true)` 为审批项返回 `attachments`（优先取 ticket_json，缺失时回查 attachments 表）和 `fields`。
  - 新增后端轻量接口 `requests.poll`（返回 `approvals`、`permissions`、`serverTime`）；管理端每 5 秒轮询并在页面重新可见时立即刷新，出现新审批或审批进度变化时自动更新审批列表、统计、待办徽标与权限管理列表，同时显示页面内 toast 提醒并尽量弹出系统桌面通知（顶部「开启桌面通知」按钮授权；非 HTTPS 或通知被阻止时仅页面内提醒）。
  - `api.js` 新增 `refreshSnapshots`，轮询覆盖本地状态后重置自动同步快照，避免误触发审批数据回写。
- 文字+图片字段交互优化（v1.22）：「文字+图片」字段改为多行文本输入框，占位提示「请输入…文字内容（可粘贴或拖动图片导入）」；文本框支持直接粘贴剪贴板图片、拖入图片文件导入（支持多张，单张 ≤ 10MB），拖拽悬停高亮，也可继续使用下方导入图片按钮；管理员表单设计器同步显示多行文本 + 图片上传预览。
- 图文/截止时间字段与权限管理（v1.21）：
  - 表单设计新增控件类型「文字+图片」：员工发起审批时可在同一字段输入文字并导入多张图片（JPG/PNG/GIF，单张 ≤ 10MB），图片随附件上传，字段值记录文字与图片文件名。
  - 表单设计新增控件类型「截止时间」：员工可选择精确到秒的日期时间（`datetime-local step=1`），或勾选「长期（不限时）」；提交值统一为 `YYYY-MM-DD HH:MM:SS` 或 `长期`。种子模板「权限申请」改用该字段。
  - 新增管理员第 5 个入口「权限管理」（05）：表头为姓名、组织、权限类型、开始时间、截止时间；包含「截止时间」字段的审批流最终审批通过后自动写入一条记录（`_permission` 元数据随 `form_data_json` 保存，开始时间为审批完成时间精确到秒，截止时间支持长期显示为「长期（不限时）」，驳回不生成记录，`request_id` 唯一防重复）。
  - 后端新增 `permission_records` 表（`schema.sql`、`Store::ensureAuthSchema` 自动建表及迁移 `backend/migrations/20261223_permission_records.sql`），`state` 返回 `permissions`；前端审批完成收到 `permissionRecord` 时即时刷新权限管理列表。
- 审批意见栏与流程展示（v1.20）：我的审批待处理卡片新增「审批意见」多行输入框（选填，最多 500 字，切换展开详情时保留草稿）；同意、完成资产操作、驳回均将意见随 `requests.decide` 提交。后端将意见写入 `oa_request_logs`（审批历史显示「审批同意，审批意见：…」「审批驳回：…」「资产操作完成：…；审批意见：…」），并记录到流程步骤 `opinions`；员工端 OA 单流程步骤展示「审批意见：操作人（同意/驳回）：内容」，驳回意见同时填充驳回原因。
- 资产操作添加资产支持搜索（v1.19）：资产操作面板的「添加资产」由原生下拉改为可搜索的添加资产选择器：输入资产编号 / 名称 / 状态 / 使用人即时过滤台账中尚未加入本次操作的资产，下拉实时显示编号、名称、状态与使用人，点击选项或回车即可添加；支持 Esc 关闭、点击外部与滚动自动收起。
- 我的审批精简（v1.18）：删除「我的审批」页顶部统计卡片（待我审批 / 我已审批 / 今日新增 / 平均处理时长），仅保留审批列表卡片及其待我审批/我已审批筛选与计数。
- 审批配置布局精简（v1.17）：删除审批配置页左侧「审批能力架构」卡片，审批流程模板列表卡片占满左列高度。
- 资产操作节点增强（v1.16）：
  - 办理资产操作时可以**添加或删除本次操作的资产**：面板底部提供「+ 添加资产…」下拉，可选择台账中尚未加入本次操作的任意资产；每行右侧提供移除按钮；提交 `requests.decide` 时 `assetOps` 仅包含最终保留的资产（含新增、不含已移除），后端按该列表更新资产台账并写回流程步骤。
  - 每个资产行新增「使用人」输入框：状态改为**在库**时自动清空使用人并禁用输入；状态改为**使用中/借出（含借用等领用类状态）**时默认填入当前申请人，可手动修改；后端同步兜底（在库强制清空、领用类状态使用人为空时默认取申请人）。
  - 资产操作节点不再因申请人未选择资产而自动跳过（仅无上一审批人时跳过），办理人可自行添加资产。
  - 资产操作完成后同时更新 `assets.status` 与 `assets.user_name`，按字段分别向 `asset_history` 写入「使用状态」「使用人」修改记录（before/after、操作人、时间），审批历史汇总状态与使用人变更；返回 `assetUpdates` 供管理端同步刷新台账与统计。
- 资产多选与资产操作节点（v1.15）：
  - 发起审批「资产选择」字段支持多选（模板字段 `multi`，默认开启）：自定义下拉点击选项即勾选/取消，已选资产以芯片列出（编号 + 名称 + 使用状态胶囊 + 移除按钮），输入框可搜索过滤，多选值以逗号分隔写入 `formData.asset` 与 `fields`。
  - 表单设计「资产选择」字段新增配置：可多选开关（`multi`）与资产状态选项 `statuses`（默认 在库/使用中/借出/维修中/已报废，可增删；用于资产操作节点可选状态）。
  - 新增流程节点「资产操作」（`type: 'assetOp'`）：流程设计工具栏可添加，节点属性面板显示办理规则与该模板资产状态选项；运行时由**上一个审批节点的审批人**办理（后端 `buildFlowSteps` 记录上一个审批节点审批人，无审批人时自动跳过）；默认条目为申请人在资产选择字段中选的资产（多选逗号分隔）。
  - 我的审批卡片对资产操作节点显示「资产操作」面板：逐个资产展示编号/名称/当前状态并可下拉选择操作后的使用状态，按钮变为「完成资产操作」；调用 `requests.decide`（带 `assetOps`）后，后端更新 `assets.status`，向 `asset_history` 写入使用状态修改记录（before/after、操作人、时间），并记录审批历史；审批结果返回 `assetUpdates`，管理端同步刷新资产台账与统计。
  - 种子模板「资产借用申请」「资产归还申请」均加入「资产操作」节点，资产选择字段配置多选与状态选项。
- 资产选择下拉优化（v1.14）：发起审批表单中的「资产选择」字段由原生 `input + datalist` 改为自定义下拉（`.asset-picker` / `.asset-menu`）：每项显示资产编号（等宽加粗）、资产名称与使用状态胶囊（在库/使用中/借出/维修中/已报废对应不同 pill 样式）；支持按编号、名称、状态输入过滤，键盘 ↑↓ + 回车选择，Esc / 点击外部收起；选中后在输入框下方显示已选资产的编号、名称与状态摘要；菜单 fixed 定位并自动避让视口边缘；输入框内容为完整资产编号时再次展开仍列出全部资产便于更换；仍支持直接输入任意资产编号。
- 指定人可选全组织成员、发起审批动态表单（v1.13）：
  - 审批节点「指定人」的「选择审批人」对话框数据源改为组织管理完整成员列表（含仅来自资产使用人的派生成员），与组织管理成员表完全一致，搜索与多选按同一列表排序。
  - 员工首页「发起审批」表单按所选模板的 `fields` 动态渲染（不再使用硬编码固定字段）：支持 12 种控件——单行文本、多行文本、数字（number）、日期（date）、日期范围（起止两个 date）、单选/多选（胶囊选项，未配置选项时退化为文本输入）、成员（在职成员下拉）、部门（已有部门下拉）、资产选择（输入 + 资产编号/名称 datalist）、图片/附件（上传区 + 文件列表，可多选可移除）；必填校验（红框高亮 + toast + 聚焦滚动）；提交时按字段名收集 `fields` 对象随 `requests.create` 发送，并自动映射 `subject/asset/date` 兼容流程运行时与条件分支（多行文本/借用原因等 → subject，资产选择 → asset，日期/日期范围 → date）。
  - 模板列表数据由 `state.templates` 携带完整字段定义（含 `options`）；无后端时内置的默认模板也带字段定义。
- 流程/角色细节修复（v1.12）：跨组织审批开关修复（`.dlg-field > label` 的 `display:block` 曾覆盖 `.role-switch` 的 flex，导致开关轨道宽高为 0；现显式覆盖、加高对比度轨道与「未开启/已开启」状态徽标）；申请人所在组织没有该角色成员时跳过该审批节点（后端角色解析不再回退到全组织）；条件分支判断字段收敛为员工属性（申请人、申请人部门、申请人岗位、申请类型、申请说明、期望日期）+ 表单设计中已有字段（`field:字段名`），移除资产内置字段（种子模板「资产借用申请」分支改为按申请说明包含「长期」）；「指定部门所有人」改为与「指定人」同样的按钮 + 对话框多选（选择部门对话框：搜索栏 + 全部已有部门列表 + 多选 + 已选计数，含每部门在职成员数提示）。
- 自定义角色与跨组织审批、审批人类型、表单选项分流、发起审批同步（v1.11）：
  - 组织管理新增「角色管理」卡片：内置 员工 / 管理员 + 自定义角色列表（显示角色名、跨组织审批 / 仅本组织审批徽标、成员数），新建/编辑对话框含「跨组织审批」开关；自定义角色保存在 `config.customRoles`（`org_custom_roles`），后端 `normalizeRoles` 不再丢弃自定义角色；删除角色同步移除成员身上的该角色；成员角色对话框、批量改角色均列出全部角色（自定义角色带范围标签）。
  - 跨组织审批语义：审批节点角色解析（后端 `resolveFlowApprovers`）读取 `customRoles`；未开启跨组织审批的自定义角色只接收与申请人同部门（本组织）的成员；开启后可接收所有组织的审批流程（内置角色仍视为跨组织）。
  - 审批节点审批人类型收敛为：指定部门所有人（部门多选 chips，取所选部门全部在职成员）、指定角色（角色下拉含内置与自定义角色并提示范围）、指定人（`选择审批人` 按钮打开对话框：顶部搜索栏 + 全部成员列表 + 多选 + 已选计数，确认后回填）；旧节点类型（部门负责人/直属上级/Portal 账号）仍保留兼容选项。
  - 表单设计：单选 / 多选字段可维护选项（输入框回车或点「添加」，芯片可移除）；条件分支判断字段选到单选/多选表单字段时，比较值变为选项下拉，可按不同选项配置不同审批路线。
  - 发起审批与模板设置同步：员工端 `index.html` 每次打开「选择审批」及页面重新可见时重新拉取 `state` 刷新模板列表/分类/说明；提交时携带 `templateId`，后端 `createRequest` 优先按模板 ID 精确匹配；管理端模板改名/说明/分类/流程等编辑后 150ms 防抖立即落库，不再等待 650ms 轮询或发布。
- 审批模板改名与移除英文小标题（v1.10）：
  - 模板名称改为可直接编辑的标题输入框 `#oa-tpl-name`（hover/focus 显示编辑态与铅笔图标；输入时校验非空与不重名，非法时标红且不写入；合法即实时更新模板列表并同步后端，同时更新「可申请审批模板」配置中的名称；失焦时非法输入回退并提示，Enter 确认、Esc 还原）。员工端「选择审批」同步显示新模板名。
  - 删除所有卡片/对话框的英文 eyebrow 小标题：管理端 Departments / Members · Portal / Templates / Architecture / Template detail / Approval list 及 Role assignment、Add member、Batch move、Batch roles、Field visibility、Value visibility、Requestable templates、Column settings、Asset history、Asset detail、Member binding；登录页 Access required。员工端与资产检索此前已无 eyebrow。
- 审批模板说明编辑与 UI 优化（v1.09）：管理端模板详情区「说明」改为可编辑输入框（同步列表与后端，员工端「选择审批」显示该说明）；分类改为自定义下拉（`.cat-picker`，按钮显示当前分类，菜单含已选勾选、预设/已有分类、底部「新建分类」输入，fixed 定位并自动避让视口边缘）；模板列表删除按钮改为悬停显现的圆角图标按钮，删除改为应用内确认对话框（`#tpl-delete-dialog`，含警告图标、模板名、取消/确认删除），不再使用浏览器原生 confirm；通用按钮/输入框/下拉补充 hover/active/focus-visible/disabled 与阴影过渡，新增 `.btn-danger-solid` 实心危险按钮；新建模板默认说明改为可编辑。
- 审批模板分类与删除、选择审批对话框（v1.08）：
  - 模板分类：`oa_templates.category`（自动补列 + `backend/migrations/20261221_template_category.sql`），示例分类 资产（借用/归还）/ 权限 / 数据；管理端详情区可编辑分类（带已有分类建议），模板列表项显示分类标签；保存/发布/同步后端。
  - 模板删除：管理端模板列表每项右侧 `✕` 按钮 + 详情区「删除模板」按钮，确认后删除并同步后端（同时从「可申请审批模板」中移除）；全部删除后显示空状态。
  - 员工端「发起审批」：点击后先打开「选择审批」对话框——分类栏由已发布模板的 `category` 自动生成（全部 + 各分类），点击分类筛选模板；选择模板后打开发起审批表单，表单顶部显示所选模板与分类（「重新选择」返回选择审批）并以其模板名提交。设备卡「预约归还」等带预设类型的入口按类型匹配模板后直接打开对应表单。仅显示已发布模板（草稿不出现）。
- 文案统一（v1.07）：界面中「OA」字样全部改为「审批」——员工首页「发起 OA 申请」→「发起审批」、「OA 单进度」→「审批单进度」、「OA 入口」文案更新；资产检索「选择 OA 模板」→「选择审批模板」；管理员端「OA配置」→「审批配置」、「OA 流程模板」→「审批流程模板」、「可申请 OA 模板」→「可申请审批模板」等。`AMS·OA` 品牌名与单据编号前缀 `OA-YYYYMMDD-XXXX` 保留不变。
- 首页布局与下拉/选项优化（2026-12-19，v1.05）：员工首页改为单列两张卡片（已申请使用设备在上、OA 单进度在下），删除 OA 入口与资产检索入口卡片及首页资产检索脚本；「批量修改部门 / 移动」对话框的目标部门同样改为 `.dept-picker` 自定义下拉；对话框内的部门下拉改为流式展开（`.dept-picker.is-flow`，列表嵌在输入框下方撑开对话框，不遮挡说明文字与底部按钮，外部点击/失焦用 click 收起避免布局位移导致按钮点击落空）；资产表单选/多选编辑器（`fieldOptionsOf`）只列出该列当前数据中实际存在的值（按字段选项顺序优先，未使用的选项不出现）。
- 大表格性能优化（2026-12-18，v1.02）：`admin.html` 与 `assets.html` 行数 >120 时启用窗口化渲染（仅渲染可视区 ±8 行，固定 40px 行高，`.v-spacer` 占位撑高滚动条；≤120 行仍为完整 DOM）；筛选/排序结果缓存、列元信息预计算、选区增量维护（`adminSelEls`/`empSelEls`，不再全表重排 class）、搜索输入 120ms 防抖、列宽测量时隐藏 tbody；`admin.html` 在「资产管理」面板隐藏时跳过渲染并延后到面板激活。`index.html` 首页资产检索先构建索引，每次筛选只写入前 4 条匹配行（显示「共 N 条 · 显示前 4 条」）。实测 3010 条资产：管理员端 DCL ≈1.2s、员工端 ≈1.0s（优化前约 4~4.6s），DOM 仅约 35 行。

## 4. localStorage key 一览

| key | 用途 | 写入方 |
|---|---|---|
| `ams-asset-visible-fields-v1` | 员工可见字段数组 | 管理员配置可见字段 |
| `ams-asset-hidden-values-v1` | `{fieldKey:[隐藏值]}` 值级隐藏 | 管理员值可见性配置 |
| `ams-asset-col-widths-v1` | `{colKey:px}` 列宽（含 `__actions` 等） | 管理员列宽拖拽/键盘 |
| `ams-asset-oa-templates-v1` | 可申请 OA 模板名数组 | 管理员可申请 OA 模板 |
| `ams-asset-custom-fields-v1` | 自定义列 `{key,label,type,options,custom,pos}` | 管理员新增/编辑列 |
| `ams-asset-field-overrides-v1` | 内置列改名/改类型覆盖 `{key:{label,type,options}}` | 管理员编辑内置列 |
| `color-scheme` | light / dark 主题覆盖 | 顶栏主题按钮 |
| `ams-oa-roadmap-done-v1` | 路线图勾选进度（docs/index.html 页面内） | docs 页面 |

## 5. 未完成 / 待办（下一步）

1. **已迁移到后端并验证（本机 PHP + MariaDB 实测通过）**：行数据持久化（资产/历史/配置/成员/模板/审批单/员工 OA 单/附件均落 MySQL）、员工端自定义列与字段覆盖（`assets.html` 已读取后端配置）、员工发起 OA 申请与附件上传（写 `oa_requests` + `attachments`）。
2. **部署到内网服务器待执行**：本机到 `192.168.1.86:22` 不通，需在内网服务器执行 `git pull` + `sudo DB_ROOT_PASS=... bash deploy/deploy-backend.sh`，并在宝塔站点启用 PHP-FPM 与内部文件禁用规则（详见 `docs/deploy.md`）。
3. **审批流联动（后端已预留表结构，前端未全部联动）**：员工新提交的申请写入 `oa_requests`（`visible_in_approvals=0`，在 `index.html` 的「OA 单进度」可见）；管理员「我的审批」只显示 `visible_in_approvals=1` 的单据，管理员同意/驳回后尚未回写员工端 ticket 的步骤/状态（后续需按模板 flow 生成步骤并把新申请推入对应审批人列表）。
4. **飞书 OAuth 登录、通讯录同步、RBAC、服务端鉴权**：尚未实现，当前 API 无鉴权，仅适合内网/演示环境；`同步飞书通讯录` 仍为演示提示。
5. **附件**：员工端可上传并在 `attachments` 记录，管理员端审批单暂未展示附件列表/下载入口；后续可在审批详情中列出 `attachments`。
6. **可选打磨**：多选/人员面板自动定位（视口边缘）、移动端适配、键盘 F2 进入编辑、OA 模板版本历史查看界面等。

## 6. 沟通与工作约定

- 回复用中文，简洁；代码改动保持最小必要，遵循现有设计系统（CSS 变量 `--ink/--muted/--soft/--accent/--paper/--surface`、圆角 6–12px、等宽字体用于技术字段、橙色 `--accent` 仅做焦点强调）。
- **按钮与下拉列表 UI 约定**：后续任何新增或修改的按钮、下拉列表都必须做好 UI 优化和美化（统一圆角/间距/图标、hover/active/focus-visible 反馈、阴影过渡；下拉使用带勾选与避让视口的自定义菜单，不使用浏览器原生 datalist/confirm）。
- 单文件原型页面，不要引入构建依赖；外部库通过 CDN 动态加载（SheetJS）并在失败时降级。
- 修改后使用 Chrome（Playwright + 本机 Chrome `executablePath`）实测关键交互，再清理 `diagrams/` 下的临时测试脚本与截图。
- 发现用户交互缺陷时先复现根因，再用最小补丁修复。
- 每次重要改动后询问是否提交并推送（GitHub 直连偶发失败，用 `git -c http.version=HTTP/1.1 push` 重试）。

## 7. 版本号约定

- 管理员控制台右上角显示当前版本（`prototype/admin.html` 中 `#app-version`，编辑页眉里的版本徽标文本即可）：2026-12-18 起为 **v1.01**（原 v1.00），之后每次更新版本号 +0.01；表格性能优化更新后为 **v1.02**，去掉 Admin console 与全列可删除更新后为 **v1.03**，员工端文案清理与组织 UI 优化后为 **v1.04**，文案「OA」改「审批」后为 **v1.07**，审批模板分类/删除与选择审批对话框后为 **v1.08**，模板说明编辑与按钮/下拉 UI 优化后为 **v1.09**，模板改名与移除英文小标题后为 **v1.10**，自定义角色/跨组织审批/审批人类型/表单选项分流/发起审批同步后为 **v1.11**，开关/跳过节点/条件字段收敛/部门选择对话框修复后为 **v1.12**，指定人全组织可选与发起审批动态表单后为 **v1.13**，资产选择下拉优化后为 **v1.14**，资产多选与资产操作节点后为 **v1.15**，资产操作节点增删资产与使用人联动后为 **v1.16**，删除审批配置「审批能力架构」卡片后为 **v1.17**，删除「我的审批」顶部统计卡片后为 **v1.18**，资产操作添加资产支持搜索后为 **v1.19**，审批意见栏与流程展示后为 **v1.20**，图文/截止时间字段与权限管理后为 **v1.21**，文字+图片多行文本与粘贴/拖拽导入图片后为 **v1.22**，审批附件预览与实时提醒后为 **v1.23**，条件分支判断字段多选后为 **v1.24**，权限管理/审批日志表格统一后为 **v1.25**，条件分支比较值多选/自定义后为 **v1.26**，抄送节点与抄送接收流程后为 **v1.27**，模板复制与可发起范围后为 **v1.28**，审批列表完整申请信息与卡片美化后为 **v1.29**，抄送已读归档与员工撤销审批单后为 **v1.30**，资产借用管理与表格筛选查找后为 **v1.31**，员工端抄送实时同步、缺失抄送记录自愈与进行中展示修复后为 **v1.32**，申请人本人抄送在员工端进行中展示至已读后为 **v1.33**，资产台账 HTTP 环境下 Ctrl+V 原生粘贴兼容后为 **v1.34**（约定：后续任何按钮与下拉列表 UI 均需优化美化），首页两卡片上下布局、批量改部门下拉与选项按数据列表更新后为 **v1.05**，OA 节点式流程图与流程运行时实现后为 **v1.06**。
