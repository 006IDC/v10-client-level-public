<?php
/** Prepare one disposable V10 10.7.5 legacy-level withdrawal fixture. */
const FIXTURE_ROOT = '/dev/shm/006idc-public-v10-remediation-20261210/10.7.5';
const FIXTURE_BASE = 'http://127.0.0.1:18995';
const FIXTURE_DSN = 'mysql:host=127.0.0.1;port=18996;dbname=v10_public_legacy_fixture;charset=utf8mb4';
const FIXTURE_PREFIX = 'idcsmart_';
const FIXTURE_ACCOUNT = 'fixture-only-006';
const FIXTURE_NAME = 'Fixture Recipient';

function required($name)
{
    $value = getenv($name);
    if ($value === false || $value === '') throw new RuntimeException('缺少环境变量 ' . $name);
    return $value;
}
function check($ok, $message)
{
    if (!$ok) throw new RuntimeException($message);
}
function table($suffix)
{
    check((bool) preg_match('/^[a-z0-9_]+$/', $suffix), '表名不合法');
    return '`' . FIXTURE_PREFIX . $suffix . '`';
}
function http($method, $path, $jwt, $body = null)
{
    check((bool) preg_match('#^/[A-Za-z0-9_/?=&-]+$#', $path), 'HTTP 路径不合法');
    $curl = curl_init(FIXTURE_BASE . $path);
    $headers = ['Authorization: Bearer ' . $jwt, 'Accept: application/json',
        'X-Requested-With: XMLHttpRequest'];
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 25, CURLOPT_FOLLOWLOCATION => false]);
    if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $result = is_string($raw) ? json_decode($raw, true) : null;
    check($status >= 200 && $status < 500 && is_array($result), '原生 HTTP 未返回可核 JSON，HTTP ' . $status);
    return $result;
}
function ok($result, $step)
{
    check((int) ($result['status'] ?? 0) === 200,
        $step . ' 未成功：' . (string) ($result['msg'] ?? '无响应提示'));
    return $result['data'] ?? [];
}
function row($db, $table, $id)
{
    $query = $db->prepare("SELECT * FROM {$table} WHERE id = ?");
    $query->execute([(int) $id]);
    return $query->fetch(PDO::FETCH_ASSOC);
}
function account($db, $clientId)
{
    $query = $db->prepare('SELECT * FROM ' . table('addon_idcsmart_client_level_benefit_account') . ' WHERE client_id = ?');
    $query->execute([$clientId]);
    return $query->fetch(PDO::FETCH_ASSOC);
}
function officialRows($db, $clientId)
{
    $query = $db->prepare('SELECT id,client_id,source,amount,addon_idcsmart_withdraw_method_id,account,name,create_time FROM '
        . table('addon_idcsmart_withdraw') . " WHERE client_id = ? AND source = 'IdcsmartClientLevel' ORDER BY id ASC");
    $query->execute([$clientId]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}
function businessState($db, $clientId, $tag)
{
    $query = $db->prepare('SELECT id,status,official_withdraw_id FROM '
        . table('addon_idcsmart_client_level_withdraw') . ' WHERE client_id = ? AND request_key LIKE ? ORDER BY id ASC');
    $query->execute([$clientId, $tag . '-%']);
    $withdrawals = $query->fetchAll(PDO::FETCH_ASSOC);
    return ['withdrawals' => array_map(function ($item) {
        return ['id' => (int) $item['id'], 'status' => $item['status'],
            'official_id' => (int) $item['official_withdraw_id']];
    }, $withdrawals), 'official_ids' => array_map('intval', array_column(officialRows($db, $clientId), 'id'))];
}
function seedHistoricalAccount($db, $clientId, $tag)
{
    $accountTable = table('addon_idcsmart_client_level_benefit_account');
    $flowTable = table('addon_idcsmart_client_level_benefit_flow');
    $withdrawTable = table('addon_idcsmart_client_level_withdraw');
    $db->beginTransaction();
    try {
        $query = $db->prepare("SELECT * FROM {$accountTable} WHERE client_id = ? FOR UPDATE");
        $query->execute([$clientId]);
        $current = $query->fetch(PDO::FETCH_ASSOC);
        $query = $db->prepare("SELECT COUNT(*) FROM {$flowTable} WHERE client_id = ?");
        $query->execute([$clientId]);
        check((int) $query->fetchColumn() === 0, '该客户已有权益流水，停止合成入账');
        $query = $db->prepare("SELECT COUNT(*) FROM {$withdrawTable} WHERE client_id = ?");
        $query->execute([$clientId]);
        check((int) $query->fetchColumn() === 0, '该客户已有本地提现，停止合成入账');
        $before = ['pending' => '0.00', 'unallocated' => '0.00', 'withdrawable' => '0.00',
            'withdraw_frozen' => '0.00', 'contribution_source' => '0.00',
            'contribution_effective' => '0.00', 'debt' => '0.00'];
        if ($current) {
            foreach ($before as $field => $zero) check((float) $current[$field] === 0.0,
                '账户已有非零余额，停止合成入账');
        }
        $after = $before;
        $after['withdrawable'] = '430.00';
        $after['contribution_source'] = '430.00';
        $after['contribution_effective'] = '430.00';
        if ($current) {
            $query = $db->prepare("UPDATE {$accountTable} SET withdrawable = '430.00', contribution_source = '430.00',
                contribution_effective = '430.00', update_time = ? WHERE client_id = ?");
            $query->execute([time(), $clientId]);
        } else {
            $query = $db->prepare("INSERT INTO {$accountTable} (client_id,withdrawable,contribution_source,contribution_effective,update_time)
                VALUES (?, '430.00', '430.00', '430.00', ?)");
            $query->execute([$clientId, time()]);
        }
        $query = $db->prepare("INSERT INTO {$flowTable} (client_id,scene,ref_type,ref_id,idempotency_key,
            withdrawable_delta,contribution_source_delta,contribution_effective_delta,balance_before,balance_after,extra,create_time)
            VALUES (?, 'fixture_historical_credit', 'fixture', 0, ?, '430.00', '430.00', '430.00', ?, ?, ?, ?)");
        $query->execute([$clientId, 'fixture:seed:' . $tag,
            json_encode($before), json_encode($after), json_encode(['fixture' => $tag]), time()]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
function assertConservation($db, $clientId)
{
    $account = account($db, $clientId);
    check($account && abs((float) $account['withdrawable'] + (float) $account['withdraw_frozen'] - 430.0) < 0.001
        && abs((float) $account['contribution_effective'] - 430.0) < 0.001 && (float) $account['debt'] === 0.0,
        '账户可提与冻结金额不守恒');
    $query = $db->prepare('SELECT COALESCE(SUM(withdrawable_delta),0) w, COALESCE(SUM(frozen_delta),0) f,
        COALESCE(SUM(contribution_effective_delta),0) c FROM ' . table('addon_idcsmart_client_level_benefit_flow') . ' WHERE client_id = ?');
    $query->execute([$clientId]);
    $flow = $query->fetch(PDO::FETCH_ASSOC);
    check(abs((float) $flow['w'] - (float) $account['withdrawable']) < 0.001
        && abs((float) $flow['f'] - (float) $account['withdraw_frozen']) < 0.001
        && abs((float) $flow['c'] - (float) $account['contribution_effective']) < 0.001,
        '权益流水累计与账户不一致');
}

try {
    check(in_array($argv[1] ?? '', ['--prepare', '--inspect'], true), '用法: php tests/native_fixture_prepare.php --prepare|--inspect');
    check(realpath(required('ROOT')) === FIXTURE_ROOT && is_file(FIXTURE_ROOT . '/config.php'),
        'ROOT 必须是本任务 V10 10.7.5 隔离站');
    check(required('LEGACY_TEST_DSN') === FIXTURE_DSN, '仅允许本任务 18996/v10_public_legacy_fixture');
    $clientId = (int) required('LEGACY_TEST_CLIENT_ID');
    $tag = required('LEGACY_TEST_RUN_TAG');
    check($clientId > 0 && (bool) preg_match('/^[A-Za-z0-9_-]{16,32}$/', $tag), '客户 ID 或运行标记无效');
    $db = new PDO(FIXTURE_DSN, (string) (getenv('LEGACY_TEST_DB_USER') ?: ''),
        (string) (getenv('LEGACY_TEST_DB_PASSWORD') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    check($db->query('SELECT DATABASE()')->fetchColumn() === 'v10_public_legacy_fixture', '数据库不是独立旧等级 fixture');
    $client = row($db, table('client'), $clientId);
    check($client, '合成客户不存在于独立旧等级数据库');
    if ($argv[1] === '--inspect') {
        echo json_encode(['phase' => 'inspect', 'client_id' => $clientId,
            'state' => businessState($db, $clientId, $tag)], JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    }
    $clientJwt = required('LEGACY_TEST_CLIENT_JWT');
    $adminJwt = required('LEGACY_TEST_ADMIN_JWT');
    $adminPrefix = trim((string) (getenv('LEGACY_TEST_ADMIN_PREFIX') ?: 'admin'), '/');
    check((bool) preg_match('/^[A-Za-z0-9_-]+$/', $adminPrefix), '后台路径不合法');
    $adminBase = '/' . $adminPrefix . '/v1';
    check((bool) row($db, table('product'), 3), '独立旧等级数据库没有商品 3');
    $pluginQuery = $db->prepare('SELECT name,status FROM ' . table('plugin')
        . " WHERE module = 'addon' AND name IN ('IdcsmartClientLevel','IdcsmartWithdraw')");
    $pluginQuery->execute();
    $installed = $pluginQuery->fetchAll(PDO::FETCH_KEY_PAIR);
    check((int) ($installed['IdcsmartClientLevel'] ?? 0) === 1
        && (int) ($installed['IdcsmartWithdraw'] ?? 0) === 1,
        '旧等级或官方提现插件未在独立库启用');
    check(count(businessState($db, $clientId, $tag)['withdrawals']) === 0,
        '本运行标记已有提现；先用 --inspect 核对，禁止盲目重复准备');
    check(count(officialRows($db, $clientId)) === 0, '该合成客户已有本来源官方单，停止准备');

    // The official method API returns a stable ID; never infer it from a name or position.
    $methodList = ok(http('GET', $adminBase . '/withdraw/method', $adminJwt), '官方方式列表');
    $methodsBefore = is_array($methodList['list'] ?? null) ? $methodList['list'] : [];
    $officialMethodId = (int) (getenv('LEGACY_TEST_OFFICIAL_METHOD_ID') ?: 0);
    if ($officialMethodId === 0) {
        check(count($methodsBefore) === 0, '已有官方方式时须指定准确 LEGACY_TEST_OFFICIAL_METHOD_ID');
        ok(http('POST', $adminBase . '/withdraw/method', $adminJwt,
            ['name' => 'Fixture Method ' . substr($tag, 0, 5)]), '创建官方方式');
        $methodList = ok(http('GET', $adminBase . '/withdraw/method', $adminJwt), '回读官方方式');
        $after = is_array($methodList['list'] ?? null) ? $methodList['list'] : [];
        check(count($after) === 1, '官方方式新增结果不唯一，停止猜 ID');
        $officialMethodId = (int) $after[0]['id'];
    } else {
        $found = array_filter($methodsBefore, function ($method) use ($officialMethodId) {
            return (int) ($method['id'] ?? 0) === $officialMethodId;
        });
        check(count($found) === 1, '指定的官方方式 ID 不在官方列表');
    }
    check((bool) row($db, table('addon_idcsmart_withdraw_method'), $officialMethodId),
        '官方 HTTP 方式不在独立测试数据库，应用配置可能未切库');
    $pluginMethods = ok(http('GET', '/console/v1/client_level/withdraw/methods', $clientJwt), '插件方式列表');
    $visible = array_filter($pluginMethods['official_methods'] ?? [], function ($method) use ($officialMethodId) {
        return (int) ($method['id'] ?? 0) === $officialMethodId;
    });
    check(count($visible) === 1, '本人插件入口未看到准确官方方式 ID');

    seedHistoricalAccount($db, $clientId, $tag);
    assertConservation($db, $clientId);
    $localMethod = ok(http('POST', '/console/v1/client_level/withdraw/method', $clientJwt,
        ['type' => 'other', 'account' => FIXTURE_ACCOUNT, 'name' => FIXTURE_NAME, 'is_default' => 1]), '本人保存本地方式');
    $localMethodId = (int) ($localMethod['id'] ?? 0);
    $method = row($db, table('addon_idcsmart_client_level_withdraw_method'), $localMethodId);
    check($method && (int) $method['client_id'] === $clientId
        && !empty($method['account_cipher']) && !empty($method['name_cipher']), '本地方式未由插件加密保存');

    $amounts = ['pending' => '100.00', 'unknown' => '100.00', 'unlock' => '110.00', 'early' => '120.00'];
    $ids = [];
    foreach ($amounts as $kind => $amount) {
        $created = ok(http('POST', '/console/v1/client_level/withdrawal', $clientJwt,
            ['amount' => $amount, 'method_id' => $localMethodId,
                'request_key' => $tag . '-' . $kind]), '本人创建 ' . $kind . ' 提现');
        $ids[$kind] = (int) ($created['id'] ?? 0);
        $local = row($db, table('addon_idcsmart_client_level_withdraw'), $ids[$kind]);
        check($local && (int) $local['client_id'] === $clientId && $local['status'] === 'pending'
            && (float) $local['amount'] === (float) $amount, '本地提现未在独立库创建');
    }
    assertConservation($db, $clientId);
    $historical = time() - 8 * 86400;
    $localTable = table('addon_idcsmart_client_level_withdraw');
    $query = $db->prepare("UPDATE {$localTable} SET create_time = ?, eligible_review_time = ?, update_time = ? WHERE id = ? AND client_id = ? AND status = 'pending'");
    foreach ($ids as $id) {
        $query->execute([$historical, time() - 1, time(), $id, $clientId]);
        check($query->rowCount() === 1, '冻结期历史 fixture 未准确写入');
    }

    $beforeOfficial = officialRows($db, $clientId);
    $submitted = ok(http('POST', '/console/v1/client_level/withdrawal/' . $ids['unknown'] . '/submit-official',
        $clientJwt, ['official_method_id' => $officialMethodId]), '本人真实提交待核样本');
    $officialId = (int) ($submitted['official_withdraw_id'] ?? 0);
    $afterOfficial = officialRows($db, $clientId);
    check(count($afterOfficial) === count($beforeOfficial) + 1 && $officialId > 0,
        '官方真实提交未唯一产生原生单，停止模拟结果丢失');
    $official = end($afterOfficial);
    check((int) $official['id'] === $officialId && (int) $official['client_id'] === $clientId
        && (int) $official['addon_idcsmart_withdraw_method_id'] === $officialMethodId
        && (float) $official['amount'] === 100.0
        && $official['account'] === FIXTURE_ACCOUNT && $official['name'] === FIXTURE_NAME,
        '原生单客户、方式、金额或合成收款资料不匹配');
    $nativeList = ok(http('GET', '/console/v1/withdraw?source=IdcsmartClientLevel', $clientJwt), '本人官方列表');
    $listed = array_filter($nativeList['list'] ?? [], function ($item) use ($officialId) {
        return (int) ($item['id'] ?? 0) === $officialId;
    });
    check(count($listed) === 1, '原生本人公开列表未显示本来源单据');

    // Only the plugin-owned row is changed to model a response lost after native commit.
    $db->beginTransaction();
    try {
        $query = $db->prepare("UPDATE {$localTable} SET status = 'submitting', official_withdraw_id = 0,
            official_method_id = ?, review_note = 'fixture: native committed, binding response lost', update_time = ?
            WHERE id = ? AND client_id = ? AND status = 'pending' AND official_withdraw_id = ?");
        $query->execute([$officialMethodId, (int) $official['create_time'], $ids['unknown'], $clientId, $officialId]);
        check($query->rowCount() === 1, '无法安全形成官方已建但本地待核状态');
        $query = $db->prepare("UPDATE {$localTable} SET status = 'submitting', official_method_id = ?,
            review_note = 'fixture: no native candidate', update_time = ?
            WHERE id = ? AND client_id = ? AND status = 'pending' AND official_withdraw_id = 0");
        foreach (['unlock' => time() - 601, 'early' => time()] as $kind => $stamp) {
            $query->execute([$officialMethodId, $stamp, $ids[$kind], $clientId]);
            check($query->rowCount() === 1, '无候选/未满十分钟状态准备失败');
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    assertConservation($db, $clientId);

    // Use supported admin API for a distinct manual grade and product-3 rule.
    $levelId = (int) (getenv('LEGACY_TEST_LEVEL_ID') ?: 0);
    if ($levelId === 0) {
        $created = ok(http('POST', $adminBase . '/client_level', $adminJwt,
            ['name' => 'Fixture Level ' . substr($tag, 0, 5), 'amount' => '1000.00',
                'discount_percent' => '10.00', 'discount_status' => 1, 'status' => 1]), '创建人工等级');
        $levelId = (int) ($created['id'] ?? 0);
    }
    check($levelId > 0 && (bool) row($db, table('addon_idcsmart_client_level'), $levelId),
        '人工等级未在独立测试数据库找到');
    ok(http('PUT', $adminBase . '/client_level/client', $adminJwt,
        ['client_id' => $clientId, 'level_id' => $levelId, 'manual_lock' => 1,
            'expires_at' => time() - 1, 'reason' => 'fixture expired manual grade']), '设置到期人工等级');
    ok(http('PUT', $adminBase . '/client_level/product/3/rebate', $adminJwt,
        ['enabled' => 1]), '设置商品3返利规则');
    $override = $db->prepare('SELECT level_id,end_time,status FROM '
        . table('addon_idcsmart_client_level_manual_override') . ' WHERE client_id = ?');
    $override->execute([$clientId]);
    $manual = $override->fetch(PDO::FETCH_ASSOC);
    check($manual && (int) $manual['level_id'] === $levelId
        && (int) $manual['status'] === 1 && (int) $manual['end_time'] <= time(),
        '到期人工等级未形成');

    echo json_encode(['status' => 'OK', 'client_id' => $clientId,
        'official_method_id' => $officialMethodId, 'local_method_id' => $localMethodId,
        'level_id' => $levelId, 'pending_id' => $ids['pending'], 'unknown_id' => $ids['unknown'],
        'unknown_official_id' => $officialId, 'unlock_id' => $ids['unlock'],
        'early_unlock_id' => $ids['early'], 'official_rows' => count($afterOfficial),
        'frozen_amount' => account($db, $clientId)['withdraw_frozen'],
        'native_submit_checked' => true, 'unknown_binding_synthetic' => true],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'native_fixture_prepare: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
