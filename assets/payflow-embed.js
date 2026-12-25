/**
 * PayFlow 芭乐 Pay 跨站一行嵌入式收银台（v1.1 · 全品类 Offer + 跨页 ref/utm_campaign 归因持久化）
 *
 * 用法：
 *   <script src="https://nownexts.com/assets/payflow-embed.js" data-origin="https://nownexts.com"></script>
 *   <button data-payflow-buy data-offer="growth-os-pro-bundle" data-campaign="q1-sprint" data-price="999" data-title="增长 OS 全栈权益包">立即购买</button>
 */
(function (global) {
  'use strict';
  if (global.PayFlowEmbed) return;

  var curScript = document.currentScript;
  var defaultOrigin = (curScript && curScript.getAttribute('data-origin')) ||
    (curScript && curScript.src ? new URL(curScript.src).origin : global.location.origin);

  // 跨页持久化归因（30 天有效）：从任意进站 URL 捕获 ?ref= 与 ?utm_campaign= / ?campaign=，防止浏览多页后下单丢归因
  function saveAttr(key, val) {
    val = String(val || '').trim();
    if (!val) return;
    try { localStorage.setItem('of_attr_' + key, JSON.stringify({ v: val, exp: Date.now() + 30 * 86400000 })); } catch (e) {}
    try { document.cookie = 'of_attr_' + key + '=' + encodeURIComponent(val) + ';path=/;max-age=2592000;SameSite=Lax'; } catch (e) {}
  }
  function loadAttr(key) {
    try {
      var raw = localStorage.getItem('of_attr_' + key);
      if (raw) {
        var obj = JSON.parse(raw);
        if (obj && obj.v && (!obj.exp || obj.exp > Date.now())) return String(obj.v);
      }
    } catch (e) {}
    try {
      var m = document.cookie.match(new RegExp('(?:^|; )of_attr_' + key + '=([^;]*)'));
      if (m) return decodeURIComponent(m[1]);
    } catch (e) {}
    return '';
  }
  (function captureLandingAttribution() {
    try {
      var sp = new URLSearchParams(global.location.search);
      if (sp.get('ref')) saveAttr('ref', sp.get('ref'));
      if (sp.get('utm_campaign') || sp.get('campaign')) saveAttr('campaign', sp.get('utm_campaign') || sp.get('campaign'));
      if (sp.get('offer')) saveAttr('offer', sp.get('offer'));
    } catch (e) {}
  })();

  function el(tag, attrs, html) {
    var n = document.createElement(tag);
    if (attrs) Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    if (html != null) n.innerHTML = html;
    return n;
  }

  function openCheckout(opts) {
    opts = opts || {};
    var origin = (opts.origin || defaultOrigin).replace(/\/+$/, '');
    var offer = String(opts.offer || '').trim();
    var product = String(opts.product || offer || '').trim();
    var price = parseFloat(opts.price || '0');
    var title = String(opts.title || offer || product || 'PayFlow 收银台');
    var sp = new URLSearchParams(global.location.search);
    var refCode = String(opts.ref || sp.get('ref') || loadAttr('ref') || '');
    var campaignId = String(opts.campaign || sp.get('utm_campaign') || sp.get('campaign') || loadAttr('campaign') || '');
    if (!offer && (!product || !(price > 0))) return;

    var old = document.getElementById('pf-embed-backdrop');
    if (old) old.remove();

    var backdrop = el('div', {
      id: 'pf-embed-backdrop',
      style: 'position:fixed;inset:0;background:rgba(15,23,42,.58);z-index:99999;display:flex;align-items:center;justify-content:center;padding:16px;font-family:system-ui,-apple-system,sans-serif'
    });
    var priceHtml = price > 0 ? ('&yen;' + price.toFixed(2)) : '<span style="font-size:15px;color:#475569">按服务端 Offer 权威定价结算</span>';
    var card = el('div', {
      style: 'background:#fff;color:#0f172a;width:100%;max-width:420px;border-radius:16px;padding:22px;box-shadow:0 24px 64px rgba(0,0,0,.25)'
    },
      '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">' +
        '<strong style="font-size:17px">' + title.replace(/</g, '&lt;') + '</strong>' +
        '<button type="button" id="pf-embed-close" style="border:none;background:none;font-size:20px;cursor:pointer;color:#64748b">&times;</button>' +
      '</div>' +
      '<div style="font-size:26px;font-weight:800;margin-bottom:14px">' + priceHtml + '</div>' +
      '<form id="pf-embed-form" style="display:flex;flex-direction:column;gap:10px">' +
        '<input name="email" type="email" required placeholder="收货/开通权益邮箱" style="padding:10px 12px;border:1px solid #cbd5e1;border-radius:10px;font-size:14px">' +
        '<input name="coupon" type="text" placeholder="优惠码（选填）" style="padding:10px 12px;border:1px solid #cbd5e1;border-radius:10px;font-size:14px">' +
        '<button type="submit" style="padding:11px 16px;border:none;border-radius:10px;background:#2563eb;color:#fff;font-size:15px;font-weight:700;cursor:pointer">生成订单并支付</button>' +
      '</form>' +
      '<div id="pf-embed-msg" style="margin-top:12px;font-size:13px;color:#475569"></div>'
    );
    backdrop.appendChild(card);
    document.body.appendChild(backdrop);

    document.getElementById('pf-embed-close').onclick = function () { backdrop.remove(); };
    backdrop.onclick = function (e) { if (e.target === backdrop) backdrop.remove(); };

    document.getElementById('pf-embed-form').onsubmit = function (e) {
      e.preventDefault();
      var fd = new FormData(e.target);
      var msg = document.getElementById('pf-embed-msg');
      msg.textContent = '正在创建安全订单…';
      fetch(origin + '/api/payflow-embed.php?action=create', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          offer_id: offer,
          product_slug: product,
          campaign_id: campaignId,
          amount: price,
          email: fd.get('email'),
          coupon_code: fd.get('coupon') || '',
          ref_code: refCode
        })
      })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (!res || !res.ok) {
            msg.style.color = '#dc2626';
            msg.textContent = (res && res.error) || '创建订单失败';
            return;
          }
          msg.style.color = '#16a34a';
          msg.innerHTML = '订单已创建：<code>' + res.order_no + '</code> · 实付 &yen;' + Number(res.amount).toFixed(2) +
            '<div style="margin-top:10px"><a href="' + res.checkout_url + '" target="_blank" rel="noopener" style="display:inline-block;padding:8px 14px;background:#16a34a;color:#fff;border-radius:8px;text-decoration:none;font-weight:600">前往收银台完成支付 &rarr;</a></div>';
        })
        .catch(function () {
          msg.style.color = '#dc2626';
          msg.textContent = '网络连接失败，请稍后重试';
        });
    };
  }

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('[data-payflow-buy]') : null;
    if (!btn) return;
    e.preventDefault();
    openCheckout({
      offer: btn.getAttribute('data-offer') || '',
      product: btn.getAttribute('data-product') || '',
      campaign: btn.getAttribute('data-campaign') || '',
      price: btn.getAttribute('data-price') || '',
      title: btn.getAttribute('data-title') || btn.textContent,
      ref: btn.getAttribute('data-ref') || ''
    });
  });

  global.PayFlowEmbed = { open: openCheckout, origin: defaultOrigin, getAttribution: function () { return { ref: loadAttr('ref'), campaign: loadAttr('campaign'), offer: loadAttr('offer') }; } };
})(window);
