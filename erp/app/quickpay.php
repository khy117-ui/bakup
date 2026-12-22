<?php
// 웹에서 직접 열면 실행되지 않게 막습니다 (nginx 면 .htaccess 가 무시됩니다)
if (!defined('APP_DIR')) { http_response_code(403); exit('Forbidden'); }

/**
 * 미수금 표시 · 바로 입금 처리 — 매출전표와 매출통계가 같이 씁니다.
 *
 * 입금등록과 똑같이 입금(financial_transactions IN) + 배분(payment_allocations)을 남기므로
 * 미수금 · 거래처원장 · 청구서 수금액이 같이 맞습니다. 취소는 입출금 내역에서 역분개.
 */

/** 전표별 입금 합계 (shipment_id, paid) — 별명 a 로 LEFT JOIN 해서 씁니다 */
function qp_paid_sql(): string
{
    return "SELECT pa.shipment_id, SUM(pa.amount) AS paid
              FROM payment_allocations pa
              JOIN financial_transactions f ON f.id = pa.transaction_id
               AND f.status = 'CONFIRMED' AND f.txn_type = 'IN'
             WHERE pa.shipment_id IS NOT NULL GROUP BY pa.shipment_id";
}

/**
 * 전표 한 건의 미수금 식 (s = shipments). 미수금 뷰(v_shipment_receivable)와 같은 규칙 —
 * 취소된 전표와 전환일 이전 전표는 0. ar_cutover() 는 날짜 모양만 돌려주므로 그대로 넣어도 안전합니다.
 */
function qp_due_sql(string $grand, string $paid): string
{
    $cut = ar_cutover();
    return "CASE WHEN s.status = 'CANCELLED' THEN 0"
         . ($cut !== null ? " WHEN s.voucher_date < '$cut' THEN 0" : '')
         . " ELSE COALESCE($grand, 0) - COALESCE($paid, 0) END";
}

/** 미수금이 남은 전표만 고르는 조건 (s = shipments 만 있으면 됩니다) */
function qp_unpaid_where(): string
{
    $cut = ar_cutover();
    return "(s.status <> 'CANCELLED'" . ($cut !== null ? " AND s.voucher_date >= '$cut'" : '') . "
             AND COALESCE((SELECT SUM(qc.total_amount) FROM shipment_charges qc WHERE qc.shipment_id = s.id), 0)
               - COALESCE((SELECT SUM(qa.amount) FROM payment_allocations qa
                             JOIN financial_transactions qf ON qf.id = qa.transaction_id
                              AND qf.status = 'CONFIRMED' AND qf.txn_type = 'IN'
                            WHERE qa.shipment_id = s.id), 0) > 0.001)";
}

/** 입금 받을 수 있는 계좌 */
function qp_accounts(int $eid): array
{
    $st = db()->prepare("SELECT id, bank_name, account_no FROM business_bank_accounts
                          WHERE business_entity_id = ? AND is_active = 1 AND purpose IN ('IN','BOTH')
                          ORDER BY sort_order, id");
    $st->execute([$eid]);
    return $st->fetchAll();
}

/** 누르면 입금 창이 뜨는 미수금 버튼 */
function qp_button(array $r, float $due): string
{
    return '<button type="button" class="btn sm qp-open" title="눌러서 입금 처리"'
         . ' style="font-weight:700;color:var(--err-fg)"'
         . ' data-id="' . (int)$r['id'] . '" data-awb="' . h((string)$r['awb_no']) . '"'
         . ' data-name="' . h((string)$r['name_ko']) . '" data-date="' . h((string)$r['voucher_date']) . '"'
         . ' data-bal="' . h((string)$due) . '">' . money($due) . '</button>';
}

/**
 * 고른 전표를 입금 처리합니다. 성공하면 알림을 남기고 같은 화면으로 돌아가고(exit), 실패하면 이유를 돌려줍니다.
 * POST: sid[] · txn_date · to_account_id · method · amount(한 건일 때만, 비우면 잔액 전부)
 */
function quick_pay_run(string $from, bool $allowed): string
{
    $ids    = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['sid'] ?? [])))));
    $date   = post('txn_date', date('Y-m-d'));
    $acctId = (int)post('to_account_id');
    $method = in_array(post('method'), ['TRANSFER', 'CASH', 'CARD', 'NOTE', 'PG'], true) ? post('method') : 'TRANSFER';
    $custom = trim(str_replace(',', '', post('amount')));
    if (!$allowed) { return '입금 등록 권한이 없습니다.'; }
    if (!$ids)     { return '입금 처리할 전표를 고르세요.'; }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { return '입금일자를 확인하세요.'; }
    if ($custom !== '' && (count($ids) !== 1 || !is_numeric($custom) || (float)$custom <= 0)) {
        return '입금액은 전표 한 건일 때만 따로 적을 수 있습니다 (0 보다 커야 함).';
    }
    $cutover = ar_cutover();
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $ph = implode(',', array_fill(0, count($ids), '?'));
        // 먼저 전표를 잠그고 나서 잔액을 셉니다 — 두 사람이 동시에 눌러도 두 번 들어가지 않습니다
        $pdo->prepare("SELECT id FROM shipments WHERE id IN ($ph) ORDER BY id FOR UPDATE")->execute($ids);
        $st = $pdo->prepare(
            "SELECT s.id, s.business_entity_id, s.company_id, s.awb_no, s.voucher_date, s.status,
                    c.name_ko,
                    COALESCE((SELECT SUM(ch.total_amount) FROM shipment_charges ch WHERE ch.shipment_id = s.id), 0) AS grand,
                    COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa
                               JOIN financial_transactions f ON f.id = pa.transaction_id
                                AND f.status = 'CONFIRMED' AND f.txn_type = 'IN'
                              WHERE pa.shipment_id = s.id), 0) AS paid
               FROM shipments s JOIN companies c ON c.id = s.company_id
              WHERE s.id IN ($ph) AND s.deleted_at IS NULL");
        $st->execute($ids);
        $groups = [];
        $skipped = [];
        foreach ($st->fetchAll() as $r) {
            $bal = (float)$r['grand'] - (float)$r['paid'];
            if ($r['status'] === 'CANCELLED') {
                $skipped[] = $r['awb_no'] . '(취소된 전표)';
            } elseif ($cutover !== null && $r['voucher_date'] < $cutover) {
                $skipped[] = $r['awb_no'] . '(전환일 이전 — 기초잔액에서 처리)';
            } elseif ($bal <= 0.001) {
                $skipped[] = $r['awb_no'] . '(이미 입금완료)';
            } else {
                if ($custom !== '' && (float)$custom > $bal + 0.001) {
                    throw new RuntimeException('입금액 ' . money($custom) . '원이 미수금 ' . money($bal)
                        . '원보다 큽니다. 더 받은 금액은 입출금관리 > 입금 등록에서 선수금으로 넣어 주세요.');
                }
                $amt = $custom !== '' ? (float)$custom : $bal;
                $k = $r['business_entity_id'] . ':' . $r['company_id'];
                $groups[$k]['ent']  = (int)$r['business_entity_id'];
                $groups[$k]['comp'] = (int)$r['company_id'];
                $groups[$k]['name'] = $r['name_ko'];
                $groups[$k]['lines'][] = [(int)$r['id'], $amt];
            }
        }
        if (!$groups) {
            throw new RuntimeException('입금 처리할 전표가 없습니다. ' . implode(', ', $skipped));
        }
        // 거래처(사업자)마다 입금 한 건 — 입금등록 화면과 같은 모양으로 남깁니다
        $made = [];
        foreach ($groups as $g) {
            if ($acctId > 0) {
                $chk = $pdo->prepare('SELECT COUNT(*) FROM business_bank_accounts
                                       WHERE id = ? AND business_entity_id = ? AND is_active = 1');
                $chk->execute([$acctId, $g['ent']]);
                if ((int)$chk->fetchColumn() === 0) {
                    throw new RuntimeException('고른 계좌가 이 전표의 사업자 계좌가 아닙니다.');
                }
            }
            $sum = 0.0;
            foreach ($g['lines'] as $l) { $sum += $l[1]; }
            $no = next_doc_no('CASH_IN', entity_code($g['ent']) . '-R-', '-', $g['ent']);
            $pdo->prepare(
                "INSERT INTO financial_transactions
                   (business_entity_id, doc_no, txn_type, txn_date, company_id, counterparty,
                    to_account_id, method, supply_amount, tax_type, vat_amount, amount,
                    alloc_amount, summary, status, created_by)
                 VALUES (?,?,'IN',?,?,?,?,?,?,'ZERO',0,?,?,?,'CONFIRMED',?)")
                ->execute([$g['ent'], $no, $date, $g['comp'], $g['name'], $acctId ?: null, $method,
                           $sum, $sum, $sum, $from . '에서 입금 처리 · 전표 ' . count($g['lines']) . '건',
                           $_SESSION['admin_id'] ?? null]);
            $txnId = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO payment_allocations
                                    (transaction_id, line_no, shipment_id, amount, created_by)
                                  VALUES (?,?,?,?,?)');
            $n = 0;
            foreach ($g['lines'] as [$sid, $amt]) {
                $ins->execute([$txnId, ++$n, $sid, $amt, $_SESSION['admin_id'] ?? null]);
            }
            fin_resync_invoices($txnId);
            fin_audit($txnId, 'CREATE', null, null, money($sum) . '원 · 배분 ' . $n . '건 (' . $from . ')');
            log_action('입출금', 'CREATE', 'financial_transactions', $txnId, $no, null,
                       '입금 ' . money($sum) . ' · ' . $g['name'] . ' (' . $from . ' 입금 처리)');
            $made[] = $g['name'] . ' ' . money($sum) . '원';
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        if ($e instanceof RuntimeException && !($e instanceof PDOException)) { return $e->getMessage(); }
        error_log($from . ' 입금 처리 실패: ' . $e->getMessage());
        return '입금 처리하지 못했습니다. 입출금 내역에서 확인해 주세요.';
    }
    flash('입금 처리했습니다 — ' . implode(' / ', $made)
          . ($skipped ? ' · 건너뜀: ' . implode(', ', $skipped) : ''));
    redirect('?' . http_build_query($_GET));
    return '';
}

/** 입금 창 — 다른 폼 밖에(쪽 맨 아래) 한 번만 그립니다 */
function quick_pay_dialog(array $accounts): void
{
    ?>
<dialog id="qp-dlg" style="border:1px solid var(--line);border-radius:10px;padding:0;width:min(420px,94vw);color:var(--ink)">
  <form method="post" id="qp-form" style="padding:18px">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="quick_pay">
    <input type="hidden" name="sid[]" value="">
    <div style="font-size:16px;font-weight:700">입금 처리</div>
    <div id="qp-who" style="margin-top:6px;font-size:13px;color:var(--ink2)"></div>
    <div style="margin-top:4px;font-size:13px">미수금 <b class="tnum" id="qp-bal" style="color:var(--err-fg);font-size:17px"></b>원</div>
    <div style="display:grid;gap:10px;margin-top:14px">
      <div class="fw"><label for="qp-amt">입금액</label>
        <input type="text" id="qp-amt" name="amount" class="tnum" inputmode="numeric" required style="text-align:right;width:100%"></div>
      <div class="fw"><label for="qp-date">입금일</label>
        <input type="date" id="qp-date" name="txn_date" value="<?= h(date('Y-m-d')) ?>" required style="width:100%"></div>
      <div class="fw"><label for="qp-acct">입금 계좌</label>
        <select id="qp-acct" name="to_account_id" style="width:100%">
          <option value="">— 지정 안 함 —</option>
          <?php foreach ($accounts as $ac): ?>
            <option value="<?= (int)$ac['id'] ?>"><?= h($ac['bank_name'] . ' ' . $ac['account_no']) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="fw"><label for="qp-method">방법</label>
        <select id="qp-method" name="method" style="width:100%">
          <option value="TRANSFER">계좌이체</option><option value="CASH">현금</option>
          <option value="CARD">카드</option><option value="NOTE">어음</option><option value="PG">PG</option>
        </select></div>
    </div>
    <div id="qp-note" style="margin-top:10px;font-size:12px;color:var(--ink3);min-height:17px"></div>
    <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:10px">
      <button type="button" class="btn" id="qp-cancel">닫기</button>
      <button type="submit" class="btn pri" id="qp-ok">입금 처리</button>
    </div>
  </form>
</dialog>
<script>
(function () {
  var dlg = document.getElementById('qp-dlg'), form = document.getElementById('qp-form');
  var amt = document.getElementById('qp-amt'), note = document.getElementById('qp-note');
  var ok = document.getElementById('qp-ok'), bal = 0;
  var won = function (n) { return Number(n).toLocaleString('ko-KR'); };
  function check() {
    var v = Number(amt.value.replace(/,/g, ''));
    var bad = !(v > 0) || v > bal + 0.001;
    ok.disabled = bad;
    note.style.color = v > bal + 0.001 ? 'var(--err-fg)' : '';
    note.textContent = v > bal + 0.001 ? '미수금보다 큽니다. 더 받은 금액은 입금 등록에서 선수금으로 넣어 주세요.'
      : (!(v > 0) ? '입금액을 적어 주세요.'
      : (v < bal ? '부분 입금 — 처리 후 미수금 ' + won(bal - v) + '원이 남습니다.' : '전액 입금 — 미수금이 0원이 됩니다.'));
  }
  document.querySelectorAll('.qp-open').forEach(function (b) {
    b.addEventListener('click', function () {
      bal = Number(b.getAttribute('data-bal'));
      form.elements['sid[]'].value = b.getAttribute('data-id');
      document.getElementById('qp-who').textContent =
        b.getAttribute('data-name') + ' · ' + b.getAttribute('data-awb') + ' · ' + b.getAttribute('data-date');
      document.getElementById('qp-bal').textContent = won(bal);
      amt.value = won(bal);
      ok.textContent = '입금 처리';
      check();
      dlg.showModal();
      amt.focus(); amt.select();
    });
  });
  amt.addEventListener('input', check);
  amt.addEventListener('blur', function () {
    var v = Number(amt.value.replace(/,/g, ''));
    if (v > 0) { amt.value = won(v); }
  });
  document.getElementById('qp-cancel').addEventListener('click', function () { dlg.close(); });
  form.addEventListener('submit', function () { ok.disabled = true; ok.textContent = '처리 중…'; });
})();
</script>
    <?php
}
