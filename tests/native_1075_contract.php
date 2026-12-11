<?php
/**
 * Isolated V10 10.7.5 HTTP + MySQL contract. Leaves test financial rows intact for inspection.
 * Requires an already created, matured pending local withdrawal and an unknown-result row.
 */
function testEnv($name)
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException('Missing test environment: ' . $name);
    }
    return $value;
}
function testAssert($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function testPost($base, $jwt, $id, $methodId)
{
    $url = $base . '/console/v1/client_level/withdrawal/' . $id . '/submit-official';
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['official_method_id' => $methodId]),
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $jwt, 'Content-Type: application/json',
            'Accept: application/json', 'X-Requested-With: XMLHttpRequest'],
        CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false]);
    $body = curl_exec($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $decoded = is_string($body) ? json_decode($body, true) : null;
    testAssert($code >= 200 && $code < 500 && is_array($decoded), 'HTTP response is not the native JSON contract');
    return $decoded;
}
try {
    $root = rtrim(testEnv('ROOT'), '/');
    testAssert(is_file($root . '/config.php') && is_file($root . '/vendor/autoload.php'), 'ROOT is not a V10 installation');
    $base = rtrim(testEnv('testBaseUrl'), '/');
    $host = parse_url($base, PHP_URL_HOST);
    testAssert(in_array($host, ['127.0.0.1', 'localhost', '::1'], true), 'testBaseUrl must be loopback');
    $jwt = testEnv('testClientJwt');
    $clientId = (int) testEnv('testClientId');
    $localId = (int) testEnv('testWithdrawId');
    $unknownId = (int) testEnv('testUnknownWithdrawId');
    $methodId = (int) testEnv('testOfficialMethodId');
    testAssert($clientId > 0 && $localId > 0 && $unknownId > 0 && $methodId > 0, 'Fixture IDs must be positive');
    $prefix = (string) (getenv('testDBPrefix') ?: '');
    testAssert((bool) preg_match('/^[A-Za-z0-9_]*$/', $prefix), 'Invalid testDBPrefix');
    $db = new PDO(testEnv('testDSN'), (string) getenv('testDBUser'), (string) getenv('testDBPassword'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $local = '`' . $prefix . 'addon_idcsmart_client_level_withdraw`';
    $official = '`' . $prefix . 'addon_idcsmart_withdraw`';
    $methods = '`' . $prefix . 'addon_idcsmart_withdraw_method`';
    $getLocal = $db->prepare("SELECT id,client_id,status,official_withdraw_id,eligible_review_time,amount FROM {$local} WHERE id = ?");
    $getLocal->execute([$localId]);
    $beforeLocal = $getLocal->fetch();
    testAssert($beforeLocal && (int) $beforeLocal['client_id'] === $clientId
        && $beforeLocal['status'] === 'pending' && (int) $beforeLocal['official_withdraw_id'] === 0
        && (int) $beforeLocal['eligible_review_time'] <= time(), 'Mature pending local fixture required');
    $getLocal->execute([$unknownId]);
    $unknown = $getLocal->fetch();
    testAssert($unknown && (int) $unknown['client_id'] === $clientId
        && $unknown['status'] === 'submitting' && (int) $unknown['official_withdraw_id'] === 0,
        'Unknown-result fixture must be submitting and unbound');
    $existsMethod = $db->prepare("SELECT id FROM {$methods} WHERE id = ?");
    $existsMethod->execute([$methodId]);
    testAssert((bool) $existsMethod->fetchColumn(), 'Official method fixture is missing');
    $list = $db->prepare("SELECT id,client_id,source,amount,addon_idcsmart_withdraw_method_id,status FROM {$official} WHERE client_id = ? AND source = 'IdcsmartClientLevel' ORDER BY id ASC");
    $list->execute([$clientId]);
    $beforeRows = $list->fetchAll();
    $beforeIds = array_map('intval', array_column($beforeRows, 'id'));

    $submitted = testPost($base, $jwt, $localId, $methodId);
    testAssert((int) ($submitted['status'] ?? 0) === 200, 'Native submit did not return success');
    $getLocal->execute([$localId]);
    $afterLocal = $getLocal->fetch();
    $list->execute([$clientId]);
    $afterRows = $list->fetchAll();
    $newRows = array_values(array_filter($afterRows, function ($row) use ($beforeIds) {
        return !in_array((int) $row['id'], $beforeIds, true);
    }));
    testAssert(count($newRows) === 1, 'Native transaction must create exactly one committed official row');
    $new = $newRows[0];
    testAssert((int) $afterLocal['official_withdraw_id'] === (int) $new['id']
        && $afterLocal['status'] === 'pending'
        && (int) $new['client_id'] === $clientId
        && (int) $new['addon_idcsmart_withdraw_method_id'] === $methodId
        && abs((float) $new['amount'] - (float) $beforeLocal['amount']) < 0.001,
        'Local/official identity, method or amount mismatch');
    testPost($base, $jwt, $localId, $methodId);
    testPost($base, $jwt, $unknownId, $methodId);
    $list->execute([$clientId]);
    testAssert(count($list->fetchAll()) === count($afterRows), 'Retry created a duplicate official row');
    $getLocal->execute([$unknownId]);
    testAssert($getLocal->fetch()['status'] === 'submitting', 'Unknown-result row was unlocked by retry');
    $unknownOfficialId = (int) (getenv('testUnknownOfficialId') ?: 0);
    $adminJwt = (string) (getenv('testAdminJwt') ?: '');
    $recoveryChecked = false;
    if ($unknownOfficialId > 0 && $adminJwt !== '') {
        $adminPrefix = trim((string) (getenv('testAdminPrefix') ?: 'admin'), '/');
        testAssert((bool) preg_match('/^[A-Za-z0-9_-]+$/', $adminPrefix), 'Invalid testAdminPrefix');
        $url = $base . '/' . $adminPrefix . '/v1/client_level/withdrawal/' . $unknownId . '/recover';
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['action' => 'bind', 'official_withdraw_id' => $unknownOfficialId,
                'evidence_note' => '隔离站核对原生单据和提交日志唯一对应']),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $adminJwt, 'Content-Type: application/json',
                'Accept: application/json', 'X-Requested-With: XMLHttpRequest'],
            CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false]);
        $body = curl_exec($curl);
        curl_close($curl);
        $recovered = is_string($body) ? json_decode($body, true) : null;
        testAssert(is_array($recovered) && (int) ($recovered['status'] ?? 0) === 200,
            'Admin native recovery did not bind the known official row');
        $getLocal->execute([$unknownId]);
        testAssert((int) $getLocal->fetch()['official_withdraw_id'] === $unknownOfficialId,
            'Admin recovery did not persist the exact official ID');
        $recoveryChecked = true;
    }
    $source = file_get_contents(dirname(__DIR__) . '/model/WithdrawService.php');
    testAssert(strpos($source, "Db::name('addon_idcsmart_withdraw')->update") === false
        && strpos($source, "Db::name('addon_idcsmart_withdraw')->insert") === false,
        'Plugin source directly writes official private table');
    echo json_encode(['status' => 'OK', 'local_id' => $localId, 'official_id' => (int) $new['id'],
        'unknown_id' => $unknownId, 'recovery_checked' => $recoveryChecked,
        'official_rows_before' => count($beforeRows),
        'official_rows_after' => count($afterRows)], JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'native_1075_contract: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
