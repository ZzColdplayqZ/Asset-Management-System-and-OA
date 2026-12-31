/*
 * 统一访问入口：通过服务器 IP 访问页面时跳转到规范域名 auth.qlcs.com，
 * 使 10.20.1.9 与 auth.qlcs.com 共用同一登录 Cookie（ams_session）。
 * 本地开发（localhost / 127.0.0.1）不跳转。
 */
(function () {
  'use strict';
  try {
    var canonicalHost = 'auth.qlcs.com';
    var host = String(location.hostname || '').toLowerCase();
    if (!host || host === canonicalHost || host === 'localhost' || host === '127.0.0.1' || host === '::1') return;
    if (!/^\d{1,3}(\.\d{1,3}){3}$/.test(host)) return;
    var port = (location.port && location.port !== '80' && location.port !== '443') ? ':' + location.port : '';
    location.replace('http://' + canonicalHost + port + location.pathname + location.search + location.hash);
  } catch (e) {}
})();
