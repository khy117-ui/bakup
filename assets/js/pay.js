/* 해외운송비 카드결제 (토스페이먼츠 결제창 SDK v2)
   ① 금액 · 결제자 입력 → api/pay.php?act=prepare 로 주문 생성
   ② 토스페이먼츠 결제창 열기 → 결제 후 helpdesk/pay-result.html 로 돌아옴
   ③ pay-result.html 에서 api/pay.php?act=confirm 으로 서버 승인 */
(function () {
  'use strict';
  var API = '../api/pay.php';
  var SDK = 'https://js.tosspayments.com/v2/standard';

  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function won(n) { return (n || 0).toLocaleString('ko-KR') + ' 원'; }
  function loadSdk() {
    return new Promise(function (ok, no) {
      if (window.TossPayments) return ok();
      var s = document.createElement('script');
      s.src = SDK; s.onload = ok; s.onerror = function () { no(new Error('결제 모듈을 불러오지 못했습니다.')); };
      document.head.appendChild(s);
    });
  }
  function post(act, data) {
    var body = new URLSearchParams();
    Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
    return fetch(API + '?act=' + act, { method: 'POST', body: body, headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json().catch(function () { return { error: '서버 응답을 읽지 못했습니다.' }; }); });
  }

  /* ---------- 결제 페이지 ---------- */
  var form = document.getElementById('pay-form');
  if (form) {
    var amt = form.querySelector('[name=amount]');
    var total = document.getElementById('pay-total');
    var msg = document.getElementById('pay-msg');
    var btn = form.querySelector('button[type=submit]');
    var digits = function () { return parseInt((amt.value || '').replace(/\D/g, ''), 10) || 0; };
    amt.addEventListener('input', function () {
      var v = digits();
      amt.value = v ? v.toLocaleString('ko-KR') : '';
      total.textContent = won(v);
    });
    fetch(API + '?act=config', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (c) {
      if (!c.ready) { msg.textContent = '카드결제를 준비하고 있습니다. 지금은 아래 계좌이체를 이용해 주세요.'; btn.disabled = true; }
      else if (c.test) { msg.textContent = '테스트 결제 모드입니다. 실제로 돈이 빠져나가지 않습니다.'; }
    }).catch(function () {});

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!form.querySelector('[name=agree]').checked) { msg.textContent = '결제 안내를 확인하고 동의해 주세요.'; return; }
      msg.textContent = '결제창을 여는 중입니다…';
      btn.disabled = true;
      var data = {
        amount: String(digits()), payer: form.payer.value, phone: form.phone.value,
        email: form.email.value, ref_no: form.ref_no.value, website: form.website.value
      };
      Promise.all([post('prepare', data), loadSdk()]).then(function (r) {
        var o = r[0];
        if (o.error) throw new Error(o.error);
        var base = location.href.replace(/payment\.html.*$/, 'pay-result.html');
        var req = {
          method: 'CARD',
          amount: { currency: 'KRW', value: o.amount },
          orderId: o.orderId,
          orderName: o.orderName,
          successUrl: base + '?result=success',
          failUrl: base + '?result=fail&orderId=' + encodeURIComponent(o.orderId),
          customerName: o.customerName,
          customerMobilePhone: o.customerMobilePhone
        };
        if (o.customerEmail) req.customerEmail = o.customerEmail;
        if (o.taxFreeAmount) req.taxFreeAmount = o.taxFreeAmount;   // 영세율(부가세 0원) — 서버 설정 TOSS_TAXFREE_ALL
        var payment = window.TossPayments(o.clientKey).payment({ customerKey: window.TossPayments.ANONYMOUS });
        return payment.requestPayment(req);
      }).catch(function (err) {
        msg.textContent = (err && err.message) || '결제를 시작하지 못했습니다.';
        btn.disabled = false;
      });
    });
  }

  /* ---------- 결제 결과 페이지 ---------- */
  var box = document.getElementById('pay-result');
  if (box) {
    var q = new URLSearchParams(location.search);
    var show = function (ok, title, html) {
      box.innerHTML = '<span class="eyebrow">' + (ok ? 'PAYMENT COMPLETE' : 'PAYMENT FAILED') + '</span><h2 class="h2">' + title + '</h2>' + html;
    };
    if (q.get('result') === 'success' && q.get('paymentKey')) {
      post('confirm', { paymentKey: q.get('paymentKey'), orderId: q.get('orderId') || '', amount: q.get('amount') || '0' }).then(function (r) {
        if (!r.ok) { show(false, '결제가 완료되지 않았습니다', '<p class="lead">' + esc(r.error) + '</p><p class="note">카드에서 돈이 빠져나갔다면 고객센터(02-6929-0666)로 주문번호와 함께 알려 주세요.</p>'); return; }
        var o = r.order;
        show(true, '결제가 완료되었습니다',
          '<dl class="pay-done"><dt>주문번호</dt><dd>' + esc(o.orderId) + '</dd><dt>결제자</dt><dd>' + esc(o.payer) + '</dd>' +
          '<dt>결제 금액</dt><dd><strong>' + won(o.amount) + '</strong></dd><dt>결제 일시</dt><dd>' + esc(o.approvedAt) + '</dd></dl>' +
          (o.receiptUrl ? '<p style="margin-top:18px"><a class="btn btn--outline" href="' + esc(o.receiptUrl) + '" target="_blank" rel="noopener">카드 영수증 보기</a></p>' : '') +
          '<p class="note" style="margin-top:14px">국제운송 용역은 영세율 매출로 처리됩니다. 세금계산서가 필요하시면 고객센터로 사업자 정보를 알려 주세요.</p>');
      });
    } else {
      if (q.get('orderId')) post('fail', { orderId: q.get('orderId'), message: q.get('message') || '' });
      show(false, '결제가 취소되었거나 실패했습니다', '<p class="lead">' + esc(q.get('message') || '결제를 완료하지 못했습니다.') + '</p>' +
        '<p style="margin-top:18px"><a class="btn btn--outline" href="payment.html">다시 결제하기</a></p>');
    }
  }
})();
