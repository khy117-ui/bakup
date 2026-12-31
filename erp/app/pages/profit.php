<?php
require_once APP_DIR . '/layout.php';

$eid  = entity_id();
$from = query('from', date('Y-01-01'));
$to   = query('to', date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $from = date('Y-01-01'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $to   = date('Y-m-d'); }
$tab = query('tab', 'month');
if (!in_array($tab, ['month', 'company', 'voucher'], true)) { $tab = 'month'; }

// 업체별 탭에서 업체를 누르면 그 업체의 전표를 한 건씩 봅니다
$company = null;
if ($tab === 'company' && (int)query('company', '0') > 0) {
    $st = db()->prepare('SELECT id, name_ko FROM companies WHERE id = ?');
    $st->execute([(int)query('company', '0')]);
    $company = $st->fetch() ?: null;
}
$SORTS = ['new'  => ['최신순', 's.voucher_date DESC, s.id DESC'],
          'low'  => ['이익 낮은순', 'p.profit ASC, s.voucher_date DESC, s.id DESC'],
          'high' => ['이익 높은순', 'p.profit DESC, s.voucher_date DESC, s.id DESC']];
$sort = array_key_exists(query('sort'), $SORTS) ? query('sort') : 'new';

// 전표 단위 손익 — v_shipment_profit 이 매출·매입을 이미 묶어 놓았습니다
$base = 'FROM v_shipment_profit p
          JOIN shipments s ON s.id = p.shipment_id
          JOIN companies c ON c.id = p.company_id
         WHERE p.business_entity_id = ? AND p.voucher_date BETWEEN ? AND ?
           AND s.deleted_at IS NULL';

$st = db()->prepare(
    'SELECT DATE_FORMAT(p.voucher_date, \'%Y-%m\') AS k, COUNT(*) AS cnt,
            COALESCE(SUM(p.revenue),0) AS revenue,
            COALESCE(SUM(p.cost),0)    AS cost,
            COALESCE(SUM(p.profit),0)  AS profit ' . $base . '
     GROUP BY k ORDER BY k');
$st->execute([$eid, $from, $to]);
$byMonth = $st->fetchAll();

$st = db()->prepare(
    'SELECT p.company_id, c.name_ko AS k, COUNT(*) AS cnt,
            COALESCE(SUM(p.revenue),0) AS revenue,
            COALESCE(SUM(p.cost),0)    AS cost,
            COALESCE(SUM(p.profit),0)  AS profit ' . $base . '
     GROUP BY p.company_id ORDER BY profit DESC LIMIT 100');
$st->execute([$eid, $from, $to]);
$byCompany = $st->fetchAll();

// 이익률이 낮거나 적자인 전표 — 먼저 봐야 하는 것
$st = db()->prepare(
    'SELECT s.awb_no AS k, s.voucher_date, c.name_ko, 1 AS cnt,
            p.revenue, p.cost, p.profit, p.profit_rate ' . $base . '
       AND p.cost > 0
     ORDER BY p.profit ASC LIMIT 30');
$st->execute([$eid, $from, $to]);
$worst = $st->fetchAll();

$rows = $tab === 'company' ? $byCompany : ($tab === 'voucher' ? $worst : $byMonth);

$tot = ['revenue' => 0, 'cost' => 0, 'profit' => 0, 'cnt' => 0];
foreach ($byMonth as $r) {
    $tot['revenue'] += $r['revenue'];
    $tot['cost']    += $r['cost'];
    $tot['profit']  += $r['profit'];
    $tot['cnt']     += $r['cnt'];
}
// 업체 상세 — 합계는 업체별 표의 그 줄과 같은 조건으로 셉니다 (상위 100곳 밖의 업체도 나오게 따로 계산)
$detail = [];
$buys   = [];      // 전표 id => 매입 내역
$noCost = 0;
$per    = 50;
$page   = 1;
if ($company) {
    $args = [$eid, $from, $to, (int)$company['id']];
    $st = db()->prepare(
        'SELECT COUNT(*) AS cnt, COALESCE(SUM(p.revenue),0) AS revenue, COALESCE(SUM(p.cost),0) AS cost,
                COALESCE(SUM(p.profit),0) AS profit,
                COALESCE(SUM(CASE WHEN p.cost = 0 THEN 1 ELSE 0 END),0) AS no_cost ' . $base . ' AND p.company_id = ?');
    $st->execute($args);
    $tot    = $st->fetch();
    $noCost = (int)$tot['no_cost'];
    $page   = min(max(1, (int)query('page', '1')), max(1, (int)ceil((int)$tot['cnt'] / $per)));
    $st = db()->prepare(
        'SELECT s.id, s.awb_no, s.voucher_date, s.trade_type, s.dest_city, s.charge_weight, ca.code AS carrier,
                p.revenue, p.cost, p.profit
           FROM v_shipment_profit p
           JOIN shipments s ON s.id = p.shipment_id
           LEFT JOIN carriers ca ON ca.id = s.carrier_id
          WHERE p.business_entity_id = ? AND p.voucher_date BETWEEN ? AND ?
            AND s.deleted_at IS NULL AND p.company_id = ?
          ORDER BY ' . $SORTS[$sort][1] . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per));
    $st->execute($args);
    $detail = $st->fetchAll();
    if ($detail) {
        $ids = array_map('intval', array_column($detail, 'id'));
        $st = db()->prepare('SELECT shipment_id, vendor_name, supply_amount FROM purchases
                              WHERE deleted_at IS NULL AND shipment_id IN ('
                            . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
        $st->execute($ids);
        foreach ($st->fetchAll() as $b) { $buys[(int)$b['shipment_id']][] = $b; }
    }
}
$rate = $tot['revenue'] > 0 ? $tot['profit'] / $tot['revenue'] * 100 : null;

// 매입이 하나도 없으면 손익이 매출과 같아져 오해를 부릅니다. 그걸 알려줍니다
$st = db()->prepare('SELECT COUNT(*) FROM purchases
                      WHERE business_entity_id = ? AND deleted_at IS NULL
                        AND purchase_date BETWEEN ? AND ?');
$st->execute([$eid, $from, $to]);
$purCnt = (int)$st->fetchColumn();

$maxAbs = 0.0;
foreach ($rows as $r) {
    $maxAbs = max($maxAbs, abs((float)$r['profit']));
}

// 쇼핑몰 손익 — 쿠팡 · 스마트스토어 · 카페24 (상품 · 재고 · 순이익 과 같은 계산). 운송 전표와 따로 봅니다
$shopPf = null;
if (!$company && route_can_view('shop_products')) {
    require_once APP_DIR . '/shop_biz.php';
    try {
        shop_biz_ensure_schema();
        $shopPf = shop_profit($from, $to);
        $st = db()->prepare("SELECT DATE_FORMAT(ordered_at, '%Y-%m') AS ym FROM shop_orders
                              WHERE ordered_at >= ? AND ordered_at < DATE_ADD(?, INTERVAL 1 DAY) GROUP BY ym ORDER BY ym");
        $st->execute([$from, $to]);
        $shopMonths = [];
        foreach ($st->fetchAll() as $m) {
            $mf = max($from, $m['ym'] . '-01');
            $mt = min($to, date('Y-m-t', strtotime($m['ym'] . '-01')));
            $shopMonths[$m['ym']] = shop_profit($mf, $mt)['total'];
        }
    } catch (PDOException $e) {
        error_log('손익관리 쇼핑몰 손익 실패: ' . $e->getMessage());
        $shopPf = null;
    }
}

layout_head('손익관리', 'profit');
?>
<div class="head">
  <h1>손익관리</h1>
  <div class="crumb">회계관리 &gt; 손익관리</div>
</div>

<?php if ($purCnt === 0): ?>
  <div class="msg err">이 기간에 <b>매입이 한 건도 없습니다.</b> 그래서 이익이 매출과 같게 나옵니다.
    실제 손익을 보려면 <a href="?p=purchases">매입관리</a>에서 운송사 정산액을 먼저 넣으세요.</div>
<?php endif; ?>

<div class="card"><div class="cb">
  <form class="f" method="get" style="align-items:flex-end">
    <input type="hidden" name="p" value="profit">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <div class="fw w1"><label for="from">시작일</label>
      <input type="date" id="from" name="from" value="<?= h($from) ?>"></div>
    <div class="fw w1"><label for="to">종료일</label>
      <input type="date" id="to" name="to" value="<?= h($to) ?>"></div>
    <?php if ($company): ?>
      <input type="hidden" name="company" value="<?= (int)$company['id'] ?>">
      <input type="hidden" name="sort" value="<?= h($sort) ?>">
    <?php endif; ?>
    <button class="btn">조회</button>
  </form>
</div></div>

<div class="kpis">
  <div class="kpi"><div class="lab">매출 (공급가액)</div>
    <div class="val tnum" style="color:#2a78d6"><?= money($tot['revenue']) ?></div>
    <div class="sub tnum">전표 <?= money($tot['cnt']) ?> 건</div></div>
  <div class="kpi"><div class="lab">매입</div>
    <div class="val tnum" style="color:#eb6834"><?= money($tot['cost']) ?></div>
    <div class="sub tnum"><?= $company ? '매입 없는 전표 ' . money($noCost) . ' 건' : '매입 ' . money($purCnt) . ' 건' ?></div></div>
  <div class="kpi"><div class="lab">이익</div>
    <div class="val tnum" style="color:<?= $tot['profit'] < 0 ? 'var(--err-fg)' : '#1baf7a' ?>">
      <?= money($tot['profit']) ?></div>
    <div class="sub tnum">이익률 <?= $rate === null ? '-' : number_format($rate, 1) . '%' ?></div></div>
</div>

<?php if ($company):
    $canShip = route_can_view('shipment_form');
    $dUrl = fn(string $so, int $pg): string => h('?' . http_build_query(['p' => 'profit', 'tab' => 'company',
        'company' => (int)$company['id'], 'from' => $from, 'to' => $to, 'sort' => $so, 'page' => $pg]));
?>
<div class="card">
  <div class="ch" style="flex-wrap:wrap;gap:6px"><?= h($company['name_ko']) ?>
    <span style="font-weight:400;color:var(--ink3)">건별 손익 · <?= h($from) ?> ~ <?= h($to) ?></span>
    <span style="margin-left:auto;display:flex;flex-wrap:wrap;gap:6px">
      <?php foreach ($SORTS as $sk => $sv): ?>
        <a class="btn sm<?= $sort === $sk ? ' pri' : '' ?>" href="<?= $dUrl($sk, 1) ?>"><?= h($sv[0]) ?></a>
      <?php endforeach; ?>
      <a class="btn sm" href="?p=profit&amp;tab=company&amp;from=<?= h($from) ?>&amp;to=<?= h($to) ?>">업체 목록으로</a>
    </span></div>
  <?php if ($noCost > 0): ?>
    <div class="cb" style="font-size:12px;color:var(--err-fg)">매입을 넣지 않은 전표가 <?= money($noCost) ?>건 있습니다. 그 전표는 매출이 그대로 이익으로 잡힙니다.</div>
  <?php endif; ?>
  <?php if (!$detail): ?>
    <div class="empty">이 기간에 전표가 없습니다.</div>
  <?php else: ?>
  <table>
    <thead><tr>
      <th style="width:100px">전표일</th><th style="width:150px">AWB</th>
      <th class="c" style="width:70px">운송사</th><th class="c" style="width:60px">구분</th>
      <th style="width:120px">도착지</th><th class="r" style="width:75px">중량</th>
      <th class="r" style="width:115px">매출</th><th class="r" style="width:115px">매입</th>
      <th style="width:200px">매입 내역</th>
      <th class="r" style="width:115px">이익</th><th class="r" style="width:80px">이익률</th>
    </tr></thead>
    <tbody>
    <?php foreach ($detail as $r):
      $rv = (float)$r['revenue']; $pr = (float)$r['profit'];
      $pct = $rv > 0 ? $pr / $rv * 100 : null;
      $list = $buys[(int)$r['id']] ?? [];
    ?>
      <tr>
        <td class="tnum"><?= h($r['voucher_date']) ?></td>
        <td class="tnum" style="font-weight:600"><?php if ($canShip): ?><a href="?p=shipment_form&amp;id=<?= (int)$r['id'] ?>"><?= h($r['awb_no']) ?></a><?php
            else: ?><?= h($r['awb_no']) ?><?php endif; ?></td>
        <td class="c"><?= h($r['carrier']) ?></td>
        <td class="c"><?= $r['trade_type'] === 'IMPORT' ? '수입' : '수출' ?></td>
        <td style="font-size:12px"><?= h($r['dest_city']) ?></td>
        <td class="r tnum"><?= $r['charge_weight'] !== null ? h(rtrim(rtrim(number_format((float)$r['charge_weight'], 2), '0'), '.')) : '-' ?></td>
        <td class="r tnum"><?= money($rv) ?></td>
        <td class="r tnum"><?= money($r['cost']) ?></td>
        <td style="font-size:12px;color:var(--ink2)"><?php if (!$list): ?><span class="badge b-err">매입 없음</span><?php endif; ?>
          <?php foreach ($list as $b): ?><div><?= h($b['vendor_name']) ?> <span class="tnum"><?= money($b['supply_amount']) ?></span></div><?php endforeach; ?></td>
        <td class="r tnum" style="font-weight:700;color:<?= $pr < 0 ? 'var(--err-fg)' : 'var(--ink)' ?>"><?= money($pr) ?></td>
        <td class="r tnum" style="color:<?= $pct !== null && $pct < 10 ? 'var(--err-fg)' : 'var(--ink2)' ?>"><?= $pct === null ? '-' : number_format($pct, 1) . '%' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="pager">
    <span>전체 <b class="tnum"><?= money($tot['cnt']) ?></b> 건 ·
      <span class="tnum"><?= money(($page - 1) * $per + 1) ?>–<?= money(min($page * $per, (int)$tot['cnt'])) ?></span></span>
    <div class="right">
      <?php if ($page > 1): ?><a class="btn sm" href="<?= $dUrl($sort, $page - 1) ?>">이전</a><?php endif; ?>
      <?php if ($page * $per < (int)$tot['cnt']): ?><a class="btn sm" href="<?= $dUrl($sort, $page + 1) ?>">다음</a><?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php else: ?>
<div class="card">
  <div class="ch">
    <?php $qs = '&amp;from=' . h($from) . '&amp;to=' . h($to); ?>
    <a class="btn sm<?= $tab==='month'?' pri':'' ?>"   href="?p=profit&amp;tab=month<?= $qs ?>">월별</a>
    <a class="btn sm<?= $tab==='company'?' pri':'' ?>" href="?p=profit&amp;tab=company<?= $qs ?>">업체별</a>
    <a class="btn sm<?= $tab==='voucher'?' pri':'' ?>" href="?p=profit&amp;tab=voucher<?= $qs ?>">이익 낮은 전표</a>
    <span style="margin-left:auto;font-weight:400;color:var(--ink3)">
      <?= h($from) ?> ~ <?= h($to) ?></span>
  </div>
  <?php if (!$rows): ?>
    <div class="empty">이 기간에 자료가 없습니다.</div>
  <?php else: ?>
  <table>
    <thead><tr>
      <th style="width:180px"><?= $tab==='month' ? '월' : ($tab==='company' ? '업체' : 'AWB') ?></th>
      <?php if ($tab==='voucher'): ?>
        <th style="width:100px">전표일</th><th style="width:150px">거래처</th>
      <?php else: ?>
        <th class="r" style="width:70px">건수</th>
      <?php endif; ?>
      <th class="r" style="width:130px">매출</th>
      <th class="r" style="width:130px">매입</th>
      <th class="r" style="width:130px">이익</th>
      <th class="r" style="width:80px">이익률</th>
      <th style="width:200px">이익 크기</th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
      $pr = (float)$r['profit'];
      $rv = (float)$r['revenue'];
      $pct = $rv > 0 ? $pr / $rv * 100 : null;
      $w = $maxAbs > 0 ? round(abs($pr) / $maxAbs * 150) : 0;
    ?>
      <tr>
        <td style="font-weight:600"><?php if ($tab === 'company'): ?><a href="?p=profit&amp;tab=company&amp;company=<?= (int)$r['company_id'] ?><?= $qs ?>" title="이 업체의 건별 손익 보기"><?= h($r['k']) ?></a><?php
            else: ?><?= h($r['k']) ?><?php endif; ?></td>
        <?php if ($tab==='voucher'): ?>
          <td class="tnum"><?= h($r['voucher_date']) ?></td>
          <td><?= h($r['name_ko']) ?></td>
        <?php else: ?>
          <td class="r tnum"><?= money($r['cnt']) ?></td>
        <?php endif; ?>
        <td class="r tnum"><?= money($rv) ?></td>
        <td class="r tnum"><?= money($r['cost']) ?></td>
        <td class="r tnum" style="font-weight:700;color:<?= $pr < 0 ? 'var(--err-fg)' : 'var(--ink)' ?>">
          <?= money($pr) ?></td>
        <td class="r tnum" style="color:<?= $pct !== null && $pct < 10 ? 'var(--err-fg)' : 'var(--ink2)' ?>">
          <?= $pct === null ? '-' : number_format($pct, 1) . '%' ?></td>
        <td><div class="barwrap">
          <div class="bar" style="width:<?= $w ?>px;background:<?= $pr < 0 ? '#eb6834' : '#1baf7a' ?>"></div>
          <?php if ($pr < 0): ?>
            <span class="badge b-err">적자</span>
          <?php endif; ?>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="pager">
    <span>
      <?php if ($tab === 'voucher'): ?>
        매입이 등록된 전표만 나옵니다. 이익이 낮은 순서입니다.
      <?php else: ?>
        막대는 이익 크기입니다. <span style="color:#1baf7a;font-weight:700">초록</span>은 이익,
        <span style="color:#eb6834;font-weight:700">주황</span>은 적자입니다.
        <?= $tab === 'company' ? '업체 이름을 누르면 건별로 볼 수 있습니다.' : '' ?>
      <?php endif; ?>
    </span>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($shopPf && $shopPf['total']['sales'] > 0): $sp = $shopPf['total']; ?>
<div class="card">
  <div class="ch">쇼핑몰 손익 (쿠팡 · 스마트스토어 · 카페24)
    <span style="font-weight:400;color:var(--ink3);font-size:12px">운송 전표와 별도 · 사업자 구분 없이 쇼핑몰 전체 · 광고비는 추정</span>
    <a class="btn sm" style="margin-left:auto" href="?p=shop_products&amp;tab=profit&amp;from=<?= h($from) ?>&amp;to=<?= h($to) ?>">상품별 보기</a></div>
  <?php if ($shopPf['missing_cost'] > 0): ?><div class="cb" style="font-size:12px;color:var(--err-fg)">원가를 넣지 않은 상품 <?= (int)$shopPf['missing_cost'] ?>개 — 이익이 실제보다 크게 나옵니다.</div><?php endif; ?>
  <table>
    <thead><tr><th style="width:180px">월</th><th class="r">매출</th><th class="r">원가</th><th class="r">수수료 · 배송</th><th class="r">광고비</th><th class="r">순이익</th><th class="r">이익률</th></tr></thead>
    <tbody>
    <?php foreach ($shopMonths as $ym => $m): ?>
      <tr><td class="tnum"><?= h($ym) ?></td><td class="r tnum"><?= money($m['sales']) ?></td><td class="r tnum"><?= money($m['cost']) ?></td>
        <td class="r tnum"><?= money($m['fee'] + $m['ship']) ?></td><td class="r tnum"><?= money($m['ad']) ?></td>
        <td class="r tnum" style="font-weight:700;color:<?= $m['profit'] < 0 ? 'var(--err-fg)' : '#1baf7a' ?>"><?= money($m['profit']) ?></td>
        <td class="r tnum"><?= h($m['margin']) ?>%</td></tr>
    <?php endforeach; ?>
      <tr style="font-weight:700"><td>합계</td><td class="r tnum"><?= money($sp['sales']) ?></td><td class="r tnum"><?= money($sp['cost']) ?></td>
        <td class="r tnum"><?= money($sp['fee'] + $sp['ship']) ?></td><td class="r tnum"><?= money($sp['ad']) ?></td>
        <td class="r tnum" style="color:<?= $sp['profit'] < 0 ? 'var(--err-fg)' : '#1baf7a' ?>"><?= money($sp['profit']) ?></td>
        <td class="r tnum"><?= h($sp['margin']) ?>%</td></tr>
    </tbody>
  </table>
  <div class="cb" style="font-size:12px;color:var(--ink2)">운송 + 쇼핑몰 합계 이익: <b class="tnum"><?= money($tot['profit'] + $sp['profit']) ?></b>원</div>
</div>
<?php endif; ?>
<?php layout_foot();
