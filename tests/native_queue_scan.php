<?php
/**
 * Real V10 10.7.5 / MySQL 5.7 queue regression, isolated legacy fixture only.
 * --prepare creates 300 inert plugin-owned queue rows and two real HTTP withdrawals.
 * --run approves the first via the official API, simulates a lost local hook in
 * this plugin's own row, scans it at position 201, then rejects the second via
 * the official API and verifies that repeated scans never release it twice.
 * No official private table is written directly and no payout is requested.
 */
const QUEUE_ROOT = '/dev/shm/006idc-public-v10-remediation-20261210/10.7.5';
const QUEUE_DSN = 'mysql:host=127.0.0.1;port=18996;dbname=v10_public_legacy_fixture;charset=utf8mb4';
const QUEUE_BASE = 'http://127.0.0.1:18995';
const QUEUE_PREFIX = 'idcsmart_';

function qNeed($name) { $v = getenv($name); if ($v === false || $v === '') throw new RuntimeException('缺少 ' . $name); return $v; }
function qAssert($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function qTable($name) { qAssert((bool) preg_match('/^[a-z0-9_]+$/', $name), '非法表名'); return '`' . QUEUE_PREFIX . $name . '`'; }
function qOne($db, $sql, $values = []) { $s = $db->prepare($sql); $s->execute($values); return $s->fetch(PDO::FETCH_ASSOC); }
function qValue($db, $sql, $values = []) { $s = $db->prepare($sql); $s->execute($values); return $s->fetchColumn(); }
function qHttp($method, $path, $jwt, $body = null) {
    qAssert((bool) preg_match('#^/[A-Za-z0-9_/?=&-]+$#', $path), '非法路径');
    $c = curl_init(QUEUE_BASE . $path);
    $headers = ['Authorization: Bearer ' . $jwt, 'Accept: application/json', 'X-Requested-With: XMLHttpRequest'];
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false]);
    if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = curl_exec($c); $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    qAssert($code >= 200 && $code < 500 && is_array($json), '原生 HTTP 非 JSON 或失败：' . $code);
    return $json;
}
function qOk($result, $step) {
    qAssert((int) ($result['status'] ?? 0) === 200, $step . '：' . (string) ($result['msg'] ?? '未知失败'));
    return $result['data'] ?? [];
}
function qAccount($db, $client) {
    return qOne($db, 'SELECT withdrawable,withdraw_frozen,contribution_effective,debt FROM '
        . qTable('addon_idcsmart_client_level_benefit_account') . ' WHERE client_id=?', [$client]);
}
function qFlow($db, $client) {
    return qOne($db, 'SELECT COUNT(*) n,COALESCE(SUM(withdrawable_delta),0) w,COALESCE(SUM(frozen_delta),0) f,'
        . 'COALESCE(SUM(contribution_effective_delta),0) e FROM '
        . qTable('addon_idcsmart_client_level_benefit_flow') . ' WHERE client_id=?', [$client]);
}
function qConserved($db, $client, $withdrawable, $frozen) {
    $a = qAccount($db, $client); $f = qFlow($db, $client);
    qAssert($a && $f && abs((float) $a['withdrawable'] - $withdrawable) < .001
        && abs((float) $a['withdraw_frozen'] - $frozen) < .001
        && abs((float) $a['contribution_effective'] - 200) < .001
        && abs((float) $a['debt']) < .001
        && abs((float) $f['w'] - (float) $a['withdrawable']) < .001
        && abs((float) $f['f'] - (float) $a['withdraw_frozen']) < .001
        && abs((float) $f['e'] - (float) $a['contribution_effective']) < .001,
        '合成客户账户与流水不守恒');
    return (int) $f['n'];
}
function qRows($db, $client, $tag) {
    $s = $db->prepare('SELECT id,request_key,status,official_withdraw_id,amount,eligible_review_time FROM '
        . qTable('addon_idcsmart_client_level_withdraw') . ' WHERE client_id=? AND request_key LIKE ? ORDER BY id');
    $s->execute([$client, $tag . '-%']); return $s->fetchAll(PDO::FETCH_ASSOC);
}
function qOfficialCount($db, $client) {
    return (int) qValue($db, 'SELECT COUNT(*) FROM ' . qTable('addon_idcsmart_withdraw')
        . " WHERE client_id=? AND source='IdcsmartClientLevel'", [$client]);
}
function qBoot() {
    chdir(QUEUE_ROOT);
    require QUEUE_ROOT . '/config.php'; require QUEUE_ROOT . '/vendor/autoload.php';
    defined('IDCSMART_ROOT') || define('IDCSMART_ROOT', QUEUE_ROOT . '/');
    defined('WEB_ROOT') || define('WEB_ROOT', QUEUE_ROOT . '/public/');
    $app = new \think\App(); $app->debug(APP_DEBUG); $app->initialize();
    $database = \think\facade\Db::query('SELECT DATABASE() AS db');
    qAssert(($database[0]['db'] ?? '') === 'v10_public_legacy_fixture',
        '原类 Think Db 未连接独立旧等级库，停止扫描');
    $service = new ReflectionClass(\addon\idcsmart_client_level\model\WithdrawService::class);
    qAssert(strpos((string) realpath($service->getFileName()),
        QUEUE_ROOT . '/public/plugins/addon/idcsmart_client_level/') === 0,
        '扫描类不是隔离站已安装插件');
}
function qScan($method, $limit, $client) {
    return \addon\idcsmart_client_level\model\WithdrawService::$method($limit, $client);
}

try {
    $mode = $argv[1] ?? '';
    qAssert(in_array($mode, ['--prepare', '--run', '--inspect'], true), '用法: --prepare|--run|--inspect');
    qAssert(realpath(qNeed('ROOT')) === QUEUE_ROOT && is_file(QUEUE_ROOT . '/config.php'), 'ROOT 不是指定隔离站');
    qAssert(qNeed('LEGACY_TEST_DSN') === QUEUE_DSN, 'DSN 不是指定 18996 独立库');
    $client = (int) qNeed('LEGACY_QUEUE_CLIENT_ID'); $tag = qNeed('LEGACY_QUEUE_TAG');
    qAssert($client > 0 && (bool) preg_match('/^[A-Za-z0-9_-]{16,30}$/', $tag), '客户或标记无效');
    $db = new PDO(QUEUE_DSN, (string) (getenv('LEGACY_TEST_DB_USER') ?: ''),
        (string) (getenv('LEGACY_TEST_DB_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    qAssert($db->query('SELECT DATABASE()')->fetchColumn() === 'v10_public_legacy_fixture', '目标库不符');
    qAssert(qOne($db, 'SELECT id FROM ' . qTable('client') . ' WHERE id=?', [$client]), '客户不存在');
    $rows = qRows($db, $client, $tag);
    if ($mode === '--inspect') {
        $real = array_values(array_filter($rows, function ($r) use ($tag) {
            return in_array($r['request_key'], [$tag . '-sync', $tag . '-reject'], true);
        }));
        echo json_encode(['phase' => 'inspect', 'client_id' => $client, 'tagged_rows' => count($rows),
            'real' => $real, 'official_count' => qOfficialCount($db, $client),
            'account' => qAccount($db, $client), 'flow_count' => (int) qFlow($db, $client)['n']], JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    }
    $clientJwt = qNeed('LEGACY_QUEUE_CLIENT_JWT'); $adminJwt = qNeed('LEGACY_TEST_ADMIN_JWT');
    $methodId = (int) qNeed('LEGACY_TEST_OFFICIAL_METHOD_ID'); qAssert($methodId > 0, '官方方式 ID 无效');
    $adminPrefix = trim((string) (getenv('LEGACY_TEST_ADMIN_PREFIX') ?: 'admin'), '/');
    qAssert((bool) preg_match('/^[A-Za-z0-9_-]+$/', $adminPrefix), '后台路径非法');
    qAssert(qOne($db, 'SELECT id FROM ' . qTable('addon_idcsmart_withdraw_method') . ' WHERE id=?', [$methodId]), '官方方式不存在');
    $plugins = $db->query('SELECT name,status FROM ' . qTable('plugin')
        . " WHERE module='addon' AND name IN ('IdcsmartClientLevel','IdcsmartWithdraw')")->fetchAll(PDO::FETCH_KEY_PAIR);
    qAssert((int) ($plugins['IdcsmartClientLevel'] ?? 0) === 1 && (int) ($plugins['IdcsmartWithdraw'] ?? 0) === 1,
        '插件未在隔离库启用');
    $withdrawTable = qTable('addon_idcsmart_client_level_withdraw');
    if ($mode === '--prepare') {
        qAssert(!$rows && qOfficialCount($db, $client) === 0, '专用客户已有同来源提现，停止写入');
        qAssert((int) qValue($db, 'SELECT COUNT(*) FROM ' . $withdrawTable . ' WHERE client_id=?', [$client]) === 0,
            '专用客户已有本地申请，停止写入');
        qAssert((int) qValue($db, 'SELECT COUNT(*) FROM ' . qTable('addon_idcsmart_client_level_benefit_flow') . ' WHERE client_id=?', [$client]) === 0,
            '专用客户已有权益流水，停止写入');
        qAssert((int) qValue($db, 'SELECT COUNT(*) FROM ' . qTable('addon_idcsmart_withdraw')
            . ' WHERE id BETWEEN 2147000101 AND 2147000300') === 0,
            '队列占位 ID 与已有官方单冲突');
        $existing = qAccount($db, $client);
        qAssert(!$existing || ((float) $existing['withdrawable'] === 0.0 && (float) $existing['withdraw_frozen'] === 0.0
            && (float) $existing['contribution_effective'] === 0.0 && (float) $existing['debt'] === 0.0),
            '专用客户已有余额，停止写入');
        $now = time(); $future = $now + 30 * 86400;
        $before = ['pending'=>'0.00','unallocated'=>'0.00','withdrawable'=>'0.00','withdraw_frozen'=>'0.00',
            'contribution_source'=>'0.00','contribution_effective'=>'0.00','debt'=>'0.00'];
        $after = $before; $after['withdrawable'] = '200.00'; $after['contribution_source'] = '200.00';
        $after['contribution_effective'] = '200.00';
        $db->beginTransaction();
        try {
            if ($existing) {
                $s = $db->prepare('UPDATE ' . qTable('addon_idcsmart_client_level_benefit_account')
                    . " SET withdrawable='200.00',contribution_source='200.00',contribution_effective='200.00',update_time=? WHERE client_id=?");
                $s->execute([$now, $client]);
            } else {
                $s = $db->prepare('INSERT INTO ' . qTable('addon_idcsmart_client_level_benefit_account')
                    . " (client_id,withdrawable,contribution_source,contribution_effective,update_time) VALUES (?,'200.00','200.00','200.00',?)");
                $s->execute([$client, $now]);
            }
            $s = $db->prepare('INSERT INTO ' . qTable('addon_idcsmart_client_level_benefit_flow')
                . " (client_id,scene,ref_type,ref_id,idempotency_key,withdrawable_delta,contribution_source_delta,"
                . "contribution_effective_delta,balance_before,balance_after,extra,create_time)"
                . " VALUES (?,'fixture_queue_credit','fixture',0,?,'200.00','200.00','200.00',?,?,?,?)");
            $s->execute([$client, 'fixture:queue:' . $tag, json_encode($before), json_encode($after),
                json_encode(['fixture'=>$tag]), $now]);
            $insert = $db->prepare('INSERT INTO ' . $withdrawTable
                . ' (business_no,request_key,client_id,amount,status,official_withdraw_id,eligible_review_time,create_time,update_time)'
                . " VALUES (?,?,?,'0.00','pending',?,?,?,?)");
            for ($i = 1; $i <= 300; $i++) {
                // 1..100: future/unsubmitted. 101..300: missing official refs,
                // inert records used only to exercise keyset pagination.
                $phantom = $i <= 100 ? 0 : 2147000000 + $i;
                $insert->execute(['Q' . $tag . '-' . $i, $tag . '-queue-' . $i, $client,
                    $phantom, $future, $now - 1, $now]);
            }
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
        qConserved($db, $client, 200, 0);
        $method = qOk(qHttp('POST', '/console/v1/client_level/withdraw/method', $clientJwt,
            ['type'=>'other','account'=>'queue-fixture-006','name'=>'Queue Fixture','is_default'=>1]), '本人保存方式');
        $localMethodId = (int) ($method['id'] ?? 0);
        qAssert($localMethodId > 0 && qOne($db, 'SELECT id FROM '
            . qTable('addon_idcsmart_client_level_withdraw_method') . ' WHERE id=? AND client_id=? AND account_cipher<>\'\'',
            [$localMethodId, $client]), '本地方式未通过插件加密');
        $s = $db->prepare('UPDATE ' . $withdrawTable
            . " SET eligible_review_time=?,create_time=?,update_time=? WHERE id=? AND client_id=? AND status='pending'");
        $realIds = [];
        foreach (['sync', 'reject'] as $kind) {
            $made = qOk(qHttp('POST', '/console/v1/client_level/withdrawal', $clientJwt,
                ['amount'=>'100.00','method_id'=>$localMethodId,'request_key'=>$tag . '-' . $kind]),
                '本人建立 ' . $kind . ' 真实冻结申请');
            $realId = (int) ($made['id'] ?? 0);
            $real = qOne($db, 'SELECT id,status,amount,official_withdraw_id FROM ' . $withdrawTable
                . ' WHERE id=? AND client_id=? AND request_key=?', [$realId, $client, $tag . '-' . $kind]);
            qAssert($real && $real['status'] === 'pending' && (float) $real['amount'] === 100.0
                && (int) $real['official_withdraw_id'] === 0, '真实申请未正确冻结');
            $s->execute([$now - 1, $now - 8 * 86400, $now, $realId, $client]);
            qAssert($s->rowCount() === 1, '到期记录未准确置位');
            $realIds[$kind] = $realId;
        }
        qAssert(count(qRows($db, $client, $tag)) === 302, '夹具行数不准确');
        $flowN = qConserved($db, $client, 0, 200);
        qBoot();
        $first = qScan('publishEligibleToOfficial', 100, $client);
        $second = qScan('publishEligibleToOfficial', 100, $client);
        qAssert((int) ($first['status'] ?? 0) === 200 && (int) ($first['data']['ready'] ?? -1) === 2
            && (int) ($first['data']['published'] ?? -1) === 0 && $first === $second,
            '第101位到期申请未被完整扫描或重复调度改变结果');
        qAssert(qConserved($db, $client, 0, 200) === $flowN && qOfficialCount($db, $client) === 0,
            '发布扫描擅自提交官方单或改动冻结款');
        echo json_encode(['status'=>'PASS','phase'=>'prepare','client_id'=>$client,'real_ids'=>$realIds,
            'tagged_rows'=>302,'publish_ready'=>2,'official_count'=>0,'frozen'=>'200.00'], JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    }
    qAssert(count($rows) === 302, '缺少302条专属夹具记录；先 --inspect');
    for ($i = 1; $i <= 300; $i++) {
        $queued = $rows[$i - 1];
        qAssert($queued['request_key'] === $tag . '-queue-' . $i && $queued['status'] === 'pending'
            && (float) $queued['amount'] === 0.0
            && (int) $queued['official_withdraw_id'] === ($i <= 100 ? 0 : 2147000000 + $i)
            && (int) $queued['eligible_review_time'] > time(),
            '队列占位记录已变更，不能声称第101/201位测试');
    }
    qAssert((int) qValue($db, 'SELECT COUNT(*) FROM ' . qTable('addon_idcsmart_withdraw')
        . ' WHERE id BETWEEN 2147000101 AND 2147000300') === 0,
        '队列占位 ID 已与官方单冲突');
    $sync = $rows[300]; $reject = $rows[301];
    foreach (['sync'=>$sync, 'reject'=>$reject] as $kind => $real) {
        qAssert($real['request_key'] === $tag . '-' . $kind && $real['status'] === 'pending'
            && (float) $real['amount'] === 100.0
            && (int) $real['official_withdraw_id'] === 0 && (int) $real['eligible_review_time'] <= time(),
            '真实申请不是队列最后两条到期待提交记录');
    }
    qAssert(qOfficialCount($db, $client) === 0, '已有官方单，停止重提；先 --inspect');
    $flowBefore = qConserved($db, $client, 0, 200);
    $submitted = qOk(qHttp('POST', '/console/v1/client_level/withdrawal/' . (int) $sync['id'] . '/submit-official',
        $clientJwt, ['official_method_id'=>$methodId]), '本人提交官方审核');
    $officialId = (int) ($submitted['official_withdraw_id'] ?? 0);
    $official = qOne($db, 'SELECT id,client_id,source,status,amount,addon_idcsmart_withdraw_method_id FROM '
        . qTable('addon_idcsmart_withdraw') . ' WHERE id=?', [$officialId]);
    qAssert($official && qOfficialCount($db, $client) === 1
        && (int) $official['client_id'] === $client && $official['source'] === 'IdcsmartClientLevel'
        && (float) $official['amount'] === 100.0
        && (int) $official['addon_idcsmart_withdraw_method_id'] === $methodId
        && (int) qValue($db, 'SELECT official_withdraw_id FROM ' . $withdrawTable . ' WHERE id=?', [$sync['id']]) === $officialId,
        '官方新单未唯一绑定真实申请；停止后续审核');
    qOk(qHttp('PUT', '/' . $adminPrefix . '/v1/withdraw/' . $officialId . '/audit', $adminJwt,
        ['status'=>1]), '官方管理员审核通过');
    $official = qOne($db, 'SELECT status FROM ' . qTable('addon_idcsmart_withdraw') . ' WHERE id=?', [$officialId]);
    $approved = qOne($db, 'SELECT status FROM ' . $withdrawTable . ' WHERE id=?', [$sync['id']]);
    qAssert($official && (int) $official['status'] === 1 && $approved['status'] === 'approved',
        '官方通过或本地即时 Hook 未生效；停止模拟漏接事件');
    // Isolated plugin-owned state only: emulate a lost local approval hook.
    // Official status and frozen ledger stay intact; the real scan must repair it.
    $restore = $db->prepare('UPDATE ' . $withdrawTable . " SET status='pending',update_time=? WHERE id=? AND client_id=? AND status='approved' AND official_withdraw_id=?");
    $restore->execute([time(), (int) $sync['id'], $client, $officialId]);
    qAssert($restore->rowCount() === 1 && qConserved($db, $client, 0, 200) === $flowBefore,
        '漏接 Hook 夹具未准确建立');
    qBoot();
    $first = qScan('syncOfficialStatuses', 200, $client);
    $after = qOne($db, 'SELECT id,status,official_withdraw_id FROM ' . $withdrawTable . ' WHERE id=?', [$sync['id']]);
    qAssert((int) ($first['status'] ?? 0) === 200 && (int) ($first['data']['synced'] ?? -1) === 1
        && $after['status'] === 'approved' && (int) $after['official_withdraw_id'] === $officialId
        && qConserved($db, $client, 0, 200) === $flowBefore,
        '第201位官方通过未被原类补扫');
    $second = qScan('syncOfficialStatuses', 200, $client);
    qAssert((int) ($second['status'] ?? 0) === 200 && qConserved($db, $client, 0, 200) === $flowBefore,
        '重复同步改变已通过申请账本');
    $rejectedSubmit = qOk(qHttp('POST', '/console/v1/client_level/withdrawal/' . (int) $reject['id'] . '/submit-official',
        $clientJwt, ['official_method_id'=>$methodId]), '本人提交驳回样本');
    $rejectedOfficialId = (int) ($rejectedSubmit['official_withdraw_id'] ?? 0);
    $rejectedOfficial = qOne($db, 'SELECT id,client_id,source,status,amount,addon_idcsmart_withdraw_method_id FROM '
        . qTable('addon_idcsmart_withdraw') . ' WHERE id=?', [$rejectedOfficialId]);
    qAssert($rejectedOfficial && qOfficialCount($db, $client) === 2
        && (int) $rejectedOfficial['client_id'] === $client && $rejectedOfficial['source'] === 'IdcsmartClientLevel'
        && (float) $rejectedOfficial['amount'] === 100.0
        && (int) $rejectedOfficial['addon_idcsmart_withdraw_method_id'] === $methodId
        && (int) qValue($db, 'SELECT official_withdraw_id FROM ' . $withdrawTable . ' WHERE id=?', [$reject['id']]) === $rejectedOfficialId,
        '驳回样本官方单未唯一绑定；停止审核');
    qOk(qHttp('PUT', '/' . $adminPrefix . '/v1/withdraw/' . $rejectedOfficialId . '/audit', $adminJwt,
        ['status'=>2,'reason'=>'isolated queue release regression']), '官方管理员驳回');
    $rejectedOfficial = qOne($db, 'SELECT status FROM ' . qTable('addon_idcsmart_withdraw') . ' WHERE id=?', [$rejectedOfficialId]);
    $rejectedLocal = qOne($db, 'SELECT status FROM ' . $withdrawTable . ' WHERE id=?', [$reject['id']]);
    qAssert($rejectedOfficial && (int) $rejectedOfficial['status'] === 2
        && $rejectedLocal['status'] === 'rejected', '官方驳回 Hook 未即时释放');
    $flowAfter = qConserved($db, $client, 100, 100);
    qAssert($flowAfter === $flowBefore + 1, '官方驳回未精确产生一次冻结释放流水');
    $third = qScan('syncOfficialStatuses', 200, $client);
    $fourth = qScan('syncOfficialStatuses', 200, $client);
    qAssert((int) ($third['status'] ?? 0) === 200 && (int) ($fourth['status'] ?? 0) === 200
        && qConserved($db, $client, 100, 100) === $flowAfter && qOfficialCount($db, $client) === 2
        && qOne($db, 'SELECT status FROM ' . $withdrawTable . ' WHERE id=?', [$reject['id']])['status'] === 'rejected',
        '重复调度重复释放或重建官方单');
    echo json_encode(['status'=>'PASS','phase'=>'run','client_id'=>$client,
        'sync_local_id'=>(int) $sync['id'],'reject_local_id'=>(int) $reject['id'],
        'approved_official_id'=>$officialId,'rejected_official_id'=>$rejectedOfficialId,
        'sync_position'=>201,'sync_first'=>1,'flow_before'=>$flowBefore,
        'flow_after'=>$flowAfter,'withdrawable'=>'100.00','frozen'=>'100.00'], JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'native_queue_scan: ' . $e->getMessage() . PHP_EOL); exit(1);
}
