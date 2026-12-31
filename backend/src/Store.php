<?php
/**
 * AMS·OA 数据存取层：组织成员、OA 模板与版本、审批单、资产台账与历史、配置、附件。
 * 所有保存操作均在事务中完成，保证前端一次提交的整域数据一致落库。
 */

require_once __DIR__ . '/PortalMatcher.php';

class Store
{
    /** 系统内置角色 员工 / 管理员；旧角色（系统管理员、资产管理员、审计员、超级管理员）映射为管理员；其余保留为自定义角色。 */
    const ROLE_ADMIN_LEGACY = array('管理员', '系统管理员', '资产管理员', '审计员', '超级管理员');

    public static function normalizeRoles($roles)
    {
        $out = array('员工');
        $isAdmin = false;
        $extra = array();
        if (is_array($roles)) {
            foreach ($roles as $r) {
                $r = trim((string) $r);
                if ($r === '' || $r === '员工') {
                    continue;
                }
                if (in_array($r, self::ROLE_ADMIN_LEGACY, true)) {
                    $isAdmin = true;
                } elseif (!in_array($r, $extra, true)) {
                    $extra[] = $r;
                }
            }
        }
        if ($isAdmin) {
            $out[] = '管理员';
        }
        foreach ($extra as $r) {
            if (!in_array($r, $out, true)) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /* ==================== RBAC：角色 → 权限映射 ==================== */

    /** 管理员可用的全部权限点（面板 + 对应写接口）。 */
    public static function allPermissions()
    {
        return array(
            'org.manage',          // 组织管理面板与成员保存
            'oa.manage',           // 审批配置面板与模板保存
            'approvals.manage',    // 审批面板与审批单保存 / 审批处理
            'assets.manage',       // 资产管理面板与资产保存
            'dataForms.manage',    // 数据表单面板与保存
            'logs.view',           // 审批日志面板
            'config.manage',       // 系统配置保存（列显示、组织配置、自定义角色等）
            'roadmap.manage',      // 开发路线图进度保存
        );
    }

    /** 成员规范化后的角色列表（非数组返回仅「员工」）。 */
    public static function memberRoles($member)
    {
        if (!is_array($member)) {
            return array('员工');
        }
        $roles = isset($member['roles']) && is_array($member['roles']) ? $member['roles'] : array();
        return self::normalizeRoles($roles);
    }

    /** 成员拥有的权限点：超级管理员拥有全部；管理员角色拥有全部；其余角色仅员工权限（无管理权限）。 */
    public static function permissionsForMember($member)
    {
        if (!is_array($member)) {
            return array();
        }
        if (!empty($member['superAdmin'])) {
            return self::allPermissions();
        }
        $roles = self::memberRoles($member);
        if (in_array('管理员', $roles, true)) {
            return self::allPermissions();
        }
        return array();
    }

    /** 是否为管理员（含超级管理员与旧版管理员角色归一后的成员）。 */
    public static function memberIsAdmin($member)
    {
        if (!is_array($member)) {
            return false;
        }
        if (!empty($member['superAdmin'])) {
            return true;
        }
        return in_array('管理员', self::memberRoles($member), true);
    }

    /** 是否拥有指定权限点。 */
    public static function memberHasPermission($member, $permission)
    {
        $permission = trim((string) $permission);
        if ($permission === '') {
            return false;
        }
        return in_array($permission, self::permissionsForMember($member), true);
    }

    const PORTAL_ONLINE_TTL = 120;
    const PORTAL_REFRESH_DEFAULT_MINUTES = 60;
    const IP_LOGIN_TOKEN_TTL = 120;

    public static function defaultPortalSshOptions()
    {
        return '-o HostKeyAlgorithms=+ssh-rsa -o PubkeyAcceptedAlgorithms=+ssh-rsa -o KexAlgorithms=+diffie-hellman-group14-sha1,diffie-hellman-group-exchange-sha1';
    }

    /** Portal 未查到在线用户时按网段跳转的默认规则（管理员可在 07 系统配置中修改）。
     *  说明：H3C 在线表实际客户端地址形如 10.21.202.x / 10.21.206.x，需用 10.21.0.0/16、10.20.0.0/16 才能覆盖整个 10.21/10.20 段。 */
    public static function defaultPortalLoginRules()
    {
        return array(
            array('cidr' => '10.21.0.0/16', 'url' => 'http://auth12.qlcs.com/portal', 'note' => '10.21 网段'),
            array('cidr' => '10.20.0.0/16', 'url' => 'http://auth21.qlcs.com/portal', 'note' => '10.20 网段'),
        );
    }

    /** 规范化 Portal 跳转规则：ip/prefix + http(s) 地址，过滤无效项。 */
    public static function normalizePortalLoginRules($raw)
    {
        $out = array();
        $seen = array();
        if (!is_array($raw)) {
            return $out;
        }
        foreach ($raw as $r) {
            if (!is_array($r)) {
                continue;
            }
            $cidr = trim((string) (isset($r['cidr']) ? $r['cidr'] : ''));
            $url = trim((string) (isset($r['url']) ? $r['url'] : ''));
            $note = trim((string) (isset($r['note']) ? $r['note'] : ''));
            if ($cidr === '' || $url === '') {
                continue;
            }
            if (strpos($cidr, '/') === false) {
                $cidr .= '/32';
            }
            list($ip, $bits) = explode('/', $cidr, 2);
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                continue;
            }
            if (!preg_match('/^\d{1,2}$/', $bits) || (int) $bits < 0 || (int) $bits > 32) {
                continue;
            }
            if (!preg_match('#^https?://#i', $url)) {
                continue;
            }
            $normalized = $ip . '/' . (int) $bits;
            $key = strtolower($normalized);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = array('cidr' => $normalized, 'url' => $url, 'note' => $note);
        }
        return $out;
    }

    /** 判断 IPv4 是否命中 CIDR 规则。 */
    public static function portalCidrMatch($ip, $cidr)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        $parts = explode('/', (string) $cidr, 2);
        if (count($parts) !== 2 || !filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        $bits = (int) $parts[1];
        if ($bits < 0 || $bits > 32) {
            return false;
        }
        $ipLong = ip2long($ip);
        $netLong = ip2long($parts[0]);
        if ($ipLong === false || $netLong === false) {
            return false;
        }
        $mask = $bits === 0 ? 0 : ((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
        return (($ipLong & $mask) === ($netLong & $mask));
    }

    public static function normalizeClientIp($ip)
    {
        $ip = trim((string) $ip);
        if (stripos($ip, '::ffff:') === 0) {
            $ip = substr($ip, 7);
        }
        return $ip;
    }

    /** 姓名脱敏：李明 → 李*，陈俊霖 → 陈*霖，欧阳明月 → 欧**月。 */
    public static function maskPersonName($name)
    {
        $name = trim((string) $name);
        if ($name === '') {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            $len = mb_strlen($name, 'UTF-8');
            if ($len <= 1) {
                return $name;
            }
            if ($len === 2) {
                return mb_substr($name, 0, 1, 'UTF-8') . '*';
            }
            return mb_substr($name, 0, 1, 'UTF-8') . str_repeat('*', $len - 2) . mb_substr($name, $len - 1, 1, 'UTF-8');
        }
        $len = strlen($name);
        if ($len <= 1) {
            return $name;
        }
        return substr($name, 0, 1) . str_repeat('*', max(1, $len - 2)) . substr($name, $len - 1, 1);
    }

    const ASSET_BUILTIN = array('id', 'name', 'status', 'type', 'team', 'user', 'supplier', 'cost', 'serial', 'brand', 'model', 'inbound', 'mac', 'note');
    const ASSET_HISTORY_KEYS = array('modifyHistory', 'usageHistory');
    const FIELD_TYPES = array('text', 'longText', 'number', 'currency', 'single', 'multi', 'person', 'date');
    const ALLOWED_UPLOAD_EXT = array('jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'txt');

    /** @var PDO */
    private $pdo;

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
        $this->ensureAuthSchema();
    }

    /** 增量补齐 Portal 登录所需的列/表（已有库自动升级，免手动迁移；无 DDL 权限时忽略，需执行 migrations SQL）。 */
    private function ensureAuthSchema()
    {
        try {
            $col = $this->pdo->query("SHOW COLUMNS FROM oa_templates LIKE 'category'")->fetch();
            if (!$col) {
                $this->pdo->exec("ALTER TABLE oa_templates ADD COLUMN category VARCHAR(80) NOT NULL DEFAULT '' COMMENT '审批分类（员工发起审批对话框分类栏）' AFTER description");
                $backfillCat = array(
                    '资产借用申请' => '资产', '资产归还申请' => '资产', '权限申请' => '权限', '数据查询申请' => '数据',
                );
                $updCat = $this->pdo->prepare("UPDATE oa_templates SET category = ? WHERE name = ? AND (category IS NULL OR category = '')");
                foreach ($backfillCat as $name => $cat) {
                    $updCat->execute(array($cat, $name));
                }
            }
        } catch (Exception $e) {
            // 无 ALTER 权限或 oa_templates 表尚未创建：忽略
        }
        try {
            $col = $this->pdo->query("SHOW COLUMNS FROM oa_templates LIKE 'initiators_json'")->fetch();
            if (!$col) {
                $this->pdo->exec("ALTER TABLE oa_templates ADD COLUMN initiators_json LONGTEXT NULL COMMENT '可发起范围（人员/部门/角色，空=所有人）' AFTER flow_json");
            }
        } catch (Exception $e) {
            // 忽略
        }
        try {
            $col = $this->pdo->query("SHOW COLUMNS FROM oa_templates LIKE 'data_form_id'")->fetch();
            if (!$col) {
                $this->pdo->exec("ALTER TABLE oa_templates ADD COLUMN data_form_id VARCHAR(64) NOT NULL DEFAULT '' COMMENT '审批通过后写入的数据表单 ID' AFTER initiators_json");
            }
        } catch (Exception $e) {
            // 忽略
        }
        try {
            $col = $this->pdo->query("SHOW COLUMNS FROM oa_templates LIKE 'data_form_fill_json'")->fetch();
            if (!$col) {
                $this->pdo->exec("ALTER TABLE oa_templates ADD COLUMN data_form_fill_json VARCHAR(255) NOT NULL DEFAULT '' COMMENT '数据表单自动填入申请人基础信息公开 JSON（name/dept/requestId）' AFTER data_form_id");
            }
        } catch (Exception $e) {
            // 忽略
        }
        try {
            $col = $this->pdo->query("SHOW COLUMNS FROM members LIKE 'portal_account'")->fetch();
            if (!$col) {
                $this->pdo->exec("ALTER TABLE members ADD COLUMN portal_account VARCHAR(128) NULL COMMENT 'Portal 认证账号' AFTER status, ADD KEY idx_members_portal (portal_account)");
                // 首次加列时按姓名回填演示账号（按实际 Portal 账号修改：后台成员数据或 migrations SQL）
                $backfill = array(
                    '周子健' => 'zhouzijian', '李明' => 'liming', '王芳' => 'wangfang', '张伟' => 'zhangwei',
                    '陈晨' => 'chenchen', '赵磊' => 'zhaolei', '孙丽' => 'sunli', '刘洋' => 'liuyang', '何静' => 'hejing',
                );
                $upd = $this->pdo->prepare('UPDATE members SET portal_account = ? WHERE name = ? AND (portal_account IS NULL OR portal_account = \'\')');
                foreach ($backfill as $name => $acct) {
                    $upd->execute(array($acct, $name));
                }
            }
        } catch (Exception $e) {
            // 无 ALTER 权限或 members 表尚未创建：忽略
        }
        try {
            $col = $this->pdo->query("SHOW COLUMNS FROM members LIKE 'phone'")->fetch();
            if (!$col) {
                $this->pdo->exec("ALTER TABLE members ADD COLUMN phone VARCHAR(128) NULL COMMENT 'Portal 网络账号密码（同名/同网络账号成员区分，登录时自动更新）' AFTER portal_account, ADD KEY idx_members_phone (phone)");
                // 首次加列时回填演示密码（按实际数据修改）
                $phones = array(
                    '周子健' => '13800000001', '李明' => '13800000002', '王芳' => '13800000003', '张伟' => '13800000004',
                    '陈晨' => '13800000005', '赵磊' => '13800000006', '孙丽' => '13800000007', '刘洋' => '13800000008', '何静' => '13800000009',
                );
                $upd = $this->pdo->prepare('UPDATE members SET phone = ? WHERE name = ? AND (phone IS NULL OR phone = \'\')');
                foreach ($phones as $name => $ph) {
                    $upd->execute(array($ph, $name));
                }
            } elseif (stripos((string) $col['Type'], 'varchar(128)') === false) {
                // 旧列宽 32 不足以保存较长 Portal 密码：扩容并更新注释
                $this->pdo->exec("ALTER TABLE members MODIFY COLUMN phone VARCHAR(128) NULL COMMENT 'Portal 网络账号密码（同名/同网络账号成员区分，登录时自动更新）'");
            }
        } catch (Exception $e) {
            // 忽略
        }
        try {
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS portal_tickets (
                ticket VARCHAR(64) NOT NULL,
                username VARCHAR(128) NOT NULL,
                phone VARCHAR(32) NOT NULL DEFAULT '',
                client_ip VARCHAR(64) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                used TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (ticket),
                KEY idx_portal_tickets_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            try {
                $col = $this->pdo->query("SHOW COLUMNS FROM portal_tickets LIKE 'phone'")->fetch();
                if (!$col) {
                    $this->pdo->exec("ALTER TABLE portal_tickets ADD COLUMN phone VARCHAR(32) NOT NULL DEFAULT '' AFTER username");
                }
            } catch (Exception $e) {
                // 忽略
            }
            $this->ensureSuperAdmin();
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS sessions (
                session_id VARCHAR(64) NOT NULL,
                member_uid VARCHAR(64) NOT NULL,
                portal_account VARCHAR(128) NOT NULL DEFAULT '',
                client_ip VARCHAR(64) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                PRIMARY KEY (session_id),
                KEY idx_sessions_expires (expires_at),
                KEY idx_sessions_client_ip (client_ip)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            try {
                $sessIpIdx = $this->pdo->query("SHOW INDEX FROM sessions WHERE Key_name = 'idx_sessions_client_ip'")->fetch();
                if (!$sessIpIdx) {
                    $this->pdo->exec('ALTER TABLE sessions ADD INDEX idx_sessions_client_ip (client_ip)');
                }
            } catch (Exception $e) {
                // 忽略索引补齐失败
            }
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS permission_records (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                request_id VARCHAR(64) NOT NULL,
                name VARCHAR(100) NOT NULL DEFAULT '',
                org VARCHAR(120) NOT NULL DEFAULT '',
                permission_type VARCHAR(160) NOT NULL DEFAULT '',
                start_time VARCHAR(32) NOT NULL DEFAULT '',
                deadline VARCHAR(64) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uk_permission_record_request (request_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS asset_loan_records (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                request_id VARCHAR(64) NOT NULL,
                name VARCHAR(100) NOT NULL DEFAULT '',
                org VARCHAR(120) NOT NULL DEFAULT '',
                asset_code VARCHAR(255) NOT NULL DEFAULT '',
                start_time VARCHAR(32) NOT NULL DEFAULT '',
                deadline VARCHAR(64) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uk_asset_loan_record_request (request_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS oa_cc_receipts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                request_id VARCHAR(64) NOT NULL,
                recipient VARCHAR(100) NOT NULL,
                step_id VARCHAR(64) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                expire_at DATETIME NOT NULL,
                read_at DATETIME NULL,
                comment TEXT NULL,
                commented_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uk_cc_req_recipient (request_id, recipient),
                KEY idx_cc_recipient (recipient)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            try {
                $col = $this->pdo->query("SHOW COLUMNS FROM oa_cc_receipts LIKE 'comment'")->fetch();
                if (!$col) {
                    $this->pdo->exec("ALTER TABLE oa_cc_receipts ADD COLUMN comment TEXT NULL AFTER read_at");
                }
                $colAt = $this->pdo->query("SHOW COLUMNS FROM oa_cc_receipts LIKE 'commented_at'")->fetch();
                if (!$colAt) {
                    $this->pdo->exec("ALTER TABLE oa_cc_receipts ADD COLUMN commented_at DATETIME NULL AFTER comment");
                }
            } catch (Exception $e) {
                // 忽略
            }
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS ip_login_tokens (
                token VARCHAR(64) NOT NULL,
                portal_user VARCHAR(128) NOT NULL,
                member_uid VARCHAR(64) NOT NULL DEFAULT '',
                client_ip VARCHAR(64) NOT NULL,
                next_url VARCHAR(255) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                used TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (token),
                KEY idx_ip_login_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Exception $e) {
            // 无 CREATE 权限：忽略
        }
    }

    /* ==================== 读取整域状态 ==================== */

    public function state($session = null, $authRequired = false, $employeeView = false)
    {
        $isAdmin = self::memberIsAdmin($session);
        $permissions = self::permissionsForMember($session);
        $allTemplates = $this->fetchTemplates();
        $visibleTemplates = array();
        $hiddenTemplateNames = array();
        foreach ($allTemplates as $tpl) {
            $visible = self::templateVisibleTo($tpl, $session);
            if (isset($tpl['status']) && $tpl['status'] === 'published' && $visible) {
                $visibleTemplates[] = $tpl;
            }
            if (!$visible) {
                $hiddenTemplateNames[] = isset($tpl['name']) ? (string) $tpl['name'] : '';
            }
        }
        $members = $this->fetchMembers();
        if (!$isAdmin) {
            // 非管理员：成员仅下发员工端展示需要的公开字段，隐藏 Portal 账号与手机号
            $members = array_map(function ($m) {
                return array(
                    'name' => isset($m['name']) ? $m['name'] : '',
                    'uid' => isset($m['uid']) ? $m['uid'] : '',
                    'dept' => isset($m['dept']) ? $m['dept'] : '',
                    'title' => isset($m['title']) ? $m['title'] : '',
                    'roles' => isset($m['roles']) && is_array($m['roles']) ? $m['roles'] : array('员工'),
                    'status' => isset($m['status']) ? $m['status'] : '在职',
                );
            }, $members);
        }
        $configOut = $this->fetchConfig();
        if (!$isAdmin) {
            unset($configOut['portalLoginRules'], $configOut['portalLoginDefaultUrl'], $configOut['portalSsh'], $configOut['portalOnlineStatus']);
        }
        return array(
            'ok' => true,
            'members' => $members,
            'templates' => ($isAdmin && !$employeeView) ? $allTemplates : $visibleTemplates,
            'employeeTemplates' => $visibleTemplates,
            'hiddenTemplateNames' => $hiddenTemplateNames,
            'approvals' => $isAdmin ? $this->fetchRequests(true, $session) : array(),
            'tickets' => $this->fetchRequests(false, $session),
            'assets' => $this->fetchAssets(),
            'permissions' => $isAdmin ? $this->fetchPermissionRecords() : array(),
            'assetLoans' => $isAdmin ? $this->fetchAssetLoanRecords() : array(),
            'dataForms' => $isAdmin ? $this->fetchDataForms() : array(),
            'config' => $configOut,
            'session' => self::stripMemberSecret($session),
            'authRequired' => (bool) $authRequired,
            'auth' => array(
                'roles' => self::memberRoles($session),
                'permissions' => $permissions,
                'isAdmin' => $isAdmin,
            ),
            'serverTime' => date('Y-m-d H:i:s'),
        );
    }

    public function fetchMembers()
    {
        $rows = $this->pdo->query('SELECT id, uid, name, dept, title, status, portal_account, phone FROM members ORDER BY sort_order ASC, id ASC')->fetchAll();
        $roleMap = array();
        $roleRows = $this->pdo->query('SELECT member_id, role FROM member_roles ORDER BY sort_order ASC')->fetchAll();
        foreach ($roleRows as $rr) {
            $roleMap[$rr['member_id']][] = $rr['role'];
        }
        $out = array();
        foreach ($rows as $r) {
            $out[] = array(
                'name' => $r['name'],
                'uid' => $r['uid'],
                'dept' => $r['dept'],
                'title' => $r['title'],
                'roles' => self::normalizeRoles(isset($roleMap[$r['id']]) ? $roleMap[$r['id']] : array('员工')),
                'status' => $r['status'],
                'portalAccount' => (string) $r['portal_account'],
                'password' => (string) $r['phone'],
                'phone' => (string) $r['phone'],
            );
        }
        return $out;
    }

    public function fetchTemplates()
    {
        $rows = $this->pdo->query('SELECT * FROM oa_templates ORDER BY sort_order ASC, id ASC')->fetchAll();
        $out = array();
        foreach ($rows as $r) {
            $rawInitiators = isset($r['initiators_json']) ? ams_jdecode($r['initiators_json'], array()) : array();
            $out[] = array(
                'id' => $r['id'],
                'name' => $r['name'],
                'desc' => $r['description'],
                'category' => isset($r['category']) ? (string) $r['category'] : '',
                'version' => $r['version'],
                'status' => $r['status'],
                'updated' => $r['updated_date'],
                'fields' => ams_jdecode($r['fields_json'], array()),
                'flow' => ams_jdecode($r['flow_json'], array()),
                'initiators' => self::normalizeInitiators($rawInitiators),
                'dataFormId' => isset($r['data_form_id']) ? (string) $r['data_form_id'] : '',
                'dataFormFill' => self::normalizeDataFormFill(ams_jdecode(isset($r['data_form_fill_json']) ? $r['data_form_fill_json'] : '', array())),
            );
        }
        return $out;
    }

    /** 数据表单列表：存储在 app_settings.data_forms，包含多个可自定义表头的数据表格。 */
    public function fetchDataForms()
    {
        return self::normalizeDataForms($this->getSetting('data_forms'));
    }

    public static function normalizeDataForms($raw)
    {
        $out = array();
        if (!is_array($raw)) {
            return $out;
        }
        $seenForms = array();
        foreach ($raw as $form) {
            if (!is_array($form)) {
                continue;
            }
            $id = isset($form['id']) ? trim((string) $form['id']) : '';
            if ($id === '' || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $id) || isset($seenForms[$id])) {
                continue;
            }
            $seenForms[$id] = true;
            $name = isset($form['name']) ? trim((string) $form['name']) : '';
            if ($name === '') {
                $name = '未命名表单';
            }
            $cols = array();
            $seenCol = array();
            if (isset($form['columns']) && is_array($form['columns'])) {
                foreach ($form['columns'] as $c) {
                    if (!is_array($c)) {
                        continue;
                    }
                    $ck = isset($c['key']) ? trim((string) $c['key']) : '';
                    if ($ck === '' || !preg_match('/^[A-Za-z0-9_\-]{1,32}$/', $ck) || isset($seenCol[$ck])) {
                        continue;
                    }
                    $seenCol[$ck] = true;
                    $cn = isset($c['name']) ? trim((string) $c['name']) : '';
                    if ($cn === '') {
                        $cn = '列 ' . (count($cols) + 1);
                    }
                    $cols[] = array('key' => $ck, 'name' => $cn, 'type' => 'text');
                }
            }
            $rows = array();
            if (isset($form['rows']) && is_array($form['rows'])) {
                foreach ($form['rows'] as $r) {
                    if (!is_array($r)) {
                        continue;
                    }
                    $rid = isset($r['id']) ? trim((string) $r['id']) : '';
                    if ($rid === '' || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $rid)) {
                        $rid = 'row-' . count($rows) . '-' . substr(md5(serialize($r)), 0, 6);
                    }
                    $rowOut = array('id' => $rid);
                    foreach ($cols as $c) {
                        $v = isset($r[$c['key']]) && is_scalar($r[$c['key']]) ? (string) $r[$c['key']] : '';
                        $rowOut[$c['key']] = $v;
                    }
                    $rows[] = $rowOut;
                }
            }
            $out[] = array(
                'id' => $id,
                'name' => $name,
                'columns' => $cols,
                'rows' => $rows,
                'updatedAt' => isset($form['updatedAt']) ? (string) $form['updatedAt'] : '',
            );
        }
        return $out;
    }

    public function saveDataForms($forms)
    {
        if (!is_array($forms)) {
            throw new ApiError('dataForms 必须是数组');
        }
        $clean = self::normalizeDataForms($forms);
        $this->setSetting('data_forms', $clean);
        return array('saved' => count($clean));
    }

    /** 数据表单自动填入申请人基础信息开关：姓名 / 组织 / 审批单号。 */
    public static function normalizeDataFormFill($raw)
    {
        $out = array('name' => false, 'dept' => false, 'requestId' => false);
        if (is_array($raw)) {
            $out['name'] = !empty($raw['name']);
            $out['dept'] = !empty($raw['dept']);
            $out['requestId'] = !empty($raw['requestId']);
        }
        return $out;
    }

    /** 可发起范围规范化：人员/部门/角色列表；空数组表示所有人可见可发起。兼容 {persons,depts,roles} 对象格式。 */
    public static function normalizeInitiators($raw)
    {
        $out = array();
        $add = function ($kind, $value) use (&$out) {
            $kind = trim((string) $kind);
            if (!in_array($kind, array('person', 'dept', 'role'), true)) {
                return;
            }
            $value = trim((string) $value);
            if ($value === '') {
                return;
            }
            foreach ($out as $it) {
                if ($it['kind'] === $kind && $it['value'] === $value) {
                    return;
                }
            }
            $out[] = array('kind' => $kind, 'value' => $value);
        };
        if (!is_array($raw) || count($raw) === 0) {
            return array();
        }
        if (array_keys($raw) === range(0, count($raw) - 1)) {
            foreach ($raw as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $add(isset($it['kind']) ? $it['kind'] : '', isset($it['value']) ? $it['value'] : '');
            }
        } else {
            $groups = array('person' => array('persons', 'person'), 'dept' => array('depts', 'dept'), 'role' => array('roles', 'role'));
            foreach ($groups as $kind => $keys) {
                foreach ($keys as $key) {
                    if (isset($raw[$key]) && is_array($raw[$key])) {
                        foreach ($raw[$key] as $value) {
                            $add($kind, $value);
                        }
                    }
                }
            }
        }
        return $out;
    }

    /** 判断模板是否对指定会话用户可见/可发起：未设置范围时所有人可见；否则匹配人员、部门或角色任一即可。 */
    public static function templateVisibleTo($tpl, $session)
    {
        $initiators = array();
        if (is_array($tpl) && isset($tpl['initiators'])) {
            $initiators = self::normalizeInitiators($tpl['initiators']);
        }
        if (count($initiators) === 0) {
            return true;
        }
        if (!is_array($session)) {
            return false;
        }
        $name = isset($session['name']) ? trim((string) $session['name']) : '';
        $dept = isset($session['dept']) ? trim((string) $session['dept']) : '';
        $rolesRaw = isset($session['roles']) && is_array($session['roles']) ? $session['roles'] : array();
        $roles = self::normalizeRoles($rolesRaw);
        foreach ($initiators as $it) {
            $kind = $it['kind'];
            $value = $it['value'];
            if ($kind === 'person' && $name !== '' && $value === $name) {
                return true;
            }
            if ($kind === 'dept' && $dept !== '' && $value === $dept) {
                return true;
            }
            if ($kind === 'role' && in_array($value, $roles, true)) {
                return true;
            }
        }
        return false;
    }

    /** 当前会话可见且已发布的员工可发起模板。 */
    public function fetchVisibleTemplates($session)
    {
        $out = array();
        foreach ($this->fetchTemplates() as $tpl) {
            if (!isset($tpl['status']) || $tpl['status'] !== 'published') {
                continue;
            }
            if (self::templateVisibleTo($tpl, $session)) {
                $out[] = $tpl;
            }
        }
        return $out;
    }

    public function fetchRequests($visibleInApprovals, $session = null)
    {
        $sessionName = (is_array($session) && isset($session['name'])) ? trim((string) $session['name']) : '';
        $sessionUid = (is_array($session) && isset($session['uid'])) ? trim((string) $session['uid']) : '';
        $isSuperAdmin = is_array($session) && !empty($session['superAdmin']);
        if ($visibleInApprovals) {
            if ($isSuperAdmin) {
                // 超级管理员：查看全部审批单（含进行中的员工申请、旧版无运行时单据与已处理记录）
                $stmt = $this->pdo->query('SELECT * FROM oa_requests ORDER BY sort_order ASC, id DESC');
            } else {
                // 「我的审批」：管理员审批单 + 由节点流程驱动的员工申请（form_data_json 含 _runtime）
                $stmt = $this->pdo->prepare('SELECT * FROM oa_requests WHERE visible_in_approvals = 1 OR form_data_json LIKE ? ORDER BY sort_order ASC, id DESC');
                $stmt->execute(array('%"_runtime"%'));
            }
        } else {
            $stmt = $this->pdo->prepare('SELECT * FROM oa_requests WHERE visible_in_approvals = 0 ORDER BY sort_order ASC, id DESC');
            $stmt->execute();
        }
        $rows = $stmt->fetchAll();
        // 抄送接收记录：按 request_id + recipient 索引
        $ccReceipts = array();
        try {
            $ccRows = $this->pdo->query('SELECT request_id, recipient, step_id, created_at, expire_at, read_at, comment, commented_at FROM oa_cc_receipts ORDER BY id ASC')->fetchAll();
            foreach ($ccRows as $ccRow) {
                $ccReceipts[$ccRow['request_id']][$ccRow['recipient']] = $ccRow;
            }
        } catch (Exception $e) {
            // oa_cc_receipts 尚未创建时忽略
        }
        // 自愈：运行时流程里已解析出抄送人但接收记录缺失时（历史审批单/记录丢失），按运行时节点补齐
        $this->ensureCcReceiptsFromRuntime($rows, $ccReceipts);
        if ($visibleInApprovals && !$isSuperAdmin && $sessionName !== '' && !self::memberIsAdmin($session)) {
            // 非管理员：审批列表仅返回本人发起、当前节点审批人或抄送人的审批单
            $rows = array_values(array_filter($rows, function ($r) use ($sessionName, $sessionUid, $ccReceipts) {
                if (isset($r['applicant_name']) && trim((string) $r['applicant_name']) === $sessionName) {
                    return true;
                }
                if ($sessionUid !== '' && isset($r['applicant_uid']) && trim((string) $r['applicant_uid']) === $sessionUid) {
                    return true;
                }
                if (isset($ccReceipts[$r['id']][$sessionName])) {
                    return true;
                }
                $fd = ams_jdecode(isset($r['form_data_json']) ? $r['form_data_json'] : '', array());
                if (is_array($fd) && isset($fd['_runtime']['steps']) && is_array($fd['_runtime']['steps'])) {
                    $curIdx = isset($fd['_runtime']['current']) ? (int) $fd['_runtime']['current'] : -1;
                    if ($curIdx >= 0 && isset($fd['_runtime']['steps'][$curIdx]['approvers']) && is_array($fd['_runtime']['steps'][$curIdx]['approvers'])) {
                        if (in_array($sessionName, $fd['_runtime']['steps'][$curIdx]['approvers'], true)) {
                            return true;
                        }
                    }
                }
                return false;
            }));
        }
        if (!$visibleInApprovals && $sessionName !== '' && !$isSuperAdmin) {
            // 员工端只展示：本人提交的 OA 单 + 抄送给本人的 OA 单
            $rows = array_values(array_filter($rows, function ($r) use ($sessionName, $sessionUid, $ccReceipts) {
                if (isset($r['applicant_name']) && trim((string) $r['applicant_name']) === $sessionName) {
                    return true;
                }
                if ($sessionUid !== '' && isset($r['applicant_uid']) && trim((string) $r['applicant_uid']) === $sessionUid) {
                    return true;
                }
                return isset($ccReceipts[$r['id']][$sessionName]);
            }));
        }
        // 预加载各审批模板的表单字段定义（审批列表展示申请人填写的全部字段）
        $tplFormFields = array();
        if ($visibleInApprovals) {
            try {
                $tplRows = $this->pdo->query('SELECT id, fields_json FROM oa_templates')->fetchAll();
                foreach ($tplRows as $tr) {
                    $defs = ams_jdecode($tr['fields_json'], array());
                    $fieldDefs = array();
                    foreach (self::flattenFormFields($defs) as $df) {
                        $fname = isset($df['name']) ? trim((string) $df['name']) : '';
                        if ($fname === '') {
                            continue;
                        }
                        $fieldDefs[] = array(
                            'name' => $fname,
                            'type' => isset($df['type']) ? (string) $df['type'] : '单行文本',
                            'required' => !empty($df['required']),
                            'options' => isset($df['options']) && is_array($df['options']) ? array_values($df['options']) : array(),
                            'conditional' => !empty($df['conditional']),
                        );
                    }
                    $tplFormFields[$tr['id']] = $fieldDefs;
                }
            } catch (Exception $e) {
                // 忽略模板字段读取异常
            }
        }
        $logs = array();
        $logRows = $this->pdo->query('SELECT request_id, log_time, actor, action FROM oa_request_logs ORDER BY request_id ASC, sort_order ASC, id ASC')->fetchAll();
        foreach ($logRows as $l) {
            $logs[$l['request_id']][] = array($l['log_time'], $l['actor'], $l['action']);
        }
        $out = array();
        foreach ($rows as $r) {
            $ccRow = ($sessionName !== '' && isset($ccReceipts[$r['id']][$sessionName])) ? $ccReceipts[$r['id']][$sessionName] : null;
            if ($visibleInApprovals) {
                $ap = array(
                    'id' => $r['id'],
                    'type' => $r['type'],
                    'title' => $r['title'],
                    'applicant' => $r['applicant_name'],
                    'dept' => $r['applicant_dept'],
                    'submitted' => $r['submitted_at'],
                    'node' => $r['current_node'],
                    'status' => $r['status'],
                    'summary' => $r['summary'] === null ? '' : $r['summary'],
                    'detail' => ams_jdecode($r['detail_json'], array()),
                    'history' => isset($logs[$r['id']]) ? $logs[$r['id']] : array(),
                );
                if ($r['result'] !== null && $r['result'] !== '') {
                    $ap['result'] = $r['result'];
                }
                $fd = ams_jdecode($r['form_data_json'], array());
                $ap['fields'] = (is_array($fd) && isset($fd['fields']) && is_array($fd['fields'])) ? $fd['fields'] : array();
                $tplIdOfReq = isset($r['template_id']) ? (string) $r['template_id'] : '';
                $reqFieldDefs = ($tplIdOfReq !== '' && isset($tplFormFields[$tplIdOfReq])) ? $tplFormFields[$tplIdOfReq] : array();
                if (count($reqFieldDefs) > 0) {
                    $submittedFields = $ap['fields'];
                    /* 未触发的条件表单子字段没有提交值，不在审批卡片中显示 */
                    $reqFieldDefs = array_values(array_filter($reqFieldDefs, function ($df) use ($submittedFields) {
                        return empty($df['conditional']) || array_key_exists($df['name'], $submittedFields);
                    }));
                }
                $ap['formFields'] = $reqFieldDefs;
                $ap['templateName'] = isset($r['template_name']) ? (string) $r['template_name'] : '';
                $ticketRaw = ams_jdecode($r['ticket_json'], array());
                $reqAttachments = (is_array($ticketRaw) && isset($ticketRaw['attachments']) && is_array($ticketRaw['attachments'])) ? $ticketRaw['attachments'] : array();
                if (count($reqAttachments) === 0) {
                    try {
                        $ast = $this->pdo->prepare('SELECT id, original_name, mime_type, size_bytes FROM attachments WHERE request_id = ? ORDER BY created_at ASC, id ASC');
                        $ast->execute(array($r['id']));
                        foreach ($ast->fetchAll() as $attRow) {
                            $reqAttachments[] = array(
                                'id' => (string) $attRow['id'],
                                'name' => (string) $attRow['original_name'],
                                'size' => (int) $attRow['size_bytes'],
                                'mime' => (string) $attRow['mime_type'],
                                'url' => 'backend/index.php?action=uploads.get&id=' . rawurlencode((string) $attRow['id']),
                            );
                        }
                    } catch (Exception $e) {
                        // 忽略附件读取异常
                    }
                }
                $ap['attachments'] = $reqAttachments;
                $curStep = null;
                if (is_array($fd) && isset($fd['_runtime']['steps']) && is_array($fd['_runtime']['steps'])) {
                    $rtSteps = $fd['_runtime']['steps'];
                    $curIdx = isset($fd['_runtime']['current']) ? (int) $fd['_runtime']['current'] : -1;
                    if ($curIdx >= 0 && isset($rtSteps[$curIdx])) {
                        $curStep = $rtSteps[$curIdx];
                        $ap['approvers'] = isset($curStep['approvers']) && is_array($curStep['approvers']) ? $curStep['approvers'] : array();
                        $ap['mode'] = self::flowModeLabel(isset($curStep['mode']) ? $curStep['mode'] : 'or');
                        $ap['approvedBy'] = isset($curStep['approvedBy']) && is_array($curStep['approvedBy']) ? $curStep['approvedBy'] : array();
                        $ap['stepType'] = isset($curStep['type']) ? (string) $curStep['type'] : 'approval';
                        if ($ap['stepType'] === 'assetOp') {
                            $stepAssets = isset($curStep['assets']) && is_array($curStep['assets']) ? $curStep['assets'] : array();
                            // 使用资产表当前最新状态与使用人作为展示与默认值
                            foreach ($stepAssets as $si => $sa) {
                                if (is_array($sa) && isset($sa['id'])) {
                                    $st = $this->pdo->prepare('SELECT status, user_name FROM assets WHERE id = ? LIMIT 1');
                                    $st->execute(array((string) $sa['id']));
                                    $curAsset = $st->fetch();
                                    if ($curAsset) {
                                        $stepAssets[$si]['status'] = (string) $curAsset['status'];
                                        $curUser = isset($curAsset['user_name']) ? (string) $curAsset['user_name'] : '';
                                        $stepAssets[$si]['user'] = ($curUser === '—') ? '' : $curUser;
                                    }
                                }
                            }
                            $ap['assetOp'] = array(
                                'statuses' => isset($curStep['statuses']) && is_array($curStep['statuses']) ? array_values($curStep['statuses']) : array(),
                                'defaultStatus' => isset($curStep['defaultStatus']) ? (string) $curStep['defaultStatus'] : '',
                                'assets' => $stepAssets,
                                'applicant' => (string) $r['applicant_name'],
                            );
                        }
                    } else {
                        $ap['approvers'] = array();
                        $ap['mode'] = '';
                        $ap['stepType'] = '';
                    }
                    $ap['flow'] = true;
                }
                // 抄送信息：用于管理员端「我的审批」仅展示审批意见与已读按钮
                $ap['ccForMe'] = false;
                $ap['ccOnly'] = false;
                if ($ccRow) {
                    $ap['ccForMe'] = true;
                    $ap['ccRead'] = !empty($ccRow['read_at']);
                    $ap['ccReadAt'] = !empty($ccRow['read_at']) ? (string) $ccRow['read_at'] : '';
                    $ap['ccAt'] = isset($ccRow['created_at']) ? (string) $ccRow['created_at'] : '';
                    $ap['ccExpireAt'] = isset($ccRow['expire_at']) ? (string) $ccRow['expire_at'] : '';
                    $ap['ccComment'] = isset($ccRow['comment']) ? (string) $ccRow['comment'] : '';
                    $ap['ccCommentedAt'] = !empty($ccRow['commented_at']) ? (string) $ccRow['commented_at'] : '';
                    $canAct = false;
                    if (is_array($curStep)) {
                        $stepApprovers = isset($curStep['approvers']) && is_array($curStep['approvers']) ? $curStep['approvers'] : array();
                        $canAct = in_array($sessionName, $stepApprovers, true);
                    }
                    // 仅「抄送节点送来且本人不是申请人、也不是当前审批人」的审批单才按抄送单处理/显示抄送；超级管理员始终可操作
                    $isApplicantRow = (trim((string) $r['applicant_name']) === $sessionName)
                        || ($sessionUid !== '' && trim((string) $r['applicant_uid']) === $sessionUid);
                    $ap['ccOnly'] = $isSuperAdmin ? false : (!$isApplicantRow && !$canAct);
                    if ($r['status'] === 'processed' && isset($r['result']) && trim((string) $r['result']) === '已撤销') {
                        // 审批单已撤销时不再作为待查阅抄送，直接按已处理（已撤销）展示
                        $ap['ccOnly'] = false;
                    }
                }
                $out[] = $ap;
            } else {
                $ticketValue = ams_jdecode($r['ticket_json'], new stdClass());
                $ticketOut = array(
                    'id' => $r['id'],
                    'type' => $r['type'],
                    'templateName' => $r['template_name'],
                    'title' => $r['title'],
                    'applicant' => $r['applicant_name'],
                    'dept' => $r['applicant_dept'],
                    'submitted' => $r['submitted_at'],
                    'summary' => $r['summary'] === null ? '' : $r['summary'],
                    'status' => $r['status'],
                    'result' => $r['result'],
                    'currentNode' => $r['current_node'],
                    'detail' => ams_jdecode($r['detail_json'], array()),
                    'ticket' => $ticketValue,
                    'formData' => ams_jdecode($r['form_data_json'], array()),
                    'history' => isset($logs[$r['id']]) ? $logs[$r['id']] : array(),
                );
                if ($ccRow) {
                    $isApplicant = (trim((string) $r['applicant_name']) === $sessionName)
                        || ($sessionUid !== '' && trim((string) $r['applicant_uid']) === $sessionUid);
                    $isRead = !empty($ccRow['read_at']);
                    $ticketOut['cc'] = array(
                        'recipient' => $sessionName,
                        'at' => isset($ccRow['created_at']) ? (string) $ccRow['created_at'] : '',
                        'read' => $isRead,
                        'readAt' => $isRead ? (string) $ccRow['read_at'] : '',
                        'only' => !$isApplicant,
                    );
                    // 抄送状态对申请人与非申请人都返回：申请人同时收到抄送时，员工端也要显示待查阅/已读
                    $ticketOut['ccRead'] = $isRead;
                    $ticketOut['ccReadAt'] = $isRead ? (string) $ccRow['read_at'] : '';
                    $ticketOut['ccCreatedAt'] = isset($ccRow['created_at']) ? (string) $ccRow['created_at'] : '';
                    if (!$isApplicant) {
                        // 非申请人收到的抄送：员工端「进行中」持续显示，直到点击「已读」后归入「已结束」
                        if (!is_array($ticketValue)) {
                            $ticketValue = array();
                        }
                        $ticketOut['ccOnly'] = true;
                        if (isset($r['status']) && $r['status'] === 'processed' && isset($r['result']) && trim((string) $r['result']) === '已撤销') {
                            $ticketValue['ticketStatus'] = 'ended';
                            $ticketValue['pill'] = '已撤销';
                            $ticketValue['pillClass'] = 'pill-dashed';
                            $ticketValue['updatedText'] = '申请已撤销';
                            $ticketValue['progress'] = array('plain' => '申请已撤销 · 抄送结束');
                        } elseif ($isRead) {
                            $readShort = substr((string) $ccRow['read_at'], 5, 11);
                            $ticketValue['ticketStatus'] = 'ended';
                            $ticketValue['pill'] = '已读';
                            $ticketValue['pillClass'] = 'pill-ok';
                            $ticketValue['updatedText'] = '已读于 ' . $readShort;
                            $ticketValue['progress'] = array('plain' => '抄送 · 已读并归档');
                        } else {
                            $ticketValue['ticketStatus'] = 'active';
                            $ticketValue['pill'] = '已抄送';
                            $ticketValue['pillClass'] = 'pill-accent';
                            $createdShort = isset($ccRow['created_at']) ? substr((string) $ccRow['created_at'], 5, 11) : '';
                            $ticketValue['updatedText'] = '抄送于 ' . $createdShort;
                            $ticketValue['progress'] = array('plain' => '抄送 · 待查阅（点击「已读」后归入已结束）');
                        }
                        $ticketOut['ticket'] = $ticketValue;
                    }
                }
                $out[] = $ticketOut;
            }
        }
        return $out;
    }

    /**
     * 按请求运行时流程中的抄送节点补齐缺失的抄送接收记录。
     * 兼容：抄送功能上线前/接收记录缺失但流程已解析出抄送人的审批单；补写记录不覆盖已有已读与意见状态。
     */
    private function ensureCcReceiptsFromRuntime($rows, &$ccReceipts)
    {
        $missing = array();
        foreach ($rows as $r) {
            $rid = isset($r['id']) ? (string) $r['id'] : '';
            if ($rid === '') {
                continue;
            }
            $fd = ams_jdecode(isset($r['form_data_json']) ? $r['form_data_json'] : '', array());
            if (!is_array($fd) || !isset($fd['_runtime']['steps']) || !is_array($fd['_runtime']['steps'])) {
                continue;
            }
            $submitted = isset($r['submitted_at']) ? trim((string) $r['submitted_at']) : '';
            $ts = $submitted !== '' ? strtotime($submitted) : false;
            if ($ts === false) {
                $ts = time();
            }
            $createdAt = date('Y-m-d H:i:s', $ts);
            $expireAt = date('Y-m-d H:i:s', $ts + 86400);
            foreach ($fd['_runtime']['steps'] as $rtStep) {
                if (!is_array($rtStep) || !isset($rtStep['type']) || $rtStep['type'] !== 'cc') {
                    continue;
                }
                $recipients = isset($rtStep['recipients']) && is_array($rtStep['recipients']) ? $rtStep['recipients'] : array();
                $stepId = isset($rtStep['id']) ? (string) $rtStep['id'] : '';
                foreach ($recipients as $recipient) {
                    $recipient = trim((string) $recipient);
                    if ($recipient === '' || isset($ccReceipts[$rid][$recipient])) {
                        continue;
                    }
                    $missing[] = array($rid, $recipient, $stepId, $createdAt, $expireAt);
                    $ccReceipts[$rid][$recipient] = array(
                        'request_id' => $rid, 'recipient' => $recipient, 'step_id' => $stepId,
                        'created_at' => $createdAt, 'expire_at' => $expireAt,
                        'read_at' => null, 'comment' => null, 'commented_at' => null,
                    );
                }
            }
        }
        if (count($missing) === 0) {
            return;
        }
        try {
            $ins = $this->pdo->prepare('INSERT IGNORE INTO oa_cc_receipts (request_id, recipient, step_id, created_at, expire_at) VALUES (?, ?, ?, ?, ?)');
            foreach ($missing as $m) {
                $ins->execute($m);
            }
        } catch (Exception $e) {
            // 表尚未创建或无写入权限：仅本次请求内按已解析抄送人生效
        }
    }

    public function fetchPermissionRecords()
    {
        try {
            $rows = $this->pdo->query('SELECT id, request_id, name, org, permission_type, start_time, deadline FROM permission_records ORDER BY id DESC')->fetchAll();
        } catch (Exception $e) {
            return array();
        }
        $out = array();
        foreach ($rows as $r) {
            $out[] = array(
                'id' => (int) $r['id'],
                'requestId' => (string) $r['request_id'],
                'name' => (string) $r['name'],
                'org' => (string) $r['org'],
                'permissionType' => (string) $r['permission_type'],
                'startTime' => (string) $r['start_time'],
                'deadline' => (string) $r['deadline'],
            );
        }
        return $out;
    }

    public function fetchAssetLoanRecords()
    {
        try {
            $rows = $this->pdo->query('SELECT id, request_id, name, org, asset_code, start_time, deadline FROM asset_loan_records ORDER BY id DESC')->fetchAll();
        } catch (Exception $e) {
            return array();
        }
        $out = array();
        foreach ($rows as $r) {
            $out[] = array(
                'id' => (int) $r['id'],
                'requestId' => (string) $r['request_id'],
                'name' => (string) $r['name'],
                'org' => (string) $r['org'],
                'assetCode' => (string) $r['asset_code'],
                'startTime' => (string) $r['start_time'],
                'deadline' => (string) $r['deadline'],
            );
        }
        return $out;
    }

    public function fetchAssets()
    {
        $rows = $this->pdo->query('SELECT * FROM assets ORDER BY sort_order ASC, id ASC')->fetchAll();
        $hist = array();
        $histRows = $this->pdo->query('SELECT * FROM asset_history ORDER BY asset_id ASC, kind ASC, sort_order ASC, id ASC')->fetchAll();
        foreach ($histRows as $h) {
            $hist[$h['asset_id']][$h['kind']][] = $h;
        }
        $out = array();
        foreach ($rows as $r) {
            $asset = array(
                'id' => $r['id'],
                'name' => $r['name'],
                'status' => $r['status'],
                'type' => $r['type'],
                'team' => $r['team'],
                'user' => $r['user_name'],
                'supplier' => $r['supplier'],
                'cost' => self::costFormat($r['cost']),
                'serial' => $r['serial'],
                'brand' => $r['brand'],
                'model' => $r['model'] === null ? '' : $r['model'],
                'inbound' => $r['inbound'],
                'mac' => $r['mac'],
                'note' => $r['note'] === null ? '' : $r['note'],
            );
            $extra = ams_jdecode($r['extra_json'], array());
            foreach ($extra as $k => $v) {
                if (!array_key_exists($k, $asset)) {
                    $asset[$k] = $v;
                }
            }
            $asset['modifyHistory'] = array();
            $asset['usageHistory'] = array();
            if (isset($hist[$r['id']]['modify'])) {
                foreach ($hist[$r['id']]['modify'] as $h) {
                    $asset['modifyHistory'][] = array(
                        'time' => $h['time'],
                        'by' => $h['actor'],
                        'field' => $h['field_label'],
                        'before' => $h['before_val'],
                        'after' => $h['after_val'],
                    );
                }
            }
            if (isset($hist[$r['id']]['usage'])) {
                foreach ($hist[$r['id']]['usage'] as $h) {
                    $asset['usageHistory'][] = array(
                        'time' => $h['time'],
                        'by' => $h['actor'],
                        'action' => $h['action'],
                        'note' => $h['note'],
                    );
                }
            }
            $out[] = $asset;
        }
        return $out;
    }

    /** 管理员配置的 Portal 登录跳转规则（未配置过时返回默认两条网段规则）。 */
    public function portalLoginRules()
    {
        $raw = $this->getSetting('portal_login_rules');
        if ($raw === null) {
            return self::defaultPortalLoginRules();
        }
        return self::normalizePortalLoginRules($raw);
    }

    public function portalLoginDefaultUrl()
    {
        $raw = $this->getSetting('portal_login_default_url');
        $url = is_string($raw) ? trim($raw) : '';
        return preg_match('#^https?://#i', $url) ? $url : '';
    }

    /** 规范化单台 H3C 防火墙 SSH 配置（缺省字段补全，数值夹取允许范围）。 */
    public static function normalizePortalSshTarget($t, $index = 0)
    {
        $t = is_array($t) ? $t : array();
        $id = trim((string) (isset($t['id']) ? $t['id'] : ''));
        if ($id === '') {
            $id = 'fw' . ($index + 1);
        }
        $port = (int) (isset($t['port']) ? $t['port'] : 22);
        if ($port <= 0 || $port > 65535) {
            $port = 22;
        }
        $timeout = (int) (isset($t['timeout']) ? $t['timeout'] : 8);
        if ($timeout < 2) {
            $timeout = 2;
        } elseif ($timeout > 30) {
            $timeout = 30;
        }
        $enabled = true;
        if (array_key_exists('enabled', $t)) {
            $enabled = !($t['enabled'] === false || $t['enabled'] === 0 || $t['enabled'] === '0' || $t['enabled'] === 'false');
        }
        return array(
            'id' => $id,
            'name' => trim((string) (isset($t['name']) ? $t['name'] : '')),
            'host' => trim((string) (isset($t['host']) ? $t['host'] : '')),
            'port' => $port,
            'user' => trim((string) (isset($t['user']) ? $t['user'] : '')),
            'password' => (string) (isset($t['password']) ? $t['password'] : ''),
            'keyPath' => trim((string) (isset($t['keyPath']) ? $t['keyPath'] : '')),
            'command' => trim((string) (isset($t['command']) ? $t['command'] : 'display portal user all')) ?: 'display portal user all',
            'timeout' => $timeout,
            'sshOptions' => trim((string) (isset($t['sshOptions']) ? $t['sshOptions'] : '')) !== ''
                ? trim((string) $t['sshOptions'])
                : self::defaultPortalSshOptions(),
            'enabled' => $enabled,
        );
    }

    /** H3C 防火墙 SSH 采集配置：支持多台防火墙 targets + 刷新策略；兼容旧版单防火墙配置与 config.php / 环境变量。 */
    public function portalSshSettings()
    {
        $saved = $this->getSetting('portal_ssh_config');
        if (!is_array($saved)) {
            $saved = array();
        }
        $cfg = ams_config();
        $minIntervalRaw = array_key_exists('minInterval', $saved) ? $saved['minInterval'] : (isset($cfg['portal_ssh_min_interval']) ? $cfg['portal_ssh_min_interval'] : 3);
        $minInterval = (int) $minIntervalRaw;
        if ($minInterval < 0) {
            $minInterval = 0;
        } elseif ($minInterval > 300) {
            $minInterval = 300;
        }
        $refreshRaw = array_key_exists('refreshInterval', $saved) ? $saved['refreshInterval'] : (isset($cfg['portal_ssh_refresh_interval']) ? $cfg['portal_ssh_refresh_interval'] : self::PORTAL_REFRESH_DEFAULT_MINUTES);
        $refreshInterval = (int) $refreshRaw;
        if ($refreshInterval < 1) {
            $refreshInterval = self::PORTAL_REFRESH_DEFAULT_MINUTES;
        } elseif ($refreshInterval > 1440) {
            $refreshInterval = 1440;
        }
        $rawTargets = null;
        if (isset($saved['targets']) && is_array($saved['targets'])) {
            $rawTargets = $saved['targets'];
        } elseif (isset($cfg['portal_ssh_targets']) && is_array($cfg['portal_ssh_targets'])) {
            $rawTargets = $cfg['portal_ssh_targets'];
        }
        $targets = array();
        if (is_array($rawTargets)) {
            $seenIds = array();
            foreach ($rawTargets as $i => $t) {
                if (!is_array($t)) {
                    continue;
                }
                $norm = self::normalizePortalSshTarget($t, $i);
                if ($norm['host'] === '' && $norm['user'] === '') {
                    continue;
                }
                if (isset($seenIds[$norm['id']])) {
                    $norm['id'] = $norm['id'] . '_' . ($i + 1);
                }
                $seenIds[$norm['id']] = true;
                $targets[] = $norm;
            }
        } else {
            // 旧版单防火墙配置（管理端 portal_ssh_config 短键 或 config.php 的 portal_ssh_* 键）
            $pick = function ($short, $cfgKey, $fallback = '') use ($saved, $cfg) {
                if (isset($saved[$short]) && $saved[$short] !== '') {
                    return $saved[$short];
                }
                if (isset($saved[$cfgKey]) && $saved[$cfgKey] !== '') {
                    return $saved[$cfgKey];
                }
                return isset($cfg[$cfgKey]) ? $cfg[$cfgKey] : $fallback;
            };
            $host = trim((string) $pick('host', 'portal_ssh_host', ''));
            $user = trim((string) $pick('user', 'portal_ssh_user', ''));
            if ($host !== '' || $user !== '') {
                $targets[] = self::normalizePortalSshTarget(array(
                    'id' => 'default',
                    'name' => '防火墙 1',
                    'host' => $host,
                    'port' => $pick('port', 'portal_ssh_port', 22),
                    'user' => $user,
                    'password' => $pick('password', 'portal_ssh_password', ''),
                    'keyPath' => $pick('keyPath', 'portal_ssh_key_path', ''),
                    'command' => $pick('command', 'portal_ssh_command', 'display portal user all'),
                    'timeout' => $pick('timeout', 'portal_ssh_timeout', 8),
                    'sshOptions' => $pick('sshOptions', 'portal_ssh_options', self::defaultPortalSshOptions()),
                    'enabled' => true,
                ), 0);
            }
        }
        return array(
            'targets' => $targets,
            'minInterval' => $minInterval,
            'refreshInterval' => $refreshInterval,
        );
    }

    /** 下发给管理端的 SSH 配置（不含密码明文，只告知每台防火墙是否已设置密码；保留旧版单防火墙字段兼容旧前端）。 */
    public function portalSshPublicConfig()
    {
        $s = $this->portalSshSettings();
        $out = array(
            'targets' => array(),
            'minInterval' => $s['minInterval'],
            'refreshInterval' => $s['refreshInterval'],
        );
        foreach ($s['targets'] as $t) {
            $passwordSet = ($t['password'] !== '');
            unset($t['password']);
            $t['passwordSet'] = $passwordSet;
            $out['targets'][] = $t;
        }
        if (count($s['targets']) > 0) {
            $first = $s['targets'][0];
            $out['host'] = $first['host'];
            $out['port'] = $first['port'];
            $out['user'] = $first['user'];
            $out['keyPath'] = $first['keyPath'];
            $out['command'] = $first['command'];
            $out['timeout'] = $first['timeout'];
            $out['sshOptions'] = $first['sshOptions'];
            $out['passwordSet'] = ($first['password'] !== '');
        }
        return $out;
    }

    /** 按客户端 IPv4 匹配跳转规则（最长前缀优先），无规则命中时返回默认跳转地址。 */
    public function portalLoginRedirectUrlForIp($ip)
    {
        $ip = self::normalizeClientIp($ip);
        $bestUrl = '';
        $bestBits = -1;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            foreach ($this->portalLoginRules() as $rule) {
                if (!self::portalCidrMatch($ip, $rule['cidr'])) {
                    continue;
                }
                $bits = (int) substr($rule['cidr'], strpos($rule['cidr'], '/') + 1);
                if ($bits > $bestBits) {
                    $bestBits = $bits;
                    $bestUrl = $rule['url'];
                }
            }
        }
        if ($bestUrl !== '') {
            return $bestUrl;
        }
        return $this->portalLoginDefaultUrl();
    }

    public function fetchConfig()
    {
        $settings = array();
        $rows = $this->pdo->query('SELECT setting_key, value_json FROM app_settings')->fetchAll();
        foreach ($rows as $r) {
            $settings[$r['setting_key']] = ams_jdecode($r['value_json'], null);
        }
        $custom = array();
        $crows = $this->pdo->query('SELECT * FROM asset_custom_fields ORDER BY pos ASC, field_key ASC')->fetchAll();
        foreach ($crows as $r) {
            $custom[] = array(
                'key' => $r['field_key'],
                'label' => $r['label'],
                'type' => $r['type'],
                'options' => ams_jdecode($r['options_json'], array()),
                'custom' => true,
                'pos' => (int) $r['pos'],
            );
        }
        $overrides = new stdClass();
        $orows = $this->pdo->query('SELECT * FROM asset_field_overrides ORDER BY field_key ASC')->fetchAll();
        if (count($orows) > 0) {
            $tmp = array();
            foreach ($orows as $r) {
                $tmp[$r['field_key']] = array(
                    'label' => $r['label'],
                    'type' => $r['type'],
                    'options' => ams_jdecode($r['options_json'], array()),
                );
            }
            $overrides = $tmp;
        }
        $hiddenValues = isset($settings['asset_hidden_values']) && is_array($settings['asset_hidden_values']) && count($settings['asset_hidden_values']) > 0 ? $settings['asset_hidden_values'] : new stdClass();
        $colWidths = isset($settings['asset_col_widths']) && is_array($settings['asset_col_widths']) && count($settings['asset_col_widths']) > 0 ? $settings['asset_col_widths'] : new stdClass();
        $customRoles = array();
        if (isset($settings['org_custom_roles']) && is_array($settings['org_custom_roles'])) {
            $seenRole = array();
            foreach ($settings['org_custom_roles'] as $cr) {
                if (!is_array($cr)) {
                    continue;
                }
                $crName = isset($cr['name']) ? trim((string) $cr['name']) : '';
                if ($crName === '' || in_array($crName, array('员工', '管理员'), true) || isset($seenRole[$crName])) {
                    continue;
                }
                $seenRole[$crName] = true;
                $customRoles[] = array('name' => $crName, 'crossOrg' => !empty($cr['crossOrg']));
            }
        }
        return array(
            'customFields' => $custom,
            'fieldOverrides' => $overrides,
            'visibleFields' => array_key_exists('asset_visible_fields', $settings) ? $settings['asset_visible_fields'] : null,
            'hiddenValues' => $hiddenValues,
            'colWidths' => $colWidths,
            'deletedFields' => isset($settings['asset_deleted_fields']) && is_array($settings['asset_deleted_fields']) ? array_values($settings['asset_deleted_fields']) : array(),
            'customRoles' => $customRoles,
            'oaTemplates' => isset($settings['asset_requestable_templates']) && is_array($settings['asset_requestable_templates']) ? $settings['asset_requestable_templates'] : null,
            'orgDepts' => isset($settings['org_depts']) && is_array($settings['org_depts']) ? array_values($settings['org_depts']) : array(),
            'orgDeptOverrides' => isset($settings['org_dept_overrides']) && is_array($settings['org_dept_overrides']) && count($settings['org_dept_overrides']) > 0 ? $settings['org_dept_overrides'] : new stdClass(),
            'orgHiddenDepts' => isset($settings['org_hidden_depts']) && is_array($settings['org_hidden_depts']) ? array_values($settings['org_hidden_depts']) : array(),
            'portalLoginRules' => $this->portalLoginRules(),
            'portalLoginDefaultUrl' => $this->portalLoginDefaultUrl(),
            'portalSsh' => $this->portalSshPublicConfig(),
            'portalOnlineStatus' => $this->portalOnlineStatus(),
        );
    }

    /* ==================== 组织成员 ==================== */

    public function saveMembers($members)
    {
        if (!is_array($members)) {
            throw new ApiError('members 必须是数组');
        }
        $pdo = $this->pdo;
        $pdo->beginTransaction();
        try {
            $keep = array();
            $upsert = $pdo->prepare('INSERT INTO members (uid, name, dept, title, status, portal_account, phone, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), dept = VALUES(dept), title = VALUES(title), status = VALUES(status), portal_account = VALUES(portal_account), phone = VALUES(phone), sort_order = VALUES(sort_order)');
            $findId = $pdo->prepare('SELECT id FROM members WHERE uid = ?');
            $delRoles = $pdo->prepare('DELETE FROM member_roles WHERE member_id = ?');
            $insRole = $pdo->prepare('INSERT INTO member_roles (member_id, role, sort_order) VALUES (?, ?, ?)');
            foreach ($members as $i => $m) {
                if (!is_array($m)) {
                    continue;
                }
                $uid = isset($m['uid']) ? trim((string) $m['uid']) : '';
                $name = isset($m['name']) ? trim((string) $m['name']) : '';
                if ($uid === '' || $name === '') {
                    throw new ApiError('成员缺少姓名或飞书 UID');
                }
                $roles = array();
                if (isset($m['roles']) && is_array($m['roles'])) {
                    foreach ($m['roles'] as $role) {
                        $role = trim((string) $role);
                        if ($role !== '' && !in_array($role, $roles, true)) {
                            $roles[] = $role;
                        }
                    }
                }
                if (!in_array('员工', $roles, true)) {
                    array_unshift($roles, '员工');
                }
                $status = isset($m['status']) && $m['status'] === '离职' ? '离职' : '在职';
                // 允许同名、同网络账号：重复网络账号成员由各自保存的 Portal 密码区分
                $portalAccount = isset($m['portalAccount']) ? trim((string) $m['portalAccount']) : '';
                $passwordRaw = array_key_exists('password', $m) ? $m['password'] : (isset($m['phone']) ? $m['phone'] : '');
                $password = self::normPassword($passwordRaw);
                if (strlen($password) > 128) {
                    throw new ApiError('Portal 密码长度不能超过 128 个字符');
                }
                $upsert->execute(array(
                    $uid,
                    $name,
                    isset($m['dept']) ? (string) $m['dept'] : '',
                    isset($m['title']) ? (string) $m['title'] : '',
                    $status,
                    $portalAccount,
                    $password,
                    (int) $i,
                ));
                $keep[$uid] = true;
                $findId->execute(array($uid));
                $id = (int) $findId->fetchColumn();
                $delRoles->execute(array($id));
                foreach ($roles as $ri => $role) {
                    $insRole->execute(array($id, $role, $ri));
                }
            }
            if (count($keep) === 0) {
                $pdo->exec('DELETE FROM member_roles');
                $pdo->exec('DELETE FROM members');
            } else {
                $placeholders = implode(',', array_fill(0, count($keep), '?'));
                $del = $pdo->prepare('DELETE FROM members WHERE uid NOT IN (' . $placeholders . ')');
                $del->execute(array_keys($keep));
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return array('saved' => count($keep));
    }

    /** 读取通用配置项（app_settings.value_json）。 */
    public function getSetting($key)
    {
        $stmt = $this->pdo->prepare('SELECT value_json FROM app_settings WHERE setting_key = ?');
        $stmt->execute(array((string) $key));
        $raw = $stmt->fetchColumn();
        if ($raw === false || $raw === null) {
            return null;
        }
        $decoded = json_decode((string) $raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        return $decoded;
    }

    /** 写入通用配置项（app_settings.value_json，upsert）。 */
    public function setSetting($key, $value)
    {
        $stmt = $this->pdo->prepare('INSERT INTO app_settings (setting_key, value_json) VALUES (?, ?) ON DUPLICATE KEY UPDATE value_json = VALUES(value_json)');
        $stmt->execute(array((string) $key, ams_jencode($value)));
        return array('saved' => true);
    }

    /* ==================== OA 模板 ==================== */

    public function saveTemplates($templates)
    {
        if (!is_array($templates)) {
            throw new ApiError('templates 必须是数组');
        }
        $pdo = $this->pdo;
        $existing = array();
        foreach ($pdo->query('SELECT * FROM oa_templates')->fetchAll() as $r) {
            $existing[$r['id']] = $r;
        }
        $pdo->beginTransaction();
        try {
            $upsert = $pdo->prepare('INSERT INTO oa_templates (id, name, description, category, version, status, fields_json, flow_json, initiators_json, data_form_id, data_form_fill_json, updated_date, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), category = VALUES(category), version = VALUES(version), status = VALUES(status), fields_json = VALUES(fields_json), flow_json = VALUES(flow_json), initiators_json = VALUES(initiators_json), data_form_id = VALUES(data_form_id), data_form_fill_json = VALUES(data_form_fill_json), updated_date = VALUES(updated_date), sort_order = VALUES(sort_order)');
            $verStmt = $pdo->prepare('INSERT INTO oa_template_versions (template_id, version, name, description, status, fields_json, flow_json, published_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), fields_json = VALUES(fields_json), flow_json = VALUES(flow_json), status = VALUES(status), published_at = NOW()');
            $keep = array();
            foreach ($templates as $i => $t) {
                if (!is_array($t)) {
                    continue;
                }
                $id = isset($t['id']) ? trim((string) $t['id']) : '';
                if ($id === '' || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $id)) {
                    throw new ApiError('模板 ID 不合法：' . $id);
                }
                $name = isset($t['name']) ? trim((string) $t['name']) : '';
                if ($name === '') {
                    throw new ApiError('模板名称不能为空');
                }
                $status = isset($t['status']) && in_array($t['status'], array('draft', 'published', 'disabled'), true) ? $t['status'] : 'draft';
                $version = isset($t['version']) && $t['version'] !== '' ? (string) $t['version'] : 'v1.0';
                $updated = isset($t['updated']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $t['updated']) ? (string) $t['updated'] : date('Y-m-d');
                $desc = isset($t['desc']) ? (string) $t['desc'] : '';
                $category = isset($t['category']) ? trim((string) $t['category']) : '';
                $fields = isset($t['fields']) && is_array($t['fields']) ? $t['fields'] : array();
                $flow = isset($t['flow']) && is_array($t['flow']) ? $t['flow'] : array();
                $initiators = self::normalizeInitiators(isset($t['initiators']) ? $t['initiators'] : array());
                $dataFormId = isset($t['dataFormId']) ? trim((string) $t['dataFormId']) : '';
                $dataFormFill = self::normalizeDataFormFill(isset($t['dataFormFill']) ? $t['dataFormFill'] : array());
                $dataFormFillJson = ams_jencode($dataFormFill);
                $fieldsJson = ams_jencode($fields);
                $flowJson = ams_jencode($flow);
                $initiatorsJson = ams_jencode($initiators);
                $upsert->execute(array($id, $name, $desc, $category, $version, $status, $fieldsJson, $flowJson, $initiatorsJson, $dataFormId, $dataFormFillJson, $updated, (int) $i));
                $keep[$id] = true;
                $old = isset($existing[$id]) ? $existing[$id] : null;
                $changed = !$old
                    || $old['status'] !== $status
                    || $old['version'] !== $version
                    || $old['fields_json'] !== $fieldsJson
                    || $old['flow_json'] !== $flowJson
                    || (isset($old['initiators_json']) ? (string) $old['initiators_json'] : '') !== $initiatorsJson
                    || (isset($old['data_form_id']) ? (string) $old['data_form_id'] : '') !== $dataFormId
                    || (isset($old['data_form_fill_json']) ? (string) $old['data_form_fill_json'] : '') !== $dataFormFillJson
                    || $old['name'] !== $name
                    || $old['description'] !== $desc
                    || (isset($old['category']) ? (string) $old['category'] : '') !== $category;
                if ($status === 'published' && $changed) {
                    $verStmt->execute(array($id, $version, $name, $desc, $status, $fieldsJson, $flowJson));
                }
            }
            if (count($keep) === 0) {
                $pdo->exec('DELETE FROM oa_templates');
            } else {
                $placeholders = implode(',', array_fill(0, count($keep), '?'));
                $del = $pdo->prepare('DELETE FROM oa_templates WHERE id NOT IN (' . $placeholders . ')');
                $del->execute(array_keys($keep));
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return array('saved' => count($keep));
    }

    /* ==================== 我的审批（管理员视角） ==================== */

    public function saveApprovals($approvals)
    {
        if (!is_array($approvals)) {
            throw new ApiError('approvals 必须是数组');
        }
        $pdo = $this->pdo;
        $memberUidByName = array();
        foreach ($this->fetchMembers() as $m) {
            $memberUidByName[$m['name']] = $m['uid'];
        }
        $pdo->beginTransaction();
        try {
            $upsert = $pdo->prepare('INSERT INTO oa_requests (id, template_name, type, title, applicant_name, applicant_uid, applicant_dept, summary, status, result, current_node, submitted_at, detail_json, visible_in_approvals, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?) ON DUPLICATE KEY UPDATE type = VALUES(type), title = VALUES(title), applicant_name = VALUES(applicant_name), applicant_dept = VALUES(applicant_dept), summary = VALUES(summary), status = VALUES(status), result = VALUES(result), current_node = VALUES(current_node), submitted_at = VALUES(submitted_at), detail_json = VALUES(detail_json), sort_order = VALUES(sort_order)');
            $delLogs = $pdo->prepare('DELETE FROM oa_request_logs WHERE request_id = ?');
            $insLog = $pdo->prepare('INSERT INTO oa_request_logs (request_id, log_time, actor, action, sort_order) VALUES (?, ?, ?, ?, ?)');
            $count = 0;
            foreach ($approvals as $i => $ap) {
                if (!is_array($ap)) {
                    continue;
                }
                $id = isset($ap['id']) ? trim((string) $ap['id']) : '';
                if ($id === '') {
                    throw new ApiError('审批单缺少编号');
                }
                $applicant = isset($ap['applicant']) ? (string) $ap['applicant'] : '';
                $status = isset($ap['status']) && $ap['status'] === 'processed' ? 'processed' : 'pending';
                $result = isset($ap['result']) && $ap['result'] !== '' && $ap['result'] !== null ? (string) $ap['result'] : null;
                $type = isset($ap['type']) ? (string) $ap['type'] : '';
                $detail = isset($ap['detail']) && is_array($ap['detail']) ? $ap['detail'] : array();
                $upsert->execute(array(
                    $id,
                    $type,
                    $type,
                    isset($ap['title']) ? (string) $ap['title'] : '',
                    $applicant,
                    isset($memberUidByName[$applicant]) ? $memberUidByName[$applicant] : '',
                    isset($ap['dept']) ? (string) $ap['dept'] : '',
                    isset($ap['summary']) ? (string) $ap['summary'] : '',
                    $status,
                    $result,
                    isset($ap['node']) ? (string) $ap['node'] : '',
                    isset($ap['submitted']) ? (string) $ap['submitted'] : '',
                    ams_jencode($detail),
                    (int) $i,
                ));
                $delLogs->execute(array($id));
                $history = isset($ap['history']) && is_array($ap['history']) ? $ap['history'] : array();
                foreach ($history as $hi => $h) {
                    if (!is_array($h)) {
                        continue;
                    }
                    $insLog->execute(array(
                        $id,
                        isset($h[0]) ? (string) $h[0] : '',
                        isset($h[1]) ? (string) $h[1] : '',
                        isset($h[2]) ? (string) $h[2] : '',
                        (int) $hi,
                    ));
                }
                $count++;
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return array('saved' => $count);
    }

    /* ==================== 资产台账 ==================== */

    public function saveAssets($assets)
    {
        if (!is_array($assets)) {
            throw new ApiError('assets 必须是数组');
        }
        if (count($assets) > 5000) {
            throw new ApiError('单次提交资产数量过多');
        }
        $pdo = $this->pdo;
        $pdo->beginTransaction();
        try {
            $upsert = $pdo->prepare('INSERT INTO assets (id, name, status, type, team, user_name, supplier, cost, serial, brand, model, inbound, mac, note, extra_json, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status), type = VALUES(type), team = VALUES(team), user_name = VALUES(user_name), supplier = VALUES(supplier), cost = VALUES(cost), serial = VALUES(serial), brand = VALUES(brand), model = VALUES(model), inbound = VALUES(inbound), mac = VALUES(mac), note = VALUES(note), extra_json = VALUES(extra_json), sort_order = VALUES(sort_order)');
            $delHist = $pdo->prepare('DELETE FROM asset_history WHERE asset_id = ?');
            $insHist = $pdo->prepare('INSERT INTO asset_history (asset_id, kind, time, actor, field_label, before_val, after_val, action, note, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $keep = array();
            foreach ($assets as $i => $a) {
                if (!is_array($a)) {
                    continue;
                }
                $id = isset($a['id']) ? trim((string) $a['id']) : '';
                if ($id === '') {
                    throw new ApiError('资产编号不能为空');
                }
                $keep[$id] = true;
                $extra = array();
                foreach ($a as $k => $v) {
                    if (in_array($k, self::ASSET_BUILTIN, true) || in_array($k, self::ASSET_HISTORY_KEYS, true)) {
                        continue;
                    }
                    if (strpos($k, '__') === 0) {
                        continue;
                    }
                    $extra[$k] = $v;
                }
                $extraJson = count($extra) > 0 ? ams_jencode($extra) : null;
                $upsert->execute(array(
                    $id,
                    isset($a['name']) ? (string) $a['name'] : '',
                    isset($a['status']) ? (string) $a['status'] : '',
                    isset($a['type']) ? (string) $a['type'] : '',
                    isset($a['team']) ? (string) $a['team'] : '',
                    isset($a['user']) ? (string) $a['user'] : '',
                    isset($a['supplier']) ? (string) $a['supplier'] : '',
                    self::costParse(isset($a['cost']) ? $a['cost'] : null),
                    isset($a['serial']) ? (string) $a['serial'] : '',
                    isset($a['brand']) ? (string) $a['brand'] : '',
                    isset($a['model']) ? (string) $a['model'] : '',
                    isset($a['inbound']) ? (string) $a['inbound'] : '',
                    isset($a['mac']) ? (string) $a['mac'] : '',
                    isset($a['note']) ? (string) $a['note'] : '',
                    $extraJson,
                    (int) $i,
                ));
                $delHist->execute(array($id));
                $modify = isset($a['modifyHistory']) && is_array($a['modifyHistory']) ? $a['modifyHistory'] : array();
                foreach ($modify as $mi => $m) {
                    if (!is_array($m)) {
                        continue;
                    }
                    $insHist->execute(array(
                        $id,
                        'modify',
                        isset($m['time']) ? (string) $m['time'] : '',
                        isset($m['by']) ? (string) $m['by'] : '',
                        isset($m['field']) ? (string) $m['field'] : '',
                        isset($m['before']) ? (string) $m['before'] : '',
                        isset($m['after']) ? (string) $m['after'] : '',
                        '',
                        null,
                        (int) $mi,
                    ));
                }
                $usage = isset($a['usageHistory']) && is_array($a['usageHistory']) ? $a['usageHistory'] : array();
                foreach ($usage as $ui => $u) {
                    if (!is_array($u)) {
                        continue;
                    }
                    $insHist->execute(array(
                        $id,
                        'usage',
                        isset($u['time']) ? (string) $u['time'] : '',
                        isset($u['by']) ? (string) $u['by'] : '',
                        '',
                        null,
                        null,
                        isset($u['action']) ? (string) $u['action'] : '',
                        isset($u['note']) && $u['note'] !== null ? (string) $u['note'] : null,
                        (int) $ui,
                    ));
                }
            }
            if (count($keep) === 0) {
                $pdo->exec('DELETE FROM asset_history');
                $pdo->exec('DELETE FROM assets');
            } else {
                $placeholders = implode(',', array_fill(0, count($keep), '?'));
                $pdo->prepare('DELETE FROM assets WHERE id NOT IN (' . $placeholders . ')')->execute(array_keys($keep));
                $pdo->prepare('DELETE FROM asset_history WHERE asset_id NOT IN (' . $placeholders . ')')->execute(array_keys($keep));
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return array('saved' => count($keep));
    }

    /* ==================== 资产配置 ==================== */

    public function saveConfig($config)
    {
        if (!is_array($config)) {
            throw new ApiError('config 必须是对象');
        }
        $pdo = $this->pdo;
        $map = array(
            'visibleFields' => 'asset_visible_fields',
            'hiddenValues' => 'asset_hidden_values',
            'colWidths' => 'asset_col_widths',
            'deletedFields' => 'asset_deleted_fields',
            'oaTemplates' => 'asset_requestable_templates',
            'orgDepts' => 'org_depts',
            'orgDeptOverrides' => 'org_dept_overrides',
            'orgHiddenDepts' => 'org_hidden_depts',
            'customRoles' => 'org_custom_roles',
        );
        $pdo->beginTransaction();
        try {
            $setStmt = $pdo->prepare('INSERT INTO app_settings (setting_key, value_json) VALUES (?, ?) ON DUPLICATE KEY UPDATE value_json = VALUES(value_json)');
            foreach ($map as $field => $key) {
                if ($field === 'customRoles') {
                    continue;
                }
                if (array_key_exists($field, $config)) {
                    $val = $config[$field];
                    $isMap = ($field === 'hiddenValues' || $field === 'colWidths' || $field === 'orgDeptOverrides');
                    $json = ($isMap && (empty($val) || !is_array($val))) ? '{}' : ams_jencode($val);
                    $setStmt->execute(array($key, $json));
                }
            }
            if (array_key_exists('customRoles', $config)) {
                $list = is_array($config['customRoles']) ? $config['customRoles'] : array();
                $cleanRoles = array();
                $seenRoleNames = array();
                foreach ($list as $cr) {
                    if (!is_array($cr)) {
                        continue;
                    }
                    $crName = isset($cr['name']) ? trim((string) $cr['name']) : '';
                    if ($crName === '' || in_array($crName, array('员工', '管理员'), true) || isset($seenRoleNames[$crName])) {
                        continue;
                    }
                    $seenRoleNames[$crName] = true;
                    $cleanRoles[] = array('name' => $crName, 'crossOrg' => !empty($cr['crossOrg']));
                }
                $setStmt->execute(array('org_custom_roles', ams_jencode($cleanRoles)));
            }
            if (array_key_exists('portalLoginRules', $config)) {
                $rules = self::normalizePortalLoginRules($config['portalLoginRules']);
                $setStmt->execute(array('portal_login_rules', ams_jencode($rules)));
            }
            if (array_key_exists('portalLoginDefaultUrl', $config)) {
                $u = trim((string) $config['portalLoginDefaultUrl']);
                if ($u !== '' && !preg_match('#^https?://#i', $u)) {
                    $u = '';
                }
                $setStmt->execute(array('portal_login_default_url', ams_jencode($u)));
            }
            if (array_key_exists('portalSsh', $config) && is_array($config['portalSsh'])) {
                $in = $config['portalSsh'];
                $existing = $this->getSetting('portal_ssh_config');
                if (!is_array($existing)) {
                    $existing = array();
                }
                // 已保存各防火墙的密码索引（按 target id；旧版单防火墙配置归到 default）
                $existingById = array();
                if (isset($existing['targets']) && is_array($existing['targets'])) {
                    foreach ($existing['targets'] as $i => $et) {
                        if (!is_array($et)) {
                            continue;
                        }
                        $eid = trim((string) (isset($et['id']) ? $et['id'] : ''));
                        if ($eid === '') {
                            $eid = 'fw' . ($i + 1);
                        }
                        $existingById[$eid] = $et;
                    }
                } elseif (!empty($existing)) {
                    $existingById['default'] = $existing;
                }
                $rawTargets = null;
                if (array_key_exists('targets', $in) && is_array($in['targets'])) {
                    $rawTargets = $in['targets'];
                } elseif (array_key_exists('host', $in) || array_key_exists('user', $in)) {
                    // 旧版单防火墙 payload 兼容
                    $rawTargets = array($in + array('id' => 'default', 'name' => '防火墙 1'));
                }
                $targetsOut = array();
                if ($rawTargets !== null) {
                    $seenIds = array();
                    foreach ($rawTargets as $i => $t) {
                        if (!is_array($t)) {
                            continue;
                        }
                        $norm = self::normalizePortalSshTarget($t, $i);
                        $id = $norm['id'];
                        if (isset($seenIds[$id])) {
                            $id = $id . '_' . ($i + 1);
                            $norm['id'] = $id;
                        }
                        $seenIds[$id] = true;
                        $old = isset($existingById[$id]) ? $existingById[$id] : null;
                        $incomingPass = isset($t['password']) ? (string) $t['password'] : '';
                        if (!empty($t['clearPassword'])) {
                            $norm['password'] = '';
                        } elseif ($incomingPass !== '') {
                            $norm['password'] = $incomingPass;
                        } else {
                            $norm['password'] = ($old && isset($old['password'])) ? (string) $old['password'] : '';
                        }
                        $targetsOut[] = $norm;
                    }
                }
                $interval = (int) (array_key_exists('minInterval', $in) ? $in['minInterval'] : (isset($existing['minInterval']) ? $existing['minInterval'] : 3));
                $interval = max(0, min(300, $interval));
                $refreshInterval = (int) (array_key_exists('refreshInterval', $in) ? $in['refreshInterval'] : (isset($existing['refreshInterval']) ? $existing['refreshInterval'] : self::PORTAL_REFRESH_DEFAULT_MINUTES));
                if ($refreshInterval < 1) {
                    $refreshInterval = self::PORTAL_REFRESH_DEFAULT_MINUTES;
                } elseif ($refreshInterval > 1440) {
                    $refreshInterval = 1440;
                }
                $sshOut = array(
                    'targets' => $targetsOut,
                    'minInterval' => $interval,
                    'refreshInterval' => $refreshInterval,
                );
                $setStmt->execute(array('portal_ssh_config', ams_jencode($sshOut)));
            }
            if (array_key_exists('customFields', $config)) {
                $list = is_array($config['customFields']) ? $config['customFields'] : array();
                $pdo->exec('DELETE FROM asset_custom_fields');
                $ins = $pdo->prepare('INSERT INTO asset_custom_fields (field_key, label, type, options_json, pos) VALUES (?, ?, ?, ?, ?)');
                foreach ($list as $i => $f) {
                    if (!is_array($f)) {
                        continue;
                    }
                    $key = isset($f['key']) ? trim((string) $f['key']) : '';
                    if ($key === '' || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $key)) {
                        throw new ApiError('自定义列 key 不合法：' . $key);
                    }
                    $type = isset($f['type']) && in_array($f['type'], self::FIELD_TYPES, true) ? $f['type'] : 'text';
                    $label = isset($f['label']) && trim((string) $f['label']) !== '' ? trim((string) $f['label']) : $key;
                    $options = isset($f['options']) && is_array($f['options']) ? array_values($f['options']) : array();
                    $pos = isset($f['pos']) && is_numeric($f['pos']) ? (int) $f['pos'] : (int) $i;
                    $ins->execute(array($key, $label, $type, ams_jencode($options), $pos));
                }
            }
            if (array_key_exists('fieldOverrides', $config)) {
                $overrides = is_array($config['fieldOverrides']) ? $config['fieldOverrides'] : array();
                $pdo->exec('DELETE FROM asset_field_overrides');
                $ins = $pdo->prepare('INSERT INTO asset_field_overrides (field_key, label, type, options_json) VALUES (?, ?, ?, ?)');
                foreach ($overrides as $key => $o) {
                    if (!is_array($o) || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', (string) $key)) {
                        continue;
                    }
                    $label = isset($o['label']) && trim((string) $o['label']) !== '' ? trim((string) $o['label']) : (string) $key;
                    $type = isset($o['type']) && in_array($o['type'], self::FIELD_TYPES, true) ? $o['type'] : 'text';
                    $options = isset($o['options']) && is_array($o['options']) ? array_values($o['options']) : array();
                    $ins->execute(array((string) $key, $label, $type, ams_jencode($options)));
                }
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return array('saved' => true);
    }

    /* ==================== 配置导出 / 导入、数据备份 / 清除 ==================== */

    /** 导出所有配置：审批配置、数据表单配置、资产字段/可见性/组织/角色/Portal 配置、组织成员。 */
    public function exportAllConfig()
    {
        $config = $this->fetchConfig();
        unset($config['portalOnlineStatus']);
        // Portal SSH 使用完整配置（含 SSH 密码）以便导入后还原；导出文件含敏感信息
        $config['portalSsh'] = $this->portalSshSettings();
        return array(
            'format' => 'ams-config',
            'version' => 1,
            'exportedAt' => date('Y-m-d H:i:s'),
            'data' => array(
                'templates' => $this->fetchTemplates(),
                'dataForms' => $this->fetchDataForms(),
                'config' => $config,
                'members' => $this->fetchMembers(),
            ),
        );
    }

    /** 导入配置文件：接受导出接口返回的完整对象，或仅含 templates/dataForms/config/members 的数据对象。 */
    public function importAllConfig($payload)
    {
        if (!is_array($payload)) {
            throw new ApiError('配置文件内容格式不正确', 400);
        }
        $format = isset($payload['format']) ? (string) $payload['format'] : '';
        if ($format !== '' && strpos($format, 'ams-config') !== 0) {
            throw new ApiError('配置文件格式不正确：请选择 AMS·OA 导出的配置文件（format=ams-config）', 400);
        }
        $data = (isset($payload['data']) && is_array($payload['data'])) ? $payload['data'] : $payload;
        $known = array('templates', 'dataForms', 'config', 'members');
        $hasKnown = false;
        foreach ($known as $k) {
            if (array_key_exists($k, $data)) {
                $hasKnown = true;
                break;
            }
        }
        if (!$hasKnown) {
            $configKeys = array('customFields', 'fieldOverrides', 'visibleFields', 'hiddenValues', 'colWidths', 'deletedFields', 'customRoles', 'oaTemplates', 'orgDepts', 'orgDeptOverrides', 'orgHiddenDepts', 'portalLoginRules', 'portalLoginDefaultUrl', 'portalSsh');
            $isConfigOnly = false;
            foreach ($configKeys as $k) {
                if (array_key_exists($k, $data)) {
                    $isConfigOnly = true;
                    break;
                }
            }
            if ($isConfigOnly) {
                $data = array('config' => $data);
            } else {
                throw new ApiError('配置文件中未找到可导入的配置项（templates / dataForms / config / members）', 400);
            }
        }
        foreach ($known as $k) {
            if (array_key_exists($k, $data) && !is_array($data[$k])) {
                throw new ApiError('配置文件字段类型不正确：' . $k . ' 必须是数组/对象', 400);
            }
        }
        // 预校验，避免写入部分数据后失败
        if (array_key_exists('templates', $data)) {
            foreach ($data['templates'] as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $tid = isset($t['id']) ? trim((string) $t['id']) : '';
                if ($tid === '' || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $tid)) {
                    throw new ApiError('审批模板 ID 不合法：' . $tid, 400);
                }
                $tname = isset($t['name']) ? trim((string) $t['name']) : '';
                if ($tname === '') {
                    throw new ApiError('审批模板名称不能为空：' . $tid, 400);
                }
            }
        }
        if (array_key_exists('members', $data)) {
            foreach ($data['members'] as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $uid = isset($m['uid']) ? trim((string) $m['uid']) : '';
                $mname = isset($m['name']) ? trim((string) $m['name']) : '';
                if ($uid === '' || $mname === '') {
                    throw new ApiError('成员缺少姓名或 UID', 400);
                }
            }
        }
        $result = array('templates' => 0, 'dataForms' => 0, 'members' => 0, 'config' => false);
        if (array_key_exists('templates', $data)) {
            $r = $this->saveTemplates($data['templates']);
            $result['templates'] = isset($r['saved']) ? (int) $r['saved'] : count($data['templates']);
        }
        if (array_key_exists('dataForms', $data)) {
            $r = $this->saveDataForms($data['dataForms']);
            $result['dataForms'] = isset($r['saved']) ? (int) $r['saved'] : count($data['dataForms']);
        }
        if (array_key_exists('config', $data)) {
            $this->saveConfig($data['config']);
            $result['config'] = true;
        }
        if (array_key_exists('members', $data)) {
            $r = $this->saveMembers($data['members']);
            $result['members'] = isset($r['saved']) ? (int) $r['saved'] : count($data['members']);
        }
        return array('imported' => $result, 'importedAt' => date('Y-m-d H:i:s'));
    }

    /** 备份所有数据：导出全部业务与配置表的原始行（附件仅记录元数据，附件文件需另行备份 storage/uploads）。 */
    public function exportAllData()
    {
        $tables = array(
            'members', 'member_roles',
            'oa_templates', 'oa_template_versions',
            'oa_requests', 'oa_request_logs', 'oa_cc_receipts',
            'assets', 'asset_history',
            'asset_custom_fields', 'asset_field_overrides',
            'permission_records', 'asset_loan_records',
            'app_settings', 'attachments',
        );
        $data = array();
        $counts = array();
        $missing = array();
        foreach ($tables as $table) {
            try {
                $rows = $this->pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                $rows = array();
                $missing[] = $table;
            }
            $data[$table] = $rows;
            $counts[$table] = count($rows);
        }
        return array(
            'format' => 'ams-backup',
            'version' => 1,
            'exportedAt' => date('Y-m-d H:i:s'),
            'data' => $data,
            'counts' => $counts,
            'missingTables' => $missing,
        );
    }

    /** 清除所有数据：清空业务数据与配置（保留超级管理员登录凭据 super_admin），返回各表清除行数。 */
    public function clearAllData($keepSessionId = '')
    {
        $pdo = $this->pdo;
        $keepSessionId = trim((string) $keepSessionId);
        $tables = array(
            'oa_cc_receipts', 'oa_request_logs', 'oa_requests',
            'oa_template_versions', 'oa_templates',
            'permission_records', 'asset_loan_records',
            'asset_history', 'assets',
            'asset_custom_fields', 'asset_field_overrides',
            'member_roles', 'members',
            'portal_tickets', 'ip_login_tokens',
        );
        $uploadFiles = array();
        $pdo->beginTransaction();
        try {
            try {
                $uploadFiles = $pdo->query('SELECT stored_name FROM attachments')->fetchAll(PDO::FETCH_COLUMN);
            } catch (Exception $e) {
                $uploadFiles = array();
            }
            $cleared = array();
            foreach ($tables as $table) {
                try {
                    $cleared[$table] = (int) $pdo->exec('DELETE FROM `' . $table . '`');
                } catch (Exception $e) {
                    $cleared[$table] = 0;
                }
            }
            try {
                $cleared['attachments'] = (int) $pdo->exec('DELETE FROM `attachments`');
            } catch (Exception $e) {
                $cleared['attachments'] = 0;
            }
            // 配置全部清空，但保留超级管理员登录账号
            try {
                $cleared['app_settings'] = (int) $pdo->exec("DELETE FROM `app_settings` WHERE setting_key <> 'super_admin'");
            } catch (Exception $e) {
                $cleared['app_settings'] = 0;
            }
            if ($keepSessionId !== '') {
                $stmt = $pdo->prepare('DELETE FROM `sessions` WHERE session_id <> ?');
                $stmt->execute(array($keepSessionId));
                $cleared['sessions'] = (int) $stmt->rowCount();
            } else {
                $cleared['sessions'] = (int) $pdo->exec('DELETE FROM `sessions`');
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        // 事务提交后删除附件实际文件（仅 storage/uploads 下的普通文件名）
        if (count($uploadFiles) > 0) {
            $cfg = ams_config();
            $dir = isset($cfg['upload_dir']) ? rtrim((string) $cfg['upload_dir'], '/\\') : (AMS_BACKEND_DIR . '/storage/uploads');
            foreach ($uploadFiles as $fn) {
                $fn = basename((string) $fn);
                if ($fn !== '' && $fn !== '.' && $fn !== '..') {
                    $path = $dir . DIRECTORY_SEPARATOR . $fn;
                    if (is_file($path)) {
                        @unlink($path);
                    }
                }
            }
        }
        return array('cleared' => $cleared, 'clearedAt' => date('Y-m-d H:i:s'));
    }

    /* ==================== OA 流程引擎（节点式流程图：提交 → 节点 → 结束） ==================== */

    /** 抄送目标规范化：支持申请人（默认）、任意角色、部门、指定人（可同时存在）；兼容旧版 recipients 字符串。 */
    public static function normalizeCcTargets($n)
    {
        $out = array();
        $add = function ($kind, $value = '') use (&$out) {
            $kind = trim((string) $kind);
            if (!in_array($kind, array('applicant', 'role', 'dept', 'person', 'deptLeader'), true)) {
                return;
            }
            $value = trim((string) $value);
            $noValue = in_array($kind, array('applicant', 'deptLeader'), true);
            if (!$noValue && $value === '') {
                return;
            }
            foreach ($out as $t) {
                if ($t['kind'] === $kind && (isset($t['value']) ? $t['value'] : '') === $value) {
                    return;
                }
            }
            $out[] = $noValue ? array('kind' => $kind) : array('kind' => $kind, 'value' => $value);
        };
        $hasExplicit = is_array($n) && isset($n['ccTargets']) && is_array($n['ccTargets']);
        if ($hasExplicit) {
            foreach ($n['ccTargets'] as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $kind = isset($t['kind']) ? (string) $t['kind'] : '';
                $value = isset($t['value']) ? (string) $t['value'] : '';
                $add($kind, $value);
            }
        } elseif (is_array($n) && isset($n['recipients']) && is_string($n['recipients']) && trim($n['recipients']) !== '') {
            $legacyRoleMap = array('系统管理员' => '管理员', '资产管理员' => '管理员', '审计员' => '管理员', '超级管理员' => '管理员');
            $tokens = preg_split('/[、,，\/]+/u', $n['recipients']);
            foreach ($tokens as $token) {
                $token = trim((string) $token);
                if ($token === '') {
                    continue;
                }
                if ($token === '申请人') {
                    $add('applicant');
                } elseif ($token === '部门负责人') {
                    $add('deptLeader');
                } elseif (isset($legacyRoleMap[$token])) {
                    $add('role', $legacyRoleMap[$token]);
                } else {
                    $add('role', $token);
                }
            }
        }
        if (count($out) === 0) {
            $out[] = array('kind' => 'applicant');
        }
        return $out;
    }

    /** 抄送目标展示文案。 */
    public static function ccTargetsToText($targets)
    {
        $parts = array();
        foreach ($targets as $t) {
            if (!is_array($t)) {
                continue;
            }
            $kind = isset($t['kind']) ? (string) $t['kind'] : '';
            $value = isset($t['value']) ? (string) $t['value'] : '';
            if ($kind === 'applicant') {
                $parts[] = '申请人';
            } elseif ($kind === 'deptLeader') {
                $parts[] = '部门负责人';
            } elseif ($kind === 'role') {
                $parts[] = '角色：' . $value;
            } elseif ($kind === 'dept') {
                $parts[] = '部门：' . $value;
            } elseif ($kind === 'person') {
                $parts[] = '指定人：' . $value;
            }
        }
        return implode('、', $parts);
    }

    /** 把旧版线性 flow 数组规范化为节点图 { nodes: [...] }（节点图原样规范化返回）。 */
    public static function normalizeFlowGraph($flow)
    {
        if (is_array($flow) && isset($flow['nodes']) && is_array($flow['nodes'])) {
            $out = array();
            foreach ($flow['nodes'] as $n) {
                $c = self::normalizeFlowNode($n);
                if ($c !== null) {
                    $out[] = $c;
                }
            }
            return array('nodes' => $out);
        }
        $nodes = array();
        if (is_array($flow)) {
            $seq = 0;
            foreach ($flow as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $seq++;
                $type = isset($item['type']) ? (string) $item['type'] : 'approval';
                $id = isset($item['id']) && trim((string) $item['id']) !== '' ? trim((string) $item['id']) : ('n' . $seq . '_' . substr(md5(ams_jencode($item)), 0, 5));
                $title = isset($item['title']) && trim((string) $item['title']) !== '' ? trim((string) $item['title']) : ('节点' . $seq);
                if ($type === 'condition') {
                    $desc = isset($item['desc']) ? trim((string) $item['desc']) : '';
                    $nodes[] = array(
                        'id' => $id, 'type' => 'condition', 'title' => $title,
                        'branches' => array(
                            array('id' => $id . '-b1', 'label' => $desc !== '' ? $desc : '满足条件', 'field' => '', 'op' => 'eq', 'value' => '', 'isDefault' => false, 'nodes' => array()),
                            array('id' => $id . '-b2', 'label' => '其他情况', 'isDefault' => true, 'nodes' => array()),
                        ),
                    );
                } elseif ($type === 'cc') {
                    $nodes[] = self::normalizeFlowNode(array(
                        'id' => $id, 'type' => 'cc', 'title' => $title,
                        'recipients' => isset($item['recipients']) ? (string) $item['recipients'] : '',
                        'ccTargets' => isset($item['ccTargets']) && is_array($item['ccTargets']) ? $item['ccTargets'] : null,
                    ));
                } elseif ($type === 'assetOp') {
                    $nodes[] = self::normalizeFlowNode(array(
                        'id' => $id, 'type' => 'assetOp', 'title' => $title,
                        'defaultStatus' => isset($item['defaultStatus']) ? (string) $item['defaultStatus'] : '',
                        'dataFormSync' => isset($item['dataFormSync']) ? $item['dataFormSync'] : false,
                        'dataFormColumns' => isset($item['dataFormColumns']) && is_array($item['dataFormColumns']) ? $item['dataFormColumns'] : array(),
                    ));
                } elseif ($type === 'handle') {
                    $nodes[] = array('id' => $id, 'type' => 'handle', 'title' => $title, 'assignee' => isset($item['assignee']) ? (string) $item['assignee'] : '');
                } else {
                    $nodes[] = self::normalizeFlowNode(array(
                        'id' => $id, 'type' => 'approval', 'title' => $title,
                        'approver' => isset($item['approver']) ? $item['approver'] : '',
                        'approvers' => isset($item['approvers']) && is_array($item['approvers']) ? $item['approvers'] : array(),
                        'mode' => isset($item['mode']) ? $item['mode'] : 'or',
                    ));
                }
            }
        }
        return array('nodes' => $nodes);
    }

    public static function normalizeFlowNode($n)
    {
        if (!is_array($n)) {
            return null;
        }
        $type = isset($n['type']) ? (string) $n['type'] : 'approval';
        $id = isset($n['id']) && trim((string) $n['id']) !== '' ? trim((string) $n['id']) : ('n_' . substr(md5(ams_jencode($n)), 0, 8));
        if ($type === 'condition') {
            $branches = array();
            if (isset($n['branches']) && is_array($n['branches'])) {
                foreach ($n['branches'] as $bi => $b) {
                    if (!is_array($b)) {
                        continue;
                    }
                    $childNodes = array();
                    if (isset($b['nodes']) && is_array($b['nodes'])) {
                        foreach ($b['nodes'] as $cn) {
                            $c = self::normalizeFlowNode($cn);
                            if ($c !== null) {
                                $childNodes[] = $c;
                            }
                        }
                    }
                    $branchFields = array();
                    if (isset($b['fields']) && is_array($b['fields'])) {
                        foreach ($b['fields'] as $bf) {
                            $bf = trim((string) $bf);
                            if ($bf !== '' && !in_array($bf, $branchFields, true)) {
                                $branchFields[] = $bf;
                            }
                        }
                    }
                    $legacyField = isset($b['field']) ? trim((string) $b['field']) : '';
                    if (count($branchFields) === 0 && $legacyField !== '') {
                        $branchFields[] = $legacyField;
                    }
                    $branchValues = array();
                    if (isset($b['values']) && is_array($b['values'])) {
                        foreach ($b['values'] as $bv) {
                            $bv = trim((string) $bv);
                            if ($bv !== '' && !in_array($bv, $branchValues, true)) {
                                $branchValues[] = $bv;
                            }
                        }
                    }
                    $branches[] = array(
                        'id' => isset($b['id']) && $b['id'] !== '' ? (string) $b['id'] : ($id . '-b' . ($bi + 1)),
                        'label' => isset($b['label']) ? (string) $b['label'] : '',
                        'field' => count($branchFields) > 0 ? $branchFields[0] : $legacyField,
                        'fields' => $branchFields,
                        'logic' => (isset($b['logic']) && $b['logic'] === 'all') ? 'all' : 'any',
                        'op' => isset($b['op']) ? (string) $b['op'] : 'eq',
                        'value' => isset($b['value']) ? (string) $b['value'] : '',
                        'values' => $branchValues,
                        'isDefault' => !empty($b['isDefault']),
                        'nodes' => $childNodes,
                    );
                }
            }
            if (count($branches) === 0) {
                $branches[] = array('id' => $id . '-b1', 'label' => '其他情况', 'field' => '', 'fields' => array(), 'logic' => 'any', 'op' => 'eq', 'value' => '', 'values' => array(), 'isDefault' => true, 'nodes' => array());
            }
            return array('id' => $id, 'type' => 'condition', 'title' => isset($n['title']) ? (string) $n['title'] : '条件分支', 'branches' => $branches);
        }
        if ($type === 'cc') {
            $targets = self::normalizeCcTargets($n);
            return array(
                'id' => $id, 'type' => 'cc',
                'title' => isset($n['title']) && trim((string) $n['title']) !== '' ? (string) $n['title'] : '抄送',
                'recipients' => self::ccTargetsToText($targets),
                'ccTargets' => $targets,
            );
        }
        if ($type === 'handle') {
            return array('id' => $id, 'type' => 'handle', 'title' => isset($n['title']) ? (string) $n['title'] : '办理节点', 'assignee' => isset($n['assignee']) ? (string) $n['assignee'] : '');
        }
        if ($type === 'assetOp') {
            $dfCols = array();
            if (isset($n['dataFormColumns']) && is_array($n['dataFormColumns'])) {
                foreach ($n['dataFormColumns'] as $ck) {
                    $ck = trim((string) $ck);
                    if ($ck !== '' && !in_array($ck, $dfCols, true)) {
                        $dfCols[] = $ck;
                    }
                }
            }
            return array(
                'id' => $id, 'type' => 'assetOp',
                'title' => isset($n['title']) && trim((string) $n['title']) !== '' ? (string) $n['title'] : '资产操作',
                'defaultStatus' => isset($n['defaultStatus']) ? trim((string) $n['defaultStatus']) : '',
                'dataFormSync' => !empty($n['dataFormSync']),
                'dataFormColumns' => $dfCols,
            );
        }
        $approverType = isset($n['approverType']) ? (string) $n['approverType'] : '';
        $approvers = isset($n['approvers']) && is_array($n['approvers']) ? array_values(array_map('strval', $n['approvers'])) : array();
        $roleValue = isset($n['roleValue']) ? (string) $n['roleValue'] : '';
        $portalAccounts = isset($n['portalAccounts']) && is_array($n['portalAccounts']) ? array_values(array_map('strval', $n['portalAccounts'])) : array();
        if ($approverType === '') {
            $legacy = isset($n['approver']) ? trim((string) $n['approver']) : '部门负责人';
            if ($legacy === '直属上级') {
                $approverType = 'superior';
            } elseif ($legacy === '指定成员') {
                $approverType = 'members';
            } elseif ($legacy === 'Portal 账号') {
                $approverType = 'portalAccount';
            } elseif (strpos($legacy, '角色') === 0) {
                $approverType = 'role';
                if ($roleValue === '') {
                    $roleValue = trim(preg_replace('/^角色[：:]\s*/u', '', $legacy));
                }
            } else {
                $approverType = 'deptLeader';
            }
        }
        if (!in_array($approverType, array('deptLeader', 'superior', 'members', 'role', 'portalAccount', 'deptAll'), true)) {
            $approverType = 'deptLeader';
        }
        $departments = isset($n['departments']) && is_array($n['departments']) ? array_values(array_filter(array_map(function ($d) { return trim((string) $d); }, $n['departments']))) : array();
        if ($approverType === 'role' && $roleValue === '') {
            $roleValue = '管理员';
        }
        if ($approverType === 'portalAccount' && count($portalAccounts) === 0 && isset($n['portalAccount']) && $n['portalAccount'] !== '') {
            $portalAccounts = array_values(array_filter(array_map('trim', explode(',', (string) $n['portalAccount']))));
        }
        $mode = isset($n['mode']) ? (string) $n['mode'] : 'or';
        $modeMap = array('或签' => 'or', '会签' => 'all', '依次审批' => 'seq');
        if (isset($modeMap[$mode])) {
            $mode = $modeMap[$mode];
        }
        if (!in_array($mode, array('or', 'all', 'seq'), true)) {
            $mode = 'or';
        }
        return array(
            'id' => $id, 'type' => 'approval',
            'title' => isset($n['title']) && trim((string) $n['title']) !== '' ? (string) $n['title'] : '审批节点',
            'approverType' => $approverType, 'approvers' => $approvers, 'departments' => $departments,
            'roleValue' => $roleValue, 'portalAccounts' => $portalAccounts, 'mode' => $mode,
        );
    }

    /** 收集流程图中配置了「操作后的资产编号写入数据表单」的资产操作节点及其目标表头。 */
    private static function collectAssetOpDataFormSync($nodes, $validCols)
    {
        $out = array();
        if (!is_array($nodes)) {
            return $out;
        }
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $ntype = isset($node['type']) ? (string) $node['type'] : '';
            if ($ntype === 'assetOp' && !empty($node['dataFormSync'])) {
                $pickCols = array();
                $rawCols = isset($node['dataFormColumns']) && is_array($node['dataFormColumns']) ? $node['dataFormColumns'] : array();
                foreach ($rawCols as $ck) {
                    $ck = trim((string) $ck);
                    if ($ck !== '' && in_array($ck, $validCols, true) && !in_array($ck, $pickCols, true)) {
                        $pickCols[] = $ck;
                    }
                }
                if (count($pickCols) > 0) {
                    $out[] = array(
                        'nodeId' => isset($node['id']) ? (string) $node['id'] : '',
                        'columns' => $pickCols,
                    );
                }
            } elseif ($ntype === 'condition' && isset($node['branches']) && is_array($node['branches'])) {
                foreach ($node['branches'] as $br) {
                    if (is_array($br) && isset($br['nodes']) && is_array($br['nodes'])) {
                        $out = array_merge($out, self::collectAssetOpDataFormSync($br['nodes'], $validCols));
                    }
                }
            }
        }
        return $out;
    }

    public static function flowModeLabel($mode)
    {
        if ($mode === 'all') {
            return '会签';
        }
        if ($mode === 'seq') {
            return '依次审批';
        }
        return '或签';
    }

    /** 动态审批人解析：指定部门所有人 / 指定角色 / 指定人 / 部门负责人 / 直属上级 / Portal 账号。 */
    public function resolveFlowApprovers($node, $ctx, $members, $customRoles = array())
    {
        $active = array();
        foreach ($members as $m) {
            if (!is_array($m) || (isset($m['status']) && $m['status'] === '离职')) {
                continue;
            }
            $active[] = $m;
        }
        $type = isset($node['approverType']) ? $node['approverType'] : 'deptLeader';
        $dept = isset($ctx['applicantDept']) ? trim((string) $ctx['applicantDept']) : '';
        $applicant = isset($ctx['applicantName']) ? (string) $ctx['applicantName'] : '';
        if ($type === 'deptAll') {
            $depts = isset($node['departments']) && is_array($node['departments']) ? array_map(function ($d) { return trim((string) $d); }, $node['departments']) : array();
            $depts = array_values(array_filter($depts));
            if (count($depts) === 0) {
                return array();
            }
            $found = array();
            foreach ($active as $m) {
                if (isset($m['dept']) && in_array(trim((string) $m['dept']), $depts, true)) {
                    $found[] = $m['name'];
                }
            }
            return $found;
        }
        if ($type === 'members') {
            $want = isset($node['approvers']) && is_array($node['approvers']) ? $node['approvers'] : array();
            $found = array();
            foreach ($active as $m) {
                if (in_array($m['name'], $want, true)) {
                    $found[] = $m['name'];
                }
            }
            foreach ($want as $w) {
                if (trim((string) $w) !== '' && !in_array($w, $found, true)) {
                    $found[] = $w;
                }
            }
            return $found;
        }
        if ($type === 'role') {
            $role = isset($node['roleValue']) && $node['roleValue'] !== '' ? (string) $node['roleValue'] : '管理员';
            // 自定义角色的「跨组织审批」开关：未勾选时该角色只接收本组织（申请人所在部门）的审批流；
            // 申请人所在组织没有该角色成员时返回空数组（流程运行时跳过该节点）
            $crossOrg = true;
            foreach ($customRoles as $cr) {
                if (is_array($cr) && isset($cr['name']) && (string) $cr['name'] === $role) {
                    $crossOrg = !empty($cr['crossOrg']);
                    break;
                }
            }
            $inScope = function ($m) use ($role, $crossOrg, $dept) {
                $roles = isset($m['roles']) && is_array($m['roles']) ? $m['roles'] : array();
                if (!in_array($role, $roles, true)) {
                    return false;
                }
                if (!$crossOrg) {
                    if ($dept === '' || trim((string) (isset($m['dept']) ? $m['dept'] : '')) !== $dept) {
                        return false;
                    }
                }
                return true;
            };
            $found = array();
            foreach ($active as $m) {
                if ($m['name'] !== $applicant && $inScope($m)) {
                    $found[] = $m['name'];
                }
            }
            if (count($found) === 0) {
                // 仅剩申请人本人也具备该角色时才由申请人审批；非跨组织且本组织无其他成员时同样跳过
                foreach ($active as $m) {
                    if ($inScope($m)) {
                        $found[] = $m['name'];
                    }
                }
            }
            return $found;
        }
        if ($type === 'portalAccount') {
            $want = isset($node['portalAccounts']) && is_array($node['portalAccounts']) ? $node['portalAccounts'] : array();
            $wantLower = array_map('strtolower', array_map('strval', $want));
            $found = array();
            foreach ($active as $m) {
                if (isset($m['portalAccount']) && $m['portalAccount'] !== '' && in_array(strtolower((string) $m['portalAccount']), $wantLower, true)) {
                    $found[] = $m['name'];
                }
            }
            return $found;
        }
        // deptLeader / superior：申请人所在部门负责人（title 含 负责人/经理/主管/总监），
        // 否则该部门管理员 → 全部管理员 → 该部门在职成员
        $deptMembers = array_values(array_filter($active, function ($m) use ($dept) {
            return $dept !== '' && isset($m['dept']) && trim((string) $m['dept']) === $dept;
        }));
        $leaders = array_values(array_filter($deptMembers, function ($m) {
            $t = isset($m['title']) ? (string) $m['title'] : '';
            return $t !== '' && preg_match('/负责人|经理|主管|总监/u', $t);
        }));
        if (count($leaders) > 0) {
            return array_map(function ($m) { return $m['name']; }, $leaders);
        }
        $deptAdmins = array_values(array_filter($deptMembers, function ($m) {
            return isset($m['roles']) && is_array($m['roles']) && (in_array('管理员', $m['roles'], true) || in_array('系统管理员', $m['roles'], true));
        }));
        if (count($deptAdmins) > 0) {
            return array_map(function ($m) { return $m['name']; }, $deptAdmins);
        }
        $admins = array_values(array_filter($active, function ($m) {
            return isset($m['roles']) && is_array($m['roles']) && (in_array('管理员', $m['roles'], true) || in_array('系统管理员', $m['roles'], true));
        }));
        if (count($admins) > 0) {
            return array_map(function ($m) { return $m['name']; }, $admins);
        }
        return array_map(function ($m) { return $m['name']; }, $deptMembers);
    }

    /** 解析抄送节点接收人：申请人 / 任意角色成员 / 部门全部在职成员 / 指定人（可同时存在，自动去重）。 */
    public function resolveFlowCcRecipients($node, $ctx, $members, $customRoles = array())
    {
        $active = array();
        foreach ($members as $m) {
            if (!is_array($m) || (isset($m['status']) && $m['status'] === '离职')) {
                continue;
            }
            $active[] = $m;
        }
        $targets = self::normalizeCcTargets($node);
        $applicant = isset($ctx['applicantName']) ? trim((string) $ctx['applicantName']) : '';
        $dept = isset($ctx['applicantDept']) ? trim((string) $ctx['applicantDept']) : '';
        $out = array();
        $push = function ($name) use (&$out) {
            $name = trim((string) $name);
            if ($name !== '' && !in_array($name, $out, true)) {
                $out[] = $name;
            }
        };
        foreach ($targets as $t) {
            $kind = isset($t['kind']) ? (string) $t['kind'] : '';
            $value = isset($t['value']) ? trim((string) $t['value']) : '';
            if ($kind === 'applicant') {
                $push($applicant);
                continue;
            }
            if ($kind === 'role') {
                if ($value === '') {
                    continue;
                }
                foreach ($active as $m) {
                    $roles = isset($m['roles']) && is_array($m['roles']) ? $m['roles'] : array();
                    if (in_array($value, $roles, true)) {
                        $push(isset($m['name']) ? $m['name'] : '');
                    }
                }
                // 超级管理员档案拥有全部角色：抄送「管理员」角色时本地 admin 账号也可在管理员模式查阅
                if ($value === '管理员') {
                    $push('超级管理员');
                }
                continue;
            }
            if ($kind === 'dept') {
                if ($value === '') {
                    continue;
                }
                foreach ($active as $m) {
                    if (isset($m['dept']) && trim((string) $m['dept']) === $value) {
                        $push(isset($m['name']) ? $m['name'] : '');
                    }
                }
                continue;
            }
            if ($kind === 'person') {
                if ($value === '') {
                    continue;
                }
                foreach ($active as $m) {
                    if (isset($m['name']) && trim((string) $m['name']) === $value) {
                        $push($m['name']);
                        break;
                    }
                }
                continue;
            }
            if ($kind === 'deptLeader') {
                // 与审批节点的部门负责人解析保持一致：部门负责人 → 部门管理员 → 全部管理员 → 部门成员
                $deptMembers = array_values(array_filter($active, function ($m) use ($dept) {
                    return $dept !== '' && isset($m['dept']) && trim((string) $m['dept']) === $dept;
                }));
                $leaders = array_values(array_filter($deptMembers, function ($m) {
                    $title = isset($m['title']) ? (string) $m['title'] : '';
                    return $title !== '' && preg_match('/负责人|经理|主管|总监/u', $title);
                }));
                if (count($leaders) > 0) {
                    foreach ($leaders as $m) {
                        $push(isset($m['name']) ? $m['name'] : '');
                    }
                    continue;
                }
                $deptAdmins = array_values(array_filter($deptMembers, function ($m) {
                    return isset($m['roles']) && is_array($m['roles']) && (in_array('管理员', $m['roles'], true) || in_array('系统管理员', $m['roles'], true));
                }));
                if (count($deptAdmins) > 0) {
                    foreach ($deptAdmins as $m) {
                        $push(isset($m['name']) ? $m['name'] : '');
                    }
                    continue;
                }
                $admins = array_values(array_filter($active, function ($m) {
                    return isset($m['roles']) && is_array($m['roles']) && (in_array('管理员', $m['roles'], true) || in_array('系统管理员', $m['roles'], true));
                }));
                if (count($admins) > 0) {
                    foreach ($admins as $m) {
                        $push(isset($m['name']) ? $m['name'] : '');
                    }
                    continue;
                }
                foreach ($deptMembers as $m) {
                    $push(isset($m['name']) ? $m['name'] : '');
                }
            }
        }
        return $out;
    }

    /** 拍平模板表单字段：条件表单只返回其内部子字段（并标记 conditional），普通字段原样返回。 */
    private static function flattenFormFields($fields)
    {
        $out = array();
        if (!is_array($fields)) {
            return $out;
        }
        foreach ($fields as $f) {
            if (!is_array($f)) {
                continue;
            }
            $type = isset($f['type']) ? trim((string) $f['type']) : '';
            if ($type === '条件表单') {
                foreach (self::flattenFormFields(isset($f['fields']) ? $f['fields'] : array()) as $child) {
                    $child['conditional'] = true;
                    $out[] = $child;
                }
                continue;
            }
            $name = isset($f['name']) ? trim((string) $f['name']) : '';
            if ($name !== '') {
                $out[] = $f;
            }
        }
        return $out;
    }

    /** 条件分支求值：支持多选判断字段；多字段时任一字段满足（logic=all 时为全部字段满足）。 */
    public function evalFlowCondition($branch, $ctx)
    {
        if (!is_array($branch) || !empty($branch['isDefault'])) {
            return true;
        }
        $fieldList = array();
        if (isset($branch['fields']) && is_array($branch['fields'])) {
            foreach ($branch['fields'] as $bf) {
                $bf = trim((string) $bf);
                if ($bf !== '' && !in_array($bf, $fieldList, true)) {
                    $fieldList[] = $bf;
                }
            }
        }
        $legacyField = isset($branch['field']) ? trim((string) $branch['field']) : '';
        if (count($fieldList) === 0 && $legacyField !== '') {
            $fieldList[] = $legacyField;
        }
        if (count($fieldList) === 0) {
            return false;
        }
        $op = isset($branch['op']) ? (string) $branch['op'] : 'eq';
        $value = isset($branch['value']) ? (string) $branch['value'] : '';
        $values = array();
        if (isset($branch['values']) && is_array($branch['values'])) {
            foreach ($branch['values'] as $bv) {
                $bv = trim((string) $bv);
                if ($bv !== '' && !in_array($bv, $values, true)) {
                    $values[] = $bv;
                }
            }
        }
        $logic = (isset($branch['logic']) && $branch['logic'] === 'all') ? 'all' : 'any';
        foreach ($fieldList as $fk) {
            $ok = $this->evalSingleFlowCondition($fk, $op, $value, $ctx, $values);
            if ($logic === 'any' && $ok) {
                return true;
            }
            if ($logic === 'all' && !$ok) {
                return false;
            }
        }
        return $logic === 'all';
    }

    private function evalSingleFlowCondition($field, $op, $value, $ctx, $values = array())
    {
        if ($field === '') {
            return false;
        }
        if (strpos($field, 'field:') === 0) {
            $fname = substr($field, 6);
            $fields = isset($ctx['fields']) && is_array($ctx['fields']) ? $ctx['fields'] : array();
            $actual = isset($fields[$fname]) ? (string) $fields[$fname] : '';
        } else {
            $actual = isset($ctx[$field]) ? (string) $ctx[$field] : '';
        }
        if ($op === 'empty') {
            return trim($actual) === '';
        }
        if ($op === 'not_empty') {
            return trim($actual) !== '';
        }
        $a = trim($actual);
        $compareValues = array();
        if (is_array($values)) {
            foreach ($values as $v) {
                $v = trim((string) $v);
                if ($v !== '' && !in_array($v, $compareValues, true)) {
                    $compareValues[] = $v;
                }
            }
        }
        if (count($compareValues) === 0) {
            $compareValues[] = trim($value);
        }
        $b = $compareValues[0];
        if (in_array($op, array('gt', 'gte', 'lt', 'lte'), true)) {
            $an = (float) preg_replace('/[^0-9.\-]/', '', $a);
            $bn = (float) preg_replace('/[^0-9.\-]/', '', $b);
            if ($op === 'gt') {
                return $an > $bn;
            }
            if ($op === 'gte') {
                return $an >= $bn;
            }
            if ($op === 'lt') {
                return $an < $bn;
            }
            return $an <= $bn;
        }
        if ($op === 'contains') {
            foreach ($compareValues as $v) {
                if ($v === '' || self::textContains($a, $v)) {
                    return true;
                }
            }
            return false;
        }
        if ($op === 'not_contains') {
            foreach ($compareValues as $v) {
                if ($v !== '' && self::textContains($a, $v)) {
                    return false;
                }
            }
            return true;
        }
        if ($op === 'ne') {
            foreach ($compareValues as $v) {
                if (strtolower($a) === strtolower($v)) {
                    return false;
                }
            }
            return true;
        }
        foreach ($compareValues as $v) {
            if (strtolower($a) === strtolower($v)) {
                return true;
            }
        }
        return false;
    }

    private static function textContains($haystack, $needle)
    {
        if ($needle === '') {
            return true;
        }
        if (function_exists('mb_stripos')) {
            return mb_stripos($haystack, $needle, 0, 'UTF-8') !== false;
        }
        return stripos($haystack, $needle) !== false;
    }

    /** 按节点图展开运行步骤（条件分支按上下文选路）。 */
    public function buildFlowSteps($flow, $ctx, $members, $customRoles = array())
    {
        $graph = self::normalizeFlowGraph($flow);
        $steps = array();
        $prevApprovers = array();
        $walk = function ($nodes) use (&$walk, &$steps, &$prevApprovers, $ctx, $members, $customRoles) {
            foreach ($nodes as $node) {
                $type = isset($node['type']) ? $node['type'] : 'approval';
                if ($type === 'condition') {
                    $branches = isset($node['branches']) && is_array($node['branches']) ? $node['branches'] : array();
                    $chosen = null;
                    foreach ($branches as $b) {
                        if (!empty($b['isDefault'])) {
                            continue;
                        }
                        if ($this->evalFlowCondition($b, $ctx)) {
                            $chosen = $b;
                            break;
                        }
                    }
                    if ($chosen === null) {
                        foreach ($branches as $b) {
                            if (!empty($b['isDefault'])) {
                                $chosen = $b;
                                break;
                            }
                        }
                    }
                    if ($chosen === null && count($branches) > 0) {
                        $chosen = $branches[count($branches) - 1];
                    }
                    if ($chosen !== null && isset($chosen['nodes']) && is_array($chosen['nodes'])) {
                        $walk($chosen['nodes']);
                    }
                    continue;
                }
                if ($type === 'cc') {
                    $ccRecipients = $this->resolveFlowCcRecipients($node, $ctx, $members, $customRoles);
                    $steps[] = array(
                        'id' => $node['id'], 'type' => 'cc', 'title' => isset($node['title']) && $node['title'] !== '' ? $node['title'] : '抄送',
                        'approvers' => array(), 'mode' => 'or', 'state' => 'done', 'approvedBy' => array(),
                        'time' => '', 'auto' => true,
                        'note' => count($ccRecipients) > 0 ? implode('、', $ccRecipients) : (isset($node['recipients']) ? (string) $node['recipients'] : ''),
                        'recipients' => $ccRecipients,
                        'ccTargets' => isset($node['ccTargets']) && is_array($node['ccTargets']) ? $node['ccTargets'] : self::normalizeCcTargets($node),
                    );
                    continue;
                }
                if ($type === 'handle') {
                    $steps[] = array(
                        'id' => $node['id'], 'type' => 'handle',
                        'title' => isset($node['title']) && $node['title'] !== '' ? $node['title'] : '办理节点',
                        'assignee' => isset($node['assignee']) ? (string) $node['assignee'] : '',
                        'approvers' => array(), 'mode' => 'or', 'state' => 'pending', 'approvedBy' => array(), 'time' => '', 'note' => '',
                    );
                    continue;
                }
                if ($type === 'assetOp') {
                    /* 资产操作节点：由上一个审批节点的审批人办理，默认条目为申请人选择的资产 */
                    $statuses = isset($ctx['assetStatuses']) && is_array($ctx['assetStatuses']) && count($ctx['assetStatuses']) > 0
                        ? array_values(array_map('strval', $ctx['assetStatuses']))
                        : array('在库', '使用中', '借出', '维修中', '已报废');
                    $assetIds = isset($ctx['assetIds']) && is_array($ctx['assetIds']) ? array_values($ctx['assetIds']) : array();
                    $assetItems = array();
                    if (count($assetIds) > 0) {
                        $placeholders = implode(',', array_fill(0, count($assetIds), '?'));
                        $st = $this->pdo->prepare('SELECT id, name, status, user_name FROM assets WHERE id IN (' . $placeholders . ')');
                        $st->execute($assetIds);
                        $amap = array();
                        foreach ($st->fetchAll() as $ar) {
                            $amap[$ar['id']] = $ar;
                        }
                        foreach ($assetIds as $aid) {
                            if (isset($amap[$aid])) {
                                $u = isset($amap[$aid]['user_name']) ? (string) $amap[$aid]['user_name'] : '';
                                $assetItems[] = array(
                                    'id' => (string) $amap[$aid]['id'],
                                    'name' => (string) $amap[$aid]['name'],
                                    'status' => (string) $amap[$aid]['status'],
                                    'user' => ($u === '—') ? '' : $u,
                                );
                            } else {
                                $assetItems[] = array('id' => (string) $aid, 'name' => '', 'status' => '', 'user' => '');
                            }
                        }
                    }
                    $opApprovers = $prevApprovers;
                    $step = array(
                        'id' => $node['id'], 'type' => 'assetOp',
                        'title' => isset($node['title']) && $node['title'] !== '' ? $node['title'] : '资产操作',
                        'approvers' => $opApprovers, 'mode' => 'or',
                        'state' => 'pending', 'approvedBy' => array(), 'time' => '', 'note' => '',
                        'defaultStatus' => isset($node['defaultStatus']) ? (string) $node['defaultStatus'] : '',
                        'statuses' => $statuses, 'assets' => $assetItems,
                    );
                    if (count($opApprovers) === 0) {
                        $step['state'] = 'done';
                        $step['note'] = '无上一个审批人，系统自动跳过';
                        $step['auto'] = true;
                    }
                    $steps[] = $step;
                    continue;
                }
                $approvers = $this->resolveFlowApprovers($node, $ctx, $members, $customRoles);
                $step = array(
                    'id' => $node['id'], 'type' => 'approval',
                    'title' => isset($node['title']) && $node['title'] !== '' ? $node['title'] : '审批节点',
                    'approvers' => $approvers, 'mode' => isset($node['mode']) ? $node['mode'] : 'or',
                    'state' => 'pending', 'approvedBy' => array(), 'time' => '', 'note' => '',
                );
                if (count($approvers) === 0) {
                    $step['state'] = 'done';
                    $step['note'] = '无匹配审批人，系统自动跳过';
                    $step['auto'] = true;
                } else {
                    $prevApprovers = $approvers;
                }
                $steps[] = $step;
            }
        };
        $walk($graph['nodes']);
        return $steps;
    }

    public function prepareFlowRuntime($flow, $ctx, $members, $customRoles = array())
    {
        $steps = $this->buildFlowSteps($flow, $ctx, $members, $customRoles);
        $first = null;
        foreach ($steps as $i => $s) {
            if ($s['state'] === 'pending') {
                $first = $i;
                break;
            }
        }
        if ($first !== null) {
            $steps[$first]['state'] = 'current';
        }
        return array('steps' => $steps, 'current' => $first === null ? -1 : $first, 'status' => $first === null ? 'done' : 'running');
    }

    /** 由运行时步骤生成员工端票单展示（steps / progress / pill / meta / rejectReason）。 */
    public function buildTicketFromRuntime($runtime, $ctx, $submittedShort, $attachments = array())
    {
        $steps = isset($runtime['steps']) && is_array($runtime['steps']) ? $runtime['steps'] : array();
        $nowShort = date('m-d H:i');
        $ticketSteps = array(array('name' => '提交申请', 'state' => 'done', 'time' => $submittedShort));
        $currentNode = '归档完成';
        $currentApprovers = array();
        $currentMode = '';
        $posCurrent = 0;
        $rejectedNode = isset($runtime['rejectedNode']) ? (string) $runtime['rejectedNode'] : '';
        foreach ($steps as $i => $s) {
            $name = isset($s['title']) ? (string) $s['title'] : '节点';
            $state = isset($s['state']) ? (string) $s['state'] : 'pending';
            $opinionText = '';
            if (isset($s['opinions']) && is_array($s['opinions']) && count($s['opinions']) > 0) {
                $parts = array();
                foreach ($s['opinions'] as $op) {
                    if (!is_array($op) || !isset($op['opinion'])) {
                        continue;
                    }
                    $opText = trim((string) $op['opinion']);
                    if ($opText === '') {
                        continue;
                    }
                    $who = isset($op['actor']) ? trim((string) $op['actor']) : '';
                    $res = isset($op['result']) ? trim((string) $op['result']) : '';
                    $prefix = $who !== '' ? ($who . ($res !== '' ? '（' . $res . '）' : '')) : $res;
                    $parts[] = ($prefix !== '' ? $prefix . '：' : '') . $opText;
                }
                $opinionText = implode('；', $parts);
            } elseif (isset($s['opinion']) && trim((string) $s['opinion']) !== '') {
                $opinionText = trim((string) $s['opinion']);
            }
            if ($state === 'done') {
                $stepTimeText = isset($s['time']) ? (string) $s['time'] : '';
                if ($stepTimeText === '' && isset($s['type']) && $s['type'] === 'cc') {
                    $ccNames = isset($s['recipients']) && is_array($s['recipients']) ? $s['recipients'] : array();
                    if (count($ccNames) > 0) {
                        $stepTimeText = '抄送：' . implode('、', $ccNames);
                    } elseif (!empty($s['note'])) {
                        $stepTimeText = '抄送：' . (string) $s['note'];
                    }
                }
                $ticketStep = array('name' => $name, 'state' => 'done', 'time' => $stepTimeText);
                if ($opinionText !== '') {
                    $ticketStep['opinion'] = $opinionText;
                }
                $ticketSteps[] = $ticketStep;
            } elseif ($state === 'rejected') {
                if ($rejectedNode === '') {
                    $rejectedNode = $name;
                }
                $ticketStep = array('name' => $name . ' · 已驳回', 'state' => 'rejected', 'time' => isset($s['time']) ? (string) $s['time'] : $nowShort);
                if ($opinionText !== '') {
                    $ticketStep['opinion'] = $opinionText;
                }
                $ticketSteps[] = $ticketStep;
            } elseif ($state === 'cancelled') {
                $ticketStep = array('name' => $name . ' · 已撤销', 'state' => 'rejected', 'time' => isset($s['time']) ? (string) $s['time'] : $nowShort);
                if ($opinionText !== '') {
                    $ticketStep['opinion'] = $opinionText;
                }
                $ticketSteps[] = $ticketStep;
            } elseif ($state === 'current') {
                $posCurrent = count($ticketSteps);
                $currentNode = $name;
                $currentApprovers = isset($s['approvers']) && is_array($s['approvers']) ? $s['approvers'] : array();
                $currentMode = isset($s['mode']) ? (string) $s['mode'] : 'or';
                if (isset($s['type']) && $s['type'] === 'handle') {
                    $assignee = isset($s['assignee']) ? (string) $s['assignee'] : '';
                    $wait = $assignee !== '' ? ($assignee . '处理') : '待办理';
                } elseif (isset($s['type']) && $s['type'] === 'assetOp') {
                    $wait = count($currentApprovers) > 0 ? ('待 ' . implode('、', $currentApprovers) . ' 办理资产操作') : '待办理资产操作';
                } else {
                    $wait = count($currentApprovers) > 0 ? ('待 ' . implode('、', $currentApprovers) . ' 处理') : '待处理';
                }
                $ticketStep = array('name' => $name, 'state' => 'current', 'time' => $wait, 'stateTag' => '进行中');
                if ($opinionText !== '') {
                    $ticketStep['opinion'] = $opinionText;
                }
                $ticketSteps[] = $ticketStep;
            } else {
                $ticketStep = array('name' => $name, 'state' => 'todo', 'time' => '待处理');
                if ($opinionText !== '') {
                    $ticketStep['opinion'] = $opinionText;
                }
                $ticketSteps[] = $ticketStep;
            }
        }
        $total = count($ticketSteps) + 1;
        $isEnded = isset($runtime['status']) && $runtime['status'] === 'done';
        $isRejected = isset($runtime['status']) && $runtime['status'] === 'ended';
        $isCancelled = isset($runtime['status']) && $runtime['status'] === 'cancelled';
        $modeLabel = self::flowModeLabel($currentMode);
        $meta = array(array('申请人', isset($ctx['applicantName']) ? (string) $ctx['applicantName'] : ''));
        if (!$isEnded && !$isRejected && !$isCancelled) {
            $approverText = count($currentApprovers) > 0 ? (implode('、', $currentApprovers) . ' · ' . $modeLabel) : ($modeLabel !== '' ? $modeLabel : '—');
            $meta[] = array('审批人', $approverText);
        }
        $meta[] = array('提交时间', isset($ctx['submittedAt']) && $ctx['submittedAt'] !== '' ? (string) $ctx['submittedAt'] : $nowShort);
        if (!empty($ctx['asset'])) {
            $meta[] = array('关联资产', (string) $ctx['asset']);
        }
        if (!empty($ctx['date'])) {
            $meta[] = array('期望日期', (string) $ctx['date']);
        }
        if ($isEnded) {
            $meta[] = array('完成时间', $nowShort);
        }
        if ($isCancelled) {
            $cancelAt = isset($runtime['cancelledAt']) && $runtime['cancelledAt'] !== '' ? (string) $runtime['cancelledAt'] : $nowShort;
            $meta[] = array('撤销时间', $cancelAt);
        }
        if ($isEnded) {
            $ticket = array(
                'updatedText' => '完成于 ' . $nowShort, 'ticketStatus' => 'ended',
                'pill' => '已完成', 'pillClass' => 'pill-done',
                'progress' => array('plain' => '流程完成 · 进度 ' . $total . ' / ' . $total),
                'steps' => $ticketSteps, 'meta' => $meta, 'rejectReason' => null,
            );
        } elseif ($isRejected) {
            $reason = isset($runtime['rejectReason']) && $runtime['rejectReason'] !== '' ? (string) $runtime['rejectReason'] : '审批驳回，请修改后重提';
            $ticket = array(
                'updatedText' => '驳回于 ' . $nowShort, 'ticketStatus' => 'ended',
                'pill' => '已驳回', 'pillClass' => 'pill-dashed',
                'progress' => array('prefix' => '当前节点：', 'node' => ($rejectedNode !== '' ? $rejectedNode : $currentNode) . ' · 已驳回', 'accent' => true, 'suffix' => ' · 可修改后重提'),
                'steps' => $ticketSteps, 'meta' => $meta, 'rejectReason' => $reason,
            );
        } elseif ($isCancelled) {
            $cancelAt = isset($runtime['cancelledAt']) && $runtime['cancelledAt'] !== '' ? (string) $runtime['cancelledAt'] : $nowShort;
            $cancelShort = strlen($cancelAt) >= 16 ? substr($cancelAt, 5, 11) : $cancelAt;
            $ticket = array(
                'updatedText' => '撤销于 ' . $cancelShort, 'ticketStatus' => 'ended',
                'pill' => '已撤销', 'pillClass' => 'pill-dashed',
                'progress' => array('plain' => '申请已撤销 · 流程已终止'),
                'steps' => $ticketSteps, 'meta' => $meta, 'rejectReason' => null,
            );
        } else {
            $ticket = array(
                'updatedText' => '更新于 ' . $nowShort, 'ticketStatus' => 'active',
                'pill' => '审批中', 'pillClass' => 'pill-accent',
                'progress' => array('prefix' => '当前节点：', 'node' => $currentNode, 'accent' => false, 'suffix' => ' · 进度 ' . ($posCurrent + 1) . ' / ' . $total),
                'steps' => $ticketSteps, 'meta' => $meta, 'rejectReason' => null,
            );
        }
        $ticket['attachments'] = $attachments;
        return $ticket;
    }

    private function contextFromRow($row, $formData)
    {
        return array(
            'type' => isset($row['type']) ? (string) $row['type'] : '',
            'subject' => isset($formData['subject']) ? (string) $formData['subject'] : '',
            'asset' => isset($formData['asset']) ? (string) $formData['asset'] : '',
            'date' => isset($formData['date']) ? (string) $formData['date'] : '',
            'applicantName' => isset($row['applicant_name']) ? (string) $row['applicant_name'] : '',
            'applicantDept' => isset($row['applicant_dept']) ? (string) $row['applicant_dept'] : '',
            'applicantUid' => isset($row['applicant_uid']) ? (string) $row['applicant_uid'] : '',
            'submittedAt' => isset($row['submitted_at']) ? (string) $row['submitted_at'] : '',
            'submittedShort' => isset($formData['submittedShort']) ? (string) $formData['submittedShort'] : (isset($row['submitted_at']) ? substr((string) $row['submitted_at'], 5, 11) : ''),
            'fields' => isset($formData['fields']) && is_array($formData['fields']) ? $formData['fields'] : array(),
        );
    }

    private function nextLogOrder($id)
    {
        $st = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM oa_request_logs WHERE request_id = ?');
        $st->execute(array($id));
        return (int) $st->fetchColumn();
    }

    private function buildDecideResult($id, $session = null)
    {
        $approval = null;
        foreach ($this->fetchRequests(true, $session) as $ap) {
            if ($ap['id'] === $id) {
                $approval = $ap;
                break;
            }
        }
        $ticket = null;
        foreach ($this->fetchRequests(false) as $t) {
            if ($t['id'] === $id) {
                $ticket = $t;
                break;
            }
        }
        return array('approval' => $approval, 'ticket' => $ticket);
    }

    /** 归一化「截止时间」字段：长期/不限时 → 长期；日期时间统一为 YYYY-MM-DD HH:MM:SS。 */
    private static function normalizeDeadlineValue($raw)
    {
        $v = trim((string) $raw);
        if ($v === '') {
            return '';
        }
        if (in_array($v, array('长期', '不限时', '长期（不限时）', '不限时（长期）', '永久'), true)) {
            return '长期';
        }
        $v = str_replace(array('T', '/'), array(' ', '-'), $v);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2})(?::(\d{2}))?$/', $v, $m)) {
            return $m[1] . ' ' . $m[2] . ':' . (isset($m[3]) && $m[3] !== '' ? $m[3] : '00');
        }
        return $v;
    }

    /** 资产操作状态为使用中/借出等领用类状态时，使用人默认取当前申请人。 */
    private static function assetOpStatusUsesApplicant($status)
    {
        $status = trim((string) $status);
        if (in_array($status, array('使用中', '借出', '借用', '借用中', '在用', '领用'), true)) {
            return true;
        }
        return strpos($status, '借') !== false;
    }

    /** 审批决定：同意 / 驳回，按节点配置推进流程（或签 / 会签 / 依次审批 / 条件分支已展开）；资产操作节点同时更新资产台账与历史。 */
    public function decideRequest($id, $action, $actor, $comment = '', $assetOps = array(), $actorIsSuperAdmin = false, $actorIsAdmin = false)
    {
        $id = trim((string) $id);
        $actor = trim((string) $actor) !== '' ? trim((string) $actor) : '周子健';
        if ($id === '') {
            throw new ApiError('缺少审批单编号');
        }
        $pdo = $this->pdo;
        $stmt = $pdo->prepare('SELECT * FROM oa_requests WHERE id = ? LIMIT 1');
        $stmt->execute(array($id));
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiError('审批单不存在：' . $id, 404);
        }
        if ($row['status'] === 'processed') {
            throw new ApiError('该审批单已处理');
        }
        $resultSession = array(
            'name' => $actor,
            'superAdmin' => (bool) $actorIsSuperAdmin,
            'roles' => array('员工', '管理员'),
        );
        $approve = ($action !== 'reject');
        $comment = trim((string) $comment);
        if (function_exists('mb_substr')) {
            $comment = mb_substr($comment, 0, 500, 'UTF-8');
        } else {
            $comment = substr($comment, 0, 500);
        }
        $now = date('Y-m-d H:i');
        $short = date('m-d H:i');
        $formData = ams_jdecode($row['form_data_json'], array());
        if (!is_array($formData)) {
            $formData = array();
        }
        $runtime = isset($formData['_runtime']) && is_array($formData['_runtime']) ? $formData['_runtime'] : null;

        if ($runtime === null) {
            // 无流程运行时的旧版静态审批单：仅管理员可处理
            if (!$actorIsSuperAdmin && !$actorIsAdmin) {
                throw new ApiError('仅管理员可处理该审批单', 403);
            }
            // 直接标记处理结果并同步员工端票单状态
            $result = $approve ? '已同意' : '已驳回';
            $legacyTicket = ams_jdecode($row['ticket_json'], array());
            if (!is_array($legacyTicket)) {
                $legacyTicket = array();
            }
            $legacyTicket['ticketStatus'] = 'ended';
            if ($approve) {
                $legacyTicket['pill'] = '已完成';
                $legacyTicket['pillClass'] = 'pill-done';
                $legacyTicket['updatedText'] = '完成于 ' . $short;
                $legacyTicket['progress'] = array('plain' => '审批通过 · 流程已完成');
            } else {
                $legacyTicket['pill'] = '已驳回';
                $legacyTicket['pillClass'] = 'pill-dashed';
                $legacyTicket['updatedText'] = '驳回于 ' . $short;
                $legacyTicket['progress'] = array('plain' => '审批驳回 · 流程已结束');
                $legacyTicket['rejectReason'] = $comment !== '' ? $comment : '审批驳回';
            }
            if (isset($legacyTicket['steps']) && is_array($legacyTicket['steps'])) {
                foreach ($legacyTicket['steps'] as $si => $st) {
                    if (!is_array($st)) {
                        continue;
                    }
                    $stState = isset($st['state']) ? (string) $st['state'] : '';
                    if ($approve) {
                        if ($stState !== 'done') {
                            $legacyTicket['steps'][$si]['state'] = 'done';
                            $legacyTicket['steps'][$si]['time'] = $short;
                        }
                        unset($legacyTicket['steps'][$si]['stateTag']);
                    } elseif ($stState === 'current') {
                        $legacyTicket['steps'][$si]['state'] = 'rejected';
                        $legacyTicket['steps'][$si]['time'] = $short;
                        $legacyTicket['steps'][$si]['rejectedBy'] = $actor;
                        unset($legacyTicket['steps'][$si]['stateTag']);
                        break;
                    }
                }
            }
            $legacyNode = $approve ? '归档完成' : '已驳回';
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE oa_requests SET status = ?, result = ?, current_node = ?, ticket_json = ? WHERE id = ?')
                    ->execute(array('processed', $result, $legacyNode, ams_jencode($legacyTicket), $id));
                $logAction = $approve
                    ? ('审批同意' . ($comment !== '' ? '，审批意见：' . $comment : ''))
                    : ('审批驳回' . ($comment !== '' ? '：' . $comment : ''));
                $pdo->prepare('INSERT INTO oa_request_logs (request_id, log_time, actor, action, sort_order) VALUES (?, ?, ?, ?, ?)')
                    ->execute(array($id, $now, $actor, $logAction, $this->nextLogOrder($id)));
                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }
            return $this->buildDecideResult($id, $resultSession);
        }

        $steps = isset($runtime['steps']) && is_array($runtime['steps']) ? $runtime['steps'] : array();
        $cur = -1;
        foreach ($steps as $i => $s) {
            if (isset($s['state']) && $s['state'] === 'current') {
                $cur = $i;
                break;
            }
        }
        if ($cur < 0) {
            throw new ApiError('流程已结束，无可处理节点');
        }
        $step = $steps[$cur];
        $stepTypeNow = isset($step['type']) ? (string) $step['type'] : 'approval';
        $stepApproversNow = isset($step['approvers']) && is_array($step['approvers']) ? $step['approvers'] : array();
        if (!$actorIsSuperAdmin && !$actorIsAdmin && !in_array($actor, $stepApproversNow, true)) {
            throw new ApiError('您不是当前审批节点的审批人，无权处理该审批单', 403);
        }
        if (!$actorIsSuperAdmin && !$actorIsAdmin && $stepTypeNow === 'approval' && isset($step['mode']) && $step['mode'] === 'seq') {
            $approvedByNow = isset($step['approvedBy']) && is_array($step['approvedBy']) ? $step['approvedBy'] : array();
            $firstPendingApprover = '';
            foreach ($stepApproversNow as $seqName) {
                if (!in_array($seqName, $approvedByNow, true)) {
                    $firstPendingApprover = $seqName;
                    break;
                }
            }
            if ($firstPendingApprover !== '' && $actor !== $firstPendingApprover) {
                throw new ApiError('依次审批需等待当前审批人「' . $firstPendingApprover . '」处理', 403);
            }
        }
        $status = 'pending';
        $result = null;
        $node = isset($step['title']) ? (string) $step['title'] : '';
        // 抄送接收人只能发表审批意见 / 标记已读，若同时不是当前节点审批人则禁止执行审批决定
        try {
            $ccCheck = $pdo->prepare('SELECT id FROM oa_cc_receipts WHERE request_id = ? AND recipient = ? LIMIT 1');
            $ccCheck->execute(array($id, $actor));
            if ($ccCheck->fetchColumn() && !$actorIsSuperAdmin) {
                $stepApprovers = isset($step['approvers']) && is_array($step['approvers']) ? $step['approvers'] : array();
                if (!in_array($actor, $stepApprovers, true)) {
                    throw new ApiError('您是该审批单的抄送人，只能发表审批意见或标记已读，不能执行同意/驳回等审批操作');
                }
            }
        } catch (ApiError $e) {
            throw $e;
        } catch (Exception $e) {
            // oa_cc_receipts 尚未创建时忽略
        }
        $logAction = '';
        $assetUpdates = array();
        $permissionJustCompleted = false;
        if (!$approve) {
            $rejectComment = $comment !== '' ? $comment : '审批驳回，请修改后重提';
            $steps[$cur]['state'] = 'rejected';
            $steps[$cur]['time'] = $short;
            $steps[$cur]['rejectedBy'] = $actor;
            if (!isset($steps[$cur]['opinions']) || !is_array($steps[$cur]['opinions'])) {
                $steps[$cur]['opinions'] = array();
            }
            $steps[$cur]['opinions'][] = array('actor' => $actor, 'opinion' => $rejectComment, 'time' => $short, 'result' => '驳回');
            $runtime['steps'] = $steps;
            $runtime['current'] = $cur;
            $runtime['status'] = 'ended';
            $runtime['rejectReason'] = $rejectComment;
            $runtime['rejectedNode'] = $node;
            $status = 'processed';
            $result = '已驳回';
            $logAction = '审批驳回：' . $rejectComment;
        } else {
            $type = isset($step['type']) ? $step['type'] : 'approval';
            $approvers = isset($step['approvers']) && is_array($step['approvers']) ? $step['approvers'] : array();
            $mode = isset($step['mode']) ? $step['mode'] : 'or';
            $approvedBy = isset($step['approvedBy']) && is_array($step['approvedBy']) ? $step['approvedBy'] : array();
            $done = false;
            if ($type === 'handle') {
                if (!in_array($actor, $approvedBy, true)) {
                    $approvedBy[] = $actor;
                }
                $done = true;
                $logAction = '办理完成';
            } elseif ($type === 'assetOp') {
                /* 资产操作节点：支持办理时添加/删除操作资产，按提交列表更新状态与使用人并写入修改历史 */
                $ops = array();
                if (is_array($assetOps)) {
                    foreach ($assetOps as $ok => $ov) {
                        if (is_array($ov) && isset($ov['id'])) {
                            $oid = trim((string) $ov['id']);
                            if ($oid === '') {
                                continue;
                            }
                            $ops[$oid] = array(
                                'status' => isset($ov['status']) ? trim((string) $ov['status']) : '',
                                'user' => isset($ov['user']) ? trim((string) $ov['user']) : '',
                            );
                        } elseif (is_string($ok)) {
                            $oid = trim($ok);
                            if ($oid === '') {
                                continue;
                            }
                            $ops[$oid] = array('status' => is_scalar($ov) ? trim((string) $ov) : '', 'user' => '');
                        }
                    }
                }
                $statuses = isset($step['statuses']) && is_array($step['statuses']) ? $step['statuses'] : array();
                $applicant = isset($row['applicant_name']) ? trim((string) $row['applicant_name']) : '';
                $logParts = array();
                $newAssetItems = array();
                $assetStmt = $this->pdo->prepare('SELECT id, name, status, user_name FROM assets WHERE id = ? LIMIT 1');
                foreach ($ops as $sid => $op) {
                    $assetStmt->execute(array($sid));
                    $arow = $assetStmt->fetch();
                    if (!$arow) {
                        continue;
                    }
                    $aname = isset($arow['name']) ? (string) $arow['name'] : '';
                    $before = isset($arow['status']) ? (string) $arow['status'] : '';
                    $beforeUserRaw = isset($arow['user_name']) ? (string) $arow['user_name'] : '';
                    $beforeUser = ($beforeUserRaw === '—') ? '' : $beforeUserRaw;
                    $wanted = isset($op['status']) ? $op['status'] : '';
                    if ($wanted !== '' && count($statuses) > 0 && !in_array($wanted, $statuses, true)) {
                        $wanted = '';
                    }
                    $after = $wanted !== '' ? $wanted : $before;
                    $givenUser = isset($op['user']) ? $op['user'] : '';
                    if ($givenUser === '—') {
                        $givenUser = '';
                    }
                    if ($after === '在库') {
                        $afterUser = '';
                    } elseif (self::assetOpStatusUsesApplicant($after)) {
                        $afterUser = $givenUser !== '' ? $givenUser : $applicant;
                    } else {
                        $afterUser = $givenUser !== '' ? $givenUser : $beforeUser;
                    }
                    $statusChanged = ($after !== $before);
                    $userChanged = ($afterUser !== $beforeUser);
                    $newAssetItems[] = array('id' => $sid, 'name' => $aname, 'status' => $after, 'user' => $afterUser);
                    if ($statusChanged || $userChanged) {
                        $assetUpdates[] = array(
                            'id' => $sid,
                            'name' => $aname,
                            'before' => $before,
                            'after' => $after,
                            'statusChanged' => $statusChanged,
                            'userBefore' => $beforeUser,
                            'userAfter' => $afterUser,
                            'userChanged' => $userChanged,
                        );
                        $bits = array();
                        if ($statusChanged) {
                            $bits[] = '使用状态 ' . $before . ' → ' . $after;
                        }
                        if ($userChanged) {
                            $bits[] = '使用人 ' . ($beforeUser === '' ? '—' : $beforeUser) . ' → ' . ($afterUser === '' ? '—' : $afterUser);
                        }
                        $logParts[] = $sid . '：' . implode('，', $bits);
                    }
                }
                $steps[$cur]['assets'] = $newAssetItems;
                $steps[$cur]['assetResults'] = $assetUpdates;
                if (!in_array($actor, $approvedBy, true)) {
                    $approvedBy[] = $actor;
                }
                $done = true;
                $logAction = '资产操作完成' . (count($logParts) > 0 ? '：' . implode('；', $logParts) : '（未变更资产）');
            } else {
                $nextApprover = '';
                foreach ($approvers as $apName) {
                    if (!in_array($apName, $approvedBy, true)) {
                        $nextApprover = $apName;
                        break;
                    }
                }
                // 依次审批按顺序取当前审批人；或签/会签优先记录操作人，重复操作时顺延到尚未审批的下一位
                if ($mode === 'seq') {
                    $who = $nextApprover !== '' ? $nextApprover : $actor;
                } else {
                    $who = (in_array($actor, $approvers, true) && !in_array($actor, $approvedBy, true)) ? $actor : ($nextApprover !== '' ? $nextApprover : $actor);
                }
                if (!in_array($who, $approvedBy, true)) {
                    $approvedBy[] = $who;
                }
                $remaining = array_values(array_diff($approvers, $approvedBy));
                if ($mode === 'all') {
                    $done = count($remaining) === 0;
                    $logAction = $done ? '会签通过' : ('会签同意（' . count(array_intersect($approvers, $approvedBy)) . '/' . count($approvers) . '）');
                } elseif ($mode === 'seq') {
                    $done = count($remaining) === 0;
                    $logAction = $done ? '依次审批通过' : ('依次审批同意，下一位：' . $remaining[0]);
                } else {
                    $done = true;
                    $logAction = '审批同意';
                }
                if (!$done && $actorIsSuperAdmin) {
                    // 超级管理员可代签并推进当前审批节点（会签 / 依次审批一次完成）
                    $approvedBy = array_values(array_unique(array_merge($approvedBy, $approvers)));
                    $done = true;
                    $logAction = '超级管理员审批同意（代签当前节点）';
                }
            }
            if ($comment !== '' && $logAction !== '') {
                $logAction .= ($type === 'assetOp' ? '；审批意见：' : '，审批意见：') . $comment;
            }
            if ($comment !== '') {
                if (!isset($steps[$cur]['opinions']) || !is_array($steps[$cur]['opinions'])) {
                    $steps[$cur]['opinions'] = array();
                }
                $steps[$cur]['opinions'][] = array('actor' => $actor, 'opinion' => $comment, 'time' => $short, 'result' => '同意');
            }
            $steps[$cur]['approvedBy'] = $approvedBy;
            $runtime['steps'] = $steps;
            if ($done) {
                $steps[$cur]['state'] = 'done';
                $steps[$cur]['time'] = $short;
                $runtime['steps'] = $steps;
                $nextIdx = null;
                for ($i = $cur + 1; $i < count($steps); $i++) {
                    if (isset($steps[$i]['state']) && $steps[$i]['state'] === 'pending') {
                        $nextIdx = $i;
                        break;
                    }
                }
                if ($nextIdx !== null) {
                    $steps[$nextIdx]['state'] = 'current';
                    $runtime['steps'] = $steps;
                    $runtime['current'] = $nextIdx;
                    $runtime['status'] = 'running';
                    $node = isset($steps[$nextIdx]['title']) ? (string) $steps[$nextIdx]['title'] : '';
                    $status = 'pending';
                    $result = null;
                } else {
                    $runtime['current'] = -1;
                    $runtime['status'] = 'done';
                    $node = '归档完成';
                    $status = 'processed';
                    $result = '已同意';
                    $permissionJustCompleted = true;
                }
            } else {
                $runtime['current'] = $cur;
                $runtime['status'] = 'running';
                $status = 'pending';
                $result = null;
            }
        }
        $ctx = $this->contextFromRow($row, $formData);
        $formData['_runtime'] = $runtime;
        $oldTicket = ams_jdecode($row['ticket_json'], array());
        $attachments = (is_array($oldTicket) && isset($oldTicket['attachments']) && is_array($oldTicket['attachments'])) ? $oldTicket['attachments'] : array();
        $ticket = $this->buildTicketFromRuntime($runtime, $ctx, $ctx['submittedShort'] !== '' ? $ctx['submittedShort'] : $short, $attachments);
        $permissionMeta = null;
        $assetLoanMeta = null;
        if (isset($formData['_permission']) && is_array($formData['_permission'])) {
            $permissionMeta = $formData['_permission'];
        }
        if (isset($formData['_asset_loan']) && is_array($formData['_asset_loan'])) {
            $assetLoanMeta = $formData['_asset_loan'];
        }
        if ($permissionMeta === null && $assetLoanMeta === null && isset($formData['fields']) && is_array($formData['fields']) && isset($formData['fields']['截止时间'])) {
            $fallbackDeadline = self::normalizeDeadlineValue($formData['fields']['截止时间']);
            if ($fallbackDeadline !== '') {
                $fallbackType = isset($formData['fields']['权限类型']) && trim((string) $formData['fields']['权限类型']) !== ''
                    ? trim((string) $formData['fields']['权限类型'])
                    : (isset($row['type']) && trim((string) $row['type']) !== '' ? trim((string) $row['type']) : (string) $row['template_name']);
                $permissionMeta = array('permissionType' => $fallbackType, 'deadline' => $fallbackDeadline);
            }
        }
        $createdPermission = null;
        $createdAssetLoan = null;
        $createdDataFormRow = null;
        $dataFormMeta = (isset($formData['_data_form']) && is_array($formData['_data_form'])) ? $formData['_data_form'] : null;
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE oa_requests SET status = ?, result = ?, current_node = ?, form_data_json = ?, ticket_json = ? WHERE id = ?')
                ->execute(array($status, $result, $node, ams_jencode($formData), ams_jencode($ticket), $id));
            $order = $this->nextLogOrder($id);
            $ins = $pdo->prepare('INSERT INTO oa_request_logs (request_id, log_time, actor, action, sort_order) VALUES (?, ?, ?, ?, ?)');
            $ins->execute(array($id, $now, $actor, $logAction, $order));
            if (isset($runtime['status']) && $runtime['status'] === 'done') {
                $ins->execute(array($id, $now, '系统', '流程完成，归档通知', $order + 1));
            }
            if (count($assetUpdates) > 0) {
                $updAsset = $pdo->prepare('UPDATE assets SET status = ?, user_name = ? WHERE id = ?');
                $ordStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM asset_history WHERE asset_id = ? AND kind = 'modify'");
                $insAHist = $pdo->prepare("INSERT INTO asset_history (asset_id, kind, time, actor, field_label, before_val, after_val, action, note, sort_order) VALUES (?, 'modify', ?, ?, ?, ?, ?, '', NULL, ?)");
                foreach ($assetUpdates as $u) {
                    $updAsset->execute(array($u['after'], $u['userAfter'], $u['id']));
                    if (!empty($u['statusChanged'])) {
                        $ordStmt->execute(array($u['id']));
                        $histOrd = (int) $ordStmt->fetchColumn();
                        $insAHist->execute(array($u['id'], $now, $actor, '使用状态', $u['before'], $u['after'], $histOrd));
                    }
                    if (!empty($u['userChanged'])) {
                        $ordStmt->execute(array($u['id']));
                        $histOrd = (int) $ordStmt->fetchColumn();
                        $insAHist->execute(array($u['id'], $now, $actor, '使用人', ($u['userBefore'] === '' ? '—' : $u['userBefore']), ($u['userAfter'] === '' ? '—' : $u['userAfter']), $histOrd));
                    }
                }
            }
            if ($permissionJustCompleted && $status === 'processed' && $result === '已同意' && is_array($permissionMeta)) {
                $deadlineVal = self::normalizeDeadlineValue(isset($permissionMeta['deadline']) ? $permissionMeta['deadline'] : '');
                if ($deadlineVal !== '') {
                    $permTypeVal = isset($permissionMeta['permissionType']) && trim((string) $permissionMeta['permissionType']) !== ''
                        ? trim((string) $permissionMeta['permissionType'])
                        : ((isset($row['type']) && trim((string) $row['type']) !== '') ? trim((string) $row['type']) : (string) $row['template_name']);
                    $permName = isset($row['applicant_name']) ? (string) $row['applicant_name'] : '';
                    $permOrg = isset($row['applicant_dept']) ? (string) $row['applicant_dept'] : '';
                    $startSec = date('Y-m-d H:i:s');
                    $insPerm = $pdo->prepare('INSERT INTO permission_records (request_id, name, org, permission_type, start_time, deadline) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), org = VALUES(org), permission_type = VALUES(permission_type), start_time = VALUES(start_time), deadline = VALUES(deadline)');
                    $insPerm->execute(array($id, $permName, $permOrg, $permTypeVal, $startSec, $deadlineVal));
                    $permIdStmt = $pdo->prepare('SELECT id FROM permission_records WHERE request_id = ? LIMIT 1');
                    $permIdStmt->execute(array($id));
                    $permRowId = (int) $permIdStmt->fetchColumn();
                    $createdPermission = array(
                        'id' => $permRowId,
                        'requestId' => $id,
                        'name' => $permName,
                        'org' => $permOrg,
                        'permissionType' => $permTypeVal,
                        'startTime' => $startSec,
                        'deadline' => $deadlineVal,
                    );
                }
            }
            if ($permissionJustCompleted && $status === 'processed' && $result === '已同意' && is_array($assetLoanMeta)) {
                $loanDeadlineVal = self::normalizeDeadlineValue(isset($assetLoanMeta['deadline']) ? $assetLoanMeta['deadline'] : '');
                if ($loanDeadlineVal !== '') {
                    $loanName = isset($row['applicant_name']) ? (string) $row['applicant_name'] : '';
                    $loanOrg = isset($row['applicant_dept']) ? (string) $row['applicant_dept'] : '';
                    $loanAsset = isset($assetLoanMeta['assetCode']) ? trim((string) $assetLoanMeta['assetCode']) : '';
                    if ($loanAsset === '' && isset($formData['asset'])) {
                        $loanAsset = trim((string) $formData['asset']);
                    }
                    $loanStartSec = date('Y-m-d H:i:s');
                    $insLoan = $pdo->prepare('INSERT INTO asset_loan_records (request_id, name, org, asset_code, start_time, deadline) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), org = VALUES(org), asset_code = VALUES(asset_code), start_time = VALUES(start_time), deadline = VALUES(deadline)');
                    $insLoan->execute(array($id, $loanName, $loanOrg, $loanAsset, $loanStartSec, $loanDeadlineVal));
                    $loanIdStmt = $pdo->prepare('SELECT id FROM asset_loan_records WHERE request_id = ? LIMIT 1');
                    $loanIdStmt->execute(array($id));
                    $loanRowId = (int) $loanIdStmt->fetchColumn();
                    $createdAssetLoan = array(
                        'id' => $loanRowId,
                        'requestId' => $id,
                        'name' => $loanName,
                        'org' => $loanOrg,
                        'assetCode' => $loanAsset,
                        'startTime' => $loanStartSec,
                        'deadline' => $loanDeadlineVal,
                    );
                }
            }
            if ($permissionJustCompleted && $status === 'processed' && $result === '已同意' && is_array($dataFormMeta)) {
                $createdDataFormRow = $this->appendDataFormRowFromRequest($dataFormMeta, $formData, $id);
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        $decideResult = $this->buildDecideResult($id, $resultSession);
        $decideResult['assetUpdates'] = $assetUpdates;
        if ($createdPermission !== null) {
            $decideResult['permissionRecord'] = $createdPermission;
        }
        if ($createdAssetLoan !== null) {
            $decideResult['assetLoanRecord'] = $createdAssetLoan;
        }
        if ($createdDataFormRow !== null) {
            $decideResult['dataFormRow'] = $createdDataFormRow;
        }
        return $decideResult;
    }

    /** 审批转交：将当前节点的审批人由操作人转交给目标成员，并详细写入审批日志与员工端票单进度。 */
    public function forwardRequest($id, $to, $actor, $comment = '', $actorIsSuperAdmin = false, $actorIsAdmin = false)
    {
        $id = trim((string) $id);
        $to = trim((string) $to);
        $actor = trim((string) $actor);
        if ($id === '') {
            throw new ApiError('缺少审批单编号');
        }
        if ($to === '') {
            throw new ApiError('请选择转交对象');
        }
        if ($actor === '') {
            throw new ApiError('未登录或会话已过期', 401);
        }
        if ($to === $actor) {
            throw new ApiError('不能转交给本人');
        }
        $comment = trim((string) $comment);
        if (function_exists('mb_substr')) {
            $comment = mb_substr($comment, 0, 300, 'UTF-8');
        } else {
            $comment = substr($comment, 0, 300);
        }
        $pdo = $this->pdo;
        $stmt = $pdo->prepare('SELECT * FROM oa_requests WHERE id = ? LIMIT 1');
        $stmt->execute(array($id));
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiError('审批单不存在：' . $id, 404);
        }
        if ($row['status'] === 'processed') {
            throw new ApiError('该审批单已处理，无法转交');
        }
        $target = null;
        foreach ($this->fetchMembers() as $m) {
            if (isset($m['name']) && (string) $m['name'] === $to) {
                $target = $m;
                break;
            }
        }
        if (!$target) {
            throw new ApiError('转交对象不存在：' . $to, 404);
        }
        if (isset($target['status']) && $target['status'] === '离职') {
            throw new ApiError('不能转交给已离职成员：' . $to);
        }
        $now = date('Y-m-d H:i');
        $short = date('m-d H:i');
        $logAction = '转交审批：由 ' . $actor . ' 转交给 ' . $to . ($comment !== '' ? '，转交说明：' . $comment : '');
        $formData = ams_jdecode($row['form_data_json'], array());
        if (!is_array($formData)) {
            $formData = array();
        }
        $runtime = isset($formData['_runtime']) && is_array($formData['_runtime']) ? $formData['_runtime'] : null;
        $targetSession = array('name' => $to, 'superAdmin' => false, 'roles' => self::memberRoles($target));
        $adminSession = array(
            'name' => $actor,
            'superAdmin' => (bool) $actorIsSuperAdmin,
            'roles' => array('员工', '管理员'),
        );
        if ($runtime === null) {
            // 旧版静态审批单：无运行时审批人可替换，仅管理员可转交并记录转交日志
            if (!$actorIsSuperAdmin && !$actorIsAdmin) {
                throw new ApiError('仅管理员可转交该审批单', 403);
            }
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO oa_request_logs (request_id, log_time, actor, action, sort_order) VALUES (?, ?, ?, ?, ?)')
                    ->execute(array($id, $now, $actor, $logAction, $this->nextLogOrder($id)));
                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }
            return $this->buildDecideResult($id, ($actorIsSuperAdmin || $actorIsAdmin) ? $adminSession : $targetSession);
        }
        $steps = isset($runtime['steps']) && is_array($runtime['steps']) ? $runtime['steps'] : array();
        $cur = -1;
        foreach ($steps as $i => $s) {
            if (is_array($s) && isset($s['state']) && $s['state'] === 'current') {
                $cur = $i;
                break;
            }
        }
        if ($cur < 0) {
            throw new ApiError('流程已结束，无可转交节点');
        }
        $step = $steps[$cur];
        $stepApprovers = isset($step['approvers']) && is_array($step['approvers']) ? $step['approvers'] : array();
        if (!$actorIsSuperAdmin && !$actorIsAdmin && !in_array($actor, $stepApprovers, true)) {
            throw new ApiError('您不是当前审批节点的审批人，无权转交该审批单', 403);
        }
        // 替换操作人在审批人列表中的位置；操作人不在列表（如管理员代转交）时追加目标审批人
        $replaced = false;
        foreach ($stepApprovers as $ai => $apName) {
            if ((string) $apName === $actor) {
                $stepApprovers[$ai] = $to;
                $replaced = true;
                break;
            }
        }
        if (!$replaced && !in_array($to, $stepApprovers, true)) {
            $stepApprovers[] = $to;
        }
        $deduped = array();
        foreach ($stepApprovers as $approverName) {
            $approverName = (string) $approverName;
            if ($approverName !== '' && !in_array($approverName, $deduped, true)) {
                $deduped[] = $approverName;
            }
        }
        $steps[$cur]['approvers'] = $deduped;
        if (!isset($steps[$cur]['transfers']) || !is_array($steps[$cur]['transfers'])) {
            $steps[$cur]['transfers'] = array();
        }
        $steps[$cur]['transfers'][] = array('from' => $actor, 'to' => $to, 'time' => $now, 'comment' => $comment);
        if (!isset($steps[$cur]['opinions']) || !is_array($steps[$cur]['opinions'])) {
            $steps[$cur]['opinions'] = array();
        }
        $steps[$cur]['opinions'][] = array(
            'actor' => $actor,
            'opinion' => '转交给 ' . $to . ($comment !== '' ? '：' . $comment : ''),
            'time' => $short,
            'result' => '转交',
        );
        $runtime['steps'] = $steps;
        $formData['_runtime'] = $runtime;
        $ctx = $this->contextFromRow($row, $formData);
        $oldTicket = ams_jdecode($row['ticket_json'], array());
        $attachments = (is_array($oldTicket) && isset($oldTicket['attachments']) && is_array($oldTicket['attachments'])) ? $oldTicket['attachments'] : array();
        $ticket = $this->buildTicketFromRuntime($runtime, $ctx, $ctx['submittedShort'] !== '' ? $ctx['submittedShort'] : $short, $attachments);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE oa_requests SET form_data_json = ?, ticket_json = ? WHERE id = ?')
                ->execute(array(ams_jencode($formData), ams_jencode($ticket), $id));
            $pdo->prepare('INSERT INTO oa_request_logs (request_id, log_time, actor, action, sort_order) VALUES (?, ?, ?, ?, ?)')
                ->execute(array($id, $now, $actor, $logAction, $this->nextLogOrder($id)));
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $this->buildDecideResult($id, ($actorIsSuperAdmin || $actorIsAdmin) ? $adminSession : $targetSession);
    }

    /** 审批最终通过后：按模板字段映射把申请人填写的数据追加为数据表单的一行。 */
    private function appendDataFormRowFromRequest($meta, $formData, $requestId)
    {
        $formId = isset($meta['formId']) ? trim((string) $meta['formId']) : '';
        $mapping = isset($meta['mapping']) && is_array($meta['mapping']) ? $meta['mapping'] : array();
        $autoFill = self::normalizeDataFormFill(isset($meta['autoFill']) ? $meta['autoFill'] : array());
        $hasAutoFill = !empty($autoFill['name']) || !empty($autoFill['dept']) || !empty($autoFill['requestId']);
        $assetOpSync = isset($meta['assetOpSync']) && is_array($meta['assetOpSync']) ? $meta['assetOpSync'] : array();
        $hasAssetSync = count($assetOpSync) > 0;
        if ($formId === '' || (count($mapping) === 0 && !$hasAutoFill && !$hasAssetSync)) {
            return null;
        }
        $forms = $this->fetchDataForms();
        $idx = -1;
        foreach ($forms as $i => $df) {
            if (isset($df['id']) && $df['id'] === $formId) {
                $idx = $i;
                break;
            }
        }
        if ($idx < 0) {
            return null;
        }
        $form = $forms[$idx];
        $validCols = array();
        foreach ($form['columns'] as $col) {
            $validCols[$col['key']] = true;
        }
        $fields = isset($formData['fields']) && is_array($formData['fields']) ? $formData['fields'] : array();
        $cells = array();
        foreach ($mapping as $fieldName => $colKeys) {
            $fname = (string) $fieldName;
            $val = isset($fields[$fname]) && is_scalar($fields[$fname]) ? trim((string) $fields[$fname]) : '';
            if ($val === '') {
                continue;
            }
            foreach ((array) $colKeys as $ck) {
                $ck = (string) $ck;
                if (isset($validCols[$ck])) {
                    $cells[$ck] = $val;
                }
            }
        }
        // 资产操作节点：操作后的资产编号写入所选表头（多个编号用「、」连接）
        if ($hasAssetSync) {
            $rtSteps = isset($formData['_runtime']['steps']) && is_array($formData['_runtime']['steps']) ? $formData['_runtime']['steps'] : array();
            foreach ($assetOpSync as $sync) {
                if (!is_array($sync)) {
                    continue;
                }
                $nodeId = isset($sync['nodeId']) ? (string) $sync['nodeId'] : '';
                $syncCols = isset($sync['columns']) && is_array($sync['columns']) ? $sync['columns'] : array();
                if (count($syncCols) === 0) {
                    continue;
                }
                $assetIds = array();
                foreach ($rtSteps as $st) {
                    if (!is_array($st) || !isset($st['type']) || $st['type'] !== 'assetOp') {
                        continue;
                    }
                    if ($nodeId !== '' && (!isset($st['id']) || (string) $st['id'] !== $nodeId)) {
                        continue;
                    }
                    $stAssets = isset($st['assets']) && is_array($st['assets']) ? $st['assets'] : array();
                    foreach ($stAssets as $sa) {
                        $aid = is_array($sa) ? (isset($sa['id']) ? trim((string) $sa['id']) : '') : trim((string) $sa);
                        if ($aid !== '' && !in_array($aid, $assetIds, true)) {
                            $assetIds[] = $aid;
                        }
                    }
                }
                if (count($assetIds) === 0) {
                    continue;
                }
                $assetText = implode('、', $assetIds);
                foreach ($syncCols as $ck) {
                    $ck = (string) $ck;
                    if (isset($validCols[$ck])) {
                        $cells[$ck] = $assetText;
                    }
                }
            }
        }
        // 申请人基础信息自动填入：按表头名称匹配（姓名 / 组织 / 审批单号），字段手动映射的单元格优先
        if ($hasAutoFill) {
            $fillValues = array(
                'name' => isset($formData['applicantName']) ? trim((string) $formData['applicantName']) : '',
                'dept' => isset($formData['applicantDept']) ? trim((string) $formData['applicantDept']) : '',
                'requestId' => trim((string) $requestId),
            );
            $fillKeywords = array(
                'name' => array('姓名', '申请人'),
                'dept' => array('组织', '部门'),
                'requestId' => array('审批单号', '单号', '审批编号'),
            );
            foreach ($fillKeywords as $fillKey => $keywords) {
                if (empty($autoFill[$fillKey]) || $fillValues[$fillKey] === '') {
                    continue;
                }
                foreach ($form['columns'] as $col) {
                    $ck = isset($col['key']) ? (string) $col['key'] : '';
                    if ($ck === '' || isset($cells[$ck])) {
                        continue;
                    }
                    $cname = isset($col['name']) ? (string) $col['name'] : '';
                    $matched = false;
                    foreach ($keywords as $kw) {
                        $pos = function_exists('mb_strpos') ? mb_strpos($cname, $kw, 0, 'UTF-8') : strpos($cname, $kw);
                        if ($pos !== false) {
                            $matched = true;
                            break;
                        }
                    }
                    if ($matched) {
                        $cells[$ck] = $fillValues[$fillKey];
                    }
                }
            }
        }
        if (count($cells) === 0) {
            return null;
        }
        $rowId = 'row-' . date('YmdHis') . '-' . substr(md5($requestId . '|' . microtime(true)), 0, 6);
        $newRow = array_merge(array('id' => $rowId), $cells);
        $form['rows'][] = $newRow;
        $form['updatedAt'] = date('Y-m-d H:i');
        $forms[$idx] = $form;
        $this->setSetting('data_forms', $forms);
        return array('formId' => $formId, 'rowId' => $rowId, 'row' => $newRow, 'requestId' => $requestId);
    }

    /* ==================== 抄送接收人：仅发表审批意见 / 标记已读 ==================== */

    public function addCcComment($id, $actor, $comment, $session = null)
    {
        return $this->saveCcReceiptAction($id, $actor, false, $comment, $session);
    }

    public function markCcRead($id, $actor, $comment = '', $session = null)
    {
        return $this->saveCcReceiptAction($id, $actor, true, $comment, $session);
    }

    private function saveCcReceiptAction($id, $actor, $markRead, $comment, $session = null)
    {
        $id = trim((string) $id);
        $actor = trim((string) $actor);
        if ($id === '') {
            throw new ApiError('缺少审批单编号');
        }
        if ($actor === '') {
            throw new ApiError('缺少抄送接收人');
        }
        $comment = trim((string) $comment);
        if (function_exists('mb_substr')) {
            $comment = mb_substr($comment, 0, 500, 'UTF-8');
        } else {
            $comment = substr($comment, 0, 500);
        }
        $pdo = $this->pdo;
        $stmt = $pdo->prepare('SELECT * FROM oa_requests WHERE id = ? LIMIT 1');
        $stmt->execute(array($id));
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiError('审批单不存在：' . $id, 404);
        }
        $ccStmt = $pdo->prepare('SELECT * FROM oa_cc_receipts WHERE request_id = ? AND recipient = ? LIMIT 1');
        $ccStmt->execute(array($id, $actor));
        $receipt = $ccStmt->fetch();
        if (!$receipt) {
            throw new ApiError('未找到该审批单的抄送记录', 404);
        }
        $now = date('Y-m-d H:i');
        $nowSec = date('Y-m-d H:i:s');
        $existingComment = isset($receipt['comment']) ? trim((string) $receipt['comment']) : '';
        $commentChanged = ($comment !== '' && $comment !== $existingComment);
        $logParts = array();
        if ($commentChanged) {
            $logParts[] = '发表抄送意见：' . $comment;
        }
        if ($markRead && empty($receipt['read_at'])) {
            $logParts[] = '已读抄送';
        }
        $formData = ams_jdecode($row['form_data_json'], array());
        if (!is_array($formData)) {
            $formData = array();
        }
        $runtime = isset($formData['_runtime']) && is_array($formData['_runtime']) ? $formData['_runtime'] : null;
        $runtimeChanged = false;
        if ($commentChanged && is_array($runtime) && isset($runtime['steps']) && is_array($runtime['steps'])) {
            $targetStepId = isset($receipt['step_id']) ? (string) $receipt['step_id'] : '';
            $targetIdx = -1;
            foreach ($runtime['steps'] as $si => $st) {
                if (!is_array($st) || !isset($st['type']) || $st['type'] !== 'cc') {
                    continue;
                }
                if ($targetStepId !== '' && isset($st['id']) && (string) $st['id'] === $targetStepId) {
                    $targetIdx = $si;
                    break;
                }
                if ($targetIdx < 0) {
                    $targetIdx = $si;
                }
            }
            if ($targetIdx >= 0) {
                if (!isset($runtime['steps'][$targetIdx]['opinions']) || !is_array($runtime['steps'][$targetIdx]['opinions'])) {
                    $runtime['steps'][$targetIdx]['opinions'] = array();
                }
                $runtime['steps'][$targetIdx]['opinions'][] = array(
                    'actor' => $actor, 'opinion' => $comment, 'time' => $now, 'result' => '抄送意见',
                );
                $formData['_runtime'] = $runtime;
                $runtimeChanged = true;
            }
        }
        $pdo->beginTransaction();
        try {
            if ($commentChanged) {
                $pdo->prepare('UPDATE oa_cc_receipts SET comment = ?, commented_at = ? WHERE request_id = ? AND recipient = ?')
                    ->execute(array($comment, $nowSec, $id, $actor));
            }
            if ($markRead) {
                $pdo->prepare('UPDATE oa_cc_receipts SET read_at = COALESCE(read_at, ?) WHERE request_id = ? AND recipient = ?')
                    ->execute(array($nowSec, $id, $actor));
            }
            if (count($logParts) > 0) {
                $logStmt = $pdo->prepare('INSERT INTO oa_request_logs (request_id, log_time, actor, action, sort_order) VALUES (?, ?, ?, ?, ?)');
                foreach ($logParts as $actionText) {
                    $logStmt->execute(array($id, $now, $actor, $actionText, $this->nextLogOrder($id)));
                }
            }
            if ($runtimeChanged) {
                $ctx = $this->contextFromRow($row, $formData);
                $oldTicket = ams_jdecode($row['ticket_json'], array());
                $attachments = (is_array($oldTicket) && isset($oldTicket['attachments']) && is_array($oldTicket['attachments'])) ? $oldTicket['attachments'] : array();
                $ticket = $this->buildTicketFromRuntime($runtime, $ctx, $ctx['submittedShort'] !== '' ? $ctx['submittedShort'] : $now, $attachments);
                $pdo->prepare('UPDATE oa_requests SET form_data_json = ?, ticket_json = ? WHERE id = ?')
                    ->execute(array(ams_jencode($formData), ams_jencode($ticket), $id));
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        $approval = null;
        foreach ($this->fetchRequests(true, $session) as $ap) {
            if ($ap['id'] === $id) {
                $approval = $ap;
                break;
            }
        }
        $ticket = null;
        foreach ($this->fetchRequests(false, $session) as $t) {
            if ($t['id'] === $id) {
                $ticket = $t;
                break;
            }
        }
        return array('approval' => $approval, 'ticket' => $ticket);
    }

    /** 员工撤销进行中的审批单：流程终止并置为已撤销，记录保留在审批历史与审批日志。 */
    public function cancelRequest($id, $session = null)
    {
        $id = trim((string) $id);
        if ($id === '') {
            throw new ApiError('缺少审批单编号');
        }
        $actor = (is_array($session) && isset($session['name'])) ? trim((string) $session['name']) : '';
        $uid = (is_array($session) && isset($session['uid'])) ? trim((string) $session['uid']) : '';
        if ($actor === '' && $uid === '') {
            throw new ApiError('未登录或会话已过期', 401);
        }
        $pdo = $this->pdo;
        $stmt = $pdo->prepare('SELECT * FROM oa_requests WHERE id = ? LIMIT 1');
        $stmt->execute(array($id));
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiError('审批单不存在：' . $id, 404);
        }
        $isOwn = ($actor !== '' && trim((string) $row['applicant_name']) === $actor)
            || ($uid !== '' && trim((string) $row['applicant_uid']) === $uid);
        if (!$isOwn) {
            throw new ApiError('只能撤销本人提交的审批单', 403);
        }
        if ($row['status'] !== 'pending') {
            throw new ApiError('仅进行中的审批单可以撤销');
        }
        $now = date('Y-m-d H:i');
        $short = date('m-d H:i');
        $formData = ams_jdecode($row['form_data_json'], array());
        if (!is_array($formData)) {
            $formData = array();
        }
        $runtime = isset($formData['_runtime']) && is_array($formData['_runtime']) ? $formData['_runtime'] : null;
        $oldTicket = ams_jdecode($row['ticket_json'], array());
        $attachments = (is_array($oldTicket) && isset($oldTicket['attachments']) && is_array($oldTicket['attachments'])) ? $oldTicket['attachments'] : array();
        if (is_array($runtime)) {
            $steps = isset($runtime['steps']) && is_array($runtime['steps']) ? $runtime['steps'] : array();
            foreach ($steps as $i => $s) {
                if (is_array($s) && isset($s['state']) && $s['state'] === 'current') {
                    $steps[$i]['state'] = 'cancelled';
                    $steps[$i]['time'] = $short;
                    $steps[$i]['cancelledBy'] = $actor;
                    break;
                }
            }
            $runtime['steps'] = $steps;
            $runtime['current'] = -1;
            $runtime['status'] = 'cancelled';
            $runtime['cancelledAt'] = $now;
            $runtime['cancelledBy'] = $actor;
            $formData['_runtime'] = $runtime;
            $ctx = $this->contextFromRow($row, $formData);
            $ticket = $this->buildTicketFromRuntime($runtime, $ctx, $ctx['submittedShort'] !== '' ? $ctx['submittedShort'] : $short, $attachments);
        } else {
            $ticket = is_array($oldTicket) ? $oldTicket : array();
            if (isset($ticket['steps']) && is_array($ticket['steps'])) {
                foreach ($ticket['steps'] as $i => $s) {
                    if (is_array($s) && isset($s['state']) && $s['state'] === 'current') {
                        $ticket['steps'][$i]['state'] = 'rejected';
                        $ticket['steps'][$i]['name'] = (isset($s['name']) ? (string) $s['name'] : '') . ' · 已撤销';
                        $ticket['steps'][$i]['time'] = $short;
                        break;
                    }
                }
            }
            $ticket['ticketStatus'] = 'ended';
            $ticket['pill'] = '已撤销';
            $ticket['pillClass'] = 'pill-dashed';
            $ticket['updatedText'] = '撤销于 ' . $short;
            $ticket['progress'] = array('plain' => '申请已撤销 · 流程已终止');
            $ticket['rejectReason'] = null;
            $ticket['attachments'] = $attachments;
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE oa_requests SET status = ?, result = ?, current_node = ?, form_data_json = ?, ticket_json = ? WHERE id = ?')
                ->execute(array('processed', '已撤销', '已撤销', ams_jencode($formData), ams_jencode($ticket), $id));
            $pdo->prepare('INSERT INTO oa_request_logs (request_id, log_time, actor, action, sort_order) VALUES (?, ?, ?, ?, ?)')
                ->execute(array($id, $now, $actor !== '' ? $actor : '申请人', '撤销申请（审批流程终止，记录保留）', $this->nextLogOrder($id)));
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        $approval = null;
        foreach ($this->fetchRequests(true, $session) as $ap) {
            if ($ap['id'] === $id) {
                $approval = $ap;
                break;
            }
        }
        $ticketOut = null;
        foreach ($this->fetchRequests(false, $session) as $t) {
            if ($t['id'] === $id) {
                $ticketOut = $t;
                break;
            }
        }
        return array('approval' => $approval, 'ticket' => $ticketOut);
    }

    /* ==================== 员工发起 OA 申请 ==================== */

    public function createRequest($input, $session = null)
    {
        if (!is_array($input)) {
            throw new ApiError('参数不合法');
        }
        $pdo = $this->pdo;
        $type = isset($input['type']) ? trim((string) $input['type']) : '资产借用';
        if ($type === '') {
            $type = '资产借用';
        }
        $templateName = isset($input['templateName']) && trim((string) $input['templateName']) !== '' ? trim((string) $input['templateName']) : $type;
        $subject = isset($input['subject']) ? trim((string) $input['subject']) : '';
        $assetCode = isset($input['asset']) ? trim((string) $input['asset']) : '';
        $date = isset($input['date']) ? trim((string) $input['date']) : '';
        $applicantName = isset($input['applicantName']) && trim((string) $input['applicantName']) !== '' ? trim((string) $input['applicantName']) : '周子健';
        $applicantUid = isset($input['applicantUid']) ? trim((string) $input['applicantUid']) : 'ou_7f3c2b9e8a41';
        $applicantDept = isset($input['applicantDept']) ? trim((string) $input['applicantDept']) : '研发中心';
        // 申请人身份以当前登录会话为准，不信任前端传入的申请人字段
        if (is_array($session) && !empty($session['name'])) {
            $applicantName = trim((string) $session['name']);
            if (!empty($session['uid'])) {
                $applicantUid = trim((string) $session['uid']);
            }
            if (!empty($session['dept'])) {
                $applicantDept = trim((string) $session['dept']);
            }
        }
        $attachments = isset($input['attachments']) && is_array($input['attachments']) ? $input['attachments'] : array();
        $now = date('Y-m-d H:i');
        $today = date('Ymd');

        // 关联模板（优先按模板 ID 精确匹配；其次按模板名称，未命中时按类型名匹配；优先已发布模板）
        $tplId = null;
        $tplRow = null;
        $requestedTplId = isset($input['templateId']) ? trim((string) $input['templateId']) : '';
        if ($requestedTplId !== '') {
            $byId = $pdo->prepare('SELECT id, name, status, fields_json, flow_json, initiators_json, data_form_id, data_form_fill_json FROM oa_templates WHERE id = ? LIMIT 1');
            $byId->execute(array($requestedTplId));
            $tpl = $byId->fetch();
            if ($tpl) {
                $tplId = $tpl['id'];
                $tplRow = $tpl;
                $templateName = (string) $tpl['name'];
            }
        }
        if ($tplRow === null) {
            $tplStmt = $pdo->prepare('SELECT id, name, status, fields_json, flow_json, initiators_json, data_form_id, data_form_fill_json FROM oa_templates WHERE name = ? ORDER BY (status = \'published\') DESC, sort_order ASC LIMIT 1');
            foreach (array_values(array_unique(array($templateName, $type, $type . '申请'))) as $candidate) {
                $tplStmt->execute(array($candidate));
                $tpl = $tplStmt->fetch();
                if ($tpl) {
                    $tplId = $tpl['id'];
                    $tplRow = $tpl;
                    break;
                }
            }
        }
        // 非管理员只能发起已发布模板
        if ($tplRow && !self::memberIsAdmin($session)) {
            if (isset($tplRow['status']) && $tplRow['status'] !== 'published') {
                throw new ApiError('该审批模板未发布，无法发起「' . $templateName . '」', 403);
            }
        }

        // 流程上下文：申请人部门/资产信息/表单字段，用于动态审批人与条件分支
        $members = $this->fetchMembers();
        // 模板可发起范围校验：配置了人员/部门/角色时，其他人不可见也不可发起
        if ($tplRow) {
            $tplInitiators = self::normalizeInitiators(ams_jdecode(isset($tplRow['initiators_json']) ? $tplRow['initiators_json'] : '', array()));
            if (count($tplInitiators) > 0) {
                $identity = array();
                if (is_array($session) && !empty($session['name'])) {
                    $identity = array(
                        'name' => (string) $session['name'],
                        'uid' => isset($session['uid']) ? (string) $session['uid'] : '',
                        'dept' => isset($session['dept']) ? (string) $session['dept'] : '',
                        'roles' => isset($session['roles']) && is_array($session['roles']) ? $session['roles'] : array(),
                    );
                } else {
                    foreach ($members as $m) {
                        if ((isset($m['name']) && $m['name'] === $applicantName) || ($applicantUid !== '' && isset($m['uid']) && $m['uid'] === $applicantUid)) {
                            $identity = array(
                                'name' => isset($m['name']) ? (string) $m['name'] : $applicantName,
                                'uid' => isset($m['uid']) ? (string) $m['uid'] : $applicantUid,
                                'dept' => isset($m['dept']) ? (string) $m['dept'] : $applicantDept,
                                'roles' => isset($m['roles']) && is_array($m['roles']) ? $m['roles'] : array(),
                            );
                            break;
                        }
                    }
                    if (count($identity) === 0) {
                        $identity = array('name' => $applicantName, 'uid' => $applicantUid, 'dept' => $applicantDept, 'roles' => array());
                    }
                }
                if (!self::templateVisibleTo(array('initiators' => $tplInitiators), $identity)) {
                    throw new ApiError('您不在该审批模板的可发起范围内，无法发起「' . $templateName . '」', 403);
                }
            }
        }
        $ctx = array(
            'type' => $type, 'subject' => $subject, 'asset' => $assetCode, 'date' => $date,
            'applicantName' => $applicantName, 'applicantDept' => $applicantDept, 'applicantUid' => $applicantUid,
            'applicantTitle' => '', 'assetCost' => '', 'assetType' => '', 'assetTeam' => '', 'assetStatus' => '',
            'fields' => array(), 'submittedAt' => $now, 'submittedShort' => date('m-d H:i'),
        );
        foreach ($members as $m) {
            if (isset($m['name']) && $m['name'] === $applicantName) {
                if (!empty($m['dept'])) {
                    $ctx['applicantDept'] = $m['dept'];
                }
                $ctx['applicantTitle'] = isset($m['title']) ? (string) $m['title'] : '';
                break;
            }
        }
        if ($assetCode !== '') {
            $as = $pdo->prepare('SELECT * FROM assets WHERE id = ? LIMIT 1');
            $as->execute(array($assetCode));
            $arow = $as->fetch();
            if ($arow) {
                $ctx['assetCost'] = $arow['cost'] === null ? '' : (string) $arow['cost'];
                $ctx['assetType'] = isset($arow['type']) ? (string) $arow['type'] : '';
                $ctx['assetTeam'] = isset($arow['team']) ? (string) $arow['team'] : '';
                $ctx['assetStatus'] = isset($arow['status']) ? (string) $arow['status'] : '';
            }
        }
        if (isset($input['fields']) && is_array($input['fields'])) {
            foreach ($input['fields'] as $fk => $fv) {
                $ctx['fields'][(string) $fk] = is_scalar($fv) ? (string) $fv : '';
            }
        }
        // 资产选择字段：解析多选资产编号 + 资产操作节点的状态选项（在表单设计「资产选择」字段中配置）
        // 条件表单只取内部子字段参与配置解析（未触发时员工端不提交对应字段值）
        $tplFields = $tplRow ? self::flattenFormFields(ams_jdecode($tplRow['fields_json'], array())) : array();
        $assetIds = array();
        $assetStatusOptions = array();
        if (is_array($tplFields)) {
            foreach ($tplFields as $tf) {
                if (!is_array($tf) || !isset($tf['type']) || $tf['type'] !== '资产选择') {
                    continue;
                }
                $fname = isset($tf['name']) ? (string) $tf['name'] : '';
                if ($fname !== '' && isset($ctx['fields'][$fname]) && trim((string) $ctx['fields'][$fname]) !== '') {
                    foreach (preg_split('/[,，、]/u', (string) $ctx['fields'][$fname]) as $aid) {
                        $aid = trim($aid);
                        if ($aid !== '' && !in_array($aid, $assetIds, true)) {
                            $assetIds[] = $aid;
                        }
                    }
                }
                if (count($assetStatusOptions) === 0 && isset($tf['statuses']) && is_array($tf['statuses'])) {
                    foreach ($tf['statuses'] as $st) {
                        $st = trim((string) $st);
                        if ($st !== '' && !in_array($st, $assetStatusOptions, true)) {
                            $assetStatusOptions[] = $st;
                        }
                    }
                }
            }
        }
        foreach (preg_split('/[,，、]/u', (string) $assetCode) as $aid) {
            $aid = trim($aid);
            if ($aid !== '' && !in_array($aid, $assetIds, true)) {
                $assetIds[] = $aid;
            }
        }
        $ctx['assetIds'] = $assetIds;
        $ctx['assetStatuses'] = $assetStatusOptions;
        // 数据表单元数据：审批最终通过后把字段配置映射的申请人数据写入模板指定的数据表单，并按开关自动填入申请人基础信息
        $dataFormMeta = null;
        $tplDataFormId = ($tplRow && isset($tplRow['data_form_id'])) ? trim((string) $tplRow['data_form_id']) : '';
        if ($tplDataFormId !== '') {
            $allDataForms = $this->fetchDataForms();
            $targetDataForm = null;
            foreach ($allDataForms as $df) {
                if (isset($df['id']) && $df['id'] === $tplDataFormId) {
                    $targetDataForm = $df;
                    break;
                }
            }
            if ($targetDataForm !== null) {
                $validDataCols = array();
                foreach ($targetDataForm['columns'] as $col) {
                    $validDataCols[] = $col['key'];
                }
                $dfMapping = array();
                if (is_array($tplFields)) {
                    foreach ($tplFields as $tf) {
                        if (!is_array($tf) || empty($tf['dataFormSync'])) {
                            continue;
                        }
                        $tfName = isset($tf['name']) ? trim((string) $tf['name']) : '';
                        if ($tfName === '') {
                            continue;
                        }
                        $cfCols = isset($tf['dataFormColumns']) && is_array($tf['dataFormColumns']) ? $tf['dataFormColumns'] : array();
                        $pickCols = array();
                        foreach ($cfCols as $ck) {
                            $ck = trim((string) $ck);
                            if ($ck !== '' && in_array($ck, $validDataCols, true) && !in_array($ck, $pickCols, true)) {
                                $pickCols[] = $ck;
                            }
                        }
                        if (count($pickCols) > 0) {
                            $dfMapping[$tfName] = $pickCols;
                        }
                    }
                }
                $tplDataFormFill = ($tplRow && isset($tplRow['data_form_fill_json']))
                    ? self::normalizeDataFormFill(ams_jdecode($tplRow['data_form_fill_json'], array()))
                    : array('name' => false, 'dept' => false, 'requestId' => false);
                $hasAutoFill = !empty($tplDataFormFill['name']) || !empty($tplDataFormFill['dept']) || !empty($tplDataFormFill['requestId']);
                // 资产操作节点：审批通过后把节点操作后的资产编号写入所选数据表单表头
                $assetOpSync = array();
                if ($tplRow && isset($tplRow['flow_json']) && $tplRow['flow_json'] !== '') {
                    $dfFlowGraph = self::normalizeFlowGraph(ams_jdecode($tplRow['flow_json'], array()));
                    if (isset($dfFlowGraph['nodes']) && is_array($dfFlowGraph['nodes'])) {
                        $assetOpSync = self::collectAssetOpDataFormSync($dfFlowGraph['nodes'], $validDataCols);
                    }
                }
                $hasAssetSync = count($assetOpSync) > 0;
                if (count($dfMapping) > 0 || $hasAutoFill || $hasAssetSync) {
                    $dataFormMeta = array('formId' => $tplDataFormId, 'mapping' => $dfMapping, 'autoFill' => $tplDataFormFill, 'assetOpSync' => $assetOpSync);
                }
            }
        }
        // 截止时间记录元数据：审批最终通过后按字段配置自动写入权限管理或资产借用
        $permissionMeta = null;
        $assetLoanMeta = null;
        if (is_array($tplFields)) {
            $deadlineFieldName = '';
            $permTypeFieldName = '';
            $deadlineStore = 'permission';
            foreach ($tplFields as $tf) {
                if (!is_array($tf)) {
                    continue;
                }
                $tfName = isset($tf['name']) ? trim((string) $tf['name']) : '';
                $tfType = isset($tf['type']) ? trim((string) $tf['type']) : '';
                if ($deadlineFieldName === '' && ($tfType === '截止时间' || $tfName === '截止时间')) {
                    $deadlineFieldName = $tfName;
                    $storeCfg = isset($tf['deadlineStore']) ? trim((string) $tf['deadlineStore']) : '';
                    $deadlineStore = in_array($storeCfg, array('assetBorrow', '资产借用', 'assetLoan'), true) ? 'assetBorrow' : 'permission';
                }
                if ($permTypeFieldName === '' && $tfName !== '' && strpos($tfName, '权限类型') !== false) {
                    $permTypeFieldName = $tfName;
                }
            }
            if ($deadlineFieldName !== '' && isset($ctx['fields'][$deadlineFieldName])) {
                $deadlineVal = self::normalizeDeadlineValue($ctx['fields'][$deadlineFieldName]);
                if ($deadlineVal !== '') {
                    if ($deadlineStore === 'assetBorrow') {
                        $loanAssetCode = '';
                        if (count($assetIds) > 0) {
                            $loanAssetCode = implode('、', $assetIds);
                        }
                        if ($loanAssetCode === '' && $assetCode !== '') {
                            $loanAssetCode = $assetCode;
                        }
                        if ($loanAssetCode === '') {
                            foreach ($ctx['fields'] as $fk => $fv) {
                                $fkStr = (string) $fk;
                                $fvStr = trim((string) $fv);
                                if ($fvStr !== '' && strpos($fkStr, '资产') !== false) {
                                    $loanAssetCode = $fvStr;
                                    break;
                                }
                            }
                        }
                        $assetLoanMeta = array('deadline' => $deadlineVal, 'assetCode' => $loanAssetCode);
                    } else {
                        $permTypeVal = '';
                        if ($permTypeFieldName !== '' && isset($ctx['fields'][$permTypeFieldName])) {
                            $permTypeVal = trim((string) $ctx['fields'][$permTypeFieldName]);
                        }
                        if ($permTypeVal === '') {
                            foreach ($tplFields as $tf) {
                                if (!is_array($tf)) {
                                    continue;
                                }
                                $tfName = isset($tf['name']) ? trim((string) $tf['name']) : '';
                                $tfType = isset($tf['type']) ? trim((string) $tf['type']) : '';
                                if ($tfName !== '' && strpos($tfName, '权限') !== false && in_array($tfType, array('单选', '多选', '单行文本', '多行文本'), true)
                                    && isset($ctx['fields'][$tfName]) && trim((string) $ctx['fields'][$tfName]) !== '') {
                                    $permTypeVal = trim((string) $ctx['fields'][$tfName]);
                                    break;
                                }
                            }
                        }
                        if ($permTypeVal === '') {
                            $permTypeVal = $type !== '' ? $type : $templateName;
                        }
                        $permissionMeta = array('permissionType' => $permTypeVal, 'deadline' => $deadlineVal);
                    }
                }
            }
        }
        if (count($assetIds) > 0) {
            $ctx['asset'] = $assetIds[0];
            $as = $pdo->prepare('SELECT * FROM assets WHERE id = ? LIMIT 1');
            $as->execute(array($assetIds[0]));
            $arow = $as->fetch();
            if ($arow) {
                $ctx['assetCost'] = $arow['cost'] === null ? '' : (string) $arow['cost'];
                $ctx['assetType'] = isset($arow['type']) ? (string) $arow['type'] : '';
                $ctx['assetTeam'] = isset($arow['team']) ? (string) $arow['team'] : '';
                $ctx['assetStatus'] = isset($arow['status']) ? (string) $arow['status'] : '';
            }
        }
        $runtime = null;
        if ($tplRow && isset($tplRow['flow_json']) && $tplRow['flow_json'] !== '') {
            $tplFlow = ams_jdecode($tplRow['flow_json'], array());
            if (is_array($tplFlow) && count($tplFlow) > 0) {
                $flowCfg = $this->fetchConfig();
                $flowCustomRoles = isset($flowCfg['customRoles']) && is_array($flowCfg['customRoles']) ? $flowCfg['customRoles'] : array();
                $runtime = $this->prepareFlowRuntime($tplFlow, $ctx, $members, $flowCustomRoles);
            }
        }

        // 抄送接收记录：按运行时展开出的抄送节点生成接收人（申请人/角色/部门/指定人）
        $ccReceiptNames = array();
        if (is_array($runtime) && isset($runtime['steps']) && is_array($runtime['steps'])) {
            foreach ($runtime['steps'] as $rtStep) {
                if (!is_array($rtStep) || !isset($rtStep['type']) || $rtStep['type'] !== 'cc') {
                    continue;
                }
                $stepRecipients = isset($rtStep['recipients']) && is_array($rtStep['recipients']) ? $rtStep['recipients'] : array();
                foreach ($stepRecipients as $ccName) {
                    $ccName = trim((string) $ccName);
                    if ($ccName !== '' && !isset($ccReceiptNames[$ccName])) {
                        $ccReceiptNames[$ccName] = isset($rtStep['id']) ? (string) $rtStep['id'] : '';
                    }
                }
            }
        }

        $pdo->beginTransaction();
        try {
            // 生成 OA 单号：OA-YYYYMMDD-XXXX
            $seqStmt = $pdo->prepare('SELECT id FROM oa_requests WHERE id LIKE ?');
            $seqStmt->execute(array('OA-' . $today . '-%'));
            $maxSeq = 0;
            foreach ($seqStmt->fetchAll(PDO::FETCH_COLUMN) as $existingId) {
                $parts = explode('-', $existingId);
                $tail = (int) end($parts);
                if ($tail > $maxSeq) {
                    $maxSeq = $tail;
                }
            }
            $requestId = 'OA-' . $today . '-' . str_pad((string) ($maxSeq + 1), 4, '0', STR_PAD_LEFT);

            $shortSubject = $subject !== '' ? preg_replace('/\s+/u', ' ', $subject) : '';
            if ($shortSubject !== '' && function_exists('mb_substr')) {
                $shortSubject = mb_substr($shortSubject, 0, 24, 'UTF-8');
            } elseif ($shortSubject !== '') {
                $shortSubject = substr($shortSubject, 0, 48);
            }
            $title = isset($input['title']) && trim((string) $input['title']) !== ''
                ? trim((string) $input['title'])
                : ($type . '申请' . ($shortSubject !== '' ? ' · ' . $shortSubject : ($assetCode !== '' ? ' · ' . $assetCode : '')));
            $summary = $subject !== '' ? $subject : ($type . '申请');

            $detail = array(
                array('申请类型', $type),
                array('关联资产', $assetCode !== '' ? $assetCode : '—'),
                array('期望日期', $date !== '' ? $date : '—'),
                array('申请说明', $subject !== '' ? $subject : '—'),
            );

            $shortTime = date('m-d H:i');
            $status = 'pending';
            $result = null;
            $formData = array(
                'subject' => $subject, 'asset' => $assetCode, 'date' => $date, 'type' => $type,
                'applicantDept' => $ctx['applicantDept'], 'applicantName' => $applicantName, 'submittedShort' => $shortTime,
                'fields' => $ctx['fields'],
            );
            if (is_array($permissionMeta)) {
                $formData['_permission'] = $permissionMeta;
            }
            if (is_array($assetLoanMeta)) {
                $formData['_asset_loan'] = $assetLoanMeta;
            }
            if (is_array($dataFormMeta)) {
                $formData['_data_form'] = $dataFormMeta;
            }
            if ($runtime !== null) {
                // 按模板节点图生成流程步骤、当前节点与票单展示
                $ticket = $this->buildTicketFromRuntime($runtime, $ctx, $shortTime, $attachments);
                $ticket['attachments'] = $attachments;
                $currentNode = '归档完成';
                if (isset($runtime['current']) && $runtime['current'] >= 0 && isset($runtime['steps'][$runtime['current']]['title'])) {
                    $currentNode = (string) $runtime['steps'][$runtime['current']]['title'];
                }
                if (isset($runtime['status']) && $runtime['status'] === 'done') {
                    $status = 'processed';
                    $result = '已同意';
                }
                $formData['_runtime'] = $runtime;
            } else {
                // 模板无流程配置时的兜底静态步骤
                $currentNode = '负责人审批';
                $ticket = array(
                    'updatedText' => '更新于 ' . $shortTime,
                    'ticketStatus' => 'active',
                    'pill' => '审批中',
                    'pillClass' => 'pill-accent',
                    'progress' => array('prefix' => '当前节点：', 'node' => '负责人审批', 'accent' => false, 'suffix' => ' · 进度 2 / 4'),
                    'steps' => array(
                        array('name' => '提交申请', 'state' => 'done', 'time' => $shortTime),
                        array('name' => '负责人审批', 'state' => 'current', 'time' => '待 李明 处理', 'stateTag' => '进行中'),
                        array('name' => '资产执行', 'state' => 'todo', 'time' => '待处理'),
                        array('name' => '归档完成', 'state' => 'todo', 'time' => '待处理'),
                    ),
                    'meta' => array_merge(
                        array(array('申请人', $applicantName), array('审批人', '李明 · 部门负责人'), array('提交时间', $now)),
                        $assetCode !== '' ? array(array('关联资产', $assetCode)) : array(),
                        $date !== '' ? array(array('期望日期', $date)) : array()
                    ),
                    'rejectReason' => null,
                    'attachments' => $attachments,
                );
            }

            $ins = $pdo->prepare('INSERT INTO oa_requests (id, template_id, template_name, type, title, applicant_name, applicant_uid, applicant_dept, summary, status, result, current_node, submitted_at, detail_json, form_data_json, ticket_json, visible_in_approvals, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0)');
            $ins->execute(array(
                $requestId,
                $tplId,
                $templateName,
                $type,
                $title,
                $applicantName,
                $applicantUid,
                $applicantDept,
                $summary,
                $status,
                $result,
                $currentNode,
                $now,
                ams_jencode($detail),
                ams_jencode($formData),
                ams_jencode($ticket),
            ));
            $log = $pdo->prepare('INSERT INTO oa_request_logs (request_id, log_time, actor, action, sort_order) VALUES (?, ?, ?, ?, 0)');
            $log->execute(array($requestId, $now, $applicantName, '提交申请'));
            if (count($attachments) > 0) {
                $bind = $pdo->prepare('UPDATE attachments SET request_id = ? WHERE id = ?');
                foreach ($attachments as $att) {
                    if (is_array($att) && isset($att['id'])) {
                        $bind->execute(array($requestId, (string) $att['id']));
                    }
                }
            }
            if (count($ccReceiptNames) > 0) {
                $ccNow = date('Y-m-d H:i:s');
                $ccExpire = date('Y-m-d H:i:s', strtotime($ccNow . ' +1 day'));
                $insCc = $pdo->prepare('INSERT INTO oa_cc_receipts (request_id, recipient, step_id, created_at, expire_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE step_id = VALUES(step_id)');
                foreach ($ccReceiptNames as $ccName => $ccStepId) {
                    $insCc->execute(array($requestId, $ccName, $ccStepId, $ccNow, $ccExpire));
                }
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }

        foreach ($this->fetchRequests(false, $session) as $row) {
            if ($row['id'] === $requestId) {
                return $row;
            }
        }
        return array('id' => $requestId);
    }

    /* ==================== 员工个人 OA 单（种子/同步用） ==================== */

    public function saveTickets($tickets)
    {
        if (!is_array($tickets)) {
            throw new ApiError('tickets 必须是数组');
        }
        $pdo = $this->pdo;
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM oa_request_logs WHERE request_id IN (SELECT id FROM oa_requests WHERE visible_in_approvals = 0)');
            try {
                $pdo->exec('DELETE FROM oa_cc_receipts WHERE request_id IN (SELECT id FROM oa_requests WHERE visible_in_approvals = 0)');
            } catch (Exception $e) {
                // 忽略
            }
            $pdo->exec('DELETE FROM oa_requests WHERE visible_in_approvals = 0');
            $ins = $pdo->prepare('INSERT INTO oa_requests (id, template_name, type, title, applicant_name, applicant_uid, applicant_dept, summary, status, result, current_node, submitted_at, detail_json, form_data_json, ticket_json, visible_in_approvals, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)');
            $log = $pdo->prepare('INSERT INTO oa_request_logs (request_id, log_time, actor, action, sort_order) VALUES (?, ?, ?, ?, ?)');
            foreach ($tickets as $i => $t) {
                if (!is_array($t)) {
                    continue;
                }
                $id = isset($t['id']) ? trim((string) $t['id']) : '';
                if ($id === '') {
                    continue;
                }
                $type = isset($t['type']) ? (string) $t['type'] : '';
                $ticket = isset($t['ticket']) && is_array($t['ticket']) ? $t['ticket'] : array();
                $status = isset($t['status']) ? (string) $t['status'] : 'pending';
                $result = isset($t['result']) ? $t['result'] : null;
                $ins->execute(array(
                    $id,
                    isset($t['templateName']) ? (string) $t['templateName'] : $type,
                    $type,
                    isset($t['title']) ? (string) $t['title'] : '',
                    isset($t['applicant']) ? (string) $t['applicant'] : '',
                    isset($t['applicantUid']) ? (string) $t['applicantUid'] : '',
                    isset($t['dept']) ? (string) $t['dept'] : '',
                    isset($t['summary']) ? (string) $t['summary'] : '',
                    $status,
                    $result,
                    isset($t['currentNode']) ? (string) $t['currentNode'] : '',
                    isset($t['submitted']) ? (string) $t['submitted'] : '',
                    ams_jencode(isset($t['detail']) && is_array($t['detail']) ? $t['detail'] : array()),
                    ams_jencode(isset($t['formData']) && is_array($t['formData']) ? $t['formData'] : array()),
                    ams_jencode($ticket),
                    (int) $i,
                ));
                $history = isset($t['history']) && is_array($t['history']) ? $t['history'] : array();
                foreach ($history as $hi => $h) {
                    if (!is_array($h)) {
                        continue;
                    }
                    $log->execute(array(
                        $id,
                        isset($h[0]) ? (string) $h[0] : '',
                        isset($h[1]) ? (string) $h[1] : '',
                        isset($h[2]) ? (string) $h[2] : '',
                        (int) $hi,
                    ));
                }
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return array('saved' => count($tickets));
    }

    /* ==================== 附件 ==================== */

    public function saveAttachment($file)
    {
        if (!is_array($file) || !isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
            throw new ApiError('未收到上传文件或上传失败');
        }
        $cfg = ams_config();
        $size = isset($file['size']) ? (int) $file['size'] : 0;
        if ($size <= 0 || $size > $cfg['max_upload_bytes']) {
            throw new ApiError('文件大小超出限制（单个文件不超过 20MB）');
        }
        $original = isset($file['name']) ? (string) $file['name'] : 'file';
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, self::ALLOWED_UPLOAD_EXT, true)) {
            throw new ApiError('不支持的文件类型：' . $ext);
        }
        $dir = $cfg['upload_dir'];
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new ApiError('无法创建上传目录，请检查服务器写权限', 500);
        }
        $id = 'att_' . bin2hex(random_bytes(8));
        $stored = $id . '.' . $ext;
        $dest = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $stored;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            throw new ApiError('文件保存失败，请检查服务器写权限', 500);
        }
        $mime = isset($file['type']) ? (string) $file['type'] : '';
        $pdo = $this->pdo;
        $ins = $pdo->prepare('INSERT INTO attachments (id, request_id, original_name, stored_name, mime_type, size_bytes) VALUES (?, NULL, ?, ?, ?, ?)');
        $ins->execute(array($id, $original, $stored, $mime, $size));
        return array(
            'id' => $id,
            'name' => $original,
            'size' => $size,
            'mime' => $mime,
            'url' => 'backend/index.php?action=uploads.get&id=' . $id,
        );
    }

    public function getAttachment($id)
    {
        $stmt = $this->pdo->prepare('SELECT * FROM attachments WHERE id = ?');
        $stmt->execute(array((string) $id));
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiError('附件不存在', 404);
        }
        $cfg = ams_config();
        $path = rtrim($cfg['upload_dir'], '/\\') . DIRECTORY_SEPARATOR . $row['stored_name'];
        if (!is_file($path)) {
            throw new ApiError('附件文件已丢失', 404);
        }
        if (!headers_sent()) {
            header('Content-Type: ' . ($row['mime_type'] !== '' ? $row['mime_type'] : 'application/octet-stream'));
            header('Content-Length: ' . filesize($path));
            header('Content-Disposition: attachment; filename="' . rawurlencode($row['original_name']) . '"');
            header('Cache-Control: private, max-age=3600');
        }
        readfile($path);
        exit;
    }

    /* ==================== Portal 认证 → AMS 登录 ==================== */

    public function findMemberByUid($uid)
    {
        $uid = trim((string) $uid);
        if ($uid === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM members WHERE uid = ? LIMIT 1');
        $stmt->execute(array($uid));
        $r = $stmt->fetch();
        return $r ? $this->memberRowToArray($r) : null;
    }

    public function findMemberByPortalAccount($account)
    {
        $account = trim((string) $account);
        if ($account === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM members WHERE LOWER(portal_account) = LOWER(?) ORDER BY id ASC LIMIT 1');
        $stmt->execute(array($account));
        $r = $stmt->fetch();
        return $r ? $this->memberRowToArray($r) : null;
    }

    private function memberRowToArray($r)
    {
        $roles = array();
        $rs = $this->pdo->prepare('SELECT role FROM member_roles WHERE member_id = ? ORDER BY sort_order ASC');
        $rs->execute(array($r['id']));
        foreach ($rs->fetchAll(PDO::FETCH_COLUMN) as $role) {
            $roles[] = $role;
        }
        if (!count($roles)) {
            $roles = array('员工');
        }
        return array(
            'name' => $r['name'],
            'uid' => $r['uid'],
            'dept' => $r['dept'],
            'title' => $r['title'],
            'roles' => self::normalizeRoles($roles),
            'status' => $r['status'],
            'portalAccount' => (string) $r['portal_account'],
            'password' => (string) $r['phone'],
            'phone' => (string) $r['phone'],
        );
    }

    /** 去掉成员敏感字段（Portal 密码/手机号），用于会话用户等无需下发密码的场景。 */
    public static function stripMemberSecret($member)
    {
        if (is_array($member)) {
            unset($member['password'], $member['phone']);
        }
        return $member;
    }

    /** 查找绑定同一 Portal 账号的全部成员（允许同名/同网络账号多成员）。 */
    public function findMembersByPortalAccount($account)
    {
        $account = trim((string) $account);
        if ($account === '') {
            return array();
        }
        $stmt = $this->pdo->prepare('SELECT * FROM members WHERE LOWER(portal_account) = LOWER(?) ORDER BY id ASC');
        $stmt->execute(array($account));
        $out = array();
        foreach ($stmt->fetchAll() as $r) {
            $out[] = $this->memberRowToArray($r);
        }
        return $out;
    }

    /** Portal 密码归一化：仅去首尾空白，保留原大小写与字符（复用 members.phone 列存储）。 */
    public static function normPassword($raw)
    {
        return trim((string) $raw);
    }

    /** 更新成员保存的 Portal 密码（每次登录成功后调用）。 */
    public function saveMemberPassword($uid, $password)
    {
        $uid = trim((string) $uid);
        $password = self::normPassword($password);
        if ($uid === '' || $password === '') {
            return $uid !== '' ? $this->findMemberByUid($uid) : null;
        }
        $upd = $this->pdo->prepare('UPDATE members SET phone = ? WHERE uid = ?');
        $upd->execute(array($password, $uid));
        $member = $this->findMemberByUid($uid);
        if ($member) {
            $member['password'] = $password;
            $member['phone'] = $password;
        }
        return $member;
    }

    /** 手机号归一化：去除非数字，去掉 +86/86 前缀，保留 11 位大陆手机号；其它长度原样返回。 */
    public static function normPhone($raw)
    {
        $s = preg_replace('/\D+/', '', (string) $raw);
        if (strlen($s) === 13 && strpos($s, '86') === 0) {
            $s = substr($s, 2);
        }
        return $s;
    }

    /** 按入职手机号查找成员（手机号已归一化为 11 位数字）。 */
    public function findMembersByPhone($phone)
    {
        $phone = self::normPhone($phone);
        if ($phone === '') {
            return array();
        }
        $stmt = $this->pdo->prepare('SELECT * FROM members WHERE phone = ? ORDER BY id ASC');
        $stmt->execute(array($phone));
        $out = array();
        foreach ($stmt->fetchAll() as $r) {
            $out[] = $this->memberRowToArray($r);
        }
        return $out;
    }

    /** 判断成员是否与 Portal 用户名一致（用于手机号定位到成员后的二次校验）。 */
    private function memberMatchesUsername($member, $raw)
    {
        $acct = isset($member['portalAccount']) ? trim((string) $member['portalAccount']) : '';
        if ($acct !== '') {
            return strcasecmp($acct, $raw) === 0;
        }
        $name = isset($member['name']) ? trim((string) $member['name']) : '';
        if ($name !== '' && strcasecmp($name, $raw) === 0) {
            return true;
        }
        list($loose, $looseNoDigits) = ams_account_keys($raw);
        if ($loose === '') {
            return false;
        }
        $keys = ams_pinyin_keys_for_name($name);
        foreach (array('full', 'initials') as $pass) {
            $list = isset($keys[$pass]) ? $keys[$pass] : array();
            if (in_array($loose, $list, true) || ($looseNoDigits !== '' && in_array($looseNoDigits, $list, true))) {
                return true;
            }
        }
        return false;
    }

    /** 绑定/更新成员 Portal 密码：每次登录都用本次登录密码覆盖已保存密码。 */
    private function bindMemberPassword($member, $password)
    {
        $password = self::normPassword($password);
        if ($password === '') {
            return $member;
        }
        $current = isset($member['password']) ? (string) $member['password'] : (isset($member['phone']) ? (string) $member['phone'] : '');
        if ($current !== $password) {
            $upd = $this->pdo->prepare('UPDATE members SET phone = ? WHERE uid = ?');
            $upd->execute(array($password, $member['uid']));
        }
        $member['password'] = $password;
        $member['phone'] = $password;
        return $member;
    }

    /**
     * Portal 登录（网络账号 + 密码凭证）→ 成员匹配（兼容旧票据流程）。
     * 同网络账号/同名多成员时按后端保存的 Portal 密码区分；登录成功后回写本次密码。
     * 返回 array('member'=>..., 'matchedBy'=>'password|portal_account|name|pinyin|pinyin_provision')
     */
    public function resolvePortalMember($username, $password = '')
    {
        $raw = trim((string) $username);
        if ($raw === '') {
            throw new ApiError('缺少 Portal 认证账号');
        }
        $passwordNorm = self::normPassword($password);
        $lookup = $this->findExistingMemberByPortalUsername($raw, $passwordNorm !== '' ? $passwordNorm : null);
        if ($lookup['member']) {
            $member = $lookup['member'];
            $acctMatchedBy = isset($lookup['accountMatchedBy']) ? (string) $lookup['accountMatchedBy'] : '';
            if ($acctMatchedBy === 'name' || $acctMatchedBy === 'pinyin') {
                $member = $this->bindPortalAccount($member, $raw);
            }
            $member = $this->bindMemberPassword($member, $passwordNorm);
            $matchedBy = $lookup['matchedBy'] === 'password' ? 'password' : $acctMatchedBy;
            return array('member' => $member, 'matchedBy' => $matchedBy !== '' ? $matchedBy : 'portal_account');
        }
        if ($lookup['matchedBy'] === 'ambiguous') {
            $names = isset($lookup['candidates']) && is_array($lookup['candidates']) ? implode('、', array_slice($lookup['candidates'], 0, 6)) : '';
            throw new ApiError('网络账号「' . $raw . '」对应多个成员' . ($names !== '' ? '（' . $names . '）' : '') . '，请使用网络账号和密码登录以区分；如仍无法登录请联系管理员在「组织管理」中配置密码', 409);
        }
        if ($lookup['matchedBy'] === 'password_mismatch') {
            throw new ApiError('网络账号「' . $raw . '」对应多个成员，当前密码未匹配到任何已登记密码，请联系管理员在「组织管理」中配置密码', 401);
        }

        /* 未匹配到成员：按姓名拼音尝试从资产使用人自动补建成员（员工角色，部门取该使用人资产最多的归属团队） */
        list($loose, $looseNoDigits) = ams_account_keys($raw);
        if ($loose === '') {
            throw new ApiError('网络账号「' . $raw . '」未匹配到组织成员，请联系管理员在「组织管理」中添加成员或配置网络账号', 404);
        }
        $members = $this->fetchMembers();
        $memberNames = array();
        foreach ($members as $row) {
            $memberNames[trim((string) $row['name'])] = true;
        }
        $assetUsers = $this->pdo->query("SELECT user_name, COUNT(*) AS c FROM assets WHERE user_name IS NOT NULL AND user_name <> '' AND user_name <> '—' GROUP BY user_name ORDER BY c DESC")->fetchAll();
        $assetNames = array();
        foreach ($assetUsers as $au) {
            $n = trim((string) $au['user_name']);
            if ($n === '' || isset($memberNames[$n]) || isset($assetNames[$n])) {
                continue;
            }
            $assetNames[$n] = true;
        }
        $hits = array();
        foreach (array('full', 'initials') as $pass) {
            foreach (array_keys($assetNames) as $name) {
                if (in_array($name, $hits, true)) {
                    continue;
                }
                $keys = ams_pinyin_keys_for_name($name);
                $list = isset($keys[$pass]) ? $keys[$pass] : array();
                if (!count($list)) {
                    continue;
                }
                if (in_array($loose, $list, true) || ($looseNoDigits !== '' && in_array($looseNoDigits, $list, true))) {
                    $hits[] = $name;
                }
            }
            if (count($hits) > 0) {
                break;
            }
        }
        if (count($hits) > 1) {
            throw new ApiError('网络账号「' . $raw . '」可匹配多个成员：' . implode('、', array_slice($hits, 0, 6)) . '，请联系管理员在「组织管理」中配置网络账号和密码以区分', 409);
        }
        if (count($hits) === 0) {
            throw new ApiError('网络账号「' . $raw . '」未匹配到组织成员，请联系管理员在「组织管理」中添加成员或配置网络账号', 404);
        }
        $name = $hits[0];
        $teamStmt = $this->pdo->prepare("SELECT team, COUNT(*) AS c FROM assets WHERE user_name = ? AND team IS NOT NULL AND team <> '' AND team <> '—' GROUP BY team ORDER BY c DESC LIMIT 1");
        $teamStmt->execute(array($name));
        $dept = (string) $teamStmt->fetchColumn();
        $uid = 'portal:' . ($loose !== '' ? $loose : substr(md5($raw), 0, 10));
        $check = $this->pdo->prepare('SELECT id FROM members WHERE uid = ?');
        $check->execute(array($uid));
        if ($check->fetchColumn()) {
            $uid = $uid . '_' . substr(md5($raw . microtime(true)), 0, 4);
        }
        $ins = $this->pdo->prepare('INSERT INTO members (uid, name, dept, title, status, portal_account, phone, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $maxOrder = (int) $this->pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM members')->fetchColumn();
        $ins->execute(array($uid, $name, $dept, '', '在职', $raw, $passwordNorm !== '' ? $passwordNorm : null, $maxOrder + 1));
        $newId = (int) $this->pdo->lastInsertId();
        $roleIns = $this->pdo->prepare('INSERT INTO member_roles (member_id, role, sort_order) VALUES (?, ?, 0)');
        $roleIns->execute(array($newId, '员工'));
        $member = $this->findMemberByUid($uid);
        if (!$member) {
            throw new ApiError('自动创建成员失败，请联系管理员', 500);
        }
        return array('member' => $member, 'matchedBy' => 'pinyin_provision');
    }

    /**
     * 按网络账号匹配已存在成员（允许同名/同网络账号多成员）：
     *   1) portal_account 精确匹配（忽略大小写，收集全部同账号成员）
     *   2) 姓名完全相同（收集全部同名成员）
     *   3) 姓名拼音（仅未绑定网络账号的成员，完整拼音优先、其次首字母）
     * 候选唯一时直接返回对应成员；候选多个时用 $password 与后端保存的密码精确比对区分：
     *   唯一匹配 → matchedBy=password；全部不匹配 → matchedBy=password_mismatch；未提供密码或命中多个 → ambiguous。
     * 返回 array('member'=>array|null, 'matchedBy'=>..., 'accountMatchedBy'=>..., 'candidates'=>[姓名...], 'duplicate'=>bool)
     */
    public function findExistingMemberByPortalUsername($username, $password = null)
    {
        $raw = trim((string) $username);
        $empty = array('member' => null, 'matchedBy' => '', 'accountMatchedBy' => '', 'candidates' => array(), 'duplicate' => false);
        if ($raw === '') {
            return $empty;
        }
        $passwordNorm = $password === null ? null : self::normPassword($password);
        $members = $this->fetchMembers();
        $candidates = array();
        $matchedBy = '';
        $rawLower = strtolower($raw);
        foreach ($members as $row) {
            $acct = trim((string) $row['portalAccount']);
            if ($acct !== '' && strtolower($acct) === $rawLower) {
                $candidates[] = $row;
            }
        }
        if (count($candidates) > 0) {
            $matchedBy = 'portal_account';
        } else {
            $nameRaw = preg_replace('/@.*$/', '', $rawLower);
            foreach ($members as $row) {
                $n = trim((string) $row['name']);
                if (strcasecmp($n, $raw) === 0 || strcasecmp($n, $nameRaw) === 0) {
                    $candidates[] = $row;
                }
            }
            if (count($candidates) > 0) {
                $matchedBy = 'name';
            }
        }
        if (count($candidates) === 0) {
            list($loose, $looseNoDigits) = ams_account_keys($raw);
            if ($loose !== '') {
                foreach (array('full', 'initials') as $pass) {
                    foreach ($members as $row) {
                        if (trim((string) $row['portalAccount']) !== '') {
                            continue; // 已绑定其他网络账号的成员不参与拼音猜测，避免抢绑
                        }
                        $keys = ams_pinyin_keys_for_name(trim((string) $row['name']));
                        $list = isset($keys[$pass]) ? $keys[$pass] : array();
                        if (!count($list)) {
                            continue;
                        }
                        if (in_array($loose, $list, true) || ($looseNoDigits !== '' && in_array($looseNoDigits, $list, true))) {
                            $candidates[] = $row;
                        }
                    }
                    if (count($candidates) > 0) {
                        break;
                    }
                }
            }
            if (count($candidates) > 0) {
                $matchedBy = 'pinyin';
            }
        }
        if (count($candidates) === 0) {
            return $empty;
        }
        if (count($candidates) === 1) {
            return array('member' => $candidates[0], 'matchedBy' => $matchedBy, 'accountMatchedBy' => $matchedBy, 'candidates' => array(), 'duplicate' => false);
        }
        $names = array();
        foreach ($candidates as $row) {
            $names[] = (string) $row['name'];
        }
        if ($passwordNorm === null || $passwordNorm === '') {
            return array('member' => null, 'matchedBy' => 'ambiguous', 'accountMatchedBy' => $matchedBy, 'candidates' => $names, 'duplicate' => true);
        }
        $byPassword = array();
        foreach ($candidates as $row) {
            $stored = isset($row['password']) ? (string) $row['password'] : '';
            if ($stored !== '' && $stored === $passwordNorm) {
                $byPassword[] = $row;
            }
        }
        if (count($byPassword) === 1) {
            return array('member' => $byPassword[0], 'matchedBy' => 'password', 'accountMatchedBy' => $matchedBy, 'candidates' => array(), 'duplicate' => true);
        }
        if (count($byPassword) > 1) {
            return array('member' => null, 'matchedBy' => 'ambiguous', 'accountMatchedBy' => $matchedBy, 'candidates' => $names, 'duplicate' => true);
        }
        return array('member' => null, 'matchedBy' => 'password_mismatch', 'accountMatchedBy' => $matchedBy, 'candidates' => $names, 'duplicate' => true);
    }

    /** 成员尚未绑定 Portal 账号时写入绑定（不覆盖已有绑定），返回最新成员数据。 */
    private function bindPortalAccount($member, $username)
    {
        $member = is_array($member) ? $member : $this->findMemberByUid((string) $member);
        if (!$member) {
            throw new ApiError('成员不存在', 404);
        }
        $current = isset($member['portalAccount']) ? (string) $member['portalAccount'] : '';
        if ($current === '') {
            $upd = $this->pdo->prepare('UPDATE members SET portal_account = ? WHERE uid = ? AND (portal_account IS NULL OR portal_account = \'\')');
            $upd->execute(array(trim((string) $username), $member['uid']));
            $member['portalAccount'] = trim((string) $username);
        }
        return $member;
    }

    /** 签发一次性票据：绑定 Portal 账号、本次登录密码与来源 IP，60 秒有效。 */
    public function createPortalTicket($username, $clientIp, $phone = '')
    {
        $username = trim((string) $username);
        if ($username === '') {
            throw new ApiError('缺少 Portal 认证账号');
        }
        $phoneNorm = self::normPassword($phone);
        $pdo = $this->pdo;
        $ticket = bin2hex(random_bytes(16));
        $now = time();
        $ttl = (int) ams_config()['portal_ticket_ttl'];
        $ins = $pdo->prepare('INSERT INTO portal_tickets (ticket, username, phone, client_ip, created_at, expires_at, used) VALUES (?, ?, ?, ?, ?, ?, 0)');
        $ins->execute(array(
            $ticket,
            $username,
            $phoneNorm,
            (string) $clientIp,
            date('Y-m-d H:i:s', $now),
            date('Y-m-d H:i:s', $now + $ttl),
        ));
        try {
            $pdo->prepare('DELETE FROM portal_tickets WHERE expires_at < ?')->execute(array(date('Y-m-d H:i:s', $now - 3600)));
        } catch (Exception $e) {
            // 清理失败不影响主流程
        }
        return array('ticket' => $ticket, 'username' => $username, 'phone' => $phoneNorm, 'expiresIn' => $ttl);
    }

    /** 消费一次性票据：校验存在、未使用、未过期、来源 IP 一致，返回 array('username'=>..., 'phone'=>...)。 */
    public function consumePortalTicket($ticket, $clientIp)
    {
        $ticket = trim((string) $ticket);
        if ($ticket === '') {
            throw new ApiError('缺少 ticket', 401);
        }
        $pdo = $this->pdo;
        $stmt = $pdo->prepare('SELECT * FROM portal_tickets WHERE ticket = ?');
        $stmt->execute(array($ticket));
        $t = $stmt->fetch();
        if (!$t) {
            throw new ApiError('ticket 无效', 401);
        }
        if ((int) $t['used'] === 1) {
            throw new ApiError('ticket 已使用', 401);
        }
        if (strtotime($t['expires_at']) < time()) {
            throw new ApiError('ticket 已过期', 401);
        }
        if ((string) $t['client_ip'] !== (string) $clientIp) {
            throw new ApiError('ticket 来源 IP 不匹配', 401);
        }
        $upd = $pdo->prepare('UPDATE portal_tickets SET used = 1 WHERE ticket = ? AND used = 0');
        $upd->execute(array($t['ticket']));
        if ($upd->rowCount() !== 1) {
            throw new ApiError('ticket 已使用', 401);
        }
        return array(
            'username' => $t['username'],
            'phone' => isset($t['phone']) ? (string) $t['phone'] : '',
        );
    }

    /** 核验 Portal 设备在线表：该来源 IP 当前在线账号（及手机号，若设备记录提供）必须与声明一致。 */
    public function verifyPortalOnline($clientIp, $username, $phone = null)
    {
        $cfg = ams_config();
        $file = $cfg['portal_online_file'];
        if (!$file || !is_file($file)) {
            // 未配置在线表（例如本地无设备模拟）时，仅在显式开启跳过核验的情况下放行
            return !empty($cfg['portal_skip_online_check']);
        }
        $table = $this->loadPortalOnlineTable();
        $ip = self::normalizeClientIp($clientIp);
        if (!isset($table['users'][$ip])) {
            return false;
        }
        $record = $table['users'][$ip];
        $onlineUser = isset($record['user']) ? (string) $record['user'] : '';
        $onlinePhone = isset($record['phone']) ? self::normPhone($record['phone']) : '';
        if ($onlineUser === '' || strcasecmp($onlineUser, (string) $username) !== 0) {
            return false;
        }
        if ($onlinePhone !== '' && $phone !== null) {
            $pwdPhone = self::normPhone($phone);
            // 仅当登录凭证为 11 位手机号格式（旧手机号识别模式）时才与设备上报手机号比对；普通密码不参与该比对
            if (preg_match('/^1\d{10}$/', $pwdPhone) && $pwdPhone !== $onlinePhone) {
                return false;
            }
        }
        return true;
    }

    /* ==================== H3C Portal 在线表：SSH 采集与解析 ==================== */

    public function portalOnlineFile()
    {
        $cfg = ams_config();
        return isset($cfg['portal_online_file']) ? (string) $cfg['portal_online_file'] : '';
    }

    /** 读取在线表文件（兼容新格式 {_meta,users} 与旧格式 {IP: 账号}）。 */
    public function loadPortalOnlineTable()
    {
        $result = array('users' => array(), 'updated_at' => '', 'updated_ts' => 0, 'total' => null, 'file_exists' => false, 'source' => '', 'targets' => array());
        $file = $this->portalOnlineFile();
        if ($file === '' || !is_file($file)) {
            return $result;
        }
        $result['file_exists'] = true;
        $raw = @file_get_contents($file);
        $data = $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return $result;
        }
        $src = $data;
        if (isset($data['_meta']) && is_array($data['_meta'])) {
            $meta = $data['_meta'];
            $updatedAt = isset($meta['updated_at']) ? trim((string) $meta['updated_at']) : '';
            $updatedTs = isset($meta['updated_ts']) ? (int) $meta['updated_ts'] : ($updatedAt !== '' ? (int) strtotime($updatedAt) : 0);
            if ($updatedTs <= 0) {
                $updatedTs = (int) @filemtime($file);
            }
            $result['updated_at'] = $updatedAt !== '' ? $updatedAt : ($updatedTs > 0 ? date('Y-m-d H:i:s', $updatedTs) : '');
            $result['updated_ts'] = $updatedTs;
            $result['total'] = isset($meta['total']) ? (int) $meta['total'] : null;
            $result['source'] = isset($meta['source']) ? (string) $meta['source'] : '';
            $result['targets'] = isset($meta['targets']) && is_array($meta['targets']) ? $meta['targets'] : array();
            $src = (isset($data['users']) && is_array($data['users'])) ? $data['users'] : array();
        } else {
            $ts = (int) @filemtime($file);
            $result['updated_ts'] = $ts;
            $result['updated_at'] = $ts > 0 ? date('Y-m-d H:i:s', $ts) : '';
            $result['source'] = 'file';
        }
        foreach ($src as $ip => $rec) {
            $ip = self::normalizeClientIp($ip);
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                continue;
            }
            if (is_string($rec)) {
                $u = trim($rec);
                if ($u === '') {
                    continue;
                }
                $result['users'][$ip] = array('user' => $u, 'phone' => '', 'state' => 'Online', 'mac' => '', 'interface' => '');
            } elseif (is_array($rec) && isset($rec['user'])) {
                $u = trim((string) $rec['user']);
                if ($u === '') {
                    continue;
                }
                $result['users'][$ip] = array(
                    'user' => $u,
                    'phone' => isset($rec['phone']) ? self::normPhone($rec['phone']) : '',
                    'state' => isset($rec['state']) ? (string) $rec['state'] : 'Online',
                    'mac' => isset($rec['mac']) ? (string) $rec['mac'] : '',
                    'interface' => isset($rec['interface']) ? (string) $rec['interface'] : '',
                );
            }
        }
        return $result;
    }

    /** 按客户端 IP 查当前在线 Portal 用户；$requireFresh=true 时超过 TTL 的表视为无效。 */
    public function portalOnlineUserByIp($ip, $requireFresh = true)
    {
        $ip = self::normalizeClientIp($ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        $table = $this->loadPortalOnlineTable();
        if ($requireFresh) {
            $ts = (int) $table['updated_ts'];
            if ($ts <= 0 || (time() - $ts) > $this->portalOnlineTtlSeconds()) {
                return null;
            }
        }
        if (!isset($table['users'][$ip])) {
            return null;
        }
        $rec = $table['users'][$ip];
        if (isset($rec['state']) && $rec['state'] !== '' && strcasecmp($rec['state'], 'Online') !== 0) {
            return null;
        }
        return $rec;
    }

    /** 在线表有效期（秒）：随刷新间隔变化，默认 60 分钟 + 2 分钟宽限（至少 120 秒）。 */
    public function portalOnlineTtlSeconds($refreshInterval = null)
    {
        if ($refreshInterval === null) {
            $ssh = $this->portalSshSettings();
            $refreshInterval = $ssh['refreshInterval'];
        }
        $minutes = max(1, (int) $refreshInterval);
        return max(self::PORTAL_ONLINE_TTL, $minutes * 60 + 120);
    }

    /** 实际可用的采集目标：本地测试 mock 优先，否则取已启用且填了地址与用户的防火墙。 */
    public function portalActiveSshTargets($settings = null)
    {
        if ($settings === null) {
            $settings = $this->portalSshSettings();
        }
        $out = array();
        foreach ($settings['targets'] as $t) {
            if (empty($t['enabled'])) {
                continue;
            }
            if ($t['host'] === '' || $t['user'] === '') {
                continue;
            }
            $out[] = $t;
        }
        return $out;
    }

    public function portalOnlineStatus()
    {
        $t = $this->loadPortalOnlineTable();
        $ssh = $this->portalSshSettings();
        $ttl = $this->portalOnlineTtlSeconds($ssh['refreshInterval']);
        $fresh = $t['updated_ts'] > 0 && (time() - (int) $t['updated_ts']) <= $ttl;
        $mocks = $this->portalSshMockTargets();
        $targets = count($mocks) > 0 ? $mocks : $this->portalActiveSshTargets($ssh);
        $age = $t['updated_ts'] > 0 ? max(0, time() - (int) $t['updated_ts']) : null;
        $nextIn = ($t['updated_ts'] > 0) ? max(0, (int) $ssh['refreshInterval'] * 60 - $age) : 0;
        return array(
            'updatedAt' => $t['updated_at'],
            'updatedTs' => (int) $t['updated_ts'],
            'count' => count($t['users']),
            'totalReported' => $t['total'],
            'stale' => !$fresh,
            'ttl' => $ttl,
            'refreshInterval' => $ssh['refreshInterval'],
            'nextRefreshIn' => $nextIn,
            'fileExists' => $t['file_exists'],
            'source' => $t['source'],
            'sshConfigured' => (count($targets) > 0),
            'mock' => (count($mocks) > 0),
            'targetCount' => count($targets),
            'targets' => $t['targets'],
            'refreshMinInterval' => $ssh['minInterval'],
        );
    }

    /** 解析 H3C `display portal user all` 输出：Username / State / MAC IP VLAN Interface 分块。 */
    public static function parsePortalUserOutput($text)
    {
        $raw = (string) $text;
        $raw = preg_replace('/\x1B\[[0-9;?]*[A-Za-z]/', '', $raw);
        $raw = preg_replace('/\x1B\][^\x07]*(\x07|\x1B\\\\)/', '', $raw);
        $raw = preg_replace('/\x1B[()][0-9A-Za-z]/', '', $raw);
        $raw = str_replace(array("\r", "\x08"), '', $raw);
        $lines = preg_split('/\n/', $raw);
        $users = array();
        $total = null;
        $curUser = '';
        $curState = '';
        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^Total\s+portal\s+users:\s*(\d+)/i', $line, $m)) {
                $total = (int) $m[1];
                continue;
            }
            if (preg_match('/^Username:\s*(\S+)/i', $line, $m)) {
                $curUser = $m[1];
                $curState = '';
                continue;
            }
            if ($curUser !== '' && preg_match('/^State:\s*(\S+)/i', $line, $m)) {
                $curState = $m[1];
                continue;
            }
            if ($curUser !== '' && preg_match('/^([0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4})\s+(\d{1,3}(?:\.\d{1,3}){3})\s+(\S+)\s+(\S+)/', $line, $m)) {
                $ip = $m[2];
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $online = ($curState === '' || strcasecmp($curState, 'Online') === 0);
                    if ($online) {
                        $users[$ip] = array(
                            'user' => $curUser,
                            'state' => $curState !== '' ? $curState : 'Online',
                            'mac' => $m[1],
                            'vlan' => $m[3],
                            'interface' => $m[4],
                        );
                    }
                }
            }
        }
        return array('users' => $users, 'total' => $total);
    }

    /** 本地开发/测试用：config.php 配置 portal_ssh_mock_targets（多台）或 portal_ssh_mock_file（单台）模拟 H3C SSH 采集输出。 */
    private function portalSshMockTargets()
    {
        $cfg = ams_config();
        $list = array();
        if (isset($cfg['portal_ssh_mock_targets']) && is_array($cfg['portal_ssh_mock_targets'])) {
            foreach ($cfg['portal_ssh_mock_targets'] as $i => $mt) {
                if (is_array($mt)) {
                    $file = isset($mt['file']) ? (string) $mt['file'] : '';
                    $name = (isset($mt['name']) && trim((string) $mt['name']) !== '') ? trim((string) $mt['name']) : ('模拟防火墙 ' . ($i + 1));
                } else {
                    $file = (string) $mt;
                    $name = '模拟防火墙 ' . ($i + 1);
                }
                if ($file !== '' && is_file($file) && is_readable($file)) {
                    $list[] = array('name' => $name, 'file' => $file, 'host' => 'mock');
                }
            }
        }
        if (count($list) === 0) {
            $file = isset($cfg['portal_ssh_mock_file']) ? (string) $cfg['portal_ssh_mock_file'] : '';
            if ($file !== '' && is_file($file) && is_readable($file)) {
                $list[] = array('name' => '本地模拟', 'file' => $file, 'host' => 'mock');
            }
        }
        return $list;
    }

    /** 通过 SSH 登录单台 H3C 防火墙执行 `display portal user all`（带超时与 pty 输入）。 */
    private function runPortalSshFetch($settings)
    {
        $start = microtime(true);
        if (!function_exists('proc_open')) {
            return array('ok' => false, 'error' => 'PHP 未启用 proc_open，无法执行 SSH 采集');
        }
        $host = preg_replace('/[^A-Za-z0-9.\-_:\[\]]/', '', (string) $settings['host']);
        $user = preg_replace('/[^A-Za-z0-9._\-@]/', '', (string) $settings['user']);
        if ($host === '' || $user === '') {
            return array('ok' => false, 'error' => '未配置 H3C 防火墙 SSH 地址或用户名');
        }
        $useKey = ($settings['keyPath'] !== '' && is_file($settings['keyPath']));
        $pass = (string) $settings['password'];
        $isWin = (stripos(PHP_OS, 'WIN') === 0);
        $cfg = ams_config();
        $findExe = function ($list) {
            foreach ($list as $p) {
                $p = trim((string) $p);
                if ($p !== '' && is_file($p)) {
                    return $p;
                }
            }
            return '';
        };
        if ($isWin) {
            $sshBin = $findExe(array(
                isset($cfg['portal_ssh_bin']) ? $cfg['portal_ssh_bin'] : '',
                getenv('WINDIR') . '\\System32\\OpenSSH\\ssh.exe',
                'C:\\Windows\\System32\\OpenSSH\\ssh.exe',
            ));
            if ($sshBin === '') {
                $whereSsh = trim((string) @shell_exec('where ssh 2>NUL'));
                $sshBin = $findExe(preg_split('/\r?\n/', $whereSsh));
            }
            if ($sshBin === '') {
                $sshBin = 'ssh';
            }
        } else {
            $sshBin = trim((string) @shell_exec('command -v ssh 2>/dev/null'));
            if ($sshBin === '') {
                $sshBin = 'ssh';
            }
        }
        $parts = array();
        if (!$useKey) {
            if ($pass === '') {
                return array('ok' => false, 'error' => '未配置 H3C SSH 密码或私钥路径');
            }
            if ($isWin) {
                $sshpass = $findExe(array(
                    isset($cfg['portal_ssh_sshpass']) ? $cfg['portal_ssh_sshpass'] : '',
                    'C:\\Users\\Public\\ams-bin\\sshpass.exe',
                    dirname(__DIR__, 2) . '\\.devtools\\bin\\sshpass.exe',
                ));
                if ($sshpass === '') {
                    $whereSp = trim((string) @shell_exec('where sshpass 2>NUL'));
                    $sshpass = $findExe(preg_split('/\r?\n/', $whereSp));
                }
                if ($sshpass === '') {
                    return array('ok' => false, 'error' => '本机未安装 sshpass（请将 sshpass.exe 放到 C:\\Users\\Public\\ams-bin 或加入 PATH）');
                }
            } else {
                $sshpass = trim((string) @shell_exec('command -v sshpass 2>/dev/null'));
                if ($sshpass === '') {
                    return array('ok' => false, 'error' => '服务器未安装 sshpass，请执行 apt-get install -y sshpass');
                }
            }
            $parts[] = escapeshellarg($sshpass) . ' -p ' . escapeshellarg($pass);
        }
        $parts[] = escapeshellarg($sshBin);
        $parts[] = '-tt';
        $parts[] = '-p ' . (int) $settings['port'];
        $parts[] = '-o ' . escapeshellarg('StrictHostKeyChecking=no');
        $parts[] = '-o ' . escapeshellarg('UserKnownHostsFile=' . ($isWin ? 'NUL' : '/dev/null'));
        $parts[] = '-o ' . escapeshellarg('LogLevel=ERROR');
        $parts[] = '-o ' . escapeshellarg('ConnectTimeout=' . min(5, (int) $settings['timeout']));
        if ($useKey) {
            $parts[] = '-i ' . escapeshellarg($settings['keyPath']);
        }
        $extra = trim((string) $settings['sshOptions']);
        if ($extra !== '') {
            $parts[] = $extra;
        }
        $parts[] = escapeshellarg($user . '@' . $host);
        $cmd = implode(' ', $parts);
        $descriptors = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
        $pipes = array();
        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return array('ok' => false, 'error' => '无法启动 SSH 进程');
        }
        $input = "screen-length disable\n" . $settings['command'] . "\nquit\n";
        @fwrite($pipes[0], $input);
        @fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $timedOut = false;
        while (true) {
            $read = array($pipes[1], $pipes[2]);
            $write = null;
            $except = null;
            $n = @stream_select($read, $write, $except, 0, 200000);
            if ($n > 0) {
                foreach ($read as $stream) {
                    $chunk = @fread($stream, 8192);
                    if ($chunk !== false && $chunk !== '') {
                        if ($stream === $pipes[1]) {
                            $stdout .= $chunk;
                        } else {
                            $stderr .= $chunk;
                        }
                    }
                }
            }
            $status = proc_get_status($proc);
            if (!$status || empty($status['running'])) {
                $stdout .= (string) @stream_get_contents($pipes[1]);
                $stderr .= (string) @stream_get_contents($pipes[2]);
                break;
            }
            if ((microtime(true) - $start) > (int) $settings['timeout']) {
                $timedOut = true;
                @proc_terminate($proc);
                break;
            }
        }
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $exit = @proc_close($proc);
        $ms = (int) round((microtime(true) - $start) * 1000);
        if ($timedOut) {
            return array('ok' => false, 'error' => 'SSH 采集超时（' . (int) $settings['timeout'] . ' 秒）', 'stdout' => $stdout, 'stderr' => $stderr, 'exit' => $exit, 'ms' => $ms);
        }
        if (trim($stdout) === '' && $exit !== 0) {
            $err = trim($stderr);
            return array('ok' => false, 'error' => 'SSH 采集失败' . ($err !== '' ? '：' . $err : '（退出码 ' . $exit . '）'), 'stdout' => $stdout, 'stderr' => $stderr, 'exit' => $exit, 'ms' => $ms);
        }
        return array('ok' => true, 'output' => $stdout, 'stderr' => $stderr, 'exit' => $exit, 'ms' => $ms);
    }

    /**
     * 刷新 Portal 在线表（同时采集所有已启用的 H3C 防火墙并合并在线用户）。
     * $force=true 忽略节流立即采集；$reason='portal' 表示 Portal 认证成功回跳触发（按最小间隔节流）；
     * 其它情况（auto/entry）仅在在线表超过 refreshInterval 分钟（默认 60）未更新时采集。
     */
    public function refreshPortalOnlineTable($force = false, $reason = 'auto')
    {
        $settings = $this->portalSshSettings();
        $file = $this->portalOnlineFile();
        $minInterval = max(0, (int) $settings['minInterval']);
        $intervalSec = max(1, (int) $settings['refreshInterval']) * 60;
        $before = $this->portalOnlineStatus();
        $isDue = function ($updatedTs) use ($force, $reason, $minInterval, $intervalSec) {
            if ($force) {
                return true;
            }
            $age = ($updatedTs > 0) ? (time() - (int) $updatedTs) : null;
            if ($reason === 'portal') {
                return $age === null || $age >= $minInterval;
            }
            return $age === null || $age >= $intervalSec;
        };
        if (!$isDue($before['updatedTs'])) {
            return array('ok' => true, 'cached' => true, 'count' => $before['count'], 'updatedAt' => $before['updatedAt'], 'status' => $before);
        }
        $mocks = $this->portalSshMockTargets();
        $targets = count($mocks) > 0 ? $mocks : $this->portalActiveSshTargets($settings);
        if (count($targets) === 0) {
            return array('ok' => false, 'error' => '未配置 H3C 防火墙 SSH 连接信息（请在管理员「07 系统配置」中添加防火墙）', 'status' => $before);
        }
        $mockMode = count($mocks) > 0;
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $lockFile = $dir . '/portal_online.lock';
        $lock = @fopen($lockFile, 'c');
        $locked = false;
        if ($lock) {
            for ($i = 0; $i < 30; $i++) {
                if (flock($lock, LOCK_EX | LOCK_NB)) {
                    $locked = true;
                    break;
                }
                usleep(100000);
            }
        }
        if (!$locked) {
            if ($lock) {
                fclose($lock);
            }
            return array('ok' => true, 'cached' => true, 'busy' => true, 'count' => $before['count'], 'updatedAt' => $before['updatedAt'], 'status' => $this->portalOnlineStatus());
        }
        try {
            if (!$force) {
                $st = $this->portalOnlineStatus();
                if (!$isDue($st['updatedTs'])) {
                    return array('ok' => true, 'cached' => true, 'count' => $st['count'], 'updatedAt' => $st['updatedAt'], 'status' => $st);
                }
            }
            $merged = array();
            $results = array();
            $errors = array();
            $totalSum = 0;
            $totalKnown = false;
            $anyOk = false;
            $msTotal = 0;
            foreach ($targets as $t) {
                $label = (isset($t['name']) && $t['name'] !== '') ? $t['name'] : (isset($t['host']) && $t['host'] !== '' ? $t['host'] : '防火墙');
                if ($mockMode) {
                    $t0 = microtime(true);
                    $content = @file_get_contents($t['file']);
                    if ($content === false) {
                        $res = array('ok' => false, 'error' => '读取模拟在线表文件失败：' . $t['file']);
                    } else {
                        $res = array('ok' => true, 'output' => $content, 'stderr' => '', 'ms' => (int) round((microtime(true) - $t0) * 1000));
                    }
                } else {
                    $res = $this->runPortalSshFetch($t);
                }
                $entry = array(
                    'name' => $label,
                    'host' => isset($t['host']) ? (string) $t['host'] : '',
                    'ok' => false,
                    'error' => '',
                    'count' => 0,
                    'total' => null,
                    'ms' => isset($res['ms']) ? (int) $res['ms'] : 0,
                );
                $msTotal += $entry['ms'];
                if (empty($res['ok'])) {
                    $entry['error'] = isset($res['error']) ? (string) $res['error'] : 'SSH 采集失败';
                    $errors[] = $label . '：' . $entry['error'];
                    $results[] = $entry;
                    continue;
                }
                $parsed = self::parsePortalUserOutput(isset($res['output']) ? $res['output'] : '');
                $users = $parsed['users'];
                $total = $parsed['total'];
                if (count($users) === 0 && ($total === null || $total > 0)) {
                    $hint = trim(isset($res['stderr']) ? (string) $res['stderr'] : '');
                    $entry['error'] = '未解析到 Portal 在线用户' . ($hint !== '' ? '：' . $hint : '（请检查采集命令或返回内容）');
                    $errors[] = $label . '：' . $entry['error'];
                    $results[] = $entry;
                    continue;
                }
                foreach ($users as $ip => $rec) {
                    $rec['target'] = $label;
                    $merged[$ip] = $rec;
                }
                $entry['ok'] = true;
                $entry['count'] = count($users);
                $entry['total'] = $total;
                if ($total !== null) {
                    $totalSum += (int) $total;
                    $totalKnown = true;
                }
                $anyOk = true;
                $results[] = $entry;
            }
            if (!$anyOk) {
                return array('ok' => false, 'error' => 'SSH 采集失败：' . implode('；', $errors), 'targets' => $results, 'status' => $this->portalOnlineStatus());
            }
            $now = time();
            $updatedAt = date('Y-m-d H:i:s', $now);
            $totalOut = $totalKnown ? $totalSum : count($merged);
            $payload = array(
                '_meta' => array(
                    'updated_at' => $updatedAt,
                    'updated_ts' => $now,
                    'total' => $totalOut,
                    'parsed' => count($merged),
                    'source' => $mockMode ? 'mock' : 'ssh',
                    'targets' => $results,
                ),
                'users' => $merged,
            );
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $tmp = $file . '.tmp.' . getmypid();
            if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
                return array('ok' => false, 'error' => '在线表写入失败（请检查 storage 目录写权限）', 'status' => $this->portalOnlineStatus());
            }
            @chmod($tmp, 0664);
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
                return array('ok' => false, 'error' => '在线表替换失败', 'status' => $this->portalOnlineStatus());
            }
            return array('ok' => true, 'cached' => false, 'count' => count($merged), 'totalReported' => $totalOut, 'updatedAt' => $updatedAt, 'ms' => $msTotal, 'targets' => $results, 'failed' => count($errors), 'errors' => $errors, 'status' => $this->portalOnlineStatus());
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** 定时刷新入口：在线表超过 refreshInterval（默认 60 分钟）未更新时才触发采集。 */
    public function portalAutoRefreshIfDue()
    {
        $t = $this->loadPortalOnlineTable();
        $settings = $this->portalSshSettings();
        $intervalSec = max(1, (int) $settings['refreshInterval']) * 60;
        $ts = (int) $t['updated_ts'];
        if ($ts > 0 && (time() - $ts) < $intervalSec) {
            return array('ok' => true, 'cached' => true, 'count' => count($t['users']), 'updatedAt' => $t['updated_at']);
        }
        return $this->refreshPortalOnlineTable(false, 'auto');
    }

    /* ==================== 内网 IP 免登确认令牌 ==================== */

    public function createIpLoginToken($portalUser, $memberUid, $clientIp, $next, $ttl = null)
    {
        $pdo = $this->pdo;
        $token = bin2hex(random_bytes(24));
        $now = time();
        if ($ttl === null) {
            $ttl = self::IP_LOGIN_TOKEN_TTL;
        }
        $ins = $pdo->prepare('INSERT INTO ip_login_tokens (token, portal_user, member_uid, client_ip, next_url, created_at, expires_at, used) VALUES (?, ?, ?, ?, ?, ?, ?, 0)');
        $ins->execute(array(
            $token,
            (string) $portalUser,
            (string) $memberUid,
            (string) self::normalizeClientIp($clientIp),
            (string) $next,
            date('Y-m-d H:i:s', $now),
            date('Y-m-d H:i:s', $now + (int) $ttl),
        ));
        try {
            $pdo->prepare('DELETE FROM ip_login_tokens WHERE expires_at < ?')->execute(array(date('Y-m-d H:i:s', $now - 3600)));
        } catch (Exception $e) {
            // 忽略清理失败
        }
        return $token;
    }

    public function getIpLoginToken($token, $clientIp)
    {
        $token = trim((string) $token);
        if ($token === '') {
            throw new ApiError('缺少确认令牌', 400);
        }
        $stmt = $this->pdo->prepare('SELECT * FROM ip_login_tokens WHERE token = ? LIMIT 1');
        $stmt->execute(array($token));
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiError('确认信息不存在，请重新进入', 401);
        }
        if ((int) $row['used'] === 1) {
            throw new ApiError('确认信息已使用，请重新进入', 401);
        }
        if (strtotime($row['expires_at']) < time()) {
            throw new ApiError('确认已过期，请重新进入', 401);
        }
        if ((string) $row['client_ip'] !== (string) self::normalizeClientIp($clientIp)) {
            throw new ApiError('网络环境已变化，请重新进入', 401);
        }
        return $row;
    }

    public function consumeIpLoginToken($token, $clientIp)
    {
        $row = $this->getIpLoginToken($token, $clientIp);
        $upd = $this->pdo->prepare('UPDATE ip_login_tokens SET used = 1 WHERE token = ? AND used = 0');
        $upd->execute(array($row['token']));
        if ($upd->rowCount() !== 1) {
            throw new ApiError('确认信息已使用，请重新进入', 401);
        }
        return $row;
    }

    public function createSession($member, $portalAccount, $clientIp)
    {
        $cfg = ams_config();
        $sid = bin2hex(random_bytes(24));
        $now = time();
        $ttl = (int) $cfg['session_ttl'];
        $clientIp = trim((string) $clientIp);
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            // 单设备单账号（按客户端 IP）：同一 IP 再次登录其他账号时，旧账号会话立即失效
            if ($clientIp !== '') {
                $del = $this->pdo->prepare('DELETE FROM sessions WHERE client_ip = ? AND member_uid <> ?');
                $del->execute(array($clientIp, (string) $member['uid']));
            }
            $ins = $this->pdo->prepare('INSERT INTO sessions (session_id, member_uid, portal_account, client_ip, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)');
            $ins->execute(array(
                $sid,
                $member['uid'],
                (string) $portalAccount,
                $clientIp,
                date('Y-m-d H:i:s', $now),
                date('Y-m-d H:i:s', $now + $ttl),
            ));
            try {
                $this->pdo->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute(array(date('Y-m-d H:i:s', $now)));
            } catch (Exception $e) {
                // 忽略过期会话清理失败
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $sid;
    }

    public function getSessionMember($sessionId)
    {
        $sessionId = trim((string) $sessionId);
        if ($sessionId === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM sessions WHERE session_id = ?');
        $stmt->execute(array($sessionId));
        $s = $stmt->fetch();
        if (!$s || strtotime($s['expires_at']) < time()) {
            return null;
        }
        if ($s['member_uid'] === 'admin' && $s['portal_account'] === 'admin') {
            $admin = $this->superAdminProfile();
            if ($admin) {
                $admin['sessionStart'] = $s['created_at'];
                return $admin;
            }
            return null;
        }
        $member = $this->findMemberByUid($s['member_uid']);
        if (!$member && $s['portal_account'] !== '') {
            $member = $this->findMemberByPortalAccount($s['portal_account']);
        }
        if (!$member || $member['status'] === '离职') {
            return null;
        }
        $member['sessionStart'] = $s['created_at'];
        return $member;
    }

    /* ==================== 超级管理员（admin，跳过 Portal 认证） ==================== */

    /** 首次请求时确保超级管理员配置存在（admin / admin123，密码以 bcrypt 存储；已存在则不覆盖）。 */
    private function ensureSuperAdmin()
    {
        try {
            $stmt = $this->pdo->prepare('SELECT value_json FROM app_settings WHERE setting_key = ?');
            $stmt->execute(array('super_admin'));
            if ($stmt->fetchColumn() !== false) {
                return;
            }
            $cfg = ams_config();
            $record = array(
                'username' => (string) $cfg['super_admin_username'],
                'password_hash' => password_hash((string) $cfg['super_admin_password'], PASSWORD_DEFAULT),
            );
            $ins = $this->pdo->prepare('INSERT INTO app_settings (setting_key, value_json) VALUES (?, ?) ON DUPLICATE KEY UPDATE value_json = VALUES(value_json)');
            $ins->execute(array('super_admin', ams_jencode($record)));
        } catch (Exception $e) {
            // 无权限或表未就绪：忽略
        }
    }

    /** 校验超级管理员账号密码；成功返回成员档案，失败返回 null。 */
    public function verifySuperAdmin($username, $password)
    {
        $username = trim((string) $username);
        $password = (string) $password;
        if ($username === '' || $password === '') {
            return null;
        }
        $rec = $this->getSetting('super_admin');
        if (!is_array($rec) || !isset($rec['username'], $rec['password_hash'])) {
            return null;
        }
        if (strcasecmp((string) $rec['username'], $username) !== 0) {
            return null;
        }
        if (!password_verify($password, (string) $rec['password_hash'])) {
            return null;
        }
        return $this->superAdminProfile();
    }

    /** 超级管理员档案（不在 members 表中，因此组织管理不可见；拥有全部角色权限）。 */
    public function superAdminProfile()
    {
        $rec = $this->getSetting('super_admin');
        if (!is_array($rec) || !isset($rec['username'])) {
            return null;
        }
        return array(
            'name' => '超级管理员',
            'uid' => 'admin',
            'dept' => '系统',
            'title' => '超级管理员',
            'roles' => array('超级管理员', '员工', '审批人', '资产管理员', '审计员', '系统管理员'),
            'status' => '在职',
            'portalAccount' => (string) $rec['username'],
            'password' => '',
            'phone' => '',
            'superAdmin' => true,
        );
    }

    public function deleteSession($sessionId)
    {
        $del = $this->pdo->prepare('DELETE FROM sessions WHERE session_id = ?');
        $del->execute(array((string) $sessionId));
    }

    /* ==================== 工具函数 ==================== */

    public static function costParse($value)
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);
        if ($s === '' || $s === '—') {
            return null;
        }
        $num = preg_replace('/[^0-9.\-]/', '', $s);
        if ($num === '' || $num === '-' || $num === '.' || !is_numeric($num)) {
            return null;
        }
        return round((float) $num, 2);
    }

    public static function costFormat($value)
    {
        if ($value === null || $value === '') {
            return '';
        }
        $n = (float) $value;
        $decimals = abs($n - round($n)) < 0.005 ? 0 : 2;
        return '¥' . number_format($n, $decimals, '.', ',');
    }
}
