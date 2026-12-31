<?php
/**
 * Portal 登录账号 ↔ 组织成员姓名 匹配工具。
 *
 * 匹配顺序（Store::resolvePortalMember）：
 *   1. members.portal_account 精确匹配（管理员显式绑定，最可靠）
 *   2. 成员姓名与 Portal 账号完全相同（Portal 直接用中文名/姓名作为账号）
 *   3. 姓名拼音匹配：把成员姓名转成无声调拼音（含多音字候选、姓名首字母缩写、ü→v/u），
 *      与 Portal 账号去掉域名/分隔符/结尾数字后的形式比较（李明 → liming / li.ming / lm）
 *   4. 多成员命中（同名/同网络账号，如 张伟/张薇 → zhangwei）时由后端保存的 Portal 密码区分，
 *      无法匹配则提示联系管理员在「组织管理」中配置密码；每次登录会更新该成员保存的密码
 *
 * 拼音字典 backend/data/pinyin.json 由 pinyin-pro（含姓氏读音模式）离线生成：
 *   {"chars":{"乐":"le|yue|yao|lao",...},"surnames":{"曾":"zeng",...}}
 * 字典文件缺失或字符不在字典中时退回其它匹配方式，不影响精确匹配。
 */

function ams_pinyin_data()
{
    if (!defined('AMS_BACKEND_DIR')) {
        define('AMS_BACKEND_DIR', dirname(__DIR__));
    }
    static $data = null;
    if ($data !== null) {
        return $data;
    }
    $file = AMS_BACKEND_DIR . '/data/pinyin.json';
    $raw = is_file($file) ? @file_get_contents($file) : false;
    $decoded = $raw !== false ? json_decode($raw, true) : null;
    if (!is_array($decoded) || !isset($decoded['chars']) || !is_array($decoded['chars'])) {
        $decoded = array('chars' => array(), 'surnames' => array());
    }
    $data = $decoded;
    return $data;
}

/** 单个汉字的拼音读音列表；首字且为姓氏时把姓氏读音排在最前。 */
function ams_pinyin_char_readings($char, $isSurname)
{
    $dict = ams_pinyin_data();
    $readings = array();
    if ($isSurname && isset($dict['surnames'][$char])) {
        $readings[] = $dict['surnames'][$char];
    }
    if (isset($dict['chars'][$char])) {
        foreach (explode('|', $dict['chars'][$char]) as $p) {
            if ($p !== '' && !in_array($p, $readings, true)) {
                $readings[] = $p;
            }
        }
    }
    if (!count($readings)) {
        return array();
    }
    $out = array();
    foreach ($readings as $p) {
        $p = strtolower($p);
        // ü 的常见键盘/系统写法：吕 → lv / lu（不保留裸 ü，避免归一化时丢失韵母）
        if (strpos($p, 'ü') !== false) {
            $variants = array(str_replace('ü', 'v', $p), str_replace('ü', 'u', $p));
        } else {
            $variants = array($p);
        }
        foreach ($variants as $v) {
            if (!in_array($v, $out, true)) {
                $out[] = $v;
            }
        }
    }
    return $out;
}

/**
 * 姓名 → 可能的拼音账号 key：array('full'=>[liming,...], 'initials'=>[lm,...])，均为小写字母数字形式。
 * 多音字会展开组合（full 上限 64，initials 上限 32）。
 */
function ams_pinyin_keys_for_name($name)
{
    $name = trim((string) $name);
    $out = array('full' => array(), 'initials' => array());
    if ($name === '') {
        return $out;
    }
    if (preg_match('/^[A-Za-z0-9\s._\-]+$/', $name)) {
        $loose = ams_loose_account($name);
        if ($loose !== '') {
            $out['full'][] = $loose;
        }
        return $out;
    }
    $chars = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY);
    if (!$chars) {
        return $out;
    }
    $options = array();
    foreach ($chars as $i => $c) {
        $readings = ams_pinyin_char_readings($c, $i === 0);
        if (!count($readings)) {
            // 含非汉字（如英文名、间隔号）：跳过整名拼音匹配，仅保留原样比较
            $loose = ams_loose_account($name);
            if ($loose !== '') {
                $out['full'][] = $loose;
            }
            return $out;
        }
        $options[] = $readings;
    }
    $combos = array('');
    foreach ($options as $readings) {
        $next = array();
        foreach ($combos as $prefix) {
            foreach ($readings as $r) {
                $next[] = $prefix . $r;
                if (count($next) >= 64) {
                    break 2;
                }
            }
        }
        $combos = $next;
    }
    foreach ($combos as $full) {
        $k = ams_loose_account($full);
        if ($k !== '' && !in_array($k, $out['full'], true)) {
            $out['full'][] = $k;
        }
    }
    // 姓名首字母缩写（如 李明 → lm），作为第二优先级
    $initials = array('');
    foreach ($options as $readings) {
        $letters = array();
        foreach ($readings as $r) {
            $ch = substr($r, 0, 1);
            if ($ch !== '' && !in_array($ch, $letters, true)) {
                $letters[] = $ch;
            }
        }
        $next = array();
        foreach ($initials as $prefix) {
            foreach ($letters as $l) {
                $next[] = $prefix . $l;
                if (count($next) >= 32) {
                    break 2;
                }
            }
        }
        $initials = $next;
    }
    foreach ($initials as $ini) {
        if ($ini !== '' && !in_array($ini, $out['initials'], true)) {
            $out['initials'][] = $ini;
        }
    }
    return $out;
}

/** Portal 账号归一化：小写、去掉 @ 域名部分、只保留字母数字。 */
function ams_loose_account($raw)
{
    $s = strtolower(trim((string) $raw));
    if ($s === '') {
        return '';
    }
    if (strpos($s, '@') !== false) {
        $s = substr($s, 0, strpos($s, '@'));
    }
    return preg_replace('/[^a-z0-9]/', '', $s);
}

/** 返回 [loose, looseNoDigits]：后者去掉结尾数字（如 zhanglei01 → zhanglei）。 */
function ams_account_keys($raw)
{
    $loose = ams_loose_account($raw);
    $noDigits = preg_replace('/[0-9]+$/', '', $loose);
    return array($loose, $noDigits);
}
