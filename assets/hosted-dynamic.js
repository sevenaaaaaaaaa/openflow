/* OpenFlow 托管项目 · Dynamic 渲染器（原生 ES6，零依赖）
 * 支持 block 类型：kpi / text / table / chart / filter
 * filter 改变后在前端本地过滤其余 block，零往返。
 */
(function (global) {
  'use strict';

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function inlineMd(s) {
    return esc(s)
      .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
      .replace(/`([^`]+)`/g, '<code>$1</code>');
  }

  function renderMd(md) {
    var lines = String(md || '').split(/\r?\n/);
    var out = [];
    var inList = false;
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
      if (idx >= 0) {
        if (String(row[idx]) !== String(fv)) return false;
      } else if (row.length > 0 && String(row[0]) !== String(fv)) {
        return false;
      }
    }
    return true;
  }

  function fmt(v) {
    return (typeof v === 'number' && isFinite(v)) ? v.toLocaleString('zh-CN') : esc(v);
  }

  function renderKpi(b) {
    var delta = '';
    if (typeof b.delta === 'number' && isFinite(b.delta)) {
      var cls = b.delta > 0 ? 'up' : (b.delta < 0 ? 'down' : 'flat');
      delta = '<div class="hd-kpi-delta ' + cls + '">' + (b.delta > 0 ? '+' : '') + b.delta + '%</div>';
    }
    return '<div class="hd-card hd-kpi"><div class="hd-kpi-label">' + esc(b.label) +
      '</div><div class="hd-kpi-val">' + fmt(b.value) + '</div>' + delta + '</div>';
  }

  function renderTable(b, filters) {
    var cols = b.columns || [];
    var rows = (b.rows || []).filter(function (r) { return matchRow(r, cols, filters); });
    var th = '<thead><tr>' + cols.map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') + '</tr></thead>';
    var tb = rows.length
      ? '<tbody>' + rows.map(function (r) {
          return '<tr>' + r.map(function (cell) { return '<td>' + fmt(cell) + '</td>'; }).join('') + '</tr>';
        }).join('') + '</tbody>'
      : '<tbody><tr><td colspan="' + Math.max(1, cols.length) + '" class="hd-empty">无匹配数据</td></tr></tbody>';
    var title = b.title ? '<div class="hd-block-title">' + esc(b.title) + '</div>' : '';
    return '<div class="hd-card">' + title + '<table class="hd-table">' + th + tb + '</table></div>';
  }

  function renderChart(b, filters) {
    var data = (b.data || []).filter(function (d) { return matchItem(d, filters); });
    if (!data.length) return '<div class="hd-card hd-empty">当前筛选条件下无图表数据</div>';
    var maxV = 0;
    for (var i = 0; i < data.length; i++) {
      var n = Number(data[i].value) || 0;
      if (n > maxV) maxV = n;
    }
    if (maxV <= 0) maxV = 1;
    var rows = data.map(function (d) {
      var val = Number(d.value) || 0;
      var pct = Math.max(2, Math.round((val / maxV) * 100));
      return '<div class="hd-bar-row"><span class="hd-bar-label" title="' + esc(d.label) + '">' + esc(d.label) +
        '</span><div class="hd-bar-track"><div class="hd-bar-fill" style="width:' + pct + '%"></div></div>' +
        '<span class="hd-bar-val">' + fmt(val) + '</span></div>';
    }).join('');
    var title = b.title ? '<div class="hd-block-title">' + esc(b.title) + '</div>' : '';
    return '<div class="hd-card">' + title + rows + '</div>';
  }

  function renderHostedDynamic(container, state) {
    if (!container || !state) return;
    var filters = {};
    var blocks = Array.isArray(state.blocks) ? state.blocks : [];
    blocks.forEach(function (b) {
      if (b.type === 'filter' && b.key && Array.isArray(b.options) && b.options.length) {
        filters[b.key] = b.options[0];
      }
    });

    function paint() {
      var parts = [];
      parts.push('<div class="hd-header"><h2 class="hd-title">' + esc(state.title || '动态托管页') + '</h2>' +
        (state.updated ? '<span class="hd-updated">更新于 ' + esc(state.updated) + '</span>' : '') + '</div>');

      var fbs = blocks.filter(function (b) { return b.type === 'filter'; });
      if (fbs.length) {
        parts.push('<div class="hd-filters">');
        fbs.forEach(function (fb) {
          var cur = filters[fb.key] || '';
          parts.push('<div class="hd-filter-group"><span class="hd-filter-key">' + esc(fb.label || fb.key) + '</span>');
          (fb.options || []).forEach(function (opt) {
            parts.push('<button type="button" class="hd-chip' + (cur === opt ? ' on' : '') +
              '" data-key="' + esc(fb.key) + '" data-val="' + esc(opt) + '">' + esc(opt) + '</button>');
          });
          parts.push('</div>');
        });
        parts.push('</div>');
      }

      var kpis = [];
      function flushKpi() {
        if (!kpis.length) return;
        parts.push('<div class="hd-kpi-grid">' + kpis.join('') + '</div>');
        kpis = [];
      }
      blocks.forEach(function (b) {
        if (b.type === 'filter') return;
        if (b.type === 'kpi') { kpis.push(renderKpi(b)); return; }
        flushKpi();
        if (b.type === 'text') parts.push('<div class="hd-card hd-text">' + renderMd(b.md) + '</div>');
        else if (b.type === 'table') parts.push(renderTable(b, filters));
        else if (b.type === 'chart') parts.push(renderChart(b, filters));
      });
      flushKpi();

      container.innerHTML = parts.join('\n');
      container.querySelectorAll('.hd-chip').forEach(function (btn) {
        btn.addEventListener('click', function () {
          filters[btn.getAttribute('data-key')] = btn.getAttribute('data-val');
          paint();
        });
      });
    }
    paint();
  }

  global.renderHostedDynamic = renderHostedDynamic;
})(window);
