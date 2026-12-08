/**
 * OpenFlow Bridge SDK v1 (Platform v3 · 微前端宿主 ↔ 嵌入插件通信桥)
 *
 * 双端同源零依赖：
 *  - 宿主侧（OpenFlow 后台）：OpenFlowBridge.attachHost(iframeId, pluginId)
 *      同步当前明暗主题与核心 Design Tokens；响应子页高度自适应、Toast、同源跳转与全屏展开。
 *  - 插件侧（任意框架 React / Vue / 原生 JS）：OpenFlowBridge.initClient()
 *      自动检测是否运行在 OpenFlow 宿主内（独立运行 Standalone 时静默降级，零报错）；
 *      提供 bridge.toast(msg, kind)、bridge.navigate(path)、bridge.setHeight(px)、bridge.onTheme(cb)。
 */
(function (global) {
  'use strict';

  var NS = 'openflow.bridge.v1';

  function readHostTokens() {
    var root = document.documentElement;
    var cs = global.getComputedStyle ? global.getComputedStyle(root) : null;
    var theme = root.getAttribute('data-theme') || (global.matchMedia && global.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    var keys = ['--bg', '--surface', '--surface-2', '--text', '--muted', '--border', '--accent', '--radius'];
    var tokens = {};
    if (cs) {
      for (var i = 0; i < keys.length; i++) {
        var v = (cs.getPropertyValue(keys[i]) || '').trim();
        if (v) tokens[keys[i]] = v;
      }
    }
    return { theme: theme, tokens: tokens };
  }

  function showHostToast(text, kind) {
    if (typeof global.ofToast === 'function') { global.ofToast(text, kind); return; }
    var el = document.createElement('div');
    el.textContent = String(text || '');
    el.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:99999;padding:10px 16px;border-radius:10px;font-size:13px;font-weight:600;color:#fff;box-shadow:0 10px 28px rgba(0,0,0,.22);background:' + (kind === 'error' ? '#dc2626' : '#111827');
    document.body.appendChild(el);
    setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, 3200);
  }

  /* ── 宿主侧：OpenFlow 后台挂载一个嵌入插件 iframe ── */
  function attachHost(iframeId, pluginId) {
    var frame = document.getElementById(iframeId);
    if (!frame) return null;
    var shell = frame.closest ? frame.closest('[data-of-embed]') : null;
    var targetOrigin = '*';
    try {
      var u = new URL(frame.src, global.location.href);
      targetOrigin = u.origin;
    } catch (e) {}

    function pushTheme() {
      if (!frame.contentWindow) return;
      frame.contentWindow.postMessage({ ns: NS, type: 'host:theme', pluginId: pluginId, payload: readHostTokens() }, targetOrigin);
    }

    frame.addEventListener('load', pushTheme);

    // 监听宿主 data-theme 切换并实时同步给子插件
    if (typeof MutationObserver !== 'undefined') {
      var mo = new MutationObserver(pushTheme);
      mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    }

    // 绑定全屏展开按钮
    if (shell) {
      var fsBtn = shell.querySelector('[data-of-embed-fullscreen]');
      if (fsBtn) {
        fsBtn.addEventListener('click', function () {
          var isFull = shell.getAttribute('data-fullscreen') === '1';
          if (isFull) {
            shell.removeAttribute('data-fullscreen');
            shell.style.cssText = 'display:flex;flex-direction:column;gap:10px';
            frame.style.height = '';
            fsBtn.textContent = '全屏展开';
          } else {
            shell.setAttribute('data-fullscreen', '1');
            shell.style.cssText = 'position:fixed;inset:0;z-index:99980;background:var(--bg,#fff);padding:12px;display:flex;flex-direction:column;gap:10px';
            frame.style.height = 'calc(100vh - 76px)';
            fsBtn.textContent = '退出全屏';
          }
        });
      }
    }

    global.addEventListener('message', function (ev) {
      if (!ev || !ev.data || ev.data.ns !== NS) return;
      if (ev.source !== frame.contentWindow) return;
      var msg = ev.data;
      if (msg.type === 'client:ready') {
        pushTheme();
      } else if (msg.type === 'client:resize' && msg.payload && Number(msg.payload.height) >= 320) {
        if (!shell || shell.getAttribute('data-fullscreen') !== '1') {
          frame.style.height = Math.min(4000, Math.round(Number(msg.payload.height))) + 'px';
        }
      } else if (msg.type === 'client:toast' && msg.payload) {
        showHostToast(msg.payload.message || '', msg.payload.kind || 'info');
      } else if (msg.type === 'client:navigate' && msg.payload && typeof msg.payload.path === 'string') {
        // 安全限制：只允许站内相对路径跳转，拒绝 javascript:/外域 URL
        var p = msg.payload.path;
        if (p.charAt(0) === '/' && p.indexOf('//') !== 0) {
          global.location.href = p;
        }
      }
    });

    return { pushTheme: pushTheme };
  }

  /* ── 插件侧：子应用初始化（独立运行 Standalone 时自动降级为 no-op） ── */
  function initClient(opts) {
    var embedded = false;
    try { embedded = global.parent && global.parent !== global; } catch (e) { embedded = false; }
    var themeCbs = [];

    function send(type, payload) {
      if (!embedded) return;
      try { global.parent.postMessage({ ns: NS, type: type, payload: payload || {} }, '*'); } catch (e) {}
    }

    if (embedded) {
      global.addEventListener('message', function (ev) {
        if (!ev || !ev.data || ev.data.ns !== NS) return;
        if (ev.data.type === 'host:theme' && ev.data.payload) {
          var p = ev.data.payload;
          if (p.theme) document.documentElement.setAttribute('data-theme', p.theme);
          if (p.tokens) {
            Object.keys(p.tokens).forEach(function (k) {
              document.documentElement.style.setProperty(k, p.tokens[k]);
            });
          }
          themeCbs.forEach(function (cb) { try { cb(p); } catch (e) {} });
        }
      });
      send('client:ready', { version: '1', name: (opts && opts.name) || '' });
    }

    return {
      isEmbedded: embedded,
      toast: function (message, kind) { send('client:toast', { message: message, kind: kind || 'info' }); },
      navigate: function (path) { if (embedded) send('client:navigate', { path: path }); else global.location.href = path; },
      setHeight: function (height) { send('client:resize', { height: height }); },
      onTheme: function (cb) { if (typeof cb === 'function') themeCbs.push(cb); }
    };
  }

  global.OpenFlowBridge = {
    version: '1',
    attachHost: attachHost,
    initClient: initClient
  };
})(window);
