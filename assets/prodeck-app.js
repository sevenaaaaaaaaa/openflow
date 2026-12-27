/* ProDeck（Project Deck）前台协作壳 + 可交互动态项目引擎（原生 ES6，零构建链）
 * 1. ProDeckShell：顶部轻量协作栏 + 右侧评论/批注抽屉 + 版本切换 + 准实时同步提示
 * 2. ProDeckDynamic：8 种块渲染（kpi/text/table/chart/filter/checklist/form/board）+ 前台直接协作编辑
 */
(function (global) {
  'use strict';

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function inlineMd(s) {
    return esc(s)
      .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
      .replace(/`([^`]+)`/g, '<code>$1</code>');
  }

  function renderMd(md) {
    var lines = String(md || '').split(/\r?\n/);
    var out = [], inList = false;
    for (var i = 0; i < lines.length; i++) {
      var line = lines[i];
      if (/^\s*[-*]\s+/.test(line)) {
        if (!inList) { out.push('<ul>'); inList = true; }
        out.push('<li>' + inlineMd(line.replace(/^\s*[-*]\s+/, '')) + '</li>');
        continue;
      }
      if (inList) { out.push('</ul>'); inList = false; }
      if (/^###\s+/.test(line)) out.push('<h4>' + inlineMd(line.replace(/^###\s+/, '')) + '</h4>');
      else if (/^##\s+/.test(line)) out.push('<h3>' + inlineMd(line.replace(/^##\s+/, '')) + '</h3>');
      else if (/^#\s+/.test(line)) out.push('<h2>' + inlineMd(line.replace(/^#\s+/, '')) + '</h2>');
      else if (line.trim()) out.push('<p>' + inlineMd(line) + '</p>');
    }
    if (inList) out.push('</ul>');
    return out.join('\n');
  }

  function fmtNum(v) {
    return (typeof v === 'number' && isFinite(v)) ? v.toLocaleString('zh-CN') : esc(v);
  }

  function roleRank(role) {
    return { owner: 4, editor: 3, commenter: 2, viewer: 1 }[role] || 0;
  }

  function isAll(v) {
    return !v || v === '全部' || String(v).toLowerCase() === 'all';
  }

  function matchItem(item, filters) {
    var keys = Object.keys(filters);
    for (var i = 0; i < keys.length; i++) {
      var k = keys[i], fv = filters[k];
      if (isAll(fv)) continue;
      if (item && typeof item === 'object') {
        if (k in item && String(item[k]) !== String(fv)) return false;
        if (!(k in item) && 'label' in item && String(item.label) !== String(fv)) return false;
      }
    }
    return true;
  }

  function matchRow(row, cols, filters) {
    var keys = Object.keys(filters);
    for (var i = 0; i < keys.length; i++) {
      var k = keys[i], fv = filters[k];
      if (isAll(fv)) continue;
      var idx = -1;
      for (var c = 0; c < cols.length; c++) {
        if (String(cols[c]).toLowerCase() === String(k).toLowerCase()) { idx = c; break; }
      }
      if (idx >= 0) { if (String(row[idx]) !== String(fv)) return false; }
      else if (row.length > 0 && String(row[0]) !== String(fv)) return false;
    }
    return true;
  }

  function createProDeck(boot) {
    var cfg = boot || {};
    var slug = cfg.slug;
    var token = cfg.token || '';
    var role = (cfg.me && cfg.me.role) || 'viewer';
    var actor = (cfg.me && cfg.me.actor) || '访客';
    var rank = roleRank(role);
    var version = cfg.version || 0;
    var state = cfg.state || null;
    var comments = cfg.comments || [];
    var records = cfg.records || [];
    var collaborators = cfg.collaborators || [];
    var editMode = false;
    var commentFilter = 'open';
    var filters = {};

    function apiUrl(action) {
      var qs = 'action=' + encodeURIComponent(action) + '&slug=' + encodeURIComponent(slug);
      if (token) qs += '&t=' + encodeURIComponent(token);
      return '/api/prodeck?' + qs;
    }

    async function apiPost(action, body) {
      var r = await fetch(apiUrl(action), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body || {})
      });
      var j = await r.json();
      if (!r.ok || !j.ok) throw new Error(j.error || ('请求失败 ' + r.status));
      return j;
    }

    function toast(msg, isErr) {
      var el = document.getElementById('pdToast');
      if (!el) return;
      el.textContent = msg;
      el.className = 'pd-toast show' + (isErr ? ' err' : '');
      clearTimeout(el._t);
      el._t = setTimeout(function () { el.className = 'pd-toast'; }, 3200);
    }

    // ── 评论抽屉渲染 ──
    function renderComments() {
      var list = document.getElementById('pdCommentList');
      var badge = document.getElementById('pdOpenCount');
      var openCount = comments.filter(function (c) { return c.status !== 'resolved'; }).length;
      if (badge) {
        badge.textContent = openCount > 0 ? String(openCount) : '';
        badge.hidden = openCount === 0;
      }
      if (!list) return;
      var shown = comments.filter(function (c) {
        if (commentFilter === 'all') return true;
        return commentFilter === 'resolved' ? c.status === 'resolved' : c.status !== 'resolved';
      });
      if (!shown.length) {
        list.innerHTML = '<div class="pd-empty">暂无' + (commentFilter === 'resolved' ? '已解决' : '待处理') + '评论</div>';
        return;
      }
      list.innerHTML = shown.map(function (c) {
        var resolved = c.status === 'resolved';
        var btn = rank >= 2
          ? '<button type="button" class="pd-link-btn" data-resolve-id="' + c.id + '">' + (resolved ? '重新打开' : '标记已解决') + '</button>'
          : '';
        return '<div class="pd-cmt' + (resolved ? ' resolved' : '') + '">' +
          '<div class="pd-cmt-head"><b>' + esc(c.author) + '</b>' +
            (c.anchor ? '<span class="pd-tag">' + esc(c.anchor) + '</span>' : '') +
            '<span class="pd-cmt-time">' + esc((c.created_at || '').slice(5, 16)) + '</span></div>' +
          '<div class="pd-cmt-body">' + esc(c.body) + '</div>' +
          '<div class="pd-cmt-foot">' +
            (resolved ? '<span class="pd-cmt-res">✓ ' + esc(c.resolved_by || '') + ' 已解决</span>' : '<span>v' + (c.version || 0) + '</span>') +
            btn +
          '</div></div>';
      }).join('');

      list.querySelectorAll('[data-resolve-id]').forEach(function (b) {
        b.addEventListener('click', async function () {
          try {
            await apiPost('comment_resolve', { comment_id: Number(b.getAttribute('data-resolve-id')) });
            await syncNow(true);
            toast('已更新评论状态');
          } catch (e) { toast(e.message, true); }
        });
      });
    }

    function renderCollaborators() {
      var box = document.getElementById('pdCollabList');
      if (!box) return;
      if (!collaborators.length) {
        box.innerHTML = '<span class="pd-muted">当前仅创建者</span>';
        return;
      }
      box.innerHTML = collaborators.map(function (c) {
        return '<span class="pd-pill">' + esc(c.display_name || c.identity) + ' <em>' + esc(c.role) + '</em></span>';
      }).join('');
    }

    // ── 动态协作项目渲染（8 种块 + 前台交互 + 前台编辑模式）──
    function renderDynamic() {
      var root = document.getElementById('pdDynamicRoot');
      if (!root || !state) return;

      var blocks = Array.isArray(state.blocks) ? state.blocks : [];
      blocks.forEach(function (b) {
        if (b.type === 'filter' && b.key && !(b.key in filters) && Array.isArray(b.options) && b.options.length) {
          filters[b.key] = b.options[0];
        }
      });

      var parts = [];
      parts.push(
        '<div class="pd-dyn-head">' +
          '<div>' +
            (editMode
              ? '<input class="pd-title-input" id="pdEditTitle" value="' + esc(state.title || '') + '">'
              : '<h1 class="pd-dyn-title">' + esc(state.title || cfg.name) + '</h1>') +
            '<div class="pd-dyn-sub">v' + version + ' · 更新于 ' + esc(state.updated || '') + ' · 你的角色：<b>' + esc(role) + '</b></div>' +
          '</div>' +
          (editMode
            ? '<div class="pd-edit-bar">' +
                '<button type="button" class="pd-btn primary" id="pdSaveAllBtn">保存新版本</button>' +
                '<button type="button" class="pd-btn" id="pdCancelEditBtn">退出编辑</button>' +
              '</div>'
            : '') +
        '</div>'
      );

      // 筛选栏
      var fbs = blocks.filter(function (b) { return b.type === 'filter'; });
      if (fbs.length) {
        parts.push('<div class="pd-filters">');
        fbs.forEach(function (fb) {
          var cur = filters[fb.key] || '';
          parts.push('<div class="pd-filter-group"><span class="pd-filter-key">' + esc(fb.label || fb.key) + '</span>');
          (fb.options || []).forEach(function (opt) {
            parts.push('<button type="button" class="pd-chip' + (cur === opt ? ' on' : '') +
              '" data-fkey="' + esc(fb.key) + '" data-fval="' + esc(opt) + '">' + esc(opt) + '</button>');
          });
          parts.push('</div>');
        });
        parts.push('</div>');
      }

      // 逐块渲染
      var kpiBuf = [];
      function flushKpis() {
        if (!kpiBuf.length) return;
        parts.push('<div class="pd-kpi-grid">' + kpiBuf.join('') + '</div>');
        kpiBuf = [];
      }

      blocks.forEach(function (b, idx) {
        var ctrl = editMode
          ? '<div class="pd-blk-ctrl"><span>#' + (idx + 1) + ' ' + esc(b.type) + '</span>' +
              '<button type="button" class="pd-link-btn" data-edit-blk="' + idx + '">编辑JSON</button>' +
              '<button type="button" class="pd-link-btn err" data-del-blk="' + idx + '">删除</button></div>'
          : '';

        if (b.type === 'filter' && !editMode) return;
        if (b.type === 'kpi' && !editMode) {
          var delta = '';
          if (typeof b.delta === 'number' && isFinite(b.delta)) {
            var cls = b.delta > 0 ? 'up' : (b.delta < 0 ? 'down' : 'flat');
            delta = '<div class="pd-kpi-delta ' + cls + '">' + (b.delta > 0 ? '+' : '') + b.delta + '%</div>';
          }
          kpiBuf.push('<div class="pd-card pd-kpi"><div class="pd-kpi-label">' + esc(b.label) +
            '</div><div class="pd-kpi-val">' + fmtNum(b.value) + '</div>' + delta + '</div>');
          return;
        }
        flushKpis();

        if (b.type === 'kpi') {
          parts.push('<div class="pd-card">' + ctrl +
            '<div class="pd-inline-row"><input class="pd-in" data-kpi-l="' + idx + '" value="' + esc(b.label) + '" placeholder="指标名">' +
            '<input class="pd-in" data-kpi-v="' + idx + '" value="' + esc(b.value) + '" placeholder="数值">' +
            '<input class="pd-in" data-kpi-d="' + idx + '" value="' + (b.delta != null ? esc(b.delta) : '') + '" placeholder="环比%"></div></div>');
        } else if (b.type === 'text') {
          parts.push('<div class="pd-card pd-text">' + ctrl +
            (editMode
              ? '<textarea class="pd-ta" rows="4" data-txt-md="' + idx + '">' + esc(b.md || '') + '</textarea>'
              : renderMd(b.md)) +
          '</div>');
        } else if (b.type === 'table') {
          var cols = b.columns || [];
          var rows = (b.rows || []).filter(function (r) { return matchRow(r, cols, filters); });
          var th = '<thead><tr>' + cols.map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') + '</tr></thead>';
          var tb = rows.length
            ? '<tbody>' + rows.map(function (r) {
                return '<tr>' + r.map(function (cell) { return '<td>' + fmtNum(cell) + '</td>'; }).join('') + '</tr>';
              }).join('') + '</tbody>'
            : '<tbody><tr><td colspan="' + Math.max(1, cols.length) + '" class="pd-empty">无匹配数据</td></tr></tbody>';
          parts.push('<div class="pd-card">' + ctrl + (b.title ? '<div class="pd-blk-title">' + esc(b.title) + '</div>' : '') +
            '<table class="pd-table">' + th + tb + '</table></div>');
        } else if (b.type === 'chart') {
          var data = (b.data || []).filter(function (d) { return matchItem(d, filters); });
          var maxV = 1;
          data.forEach(function (d) { if ((Number(d.value) || 0) > maxV) maxV = Number(d.value); });
          var bars = !data.length ? '<div class="pd-empty">当前筛选条件下无数据</div>'
            : b.kind === 'columns'
            ? '<div class="pd-cols">' + data.map(function (d) {
                var cv = Number(d.value) || 0;
                return '<div class="pd-col" title="' + esc(d.label) + '：' + fmtNum(cv) + '"><i style="height:' +
                  Math.max(2, Math.round((cv / maxV) * 100)) + '%"></i><span>' + esc(d.label) + '</span></div>';
              }).join('') + '</div>'
            : data.map(function (d) {
                var val = Number(d.value) || 0;
                var pct = Math.max(2, Math.round((val / maxV) * 100));
                return '<div class="pd-bar-row"><span class="pd-bar-label">' + esc(d.label) + '</span>' +
                  '<div class="pd-bar-track"><div class="pd-bar-fill" style="width:' + pct + '%"></div></div>' +
                  '<span class="pd-bar-val">' + fmtNum(val) + '</span></div>';
              }).join('');
          parts.push('<div class="pd-card">' + ctrl + (b.title ? '<div class="pd-blk-title">' + esc(b.title) + '</div>' : '') + bars + '</div>');
        } else if (b.type === 'checklist') {
          var items = b.items || [];
          var doneN = items.filter(function (it) { return !!it.done; }).length;
          var listHtml = items.map(function (it, j) {
            var chk = it.done ? ' checked' : '';
            var dis = rank < 2 ? ' disabled' : '';
            var meta = it.done && it.done_by ? '<span class="pd-chk-meta">✓ ' + esc(it.done_by) + ' ' + esc(it.done_at || '') + '</span>' : '';
            return '<label class="pd-chk-item' + (it.done ? ' done' : '') + '">' +
              '<input type="checkbox" data-chk-b="' + idx + '" data-chk-i="' + j + '"' + chk + dis + '>' +
              '<span>' + esc(it.text) + '</span>' + meta + '</label>';
          }).join('');
          parts.push('<div class="pd-card">' + ctrl +
            '<div class="pd-blk-title">' + esc(b.title || '协作待办') + ' <span class="pd-muted">' + doneN + '/' + items.length + '</span></div>' +
            '<div class="pd-chk-list">' + listHtml + '</div></div>');
        } else if (b.type === 'board') {
          var bCols = b.columns || ['待办', '进行中', '已完成'];
          var bCards = b.cards || [];
          var colsHtml = bCols.map(function (colName, colPos) {
            var inCol = [];
            bCards.forEach(function (card, ci) {
              if (card.column === colName) inCol.push({ card: card, ci: ci });
            });
            var cardsHtml = inCol.map(function (entry) {
              var card = entry.card, ci = entry.ci;
              var moveBtns = '';
              if (rank >= 3) {
                if (colPos > 0) moveBtns += '<button type="button" class="pd-link-btn" data-bm-b="' + idx + '" data-bm-c="' + ci + '" data-bm-to="' + esc(bCols[colPos - 1]) + '">← ' + esc(bCols[colPos - 1]) + '</button>';
                if (colPos < bCols.length - 1) moveBtns += '<button type="button" class="pd-link-btn" data-bm-b="' + idx + '" data-bm-c="' + ci + '" data-bm-to="' + esc(bCols[colPos + 1]) + '">' + esc(bCols[colPos + 1]) + ' →</button>';
              }
              return '<div class="pd-bcard">' +
                '<div class="pd-bcard-t">' + esc(card.title) + '</div>' +
                '<div class="pd-bcard-m">' +
                  (card.tag ? '<span class="pd-tag">' + esc(card.tag) + '</span>' : '') +
                  (card.assignee ? '<span>' + esc(card.assignee) + '</span>' : '') +
                '</div>' +
                (moveBtns ? '<div class="pd-bcard-a">' + moveBtns + '</div>' : '') +
              '</div>';
            }).join('') || '<div class="pd-empty">暂无卡片</div>';

            var addHtml = rank >= 3
              ? '<div class="pd-bcol-add"><input class="pd-in" placeholder="+ 新增卡片…" data-badd-in="' + idx + ':' + esc(colName) + '">' +
                '<button type="button" class="pd-btn sm" data-badd-b="' + idx + '" data-badd-col="' + esc(colName) + '">添加</button></div>'
              : '';
            return '<div class="pd-bcol"><div class="pd-bcol-h">' + esc(colName) + ' <span>' + inCol.length + '</span></div>' + cardsHtml + addHtml + '</div>';
          }).join('');
          parts.push('<div class="pd-card">' + ctrl + '<div class="pd-blk-title">' + esc(b.title || '协作看板') + '</div>' +
            '<div class="pd-board">' + colsHtml + '</div></div>');
        } else if (b.type === 'form') {
          var bid = b.id || ('form_' + idx);
          var fieldsHtml = (b.fields || []).map(function (f) {
            var req = f.required ? ' required' : '';
            var inp = '';
            if (f.kind === 'textarea') {
              inp = '<textarea class="pd-ta" rows="3" name="' + esc(f.name) + '"' + req + '></textarea>';
            } else if (f.kind === 'select') {
              inp = '<select class="pd-in" name="' + esc(f.name) + '"' + req + '>' +
                (f.options || []).map(function (o) { return '<option value="' + esc(o) + '">' + esc(o) + '</option>'; }).join('') +
                '</select>';
            } else {
              inp = '<input class="pd-in" type="' + esc(f.kind || 'text') + '" name="' + esc(f.name) + '"' + req + '>';
            }
            return '<div class="pd-field"><label>' + esc(f.label || f.name) + (f.required ? ' *' : '') + '</label>' + inp + '</div>';
          }).join('');
          var subRecs = records.filter(function (r) { return r.block_id === bid; });
          var recsHtml = subRecs.length
            ? '<div class="pd-recs"><div class="pd-recs-h">最近提交（' + subRecs.length + ' 条）</div>' +
              subRecs.slice(0, 12).map(function (r) {
                var kvs = Object.keys(r.payload || {}).map(function (k) {
                  return '<span><b>' + esc(k) + ':</b> ' + esc(r.payload[k]) + '</span>';
                }).join(' · ');
                return '<div class="pd-rec-row"><div>' + kvs + '</div><div class="pd-muted">' + esc(r.author) + ' · ' + esc((r.created_at || '').slice(5, 16)) + '</div></div>';
              }).join('') + '</div>'
            : '';
          parts.push('<div class="pd-card">' + ctrl + '<div class="pd-blk-title">' + esc(b.title || '交互表单') + '</div>' +
            '<form class="pd-form" data-form-id="' + esc(bid) + '">' + fieldsHtml +
            '<button type="submit" class="pd-btn primary">' + esc(b.submit_label || '提交') + '</button></form>' + recsHtml + '</div>');
        }
      });
      flushKpis();

      if (editMode) {
        parts.push(
          '<div class="pd-card pd-add-bar"><span>添加模块：</span>' +
            '<button type="button" class="pd-btn sm" data-add-blk="kpi">+ KPI</button>' +
            '<button type="button" class="pd-btn sm" data-add-blk="text">+ 文本</button>' +
            '<button type="button" class="pd-btn sm" data-add-blk="checklist">+ 协作待办</button>' +
            '<button type="button" class="pd-btn sm" data-add-blk="board">+ 协作看板</button>' +
            '<button type="button" class="pd-btn sm" data-add-blk="form">+ 交互表单</button>' +
            '<button type="button" class="pd-btn sm" data-add-blk="table">+ 表格</button>' +
            '<button type="button" class="pd-btn sm" data-add-blk="chart">+ 图表</button>' +
            '<button type="button" class="pd-btn sm" data-add-blk="filter">+ 筛选器</button>' +
          '</div>'
        );
      }

      root.innerHTML = parts.join('\n');
      bindDynamicEvents(root);
    }

    function bindDynamicEvents(root) {
      root.querySelectorAll('.pd-chip').forEach(function (btn) {
        btn.addEventListener('click', function () {
          filters[btn.getAttribute('data-fkey')] = btn.getAttribute('data-fval');
          renderDynamic();
        });
      });

      // 待办勾选
      root.querySelectorAll('[data-chk-b]').forEach(function (cb) {
        cb.addEventListener('change', async function () {
          try {
            var res = await apiPost('checklist_toggle', {
              block_index: Number(cb.getAttribute('data-chk-b')),
              item_index: Number(cb.getAttribute('data-chk-i'))
            });
            version = res.version;
            state = res.state;
            renderDynamic();
            toast('待办状态已同步');
          } catch (e) { cb.checked = !cb.checked; toast(e.message, true); }
        });
      });

      // 看板移动
      root.querySelectorAll('[data-bm-b]').forEach(function (btn) {
        btn.addEventListener('click', async function () {
          try {
            var res = await apiPost('board_move', {
              block_index: Number(btn.getAttribute('data-bm-b')),
              card_index: Number(btn.getAttribute('data-bm-c')),
              to_column: btn.getAttribute('data-bm-to')
            });
            version = res.version;
            state = res.state;
            renderDynamic();
            toast('看板已更新');
          } catch (e) { toast(e.message, true); }
        });
      });

      // 看板新增卡片
      root.querySelectorAll('[data-badd-b]').forEach(function (btn) {
        btn.addEventListener('click', async function () {
          var bIdx = Number(btn.getAttribute('data-badd-b'));
          var col = btn.getAttribute('data-badd-col');
          var inp = root.querySelector('[data-badd-in="' + bIdx + ':' + col.replace(/"/g, '\\"') + '"]');
          var title = inp ? inp.value.trim() : '';
          if (!title) return;
          try {
            var res = await apiPost('board_add', { block_index: bIdx, column: col, title: title });
            version = res.version;
            state = res.state;
            renderDynamic();
            toast('已新增卡片');
          } catch (e) { toast(e.message, true); }
        });
      });

      // 交互表单提交
      root.querySelectorAll('.pd-form').forEach(function (form) {
        form.addEventListener('submit', async function (ev) {
          ev.preventDefault();
          var fd = new FormData(form);
          var payload = {};
          fd.forEach(function (v, k) { payload[k] = v; });
          try {
            await apiPost('form_submit', { block_id: form.getAttribute('data-form-id'), payload: payload });
            form.reset();
            await syncNow(true);
            toast('提交成功，已实时同步');
          } catch (e) { toast(e.message, true); }
        });
      });

      // 编辑模式事件
      if (!editMode) return;
      var tIn = document.getElementById('pdEditTitle');
      if (tIn) tIn.addEventListener('input', function () { state.title = tIn.value; });
      root.querySelectorAll('[data-txt-md]').forEach(function (ta) {
        ta.addEventListener('input', function () { state.blocks[Number(ta.getAttribute('data-txt-md'))].md = ta.value; });
      });
      root.querySelectorAll('[data-kpi-l]').forEach(function (el) {
        el.addEventListener('input', function () { state.blocks[Number(el.getAttribute('data-kpi-l'))].label = el.value; });
      });
      root.querySelectorAll('[data-kpi-v]').forEach(function (el) {
        el.addEventListener('input', function () {
          var n = Number(el.value);
          state.blocks[Number(el.getAttribute('data-kpi-v'))].value = (el.value !== '' && !isNaN(n)) ? n : el.value;
        });
      });
      root.querySelectorAll('[data-kpi-d]').forEach(function (el) {
        el.addEventListener('input', function () {
          var idx = Number(el.getAttribute('data-kpi-d'));
          if (el.value === '') state.blocks[idx].delta = null;
          else if (!isNaN(Number(el.value))) state.blocks[idx].delta = Number(el.value);
        });
      });
      root.querySelectorAll('[data-del-blk]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          state.blocks.splice(Number(btn.getAttribute('data-del-blk')), 1);
          renderDynamic();
        });
      });
      root.querySelectorAll('[data-edit-blk]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var idx = Number(btn.getAttribute('data-edit-blk'));
          var raw = prompt('编辑模块 JSON：', JSON.stringify(state.blocks[idx], null, 2));
          if (raw == null) return;
          try { state.blocks[idx] = JSON.parse(raw); renderDynamic(); }
          catch (e) { toast('JSON 格式错误', true); }
        });
      });
      root.querySelectorAll('[data-add-blk]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var t = btn.getAttribute('data-add-blk');
          var tpl = {
            kpi: { type: 'kpi', label: '新指标', value: 100, delta: 0 },
            text: { type: 'text', md: '在这里编写协作说明…' },
            checklist: { type: 'checklist', id: 'chk_' + Date.now(), title: '待办清单', items: [{ id: 'i1', text: '第一项待办', done: false }] },
            board: { type: 'board', id: 'brd_' + Date.now(), title: '协作看板', columns: ['待办', '进行中', '已完成'], cards: [{ id: 'c1', title: '新任务', column: '待办' }] },
            form: { type: 'form', id: 'frm_' + Date.now(), title: '信息收集', submit_label: '提交', fields: [{ name: 'name', label: '姓名', kind: 'text', required: true }, { name: 'note', label: '内容', kind: 'textarea', required: true }] },
            table: { type: 'table', title: '数据表', columns: ['项目', '数值'], rows: [['示例', 100]] },
            chart: { type: 'chart', title: '柱状图', kind: 'bars', data: [{ label: '示例', value: 100 }] },
            filter: { type: 'filter', key: 'channel', options: ['全部', 'Direct'] }
          }[t];
          if (tpl) { state.blocks.push(tpl); renderDynamic(); }
        });
      });

      var saveBtn = document.getElementById('pdSaveAllBtn');
      if (saveBtn) saveBtn.addEventListener('click', async function () {
        try {
          var res = await apiPost('state_save', { state: state, expected_version: version, note: actor + ' 在线编辑' });
          version = res.version;
          state = res.state;
          editMode = false;
          updateEditBtn();
          renderDynamic();
          toast('已保存为 v' + version);
        } catch (e) { toast(e.message, true); }
      });
      var cancelBtn = document.getElementById('pdCancelEditBtn');
      if (cancelBtn) cancelBtn.addEventListener('click', function () {
        editMode = false;
        updateEditBtn();
        syncNow(true);
      });
    }

    function updateEditBtn() {
      var eb = document.getElementById('pdEditToggle');
      if (eb) eb.textContent = editMode ? '退出编辑' : '✏️ 编辑模式';
    }

    // ── 准实时同步（轻量轮询，页面隐藏自动暂停）──
    async function syncNow(forceApply) {
      try {
        var r = await fetch(apiUrl('sync'));
        if (!r.ok) return;
        var j = await r.json();
        if (!j.ok) return;
        var hasNewVer = j.version && j.version !== version;
        comments = j.comments || [];
        records = j.records || [];
        collaborators = j.collaborators || [];
        renderComments();
        renderCollaborators();

        if (cfg.kind === 'dynamic') {
          if (forceApply || (!editMode && hasNewVer)) {
            version = j.version;
            if (j.state) state = j.state;
            renderDynamic();
            if (hasNewVer && !forceApply) toast((j.updated_by || '协作者') + ' 更新到了 v' + version);
          } else if (editMode && hasNewVer) {
            toast('提示：' + (j.updated_by || '协作者') + ' 已发布 v' + j.version + '，保存前请留意冲突', true);
          } else if (!editMode) {
            renderDynamic();
          }
        } else if (hasNewVer && !forceApply) {
          var banner = document.getElementById('pdLiveNote');
          if (banner) {
            banner.hidden = false;
            banner.textContent = (j.updated_by || '协作者') + ' 刚刚发布了 v' + j.version + '（点此刷新）';
            banner.onclick = function () { location.reload(); };
          }
        }
      } catch (e) {}
    }

    // ── 绑定协作壳顶栏与抽屉事件 ──
    function bindShell() {
      var drawer = document.getElementById('pdDrawer');
      var toggleBtn = document.getElementById('pdDrawerToggle');
      var closeBtn = document.getElementById('pdDrawerClose');
      if (toggleBtn && drawer) toggleBtn.addEventListener('click', function () { drawer.classList.toggle('open'); });
      if (closeBtn && drawer) closeBtn.addEventListener('click', function () { drawer.classList.remove('open'); });

      var editBtn = document.getElementById('pdEditToggle');
      if (editBtn) editBtn.addEventListener('click', function () {
        editMode = !editMode;
        updateEditBtn();
        renderDynamic();
      });

      document.querySelectorAll('[data-cmt-tab]').forEach(function (t) {
        t.addEventListener('click', function () {
          document.querySelectorAll('[data-cmt-tab]').forEach(function (x) { x.classList.remove('on'); });
          t.classList.add('on');
          commentFilter = t.getAttribute('data-cmt-tab');
          renderComments();
        });
      });

      var cmtForm = document.getElementById('pdCommentForm');
      if (cmtForm) cmtForm.addEventListener('submit', async function (ev) {
        ev.preventDefault();
        var bodyIn = document.getElementById('pdCommentBody');
        var anchorIn = document.getElementById('pdCommentAnchor');
        var txt = bodyIn ? bodyIn.value.trim() : '';
        if (!txt) return;
        try {
          await apiPost('comment', { body: txt, anchor: anchorIn ? anchorIn.value.trim() : '' });
          if (bodyIn) bodyIn.value = '';
          if (anchorIn) anchorIn.value = '';
          await syncNow(true);
          toast('评论已发布');
        } catch (e) { toast(e.message, true); }
      });

      // 准实时轮询（12s，隐藏暂停）
      setInterval(function () {
        if (!document.hidden) syncNow(false);
      }, 12000);
    }

    renderComments();
    renderCollaborators();
    if (cfg.kind === 'dynamic') renderDynamic();
    bindShell();
  }

  global.createProDeck = createProDeck;
})(window);
