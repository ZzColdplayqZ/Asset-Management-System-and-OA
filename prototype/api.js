/*
 * AMS·OA 前端 API 适配层（无依赖，需在页面主脚本之前加载）。
 * - 加载时同步读取后端整域状态到 window.__AMS_STATE__；后端不可用时为 null，页面回退到内置演示数据（离线原型模式）。
 * - AMS.startAutoSync(collectors)：监听页面数据变化，自动把发生变化的域保存到 MySQL 后端。
 * - AMS.createRequest / AMS.uploadFile / AMS.post：员工端发起 OA 申请、上传附件。
 */
(function () {
  'use strict';

  var API_BASE = window.AMS_API_BASE || '../backend/index.php';
  var DOMAIN_ACTIONS = {
    members: 'members.save',
    templates: 'templates.save',
    approvals: 'approvals.save',
    assets: 'assets.save',
    dataForms: 'data_forms.save',
    config: 'config.save'
  };

  var pageName = (location.pathname.split('/').pop() || '');
  var boot = (function () {
    try {
      var xhr = new XMLHttpRequest();
      var employeeView = (pageName === 'index.html' || pageName === 'assets.html');
      xhr.open('GET', API_BASE + '?action=state' + (employeeView ? '&view=employee' : ''), false);
      xhr.send(null);
      if (xhr.status >= 200 && xhr.status < 300) {
        var data = JSON.parse(xhr.responseText);
        if (data && data.ok) return data;
      }
    } catch (e) {}
    return null;
  })();

  window.__AMS_STATE__ = boot;

  // 开启强制登录时：未登录员工页面走内网 IP 免登入口；管理员页保留超级管理员登录入口
  try {
    if (boot && boot.authRequired && !boot.session && pageName !== 'login.html' && pageName !== 'ip-confirm.html') {
      var nextPath = location.pathname + location.search + location.hash;
      if (pageName === 'admin.html') {
        window.location.replace('login.html?next=' + encodeURIComponent(nextPath));
      } else {
        window.location.replace('../backend/index.php?action=auth.ip_entry&next=' + encodeURIComponent(nextPath));
      }
      return;
    }
  } catch (e) {}

  var enabled = !!boot;
  var snapshots = {};
  var pending = {};
  var flushing = false;
  var retryCount = 0;
  var flushTimer = null;
  var retryTimer = null;
  var lastErrorAt = 0;
  var collectorsRef = null;
  var tickTimer = null;

  function emitError(message) {
    var now = Date.now();
    if (now - lastErrorAt < 6000) return;
    lastErrorAt = now;
    try {
      window.dispatchEvent(new CustomEvent('ams-api-error', { detail: { message: message || '未知错误' } }));
    } catch (e) {}
  }

  function post(action, payload) {
    return fetch(API_BASE + '?action=' + encodeURIComponent(action), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload || {})
    }).then(function (res) {
      return res.json().catch(function () { return { ok: false, error: 'HTTP ' + res.status }; });
    }).then(function (data) {
      if (!data || !data.ok) throw new Error((data && data.error) || '请求失败');
      return data;
    });
  }

  function sendPending() {
    if (flushing) return;
    var domains = Object.keys(pending);
    if (!domains.length) return;
    flushing = true;
    var batch = {};
    domains.forEach(function (d) { batch[d] = pending[d]; delete pending[d]; });

    var chain = Promise.resolve();
    var failed = false;
    Object.keys(batch).forEach(function (domain) {
      var action = DOMAIN_ACTIONS[domain];
      if (!action) return;
      var body = {};
      body[domain] = batch[domain];
      chain = chain.then(function () {
        return post(action, body).then(function () {
          retryCount = 0;
          try {
            var savedJson = JSON.stringify(batch[domain]);
            window.dispatchEvent(new CustomEvent('ams-domain-saved', { detail: { domain: domain, json: savedJson } }));
          } catch (e) {}
        }).catch(function (err) {
          failed = true;
          pending[domain] = batch[domain];
          emitError(err.message);
        });
      });
    });
    chain.then(function () {
      flushing = false;
      if (failed) {
        retryCount += 1;
        if (retryCount <= 5) {
          clearTimeout(retryTimer);
          retryTimer = setTimeout(sendPending, 3000);
        }
      } else if (Object.keys(pending).length) {
        scheduleFlush(120);
      }
    });
  }

  function scheduleFlush(delay) {
    clearTimeout(flushTimer);
    flushTimer = setTimeout(sendPending, delay || 500);
  }

  function tick() {
    if (!collectorsRef) return;
    var anyChanged = false;
    Object.keys(collectorsRef).forEach(function (domain) {
      if (!DOMAIN_ACTIONS[domain]) return;
      var payload;
      try { payload = collectorsRef[domain](); } catch (e) { return; }
      var serialized;
      try { serialized = JSON.stringify(payload); } catch (e) { return; }
      if (serialized === undefined || serialized === snapshots[domain]) return;
      snapshots[domain] = serialized;
      try { pending[domain] = JSON.parse(serialized); } catch (e) { return; }
      anyChanged = true;
    });
    if (anyChanged) scheduleFlush(450);
  }

  function collectAndSendSync() {
    if (!collectorsRef || !enabled) return;
    try { tick(); } catch (e) {}
    var domains = Object.keys(pending);
    if (!domains.length) return;
    domains.forEach(function (domain) {
      var action = DOMAIN_ACTIONS[domain];
      if (!action) return;
      var body = {};
      body[domain] = pending[domain];
      try {
        var blob = new Blob([JSON.stringify(body)], { type: 'application/json' });
        if (navigator.sendBeacon) navigator.sendBeacon(API_BASE + '?action=' + action, blob);
      } catch (e) {}
      delete pending[domain];
    });
  }

  function startAutoSync(collectors, intervalMs) {
    if (!enabled) return;
    collectorsRef = collectors || {};
    Object.keys(collectorsRef).forEach(function (domain) {
      try { snapshots[domain] = JSON.stringify(collectorsRef[domain]()); } catch (e) {}
    });
    if (tickTimer) clearInterval(tickTimer);
    tickTimer = setInterval(tick, intervalMs || 650);
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') collectAndSendSync();
    });
    window.addEventListener('pagehide', collectAndSendSync);
  }

  window.AMS = {
    enabled: enabled,
    apiBase: API_BASE,
    state: boot,
    session: boot ? (boot.session || null) : null,
    user: boot ? (boot.session || null) : null,
    post: post,
    startAutoSync: startAutoSync,
    refreshSnapshots: function () {
      if (!collectorsRef) return;
      Object.keys(collectorsRef).forEach(function (domain) {
        try { snapshots[domain] = JSON.stringify(collectorsRef[domain]()); } catch (e) {}
      });
      pending = {};
    },
    flushNow: function () { tick(); sendPending(); },
    createRequest: function (data) {
      return post('requests.create', data).then(function (res) { return res.ticket; });
    },
    uploadFile: function (file) {
      var form = new FormData();
      form.append('file', file);
      return fetch(API_BASE + '?action=uploads.create', { method: 'POST', body: form })
        .then(function (res) { return res.json(); })
        .then(function (data) {
          if (!data || !data.ok) throw new Error((data && data.error) || '上传失败');
          return data.file;
        });
    }
  };
})();
