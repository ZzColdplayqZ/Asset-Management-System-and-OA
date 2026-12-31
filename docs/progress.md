# 交接文档 · AMS·OA 原型开发进度

> 用途：对话上下文交接（配合 `/summarize` 或新建会话使用）。新会话请先 `@docs/progress.md` 再继续工作。
> 最后更新：2026-12-29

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
- 内容（v1.05 起）：仅保留「正在使用设备」（原名「已申请使用设备」，v1.47 改名；3 台，含即将到期高亮）与「OA 单进度」（4 张单，进行中/已结束筛选，可展开步骤条与审批历史、驳回意见）两张卡片，单列上下排列（首屏由顶部操作区「发起 OA 申请」「资产检索」按钮进入申请对话框与 assets.html）；OA 入口卡片与资产检索入口卡片已删除；首页不再一次性渲染资产检索列表。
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
- **我的审批**：单行紧凑统计条（待我审批/我已审批/今日新增/平均处理时长），待审批/我已审批分段筛选，审批卡片（类型标签、申请人/部门/提交时间、同意/驳回/转交/展开详情 + 审批历史），同意/驳回后统计、徽标、筛选即时刷新（加急标记已在 v1.56 取消）。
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
- `index.html`：正在使用设备（使用人=当前用户且状态为使用中/借出的资产）、OA 单进度（后端 `tickets`，支持动态渲染/筛选/折叠/进度条/附件展示）、资产检索列表均由后端渲染；发起 OA 申请会先上传附件（`uploads.create`，存 `backend/storage/uploads`，≤20MB，白名单扩展名）再创建申请单并即时插入列表；设备「查看详情」弹出按员工可见字段展示的详情对话框，「查看全部设备」跳转 `assets.html?user=<当前用户名>` 自动筛选。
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
- 管理员入口权限（2026-12-17）：只有拥有「系统管理员」或「资产管理员」角色的登录用户可见「管理员模式」入口（`index.html`/`assets.html` 的 mode-switch 中 admin 链接对其它角色隐藏）；直接访问 `admin.html` 时前端检测会话角色，不满足会被重定向回 `index.html`；后端接口的按角色权限校验已在 v1.55 补齐（见下）。
- 资产导入组织匹配（2026-12-17）：导入表格（CSV/TSV/JSON/XLSX）时按「使用人」姓名匹配组织成员（`MEMBERS`）——组织内姓名唯一 → 直接匹配并把该资产「归属团队」更新为成员部门；若存在多个同名成员 → 弹出「选择要绑定的同名成员」对话框，逐个下拉选择成员（也可选不绑定），确认后按所选成员部门更新归属团队；组织内无该姓名 → 保留导入的归属团队；取消对话框则不写入任何资产。
- 超级管理员（2026-12-18）：`prototype/login.html` 增加「超级管理员登录」表单（账号/密码），调用 `POST auth.local_login`（默认 `admin / admin123`，密码 bcrypt 存于 `app_settings.super_admin` 并首次请求自动创建；可用环境变量 `AMS_SUPER_ADMIN` / `AMS_SUPER_ADMIN_PASSWORD` 或 `backend/config.php` 的 `super_admin_username` / `super_admin_password` 调整）。该账号不写入 `members` 表，因此「组织管理」不可见；会话角色包含「超级管理员 / 员工 / 审批人 / 资产管理员 / 审计员 / 系统管理员」，管理端入口与权限全部可见；可跳过 Portal 认证直接登录。
- 组织管理增强（2026-12-18）：可手动「添加部门」（写入 `org_depts`）、勾选多个部门批量删除（写入 `org_hidden_depts`，部门下成员变未分配）；成员行可拖动到部门上更换部门（写入 `org_dept_overrides` 覆盖部门）；成员可手动「添加成员」（姓名/拼音/手机号/部门/管理员勾选）；成员表去掉「岗位」列；系统角色简化为 员工 / 管理员（旧角色在后端与前端加载时自动归一化），admin 入口按「管理员 / 超级管理员」判断。
- 已知限制：生产需保证后端可见客户端真实 IP（不能用 frp TCP 转发）；`deploy/portal/logonSuccess.htm` 的 `AMS_API` 需按环境修改；既有线上 `backend/config.php` 需补充 `portal_*` 配置（`auth_required` 默认已为 true）。
- 管理员端页眉（2026-12-19，v1.03）：去掉左上角 `Admin console` 字样及其前的 `/` 分隔符，品牌 AMS·OA 后直接接 01–04 管理导航；资产台账所有列（含内置列）均支持右键「删除列」。
- 员工端文案与组织管理 UI（2026-12-19，v1.04）：`index.html` 去掉页眉「工作台」及页面底部 `AMS·OA 用户主界面 · Portal 认证登录 / prototype / user-home` footer，移除各卡片与对话框英文小标题（User Home / My devices / OA entry / OA progress / Asset search / New OA request）；`assets.html` 移除 `Request to use` 小标题；「添加部门」按钮改为橙色主按钮带加号图标，点击弹出应用内对话框（`#add-dept-dialog`，输入名称后回车/点击添加，校验空名称/系统保留/重复）；「添加成员」对话框部门字段改为自定义下拉选择器（`.dept-picker`，可输入过滤、点击选项、↑↓ + 回车、Esc 关闭，也可直接输入新部门名）。
- 内网 IP 免登（Portal 在线表 SSH 采集）、管理端 07 系统配置（v1.57）：
  - 管理端新增「07 系统配置」面板（`#panel-config`，权限 `config.manage`，仅管理员可见）：维护 Portal 登录跳转规则（IP 网段 CIDR → Portal 登录页 URL，支持增删改与备注，按掩码最长匹配）及默认跳转地址；配置 H3C 防火墙 SSH 采集（地址/端口/用户名/密码/私钥路径/采集命令/超时/最小刷新间隔/额外 SSH 参数，密码不回显、留空不修改）；提供「保存配置并立即拉取在线表」按钮并显示在线表状态（更新时间/在线人数/是否过期/SSH 是否已配置）。默认规则：`10.21.0.0/16 → http://auth12.qlcs.com/portal`、`10.20.0.0/16 → http://auth21.qlcs.com/portal`（按 H3C 在线表实际地址 10.21.202.x / 10.21.206.x 修正为 /16；如需更细网段可在面板中改成 /24）。
  - Portal 在线表采集（`Store::refreshPortalOnlineTable`）：进入登录入口时通过 SSH（`sshpass` + `ssh -tt`，支持私钥；`screen-length disable` 后执行 `display portal user all`，可配置超时/最小间隔/额外参数）刷新在线表；解析 `Username / State / MAC IP VLAN Interface` 分块，仅保留 `State: Online` 的 `IP → 账号/接口` 映射；写入 `backend/storage/portal_online.json`（`_meta.updated_at/updated_ts/total` + `users`），文件锁 + 最小间隔节流 + 原子替换；有效期 120 秒；`auth.portal_login` 票据核验兼容新旧格式。
  - IP 免登流程（`backend/index.php`）：`auth.ip_entry`（已有会话直接进入；否则刷新在线表，命中当前 IP → 生成一次性确认令牌并跳 `prototype/ip-confirm.html?token=...`；未命中 → 按 IP 网段规则 302 跳转对应 Portal 登录页，无规则用默认地址，仍未配置回登录页并提示）；`auth.ip_candidate`（返回脱敏姓名/部门/岗位/Portal 账号，未绑定成员返回提示）；`auth.ip_confirm`（校验令牌 + 来源 IP + 当前在线状态 + 成员未离职，创建会话并清理 Cookie）；`auth.ip_reject`（作废令牌、写入浏览器会话级拒绝 Cookie `ams_ip_deny_user`，跳转对应网段 Portal 登录页）；成员匹配不自动建档（`findExistingMemberByPortalUsername`：portal_account → 姓名 → 拼音，歧义/未绑定提示联系管理员）；`portal.refresh`（管理员立即强制刷新并返回状态）。
  - 退出/重试：`auth.logout` 写入 `ams_ip_suppress` 会话 Cookie，退出后入口页不再立即自动免登；`login.html` 提供「重新检测 Portal 登录」（`auth.ip_entry&retry=1`，清除抑制/拒绝 Cookie 后重新检测）与按当前 IP 生效的「前往 Portal 认证」链接；`auth.portal_login` / `auth.local_login` / 确认进入成功后清除抑制与拒绝 Cookie。`state` 未登录与已登录均返回当前 IP 对应的 `portalLoginUrl`；非管理员不返回 `portalSsh` / 跳转规则等管理配置。
  - 前端：新增 `prototype/ip-confirm.html` 确认页（脱敏姓名 + 部门 + 岗位 + Portal 账号；「进入工作台」/「不是我，切换账号」；未绑定成员只显示提示与切换按钮；过期/失效显示重新检测）；`api.js` 未登录员工页面跳转 `auth.ip_entry`，管理员页保留 `login.html` 超级管理员登录；Nginx 根路径 `/` 与 `/index.html` 改为跳转 `auth.ip_entry`（`deploy/nginx/asset-oa.conf` 与 10.20.1.9 服务器配置同步）。服务器需安装 `openssh-client`、`sshpass`，并在 `07 系统配置` 填入 H3C 防火墙 SSH 信息后生效。
- 统一登录入口与单设备单账号（v1.70）：
  - 现象与根因：同一设备用 `http://10.20.1.9` 与 `http://auth.qlcs.com` 可分别登录两个不同账号并同时存在。服务器 Nginx 同时服务这两个主机名，未做统一域名跳转；`ams_session` Cookie 为 host-only，两个主机各自保存登录 Cookie；`sessions` 无设备约束，`Store::createSession` 只增不删；前端页面把启动时的登录人固化，账号变化后不刷新。
  - 统一入口：`backend/src/bootstrap.php` 新增 `canonical_host` 配置（默认空、回环地址豁免）、`backend/config.example.php` 加说明；`backend/index.php` 入口在配置非空且 Host 既非规范域名也非 `127.0.0.1/localhost` 时 302 到 `http(s)://canonical_host[:非80/443端口]` + 原 `REQUEST_URI`；新增 `prototype/canonical-host.js`（非回环 IPv4 访问时跳到 `http://auth.qlcs.com` 同路径，保留非80端口），在 `login.html`、`ip-confirm.html`、`index.html`、`assets.html`、`admin.html` 的 `<head>` 同步引入；`deploy/nginx/asset-oa.conf` 补充可选 Nginx 跳转说明。
  - 单设备单账号（按客户端 IP）：`Store::createSession` 在事务内先删除同 `client_ip` 且 `member_uid` 不同的旧会话再插入新会话（同账号多会话保留），`sessions` 表新增 `idx_sessions_client_ip`（`schema.sql` 与 `ensureAuthSchema` 幂等补索引）；`requests.poll` 响应新增 `session`（`stripMemberSecret`）。
  - 前端会话身份监视：`index.html` 轮询发现 `session.uid` 变化即刷新；`admin.html` 记录初始 `uid`，`requests.poll` 返回 401 跳 `login.html?next=…`、`session.uid` 变化则刷新（非管理员角色按现有逻辑跳回员工主页）；`assets.html` 新增 5 秒 `auth.me` 监视（401 走 `auth.ip_entry`，`uid` 变化刷新）。
  - 验证：新增 `.devtools/test-single-session.php` 16 项全部通过（同 IP 登录不同账号顶掉旧会话 401、同账号不顶、不同 IP 互不影响、`requests.poll.session`、canonical_host 302 与回环/规范域名豁免）；`.devtools/cdp-single-session.ps1`（配合 `.devtools/helper-session.php`）验证 5 个页面均引入 canonical-host.js、跳转逻辑、管理端 401 跳登录、管理端/员工主页/资产检索在会话账号变化后自动刷新或跳转且无 JS 错误；回归 `test-member-password.php` 28 项、`test-config-backup.php` 37 项、`cdp-org-password.ps1`、`cdp-config-backup.ps1`、`cdp-login-unbound.ps1`、`cdp-ui-audit.ps1` 通过（测后已恢复本地数据库、`backend/config.php` 与 `portal_online.json`）。
  - 部署约定：服务器 `/var/www/ams/backend/config.php` 需配置 `'canonical_host' => 'auth.qlcs.com'`；已部署并清理同 IP 重复旧会话。
- 全站 UI 审查与优化（v1.69，覆盖 `login.html`、`ip-confirm.html`、`index.html`、`assets.html`、`admin.html`、`docs/index.html`，桌面 1440/1280、平板 1024、手机 390）：
  - 跨页面统一：`--rule-solid` 交互边框对比度提升至 ≥3:1；登录/确认页补齐 `meta[name="color-scheme"]` + `:has()` 主题强制规则（与 docs 切换的深浅色一致）；输入框/焦点统一 2px accent 外环；`.visually-hidden` 恒裁剪不再在聚焦时撑破布局；按钮/图标按钮/标签/摘要等在窄屏提升触控命中区（主按钮/次按钮/菜单项 ≥44px）；toast 改为 `popover="manual"` top-layer 方案，打开 `<dialog>` 时仍显示在最上层，错误提示 `role="alert"` 5 秒，popover 不可用时回退挂载到打开的 dialog 内。
  - 登录页与 IP 确认页：未绑定结果面板 `role=status` 只包状态文本、返回登录恢复标题/焦点；消息区 `role=alert`；表单校验失败聚焦字段并 `aria-invalid`、输入时清除；确认页修复主按钮 hover 白底白字，长账号 `overflow-wrap:anywhere`，异步状态 `aria-busy` 与按钮 loading 文案。
  - 员工主页 `index.html`：桌面恢复 12 栏两卡并排（`.span-7`/`.span-5`）；上传框改为 1px 隐藏输入 + `:focus-within` 聚焦环；审批表单提交防重、loading 文案、必填 `aria-required`、字段内联错误与 `aria-invalid/aria-describedby`，失败保留输入；资产下拉 `aria-activedescendant`；四个对话框 `100dvh` 限制高度与遮罩点击关闭；窄屏顶栏换行、日期范围纵向堆叠。
  - 资产检索 `assets.html`：`.wrap` 最大宽 1320 与主页对齐；表格键盘导航仅在焦点位于表格容器时接管、不再拦截 Tab，支持 Enter/F2 进入网格；右键菜单首项聚焦与 ↑↓/Home/End/Esc 导航；≤760px 取消操作列粘性并放大筛选/芯片触控区；申请使用对话框 `100dvh`、提交防重与失败保留；平台快捷键文案兼容 Mac。
  - 管理端 `admin.html`：窄屏顶栏换行不溢出；组织页 ≤1080 面板整体滚动、卡片自适应高度（1024 下部门/角色/成员表不再被压扁）；成员密码默认掩码 `••••••••` + 「查看」切换，搜索不再匹配明文密码，角色编辑/添加成员密码框改 `type=password` + 显示切换；删除角色/部门/批量成员/防火墙/网段规则统一走应用内确认对话框 `#app-confirm-dialog`；流程设计器节点/分支/提交节点键盘可聚焦（Enter/Space 选中），属性面板 ≤980 改底部抽屉并启用遮罩与 `role=dialog`，字段行可键盘选中并显示操作按钮，步骤/控件库/历史 Tabs 支持方向键 roving，审批人列表由 listbox 改为原生复选列表并保持焦点；资产台账与数据表单键盘/焦点作用域收敛并支持数据表单单元格方向键 + Enter/F2 编辑；审批日志 ≤1280 保留全部 10 列改为横向滚动，列数动态统计；07 配置防火墙字段补齐 `label for`/id，新增「仅保存配置」按钮与「有未保存的修改」状态；12 个表单类对话框改为 `closedby="none"`；清理 `.page-foot` 等死样式。
  - 文档页 `docs/index.html`：移动端章节导航横滑 + 当前项自动居中；路线图阶段按钮支持再次点击收起、窄屏展开后滚动并聚焦详情；进度保存 350ms 防抖并显示「正在保存…/已保存/保存失败，点击重试」；甘特图补读屏阶段/周次说明；触控区提升。
  - 验证：无头 Chrome 多视口脚本 `.devtools/cdp-ui-audit.ps1`（6 页面 × 4 视口，全页面无 JS 错误、无页面级横向溢出、管理端 7 面板切换正常）、`.devtools/cdp-ui-behavior.ps1`（对话框内 toast 顶层可见/alert/自动消失、流程节点键盘与抽屉遮罩、配置删除确认取消与保存、docs 手风琴与保存状态、登录页未登录与深色主题一致）全部通过；回归 `.devtools/cdp-org-password.ps1`（掩码/查看、密码框显示切换、确认对话框、搜索不含密码）、`.devtools/cdp-login-unbound.ps1`、`.devtools/cdp-config-backup.ps1` 通过；后端 `.devtools/test-member-password.php` 28 项、`.devtools/test-config-backup.php` 37 项通过（测试后已恢复本地数据库与 `config.php` 并删除临时 mock 文件）。
- 系统配置新增配置导出/导入与数据备份/清除（v1.68）：
  - 后端新增接口（`config.manage` 权限）：`GET config.export` 导出所有配置（`format: ams-config`，`data.templates` 审批模板与流程、`data.dataForms` 数据表单配置、`data.config` 资产字段/自定义列/可见性/隐藏值/列宽/可申请模板/组织部门与自定义角色/Portal 网段规则与完整 SSH 采集配置、`data.members` 组织成员与角色）；`POST config.import` 导入配置（支持完整导出对象、仅含 `templates/dataForms/config/members` 数据对象或直接配置字段对象，导入前校验格式/模板/成员，按模板→数据表单→配置→成员覆盖对应项）；`GET backup.export` 备份所有数据（`format: ams-backup`，导出 `members/member_roles/oa_templates/oa_template_versions/oa_requests/oa_request_logs/oa_cc_receipts/assets/asset_history/asset_custom_fields/asset_field_overrides/permission_records/asset_loan_records/app_settings/attachments` 15 张表原始行，含 `counts`；附件文件需另行备份 `backend/storage/uploads`）；`POST data.clear` 清除所有数据（需 `confirm=CLEAR_ALL`；清空全部业务数据与配置并删除附件文件，保留 `super_admin` 登录凭据与当前超级管理员会话，清除其他会话/Portal 票据/IP 免登令牌）。
  - 管理端 07 系统配置新增「配置导出导入与数据管理」卡片：`导出所有配置`（下载 `AMS_配置_时间.json`）、`导入配置`（选择 JSON → 预览模板/数据表单/配置/成员数量 → 确认导入并刷新页面）、`备份所有数据`（下载 `AMS_数据备份_时间.json`，提示敏感信息与附件文件）、`清除所有数据`（危险区样式；弹出确认对话框展示清除范围，必须勾选“已知晓并已备份”才可点击确认清除，完成后刷新）。
  - 验证：`.devtools/test-config-backup.php` 37 项通过（导出结构/备份 15 表/未登录 401/格式校验/配置覆盖还原/无确认或错误确认 400/清除后为空且超级管理员会话与登录保留/清除后导入配置恢复而未恢复业务数据）；无头 Chrome `.devtools/cdp-config-backup.ps1` 验证卡片渲染、导出配置与备份下载文件名及提示、导入文件预览与确认后数据保持（9 成员/4 模板/10 资产）、清除对话框勾选启用与关闭；测试后本地数据库已用备份恢复。
- 未绑定 AMS 成员提示改为结果视图（v1.67）：`prototype/login.html` 新增 `#portal-result` 结果面板（绿色对勾图标 + 大号加粗绿色标题「网络成功登录」+ 说明「账号「xxx」未绑定 AMS 成员，如需绑定请联系网络管理员。」+「返回登录」按钮）；`auth.portal_direct_login` 返回 `unbound` 时隐藏网络账号登录表单 `#portal-login-form`、登录标题、修改密码表单与超级管理员登录，仅展示该结果面板并聚焦「返回登录」；点击「返回登录」恢复登录界面并清空密码输入。无头 Chrome 验证表单隐藏、标题字号 26px/700 绿色醒目、说明文案正确、返回登录可恢复。
- 网络登录成功但未绑定 AMS 成员提示调整（v1.66）：登录页输入网络账号密码通过防火墙认证并上线后，若账号未绑定 AMS 成员，`auth.portal_direct_login` 不再返回 403 错误，而是返回 `{ok:false, unbound:true, networkLoggedIn:true, portalAccount, error:'网络成功登录，账号「xxx」未绑定 AMS 成员，如需绑定请联系网络管理员。'}`（不创建 AMS 会话、不退出防火墙网络认证，设备可正常使用网络）；`login.html` 对 `unbound` 响应直接以提示样式展示该文案（不添加「登录失败：」前缀，也不追加原网络认证已断开提示）；`auth.ip_candidate` 未绑定提示与 `ip-confirm.html` 兜底文案同步为同一表述。
- 组织成员允许同名同网络账号并按保存密码区分（v1.65）：
  - 组织管理：「入职手机号 / 手机号」全部改为「密码」——搜索框提示、下载/导入模板列（`姓名,拼音,密码,部门`，导入兼容旧「手机号/phone」列名）、表格列头「成员 / 密码」与行内「密码：… / 未配置密码」、角色编辑对话框 `#role-password`、添加成员 `#add-member-password`、批量/导入相关文案；去掉 11 位手机号校验与密码唯一/重复校验，添加成员与导入不再拦截同名或同 Portal 账号，移除 Portal 账号唯一性校验；成员按行 key（`m:uid` / `d:asset:使用人`）勾选/拖拽/批量操作，修复同名成员互相覆盖；同名成员部门覆盖按 `uid:xxx` 区分；`members.save` 以 `password` 字段写入后端（兼容旧 `phone`）。
  - 后端：`members.phone` 列（自动扩容至 `VARCHAR(128)`，注释更新为 Portal 网络账号密码）继续存储密码，`fetchMembers`/`memberRowToArray`/`state` 返回 `password`（管理员可见；非管理员成员列表与会话用户去掉密码）；`saveMembers` 取消 Portal 账号/手机号唯一校验；新增 `Store::normPassword`、`saveMemberPassword`、`findMembersByPortalAccount`；`findExistingMemberByPortalUsername($username, $password)` 收集全部同 `portal_account`/同名/拼音候选，候选多个时与后端保存的密码精确比对（区分大小写）选出唯一成员：唯一命中登录、全部不匹配返回 `password_mismatch`（提示联系管理员在「组织管理」中配置密码）、命中多个或无密码返回 `ambiguous`；唯一候选直接匹配。
  - 登录：`prototype/login.html` 提交 `auth.portal_direct_login` 时携带本次输入的 `password`；`auth.portal_direct_login` 刷新在线表核验上线后按账号+密码匹配成员，成功时调用 `saveMemberPassword` 把本次登录密码写回成员（每次登录更新）；未匹配提示联系管理员配置密码；`auth.ip_entry` 遇到重复账号在线时跳转 `login.html?multi_account=1` 引导输入账号密码区分；`auth.portal_login` 旧票据流程的 `resolvePortalMember` 同步按密码区分并更新；`auth.ip_candidate`/`auth.ip_confirm` 文案更新；`schema.sql`/`seed-data.php`/`PortalMatcher.php` 注释与字段同步。
  - 验证：本地接口测试（`.devtools/test-member-password.php`，临时 `dev_test_ip` + `portal_ssh_mock_file`，测后已移除）25 项通过：同名同账号两成员按各自保存密码登录、密码未匹配提示联系管理员、登录后回写新密码、管理员改密后旧密码失效、大小写精确匹配、两成员密码相同无法区分、IP 入口重复账号转登录页、旧票据流程按密码命中；无头 Chrome（`.devtools/cdp-org-password.ps1`）验证组织管理文案全部改为「密码」、同名同 Portal 账号多成员渲染/编辑/添加/搜索/批量删除及后端同步均正常。
- H3C Portal 自定义页面改为纯跳转页（v1.64）：`deploy/portal/` 下 `logon.htm`、`logonFail.htm`、`logonSuccess.htm`、`modify.htm`、`online.htm` 及 `H3C_Portal_AMSOA.zip` 内全部 `.htm` 统一替换为仅含 `meta refresh` + `location.replace` 的跳转页，固定跳转 `http://auth.qlcs.com/`（保留手动链接兜底），不再包含登录/改密表单；网络账号登录与修改密码统一在 AMS 登录页完成。需在防火墙放行 `auth.qlcs.com` 免认证避免循环跳转。
- 07 系统配置「登录跳转规则」卡片改为 IP 网段 ↔ Portal 服务器映射展示（v1.63）：卡片标题改为「IP 网段与 Portal 服务器对应关系」，每条规则以「IP 网段输入框 → Portal 服务器地址输入框 + 备注 + 删除」映射行展示，下方带「对应 Portal 提交地址（…/logon.cgi）」预览与格式校验提示；默认地址整合为虚线「未匹配以上网段（默认）→ 默认服务器地址」映射行；保留原有增删改、自动保存/自动同步、后端网段规则匹配、登录/改密使用对应服务器等全部功能。无头 Chrome 验证 3 条规则与默认地址映射及提交地址预览与配置完全一致。
- 已在线设备密码重新验证登录（v1.62）：登录页在 `auth.portal_login_precheck` 返回当前设备已在线时，先向防火墙 `logon.cgi` 提交 `PtButton=Logoff` 断开原网络认证，轮询 `auth.portal_login_precheck&force=1`（强制刷新在线表）确认离线后，再用本次输入的网络账号密码提交 `PtButton=Logon`，最后由 `auth.portal_direct_login` 刷新在线表核验上线并建立 AMS 会话；密码错误时消防墙不会让该设备上线，登录失败并提示原网络认证已断开可重试。离线设备仍直接提交账号密码认证。`auth.portal_login_precheck` 新增 `force=1` 强制刷新在线表参数。
- 修复已在线设备任意密码可登录（v1.61）：根因是设备已通过防火墙 Portal 在线时，`auth.portal_direct_login` 只依据在线表核验 IP/账号，无法判断本次密码是否正确（防火墙对已在线 IP 任意密码提交都会保持在线）。新增 `GET auth.portal_login_precheck`：登录页提交前先刷新/检查当前 IP 是否已在 Portal 在线表，已在线时直接拒绝密码登录并提示「当前设备已通过网络账号「xxx」在线，无需输入密码登录；请重新打开 AMS 入口在登录人确认页进入，或先在防火墙断开网络认证后再使用密码登录」；`auth.portal_direct_login` 也增加登录前在线检查作为服务端兜底，拒绝时不创建会话。离线设备仍走「浏览器直发网段对应 logon.cgi → 刷新在线表确认上线」的真实认证流程。
- 登录页文案精简与网络账号命名（v1.60）：`prototype/login.html` 移除顶部说明段落、底部提示与「重新检测 Portal 登录」「重新加载」按钮及其事件；「Portal 账号 / Portal 密码 / 修改 Portal 密码」统一改为「网络账号 / 网络密码 / 修改网络密码」；登录账号输入框占位提示改为「默认为姓名拼音」，密码输入框占位提示改为「默认为入职手机号码」；`auth.portal_direct_login` / `auth.portal_change_password` 的提示文案同步改为网络账号/密码表述。
- 登录页集成 Portal 登录与修改密码（v1.59）：
  - 按客户端 IP 网段解析目标 Portal 认证服务器：复用 `Store::portalLoginRedirectUrlForIp`（网段规则最长前缀 → 默认 Portal 地址 → `config.php` 的 `portal_login_url`）与 `ams_effective_portal_login_url`；新增 `ams_portal_logon_url` 由 Portal 基地址推导 `logon.cgi`（如 `10.21.0.0/16 → http://auth12.qlcs.com/portal/logon.cgi`、`10.20.0.0/16 → http://auth21.qlcs.com/portal/logon.cgi`、`192.168.0.0/16 → http://192.168.0.1/portal/logon.cgi`）；`state`（未登录/已登录）新增返回当前用户网段对应的 `portalLogonUrl`，同时保留 `portalLoginUrl`。
  - `prototype/login.html` 新增「Portal 账号登录」主表单与内联「修改 Portal 密码」面板（不跳转防火墙页面、移除「前往 Portal 认证」链接）：登录表单显示当前网段 Portal 服务器地址，浏览器以 `fetch(portalLogonUrl, {mode:'no-cors', body: PostForm(PtUser/PtPwd/PtButton=Logon)})` 直接提交到对应 Portal 服务器，再调用新接口 `auth.portal_direct_login` 强制刷新在线表并核验本机 IP 在线账号、匹配成员（`findExistingMemberByPortalUsername`）后创建会话直接进入工作台；未配置规则/默认地址时提示管理员在 07 系统配置填写并禁用提交。
  - 修改密码面板校验必填与两次新密码一致后调用 `auth.portal_change_password`，后端按客户端 IP 网段推导目标 Portal 服务器并从服务端 POST `logon.cgi`（`PtUser/PtOldPwd/PtNewPwd/PtReNewPwd/PtButton=Modify/PtIsJson=True`），解析 GBK/UTF-8 JSON（`errCode/redirect/errInfo`）返回防火墙真实错误文案（如「旧密码不正确。」）或成功提示；成功后清空密码回到登录表单并预填账号。
  - 取消 Portal 外跳：`auth.ip_entry` 离线时 302 到 `prototype/login.html?portal_required=1`；`auth.ip_reject` 返回 `prototype/login.html?ipdenied=1`；已在线 IP 仍进入 `ip-confirm.html` 确认页；原 `auth.portal_ticket`/`auth.portal_login` 回跳流程与超级管理员登录保留。
  - 管理端 07 系统配置：规则说明改为「Portal 认证服务器地址」，每条规则及默认地址实时预览推导出的 `logon.cgi` 提交地址（`portalLogonPreview` / `portal-default-logon-preview`）。
  - 本地测试：`.devtools/test-portal-integration.php` 覆盖多网段解析（10.21/10.20/192.168/默认）、取消外跳、`auth.portal_direct_login`（成功/409/401）及 `auth.portal_change_password`（经 192.168.0.1 返回「旧密码不正确。」）共 13 项全部通过；无头 Chrome CDP 实测登录页渲染、切换修改密码、前端校验、防火墙错误展示、登录失败提示与登录成功直达工作台、管理端规则/默认地址预览。
- Windows 本地部署与 sshpass 兼容（2026-12-31）：新增 `.devtools/local-start.ps1`（监听 `0.0.0.0:8766`，`router.php` 根路径跳转 `auth.ip_entry`）；本机安装 `C:\Users\Public\ams-bin\sshpass.exe`（基于 OpenSSH `SSH_ASKPASS_REQUIRE=force` 的 Windows 版 sshpass，已加入用户 PATH）；`Store::runPortalSshFetch` 兼容 Windows（自动定位 `ssh.exe` / `sshpass.exe`，主机指纹文件改用 `NUL`），实测通过 `admin@192.168.0.1` 采集 `display portal user all` 成功并写入在线表。
- 系统配置 UI 优化、多台 H3C 防火墙采集与刷新策略（v1.58）：
  - `07 系统配置` 面板重构为三张卡片并支持面板内滚动：① Portal 在线表状态（新增强调色状态胶囊：上次更新时间、在线人数、设备上报总数、有效/已过期、下次刷新倒计时、本地模拟采集/防火墙数量；每台防火墙采集结果列表；定时刷新间隔与最小刷新间隔；右上角「立即刷新」）；② 登录跳转规则（带表头的行内编辑表格 + 添加规则 + 默认跳转地址）；③ H3C 防火墙采集（多台防火墙卡片列表，支持「＋ 添加防火墙」、启用开关、删除、按防火墙显示采集成功条数/失败徽标、密码留空沿用已保存密码、高级设置折叠采集命令与额外 SSH 参数）。按钮统一使用现有设计系统样式。
  - 多台 H3C 防火墙：`portal_ssh_config` 升级为 `{targets:[{id,name,host,port,user,password,keyPath,command,timeout,sshOptions,enabled}], minInterval, refreshInterval}`，兼容旧版单防火墙配置与 `config.php` 的 `portal_ssh_*` 键，密码按 target id 保留且不下发明文（仅返回 `passwordSet`）；`refreshPortalOnlineTable` 依次采集所有已启用的防火墙并合并在线用户，`_meta.targets` 保存每台采集结果（成功条数/设备上报/耗时/错误），部分失败时仍写入成功结果并在返回中带 `failed/errors`；在线表状态接口返回 `targetCount/targets/refreshInterval/nextRefreshIn`，在线表有效期随刷新间隔调整（默认 60 分钟 + 2 分钟宽限，至少 120 秒）。
  - 刷新策略：默认每 60 分钟到期自动采集一次（`state`、`requests.poll`、`auth.ip_entry` 通过 `Store::portalAutoRefreshIfDue` 到期触发，文件锁防止并发；`minInterval` 秒为最短刷新间隔）；Portal 认证成功回跳（`auth.portal_login`）时按最小间隔触发一次在线表更新后核验在线记录，并直接 302 跳转到主页，不再经过确认页；管理员可在面板调整定时间隔/最小间隔或点击「立即刷新」强制采集。
  - 本地测试增强：`.devtools/mock-portal` 支持两台模拟防火墙（`portal_users.txt` 6 人 + `portal_users_fw2.txt` 2 人，`config.php` 使用 `portal_ssh_mock_targets`），模拟 Portal 页区分「模拟 Portal 认证（回跳直达主页）」与「IP 免登确认」；`.devtools/test-ip-login.php` 覆盖多防火墙合并、多防火墙配置保存与密码保留、Portal 回跳触发更新直达主页、默认 60 分钟到期刷新等 49 项断言。
- Portal 自定义页面跳转域名固定（2026-12-31）：`deploy/portal/logonSuccess.htm` 与 `online.htm` 的 `AMS_LOGIN_URL` 由旧地址改为固定域名 `http://auth.qlcs.com/prototype/login.html`（文件保持 GBK 编码）；同步更新 `deploy/portal/README.md` 并重新生成完整上传包 `deploy/portal/H3C_Portal_AMSOA.zip`（包含 H3C 默认模板全部 15 个文件与本次改动的 5 个页面）。
- 设备跳转筛选与详情、员工端票单附件、取消加急（v1.56）：
  - 员工端设备交互：`index.html` 卡片「查看全部设备」改为跳转 `assets.html?user=<当前用户名>`（由登录会话动态生成链接），`assets.html` 初始化时解析 `user` 查询参数自动在「使用人」列筛选当前用户（列对员工不可见时回退为关键词搜索）；设备「查看详情」不再弹出演示提示，改为打开 `#device-detail-dialog`，按员工可见字段配置展示该设备信息（读取 `config.visibleFields`、`config.hiddenValues`、`config.deletedFields`、`config.customFields`、`config.fieldOverrides`，离线回退 localStorage 与内置演示资产；被隐藏的值显示「已隐藏」，id 始终显示）。
  - 员工端 OA 单附件：`index.html` 审批单展开面板新增「图片 / 附件」区块，展示 `ticket.attachments`（图片显示缩略图并新窗口打开，其他文件显示下载链接；URL 自动补全 `../backend/...` 前缀），随实时轮询/状态同步更新。
  - 取消加急功能：移除管理端审批卡片的「加急」胶囊与 `.approval.is-urgent` 样式、兜底演示数据中的 `urgent` 字段；后端 `fetchRequests` 不再返回 `urgent`，`saveApprovals` 不再读写 `urgent`，`createRequest` 插入语句移除 `urgent` 列，`schema.sql` 移除 `oa_requests.urgent` 列，`seed-data.php` 移除 `urgent` 字段。
  - 取消审批模板版本历史/回滚界面计划：不实现模板版本历史/回滚界面（仅保留 `oa_template_versions` 发布版本快照与旧单据按发起时版本流转）；已从待办文档中移除该计划。
- RBAC 完善、审批转交与移除编辑资产按钮（v1.55）：
  - 后端 RBAC（`backend/src/Store.php` + `backend/index.php`）：新增角色→权限映射（`allPermissions` / `permissionsForMember` / `memberIsAdmin` / `memberHasPermission`），超级管理员与「管理员」角色拥有全部权限点（`org.manage`、`oa.manage`、`approvals.manage`、`assets.manage`、`dataForms.manage`、`logs.view`、`config.manage`、`roadmap.manage`），员工无管理权限；`members.save` / `templates.save` / `approvals.save` / `assets.save` / `config.save` / `data_forms.save` / `roadmap.save` 改为 `ams_require_permission` 校验，无权限返回 403；`uploads.get` 补登录校验；`state` 与 `requests.poll` 按角色裁剪（非管理员不下发 `approvals` / 权限记录 / 资产借用记录 / 数据表单，成员隐藏 Portal 账号与手机号，模板只下发已发布且可见的模板）并下发 `auth`（`roles` / `permissions` / `isAdmin`）；`requests.create` 强制以当前登录会话为申请人且员工只能发起已发布模板；`requests.decide` 增加审批人身份校验（当前节点审批人、管理员或超级管理员可处理，依次审批需按顺序）并传入管理员参数；管理端入口按 `auth.permissions` 与面板权限隐藏无权限面板；非管理员调用 `fetchRequests(true)` 仅返回本人发起、当前节点审批人或抄送的审批单。
  - 审批转交（`requests.forward` + `Store::forwardRequest`）：管理端「我的审批」点击「转交」弹出转交人对话框（`#forward-dialog`，支持按姓名/部门/岗位/角色/Portal 账号搜索，单选在职成员，本人/申请人/离职成员禁用，可填写转交说明）；确认后后端将当前节点审批人中的操作人替换为被转交人（操作人不在审批人列表时追加，支持管理员代转交），写入步骤 `transfers` 与 `opinions`，重建员工端票单（当前审批人、待处理提示与步骤意见同步更新），并在 `oa_request_logs` 记录「转交审批：由 X 转交给 Y，转交说明：…」；审批卡片审批历史、审批日志表格与详情时间线、员工端票单步骤意见均完整体现；旧版无运行时审批单记录转交日志；离线模式下前端同样写入历史。
  - 取消编辑资产按钮：移除管理端资产详情对话框的「编辑资产」按钮（`#asset-edit-demo`）及其占位点击提示。
- 资产操作节点支持配置默认修改状态（v1.54）：
  - 流程设计中「资产操作」节点配置新增「默认修改状态」下拉（可选状态来自模板「资产选择」字段配置的状态选项，另含「默认取第一个状态选项」空值）；节点新增 `defaultStatus` 字段，流程画布节点摘要同步显示「默认状态：xxx」。
  - 前后端规范化保留 `defaultStatus`（`normalizeFlowNode`、`normalizeFlowGraph`、`prepareFlowRuntime` 生成的 `assetOp` 步骤及 `fetchRequests` 返回的 `assetOp.defaultStatus`）。
  - 管理端「我的审批」资产操作面板：待操作资产的「操作后使用状态」默认选中节点配置的 `defaultStatus`（若该状态有效），未配置或状态不在选项内时回退为状态选项第一个；新添加的资产同样应用默认状态，并据此默认带出使用人（改为在库清空、使用中/借出默认申请人）。
- 数据表单导入导出与审批日志导出（v1.53）：
  - 数据表单工具栏新增「导入表格」（支持 CSV / TSV / TXT / JSON / XLSX / XLS）与「导出 Excel」按钮；导出当前数据表单（若存在搜索/列筛选则导出当前筛选结果）为 `.xlsx`（SheetJS CDN）并在离线时回退 CSV，文件名 `数据表单_<表单名>_YYYYMMDD`，自动设置列宽。
  - 数据表单导入按表头名称（其次列 key，大小写不敏感）匹配现有表头，未匹配的表头自动新增列（`dfUniqueColKey` + 空文本列），逐行追加数据行（自动生成行 id，保留含逗号等引号字段，过滤全空行）；JSON 支持对象数组并合并所有对象的 key 作为表头；导入后更新表单时间并触发 `dataForms` 自动同步。
  - 审批日志头部新增「导出 Excel」按钮，按当前筛选/搜索结果导出 9 个日志列（审批单号、类型、标题、申请人、组织、提交时间、审批结果、当前节点、审批记录；审批记录按时间线逐行换行拼接），文件名 `审批日志_YYYYMMDD`，无结果或筛选结果会在提示中说明。
  - 新增公共导出方法 `exportAoaTable()`（xlsx via SheetJS / CSV 离线回退、文件名日期戳、下载 blob 封装），统一数据表单、审批日志新导出逻辑。
- 员工工作台问候语实时更新（v1.52）：`index.html` 顶部标题问候语改为按浏览器本地时间实时计算并在每分钟整点自动刷新（同时监听 `visibilitychange` / `focus` 立即刷新）：5–9 点「早上好」、9–12 点「上午好」、12–14 点「中午好」、14–18 点「下午好」、18–23 点「晚上好」、其余「夜深了」；保留当前登录人姓名与句末橙色句点，替换原先静态「早上好，周子健」文案逻辑。
- 审批节点进度与审批卡片 UI 优化、超级管理员全量审批（v1.51）：
  - 员工端审批单进度节点：展开面板改为横向流程轨道（28px 状态圆点：已完成实心对勾、当前橙色双环发光、待处理虚线空环、已驳回虚线叉；节点间 2px 圆角连接线 + 箭头，已完成段渐变加深），步骤数不再固定 4 列按实际节点自适应；步骤状态标签改为胶囊、当前步骤带 `aria-current="step"`，审批意见卡片化；≤820px 自动切换为纵向时间线（连续竖向连接线 + 左侧节点 + 右侧内容），修复窄屏下连接线消失的问题。
  - 管理端「我的审批」卡片：圆角 14px 卡片阴影与悬停反馈，渐变头部、头像/标题/类型标签/元信息层级优化；申请说明改为橙色左边框浅底提示条；申请信息区块改为圆角内嵌面板（标题栏 + 虚线分隔 + 申请项计数胶囊），字段卡片带状态圆点与悬停反馈、更清晰的标签/数值层级，长文本宽字段单独排版；审批意见区卡片化、操作按钮高度与主按钮阴影优化。
  - 超级管理员全量审批：后端 `fetchRequests(true)` 对 `superAdmin` 返回全部 `oa_requests`（含进行中的员工申请、旧版无 `_runtime` 单据与已处理记录），`ccOnly` 对超级管理员恒为 false；`decideRequest` 新增 `$actorIsSuperAdmin` 参数（`requests.decide` 传入），超级管理员可越过抄送人限制操作任意进行中审批单，会签/依次审批一次代签完成当前节点；`buildDecideResult` 传入当前处理人会话以返回完整审批单，旧版单据同意/驳回时同步更新 `ticket_json` 步骤、结果胶囊与进度并写入审批日志；管理端「审批列表」为超级管理员显示「超级管理员视图」提示胶囊。
- 审批日志表格 UI 修复（v1.50）：
  - 修复审批日志表格首列粘性定位沿用资产台账复选框偏移（`left: 44px`）导致左侧出现空白列的问题，日志表首列改为 `left: 0`、操作列固定 `right: 0` 并带左侧阴影分隔。
  - 表格改为 `table-layout: fixed` 并按列设置宽度（审批单号 118、类型 76、标题自适应、申请人 78、组织 84、提交时间 130、审批结果 92、当前节点 104、审批记录 250、操作 86），单元格允许自动换行避免长标题/记录撑爆列宽；表头隐藏列字母与类型标记并压缩筛选按钮，所有表头完整显示不再截断。
  - 响应式：≤1280px 时切换为精简列模式（仅显示审批单号、标题、申请人、审批结果、操作 5 列，隐藏类型/组织/提交时间/当前节点/审批记录并以行点击查看完整详情），去除横向滚动与粘性列遮挡；1366px 及以上完整 10 列可铺满容器无需横向滚动。
- 审批日志 UI 优化（v1.49）：
  - 审批日志表格新增最右侧固定「操作」列（`查看详情` 按钮），每行带 `data-log-row`，点击任意行或按钮均可打开详情对话框；表格底部提示同步更新为 10 列，空状态 colspan 与计数同步调整。
  - 新增「审批单详情」对话框（`#approval-log-detail-dialog`，900px 宽、头部/底部固定、中间内容滚动）：顶部展示类型标签、审批结果、申请人、组织、提交时间、当前节点、审批人与审批方式；正文依次展示申请说明、完整申请信息网格（含未填写占位、多行文本保留换行、资产选择附带使用人/借出人）、图片/附件（图片可点击预览、附件可下载）、抄送记录（抄送时间/已读/审批意见）以及审批记录时间线（处理人、时间、完整动作与审批意见）；无记录时给出空状态提示。
  - 保留原有审批日志表头列筛选、全局搜索与横向滚动；详情对话框同步适配窄屏（≤640px 缩小头部/正文内边距与标题字号），支持关闭按钮、点击遮罩与 Esc 关闭。
- 审批单资产相关功能与抄送标题调整（v1.48）：
  - 资产选择限制：员工端发起审批的「资产选择」下拉与管理员端「我的审批」资产操作节点添加资产搜索统一只显示「在库 / 使用中 / 借出（借用）」三种状态的资产（`OA_ASSET_SELECTABLE_STATUSES` / `APPROVAL_ASSET_SELECTABLE_STATUSES`，兼容 `借用`、`借用中` 状态值），维修中/已报废不再出现在可选列表；无匹配时提示仅显示三种状态。
  - 资产人员展示：员工端资产下拉选项、已选资产芯片与单选展示条显示资产当前「使用人：xxx」或「借出人：xxx」；管理端资产操作节点候选列表与当前资产行显示使用人/借出人；管理端「我的审批」申请信息里「资产选择」字段的值自动附带对应当前使用人/借出人。
  - 资产操作节点写入数据表单：流程设计资产操作节点配置新增「写入数据表单」开关与目标表头多选（节点字段 `dataFormSync` / `dataFormColumns`，模板需先在基础信息中设置目标数据表单）；后端创建审批单时收集所有资产操作节点配置写入 `_data_form.assetOpSync`，最终审批通过追加数据表单行时把该节点操作后的资产编号（取运行时 `assets` 结果，多个用「、」连接）写入所选表头，即使没有字段映射或自动填入也会生成行；无有效资产编号时跳过。
  - 抄送标题：管理端「我的审批」标题行「抄送」徽标改为仅在抄送节点送来且本人不是申请人、也不是当前审批人的抄送单（`ccOnly`）显示；后端 `fetchRequests` 计算 `ccOnly` 时排除申请人本人，申请人自己提交的审批单即使收到抄送节点抄送也不在标题显示「抄送」。
- 员工模式主页卡片标题「已申请使用设备」改为「正在使用设备」（v1.47，仅文案变更，数据逻辑不变）。
- 员工模式主页 UI 显示修复（v1.46）：
  - 卡片高度与滚动：`dashboard` 改为按内容自适应行高（移除窄屏 `grid-auto-rows: minmax(280px, 1fr)` 等高拉伸与卡片内部 `overflow-y: auto`），卡片 `overflow-x: clip; overflow-y: visible`，由 `.wrap` 统一纵向滚动；修复窄屏/笔记本高度下「已申请使用设备」空卡片大片留白、「审批单进度」被卡片内嵌滚动条截断的问题。
  - 顶部摘要：`index.html` 新增 `renderHeroSummary()`，按后端 `ticketsData` / `assetsData` 实时计算进行中审批单数量与即将到期设备（7 天内借出），替换原先写死的「2 张审批单…1 台设备将在 5 天后到期归还」，不再与卡片数据矛盾。
  - 窄屏顶栏：新增 ≤480px 紧凑间距/字号/按钮尺寸，≤380px 隐藏头像并去掉用户胶囊分隔线，修复 360–390px 宽度下顶栏「退出登录」被截断、横向溢出的问题。
- 资产「归属团队」改为「组织」字段并即时跟随使用人组织（v1.45）：
  - 资产台账、员工资产检索、资产详情、导入表头别名与流程字段标签统一将内置字段 `team` 显示为「组织」（数据库列与 key 仍为 `team`，兼容导入表头「组织 / 所属组织 / 归属团队 / 团队 / 部门」）；修改历史与提示统一为「组织（随使用人自动更新）」「组织（随成员部门自动更新）」「组织已更新为…」。
  - 台账中的「组织」列改为自动派生只读：双击不再进入编辑并提示「组织随使用人所在组织自动更新，请修改使用人」；粘贴/清空等批量编辑也会忽略组织列，修改使用人时由系统自动带出其所在组织。
  - 修复组织管理中移动部门后资产管理界面未即时更新的问题：同步成员组织到资产时，无论资产管理面板当前是否可见都会调用统计与台账刷新（面板隐藏时记录待渲染标记，切回资产管理时立即渲染最新组织，无需手动刷新页面）；审批资产操作更新使用人、导入资产等路径同样即时刷新。
- 资产管理归属团队按使用人组织自动更新（v1.44）：
  - 在资产台账中通过人员选择器修改「使用人」（或粘贴/批量编辑使用人）时，自动把该资产的「归属团队」更新为该使用人在组织管理中的组织（部门）：优先使用组织管理中的部门覆盖（拖拽/批量移动后的部门），其次取该使用人现有资产的主要归属团队与成员原部门；部门被隐藏时归入「未分配」；非组织成员的姓名不改动归属团队；同一批编辑中显式修改的归属团队优先。修改历史同时记录「归属团队（随使用人自动更新）」，人员选择提示中会显示归属团队已更新。
  - 组织管理中调整成员部门（拖拽/移动到部门、批量改部门、添加成员、导入成员更新部门）后，自动把使用该成员的资产「归属团队」同步为新部门并在修改历史中记录「归属团队（随成员部门自动更新）」，操作提示中显示同步的资产数量。
  - 审批「资产操作」节点更改使用人后，前端资产台账同步把归属团队更新为新使用人的组织并写入修改历史；资产导入在未显式绑定同名成员时也按组织成员部门自动填入归属团队。
- 条件分支横线两端多余线段修复（v1.43）：
  - 条件分支顶部横向总线改由各分支列拼接绘制：首列从自身中心向右、末列到自身中心结束、中间列整段连接，只有单个分支时不绘制横线，横线不再超出最外侧分支竖线（两侧多余线段已去除）；底部汇合横线同样只连接最外侧分支中心，居中竖线仍从汇合线中点向下连接下一节点。
- 流程设计页面与 UI 按飞书审批重做（v1.42）：
  - 依据飞书审批流程设计页面（`D:\下载\审批.html` 及其 `ProcessDesign` 样式）重做流程设计画布：浅灰画布（#f0f0f2）满幅无边框；节点卡片改为 200px 宽彩色圆角容器 + 顶部白色类型标题 + 内部白色圆角内容卡（审批橙色 #ff8800、资产操作深橙 #f07800、抄送蓝色 #3370ff、办理紫色 #935af6、提交/结束蓝灰 #a9b4cd），内容卡展示节点名称、摘要与右侧箭头，悬浮时按节点色投影、选中时蓝色描边；上移/下移/删除按钮移入彩色标题栏右侧，悬浮或选中时显示。
  - 节点连接位改为飞书样式：1px 浅灰竖线（#c2c5cc）+ 居中 28px 白色圆形蓝色「＋」按钮（悬浮放大并带蓝色投影）+ 底部实心三角箭头；分支内节点连接位与末尾插入位同步调整。
  - 条件分支按飞书路由结构重做：顶部横向线 + 居中白色胶囊「+ 添加并行分支」（蓝色文字，悬浮蓝色边框与投影，不再位于底部遮挡主线），分支列自横线向下引出竖线与实心箭头接入分支头卡；分支内节点链等高拉伸，末尾连接位竖线连续延伸至分支底部横向汇合线，再经居中竖线连接到后续节点连接位；分支头卡采用白底浅灰描边（普通分支标题琥珀色 #d99904、默认「其他情况」为灰色 #8f959e），分支区宽度按分支数量收敛居中，不再撑满整个画布。
  - 右侧配置抽屉按飞书样式调整：宽度 480px 白色抽屉，顶部 64px 标题栏显示当前节点名称（18px 加粗，输入节点名称时实时更新），不显示遮罩层（画布保持可见可操作，可直接切换其他节点或点击画布空白处关闭），分段按钮选中态改为飞书蓝；缩放条改为左下角白色悬浮样式，新增节点菜单圆点颜色与节点配色统一。
- 数据表单列筛选与流程节点连线优化（v1.41）：
  - 数据表单新增表头列筛选：每个表头右侧增加漏斗筛选按钮，点击弹出列值多选面板（可搜索列值、全选/取消、清除此列筛选、确定；空值显示「（空白）」并排在末尾）；支持多列同时筛选并与当前表单搜索、表头排序组合生效；筛选后表头按钮高亮，工具栏下方显示「已筛选」标签条（可逐个移除列筛选或「清除全部筛选」），底部计数显示「筛选 X / 共 Y 条」；切换、新建、删除表单、删除列或新增行时自动清理失效筛选。
  - 流程设计节点连线重做：条件分支顶部改为贯穿所有分支的横向总线，各分支通过向下竖线与箭头分别接入分支头卡；分支列等高拉伸，头部下方连接位与末尾连接位竖线连续贯穿至分支底部横向汇合总线，再经居中竖线连接到后续节点的连接位（带「＋」与向下箭头）；「+ 添加并行分支」移至汇合线下方右侧区域，不再阻断主连线；连线颜色加深、线宽与箭头尺寸增大，提交 → 各节点 → 结束的主链路箭头更清晰。
- 数据表单自动填入申请人基础信息与顶部导航防重叠（v1.40）：
  - 审批模板基础信息选择「目标数据表单」后，旁边出现「自动填入申请人信息」开关（姓名 / 组织 / 审批单号）：勾选后审批最终通过写入数据表单行时，按表头名称自动填入对应列（姓名匹配表头含「姓名 / 申请人」，组织匹配「组织 / 部门」，审批单号匹配「审批单号 / 单号 / 审批编号」；字段手动映射到同一表头时以字段映射为准）；每个开关实时提示匹配到的表头（如「→ 姓名」）或「无匹配表头」。开关保存到 `oa_templates.data_form_fill_json`（`dataFormFill: { name, dept, requestId }`），`schema.sql`、`ensureAuthSchema` 自动补列与迁移 `backend/migrations/20261224_template_data_form_fill.sql`；后端 `createRequest` 在 `_data_form.autoFill` 记录开关，`appendDataFormRowFromRequest` 追加行时按开关自动填入（即使没有字段映射，只要勾选自动填入且存在匹配表头也会写入一行）；清空目标数据表单或删除数据表单时自动关闭开关。
  - 顶部 6 个管理导航项（组织管理 / 审批配置 / 我的审批 / 资产管理 / 数据表单 / 审批日志）不再因页面变窄而相互重叠：`.side-nav` 允许换行、`li` 与 `.side-btn` 设为不可收缩（`flex: none`），窄屏自动换行排列；导航独立成行的断点由 1280px 调整为 1420px，保证 6 项完整显示且不重叠。
- 数据表单新增后过几秒消失修复（v1.39）：
  - 根因：`requests.poll` 每 5 秒返回服务端 `dataForms`，当本地新建/编辑的数据表单尚未成功保存到服务端（例如浏览器缓存了旧版 `api.js` 未发送 `data_forms.save`，或保存请求短暂失败/重试期间）时，轮询会用服务端旧数据覆盖本地状态，导致新建表单几秒后消失。
  - 修复：`admin.html` 增加 `dfLastServerJson`（最近已知服务端快照）与 `dfDirty`（本地未保存标记）；轮询仅在本地无未保存改动、且服务端数据相对已知快照确实发生变化时才更新本地数据表单（其他页面/端的真实修改仍会同步）；`api.js` 在自动同步保存成功后派发 `ams-domain-saved` 事件（携带域与已保存 JSON），数据表单保存成功后更新已知服务端快照并清除未保存标记，保存失败或重试期间不再被轮询冲掉，重试成功后自动落库。
  - 静态脚本缓存处理：`api.js` 引用改为 `api.js?v=1.39`（`admin.html`、`index.html`、`assets.html`），避免浏览器继续使用不含 `dataForms` 同步域的旧缓存脚本。
- 流程箭头、提交节点可发起人、数据表单与审批字段回填（v1.38）：
  - 流程设计节点间连接线重做：每个节点前的连接位改为竖线 + 顶部圆形「＋」+ 底部向下箭头（箭头贴近下一张卡片，不再被「＋」按钮遮挡）；分支内最后一个连接位不显示箭头；提交卡片可点击（悬浮抬升、副标题「点击设置可发起人」）。
  - 「提交」节点可在流程设计中配置可发起人：点击提交卡片从右侧弹出「发起设置」抽屉，展示当前可发起范围芯片（可单个移除）与「设置可发起人」按钮（复用可发起范围对话框，可按人员/部门/角色多选、可清空）；修改与基础信息「可发起人」、模板列表及员工端可见性实时同步，提交卡片标题显示「指定成员可提交 / 全员可提交」。
  - 删除管理端「资产借用」「权限管理」入口与面板（导航调整为 01 组织管理 / 02 审批配置 / 03 我的审批 / 04 资产管理 / 05 数据表单 / 06 审批日志），并移除字段属性中「截止时间审批通过后存入权限管理 / 资产借用」设置及原权限/借用记录表格的前端渲染与轮询逻辑（后端接口与记录表保留兼容，不影响既有数据）。
  - 新增第 5 个入口「数据表单」：顶部表单切换标签栏 + 「新建表单」，可新建多个不同表单（双击标签或「重命名表单」重命名，可删除表单）；表格样式与资产管理台账完全一致（`card.is-ledger` + `.sheet`：复选框列、行号、列字母/类型/列名、表头排序、表头列重命名/删除、末尾「＋」新增列、底部「＋ 新增行」、搜索、名称框与计数），单元格点击内联编辑（Enter 保存、Esc 取消、失焦或切换单元格保存），支持表头排序、当前表单搜索、勾选删除行；数据保存于 `app_settings.data_forms`（`Store::fetchDataForms / normalizeDataForms / saveDataForms`，接口 `data_forms.save`，`state` 与 `requests.poll` 返回 `dataForms`，自动同步新增 `dataForms` 域）。
  - 审批模板基础信息新增「目标数据表单」下拉：可选择已有数据表单作为审批通过后的写入目标（模板 `dataFormId` → `oa_templates.data_form_id`，`schema.sql`、`ensureAuthSchema` 自动补列及迁移 `backend/migrations/20261224_template_data_form.sql`，模板保存/复制同步携带）；切换目标表单或删除数据表单时自动清理失效的字段表头映射。
  - 表单设计右侧属性面板新增「写入数据表单」配置（每个普通字段及条件表单内的子字段均可单独配置）：勾选「审批通过后写入数据表单」后可多选目标数据表单的具体表头列（`dataFormSync` / `dataFormColumns` 保存到 `fields_json`）；当前模板未设置目标数据表单时提示先到「基础信息」选择。
  - 审批流最终通过后自动写入数据表单：后端 `createRequest` 读取模板 `data_form_id` 与字段 `dataFormSync` / `dataFormColumns` 生成 `_data_form` 元数据（仅保留目标表单中存在、且字段值非空的映射，同一字段值可写入多个所选表头），`decideRequest` 在审批最终「已同意」完成时调用 `appendDataFormRowFromRequest` 向目标数据表单追加一行并返回 `dataFormRow`；管理端审批完成即时插入该行，`requests.poll` 的 `dataForms` 让其他页面同步刷新。
- 表单控件拖入与流程设计 UI 改版（v1.37）：
  - 控件库控件卡片支持拖动插入表单：从左侧控件库拖到画布字段行上/下方可插入到对应位置（顶层字段之间，或条件表单内的子字段之间/条件表单内），拖到画布空白处追加到表单末尾；拖动时显示蓝色插入指示线，插入后自动选中新字段并在右侧属性面板展示；原有点击控件追加到末尾保留。
  - 移除打印模板功能与入口（画布工具栏「配置打印模板」、更多设置中的打印模板卡片）及表单画布左上角「共 N 个字段」文案；更多设置仅保留版本与发布说明。
  - 流程设计 UI 改为飞书风格卡片流：蓝灰标题条的「提交/结束」卡片、橙色标题条的审批/资产操作/办理卡片、蓝灰抄送卡片（白色内容区显示节点名称与审批人摘要、右侧箭头）；节点之间使用竖线 + 圆形「+」按钮，点击弹出节点类型菜单（审批节点/条件分支/资产操作/抄送节点/办理节点）在指定位置插入；条件分支渲染为并行分支列（分支标题卡 + 条件摘要、分支内节点与「+」插入点），并提供「+ 添加并行分支」；选中卡片高亮蓝色描边，悬浮显示上移/下移/删除小按钮。
  - 流程画布左下角新增浮动缩放条（− / 百分比 / + / 返回初始位置），支持 40%–150% 缩放（每次 ±10%）、点击百分比重置 100%、Ctrl+滚轮缩放；「返回初始位置」重置 100% 并滚动画布到顶部。
  - 节点配置改为右侧弹出抽屉：点击节点或条件分支卡片，配置界面从页面右侧滑出（宽 408px，带遮罩层、关闭按钮，支持 Esc/点击遮罩关闭），原有审批人/条件分支/抄送/办理等配置项与交互保持不变，编辑时画布实时更新。
- 审批配置界面重构为飞书风格设计器（v1.36）：
  - 顶部栏：左侧当前模板名称胶囊（下拉切换模板列表 + 新建模板），中间四步步骤条 **① 基础信息 ② 表单设计 ③ 流程设计 ④ 更多设置**，右侧 `N 项未完善` 动态提示（字段/选项/条件配置/流程缺失统计）、`预览`（只读表单预览对话框）与蓝色 `发布 / 停用` 按钮。
  - ① 基础信息：模板名称、分类、说明、可发起范围、保存草稿 / 复制模板 / 删除模板与「下一步：表单设计」，右侧模板信息卡（状态、版本、更新时间、表单字段数、流程节点数）。④ 更多设置：打印模板配置入口与版本发布说明。
  - ② 表单设计改为三栏：左栏控件库（`控件 / 控件组` 标签页，分组图标卡片：文本、数值、选项、日期、成员与组织、资产、媒体与附件；控件组内为条件表单），点击控件直接添加字段；中栏浅灰画布 + 白色手机卡片预览（模板名、字段名 + 必填星号 + 右侧占位提示，选中行蓝色描边与悬浮 ↑↓✕ 操作条，条件表单分组缩进展示子字段与条件摘要，保留拖动手柄排序与拖拽指示线）；右栏属性面板按选中字段显示类型标题与说明、`标题*`、控件类型、默认提示、选项/资产/截止时间/上传控件预览、条件表单触发条件与条件内字段添加，底部其他属性（必填）与上移/下移/删除操作。
  - ③ 流程设计沿用原节点流程图与属性面板并放入新外壳；审批配置局部使用蓝色主色（`--fr-primary`）与浅灰画布，窄屏（≤1180px / ≤980px）自动换行并把控件库改为横向条、画布与属性面板纵向滚动。原模板保存/发布/复制/删除、条件表单、拖动排序、字段自动同步等能力保持不变。
- 条件表单字段与表单设计拖动排序（v1.35）：
  - 表单设计字段类型新增「条件表单」：可配置触发条件（判断字段取自其他顶层普通字段，比较方式支持 等于 / 不等于 / 大于 / 大于等于 / 小于 / 小于等于 / 包含 / 不包含 / 为空 / 不为空；单选、多选字段可从选项多选或输入自定义值；多个条件可切换「全部满足 / 任一满足」），并在条件表单内添加、编辑、删除、上移下移或拖动子字段（子字段支持除「条件表单」外的全部控件及选项、资产状态、截止时间存入位置等配置，不支持嵌套条件表单）。字段配置保存在模板 `fields_json` 中条件表单字段的 `condition: { logic, rules: [{ field, op, values }] }` 与 `fields: [...]`，随模板保存/发布/复制同步落库。
  - 员工端发起审批动态渲染条件表单：根据表单中已填数据（单选 / 多选 / 文本 / 数字 / 日期 / 日期范围 / 成员 / 部门 / 资产选择 / 截止时间 / 文字+图片等）实时判断，满足触发条件时显示该分组及其内部字段，不满足时隐藏；隐藏字段不参与必填校验、不写入提交的 `fields`、其附件也不上传；已触发的子字段正常随申请提交并在管理端审批卡片中展示（后端 `Store::flattenFormFields` 拍平条件表单子字段用于审批卡片字段定义与请求元数据解析，未触发的条件子字段不在审批卡片中显示）。
  - 表单设计字段卡片支持拖动排序：左侧新增拖动手柄（拖动整张卡片），拖动时显示插入位置指示线并支持接近边缘自动滚动，可在顶层字段之间以及同一条件表单内的子字段之间上下移动（不支持跨分组拖动）；原有 ↑↓ 按钮保留；字段 DOM 标识改为 `data-field-path`（顶层 `0,1,…`，条件表单内子字段 `6.0,6.1,…`）。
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
3. **Portal 登录与 RBAC（已完成）**：认证采用 H3C Portal（`auth.portal_ticket` / `auth.portal_login`）+ 内网 IP 免登（v1.57 `auth.ip_entry` 等，基于 H3C `display portal user all` SSH 采集的在线表）+ 本地超级管理员；服务端 RBAC、按角色裁剪数据与审批转交已在 v1.55 完成，审批流与员工端票单/审批日志已联动。`同步飞书通讯录` 仍为演示提示（飞书 OAuth 已取消）。H3C 在线表采集还需在管理员「07 系统配置」填写防火墙 SSH 地址/账号/密码并在防火墙放行 `auth.qlcs.com` 免认证；更快方案可后续接 H3C Portal syslog 或 RADIUS 计费日志。
4. **非管理员审批人入口**：当前仅「管理员 / 超级管理员」可进入管理端审批面板；员工角色的审批人暂无独立审批页面（可通过 API 处理或由管理员代处理/转交），后续可增加员工端「待我审批」。
5. **可选打磨**：多选/人员面板自动定位（视口边缘）、移动端适配、键盘 F2 进入编辑等；审批模板版本历史/回滚界面已取消（不做）。

## 6. 沟通与工作约定

- 回复用中文，简洁；代码改动保持最小必要，遵循现有设计系统（CSS 变量 `--ink/--muted/--soft/--accent/--paper/--surface`、圆角 6–12px、等宽字体用于技术字段、橙色 `--accent` 仅做焦点强调）。
- **按钮与下拉列表 UI 约定**：后续任何新增或修改的按钮、下拉列表都必须做好 UI 优化和美化（统一圆角/间距/图标、hover/active/focus-visible 反馈、阴影过渡；下拉使用带勾选与避让视口的自定义菜单，不使用浏览器原生 datalist/confirm）。
- 单文件原型页面，不要引入构建依赖；外部库通过 CDN 动态加载（SheetJS）并在失败时降级。
- 修改后使用 Chrome（Playwright + 本机 Chrome `executablePath`）实测关键交互，再清理 `diagrams/` 下的临时测试脚本与截图。
- 发现用户交互缺陷时先复现根因，再用最小补丁修复。
- 每次重要改动完成后自动提交并推送到 GitHub（无需询问；GitHub 直连偶发失败时用 `git -c http.version=HTTP/1.1 push` 重试）。

## 7. 版本号约定

- 管理员控制台右上角显示当前版本（`prototype/admin.html` 中 `#app-version`，编辑页眉里的版本徽标文本即可）：2026-12-18 起为 **v1.01**（原 v1.00），之后每次更新版本号 +0.01；表格性能优化更新后为 **v1.02**，去掉 Admin console 与全列可删除更新后为 **v1.03**，员工端文案清理与组织 UI 优化后为 **v1.04**，文案「OA」改「审批」后为 **v1.07**，审批模板分类/删除与选择审批对话框后为 **v1.08**，模板说明编辑与按钮/下拉 UI 优化后为 **v1.09**，模板改名与移除英文小标题后为 **v1.10**，自定义角色/跨组织审批/审批人类型/表单选项分流/发起审批同步后为 **v1.11**，开关/跳过节点/条件字段收敛/部门选择对话框修复后为 **v1.12**，指定人全组织可选与发起审批动态表单后为 **v1.13**，资产选择下拉优化后为 **v1.14**，资产多选与资产操作节点后为 **v1.15**，资产操作节点增删资产与使用人联动后为 **v1.16**，删除审批配置「审批能力架构」卡片后为 **v1.17**，删除「我的审批」顶部统计卡片后为 **v1.18**，资产操作添加资产支持搜索后为 **v1.19**，审批意见栏与流程展示后为 **v1.20**，图文/截止时间字段与权限管理后为 **v1.21**，文字+图片多行文本与粘贴/拖拽导入图片后为 **v1.22**，审批附件预览与实时提醒后为 **v1.23**，条件分支判断字段多选后为 **v1.24**，权限管理/审批日志表格统一后为 **v1.25**，条件分支比较值多选/自定义后为 **v1.26**，抄送节点与抄送接收流程后为 **v1.27**，模板复制与可发起范围后为 **v1.28**，审批列表完整申请信息与卡片美化后为 **v1.29**，抄送已读归档与员工撤销审批单后为 **v1.30**，资产借用管理与表格筛选查找后为 **v1.31**，员工端抄送实时同步、缺失抄送记录自愈与进行中展示修复后为 **v1.32**，申请人本人抄送在员工端进行中展示至已读后为 **v1.33**，资产台账 HTTP 环境下 Ctrl+V 原生粘贴兼容后为 **v1.34**，条件表单字段（表单已填数据满足条件时动态显示条件内字段）与表单设计字段拖动排序后为 **v1.35**，审批配置界面重构为飞书风格四步设计器（模板切换顶部栏 + 控件库/手机画布/属性面板三栏）后为 **v1.36**，控件库控件可拖入表单与流程设计 UI 改版（卡片流、缩放条、右侧配置抽屉）后为 **v1.37**（约定：后续任何按钮与下拉列表 UI 均需优化美化），首页两卡片上下布局、批量改部门下拉与选项按数据列表更新后为 **v1.05**，OA 节点式流程图与流程运行时实现后为 **v1.06**；流程设计连接箭头修复、提交节点可配置可发起人、删除资产借用/权限管理并新增数据表单（模板基础信息选择目标数据表单、字段多选表头映射、审批通过自动写入）后为 **v1.38**，数据表单保存与轮询覆盖修复（保存成功事件 + 本地未保存保护 + api.js 版本参数）后为 **v1.39**，数据表单自动填入申请人基础信息（姓名 / 组织 / 审批单号）与顶部 6 项导航防重叠后为 **v1.40**，数据表单表头列筛选与流程设计节点连线优化后为 **v1.41**，流程设计页面与 UI 按飞书审批页面重做（彩色节点卡片、连接线与条件分支路由、白色抽屉）后为 **v1.42**，条件分支顶部/底部横线两端多余线段修复后为 **v1.43**，资产管理归属团队按使用人组织自动更新（使用人变更/成员部门调整/审批资产操作/导入联动）后为 **v1.44**，归属团队改为「组织」自动派生只读字段并修复移动部门后资产管理不即时刷新后为 **v1.45**，员工模式主页卡片自适应高度/页面统一滚动、顶部摘要实时计算、窄屏顶栏防溢出后为 **v1.46**，员工模式主页卡片标题改为「正在使用设备」后为 **v1.47**，审批单资产选择限制为在库/使用中/借出并显示使用人或借出人、资产操作节点支持将操作后的资产编号写入数据表单表头、抄送标题仅对抄送节点送来的抄送单显示后为 **v1.48**，审批日志新增固定操作列与完整审批单详情对话框后为 **v1.49**，修复审批日志表格首列偏移、固定列宽换行及窄屏精简列显示后为 **v1.50**，员工端审批节点连接与进度 UI 美化、管理端审批卡片及申请信息 UI 优化、超级管理员查看并操作全部进行中审批单后为 **v1.51**，员工工作台问候语按时间实时更新后为 **v1.52**，数据表单支持表格导入导出与审批日志支持导出后为 **v1.53**，资产操作节点支持配置默认修改状态后为 **v1.54**，完善 RBAC（按角色限制写接口/面板并裁剪数据）、审批转交对话框与详细日志、移除资产详情「编辑资产」按钮后为 **v1.55**，员工端「查看全部设备」跳转资产检索并自动筛选当前用户、设备「查看详情」按可见字段弹窗、员工端 OA 单进度展示附件、取消加急功能与取消审批模板版本历史/回滚界面计划后为 **v1.56**，新增内网 IP 免登（`auth.ip_entry`/`ip-confirm.html`/退出抑制）、H3C SSH 在线表采集解析、管理端「07 系统配置」（Portal 网段跳转规则 + SSH 采集配置）后为 **v1.57**，07 系统配置界面重构、多台 H3C 防火墙采集合并、默认每 60 分钟定时刷新与 Portal 认证成功回跳触发更新并直达主页后为 **v1.58**，登录页集成 Portal 账号密码登录与修改密码（按用户 IP 网段选择对应 Portal 认证服务器的 `logon.cgi`，取消 Portal 外跳）后为 **v1.59**，登录页文案精简与「网络账号/网络密码」命名调整后为 **v1.60**，修复已在线设备任意密码可登录（登录前检测在线状态，已在线设备拒绝密码登录并提示）后为 **v1.61**，已在线设备支持输入正确账号密码重新验证登录（先 Logoff 确认离线再 Logon 核验）后为 **v1.62**，管理端 07 系统配置「登录跳转规则」卡片改为 IP 网段 → Portal 服务器地址映射展示后为 **v1.63**，H3C Portal 自定义页面改为仅跳转 `http://auth.qlcs.com/` 后为 **v1.64**，组织管理允许同名同网络账号成员并按后端保存的 Portal 密码区分（成员手机改为密码、每次登录更新、管理员可配置）后为 **v1.65**，网络登录成功但未绑定 AMS 成员时提示「网络成功登录，账号「…」未绑定 AMS 成员，如需绑定请联系网络管理员。」且保持网络在线可用后为 **v1.66**，该提示改为隐藏网络账号登录卡片并以醒目「网络成功登录」结果视图展示后为 **v1.67**，07 系统配置新增导出/导入所有配置与备份/清除所有数据接口及 UI 后为 **v1.68**，全站六个用户页面 UI 审查与响应式/无障碍优化后为 **v1.69**，统一登录入口到 `auth.qlcs.com` 并按客户端 IP 单设备单账号（新旧账号互斥、旧页面自动刷新/重登）后为 **v1.70**。
