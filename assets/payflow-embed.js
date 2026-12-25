/**
 * PayFlow 芭乐 Pay 跨站一行嵌入式收银台（v1.0 · 零外部依赖）
 *
 * 用法：
 *   <script src="https://nownexts.com/assets/payflow-embed.js" data-origin="https://nownexts.com"></script>
 *   <button data-payflow-buy data-product="pro-course" data-price="199" data-title="AI 出海训练营">立即购买</button>
 */
(function (global) {
  'use strict';
  if (global.PayFlowEmbed) return;

  var curScript = document.currentScript;
  var defaultOrigin = (curScript && curScript.getAttribute('data-origin')) ||
    (curScript && curScript.src ? new URL(curScript.src).origin : global.location.origin);

  function el(tag, attrs, html) {
    var n = document.createElement(tag);
    if (attrs) Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    if (html != null) n.innerHTML = html;
    return n;
  }

  function openCheckout(opts) {
    opts = opts || {};
    var origin = (opts.origin || defaultOrigin).replace(/\/+$/, '');
    var product = String(opts.product || '').trim();
    var price = parseFloat(opts.price || '0');
    var title = String(opts.title || product || 'PayFlow 收银台');
    var refCode = String(opts.ref || new URLSearchParams(global.location.search).get('ref') || '');
    if (!product || !(price > 0)) return;

    var old = document.getElementById('pf-embed-backdrop');
    if (old) old.remove();

    var backdrop = el('div', {
      id: 'pf-embed-backdrop',
      style: 'position:fixed;inset:0;background:rgba(15,23,42,.58);z-index:99999;display:flex;align-items:center;justify-content:center;padding:16px;font-family:system-ui,-apple-system,sans-serif'
    });
    var card = el('div', {
      style: 'background:#fff;color:#0f172a;width:100%;max-width:420px;border-radius:16px;padding:22px;box-shadow:0 24px 64px rgba(0,0,0,.25)'
    },
      '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">' +
        '<strong style="font-size:17px">' + title.replace(/</g, '&lt;') + '</strong>' +
        '<button type="button" id="pf-embed-close" style="border:none;background:none;font-size:20px;cursor:pointer;color:#64748b">&times;</button>' +
      '</div>' +
      '<div style="font-size:26px;font-weight:800;margin-bottom:14px">&yen;' + price.toFixed(2) + '</div>' +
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
          product_slug: product,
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
      product: btn.getAttribute('data-product'),
      price: btn.getAttribute('data-price'),
      title: btn.getAttribute('data-title') || btn.textContent,
      ref: btn.getAttribute('data-ref') || ''
    });
  });

  global.PayFlowEmbed = { open: openCheckout, origin: defaultOrigin };
})(window);
