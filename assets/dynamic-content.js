/* OpenFlow · 动态内容与个性化 CTA 前台加载器
 *
 * 规则由服务端在页脚内联（已按当前页面 + 访客画像匹配好），这里只负责：
 *   1) 应用动作：显示 / 隐藏 / 替换文字 / 加类名 / 改背景色
 *   2) 回报曝光与点击（批量一次，避免每次渲染都写统计文件）
 *   3) 填充页面上任何带 [data-of-cta] 的容器（个性化 CTA，来自 /api/recommend.php?type=cta）
 *
 * 没有启用规则、也没开内联 CTA 时，服务端不会输出本脚本，页面零开销。
 */
(function () {
  'use strict';

  var cfgEl = document.getElementById('of-dynamic-rules');
  var rules = [];
  if (cfgEl) {
    try { rules = JSON.parse(cfgEl.textContent || '[]'); } catch (e) { rules = []; }
  }
  if (!Array.isArray(rules)) rules = [];

  function each(sel, fn) {
    if (!sel) return;
    var nodes;
    try { nodes = document.querySelectorAll(sel); } catch (e) { return; }
    for (var i = 0; i < nodes.length; i++) {
      try { fn(nodes[i]); } catch (e) { /* 单个元素失败不影响其它规则 */ }
    }
  }

  function replaceText(el, find, rep) {
    if (!find) return;
    var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, null);
    var n;
    while ((n = walker.nextNode())) {
      if (n.nodeValue && n.nodeValue.indexOf(find) !== -1) {
        n.nodeValue = n.nodeValue.split(find).join(rep);
      }
    }
  }

  function applyRule(rule) {
    var actions = (rule && rule.actions) || [];
    for (var i = 0; i < actions.length; i++) {
      var a = actions[i] || {};
      var sel = a.selector || '';
      switch (a.type) {
        case 'show_card':
          each(sel, function (el) {
            el.hidden = false;
            el.style.removeProperty('display');
            el.setAttribute('data-of-dynamic', 'shown');
            el.setAttribute('data-of-dynamic-rule', rule.id || '');
          });
          break;
        case 'hide_card':
          each(sel, function (el) { el.hidden = true; el.style.display = 'none'; });
          break;
        case 'replace_text':
          each(sel, function (el) { replaceText(el, a.text_find || '', a.text_replace || ''); });
          break;
        case 'add_class':
          if (!a.value) break;
          each(sel, function (el) {
            String(a.value).split(/\s+/).forEach(function (c) { if (c) el.classList.add(c); });
          });
          break;
        case 'change_bg':
          if (!a.value) break;
          each(sel, function (el) { el.style.backgroundColor = a.value; });
          break;
        default:
          break;
      }
    }
  }

  function post(url, fields) {
    try {
      var fd = new FormData();
      Object.keys(fields).forEach(function (k) {
        var v = fields[k];
        if (Array.isArray(v)) v.forEach(function (x) { fd.append(k + '[]', x); });
        else fd.append(k, v);
      });
      fetch(url, { method: 'POST', body: fd, credentials: 'include' }).catch(function () {});
    } catch (e) { /* 追踪失败不影响展示 */ }
  }

  rules.forEach(applyRule);

  if (rules.length) {
    var ids = rules.map(function (r) { return r && r.id; }).filter(Boolean);
    var page = (cfgEl && cfgEl.getAttribute('data-page')) || '';
    post('/api/dynamic-content.php?action=impression', { rule_ids: ids, page: page });

    document.addEventListener('click', function (ev) {
      var t = ev.target && ev.target.closest ? ev.target.closest('[data-of-dynamic]') : null;
      if (!t) return;
      post('/api/dynamic-content.php?action=track_click', {
        rule_id: t.getAttribute('data-of-dynamic-rule') || '',
        action_type: 'click',
        selector: t.className || ''
      });
    }, true);
  }

  // 个性化 CTA：只填充服务端渲染出来的容器（未开启内联 CTA 时页面上没有该元素）
  var slots = document.querySelectorAll('[data-of-cta]');
  if (slots.length) {
    fetch('/api/recommend.php?type=cta', { credentials: 'include' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok || !d.title) return;
        for (var i = 0; i < slots.length; i++) {
          var el = slots[i];
          var href = el.getAttribute('data-of-cta-href') || '/consultation';
          el.textContent = '';
          var a = document.createElement('a');
          a.className = 'of-cta-link';
          a.href = href;
          a.textContent = String(d.title);
          el.appendChild(a);
          if (d.desc) {
            var p = document.createElement('p');
            p.className = 'of-cta-desc';
            p.textContent = String(d.desc);
            el.appendChild(p);
          }
          el.hidden = false;
          el.setAttribute('data-of-cta-action', String(d.action || ''));
        }
      })
      .catch(function () { /* 取不到就保持隐藏，不显示空块 */ });
  }
})();
