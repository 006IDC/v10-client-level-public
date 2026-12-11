<?php
// Read-only triage of expired manual level overrides.
if ($argc !== 3 || $argv[1] !== '--config') {
    fwrite(STDERR, "Usage: php tools/historical_readonly_check.php --config /secure/read-only.ini\n");
    exit(2);
}
$config = parse_ini_file($argv[2], false, INI_SCANNER_RAW);
if (!is_array($config) || empty($config['dsn']) || !isset($config['user'], $config['password'])) {
    fwrite(STDERR, "Config requires dsn, user, password and optional prefix\n");
    exit(2);
}
$prefix = (string) ($config['prefix'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
    fwrite(STDERR, "Invalid table prefix\n");
    exit(2);
}
try {
    $db = new PDO($config['dsn'], $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $db->exec('SET SESSION TRANSACTION READ ONLY');
    } elseif ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $db->exec('PRAGMA query_only = ON');
    }
    $override = '`' . $prefix . 'addon_idcsmart_client_level_manual_override`';
    $link = '`' . $prefix . 'addon_idcsmart_client_level_client_link`';
    $cases = [
        'expired_active_override' => ["SELECT o.id FROM {$override} o WHERE o.status = 1 AND o.end_time > 0 AND o.end_time <= :now", ':now'],
        'locked_without_active_override' => ["SELECT l.id FROM {$link} l LEFT JOIN {$override} o ON o.client_id = l.client_id AND o.status = 1 AND (o.end_time = 0 OR o.end_time > :now) WHERE l.manual_lock = 1 AND o.id IS NULL", ':now'],
    ];
    $result = ['scope' => 'historical_readonly', 'checked_at' => time(), 'cases' => []];
    foreach ($cases as $name => [$sql]) {
        $count = $db->prepare("SELECT COUNT(*) FROM ({$sql}) candidates");
        $count->execute([':now' => $result['checked_at']]);
        $rows = $db->prepare($sql . ($name === 'expired_active_override' ? ' ORDER BY o.id ASC' : ' ORDER BY l.id ASC') . ' LIMIT 100');
        $rows->execute([':now' => $result['checked_at']]);
        $result['cases'][$name] = ['count' => (int) $count->fetchColumn(),
            $name === 'expired_active_override' ? 'override_ids' : 'link_ids' =>
                array_map('intval', $rows->fetchAll(PDO::FETCH_COLUMN))];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, "Read-only check failed: " . $e->getMessage() . PHP_EOL);
    exit(1);
}
