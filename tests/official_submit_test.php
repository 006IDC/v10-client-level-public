<?php

namespace think\facade {
    class Db {
        public static function name($table) {
            if ($table === 'addon_idcsmart_withdraw') throw new \RuntimeException('official table bypasses model');
            return new \OfficialSubmitQuery($table);
        }
        public static function startTrans() {}
        public static function commit() {}
        public static function rollback() {}
    }
}

namespace addon\idcsmart_withdraw\model {
    class IdcsmartWithdrawMethodModel {
        public function idcsmartWithdrawMethodList() { return ['list' => [['id' => 3, 'name' => '支付宝']]]; }
    }
    class IdcsmartWithdrawModel {
        public function __call($method, $args) {
            return (new \OfficialSubmitQuery('addon_idcsmart_withdraw'))->$method(...$args);
        }
        public function idcsmartWithdrawList($param, $app) {
            if ($app !== 'home' || $param['source'] !== 'IdcsmartClientLevel' || $param['client_id'] !== 7) {
                throw new \RuntimeException('wrong official list scope');
            }
            return ['count' => count($GLOBALS['official_rows']),
                'list' => empty($GLOBALS['official_rows']) ? [] : [end($GLOBALS['official_rows'])]];
        }
        public function idcsmartWithdraw($param) {
            $GLOBALS['official_calls'][] = $param;
            if ($GLOBALS['native_mode'] === 'unknown') throw new \RuntimeException('transport interrupted');
            if ($GLOBALS['native_mode'] === 'committed_then_throw') {
                $GLOBALS['official_rows'][] = ['id' => 81, 'source' => 'IdcsmartClientLevel',
                    'client_id' => 7, 'amount' => '20.00', 'addon_idcsmart_withdraw_method_id' => 3,
                    'account' => 'account', 'name' => 'name', 'create_time' => time()];
                throw new \RuntimeException('notification after commit failed');
            }
            if ($GLOBALS['native_mode'] === 'other_inserted') {
                $GLOBALS['official_rows'][] = ['id' => 81];
                return ['status' => 400, 'msg' => 'official rejected'];
            }
            if ($GLOBALS['native_mode'] === 'reject') return ['status' => 400, 'msg' => 'official rejected'];
            $GLOBALS['official_rows'][] = ['id' => 81];
            return ['status' => 200];
        }
    }
}

namespace addon\idcsmart_client_level\model {
    class ReferralService {
        public static function audit($event, $clientId, $targetId, $actorType, $actorId, $extra, $required) {
            $GLOBALS['audits'][] = [$event, $actorType, $actorId, $extra];
        }
    }
}

namespace {
    function get_client_id() { return 7; }
    function aes_password_decode($value) { return $value; }
    class OfficialSubmitQuery {
        private $table;
        private $conditions = [];
        public function __construct($table) { $this->table = $table; }
        public function where($field, $operator, $value = null) {
            $this->conditions[] = [$field, $value === null ? '=' : $operator, $value === null ? $operator : $value];
            return $this;
        }
        public function lock($enabled) { return $this; }
        private function matches($row) {
            foreach ($this->conditions as [$field, $op, $value]) {
                if ($op === '=' && (string) ($row[$field] ?? null) !== (string) $value) return false;
                if ($op === '>' && !((int) ($row[$field] ?? 0) > (int) $value)) return false;
                if ($op === '>=' && !((int) ($row[$field] ?? 0) >= (int) $value)) return false;
                if ($op === '<>' && (string) ($row[$field] ?? null) === (string) $value) return false;
            }
            return true;
        }
        public function find() {
            if ($this->table === 'plugin') return ['status' => 1];
            if ($this->table === 'addon_idcsmart_withdraw') {
                foreach ($GLOBALS['official_rows'] as $row) if ($this->matches($row)) return $row;
                return null;
            }
            $row = $GLOBALS['withdraw_row'];
            return $this->table === 'addon_idcsmart_client_level_withdraw' && $this->matches($row) ? $row : null;
        }
        public function value($field) {
            if (!empty($GLOBALS['debt_read_fails'])) throw new \RuntimeException('DB unavailable');
            if ($this->table === 'transaction') return 'TX-81';
            return '0.00';
        }
        public function update($changes) {
            if ($this->table !== 'addon_idcsmart_client_level_withdraw' || !$this->matches($GLOBALS['withdraw_row'])) return 0;
            $GLOBALS['withdraw_row'] = array_merge($GLOBALS['withdraw_row'], $changes);
            return 1;
        }
    }
    require dirname(__DIR__) . '/lib/Money.php';
    require dirname(__DIR__) . '/model/WithdrawService.php';
    function resetCase($eligible, $mode = 'success') {
        $GLOBALS['withdraw_row'] = ['id' => 5, 'client_id' => 7, 'status' => 'pending',
            'official_withdraw_id' => 0, 'eligible_review_time' => $eligible,
            'account_cipher' => 'account', 'name_cipher' => 'name', 'method_type' => 'alipay',
            'amount' => '20.00'];
        $GLOBALS['official_rows'] = [['id' => 80]];
        $GLOBALS['official_calls'] = [];
        $GLOBALS['native_mode'] = $mode;
        $GLOBALS['debt_read_fails'] = false;
    }
    function expectCase($condition, $label) {
        if (!$condition) { fwrite(STDERR, "FAIL: {$label}\n"); exit(1); }
    }
    $service = \addon\idcsmart_client_level\model\WithdrawService::class;
    resetCase(time() + 100);
    $result = $service::submitOfficial(7, 5, 3);
    expectCase($result['status'] === 400 && !$GLOBALS['official_calls'], '冻结期前不得提交官方');
    resetCase(time() - 100);
    $result = $service::submitOfficial(7, 5, 4);
    expectCase($result['status'] === 400 && !$GLOBALS['official_calls'], '未绑定的官方方式不得猜测映射');
    resetCase(time() - 100);
    $GLOBALS['debt_read_fails'] = true;
    $result = $service::submitOfficial(7, 5, 3);
    expectCase($result['status'] !== 200 && !$GLOBALS['official_calls'], '欠额读取失败时不得创建官方提现');
    resetCase(time() - 100);
    $result = $service::submitOfficial(7, 5, 3);
    expectCase($result['status'] === 200 && $GLOBALS['withdraw_row']['official_withdraw_id'] === 81
        && $GLOBALS['official_calls'][0]['method_id'] === 3, '本人成功提交须关联唯一新官方单');
    $service::submitOfficial(7, 5, 3);
    expectCase(count($GLOBALS['official_calls']) === 1, '成功后重试不得创建第二单');
    resetCase(time() - 100, 'unknown');
    $result = $service::submitOfficial(7, 5, 3);
    expectCase($result['status'] === 409 && $GLOBALS['withdraw_row']['status'] === 'submitting', '未知结果必须冻结待核');
    $service::submitOfficial(7, 5, 3);
    expectCase(count($GLOBALS['official_calls']) === 1, '未知结果不得自动重提');
    resetCase(time() - 100, 'committed_then_throw');
    $result = $service::submitOfficial(7, 5, 3);
    expectCase($result['status'] === 409 && $GLOBALS['withdraw_row']['status'] === 'submitting'
        && $GLOBALS['withdraw_row']['official_withdraw_id'] === 0
        && count($GLOBALS['official_rows']) === 2, '原生提交后通知抛错须保留未知锁和真实官方单');
    $result = $service::recoverOfficialSubmission(5, 'bind', 81, '已核对原生单据和通知日志唯一对应', 9);
    expectCase($result['status'] === 200 && $GLOBALS['withdraw_row']['official_withdraw_id'] === 81,
        '提交后通知异常须由管理员按准确原生 ID 绑定恢复');
    resetCase(time() - 100, 'other_inserted');
    $result = $service::submitOfficial(7, 5, 3);
    expectCase($result['status'] === 409 && $GLOBALS['withdraw_row']['official_withdraw_id'] === 0,
        '原生拒绝而别的请求插入时不得误绑新单');
    resetCase(time() - 100);
    $GLOBALS['withdraw_row']['status'] = 'submitting';
    $GLOBALS['withdraw_row']['official_method_id'] = 3;
    $GLOBALS['withdraw_row']['update_time'] = time() - 700;
    $GLOBALS['official_rows'] = [['id' => 81, 'source' => 'IdcsmartClientLevel',
        'client_id' => 7, 'amount' => '20.00', 'addon_idcsmart_withdraw_method_id' => 3,
        'account' => 'account', 'name' => 'name', 'create_time' => time() - 690]];
    $GLOBALS['audits'] = [];
    $denied = $service::recoverOfficialSubmission(5, 'bind', 81, '已核对原生单据和通知日志唯一对应', 0);
    expectCase($denied['status'] === 400 && $GLOBALS['withdraw_row']['official_withdraw_id'] === 0,
        '无管理员身份不得恢复未知提交');
    $result = $service::recoverOfficialSubmission(5, 'bind', 81, '已核对原生单据和通知日志唯一对应', 9);
    expectCase($result['status'] === 200 && $GLOBALS['withdraw_row']['official_withdraw_id'] === 81
        && count($GLOBALS['audits']) === 1, '管理员核对精确原生身份后应可恢复绑定并留审计');
    $repeat = $service::recoverOfficialSubmission(5, 'bind', 81, '已核对原生单据和通知日志唯一对应', 9);
    expectCase($repeat['status'] === 200 && count($GLOBALS['audits']) === 1, '重复绑定须幂等且不重复审计');
    resetCase(time() - 100);
    $GLOBALS['withdraw_row']['status'] = 'submitting';
    $GLOBALS['withdraw_row']['official_method_id'] = 3;
    $GLOBALS['withdraw_row']['update_time'] = time() - 700;
    $GLOBALS['official_rows'] = [['id' => 81, 'source' => 'IdcsmartClientLevel',
        'client_id' => 7, 'amount' => '20.00', 'addon_idcsmart_withdraw_method_id' => 4,
        'account' => 'account', 'name' => 'name', 'create_time' => time() - 690]];
    $GLOBALS['audits'] = [];
    $result = $service::recoverOfficialSubmission(5, 'bind', 81, '已核对原生单据和通知日志唯一对应', 9);
    expectCase($result['status'] === 409 && $GLOBALS['withdraw_row']['official_withdraw_id'] === 0,
        '原生方式与提交快照不一致不得绑定');
    $result = $service::recoverOfficialSubmission(5, 'unlock', 0, '原生来源列表与通知日志均确认未创建', 9);
    expectCase($result['status'] === 409 && $GLOBALS['withdraw_row']['status'] === 'submitting',
        '仍有可能对应的原生单时不得解锁');
    resetCase(time() - 100);
    $GLOBALS['withdraw_row']['status'] = 'submitting';
    $GLOBALS['withdraw_row']['official_method_id'] = 3;
    $GLOBALS['withdraw_row']['update_time'] = time() - 700;
    $GLOBALS['official_rows'] = [];
    $GLOBALS['audits'] = [];
    $result = $service::recoverOfficialSubmission(5, 'unlock', 0, '原生来源列表与通知日志均确认未创建', 9);
    expectCase($result['status'] === 200 && $GLOBALS['withdraw_row']['status'] === 'pending'
        && count($GLOBALS['audits']) === 1, '确认原生无单后应解锁且留审计');
    $reference = new \ReflectionMethod($service, 'officialPaidReference');
    if (PHP_VERSION_ID < 80100) {
        $reference->setAccessible(true);
    }
    $official = new class {
        public function toArray() { return ['id' => 81, 'transaction_id' => 9]; }
    };
    expectCase($reference->invoke(null, $official) === 'TX-81', '官方模型对象应保留汇款流水号');
    fwrite(STDOUT, "official_submit_test: OK\n");
}
