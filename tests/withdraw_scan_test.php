<?php

namespace think\facade {
    class Db
    {
        public static function name($table) {
            if ($table === 'addon_idcsmart_withdraw') throw new \RuntimeException('official table bypasses model');
            return new \WithdrawScanQuery($table);
        }
    }
}

namespace addon\idcsmart_withdraw\model {
    class IdcsmartWithdrawModel {
        public function __call($method, $args) {
            return (new \WithdrawScanQuery('addon_idcsmart_withdraw'))->$method(...$args);
        }
    }
    class IdcsmartWithdrawMethodModel
    {
        public function idcsmartWithdrawMethodList() { return ['list' => [['id' => 3, 'name' => 'test']]]; }
    }
}

namespace {
    class WithdrawScanQuery
    {
        private $table;
        private $conditions = [];
        private $limit = 100;

        public function __construct($table) { $this->table = $table; }
        public function where($field, $operator, $value = null)
        {
            $this->conditions[] = [$field, $value === null ? '=' : $operator, $value === null ? $operator : $value];
            return $this;
        }
        public function whereIn($field, $values)
        {
            $this->conditions[] = [$field, 'in', $values];
            return $this;
        }
        public function limit($limit) { $this->limit = $limit; return $this; }
        public function __call($method, $arguments) { return $this; }
        private function matches($row)
        {
            foreach ($this->conditions as [$field, $op, $value]) {
                $field = str_replace('w.', '', $field);
                $actual = $row[$field] ?? null;
                if ($op === '=' && (string) $actual !== (string) $value) return false;
                if ($op === '>' && !($actual > $value)) return false;
                if ($op === 'in' && !in_array($actual, $value, false)) return false;
            }
            return true;
        }
        public function find()
        {
            if ($this->table === 'plugin') return ['status' => 1];
            foreach ($GLOBALS['tables'][$this->table] ?? [] as $row) {
                if ($this->matches($row)) return $row;
            }
            return null;
        }
        public function value($field) { return $this->table === 'addon_idcsmart_client_level_benefit_account' ? '0.00' : null; }
        public function select()
        {
            $rows = array_values(array_filter($GLOBALS['tables'][$this->table] ?? [],
                function ($row) { return $this->matches($row); }));
            $rows = array_slice($rows, 0, $this->limit);
            $GLOBALS['scan_ids'] = array_merge($GLOBALS['scan_ids'], array_column($rows, 'id'));
            return new class($rows) {
                private $rows;
                public function __construct($rows) { $this->rows = $rows; }
                public function toArray() { return $this->rows; }
            };
        }
    }

    require dirname(__DIR__) . '/lib/Money.php';
    require dirname(__DIR__) . '/model/WithdrawService.php';

    $GLOBALS['tables'] = ['addon_idcsmart_client_level_withdraw' => []];
    for ($id = 1; $id <= 101; $id++) {
        $GLOBALS['tables']['addon_idcsmart_client_level_withdraw'][] = [
            'id' => $id, 'client_id' => 7, 'status' => 'pending',
            'official_withdraw_id' => 0,
            'eligible_review_time' => time() + ($id === 101 ? -3600 : 86400),
        ];
    }
    $GLOBALS['scan_ids'] = [];
    $ready = \addon\idcsmart_client_level\model\WithdrawService::publishEligibleToOfficial(100, 7);
    if (($ready['data']['ready'] ?? 0) !== 1 || ($ready['data']['published'] ?? -1) !== 0
        || !in_array(101, $GLOBALS['scan_ids'], true)) {
        fwrite(STDERR, "FAIL: 到期申请不得被前 100 笔未到期申请饿死或自动提交\n");
        exit(1);
    }

    $GLOBALS['tables']['addon_idcsmart_client_level_withdraw'] = [];
    $GLOBALS['tables']['addon_idcsmart_withdraw'] = [];
    for ($id = 1; $id <= 201; $id++) {
        $GLOBALS['tables']['addon_idcsmart_client_level_withdraw'][] = [
            'id' => $id, 'client_id' => 7, 'status' => 'pending', 'official_withdraw_id' => $id,
        ];
        $GLOBALS['tables']['addon_idcsmart_withdraw'][] = [
            'id' => $id, 'source' => 'IdcsmartClientLevel', 'status' => 0,
        ];
    }
    $GLOBALS['scan_ids'] = [];
    \addon\idcsmart_client_level\model\WithdrawService::syncOfficialStatuses(200, 7);
    if (!in_array(201, $GLOBALS['scan_ids'], true)) {
        fwrite(STDERR, "FAIL: 官方状态同步必须越过前 200 笔未关闭记录\n");
        exit(1);
    }
    fwrite(STDOUT, "withdraw_scan_test: OK\n");
}
