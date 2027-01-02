/**
 * OpenFlow · admin-ui.js — 后台框架层（v1 · 2026-09-03）
 *
 * 由 admin_footer() 引入，192 个后台页同时生效。每一段都只依赖 DOM 约定，不改任何业务代码：
 *   1. 侧栏：区切换 / 当前项滚到可见 / 最近打开
 *   2. 对话框：[data-confirm] 链接 / 按钮 / 表单 → 统一确认框（替代 98 处原生 confirm()）；ofAlert → toast
 *   3. 表单：POST 表单脏检测 + 离开提示；一屏放不下的表单自动加粘性保存条；≥4 分节的长表单右侧自动生成分节目录
 *   4. 表格：≥ 12 行的表自动获得筛选 / 计数 / 排序 / 分页
 *   5. emoji 图标 → 线框 svg
 */
(function () {
  if (window.OF_ADMIN_UI) return; window.OF_ADMIN_UI = true;
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var esc = function (t) { return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  var SVG = function (p) { return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>'; };
  var DANGER_RE = /删除|移除|清空|清除|注销|停用|禁用|回收|重置|撤销|驳回|拒绝|退款|卸载|delete|remove|purge|revoke|reset|drop|destroy/i;

  /* ── 1. 侧栏 ── */
  (function nav() {
    var sb = $('#sidebar'); if (!sb) return;
    // 首屏不做侧栏过渡（data-sb 从 localStorage 恢复时不该「飞」一下）
    requestAnimationFrame(function () { requestAnimationFrame(function () { document.body.classList.add('sb-anim'); }); });
    // 窄屏抽屉的遮罩：点遮罩关闭
    var bd = document.createElement('div'); bd.className = 'sb-backdrop'; document.body.appendChild(bd);
    bd.addEventListener('click', function () { sb.classList.remove('open'); document.body.classList.remove('sb-open'); });
    var areas = $$('.sb-area', sb), panels = $$('.sb-panel', sb);
    function show(id) {
      areas.forEach(function (a) { var on = a.dataset.area === id; a.classList.toggle('on', on); a.setAttribute('aria-selected', on ? 'true' : 'false'); });
      panels.forEach(function (p) { p.classList.toggle('on', p.dataset.area === id); });
      sb.dataset.area = id;
      // 动态更新区域标题:优先顶栏 main-tab 文案(一级导航在顶栏,竖排区条已移除)
      var titleEl = document.getElementById('sbAreaTitle');
      if (titleEl) {
        var tab = document.querySelector('.main-tab[data-area-tab="' + id + '"]');
        if (tab) titleEl.textContent = tab.textContent.trim();
        else { var btn = $$('[data-area="' + id + '"]', sb).find(function(b){ return b.classList.contains('sb-area'); }); if (btn) titleEl.textContent = btn.getAttribute('title').split(' · ')[0] || btn.textContent.trim(); }
      }
    }
    areas.forEach(function (a) {
      a.addEventListener('click', function () {
        if (document.body.getAttribute('data-sb') === 'rail') { document.body.setAttribute('data-sb', 'full'); try { localStorage.setItem('of_sb', 'full'); } catch (e) {} }
        show(a.dataset.area);
      });
    });
    // 当前项滚到可见——但别把顶上的置顶入口（工作台 / 驾驶舱 / 日历 / 进化）挤出视野：
    // 只有当前项本来就在视野外时才滚，且滚动量不超过它到面板顶部的距离
    var act = $('.sb-link.active', sb);
    if (act) {
      var pn = $('.sb-panels', sb);
      if (pn && act.offsetTop + act.offsetHeight > pn.clientHeight) {
        pn.scrollTop = Math.max(0, act.offsetTop - pn.clientHeight / 2);
      }
    }
    // 最近打开（localStorage，最多 6 条，不含当前页）
    var rec = $('#sbRecent'); if (!rec) return;
    var KEY = 'of_admin_recent', list = [];
    try { list = JSON.parse(localStorage.getItem(KEY) || '[]'); } catch (e) { list = []; }
    var cur = location.pathname + location.search, curLabel = rec.dataset.currentLabel || ($('h1') ? $('h1').textContent.trim().slice(0, 18) : '');
    var seen = {}, out = list.filter(function (x) { if (!x || !x.h || x.h === cur || x.l === curLabel || seen[x.l]) return false; seen[x.l] = 1; return true; }).slice(0, 6);
    rec.innerHTML = out.map(function (x) { return '<a href="' + esc(x.h) + '"><i></i><span>' + esc(x.l) + '</span></a>'; }).join('');
    if (curLabel && !/login|logout/.test(cur)) {
      list = [{ h: cur, l: curLabel }].concat(list.filter(function (x) { return x && x.h !== cur; })).slice(0, 8);
      try { localStorage.setItem(KEY, JSON.stringify(list)); } catch (e) {}
    }
  })();

  // <details class="ae-more"> 之类的下拉菜单：点外面关闭
  document.addEventListener('click', function (e) { $$('details[open].ae-more, details[open].of-menu').forEach(function (d) { if (!d.contains(e.target)) d.open = false; }); });

  /* ── 2. 对话框 + toast ── */
  var dlg = null, dlgResolve = null;
  function ensureDialog() {
    if (dlg) return dlg;
    dlg = document.createElement('div');
    dlg.className = 'of-dialog'; dlg.setAttribute('role', 'alertdialog'); dlg.setAttribute('aria-modal', 'true');
    dlg.innerHTML = '<div class="dlg"><h3><span class="ic"></span><span class="dlg-title"></span></h3><p class="dlg-msg"></p><div class="dlg-actions"><button type="button" class="dlg-btn" data-r="0">取消</button><button type="button" class="dlg-btn primary" data-r="1">确认</button></div></div>';
    document.body.appendChild(dlg);
    dlg.addEventListener('click', function (e) { var b = e.target.closest('[data-r]'); if (b) done(b.dataset.r === '1'); else if (e.target === dlg) done(false); });
    dlg.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); done(false); } });
    return dlg;
  }
  var lastFocus = null;
  function done(v) { if (!dlg) return; dlg.classList.remove('open'); var r = dlgResolve; dlgResolve = null; if (lastFocus && lastFocus.focus) lastFocus.focus(); if (r) r(v); }
  window.ofConfirm = function (opts) {
    opts = typeof opts === 'string' ? { message: opts } : (opts || {});
    var d = ensureDialog();
    var danger = opts.danger != null ? !!opts.danger : DANGER_RE.test((opts.title || '') + (opts.message || '') + (opts.okText || ''));
    d.classList.toggle('danger', danger);
    $('.ic', d).innerHTML = SVG(danger ? '<path d="M3 6h18M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2M6 6l1 14a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1l1-14"/>' : '<circle cx="12" cy="12" r="9"/><path d="M12 8h.01M12 12v4"/>');
    $('.dlg-title', d).textContent = opts.title || (danger ? '确认这个操作？' : '请确认');
    $('.dlg-msg', d).textContent = opts.message || '';
    $('.dlg-btn.primary', d).textContent = opts.okText || (danger ? '确认执行' : '确认');
    $('.dlg-btn[data-r="0"]', d).textContent = opts.cancelText || '取消';
    lastFocus = document.activeElement;
    return new Promise(function (res) {
      dlgResolve = res; d.classList.add('open');
      setTimeout(function () { $('.dlg-btn[data-r="0"]', d).focus(); }, 20);
    });
  };
  // 从 confirm 文案里抠出动作名做标题：「确认删除该文章？」→ 标题「删除该文章」
  function titleFrom(msg, el) {
    var m = (msg || '').replace(/[?？!！。]+$/, '').replace(/^(确认|确定|是否|真的|要)+/, '').trim();
    if (m.length > 0 && m.length <= 16) return m;
    var t = el && (el.getAttribute('title') || el.getAttribute('aria-label') || (el.textContent || '').trim());
    return t && t.length <= 12 ? t : '';
  }
  // [data-confirm] 链接 / 按钮
  document.addEventListener('click', function (e) {
    var el = e.target.closest('a[data-confirm],button[data-confirm],input[type=submit][data-confirm]');
    if (!el || el.dataset.ofOk === '1') return;
    // 元素自带的 onclick（前置校验 / stopPropagation）先跑；返回 false 就不弹框
    if (typeof el.onclick === 'function') { var pre = el.onclick.call(el, e); if (pre === false) { e.preventDefault(); e.stopImmediatePropagation(); return; } }
    e.preventDefault(); e.stopImmediatePropagation();
    var msg = el.dataset.confirm;
    var isDanger = DANGER_RE.test(msg + ' ' + (el.getAttribute('href') || '') + ' ' + (el.name || '') + ' ' + el.className);
    ofConfirm({ title: titleFrom(msg, el), message: msg, danger: isDanger, okText: isDanger ? '确认执行' : '确认' }).then(function (ok) {
      if (!ok) return;
      el.dataset.ofOk = '1';
      if (el.tagName === 'A') { if (el.target === '_blank') window.open(el.href); else location.href = el.href; }
      else { var f = el.form; if (f) { if (el.name && el.value !== undefined) { var h = document.createElement('input'); h.type = 'hidden'; h.name = el.name; h.value = el.value; f.appendChild(h); } (f.requestSubmit ? f.requestSubmit() : f.submit()); } else el.dispatchEvent(new CustomEvent('of:confirmed', { bubbles: true })); }
      setTimeout(function () { delete el.dataset.ofOk; }, 1500);
    });
  }, true);
  // form[data-confirm]
  document.addEventListener('submit', function (e) {
    var f = e.target; if (!f.matches || !f.matches('form[data-confirm]') || f.dataset.ofOk === '1') return;
    e.preventDefault(); e.stopImmediatePropagation();
    var msg = f.dataset.confirm, isDanger = DANGER_RE.test(msg + ' ' + (f.getAttribute('action') || ''));
    ofConfirm({ title: titleFrom(msg, null), message: msg, danger: isDanger, okText: isDanger ? '确认执行' : '确认' }).then(function (ok) {
      if (!ok) return; f.dataset.ofOk = '1'; (f.requestSubmit ? f.requestSubmit() : f.submit()); setTimeout(function () { delete f.dataset.ofOk; }, 1500);
    });
  }, true);
  /* ── 2.5 全局双击防护 + 提交 busy 态 ──
     所有 POST 表单默认生效（data-no-double 可退出）：4 秒窗口内的重复 submit 被拦下，
     防止「保存」被连点两次产生重复记录；提交后按钮进入 busy 样式，给慢网络一个明确反馈。 */
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f || !f.matches || !f.matches('form')) return;
    if ((f.getAttribute('method') || '').toLowerCase() !== 'post') return;
    if (f.hasAttribute('data-no-double')) return;
    if (f.dataset.ofOk === '1') return;              // data-confirm 确认后的重放
    var now = Date.now();
    if (now - (+(f.dataset.ofSubmitted || 0)) < 4000) { e.preventDefault(); e.stopImmediatePropagation(); return; }
    f.dataset.ofSubmitted = String(now);
    var btn = e.submitter || $('button[type=submit],input[type=submit]', f);
    if (btn) { btn.classList.add('of-busy'); setTimeout(function () { btn.classList.remove('of-busy'); }, 6000); }
  }, true);
  // alert 替代：语义猜类型（失败 / 错误 → error；成功 / 已 → success）
  window.ofAlert = function (msg, type) {
    msg = String(msg == null ? '' : msg).replace(/^[\s✅❌⚠️🎉✓✗]+/, '');
    if (!type) type = /失败|错误|异常|无法|不能|不存在|无效|超时|拒绝|请(先|输入|选择|填写)/.test(msg) ? 'error' : (/成功|已|完成|✓/.test(msg) ? 'success' : 'info');
    if (window.fcToast) window.fcToast(msg, type); else window.alert(msg);
  };

  /* ── 3. 表单：脏检测 + 离开提示 + 粘性保存条 ── */
  (function forms() {
    var forms = $$('form').filter(function (f) {
      var m = (f.getAttribute('method') || 'get').toLowerCase();
      if (m !== 'post' || f.hasAttribute('data-no-guard')) return false;
      // 包着表格的批量操作 / 列表表单不算「编辑表单」：勾选不应触发离开提示
      if (f.querySelector('table')) return false;
      var fields = $$('input:not([type=hidden]):not([type=submit]):not([type=button]):not([type=search]),select,textarea', f);
      var editable = fields.filter(function (x) { return !(x.type === 'checkbox' || x.type === 'radio'); });
      return fields.length >= 2 && editable.length >= 1;
    });
    if (!forms.length) return;
    var dirty = new Set(), submitting = false;
    forms.forEach(function (f) {
      f.addEventListener('input', function () { dirty.add(f); mark(); });
      f.addEventListener('change', function () { dirty.add(f); mark(); });
      f.addEventListener('submit', function () { submitting = true; dirty.delete(f); setTimeout(function () { submitting = false; }, 4000); });
    });
    window.addEventListener('beforeunload', function (e) { if (dirty.size && !submitting) { e.preventDefault(); e.returnValue = ''; } });
    // 粘性保存条：挑最长且有提交按钮、底部在首屏以下的那张表单
    var target = null, submitBtn = null;
    forms.forEach(function (f) {
      if (f.hasAttribute('data-no-savebar')) return;   // 页面自己有常驻保存按钮
      var btn = $('button[type=submit],input[type=submit],button:not([type])', f); if (!btn) return;
      var r = f.getBoundingClientRect(); if (r.height < window.innerHeight * 0.9) return;
      if (!target || r.height > target.getBoundingClientRect().height) { target = f; submitBtn = btn; }
    });
    var bar = null;
    if (target) {
      bar = document.createElement('div'); bar.className = 'of-savebar';
      var label = (submitBtn.value || submitBtn.textContent || '保存').trim().slice(0, 12);
      bar.innerHTML = '<div class="sv-msg"><i></i><span class="sv-txt">' + esc(label) + '</span></div><div class="sv-actions"><button type="button" class="sv-btn" data-act="top">回到顶部</button><button type="button" class="sv-btn primary" data-act="save">' + esc(label) + '</button></div>';
      document.body.appendChild(bar); document.body.classList.add('has-savebar');
      bar.addEventListener('click', function (e) {
        var a = e.target.closest('[data-act]'); if (!a) return;
        if (a.dataset.act === 'top') window.scrollTo({ top: 0, behavior: 'smooth' });
        else submitBtn.click();
      });
      // 原按钮在视口里时藏掉条，避免两个保存按钮同时可见
      var io = new IntersectionObserver(function (en) { bar.classList.toggle('show', !en[0].isIntersecting); }, { threshold: 0.1 });
      io.observe(submitBtn);
    }
    function mark() {
      if (!bar) return;
      var d = dirty.has(target);
      $('.sv-txt', bar).textContent = d ? '有未保存的修改' : (submitBtn.value || submitBtn.textContent || '保存').trim().slice(0, 12);
      $('.sv-msg i', bar).style.visibility = d ? 'visible' : 'hidden';
    }
    if (bar) mark();
  })();

  /* ── 3b. 长表单分节导航：≥4 个 .card>h2 的分节且高度 > 1.6 屏，右侧粘性目录 + 滚动高亮 ── */
  (function secnav() {
    var main = $('.main'); if (!main || document.body.classList.contains('zen-mode')) return;
    var forms = $$('form[method=post]', main).filter(function (f) { return !f.hasAttribute('data-no-secnav'); });
    var target = null, secs = [];
    forms.forEach(function (f) {
      var cards = $$('.card', f).filter(function (c) { var h = c.querySelector(':scope > h2, :scope > h3'); return h && h.textContent.trim(); });
      if (cards.length >= 4 && f.getBoundingClientRect().height > window.innerHeight * 1.6 && (!target || cards.length > secs.length)) { target = f; secs = cards; }
    });
    if (!target) return;
    var wrap = document.createElement('div'); wrap.className = 'of-secnav-body';
    while (main.firstChild) wrap.appendChild(main.firstChild);
    main.appendChild(wrap);
    var nav = document.createElement('nav'); nav.className = 'of-secnav'; nav.setAttribute('aria-label', '本页分节');
    var h = '<div class="sn-h">本页</div>';
    secs.forEach(function (c, i) {
      if (!c.id) c.id = 'sec-' + (i + 1);
      var hd = c.querySelector(':scope > h2, :scope > h3'), t = '';
      hd.childNodes.forEach(function (n) { if (n.nodeType === 3) t += n.nodeValue; else if (n.nodeType === 1 && !n.classList.contains('hint') && n.tagName !== 'SMALL') t += n.textContent; });
      t = t.replace(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}\u{FE0F}]/gu, '').trim();
      h += '<a href="#' + c.id + '" data-i="' + i + '">' + esc(t) + '</a>';
    });
    nav.innerHTML = h; main.appendChild(nav); document.body.classList.add('has-secnav');
    var links = $$('a', nav);
    nav.addEventListener('click', function (e) { var a = e.target.closest('a'); if (!a) return; e.preventDefault(); var el = document.getElementById(a.getAttribute('href').slice(1)); window.scrollTo({ top: el.getBoundingClientRect().top + window.scrollY - 92, behavior: 'smooth' }); history.replaceState(null, '', a.getAttribute('href')); });
    var cur = -1;
    function spy() {
      var y = 120, best = 0;
      secs.forEach(function (c, i) { if (c.getBoundingClientRect().top <= y) best = i; });
      if (window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4) best = secs.length - 1;
      if (best !== cur) { cur = best; links.forEach(function (a, i) { a.classList.toggle('on', i === best); }); }
    }
    window.addEventListener('scroll', spy, { passive: true }); spy();
  })();

  /* ── 3c. 页内 tab：<div class="of-tabbed"> 的直接子元素带 data-tab="标题" 即成一页一 tab；hash / sessionStorage 记忆 ── */
  (function tabbed() {
    $$('.of-tabbed').forEach(function (box, bi) {
      var panes = $$(':scope > [data-tab]', box); if (panes.length < 2) return;
      var key = 'of_tab:' + location.pathname + '#' + bi, bar = document.createElement('div'); bar.className = 'tabs of-tabbar'; bar.setAttribute('role', 'tablist');
      var want = (location.hash || '').replace('#tab-', ''); try { if (!want) want = sessionStorage.getItem(key) || ''; } catch (e) {}
      panes.forEach(function (p, i) {
        var id = p.dataset.tabId || ('t' + (bi + 1) + '-' + (i + 1)); p.dataset.tabId = id;
        var a = document.createElement('a'); a.href = '#tab-' + id; a.textContent = p.dataset.tab; a.setAttribute('role', 'tab'); a.dataset.for = id; bar.appendChild(a);
      });
      box.parentNode.insertBefore(bar, box);
      function show(id) {
        if (!panes.some(function (p) { return p.dataset.tabId === id; })) id = panes[0].dataset.tabId;
        panes.forEach(function (p) { p.hidden = p.dataset.tabId !== id; });
        $$('a', bar).forEach(function (a) { a.classList.toggle('active', a.dataset.for === id); a.setAttribute('aria-selected', a.dataset.for === id ? 'true' : 'false'); });
        try { sessionStorage.setItem(key, id); } catch (e) {}
      }
      bar.addEventListener('click', function (e) { var a = e.target.closest('a'); if (!a) return; e.preventDefault(); show(a.dataset.for); history.replaceState(null, '', '#tab-' + a.dataset.for); });
      // 提交过表单的那个 pane（有 msg / 错误提示）优先；否则记忆 / 首个
      var flagged = panes.find(function (p) { return p.querySelector('.msg, .of-empty.err, [data-tab-active]'); });
      show(flagged ? flagged.dataset.tabId : want);
    });
  })();

  /* ── 4. 表格：筛选 / 计数 / 排序 / 分页（≥ 12 行才启用；data-static 跳过）── */
  (function tables() {
    var ICON_SEARCH = 'url("data:image/svg+xml;utf8,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="%23888" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.4-3.4"/></svg>') + '")';
    $$('table').forEach(function (t) {
      if (t.hasAttribute('data-static') || t.closest('.no-of-table') || t.closest('.of-dialog')) return;
      var body = t.tBodies[0]; if (!body) return;
      var rows = $$('tr', body).filter(function (r) { return r.parentNode === body; });
      if (rows.length < 12) return;
      if (t.parentElement && $('.of-pager,.pager,.pagination', t.parentElement)) return;
      t.setAttribute('data-of-table', '1');
      var size = 20, page = 1, q = '', sortCol = -1, sortDir = '';
      var tb = document.createElement('div'); tb.className = 'of-tbl';
      tb.innerHTML = '<input class="tb-q" type="search" placeholder="筛选本表…" aria-label="筛选表格"><span class="tb-n"></span>';
      $('.tb-q', tb).style.backgroundImage = ICON_SEARCH;
      t.parentNode.insertBefore(tb, t);
      var pg = document.createElement('div'); pg.className = 'of-pager'; t.parentNode.insertBefore(pg, t.nextSibling);
      var ths = $$('thead th', t);
      ths.forEach(function (th, i) {
        var txt = th.textContent.trim(); if (!txt || /操作|action/i.test(txt) || th.querySelector('input')) return;
        th.setAttribute('data-sort', ''); th.addEventListener('click', function () { if (sortCol === i) sortDir = sortDir === 'asc' ? 'desc' : 'asc'; else { sortCol = i; sortDir = 'asc'; } ths.forEach(function (x) { if (x.hasAttribute('data-sort')) x.setAttribute('data-sort', ''); }); th.setAttribute('data-sort', sortDir); render(); });
      });
      function cellVal(r, i) { var c = r.cells[i]; return c ? c.textContent.trim() : ''; }
      function render() {
        var list = rows.filter(function (r) { return !q || r.textContent.toLowerCase().indexOf(q) > -1; });
        if (sortCol >= 0) list.sort(function (a, b) { var x = cellVal(a, sortCol), y = cellVal(b, sortCol), nx = parseFloat(x.replace(/[^\d.-]/g, '')), ny = parseFloat(y.replace(/[^\d.-]/g, '')); var c = (!isNaN(nx) && !isNaN(ny) && /\d/.test(x) && /\d/.test(y)) ? nx - ny : x.localeCompare(y, 'zh'); return sortDir === 'asc' ? c : -c; });
        var pages = Math.max(1, Math.ceil(list.length / size)); if (page > pages) page = pages;
        rows.forEach(function (r) { r.classList.add('of-hide'); });
        var slice = list.slice((page - 1) * size, page * size);
        slice.forEach(function (r) { r.classList.remove('of-hide'); body.appendChild(r); });
        $('.tb-n', tb).textContent = q ? ('匹配 ' + list.length + ' / ' + rows.length) : ('共 ' + rows.length + ' 行');
        var h = '';
        if (pages > 1) {
          h += '<button type="button" data-p="' + (page - 1) + '"' + (page === 1 ? ' disabled' : '') + '>‹</button>';
          for (var i = 1; i <= pages; i++) { if (pages > 9 && Math.abs(i - page) > 2 && i !== 1 && i !== pages) { if (h.slice(-6) !== '<span>…</span>'.slice(-6)) h += '<span>…</span>'; continue; } h += '<button type="button" data-p="' + i + '" class="' + (i === page ? 'on' : '') + '">' + i + '</button>'; }
          h += '<button type="button" data-p="' + (page + 1) + '"' + (page === pages ? ' disabled' : '') + '>›</button>';
        }
        h += '<select aria-label="每页行数"><option' + (size === 20 ? ' selected' : '') + '>20</option><option' + (size === 50 ? ' selected' : '') + '>50</option><option' + (size === 100 ? ' selected' : '') + '>100</option></select><span>行 / 页</span>';
        pg.innerHTML = h;
        var emp = t.nextSibling && t.nextSibling.classList && t.nextSibling.classList.contains('of-empty') ? t.nextSibling : null;
        if (!list.length && !emp) { emp = document.createElement('div'); emp.className = 'of-empty'; emp.textContent = '没有匹配「' + q + '」的行'; t.parentNode.insertBefore(emp, pg); }
        else if (list.length && emp) emp.remove();
      }
      $('.tb-q', tb).addEventListener('input', function () { q = this.value.trim().toLowerCase(); page = 1; render(); });
      pg.addEventListener('click', function (e) { var b = e.target.closest('button[data-p]'); if (!b || b.disabled) return; page = +b.dataset.p; render(); });
      pg.addEventListener('change', function (e) { if (e.target.tagName === 'SELECT') { size = +e.target.value; page = 1; render(); } });
      render();
    });
  })();

  /* ── 4b. 帮助气泡 of-help（admin_help 输出）── */
  (function helpPopovers() {
    function closeHelp(btn, restoreFocus) {
      if (!btn) return;
      var pop = document.getElementById(btn.getAttribute('aria-controls') || '');
      btn.setAttribute('aria-expanded', 'false');
      if (pop) pop.hidden = true;
      if (restoreFocus) btn.focus();
    }
    function openHelp(btn) {
      $$('.of-help-btn[aria-expanded="true"]').forEach(function (b) { if (b !== btn) closeHelp(b, false); });
      var pop = document.getElementById(btn.getAttribute('aria-controls') || '');
      btn.setAttribute('aria-expanded', 'true');
      if (pop) { pop.hidden = false; pop.setAttribute('tabindex', '-1'); if (pop.focus) pop.focus(); }
    }
    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('.of-help-btn') : null;
      if (btn) { e.preventDefault(); if (btn.getAttribute('aria-expanded') === 'true') closeHelp(btn, false); else openHelp(btn); return; }
      $$('.of-help-btn[aria-expanded="true"]').forEach(function (b) { if (!b.closest('.of-help').contains(e.target)) closeHelp(b, false); });
    });
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      var open = $('.of-help-btn[aria-expanded="true"]');
      if (open) { e.preventDefault(); closeHelp(open, true); }
    });
    document.addEventListener('focusin', function (e) {
      $$('.of-help-btn[aria-expanded="true"]').forEach(function (b) { if (!b.closest('.of-help').contains(e.target)) closeHelp(b, false); });
    });
  })();

  /* ── 4c. Agent 意图画布（includes/intent-canvas-widget.php 的静态交互）── */
  window.__ofInitIntentCanvas = function (rootId, initData) {
    var root = document.getElementById(rootId);
    if (!root || root.dataset.icwReady) return;
    root.dataset.icwReady = '1';
    initData = initData || {};

    var scope = root.getAttribute('data-scope') || 'studio';
    var mode = root.getAttribute('data-mode') || 'expanded';
    var ws = root.querySelector('[data-icw-workspace]');
    var toggleBtn = root.querySelector('[data-icw-toggle]');
    var form = root.querySelector('[data-icw-form]');
    var input = root.querySelector('[data-icw-input]');
    var summaryEl = root.querySelector('[data-icw-summary]');
    var flowNameEl = root.querySelector('[data-icw-flow-name]');
    var noticeEl = root.querySelector('[data-icw-notice]');
    var trackEl = root.querySelector('[data-icw-track]');
    var inspEl = root.querySelector('[data-icw-inspector]');
    var dockEl = root.querySelector('[data-icw-dock]');
    var filterBar = root.querySelector('[data-icw-filters]');

    var catalogMap = {};
    (initData.catalog || []).forEach(function (n) { catalogMap[n.id] = n; });
    var plan = initData.plan || {};
    var state = {
      intent: plan.intent || '',
      flowName: plan.flow_name || '编排记录',
      nodes: (plan.canvas_nodes || []).map(function (n) { return n.id; }),
      selected: (plan.canvas_nodes && plan.canvas_nodes[0]) ? plan.canvas_nodes[0].id : '',
      configs: {},
      results: {},
      filterArea: 'all'
    };

    function esc(s) {
      return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    }
    function showNotice(type, html) {
      if (!noticeEl) return;
      noticeEl.className = 'icw-notice ' + (type === 'ok' ? 'ok' : 'err');
      noticeEl.innerHTML = html;
      noticeEl.hidden = false;
    }
    function setExpanded(open, focusTarget) {
      root.setAttribute('data-expanded', open ? '1' : '0');
      if (ws) ws.hidden = !open;
      if (toggleBtn) {
        toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggleBtn.textContent = open ? '收起 ▴' : '展开 ▾';
      }
      if (open) {
        if (focusTarget === 'workspace' && ws) { try { ws.focus(); } catch (e) {} }
        else if (focusTarget === 'input' && input) { try { input.focus(); } catch (e) {} }
      }
    }
    function ensureExpanded(focusTarget) {
      if (root.getAttribute('data-expanded') !== '1') setExpanded(true, focusTarget || null);
      else if (focusTarget === 'workspace' && ws) { try { ws.focus(); } catch (e) {} }
    }
    if (toggleBtn) {
      toggleBtn.addEventListener('click', function () {
        var open = root.getAttribute('data-expanded') === '1';
        setExpanded(!open, open ? null : 'workspace');
      });
    }
    root.addEventListener('keydown', function (e) {
      if (e.defaultPrevented) return;
      if (e.key === 'Escape' && mode === 'compact' && root.getAttribute('data-expanded') === '1') {
        if (e.target.closest && e.target.closest('.of-help')) return;
        e.preventDefault();
        setExpanded(false, null);
        if (toggleBtn) toggleBtn.focus();
      }
    });

    function render() {
      // 1. 渲染画布节点链
      if (!trackEl) return;
      if (!state.nodes.length) {
        trackEl.innerHTML = '<div class="text-sm text-muted" style="padding:12px">画布为空，从下方能力池「＋ 加入画布」或重新输入需求。</div>';
      } else {
        var h = '';
        state.nodes.forEach(function (nid, idx) {
          var n = catalogMap[nid];
          if (!n) return;
          if (idx > 0) h += '<div class="icw-arrow">→</div>';
          var done = state.results[nid] && state.results[nid].ok;
          var sel = state.selected === nid;
          h += '<div class="icw-node' + (sel ? ' selected' : '') + (done ? ' done' : '') + '" data-icw-select="' + esc(nid) + '" tabindex="0">'
            + '<div class="icw-node-top"><span>#' + (idx + 1) + ' · ' + esc(n.engine) + '</span>'
            + '<button type="button" class="icw-node-rm" title="从画布移除" aria-label="移除节点" data-icw-rm="' + esc(nid) + '">×</button></div>'
            + '<div style="font-weight:800;font-size:13.5px">' + esc(n.icon) + ' ' + esc(n.title) + '</div>'
            + '<div class="text-xs text-muted" style="flex:1">' + esc(n.summary) + '</div>'
            + '<div style="display:flex;justify-content:space-between;align-items:center;margin-top:4px;font-size:11px">'
            + '<span class="icw-node-status" style="font-weight:700;color:' + (done ? 'var(--ok)' : 'var(--accent)') + '">' + (done ? '✅ 已完成' : '配置并执行') + '</span>'
            + '<a href="' + esc(n.deep_url) + '" onclick="event.stopPropagation()" style="color:var(--muted);text-decoration:none">精调 ↗</a>'
            + '</div></div>';
        });
        trackEl.innerHTML = h;
      }

      // 2. 渲染当前选中节点的画布内基础配置与直接执行面板
      if (!inspEl) return;
      var cur = catalogMap[state.selected];
      if (!cur || state.nodes.indexOf(state.selected) === -1) {
        inspEl.hidden = true;
      } else {
        inspEl.hidden = false;
        var cfg = state.configs[cur.id] || {};
        var res = state.results[cur.id] || null;
        var fHtml = '';
        (cur.fields || []).forEach(function (f) {
          var val = (cfg[f.name] !== undefined) ? cfg[f.name] : (f['default'] || '');
          fHtml += '<div class="icw-insp-field"><label>' + esc(f.label) + (f.required ? ' *' : '') + '</label>';
          if (f.type === 'select') {
            fHtml += '<select data-icw-field="' + esc(f.name) + '">';
            Object.keys(f.options || {}).forEach(function (ok) {
              fHtml += '<option value="' + esc(ok) + '"' + (String(val) === String(ok) ? ' selected' : '') + '>' + esc(f.options[ok]) + '</option>';
            });
            fHtml += '</select>';
          } else if (f.type === 'textarea') {
            fHtml += '<textarea rows="2" data-icw-field="' + esc(f.name) + '" placeholder="' + esc(f.placeholder || '') + '">' + esc(val) + '</textarea>';
          } else {
            fHtml += '<input type="' + esc(f.type || 'text') + '" data-icw-field="' + esc(f.name) + '" value="' + esc(val) + '" placeholder="' + esc(f.placeholder || '') + '">';
          }
          fHtml += '</div>';
        });
        var resHtml = '';
        if (res) {
          resHtml = '<div class="icw-notice ' + (res.ok ? 'ok' : 'err') + '" style="margin-top:10px;margin-bottom:0">'
            + '<div><strong>' + (res.ok ? '✅ 执行成功：' : '❌ 执行失败：') + '</strong>' + esc(res.summary || res.error || '') + '</div>'
            + (res.snippet ? '<pre style="margin:8px 0 0;padding:8px;border-radius:8px;background:var(--surface-2);font-size:11.5px;overflow:auto">' + esc(res.snippet) + '</pre>' : '')
            + (res.artifact_url ? '<div style="margin-top:8px"><a class="btn btn-ghost btn-sm" href="' + esc(res.artifact_url) + '">' + esc(res.artifact_label || '查看产物') + ' →</a></div>' : '')
            + '</div>';
        }
        inspEl.innerHTML = '<div class="icw-insp-head">'
          + '<div><strong>' + esc(cur.icon) + ' ' + esc(cur.title) + '</strong> <span class="badge badge-gray">' + esc(cur.engine) + '</span></div>'
          + '<a class="btn btn-ghost btn-sm" href="' + esc(cur.deep_url) + '">进后台精调 ↗</a>'
          + '</div>'
          + '<div class="icw-insp-grid">' + fHtml + '</div>'
          + '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">'
          + '<button type="button" class="btn btn-primary btn-sm" data-icw-exec="' + esc(cur.id) + '">▶ 在画布内执行</button>'
          + '<span class="icw-hint" title="执行真实后台能力，完成后可继续下一节点或保存为编排记录">?</span>'
          + '</div>' + resHtml;
      }

      // 3. 渲染底部备选扩展能力池
      if (!dockEl) return;
      var optHtml = '';
      (initData.catalog || []).forEach(function (n) {
        if (state.nodes.indexOf(n.id) !== -1) return;
        if (state.filterArea !== 'all' && n.area !== state.filterArea) return;
        optHtml += '<div class="icw-opt">'
          + '<div class="icw-opt-text" title="' + esc(String(n.summary || '')) + '"><div class="icw-opt-title">' + esc(n.icon) + ' ' + esc(n.title) + '</div>'
          + '<div class="icw-opt-desc text-xs text-muted">' + esc(n.engine) + ' · ' + esc(String(n.summary || '').slice(0, 48)) + '</div></div>'
          + '<button type="button" class="icw-opt-add" data-icw-add="' + esc(n.id) + '">＋ 加入画布</button>'
          + '</div>';
      });
      dockEl.innerHTML = optHtml || '<div class="text-xs text-muted">该分类下的能力已全部加入画布。</div>';
    }

    function runPlan(intentText) {
      ensureExpanded();
      state.intent = intentText;
      fetch('/api/intent-canvas.php?action=plan', {
        method: 'POST', credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ _csrf_token: initData.csrf, intent: intentText, scope: scope })
      }).then(function (r) { return r.json(); }).then(function (d) {
        if (!d.ok) { showNotice('err', esc(d.error || '编排失败')); return; }
        state.nodes = (d.canvas_nodes || []).map(function (n) { return n.id; });
        state.selected = state.nodes[0] || '';
        state.flowName = d.flow_name || '编排记录';
        if (flowNameEl) flowNameEl.value = state.flowName;
        if (summaryEl) summaryEl.textContent = d.summary || '';
        if (noticeEl) noticeEl.hidden = true;
        render();
      }).catch(function () { showNotice('err', '网络异常，请重试'); });
    }

    function openExternal(opts) {
      opts = opts || {};
      var intent = String(opts.intent == null ? '' : opts.intent).trim();
      if (!intent) {
        var firstChip = root.querySelector('[data-icw-chip]');
        if (firstChip) intent = firstChip.getAttribute('data-icw-chip') || '';
      }
      if (intent && input) input.value = intent;
      ensureExpanded('input');
      try { if (root.scrollIntoView) root.scrollIntoView({ block: 'nearest' }); } catch (e) {}
      if (opts.submit && input) runPlan(input.value.trim());
      else if (input) { try { input.focus(); } catch (e) {} }
      return true;
    }
    root.__ofIcw = { open: openExternal };

    if (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        runPlan(input ? input.value.trim() : '');
      });
    }
    root.querySelectorAll('[data-icw-chip]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var txt = btn.getAttribute('data-icw-chip') || '';
        if (input) input.value = txt;
        runPlan(txt);
      });
    });

    if (trackEl) {
      trackEl.addEventListener('click', function (e) {
        var rm = e.target.closest('[data-icw-rm]');
        if (rm) {
          e.stopPropagation();
          var rid = rm.getAttribute('data-icw-rm');
          state.nodes = state.nodes.filter(function (x) { return x !== rid; });
          if (state.selected === rid) state.selected = state.nodes[0] || '';
          render();
          return;
        }
        var card = e.target.closest('[data-icw-select]');
        if (card) {
          state.selected = card.getAttribute('data-icw-select');
          render();
        }
      });
      trackEl.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        if (e.target.closest('[data-icw-rm], a')) return;
        var card = e.target.closest('[data-icw-select]');
        if (!card) return;
        e.preventDefault();
        state.selected = card.getAttribute('data-icw-select');
        render();
        var again = trackEl.querySelector('[data-icw-select="' + state.selected + '"]');
        if (again) { try { again.focus(); } catch (err) {} }
      });
    }

    if (inspEl) {
      inspEl.addEventListener('input', function (e) {
        var el = e.target.closest('[data-icw-field]');
        if (!el || !state.selected) return;
        if (!state.configs[state.selected]) state.configs[state.selected] = {};
        state.configs[state.selected][el.getAttribute('data-icw-field')] = el.value;
      });
      inspEl.addEventListener('click', function (e) {
        var ex = e.target.closest('[data-icw-exec]');
        if (!ex) return;
        var nid = ex.getAttribute('data-icw-exec');
        var params = Object.assign({}, state.configs[nid] || {});
        inspEl.querySelectorAll('[data-icw-field]').forEach(function (f) { params[f.getAttribute('data-icw-field')] = f.value; });
        state.configs[nid] = params;
        ex.disabled = true; ex.textContent = '执行中…';
        fetch('/api/intent-canvas.php?action=execute', {
          method: 'POST', credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ _csrf_token: initData.csrf, node_id: nid, params: params })
        }).then(function (r) { return r.json(); }).then(function (d) {
          state.results[nid] = d;
          render();
        }).catch(function () {
          state.results[nid] = { ok: false, error: '执行请求失败' };
          render();
        });
      });
    }

    if (dockEl) {
      dockEl.addEventListener('click', function (e) {
        var add = e.target.closest('[data-icw-add]');
        if (!add) return;
        var aid = add.getAttribute('data-icw-add');
        if (state.nodes.indexOf(aid) === -1) {
          state.nodes.push(aid);
          state.selected = aid;
          render();
        }
      });
    }

    if (filterBar) {
      filterBar.addEventListener('click', function (e) {
        var fb = e.target.closest('[data-area]');
        if (!fb) return;
        state.filterArea = fb.getAttribute('data-area') || 'all';
        filterBar.querySelectorAll('.icw-flt').forEach(function (b) { b.classList.toggle('on', b === fb); });
        render();
      });
    }

    root.querySelectorAll('[data-icw-save]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var saveMode = btn.getAttribute('data-icw-save') || 'flow';
        var fname = (flowNameEl ? flowNameEl.value.trim() : '') || state.flowName;
        btn.disabled = true;
        fetch('/api/intent-canvas.php?action=save_flow', {
          method: 'POST', credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            _csrf_token: initData.csrf,
            name: fname,
            intent: (input ? input.value.trim() : '') || state.intent,
            node_ids: state.nodes,
            configs: state.configs,
            mode: saveMode
          })
        }).then(function (r) { return r.json(); }).then(function (d) {
          btn.disabled = false;
          if (!d.ok) { showNotice('err', esc(d.error || '保存失败')); return; }
          var links = '<a class="btn btn-ghost btn-sm" href="' + esc(d.flow_url) + '">在 Flow 工作台查看 →</a> '
            + '<a class="btn btn-ghost btn-sm" href="' + esc(d.canvas_url) + '">在画布编辑器精调 →</a>'
            + (d.loop_url ? ' <a class="btn btn-ghost btn-sm" href="' + esc(d.loop_url) + '">查看 Loop 定义 →</a>' : '');
          showNotice('ok', '<strong>✅ 已保存为编排记录（' + esc(d.flow_id) + '）</strong>'
            + '<div class="text-sm text-muted" style="margin-top:4px">不会自动运行；要让它自己跑，请在「自动化流程」里确认创建并启用。</div>'
            + '<div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">' + links + '</div>');
        }).catch(function () { btn.disabled = false; showNotice('err', '保存请求失败'); });
      });
    });

    // 编排记录 → 自动化草稿：显式确认后落库（默认停用），并给出管理入口
    root.querySelectorAll('[data-icw-automation]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (!state.nodes || !state.nodes.length) { showNotice('err', '画布上还没有能力节点'); return; }
        var go = function () {
          btn.disabled = true;
          fetch('/api/intent-canvas.php?action=automation_draft', {
            method: 'POST', credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              _csrf_token: initData.csrf,
              confirm: 1,
              node_ids: state.nodes,
              configs: state.configs,
              trigger: 'form_submit'
            })
          }).then(function (r) { return r.json(); }).then(function (d) {
            btn.disabled = false;
            if (!d.ok) {
              if (d.error === 'unsupported_nodes') {
                showNotice('err', '这些节点是一次性管理动作，不能转成自动化：' + esc((d.unsupported || []).join('、')) + '。请用「保存为编排记录」逐步执行。');
              } else {
                showNotice('err', esc(d.error || '生成失败'));
              }
              return;
            }
            showNotice('ok', '<strong>✅ 已生成自动化草稿「' + esc(d.name || '') + '」（默认停用）</strong>'
              + '<div class="text-sm text-muted" style="margin-top:4px">触发器默认 form_submit，请在自动化流程里确认并按需修改后再启用。</div>'
              + '<div style="margin-top:8px"><a class="btn btn-ghost btn-sm" href="' + esc(d.manage_url || '/automation?tab=flows') + '">去自动化流程管理 →</a></div>');
          }).catch(function () { btn.disabled = false; showNotice('err', '生成请求失败'); });
        };
        if (window.ofConfirm) {
          window.ofConfirm({
            title: '生成自动化草稿',
            message: '会把这条能力链转成一条自动化流程（默认停用，触发器默认 form_submit），确认后可在自动化流程里调整并启用。',
            okText: '确认生成'
          }).then(function (ok) { if (ok) go(); });
        } else if (window.confirm('确认生成自动化草稿（默认停用）？')) {
          go();
        }
      });
    });

    render();
  };

  window.ofAgentOpen = function (opts) {
    opts = opts || {};
    var root = document.querySelector('.icw-shell');
    if (!root) return false;
    if (root.__ofIcw && root.__ofIcw.open) return root.__ofIcw.open(opts);
    var input = root.querySelector('[data-icw-input]');
    if (input && opts.intent) input.value = String(opts.intent);
    root.setAttribute('data-expanded', '1');
    var ws = root.querySelector('[data-icw-workspace]');
    if (ws) ws.hidden = false;
    var tb = root.querySelector('[data-icw-toggle]');
    if (tb) {
      tb.setAttribute('aria-expanded', 'true');
      tb.textContent = '收起 ▴';
    }
    if (input) { try { input.focus(); } catch (e) {} }
    try { if (root.scrollIntoView) root.scrollIntoView({ block: 'nearest' }); } catch (e) {}
    return !!input;
  };

  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('[data-of-agent-open]') : null;
    if (!btn) return;
    e.preventDefault();
    window.ofAgentOpen({ intent: btn.getAttribute('data-agent-intent') || '' });
  });

  document.addEventListener('keydown', function (e) {
    if (!(e.metaKey || e.ctrlKey) || e.shiftKey || e.altKey) return;
    if ((e.key || '').toLowerCase() !== 'j') return;
    var input = $('.icw-shell [data-icw-input]');
    if (!input) return;
    e.preventDefault();
    try { input.focus(); if (input.select) input.select(); } catch (err) {}
  });

  (function initAgentWidgets() {
    $$('script[data-icw-init]').forEach(function (sc) {
      var id = sc.getAttribute('data-icw-init');
      if (!id) return;
      var data = {};
      try { data = JSON.parse(sc.textContent || '{}'); } catch (e) { return; }
      window.__ofInitIntentCanvas(id, data);
    });
  })();

  /* ── 4b. 复制按钮通用委托（[data-of-copy-target] 指向 input / textarea 或文本元素）── */
  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('[data-of-copy-target]') : null;
    if (!btn) return;
    var targetId = btn.getAttribute('data-of-copy-target') || '';
    var target = targetId ? document.getElementById(targetId) : null;
    var text = target ? (typeof target.value === 'string' ? target.value : (target.textContent || '')) : (btn.getAttribute('data-of-copy-text') || '');
    if (!text) return;
    e.preventDefault();
    var done = function () {
      if (btn._ofCopyTimer) clearTimeout(btn._ofCopyTimer);
      if (!btn.getAttribute('data-of-copy-label')) btn.setAttribute('data-of-copy-label', btn.textContent || '复制');
      btn.textContent = '✓ 已复制';
      btn._ofCopyTimer = setTimeout(function () { btn.textContent = btn.getAttribute('data-of-copy-label') || '复制'; }, 1500);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done).catch(function () {});
    } else {
      var ta = document.createElement('textarea');
      ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta); ta.select();
      try { document.execCommand('copy'); done(); } catch (err) {}
      ta.remove();
    }
  });

  /* ── 5. emoji → 线框 svg（只替换按钮 / 链接 / 标题 / 标签 / 侧栏里的已知图标）── */
  (function icons() {
    var P = {
      '🗑': '<path d="M3 6h18M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2M6 6l1 14a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1l1-14"/>',
      '✏️': '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5Z"/>', '✏': '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5Z"/>',
      '👁': '<path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>', '👁️': '<path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
      '📤': '<path d="M12 16V4m0 0-4 4m4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>', '📥': '<path d="M12 4v12m0 0-4-4m4 4 4-4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
      '📋': '<rect x="8" y="3" width="8" height="4" rx="1"/><path d="M16 5h2a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h2M9 12h6M9 16h6"/>',
      '📌': '<path d="M12 17v5M8 7h8l-1 6h3l-1 4H7l-1-4h3L8 7Z"/><path d="M9 3h6v4H9z"/>', '📦': '<path d="M21 8 12 3 3 8l9 5 9-5Z"/><path d="M3 8v8l9 5 9-5V8M12 13v8"/>',
      '📣': '<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1Z"/><path d="M15 9a3 3 0 0 1 0 6M18 6a7 7 0 0 1 0 12"/>', '💬': '<path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H5l-2 2V11.5a8.5 8.5 0 0 1 17 0Z"/>',
      '🌐': '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>', '🧩': '<path d="M10 4a2 2 0 0 1 4 0v1h3a1 1 0 0 1 1 1v3h1a2 2 0 0 1 0 4h-1v3a1 1 0 0 1-1 1h-3v1a2 2 0 0 1-4 0v-1H6a1 1 0 0 1-1-1v-3H4a2 2 0 0 1 0-4h1V6a1 1 0 0 1 1-1h3V4Z"/>',
      '🔍': '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.4-3.4"/>', '⚡': '<path d="M13 3 5 14h6l-1 7 8-11h-6l1-7Z"/>', '📊': '<path d="M3 3v18h18"/><rect x="7" y="10" width="3" height="7"/><rect x="12" y="6" width="3" height="11"/><rect x="17" y="13" width="3" height="4"/>',
      '🎨': '<path d="M12 3a9 9 0 1 0 0 18c1.5 0 2-1 1.5-2s0-2 1.5-2H17a4 4 0 0 0 4-4c0-5-4-10-9-10Z"/><circle cx="8" cy="10" r="1" fill="currentColor"/><circle cx="12" cy="7.5" r="1" fill="currentColor"/><circle cx="16" cy="10" r="1" fill="currentColor"/>',
      '🔥': '<path d="M12 22c4 0 7-3 7-7 0-3-2-5-3-7-1 2-2 3-3 3 0-3-1-6-3-8-1 3-5 6-5 12 0 4 3 7 7 7Z"/>', '🚨': '<path d="M4 20h16M6 20v-6a6 6 0 0 1 12 0v6M12 3v2M4.5 8 6 9.5M19.5 8 18 9.5"/>',
      '🛡': '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6l-8-3Z"/>', '🛡️': '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6l-8-3Z"/>', '🎬': '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M10 9.5v5l4.5-2.5L10 9.5Z" fill="currentColor" stroke="none"/>',
      '📮': '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>', '🎯': '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.5" fill="currentColor"/>',
      '💰': '<circle cx="12" cy="12" r="9"/><path d="M12 7v10M9.5 9.5c0-1 1-1.5 2.5-1.5s2.5.6 2.5 1.5-1 1.5-2.5 1.5-2.5.6-2.5 1.5 1 1.5 2.5 1.5 2.5-.5 2.5-1.5"/>', '🏢': '<path d="M3 21h18M5 21V5l7-2v18M12 21V9l7 2v10"/>',
      '🧠': '<path d="M9 3a3 3 0 0 0-3 3 3 3 0 0 0-2 3c0 1 .5 2 1 2.5A3 3 0 0 0 6 16a3 3 0 0 0 3 3h1V3H9ZM15 3a3 3 0 0 1 3 3 3 3 0 0 1 2 3c0 1-.5 2-1 2.5A3 3 0 0 1 18 16a3 3 0 0 1-3 3h-1V3h1Z"/>', '🛤': '<path d="M6 3v18M18 3v18M6 7h12M6 12h12M6 17h12"/>',
      '📚': '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20V3H6.5A2.5 2.5 0 0 0 4 5.5v14Z"/><path d="M4 19.5A2.5 2.5 0 0 0 6.5 22H20v-4"/>', '🧑‍💻': '<path d="m8 9-3 3 3 3M13 15h4"/><path d="M7 4h13a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H7a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z"/>',
      '🎟': '<path d="M3 9a2 2 0 0 0 0 6v3a1 1 0 0 0 1 1h16a1 1 0 0 0 1-1v-3a2 2 0 0 0 0-6V6a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v3ZM13 5v14"/>', '↩️': '<path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-2"/>', '↩': '<path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-2"/>',
      '⬅': '<path d="M19 12H5m6-6-6 6 6 6"/>', '➡': '<path d="M5 12h14m-6-6 6 6-6 6"/>', '🧭': '<circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2 5-5 2 2-5 5-2Z"/>',
      '✅': '<circle cx="12" cy="12" r="9"/><path d="m8.5 12 2.5 2.5 4.5-5"/>', '❌': '<circle cx="12" cy="12" r="9"/><path d="M9 9l6 6M15 9l-6 6"/>', '⚠️': '<path d="M12 3 2 21h20L12 3Z"/><path d="M12 10v5M12 18h.01"/>', '⚠': '<path d="M12 3 2 21h20L12 3Z"/><path d="M12 10v5M12 18h.01"/>',
      '☀️': '<circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2 12h2m16 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>', '🌙': '<path d="M12 3a9 9 0 1 0 9 9c0-.46-.04-.92-.1-1.36a5.4 5.4 0 0 1-7.54-7.54C12.92 3.04 12.46 3 12 3Z"/>',
      '🔔': '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/>', '🔑': '<circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 8.2-8.2M15 7l3 3M18 4l2 2"/>', '🎉': '<path d="m4 20 8-8M9 4l.5 3.5L13 8l-3.5.5L9 12l-.5-3.5L5 8l3.5-.5L9 4ZM16 6l.4 2.6L19 9l-2.6.4L16 12l-.4-2.6L13 9l2.6-.4L16 6Z"/>',
      '✨': '<path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8L12 3Z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8L19 15Z"/>', '🚀': '<path d="M4.5 16.5c-1.5 1.3-2 5-2 5s3.7-.5 5-2c.7-.8.7-2 0-2.8-.8-.7-2-.7-3 0Z"/><path d="M12 15l-3-3c2-5.5 5-9 9-9s3 6-1 11l-5 1Z"/>',
      '🤖': '<rect x="4" y="8" width="16" height="12" rx="3"/><path d="M12 4v4M8 13h.01M16 13h.01M9 17h6"/>', '📝': '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9l-6-6Z"/><path d="M14 3v6h6M8 13h8M8 17h5"/>', '📄': '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9l-6-6Z"/><path d="M14 3v6h6"/>',
      '⚙️': '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/>', '⚙': '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/>',
      '🔗': '<path d="M10 14a3.5 3.5 0 0 0 5 0l3-3a3.5 3.5 0 0 0-5-5l-1 1"/><path d="M14 10a3.5 3.5 0 0 0-5 0l-3 3a3.5 3.5 0 0 0 5 5l1-1"/>', '📈': '<path d="M3 17l6-6 4 4 8-8"/><path d="M14 7h7v7"/>', '👤': '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>', '👥': '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4a3.5 3.5 0 0 1 0 7M21.5 20a6.5 6.5 0 0 0-5-6.3"/>',
      '🎓': '<path d="m2 9 10-5 10 5-10 5L2 9Z"/><path d="M6 11.5V16c0 1.5 2.7 3 6 3s6-1.5 6-3v-4.5"/><path d="M22 9v5"/>', '💡': '<path d="M12 3a6 6 0 0 0-4 10.5V16h8v-2.5A6 6 0 0 0 12 3ZM10 20h4"/>', '🕐': '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/>', '📅': '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>'
    };
    var keys = Object.keys(P).sort(function (a, b) { return b.length - a.length; });
    var re = new RegExp('(' + keys.map(function (k) { return k.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }).join('|') + ')', 'g');
    var reTest = new RegExp(re.source);
    var scope = $$('.main, #chrome, .sidebar, .of-savebar');
    var sel = 'button, a, th, h1, h2, h3, h4, label, .tag, .badge, .pill, .st, .kpi .k-label, .v-sub, summary, .tab, .subtab';
    scope.forEach(function (root) {
      $$(sel, root).forEach(function (el) {
        if (el.closest('pre,code,textarea,script,style') || el.dataset.ofIcons) return;
        var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, null), nodes = [], n;
        while ((n = walker.nextNode())) if (reTest.test(n.nodeValue)) nodes.push(n);
        nodes.forEach(function (tn) {
          var frag = document.createDocumentFragment(), parts = tn.nodeValue.split(re);
          parts.forEach(function (pt) {
            if (P[pt]) { var s = document.createElement('span'); s.className = 'of-ic'; s.setAttribute('aria-hidden', 'true'); s.innerHTML = SVG(P[pt]); frag.appendChild(s); }
            else if (pt) frag.appendChild(document.createTextNode(pt));
          });
          tn.parentNode.replaceChild(frag, tn);
        });
        el.dataset.ofIcons = '1';
      });
    });
  })();
})();
/* ── 6. 统一拖拽外壳（OfDrag）──
 * 只管交互：拖拽源 / 落点高亮 / 键盘可达 / 提交与失败回滚；业务落点由页面提供。
 * 页面不调用 OfDrag.create() 就完全不影响其它后台页（192 个页面零影响）。
 * 约定：
 *   opts.itemSelector   条目选择器
 *   opts.handleSelector 可选：只有手柄能拖（MFlow / WebsFlow 范式）
 *   opts.ignoreSelector 可选：命中就不接管（留给页面自己的交互，例如日历的 resize 手柄）
 *   opts.targetSelector / opts.targetsFor(item)  落点选择器
 *   opts.canDrag(item)  可选：是否允许拖
 *   opts.onDrop(item, target)  业务提交；返回 Promise 时，false / reject 会触发回滚与提示
 *   opts.onRollback(item, target) 可选：回滚（页面已自行回滚时不必给）
 *   opts.draggingClass / opts.overClass 可选：复用页面已有样式类（不新增 class）
 *   opts.label(item) / opts.targetLabel(target) 可选：无障碍读法
 */
(function () {
  if (window.OfDrag) return;
  var doc = document;
  function all(sel, root) { return Array.prototype.slice.call((root || doc).querySelectorAll(sel)); }
  function isThenable(v) { return !!v && typeof v.then === 'function'; }

  function OfDrag(opts) {
    this.o = opts || {};
    this.dragItem = null;
    this.kbItem = null;
    this.kbTargets = [];
    this.kbIndex = -1;
    this.overEl = null;
    this._live = null;
    this._bind();
    this._prepare();
    this._watch();
  }

  OfDrag.prototype._items = function () { return all(this.o.itemSelector || '[data-of-drag-item]'); };
  OfDrag.prototype._targetsFor = function (item) {
    return typeof this.o.targetsFor === 'function' ? this.o.targetsFor(item) : (this.o.targetSelector || '');
  };
  OfDrag.prototype._handleOf = function (item) {
    if (!this.o.handleSelector) return item;
    return item.querySelector(this.o.handleSelector) || item;
  };
  OfDrag.prototype._canDrag = function (item) {
    return typeof this.o.canDrag === 'function' ? !!this.o.canDrag(item) : true;
  };
  OfDrag.prototype._label = function (item) {
    if (typeof this.o.label === 'function') return String(this.o.label(item) || '');
    return (item.getAttribute('data-card-title') || item.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 40);
  };
  OfDrag.prototype._targetLabel = function (target) {
    if (typeof this.o.targetLabel === 'function') return String(this.o.targetLabel(target) || '');
    return (target.getAttribute('data-date') || target.getAttribute('data-stage-label') || target.textContent || '')
      .replace(/\s+/g, ' ').trim().slice(0, 24);
  };
  OfDrag.prototype._markDragging = function (item, on) {
    if (!item) return;
    if (this.o.draggingClass) item.classList.toggle(this.o.draggingClass, !!on);
    else item.style.opacity = on ? '0.6' : '';
  };
  OfDrag.prototype._setOver = function (el) {
    if (this.overEl === el) return;
    if (this.overEl) {
      if (this.o.overClass) this.overEl.classList.remove(this.o.overClass);
      else { this.overEl.style.outline = ''; this.overEl.style.outlineOffset = ''; }
    }
    this.overEl = el || null;
    if (this.overEl) {
      if (this.o.overClass) this.overEl.classList.add(this.o.overClass);
      else { this.overEl.style.outline = '2px dashed var(--accent)'; this.overEl.style.outlineOffset = '-2px'; }
    }
  };
  OfDrag.prototype._say = function (msg) {
    if (!this._live) {
      var d = doc.createElement('div');
      d.setAttribute('aria-live', 'polite');
      d.setAttribute('role', 'status');
      d.style.cssText = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap';
      doc.body.appendChild(d);
      this._live = d;
    }
    this._live.textContent = msg;
  };

  /* 条目被重新渲染后自动补齐可聚焦属性（不新增 class） */
  OfDrag.prototype._prepare = function () {
    var self = this;
    this._items().forEach(function (item) {
      var h = self._handleOf(item);
      if (!h.hasAttribute('tabindex')) h.setAttribute('tabindex', '0');
      if (!h.hasAttribute('role')) h.setAttribute('role', 'button');
      if (!h.getAttribute('aria-label')) h.setAttribute('aria-label', '拖拽：' + self._label(item));
      if (!item.hasAttribute('draggable')) item.setAttribute('draggable', 'true');
    });
  };
  OfDrag.prototype.refresh = function () { this._prepare(); return this; };
  OfDrag.prototype._watch = function () {
    if (!window.MutationObserver || !doc.body) return;
    var self = this, timer = null;
    var mo = new MutationObserver(function () {
      if (timer) return;
      timer = setTimeout(function () { timer = null; self._prepare(); }, 60);
    });
    mo.observe(doc.body, { childList: true, subtree: true });
  };

  OfDrag.prototype._bind = function () {
    var self = this;
    doc.addEventListener('dragstart', function (e) { self._onDragStart(e); });
    doc.addEventListener('dragover', function (e) { self._onDragOver(e); });
    doc.addEventListener('drop', function (e) { self._onDrop(e); });
    doc.addEventListener('dragend', function () { self._cleanup(); });
    doc.addEventListener('keydown', function (e) { self._onKey(e); });
  };

  OfDrag.prototype._onDragStart = function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var item = t.closest(this.o.itemSelector || '[data-of-drag-item]');
    if (!item) return;
    if (this.o.ignoreSelector && t.closest(this.o.ignoreSelector)) return;
    if (this.o.handleSelector && !t.closest(this.o.handleSelector)) return;
    if (!this._canDrag(item)) { e.preventDefault(); return; }
    this.dragItem = item;
    this._markDragging(item, true);
    if (e.dataTransfer) {
      e.dataTransfer.effectAllowed = 'move';
      try { e.dataTransfer.setData('text/plain', this._label(item)); } catch (err) {}
    }
  };
  OfDrag.prototype._onDragOver = function (e) {
    if (!this.dragItem) return;
    var t = e.target;
    if (!t || !t.closest) return;
    var sel = this._targetsFor(this.dragItem);
    var target = sel ? t.closest(sel) : null;
    if (!target) { this._setOver(null); return; }
    e.preventDefault();
    if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
    this._setOver(target);
  };
  OfDrag.prototype._onDrop = function (e) {
    if (!this.dragItem) return;
    var item = this.dragItem;
    var t = e.target;
    var sel = this._targetsFor(item);
    var target = (t && t.closest && sel) ? t.closest(sel) : null;
    this._setOver(null);
    this._markDragging(item, false);
    this.dragItem = null;
    if (!target) return;
    e.preventDefault();
    this._commit(item, target);
  };
  OfDrag.prototype._cleanup = function () {
    if (this.dragItem) this._markDragging(this.dragItem, false);
    this.dragItem = null;
    this._setOver(null);
  };

  OfDrag.prototype._commit = function (item, target) {
    var self = this, res;
    try { res = this.o.onDrop ? this.o.onDrop(item, target) : null; }
    catch (err) { this._fail(item, target); return; }
    if (!isThenable(res)) return;   // 页面自己负责回滚
    res.then(function (ok) { if (ok === false) self._fail(item, target); })
       .catch(function () { self._fail(item, target); });
  };
  OfDrag.prototype._fail = function (item, target) {
    if (typeof this.o.onRollback === 'function') { try { this.o.onRollback(item, target); } catch (e) {} }
    if (!this.o.silent && window.ofAlert) window.ofAlert(this.o.failMessage || '操作未生效，已恢复原状', 'error');
  };

  /* 键盘：Enter/空格 拾起 → 方向键选落点 → Enter 确认 → Esc 取消 */
  OfDrag.prototype._onKey = function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var key = e.key;
    if (key === 'Escape') { if (this.kbItem) { e.preventDefault(); this._kbCancel(); } return; }
    var item = t.closest(this.o.itemSelector || '[data-of-drag-item]');
    if (!item) return;
    if (this.o.ignoreSelector && t.closest(this.o.ignoreSelector)) return;
    if (this.o.handleSelector && !t.closest(this.o.handleSelector)) return;
    if (key === 'Enter' || key === ' ' || key === 'Spacebar') {
      e.preventDefault();
      if (!this.kbItem) { this._kbPick(item); return; }
      if (this.kbItem === item) this._kbDrop();
      return;
    }
    if (!this.kbItem) return;
    if (key === 'ArrowRight' || key === 'ArrowDown') { e.preventDefault(); this._kbMove(1); }
    else if (key === 'ArrowLeft' || key === 'ArrowUp') { e.preventDefault(); this._kbMove(-1); }
  };
  OfDrag.prototype._kbPick = function (item) {
    if (!this._canDrag(item)) { this._say('当前不可拖拽'); return; }
    this.kbItem = item;
    this.kbTargets = all(this._targetsFor(item));
    this.kbIndex = this.kbTargets.length ? 0 : -1;
    this._markDragging(item, true);
    this._setOver(this.kbTargets[0] || null);
    this._say('已拾起「' + this._label(item) + '」，方向键选择位置，回车确认，Esc 取消');
  };
  OfDrag.prototype._kbMove = function (dir) {
    if (!this.kbTargets.length) { this._say('没有可用落点'); return; }
    this.kbIndex = (this.kbIndex + dir + this.kbTargets.length) % this.kbTargets.length;
    var target = this.kbTargets[this.kbIndex];
    this._setOver(target);
    this._say('移动到「' + this._targetLabel(target) + '」，回车确认');
  };
  OfDrag.prototype._kbDrop = function () {
    var item = this.kbItem, target = this.kbTargets[this.kbIndex] || null;
    this._kbCleanup();
    if (!item || !target) { this._say('没有可用落点，已取消'); return; }
    this._commit(item, target);
  };
  OfDrag.prototype._kbCancel = function () { this._kbCleanup(); this._say('已取消'); };
  OfDrag.prototype._kbCleanup = function () {
    if (this.kbItem) this._markDragging(this.kbItem, false);
    this.kbItem = null;
    this.kbTargets = [];
    this.kbIndex = -1;
    this._setOver(null);
  };

  window.OfDrag = {
    create: function (opts) { return new OfDrag(opts); },
    version: '1'
  };
})();
