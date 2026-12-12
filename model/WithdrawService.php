<?php

namespace addon\idcsmart_client_level\model;

use addon\idcsmart_client_level\lib\Money;
use addon\idcsmart_withdraw\model\IdcsmartWithdrawModel;
use think\facade\Db;

class WithdrawService
{
    const OFFICIAL_SOURCE = 'IdcsmartClientLevel';
    const PENDING = 'pending';
    const APPROVED = 'approved';
    const REJECTED = 'rejected';
    const PAID = 'paid';
    const CANCELLED = 'cancelled';

    public static function saveMethod($clientId, $param)
    {
        $clientId = (int) $clientId;
        $id = (int) ($param['id'] ?? 0);
        $type = strtolower(trim((string) ($param['type'] ?? '')));
        $account = trim((string) ($param['account'] ?? ''));
        $name = trim((string) ($param['name'] ?? ''));
        if ($clientId <= 0 || !in_array($type, ['alipay', 'wechat', 'bank', 'other'], true)) {
            return ['status' => 400, 'msg' => '收款方式无效'];
        }
        $nameLength = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($account === '' || strlen($account) > 100 || $name === '' || $nameLength > 100) {
            return ['status' => 400, 'msg' => '请填写有效的收款账号和收款人'];
        }
        $cipher = self::encrypt($account);
        $nameCipher = self::encrypt($name);
        if ($cipher === '' || $nameCipher === '') {
            return ['status' => 500, 'msg' => '收款方式暂时无法保存，请联系管理员'];
        }
        $data = [
            'type' => $type,
            'account_cipher' => $cipher,
            'account_mask' => self::maskAccount($account),
            'name_mask' => self::maskName($name),
            'name_cipher' => $nameCipher,
            'is_default' => !empty($param['is_default']) ? 1 : 0,
            'update_time' => time(),
        ];
        Db::startTrans();
        try {
            if ($data['is_default'] === 1) {
                Db::name('addon_idcsmart_client_level_withdraw_method')->where('client_id', $clientId)->update(['is_default' => 0, 'update_time' => time()]);
            }
            if ($id > 0) {
                $row = Db::name('addon_idcsmart_client_level_withdraw_method')->where('id', $id)->where('client_id', $clientId)->lock(true)->find();
                if (!$row) {
                    Db::rollback();
                    return ['status' => 404, 'msg' => '收款方式不存在'];
                }
                Db::name('addon_idcsmart_client_level_withdraw_method')->where('id', $id)->update($data);
            } else {
                $data['client_id'] = $clientId;
                $data['create_time'] = time();
                $id = (int) Db::name('addon_idcsmart_client_level_withdraw_method')->insertGetId($data);
            }
            ReferralService::audit('withdraw_method_save', $clientId, 0, 'client', $clientId, [
                'method_id' => $id,
                'type' => $type,
                'is_default' => (int) $data['is_default'],
            ], true);
            Db::commit();
            return ['status' => 200, 'msg' => '收款方式已保存', 'data' => ['id' => $id]];
        } catch (\Throwable $e) {
            Db::rollback();
            return ['status' => 400, 'msg' => '收款方式保存失败'];
        }
    }

    public static function methods($clientId)
    {
        return Db::name('addon_idcsmart_client_level_withdraw_method')
            ->field('id,type,account_mask,name_mask,is_default,create_time,update_time')
            ->where('client_id', (int) $clientId)->order('is_default', 'desc')->order('id', 'desc')->select()->toArray();
    }

    public static function deleteMethod($clientId, $methodId)
    {
        $clientId = (int) $clientId;
        $methodId = (int) $methodId;
        Db::startTrans();
        try {
            $method = Db::name('addon_idcsmart_client_level_withdraw_method')
                ->where('id', $methodId)->where('client_id', $clientId)->lock(true)->find();
            if (empty($method)) {
                Db::rollback();
                return ['status' => 404, 'msg' => '收款方式不存在'];
            }
            $used = Db::name('addon_idcsmart_client_level_withdraw')
                ->where('method_id', $methodId)->where('client_id', $clientId)
                ->whereIn('status', [self::PENDING, self::APPROVED])->count();
            if ($used > 0) {
                Db::rollback();
                return ['status' => 400, 'msg' => '该收款方式存在处理中提现，不能删除'];
            }
            Db::name('addon_idcsmart_client_level_withdraw_method')->where('id', $methodId)
                ->where('client_id', $clientId)->delete();
            ReferralService::audit('withdraw_method_delete', $clientId, 0, 'client', $clientId, [
                'method_id' => $methodId,
                'type' => (string) ($method['type'] ?? ''),
            ], true);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return ['status' => 500, 'msg' => '收款方式删除失败，请刷新后重试'];
        }
        return ['status' => 200, 'msg' => '收款方式已删除'];
    }

    public static function create($clientId, $amount, $methodId, $requestKey)
    {
        $clientId = (int) $clientId;
        $methodId = (int) $methodId;
        $requestKey = trim((string) $requestKey);
        try {
            $amount = self::validatedAmount($amount);
        } catch (\InvalidArgumentException $e) {
            return ['status' => 400, 'msg' => $e->getMessage()];
        }
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $requestKey)) {
            return ['status' => 400, 'msg' => '请勿重复提交，请刷新后重试'];
        }
        $existing = Db::name('addon_idcsmart_client_level_withdraw')->where('request_key', $requestKey)->find();
        if ($existing) {
            if ((int) $existing['client_id'] !== $clientId || Money::compare($existing['amount'], $amount) !== 0) {
                return ['status' => 409, 'msg' => '请勿重复提交，请刷新后重试'];
            }
            return ['status' => 200, 'msg' => '提现申请已提交', 'data' => ['id' => (int) $existing['id'], 'business_no' => $existing['business_no']]];
        }
        if (!self::officialIntegrationAvailable()) {
            return ['status' => 400, 'msg' => '提现服务暂不可用，请联系管理员'];
        }
        $policy = BenefitLedgerService::policyForClient($clientId);
        if (Money::compare($amount, $policy['min_withdraw']) < 0) {
            return ['status' => 400, 'msg' => '最低提现金额为 ' . $policy['min_withdraw']];
        }
        $method = Db::name('addon_idcsmart_client_level_withdraw_method')->where('id', $methodId)->where('client_id', $clientId)->find();
        if (!$method) {
            return ['status' => 404, 'msg' => '收款方式不存在'];
        }

        Db::startTrans();
        try {
            BenefitLedgerService::ensureAccount($clientId);
            $account = Db::name('addon_idcsmart_client_level_benefit_account')->where('client_id', $clientId)->lock(true)->find();
            $before = BenefitLedgerService::accountValues($account);
            if (Money::compare($before['debt'], '0.00') > 0) {
                Db::rollback();
                return ['status' => 400, 'msg' => '存在退款待抵扣，暂不能提现'];
            }
            if (Money::compare($before['withdrawable'], $amount) < 0) {
                Db::rollback();
                return ['status' => 400, 'msg' => '可提现余额不足'];
            }
            $after = $before;
            $after['withdrawable'] = Money::subtract($after['withdrawable'], $amount);
            $after['withdraw_frozen'] = Money::add($after['withdraw_frozen'], $amount);
            $businessNo = self::businessNo();
            $eligibleReviewTime = time() + ((int) $policy['withdrawal_review_days'] * 86400);
            $id = (int) Db::name('addon_idcsmart_client_level_withdraw')->insertGetId([
                'business_no' => $businessNo,
                'request_key' => $requestKey,
                'client_id' => $clientId,
                'amount' => $amount,
                'method_id' => $methodId,
                'method_type' => $method['type'],
                'account_cipher' => $method['account_cipher'],
                'account_mask' => $method['account_mask'],
                'name_cipher' => $method['name_cipher'],
                'name_mask' => $method['name_mask'],
                'status' => self::PENDING,
                'admin_id' => 0,
                'official_withdraw_id' => 0,
                'official_method_id' => 0,
                'review_note' => '',
                'paid_reference' => '',
                'eligible_review_time' => $eligibleReviewTime,
                'create_time' => time(),
                'update_time' => time(),
            ]);
            BenefitLedgerService::writeAccount($clientId, $after);
            BenefitLedgerService::flow($clientId, 'withdraw_freeze', 'withdraw', $id, 'withdraw:freeze:' . $businessNo, $before, $after, ['amount' => $amount]);
            Db::commit();
            return ['status' => 200, 'msg' => '提现申请已提交，请等待审核', 'data' => [
                'id' => $id,
                'business_no' => $businessNo,
                'eligible_review_time' => $eligibleReviewTime,
            ]];
        } catch (\Throwable $e) {
            Db::rollback();
            return ['status' => 400, 'msg' => '提现申请失败，请刷新后重试'];
        }
    }

    public static function cancel($clientId, $id)
    {
        return self::release((int) $id, self::PENDING, self::CANCELLED, (int) $clientId, 0, '用户取消');
    }

    public static function officialMethods()
    {
        if (!class_exists(\addon\idcsmart_withdraw\model\IdcsmartWithdrawMethodModel::class)) {
            return [];
        }
        try {
            $result = (new \addon\idcsmart_withdraw\model\IdcsmartWithdrawMethodModel())->idcsmartWithdrawMethodList();
            return is_array($result['list'] ?? null) ? $result['list'] : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** 本人已过冻结期的申请才可交给官方提现入口。 */
    public static function submitOfficial($clientId, $id, $officialMethodId)
    {
        $clientId = (int) $clientId;
        $id = (int) $id;
        $officialMethodId = (int) $officialMethodId;
        if ($clientId <= 0 || $id <= 0 || !function_exists('get_client_id')
            || (int) get_client_id() !== $clientId || !self::officialIntegrationAvailable()) {
            return ['status' => 400, 'msg' => '请本人登录后提交官方提现'];
        }
        $validMethod = false;
        foreach (self::officialMethods() as $method) {
            if ((int) ($method['id'] ?? 0) === $officialMethodId) {
                $validMethod = true;
                break;
            }
        }
        if (!$validMethod) {
            return ['status' => 400, 'msg' => '请选择有效的官方提现方式'];
        }

        Db::startTrans();
        try {
            $row = Db::name('addon_idcsmart_client_level_withdraw')
                ->where('id', $id)->where('client_id', $clientId)->lock(true)->find();
            if (!$row || (string) $row['status'] !== self::PENDING
                || (int) $row['official_withdraw_id'] > 0) {
                Db::rollback();
                return ['status' => 409, 'msg' => '该申请已提交或待核，请刷新记录'];
            }
            if (self::eligibleReviewTime($row) > time()) {
                Db::rollback();
                return ['status' => 400, 'msg' => '提现冻结期尚未结束'];
            }
            if (self::clientHasDebt($clientId)) {
                Db::rollback();
                return ['status' => 400, 'msg' => '存在退款待抵扣，暂不能提现'];
            }
            $account = self::decrypt($row['account_cipher']);
            $name = self::decrypt($row['name_cipher']);
            if ($account === '' || $name === '') {
                Db::rollback();
                return ['status' => 400, 'msg' => '收款资料不可用，请联系管理员'];
            }
            $before = self::officialListSnapshot($clientId);
            if ($before === null) {
                Db::rollback();
                return ['status' => 400, 'msg' => '官方提现记录暂不可核对'];
            }
            $affected = Db::name('addon_idcsmart_client_level_withdraw')
                ->where('id', $id)->where('status', self::PENDING)
                ->update(['status' => 'submitting', 'official_method_id' => $officialMethodId,
                    'review_note' => '官方提交结果待核', 'update_time' => time()]);
            if ((int) $affected !== 1) {
                throw new \RuntimeException('withdraw_submit_race');
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return ['status' => 400, 'msg' => '提交准备失败，请刷新后重试'];
        }

        $result = null;
        try {
            $result = (new \addon\idcsmart_withdraw\model\IdcsmartWithdrawModel())->idcsmartWithdraw([
                'source' => self::OFFICIAL_SOURCE,
                'amount' => $row['amount'],
                'method_id' => $officialMethodId,
                'card_number' => (string) $row['method_type'] === 'bank' ? $account : '',
                'account' => $account,
                'name' => $name,
                'fee' => 0,
            ]);
        } catch (\Throwable $e) {
            // 提交结果未知时先查官方列表；绝不盲目重提。
        }
        $after = self::officialListSnapshot($clientId);
        if ((int) ($result['status'] ?? 0) === 200
            && $after !== null && $after['count'] === $before['count'] + 1
            && $after['latest_id'] > $before['latest_id']) {
            $officialId = $after['latest_id'];
            Db::startTrans();
            try {
                $official = (new IdcsmartWithdrawModel())->where('id', $officialId)->lock(true)->find();
                $linked = Db::name('addon_idcsmart_client_level_withdraw')
                    ->where('official_withdraw_id', $officialId)->find();
                if ($official && !$linked) {
                    $bound = Db::name('addon_idcsmart_client_level_withdraw')
                        ->where('id', $id)->where('client_id', $clientId)
                        ->where('status', 'submitting')->where('official_withdraw_id', 0)
                        ->update(['official_withdraw_id' => $officialId, 'status' => self::PENDING,
                            'review_note' => '已提交官方审核', 'update_time' => time()]);
                    if ((int) $bound === 1) {
                        Db::commit();
                        return ['status' => 200, 'msg' => '已提交官方审核', 'data' => ['official_withdraw_id' => $officialId]];
                    }
                }
                Db::rollback();
            } catch (\Throwable $e) {
                Db::rollback();
            }
        }
        if ($after !== null && $after['count'] === $before['count']
            && is_array($result) && (int) ($result['status'] ?? 0) !== 200) {
            Db::name('addon_idcsmart_client_level_withdraw')
                ->where('id', $id)->where('client_id', $clientId)->where('status', 'submitting')
                ->where('official_withdraw_id', 0)
                ->update(['status' => self::PENDING, 'review_note' => '官方提交未成功，请核对方式后重试', 'update_time' => time()]);
            return ['status' => 400, 'msg' => (string) ($result['msg'] ?? '官方提交未成功，请稍后重试')];
        }
        return ['status' => 409, 'msg' => '官方提交结果待核，请勿重复申请'];
    }

    private static function officialListSnapshot($clientId)
    {
        try {
            $result = (new \addon\idcsmart_withdraw\model\IdcsmartWithdrawModel())
                ->idcsmartWithdrawList(['source' => self::OFFICIAL_SOURCE, 'client_id' => (int) $clientId,
                    'limit' => 1, 'page' => 1, 'sort' => 'desc', 'orderby' => 'id'], 'home');
            if (!is_array($result) || !isset($result['count']) || !is_array($result['list'] ?? null)) {
                return null;
            }
            return ['count' => (int) $result['count'],
                'latest_id' => (int) ($result['list'][0]['id'] ?? 0)];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 管理员只在核对原生单据后恢复未知提交；绝不从此入口创建官方单。 */
    public static function recoverOfficialSubmission($id, $action, $officialId, $evidence, $adminId)
    {
        $id = (int) $id;
        $officialId = (int) $officialId;
        $adminId = (int) $adminId;
        $action = trim((string) $action);
        $evidence = trim((string) $evidence);
        $evidenceLength = function_exists('mb_strlen') ? mb_strlen($evidence, 'UTF-8') : strlen($evidence);
        if ($id <= 0 || $adminId <= 0 || !in_array($action, ['bind', 'unlock'], true)
            || $evidenceLength < 10 || $evidenceLength > 450
            || ($action === 'bind' && $officialId <= 0)) {
            return ['status' => 400, 'msg' => '请填写有效的复核动作、原生单据和核对依据'];
        }
        Db::startTrans();
        try {
            $row = Db::name('addon_idcsmart_client_level_withdraw')->where('id', $id)->lock(true)->find();
            if (!$row) {
                Db::rollback();
                return ['status' => 404, 'msg' => '本地提现申请不存在'];
            }
            if ($action === 'bind' && (int) $row['official_withdraw_id'] === $officialId) {
                Db::rollback();
                return ['status' => 200, 'msg' => '该申请已关联所核原生单据'];
            }
            if ($action === 'unlock' && (string) $row['status'] === self::PENDING
                && (int) $row['official_withdraw_id'] === 0
                && strpos((string) $row['review_note'], '人工确认未创建：') === 0) {
                Db::rollback();
                return ['status' => 200, 'msg' => '该申请已解锁'];
            }
            if ((string) $row['status'] !== 'submitting' || (int) $row['official_withdraw_id'] !== 0) {
                Db::rollback();
                return ['status' => 409, 'msg' => '该申请并非待核的未知提交'];
            }
            $account = self::decrypt($row['account_cipher']);
            $name = self::decrypt($row['name_cipher']);
            if ($account === '' || $name === '') {
                Db::rollback();
                return ['status' => 400, 'msg' => '本地收款资料无法核对'];
            }
            if ($action === 'bind') {
                $official = (new IdcsmartWithdrawModel())->where('id', $officialId)->lock(true)->find();
                $duplicate = Db::name('addon_idcsmart_client_level_withdraw')
                    ->where('official_withdraw_id', $officialId)->where('id', '<>', $id)->find();
                $methodId = (int) ($row['official_method_id'] ?? 0);
                if (!$official || $duplicate || $methodId <= 0
                    || (string) $official['source'] !== self::OFFICIAL_SOURCE
                    || (int) $official['client_id'] !== (int) $row['client_id']
                    || (int) $official['addon_idcsmart_withdraw_method_id'] !== $methodId
                    || Money::compare($official['amount'], $row['amount']) !== 0
                    || (string) $official['account'] !== $account
                    || (string) $official['name'] !== $name
                    || (int) $official['create_time'] < (int) $row['update_time']
                    || (int) $official['create_time'] > time()) {
                    Db::rollback();
                    return ['status' => 409, 'msg' => '原生单据身份不匹配或已有本地关联'];
                }
                $changes = ['official_withdraw_id' => $officialId, 'status' => self::PENDING,
                    'review_note' => '人工核对绑定：' . $evidence, 'admin_id' => $adminId, 'update_time' => time()];
                $event = 'withdraw_recovery_bind';
            } else {
                if ((int) $row['update_time'] > time() - 600) {
                    Db::rollback();
                    return ['status' => 409, 'msg' => '提交仍可能进行中，请稍后复核'];
                }
                $possible = (new IdcsmartWithdrawModel())
                    ->where('source', self::OFFICIAL_SOURCE)->where('client_id', (int) $row['client_id'])
                    ->where('amount', $row['amount'])->where('account', $account)->where('name', $name)
                    ->where('create_time', '>=', (int) $row['update_time'])->find();
                if ($possible) {
                    Db::rollback();
                    return ['status' => 409, 'msg' => '仍有可能对应的原生单据，不可解锁重提'];
                }
                $changes = ['status' => self::PENDING, 'review_note' => '人工确认未创建：' . $evidence,
                    'admin_id' => $adminId, 'update_time' => time()];
                $event = 'withdraw_recovery_unlock';
            }
            $affected = Db::name('addon_idcsmart_client_level_withdraw')
                ->where('id', $id)->where('status', 'submitting')->where('official_withdraw_id', 0)
                ->update($changes);
            if ((int) $affected !== 1) {
                throw new \RuntimeException('withdraw_recovery_race');
            }
            ReferralService::audit($event, (int) $row['client_id'], 0, 'admin', $adminId,
                ['withdraw_id' => $id, 'official_withdraw_id' => $officialId, 'evidence' => $evidence], true);
            Db::commit();
            return ['status' => 200, 'msg' => $action === 'bind' ? '已关联原生单据' : '已确认无单并解锁'];
        } catch (\Throwable $e) {
            Db::rollback();
            return ['status' => 400, 'msg' => '复核未完成，请检查数据后重试'];
        }
    }

    /** 冻结期后的申请仅报告可提交状态；官方创建必须由本人显式发起。 */
    public static function publishEligibleToOfficial($limit = 100, $clientId = 0)
    {
        $limit = min(500, max(1, (int) $limit));
        $clientId = (int) $clientId;
        if (!self::officialIntegrationAvailable()) {
            return ['status' => 400, 'msg' => '官方提现插件不可用', 'data' => ['published' => 0]];
        }
        $ready = 0;
        $lastId = 0;
        do {
            $query = Db::name('addon_idcsmart_client_level_withdraw')
                ->where('status', self::PENDING)->where('official_withdraw_id', 0)
                ->where('id', '>', $lastId)->order('id', 'asc');
            if ($clientId > 0) {
                $query->where('client_id', $clientId);
            }
            $rows = $query->limit($limit)->select()->toArray();
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                if (self::eligibleReviewTime($row) <= time()) {
                    $ready++;
                }
            }
        } while (count($rows) === $limit);
        return ['status' => 200, 'msg' => '可提交申请已核对', 'data' => ['ready' => $ready, 'published' => 0]];
    }

    /**
     * 官方确认汇款没有事件 Hook，分钟任务和用户查询时均做幂等对账。
     */
    public static function syncOfficialStatuses($limit = 200, $clientId = 0)
    {
        $limit = min(1000, max(1, (int) $limit));
        $clientId = (int) $clientId;
        if (!self::officialIntegrationAvailable()) {
            return ['status' => 400, 'msg' => '官方提现插件不可用', 'data' => ['synced' => 0]];
        }
        $synced = 0;
        $lastId = 0;
        do {
            $query = Db::name('addon_idcsmart_client_level_withdraw')
                ->where('official_withdraw_id', '>', 0)
                ->whereIn('status', [self::PENDING, self::APPROVED])
                ->where('id', '>', $lastId)->order('id', 'asc');
            if ($clientId > 0) {
                $query->where('client_id', $clientId);
            }
            $rows = $query->field('id,client_id,official_withdraw_id')->limit($limit)->select()->toArray();
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
            $official = (new IdcsmartWithdrawModel())->alias('w')
                ->leftJoin('transaction t', 't.id=w.transaction_id')
                ->field('w.id,w.source,w.status,w.reason,w.transaction_id,w.update_time,t.transaction_number')
                ->where('w.id', (int) $row['official_withdraw_id'])
                ->where('w.source', self::OFFICIAL_SOURCE)
                ->find();
            if (!$official) {
                continue;
            }
            $status = (int) $official['status'];
            // 官方尚未汇款且有退款欠额时，保留冻结等待官方处理。
            // 已确认汇款(status=3)则如实同步，欠额留待后续权益抵扣。
            if (in_array($status, [0, 1], true) && self::clientHasDebt((int) $row['client_id'])) {
                // 官方尚未驳回或汇款，保持冻结并等待官方处理。
                continue;
            }
            if ($status === 1) {
                self::markOfficialApproved((int) $official['id'], 0);
                $synced++;
            } elseif ($status === 2) {
                self::markOfficialRejected((int) $official['id'], (string) ($official['reason'] ?? ''), 0);
                $synced++;
            } elseif ($status === 3) {
                self::markOfficialApproved((int) $official['id'], 0);
                $reference = trim((string) ($official['transaction_number'] ?? ''));
                self::markOfficialPaid((int) $official['id'], $reference !== '' ? $reference : 'OFFICIAL-' . (int) $official['id']);
                $synced++;
            }
            }
        } while (count($rows) === $limit);
        return ['status' => 200, 'msg' => '官方提现对账完成', 'data' => ['synced' => $synced]];
    }

    /**
     * 退款冲正后处理未进入官方审核的申请；已进入官方流程的保留冻结待核。
     *
     * 一笔提现可能大于本次退款短缺，本地未提交申请整笔驳回后返还净额。
     * 官方已汇款记录只做如实对账，不能伪撤销。
     */
    public static function reconcileRefundExposure($clientId, $orderId = 0)
    {
        $clientId = (int) $clientId;
        $orderId = (int) $orderId;
        if ($clientId <= 0) {
            return ['status' => 400, 'msg' => '用户参数错误', 'data' => ['rejected' => 0, 'paid' => 0, 'remaining_debt' => '0.00']];
        }

        $rejected = 0;
        $paid = 0;
        $lastId = 0;
        while (self::clientHasDebt($clientId)) {
            $rows = Db::name('addon_idcsmart_client_level_withdraw')
                ->where('client_id', $clientId)
                ->whereIn('status', [self::PENDING, self::APPROVED])
                ->where('id', '>', $lastId)->order('id', 'asc')
                ->limit(20)->select()->toArray();
            if (empty($rows)) {
                break;
            }
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                if (!self::clientHasDebt($clientId)) {
                    break;
                }
                $outcome = self::rejectWithdrawalForRefund((int) $row['id'], $orderId);
                if ($outcome === 'rejected') {
                    $rejected++;
                } elseif ($outcome === 'paid') {
                    $paid++;
                }
            }
        }

        $remainingDebt = self::clientDebt($clientId);
        ReferralService::audit('withdraw_refund_reconcile', $clientId, 0, 'system', 0, [
            'order_id' => $orderId,
            'rejected' => $rejected,
            'paid' => $paid,
            'remaining_debt' => $remainingDebt,
        ]);
        return ['status' => 200, 'msg' => '退款在途提现对账完成', 'data' => [
            'rejected' => $rejected,
            'paid' => $paid,
            'remaining_debt' => $remainingDebt,
        ]];
    }

    public static function handleOfficialEvent($event, $param)
    {
        if ((string) ($param['source'] ?? '') !== self::OFFICIAL_SOURCE) {
            return true;
        }
        $officialId = (int) ($param['id'] ?? 0);
        if ($officialId <= 0) {
            return true;
        }
        $adminId = function_exists('get_admin_id') ? (int) get_admin_id() : 0;
        if ($event === 'pass') {
            self::markOfficialApproved($officialId, $adminId);
        } elseif ($event === 'reject') {
            self::markOfficialRejected($officialId, (string) ($param['reason'] ?? '官方提现驳回'), $adminId);
        } elseif ($event === 'reopen_approved' || $event === 'reopen_pending') {
            // 驳回时冻结额已释放并可能被使用，官方的“恢复状态”不能
            // 无条件重新冻结。保持财务守恒，要求用户重新提交新申请。
            ReferralService::audit('withdraw_official_reopened_needs_review', 0, 0, 'admin', $adminId,
                ['official_withdraw_id' => $officialId]);
        }
        return true;
    }

    private static function markOfficialApproved($officialId, $adminId)
    {
        Db::startTrans();
        try {
            $row = Db::name('addon_idcsmart_client_level_withdraw')
                ->where('official_withdraw_id', (int) $officialId)->lock(true)->find();
            if (!$row) {
                Db::rollback();
                return false;
            }
            if ((string) $row['status'] === self::PAID) {
                Db::commit();
                return true;
            }
            if (in_array((string) $row['status'], [self::REJECTED, self::CANCELLED], true)) {
                Db::rollback();
                return false;
            }
            BenefitLedgerService::ensureAccount((int) $row['client_id']);
            $benefitAccount = Db::name('addon_idcsmart_client_level_benefit_account')
                ->where('client_id', (int) $row['client_id'])->lock(true)->find();
            if (Money::compare($benefitAccount['debt'] ?? 0, '0.00') > 0) {
                $clientId = (int) $row['client_id'];
                Db::rollback();
                self::reconcileRefundExposure($clientId);
                return false;
            }
            if ((string) $row['status'] === self::APPROVED) {
                Db::commit();
                return true;
            }
            if (self::eligibleReviewTime($row) > time()) {
                Db::rollback();
                return false;
            }
            $affected = Db::name('addon_idcsmart_client_level_withdraw')->where('id', (int) $row['id'])
                ->where('status', self::PENDING)->update([
                    'status' => self::APPROVED,
                    'admin_id' => (int) $adminId,
                    'review_note' => '官方提现审核通过',
                    'update_time' => time(),
                ]);
            if ((int) $affected !== 1) {
                throw new \RuntimeException('official_approve_race');
            }
            ReferralService::audit('withdraw_approve_official', (int) $row['client_id'], 0, 'admin', (int) $adminId, [
                'withdraw_id' => (int) $row['id'],
                'official_withdraw_id' => (int) $officialId,
                'amount' => $row['amount'],
            ], true);
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            return false;
        }
    }

    private static function markOfficialRejected($officialId, $reason, $adminId)
    {
        $row = Db::name('addon_idcsmart_client_level_withdraw')->where('official_withdraw_id', (int) $officialId)->find();
        if (!$row || in_array((string) $row['status'], [self::REJECTED, self::CANCELLED], true)) {
            return true;
        }
        if ((string) $row['status'] === self::PAID) {
            return false;
        }
        $result = self::release((int) $row['id'], null, self::REJECTED, 0, (int) $adminId, $reason !== '' ? $reason : '官方提现驳回');
        return (int) ($result['status'] ?? 0) === 200;
    }

    private static function markOfficialPaid($officialId, $reference)
    {
        Db::startTrans();
        try {
            $row = Db::name('addon_idcsmart_client_level_withdraw')
                ->where('official_withdraw_id', (int) $officialId)->lock(true)->find();
            if (!$row) {
                Db::rollback();
                return false;
            }
            if ((string) $row['status'] === self::PAID) {
                Db::commit();
                return true;
            }
            if ((string) $row['status'] === self::PENDING) {
                Db::name('addon_idcsmart_client_level_withdraw')->where('id', (int) $row['id'])->where('status', self::PENDING)
                    ->update(['status' => self::APPROVED, 'review_note' => '官方提现已通过', 'update_time' => time()]);
                $row['status'] = self::APPROVED;
            }
            if ((string) $row['status'] !== self::APPROVED) {
                Db::rollback();
                return false;
            }
            $clientId = (int) $row['client_id'];
            BenefitLedgerService::ensureAccount($clientId);
            $account = Db::name('addon_idcsmart_client_level_benefit_account')->where('client_id', $clientId)->lock(true)->find();
            $before = BenefitLedgerService::accountValues($account);
            if (Money::compare($before['withdraw_frozen'], $row['amount']) < 0) {
                throw new \RuntimeException('official_paid_frozen_mismatch');
            }
            $after = $before;
            $after['withdraw_frozen'] = Money::subtract($after['withdraw_frozen'], $row['amount']);
            $affected = Db::name('addon_idcsmart_client_level_withdraw')->where('id', (int) $row['id'])
                ->where('status', self::APPROVED)->update([
                    'status' => self::PAID,
                    'review_note' => '官方提现已确认汇款',
                    'paid_reference' => substr(trim((string) $reference), 0, 100),
                    'paid_time' => time(),
                    'update_time' => time(),
                ]);
            if ((int) $affected !== 1) {
                throw new \RuntimeException('official_paid_race');
            }
            BenefitLedgerService::writeAccount($clientId, $after);
            BenefitLedgerService::flow($clientId, 'withdraw_paid', 'withdraw', (int) $row['id'], 'withdraw:paid:' . $row['business_no'], $before, $after, [
                'amount' => $row['amount'],
                'paid_reference' => substr(trim((string) $reference), 0, 100),
                'official_withdraw_id' => (int) $officialId,
            ]);
            ReferralService::audit('withdraw_paid_official', $clientId, 0, 'system', 0, [
                'withdraw_id' => (int) $row['id'],
                'official_withdraw_id' => (int) $officialId,
                'amount' => $row['amount'],
            ], true);
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            return false;
        }
    }

    private static function rejectWithdrawalForRefund($id, $orderId)
    {
        Db::startTrans();
        try {
            $row = Db::name('addon_idcsmart_client_level_withdraw')->where('id', (int) $id)->lock(true)->find();
            if (!$row || !in_array((string) $row['status'], [self::PENDING, self::APPROVED], true)) {
                Db::commit();
                return 'skipped';
            }

            $officialId = (int) ($row['official_withdraw_id'] ?? 0);
            if ($officialId > 0) {
                $official = (new IdcsmartWithdrawModel())
                    ->where('id', $officialId)->where('source', self::OFFICIAL_SOURCE)->lock(true)->find();
                if ($official && (int) $official['status'] === 3) {
                    Db::commit();
                    return self::markOfficialPaid($officialId, self::officialPaidReference($official)) ? 'paid' : 'skipped';
                }
                if (!$official || in_array((int) $official['status'], [0, 1], true)) {
                    Db::commit();
                    return 'needs_official_action';
                }
            }

            $clientId = (int) $row['client_id'];
            BenefitLedgerService::ensureAccount($clientId);
            $account = Db::name('addon_idcsmart_client_level_benefit_account')
                ->where('client_id', $clientId)->lock(true)->find();
            $before = BenefitLedgerService::accountValues($account);
            if (Money::compare($before['withdraw_frozen'], $row['amount']) < 0) {
                throw new \RuntimeException('refund_reconcile_frozen_mismatch');
            }
            $after = $before;
            $after['withdraw_frozen'] = Money::subtract($after['withdraw_frozen'], $row['amount']);
            $offset = Money::min($after['debt'], $row['amount']);
            $after['debt'] = Money::subtract($after['debt'], $offset);
            $after['withdrawable'] = Money::add($after['withdrawable'], Money::subtract($row['amount'], $offset));

            $affected = Db::name('addon_idcsmart_client_level_withdraw')->where('id', (int) $row['id'])
                ->where('status', (string) $row['status'])->update([
                    'status' => self::REJECTED,
                    'admin_id' => 0,
                    'review_note' => '关联推广订单退款，申请已撤销，请按剩余净权益重新提交',
                    'update_time' => time(),
                ]);
            if ((int) $affected !== 1) {
                throw new \RuntimeException('refund_reconcile_status_race');
            }
            BenefitLedgerService::writeAccount($clientId, $after);
            BenefitLedgerService::flow(
                $clientId,
                'withdraw_refund_release',
                'withdraw',
                (int) $row['id'],
                'withdraw:refund_release:' . $row['business_no'],
                $before,
                $after,
                ['amount' => $row['amount'], 'debt_offset' => $offset, 'order_id' => (int) $orderId, 'official_withdraw_id' => $officialId]
            );
            ReferralService::audit('withdraw_refund_rejected', $clientId, 0, 'system', 0, [
                'withdraw_id' => (int) $row['id'],
                'official_withdraw_id' => $officialId,
                'order_id' => (int) $orderId,
                'amount' => $row['amount'],
                'debt_offset' => $offset,
            ], true);
            Db::commit();
            return 'rejected';
        } catch (\Throwable $e) {
            Db::rollback();
            return 'error';
        }
    }

    private static function clientHasDebt($clientId)
    {
        return Money::compare(self::clientDebt((int) $clientId), '0.00') > 0;
    }

    private static function clientDebt($clientId)
    {
        $value = Db::name('addon_idcsmart_client_level_benefit_account')
            ->where('client_id', (int) $clientId)->value('debt');
        if ($value === null) {
            throw new \RuntimeException('withdraw_debt_unavailable');
        }
        return Money::normalize($value);
    }

    private static function officialPaidReference($official)
    {
        if (is_object($official) && method_exists($official, 'toArray')) {
            $official = $official->toArray();
        }
        $official = is_array($official) ? $official : [];
        $transactionId = (int) ($official['transaction_id'] ?? 0);
        if ($transactionId > 0) {
            $reference = trim((string) Db::name('transaction')->where('id', $transactionId)->value('transaction_number'));
            if ($reference !== '') {
                return $reference;
            }
        }
        return 'OFFICIAL-' . (int) ($official['id'] ?? 0);
    }

    private static function eligibleReviewTime($row)
    {
        $row = is_array($row) ? $row : [];
        $eligible = (int) ($row['eligible_review_time'] ?? 0);
        if ($eligible > 0) {
            return $eligible;
        }
        $policy = BenefitLedgerService::policyForClient((int) ($row['client_id'] ?? 0));
        $eligible = (int) ($row['create_time'] ?? time()) + ((int) $policy['withdrawal_review_days'] * 86400);
        if (!empty($row['id'])) {
            Db::name('addon_idcsmart_client_level_withdraw')->where('id', (int) $row['id'])
                ->where('eligible_review_time', 0)->update(['eligible_review_time' => $eligible, 'update_time' => time()]);
        }
        return $eligible;
    }

    private static function officialIntegrationAvailable()
    {
        try {
            $plugin = Db::name('plugin')->where('module', 'addon')->where('name', 'IdcsmartWithdraw')->find();
            if (!$plugin || (int) $plugin['status'] !== 1) {
                return false;
            }
            return class_exists(\addon\idcsmart_withdraw\model\IdcsmartWithdrawModel::class)
                && !empty(self::officialMethods());
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function listRows($clientId, $param = [], $admin = false)
    {
        if (!$admin && (int) $clientId > 0) {
            self::syncOfficialStatuses(50, (int) $clientId);
        }
        $page = max(1, (int) ($param['page'] ?? 1));
        $limit = min(100, max(1, (int) ($param['limit'] ?? 20)));
        $query = Db::name('addon_idcsmart_client_level_withdraw');
        if (!$admin) {
            $query->where('client_id', (int) $clientId);
        } elseif (!empty($param['client_id'])) {
            $query->where('client_id', (int) $param['client_id']);
        }
        if (!empty($param['status'])) {
            $query->where('status', trim((string) $param['status']));
        }
        $count = (int) (clone $query)->count();
        $list = $query->field('id,business_no,client_id,amount,method_type,account_mask,name_mask,status,admin_id,official_withdraw_id,official_method_id,review_note,paid_reference,paid_time,eligible_review_time,create_time,update_time')
            ->order('id', 'desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['eligible_review_time'] = self::eligibleReviewTime($row);
        }
        unset($row);
        return ['list' => $list, 'count' => $count];
    }

    private static function release($id, $requiredStatus, $targetStatus, $ownerClientId, $adminId, $note)
    {
        Db::startTrans();
        try {
            $query = Db::name('addon_idcsmart_client_level_withdraw')->where('id', (int) $id);
            if ($ownerClientId > 0) {
                $query->where('client_id', $ownerClientId);
            }
            $row = $query->lock(true)->find();
            if (!$row) {
                Db::rollback();
                return ['status' => 404, 'msg' => '提现记录不存在'];
            }
            $allowed = $requiredStatus !== null
                ? [(string) $requiredStatus]
                : [self::PENDING, self::APPROVED];
            if (!in_array((string) $row['status'], $allowed, true)) {
                Db::rollback();
                return ['status' => 400, 'msg' => '当前状态不能执行该操作'];
            }
            if ($targetStatus === self::CANCELLED && (int) ($row['official_withdraw_id'] ?? 0) > 0) {
                Db::rollback();
                return ['status' => 400, 'msg' => '该申请已进入审核流程，暂时不能取消'];
            }
            $clientId = (int) $row['client_id'];
            BenefitLedgerService::ensureAccount($clientId);
            $account = Db::name('addon_idcsmart_client_level_benefit_account')->where('client_id', $clientId)->lock(true)->find();
            $before = BenefitLedgerService::accountValues($account);
            if (Money::compare($before['withdraw_frozen'], $row['amount']) < 0) {
                throw new \RuntimeException('withdraw_frozen_mismatch');
            }
            $after = $before;
            $after['withdraw_frozen'] = Money::subtract($after['withdraw_frozen'], $row['amount']);
            if (Money::compare($after['debt'], '0.00') > 0) {
                $offset = Money::min($after['debt'], $row['amount']);
                $after['debt'] = Money::subtract($after['debt'], $offset);
                $after['withdrawable'] = Money::add($after['withdrawable'], Money::subtract($row['amount'], $offset));
            } else {
                $after['withdrawable'] = Money::add($after['withdrawable'], $row['amount']);
            }
            $affected = Db::name('addon_idcsmart_client_level_withdraw')->where('id', (int) $id)
                ->where('status', (string) $row['status'])->update([
                    'status' => $targetStatus, 'admin_id' => (int) $adminId,
                    'review_note' => self::textLimit($note, 500), 'update_time' => time(),
                ]);
            if ((int) $affected !== 1) {
                throw new \RuntimeException('withdraw_status_race');
            }
            BenefitLedgerService::writeAccount($clientId, $after);
            BenefitLedgerService::flow($clientId, 'withdraw_release', 'withdraw', (int) $id, 'withdraw:release:' . $row['business_no'], $before, $after, ['target_status' => $targetStatus]);
            ReferralService::audit('withdraw_' . $targetStatus, $clientId, 0, $adminId > 0 ? 'admin' : 'client', $adminId > 0 ? $adminId : $clientId, ['withdraw_id' => (int) $id, 'amount' => $row['amount']], true);
            Db::commit();
            return ['status' => 200, 'msg' => $targetStatus === self::CANCELLED ? '提现已取消' : '提现已驳回并释放冻结金额'];
        } catch (\Throwable $e) {
            Db::rollback();
            return ['status' => 400, 'msg' => '提现状态更新失败，请刷新后重试'];
        }
    }

    private static function encrypt($value)
    {
        if (!function_exists('aes_password_encode')) {
            return '';
        }
        try {
            return (string) aes_password_encode((string) $value);
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function decrypt($value)
    {
        if (!function_exists('aes_password_decode')) {
            return '';
        }
        try {
            return (string) aes_password_decode((string) $value);
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function maskAccount($account)
    {
        $account = trim((string) $account);
        $length = strlen($account);
        if ($length <= 4) {
            return str_repeat('*', max(2, $length));
        }
        return substr($account, 0, 2) . str_repeat('*', min(10, $length - 4)) . substr($account, -2);
    }

    private static function maskName($name)
    {
        $name = trim((string) $name);
        if ($name === '') {
            return '';
        }
        return (function_exists('mb_substr') ? mb_substr($name, 0, 1, 'UTF-8') : substr($name, 0, 1)) . '**';
    }

    private static function validatedAmount($value)
    {
        $value = trim((string) $value);
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            throw new \InvalidArgumentException('提现金额格式错误');
        }
        $value = Money::normalize($value);
        if (Money::compare($value, '0.00') <= 0) {
            throw new \InvalidArgumentException('提现金额必须大于零');
        }
        return $value;
    }

    private static function textLimit($value, $length)
    {
        $value = trim((string) $value);
        return function_exists('mb_substr')
            ? mb_substr($value, 0, (int) $length, 'UTF-8')
            : substr($value, 0, (int) $length);
    }

    private static function businessNo()
    {
        try {
            return 'CLW' . date('YmdHis') . strtoupper(bin2hex(random_bytes(5)));
        } catch (\Throwable $e) {
            return 'CLW' . date('YmdHis') . strtoupper(substr(md5(uniqid('', true)), 0, 10));
        }
    }
}
