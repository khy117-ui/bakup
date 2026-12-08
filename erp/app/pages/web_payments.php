<?php
// 웹에서 직접 열면 실행되지 않게 막습니다 (nginx 면 .htaccess 가 무시됩니다)
if (!defined('APP_DIR')) { http_response_code(403); exit('Forbidden'); }

require_once APP_DIR . '/layout.php';

/**
 * 홈페이지 카드결제 — 홈페이지 [해외운송비결제] 에서 토스페이먼츠로 받은 카드결제 목록.
 *   · 표 pay_order 는 홈페이지(api/pay.php)가 만들고 씁니다. 여기서는 읽기만 합니다.
 *   · 국제운송 용역이라 모두 영세율 매출로 표시합니다 (부가세 신고 때 카드매출 중 영세율분 구분용).
 *   · 취소 · 환불은 토스페이먼츠 상점관리자에서 합니다.
 */

$pdo = db();
$rows = [];
$sum = ['DONE' => [0, 0], 'FAILED' => [0, 0], 'READY' => [0, 0]];
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', query('from')) ? query('from') : date('Y-m-01');
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', query('to')) ? query('to') : date('Y-m-d');
$st_f = in_array(query('st'), ['DONE', 'FAILED', 'READY', 'ALL'], true) ? query('st') : 'DONE';
$kw = trim(query('q'));
$missing = false;
try {
    $where = 'created_at BETWEEN ? AND ?';
    $args = [$from . ' 00:00:00', $to . ' 23:59:59'];
    foreach ($pdo->query("SELECT status, COUNT(*) c, COALESCE(SUM(amount),0) a FROM pay_order WHERE created_at BETWEEN " .
                         $pdo->quote($args[0]) . ' AND ' . $pdo->quote($args[1]) . ' GROUP BY status') as $r) {
        $sum[$r['status']] = [(int)$r['c'], (int)$r['a']];
    }
    if ($st_f !== 'ALL') { $where .= ' AND status = ?'; $args[] = $st_f; }
    if ($kw !== '') { $where .= ' AND (payer LIKE ? OR phone LIKE ? OR ref_no LIKE ? OR order_id LIKE ?)'; array_push($args, "%$kw%", "%$kw%", "%$kw%", "%$kw%"); }
    $st = $pdo->prepare("SELECT * FROM pay_order WHERE $where ORDER BY id DESC LIMIT 500");
    $st->execute($args);
    $rows = $st->fetchAll();
} catch (PDOException $e) {
    $missing = true;    // 홈페이지에서 첫 결제를 시도하기 전에는 표가 없습니다
}
$STATUS = ['DONE' => ['결제완료', 'b-ok'], 'FAILED' => ['실패 · 취소', 'b-err'], 'READY' => ['결제창 진행 중', 'b-info']];

layout_head('홈페이지 카드결제', 'web_payments');
?>
<div class="head">
  <h1>홈페이지 카드결제</h1>
  <div class="crumb">입출금관리 &gt; 홈페이지 [해외운송비결제] 토스페이먼츠 카드결제 (영세율)</div>
</div>

<div class="kpis">
  <div class="kpi"><div class="lab">결제완료</div><div class="val tnum"><?= money($sum['DONE'][1]) ?></div><div class="sub"><?= (int)$sum['DONE'][0] ?>건 · 영세율 카드매출</div></div>
  <div class="kpi"><div class="lab">실패 · 취소</div><div class="val tnum"><?= (int)$sum['FAILED'][0] ?>건</div><div class="sub">결제창에서 취소했거나 승인 실패</div></div>
  <div class="kpi"><div class="lab">진행 중</div><div class="val tnum"><?= (int)$sum['READY'][0] ?>건</div><div class="sub">결제창을 열고 아직 끝내지 않음</div></div>
</div>

<div class="card">
  <form method="get" class="cb f" style="align-items:flex-end">
    <input type="hidden" name="p" value="web_payments">
    <div class="fw w1"><label for="f">기간</label><input type="date" id="f" name="from" value="<?= h($from) ?>"></div>
    <div class="fw w1"><label for="t">&nbsp;</label><input type="date" id="t" name="to" value="<?= h($to) ?>"></div>
    <div class="fw w1"><label for="s">상태</label><select id="s" name="st">
      <?php foreach (['DONE' => '결제완료', 'FAILED' => '실패 · 취소', 'READY' => '진행 중', 'ALL' => '전체'] as $k => $v): ?>
        <option value="<?= $k ?>"<?= $st_f === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
    <div class="fw w2"><label for="q">검색</label><input id="q" name="q" value="<?= h($kw) ?>" placeholder="결제자 · 연락처 · 운송장/청구서 번호 · 주문번호"></div>
    <button class="btn pri">조회</button>
  </form>
  <?php if ($missing): ?>
    <div class="empty">아직 홈페이지 카드결제 기록이 없습니다. 서버 환경변수에 토스페이먼츠 키(TOSS_CLIENT_KEY · TOSS_SECRET_KEY)를 넣으면 홈페이지 [해외운송비결제] 에서 카드결제를 받을 수 있습니다.</div>
  <?php elseif (!$rows): ?>
    <div class="empty">조건에 맞는 결제가 없습니다.</div>
  <?php else: ?>
  <table>
    <thead><tr><th>결제일시</th><th>결제자</th><th>연락처</th><th>운송장 · 청구서</th><th class="r">금액</th><th class="c">과세</th><th class="c">상태</th><th>주문번호</th><th class="c"></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): [$lab, $cls] = $STATUS[$r['status']] ?? [$r['status'], 'b-info']; ?>
      <tr>
        <td class="tnum" style="font-size:12px"><?= h($r['approved_at'] ?: $r['created_at']) ?></td>
        <td style="font-weight:600"><?= h($r['payer']) ?><?= $r['email'] ? '<div style="font-size:11px;color:var(--ink3);font-weight:400">' . h($r['email']) . '</div>' : '' ?></td>
        <td class="tnum" style="font-size:12px"><?= h($r['phone']) ?></td>
        <td style="font-size:12px"><?= h($r['ref_no'] ?? '') ?></td>
        <td class="r tnum"><?= money($r['amount']) ?></td>
        <td class="c"><span class="badge b-info"><?= h($r['tax_type']) ?></span><?= $r['vat'] !== null ? '<div style="font-size:11px;color:var(--ink3)">부가세 ' . money($r['vat']) . '</div>' : '' ?></td>
        <td class="c"><span class="badge <?= $cls ?>"><?= h($lab) ?></span><?= (int)$r['is_test'] ? ' <span class="badge b-warn">테스트</span>' : '' ?>
          <?= $r['status'] === 'FAILED' && $r['fail_reason'] ? '<div style="font-size:11px;color:var(--ink3)">' . h($r['fail_reason']) . '</div>' : '' ?></td>
        <td class="tnum" style="font-size:11px"><?= h($r['order_id']) ?></td>
        <td class="c"><?= $r['receipt_url'] ? '<a class="btn sm" href="' . h($r['receipt_url']) . '" target="_blank" rel="noopener">영수증</a>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <div class="cb" style="border-top:1px solid var(--line2);font-size:12px;color:var(--ink2);line-height:1.8">
    국제운송 용역이라 모두 <b>영세율</b> 매출로 표시합니다. 부가세 신고 때 카드매출 중 이 목록 금액을 영세율분으로 구분하세요.
    결제 취소 · 부분 환불은 토스페이먼츠 상점관리자에서 하고, 입금 처리는 [입금 등록]에서 결제방법 'PG' 로 등록하세요.
  </div>
</div>
<?php layout_foot();
