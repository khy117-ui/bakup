<?php
/**
 * 해외운송비 카드결제 (토스페이먼츠)
 *   준비  POST pay.php?act=prepare   amount, payer, phone, email, ref_no  → 주문 만들고 결제창에 넘길 값 돌려줌
 *   승인  POST pay.php?act=confirm   paymentKey, orderId, amount          → 토스페이먼츠 결제 승인 API 호출 · 기록
 *   설정  GET  pay.php?act=config                                         → 카드결제를 쓸 수 있는지
 *
 * 서버 환경변수 (AI SPACE 콘솔에서 넣음 — 코드 · 저장소에 키를 두지 않음)
 *   TOSS_CLIENT_KEY   클라이언트 키 (test_ck_… / live_ck_…)  — 결제창용, 브라우저에 보여도 되는 값
 *   TOSS_SECRET_KEY   시크릿 키   (test_sk_… / live_sk_…)  — 승인용, 서버에만
 *   TOSS_TAXFREE_ALL  1 이면 결제금액 전체를 taxFreeAmount 로 넘겨 부가세 0원으로 승인 요청
 *                     (토스페이먼츠와 복합과세 · 면세 금액 지정이 되는 계약일 때만. 영세율 처리 방식은 토스와 세무사 확인 후 켜기)
 *
 * 물류(국제운송) 매출이라 기록은 모두 tax_type='영세율' 로 남깁니다. 표: pay_order (ERP 의 [홈페이지 카드결제] 화면에서 봄)
 */
declare(strict_types=1);
require __DIR__ . '/../includes/db.php';

const PAY_MIN = 100;
const PAY_MAX = 10000000;

function pay_cfg(): array
{
    $ck = trim((string) getenv('TOSS_CLIENT_KEY'));
    $sk = trim((string) getenv('TOSS_SECRET_KEY'));
    return [
        'client' => $ck,
        'secret' => $sk,
        'ready'  => $ck !== '' && $sk !== '',
        'test'   => str_starts_with($ck, 'test_'),
        'taxfree_all' => getenv('TOSS_TAXFREE_ALL') === '1',
    ];
}

function pay_init(PDO $pdo): void
{
    if (board_is_mysql($pdo)) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS pay_order (
            id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            order_id     VARCHAR(64)  NOT NULL,
            amount       INT UNSIGNED NOT NULL,
            tax_free     INT UNSIGNED NOT NULL DEFAULT 0,
            tax_type     VARCHAR(10)  NOT NULL DEFAULT '영세율',
            payer        VARCHAR(50)  NOT NULL,
            phone        VARCHAR(30)  NOT NULL,
            email        VARCHAR(120) NULL,
            ref_no       VARCHAR(60)  NULL COMMENT '운송장 · 청구서 번호 (고객 입력)',
            status       VARCHAR(12)  NOT NULL DEFAULT 'READY' COMMENT 'READY / DONE / FAILED',
            payment_key  VARCHAR(200) NULL,
            method       VARCHAR(30)  NULL,
            card_company VARCHAR(30)  NULL,
            vat          INT          NULL,
            approved_at  DATETIME     NULL,
            receipt_url  VARCHAR(500) NULL,
            fail_reason  VARCHAR(300) NULL,
            is_test      TINYINT(1)   NOT NULL DEFAULT 0,
            ip           VARCHAR(45)  NULL,
            created_at   DATETIME     NOT NULL,
            updated_at   DATETIME     NOT NULL,
            UNIQUE KEY uk_order (order_id),
            KEY ix_status (status, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='홈페이지 해외운송비 카드결제'");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS pay_order (
            id INTEGER PRIMARY KEY AUTOINCREMENT, order_id TEXT NOT NULL UNIQUE, amount INTEGER NOT NULL,
            tax_free INTEGER NOT NULL DEFAULT 0, tax_type TEXT NOT NULL DEFAULT '영세율', payer TEXT NOT NULL, phone TEXT NOT NULL,
            email TEXT NULL, ref_no TEXT NULL, status TEXT NOT NULL DEFAULT 'READY', payment_key TEXT NULL, method TEXT NULL,
            card_company TEXT NULL, vat INTEGER NULL, approved_at TEXT NULL, receipt_url TEXT NULL, fail_reason TEXT NULL,
            is_test INTEGER NOT NULL DEFAULT 0, ip TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
    }
}

/** 토스페이먼츠 결제 승인 API. [HTTP 코드, 응답 배열, 오류] */
function toss_confirm(string $secret, string $paymentKey, string $orderId, int $amount): array
{
    $ch = curl_init('https://api.tosspayments.com/v1/payments/confirm');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'Authorization: Basic ' . base64_encode($secret . ':'),
            'Content-Type: application/json',
            'Idempotency-Key: ' . $orderId,           // 같은 주문을 두 번 승인 요청해도 한 번만 처리
        ],
        CURLOPT_POSTFIELDS => json_encode(['paymentKey' => $paymentKey, 'orderId' => $orderId, 'amount' => $amount]),
    ]);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $res === false ? curl_error($ch) : '';
    curl_close($ch);
    $data = is_string($res) ? json_decode($res, true) : null;
    return [$code, is_array($data) ? $data : [], $err];
}

$cfg = pay_cfg();
$act = $_GET['act'] ?? '';

if ($act === 'config') {
    board_json(['ready' => $cfg['ready'], 'test' => $cfg['test']]);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    board_json(['error' => '잘못된 요청입니다.'], 405);
}
if (!$cfg['ready']) {
    board_json(['error' => '카드결제를 준비하고 있습니다. 계좌이체를 이용하시거나 고객센터(02-6929-0666)로 문의해 주세요.'], 503);
}
try {
    $pdo = board_db();
    pay_init($pdo);
} catch (Throwable $e) {
    board_json(['error' => 'DB 연결에 실패했습니다.'], 503);
}

/* ---------- 결제 준비: 주문 만들기 ---------- */
if ($act === 'prepare') {
    if (!empty($_POST['website'])) {                     // 스팸 봇용 숨김 필드
        board_json(['error' => '잘못된 요청입니다.'], 400);
    }
    $amount = (int) preg_replace('/\D/', '', (string) ($_POST['amount'] ?? ''));
    $payer = trim((string) ($_POST['payer'] ?? ''));
    $phone = preg_replace('/[^0-9\-]/', '', (string) ($_POST['phone'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $ref = trim((string) ($_POST['ref_no'] ?? ''));
    if ($amount < PAY_MIN || $amount > PAY_MAX) {
        board_json(['error' => '결제 금액은 ' . number_format(PAY_MIN) . '원 ~ ' . number_format(PAY_MAX) . '원으로 입력해 주세요.'], 400);
    }
    if ($payer === '' || mb_strlen($payer) > 50) {
        board_json(['error' => '결제자 이름(또는 회사명)을 입력해 주세요.'], 400);
    }
    if (strlen(preg_replace('/\D/', '', $phone)) < 9) {
        board_json(['error' => '연락처를 입력해 주세요.'], 400);
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        board_json(['error' => '이메일 형식을 확인해 주세요.'], 400);
    }
    // 같은 IP 에서 10분에 10건 넘게 만들지 못하게
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $since = date('Y-m-d H:i:s', time() - 600);
    $st = $pdo->prepare('SELECT COUNT(*) FROM pay_order WHERE ip = ? AND created_at >= ?');
    $st->execute([$ip, $since]);
    if ((int) $st->fetchColumn() >= 10) {
        board_json(['error' => '잠시 후 다시 시도해 주세요.'], 429);
    }
    $orderId = 'GP' . date('ymdHis') . strtoupper(bin2hex(random_bytes(4)));
    $taxFree = $cfg['taxfree_all'] ? $amount : 0;
    $now = board_now();
    $pdo->prepare('INSERT INTO pay_order (order_id, amount, tax_free, tax_type, payer, phone, email, ref_no, status, is_test, ip, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$orderId, $amount, $taxFree, '영세율', mb_substr($payer, 0, 50), mb_substr($phone, 0, 30),
                   $email !== '' ? mb_substr($email, 0, 120) : null, $ref !== '' ? mb_substr($ref, 0, 60) : null,
                   'READY', $cfg['test'] ? 1 : 0, $ip, $now, $now]);
    board_json([
        'clientKey' => $cfg['client'],
        'orderId' => $orderId,
        'orderName' => '해외운송비' . ($ref !== '' ? ' (' . mb_substr($ref, 0, 30) . ')' : ''),
        'amount' => $amount,
        'taxFreeAmount' => $taxFree,
        'customerName' => mb_substr($payer, 0, 50),
        'customerMobilePhone' => preg_replace('/\D/', '', $phone),
        'customerEmail' => $email,
        'test' => $cfg['test'],
    ]);
}

/* ---------- 결제 승인: 결제창에서 돌아온 값 확인 후 토스에 승인 요청 ---------- */
if ($act === 'confirm') {
    $paymentKey = (string) ($_POST['paymentKey'] ?? '');
    $orderId = (string) ($_POST['orderId'] ?? '');
    $amount = (int) ($_POST['amount'] ?? 0);
    if ($paymentKey === '' || !preg_match('/^GP\d{12}[0-9A-F]{8}$/', $orderId)) {
        board_json(['error' => '잘못된 결제 정보입니다.'], 400);
    }
    $st = $pdo->prepare('SELECT * FROM pay_order WHERE order_id = ?');
    $st->execute([$orderId]);
    $o = $st->fetch();
    if (!$o) {
        board_json(['error' => '주문을 찾을 수 없습니다.'], 404);
    }
    if ($o['status'] === 'DONE') {                       // 새로고침 등으로 다시 들어온 경우
        board_json(['ok' => true, 'order' => ['orderId' => $orderId, 'amount' => (int) $o['amount'], 'approvedAt' => $o['approved_at'],
                    'receiptUrl' => $o['receipt_url'], 'method' => $o['method'], 'payer' => $o['payer']]]);
    }
    if ((int) $o['amount'] !== $amount) {                // 결제창에서 금액을 바꿔치기한 경우
        $pdo->prepare("UPDATE pay_order SET status='FAILED', fail_reason=?, updated_at=? WHERE id=?")
            ->execute(['금액 불일치 (요청 ' . $amount . ')', board_now(), $o['id']]);
        board_json(['error' => '결제 금액이 주문과 다릅니다. 결제가 승인되지 않았습니다.'], 400);
    }
    [$code, $d, $err] = toss_confirm($cfg['secret'], $paymentKey, $orderId, $amount);
    $now = board_now();
    if ($code === 200 && ($d['status'] ?? '') === 'DONE') {
        $at = isset($d['approvedAt']) ? date('Y-m-d H:i:s', strtotime((string) $d['approvedAt'])) : $now;
        $pdo->prepare("UPDATE pay_order SET status='DONE', payment_key=?, method=?, card_company=?, vat=?, approved_at=?, receipt_url=?, fail_reason=NULL, updated_at=? WHERE id=?")
            ->execute([$paymentKey, mb_substr((string) ($d['method'] ?? ''), 0, 30), mb_substr((string) ($d['card']['issuerCode'] ?? ''), 0, 30),
                       isset($d['vat']) ? (int) $d['vat'] : null, $at, $d['receipt']['url'] ?? null, $now, $o['id']]);
        board_json(['ok' => true, 'order' => ['orderId' => $orderId, 'amount' => $amount, 'approvedAt' => $at,
                    'receiptUrl' => $d['receipt']['url'] ?? null, 'method' => $d['method'] ?? '', 'payer' => $o['payer'],
                    'vat' => $d['vat'] ?? null]]);
    }
    $reason = $err !== '' ? $err : (string) ($d['message'] ?? ('HTTP ' . $code));
    $pdo->prepare("UPDATE pay_order SET status='FAILED', payment_key=?, fail_reason=?, updated_at=? WHERE id=?")
        ->execute([$paymentKey, mb_substr($reason, 0, 300), $now, $o['id']]);
    board_json(['error' => '결제 승인에 실패했습니다: ' . $reason], 400);
}

/* ---------- 결제창에서 취소 · 실패로 돌아온 경우 기록 ---------- */
if ($act === 'fail') {
    $orderId = (string) ($_POST['orderId'] ?? '');
    $msg = mb_substr((string) ($_POST['message'] ?? ''), 0, 300);
    if (preg_match('/^GP\d{12}[0-9A-F]{8}$/', $orderId)) {
        $pdo->prepare("UPDATE pay_order SET status='FAILED', fail_reason=?, updated_at=? WHERE order_id=? AND status='READY'")
            ->execute([$msg, board_now(), $orderId]);
    }
    board_json(['ok' => true]);
}

board_json(['error' => '알 수 없는 요청입니다.'], 400);
