<?php
declare(strict_types=1);

// 웹에서 직접 열면 실행되지 않게 막습니다 (nginx 면 .htaccess 가 무시됩니다)
if (!defined('APP_DIR')) { http_response_code(403); exit('Forbidden'); }

require_once APP_DIR . '/dbbackup.php';

/**
 * DB 백업 → GitHub 비공개 저장소.
 *   · AI SPACE 처럼 서버에 NAS · cron 이 없는 환경용. 덤프(gzip)를 GitHub Contents API 로 올립니다.
 *   · 하루 한 번 — ERP 화면이 열려 있으면 자동 작업(track_tick)이 24시간 지난 걸 보고 돌립니다. [지금 백업] 버튼도 있음
 *   · 파일: db/goodpost_erp_YYYYMMDD_HHMM.sql.gz (날짜별, 보관 개수 넘으면 오래된 것 삭제) + db/latest.sql.gz (항상 최신)
 *   · 설정은 서버 환경변수로만 받습니다 (토큰이 DB · 코드에 남지 않게):
 *       GP_BACKUP_GITHUB_REPO   = owner/repo        (예 khy117-ui/goodpost-erp-backup — 반드시 비공개 저장소)
 *       GP_BACKUP_GITHUB_TOKEN  = fine-grained PAT  (그 저장소 Contents: Read and write 권한만)
 *       GP_BACKUP_GITHUB_BRANCH = main (선택)        GP_BACKUP_GITHUB_KEEP = 30 (선택, 날짜별 파일 보관 개수)
 *   · 저장소가 공개(public)면 올리지 않습니다 — 덤프에 거래처 · 금액 · 비밀번호 해시가 들어 있습니다.
 *   · 복구: 파일을 내려받아 gunzip 후 mysql 에 넣기 (백업 화면 '되살리는 순서' 참고)
 */

function gitbackup_cfg(): array
{
    $repo = trim((string)getenv('GP_BACKUP_GITHUB_REPO'));
    $token = trim((string)getenv('GP_BACKUP_GITHUB_TOKEN'));
    return [
        'repo'   => $repo,
        'token'  => $token,
        'branch' => trim((string)getenv('GP_BACKUP_GITHUB_BRANCH')) ?: 'main',
        'keep'   => max(3, (int)(getenv('GP_BACKUP_GITHUB_KEEP') ?: 30)),
        'dir'    => 'db',
        'on'     => $repo !== '' && preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) === 1 && $token !== '',
    ];
}

/** GitHub API 호출. [HTTP 코드, 응답(JSON 디코드), 오류 문자열] */
function gitbackup_api(string $method, string $path, ?array $json = null, int $timeout = 60): array
{
    $c = gitbackup_cfg();
    if (!function_exists('curl_init')) { return [0, null, 'PHP curl 확장이 없습니다']; }
    $ch = curl_init('https://api.github.com' . $path);
    $headers = ['Accept: application/vnd.github+json', 'Authorization: Bearer ' . $c['token'],
                'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: goodpost-erp-backup'];
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers];
    if ($json !== null) {
        $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $opt[CURLOPT_POSTFIELDS] = $body;
        $opt[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, $opt);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $res === false ? (string)curl_error($ch) : '';
    curl_close($ch);
    $data = $res !== false && $res !== '' ? json_decode((string)$res, true) : null;
    if ($err === '' && $code >= 400) { $err = (string)($data['message'] ?? ('HTTP ' . $code)); }
    return [$code, $data, $err];
}

/** 저장소가 비공개인지 확인. [ok, 설명] */
function gitbackup_check(): array
{
    $c = gitbackup_cfg();
    if (!$c['on']) { return [false, '환경변수 GP_BACKUP_GITHUB_REPO · GP_BACKUP_GITHUB_TOKEN 이 설정되지 않았습니다']; }
    [$code, $d, $err] = gitbackup_api('GET', '/repos/' . $c['repo'], null, 20);
    if ($code !== 200) { return [false, '저장소에 접근할 수 없습니다 (' . ($err ?: 'HTTP ' . $code) . ') — 저장소 이름과 토큰 권한(Contents: Read and write)을 확인하세요']; }
    if (empty($d['private'])) { return [false, '저장소 ' . $c['repo'] . ' 가 공개(public)입니다. 업무 자료가 담기므로 비공개 저장소여야 합니다']; }
    $perm = $d['permissions']['push'] ?? null;
    if ($perm === false) { return [false, '토큰에 이 저장소의 쓰기(Contents: Read and write) 권한이 없습니다']; }
    return [true, $c['repo'] . ' (비공개) · 브랜치 ' . $c['branch']];
}

/** 파일 올리기(있으면 덮어씀). [ok, 설명] */
function gitbackup_put(string $path, string $bytes, string $message): array
{
    $c = gitbackup_cfg();
    $url = '/repos/' . $c['repo'] . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $path)));
    [$code, $cur] = gitbackup_api('GET', $url . '?ref=' . rawurlencode($c['branch']), null, 20);
    $body = ['message' => $message, 'content' => base64_encode($bytes), 'branch' => $c['branch']];
    if ($code === 200 && !empty($cur['sha'])) { $body['sha'] = $cur['sha']; }
    [$code, , $err] = gitbackup_api('PUT', $url, $body, 300);
    return [in_array($code, [200, 201], true), $err];
}

/** 날짜별 파일이 보관 개수를 넘으면 오래된 것부터 지움 */
function gitbackup_prune(): int
{
    $c = gitbackup_cfg();
    [$code, $list] = gitbackup_api('GET', '/repos/' . $c['repo'] . '/contents/' . $c['dir'] . '?ref=' . rawurlencode($c['branch']), null, 30);
    if ($code !== 200 || !is_array($list)) { return 0; }
    $dated = array_values(array_filter($list, fn($f) => ($f['type'] ?? '') === 'file' && preg_match('/^goodpost_erp_\d{8}_\d{4}\.sql\.gz$/', (string)$f['name'])));
    usort($dated, fn($a, $b) => strcmp((string)$b['name'], (string)$a['name']));   // 최신이 앞
    $n = 0;
    foreach (array_slice($dated, $c['keep']) as $f) {
        [$dc] = gitbackup_api('DELETE', '/repos/' . $c['repo'] . '/contents/' . $c['dir'] . '/' . rawurlencode((string)$f['name']),
                              ['message' => '오래된 백업 정리 ' . $f['name'], 'sha' => $f['sha'], 'branch' => $c['branch']], 60);
        if ($dc === 200) { $n++; }
    }
    return $n;
}

/** 백업 한 번 — 덤프해서 GitHub 에 올리고 db_backups 에 기록. [성공?, 설명] */
function gitbackup_run(string $by = 'auto'): array
{
    $pdo = db();
    dbbackup_ensure_table($pdo);
    $c = gitbackup_cfg();
    [$ok, $why] = gitbackup_check();
    if (!$ok) { return [false, $why]; }
    if (!(int)$pdo->query("SELECT GET_LOCK('gp_db_backup', 0)")->fetchColumn()) { return [false, '다른 백업이 진행 중입니다']; }
    @set_time_limit(900);
    $t0 = microtime(true);
    $name = 'goodpost_erp_' . date('Ymd_Hi') . '.sql.gz';
    $tmp = tempnam(sys_get_temp_dir(), 'gpdb');
    try {
        [$tn, $rn] = dbbackup_dump($tmp);
        $size = (int)filesize($tmp);
        $sha = (string)hash_file('sha256', $tmp);
        $bytes = (string)file_get_contents($tmp);
        $msg = 'DB 백업 ' . date('Y-m-d H:i') . ' · 표 ' . $tn . '개 · ' . number_format($rn) . '줄 · ' . $by;
        [$put, $err] = gitbackup_put($c['dir'] . '/' . $name, $bytes, $msg);
        if (!$put) { throw new RuntimeException('GitHub 업로드 실패 — ' . ($err ?: '알 수 없는 오류')); }
        gitbackup_put($c['dir'] . '/latest.sql.gz', $bytes, '최신 백업 갱신 (' . $name . ')');
        $pdo->prepare("INSERT INTO db_backups (file_name, nas_path, size_bytes, sha256, tables_n, rows_n, seconds, status, message, trigger_by)
                       VALUES (?,?,?,?,?,?,?,'OK',?,?)")
            ->execute([$name, 'github:' . $c['repo'] . '/' . $c['dir'] . '/' . $name, $size, $sha, $tn, $rn, (int)(microtime(true) - $t0),
                       '표 ' . $tn . '개 · ' . number_format($rn) . '줄 · GitHub', mb_substr($by, 0, 20)]);
        $pruned = gitbackup_prune();
        return [true, 'GitHub 백업 완료 — ' . $name . ' (' . number_format($size / 1048576, 2) . 'MB, 표 ' . $tn . '개 · ' . number_format($rn) . '줄)'
                      . ($pruned ? ' · 오래된 파일 ' . $pruned . '개 정리' : '')];
    } catch (Throwable $e) {
        error_log('GitHub DB 백업 실패: ' . $e->getMessage());
        $pdo->prepare("INSERT INTO db_backups (file_name, nas_path, status, message, seconds, trigger_by) VALUES (?, ?, 'FAIL', ?, ?, ?)")
            ->execute([$name, 'github:' . $c['repo'], mb_substr($e->getMessage(), 0, 500), (int)(microtime(true) - $t0), mb_substr($by, 0, 20)]);
        return [false, 'GitHub 백업 실패 — ' . $e->getMessage()];
    } finally {
        @unlink($tmp);
        $pdo->query("SELECT RELEASE_LOCK('gp_db_backup')");
    }
}

/** 자동 — 설정돼 있고 마지막 성공이 23시간 넘었으면 (실패는 3시간 뒤 다시) */
function gitbackup_due(PDO $pdo): bool
{
    if (!gitbackup_cfg()['on']) { return false; }
    dbbackup_ensure_table($pdo);
    $ok = $pdo->query("SELECT MAX(created_at) FROM db_backups WHERE status = 'OK' AND nas_path LIKE 'github:%'")->fetchColumn();
    $fail = $pdo->query("SELECT MAX(created_at) FROM db_backups WHERE status = 'FAIL' AND nas_path LIKE 'github:%'")->fetchColumn();
    if ($ok && strtotime((string)$ok) > time() - 23 * 3600) { return false; }
    if ($fail && strtotime((string)$fail) > time() - 3 * 3600) { return false; }
    return true;
}
