<?php

namespace addon\idcsmart_client_level\model;

use app\common\model\OrderModel;
use app\common\model\ProductModel;
use think\facade\Db;

/** Bring this plugin's earned new-purchase grade into the native checkout bill. */
final class OrderPricingService
{
    private const DESCRIPTION = '用户等级新购减免[IdcsmartClientLevel]';
    private static $pending = null;
    private static $capturing = false;
    private static $captured = [];

    public static function recordNativeGrade(array $input, array $result): void
    {
        if (self::$capturing && ($input['scene'] ?? '') === 'host'
            && (int) ($result['status'] ?? 0) === 200
            && is_numeric($input['amount'] ?? null)
            && is_numeric($result['data']['discount'] ?? null)) {
            self::$captured[] = [
                'client_id' => (int) ($input['client_id'] ?? 0),
                'product_id' => (int) ($input['product_id'] ?? 0),
                'amount' => (string) $input['amount'],
                'discount' => (string) $result['data']['discount'],
            ];
        }
    }

    private static function captureNativeQuote(array $input): array
    {
        $oldCapturing = self::$capturing;
        $oldCaptured = self::$captured;
        self::$capturing = true;
        self::$captured = [];
        try {
            $quote = (new ProductModel())->productCalculatePrice($input);
            $captured = self::$captured;
        } finally {
            self::$capturing = $oldCapturing;
            self::$captured = $oldCaptured;
        }
        return ['quote' => $quote, 'own' => $captured];
    }

    private static function ownNativeGrade(array $captured, int $clientId, int $productId): ?array
    {
        $matches = array_values(array_filter($captured, static function ($row) use ($clientId, $productId) {
            return $row['client_id'] === $clientId && $row['product_id'] === $productId;
        }));
        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function adjustQuote(array $input, array $result, ?array $capturedPlain = null): array
    {
        if ((int) ($result['status'] ?? 0) !== 200) {
            return $result;
        }
        $data = $result['data'] ?? null;
        $options = $input['config_options'] ?? null;
        $qty = ctype_digit((string) ($input['qty'] ?? '')) ? (int) $input['qty'] : 0;
        $clientId = (int) get_client_id();
        $productId = (int) ($input['product_id'] ?? 0);
        if ($clientId <= 0 || $productId <= 0 || $qty <= 1
            || !is_array($data) || !is_array($options)
            || !isset($options['promo_code']) || !is_string($options['promo_code'])
            || $options['promo_code'] === '' || !is_numeric($data['price'] ?? null)
            || !is_numeric($data['price_total'] ?? null)
            || !is_numeric($data['price_promo_code_discount'] ?? null)
            || bccomp((string) $data['price_promo_code_discount'], '0', 2) <= 0
            || bccomp((string) ($data['price_client_level_discount'] ?? 0), '0', 2) !== 0
            || bccomp((string) ($data['discount'] ?? 0), '0', 2) !== 0) {
            return $result;
        }
        $couponInput = [
            'host_id' => 0, 'price' => bcdiv((string) $data['price'], (string) $qty, 2),
            'scene' => 'new', 'qty' => 1, 'duration' => $data['duration'] ?? 0,
            'product_id' => $productId, 'promo_code' => $options['promo_code'],
        ];
        $single = self::oneCoupon(hook('apply_promo_code', $couponInput));
        $couponInput['qty'] = $qty;
        $multiple = self::oneCoupon(hook('apply_promo_code', $couponInput));
        if (!$single || !$multiple || (int) ($single['id'] ?? 0) <= 0
            || (int) $single['id'] !== (int) ($multiple['id'] ?? 0)
            || (int) ($single['exclude_with_client_level'] ?? 0) !== 1
            || (int) ($multiple['exclude_with_client_level'] ?? 0) !== 1
            || !is_numeric($single['discount'] ?? null) || !is_numeric($multiple['discount'] ?? null)
            || bccomp((string) $single['discount'], (string) $multiple['discount'], 2) !== 0
            || bccomp((string) $single['discount'], (string) $data['price_promo_code_discount'], 2) !== 0) {
            return $result;
        }
        $plainInput = $input;
        unset($plainInput['config_options']['promo_code']);
        if (isset($plainInput['config_options']['customfield'])
            && is_array($plainInput['config_options']['customfield'])) {
            unset($plainInput['config_options']['customfield']['promo_code']);
        }
        $capturedPlain = $capturedPlain ?? self::captureNativeQuote($plainInput);
        $plain = $capturedPlain['quote'];
        $plainData = $plain['data'] ?? null;
        if ((int) ($plain['status'] ?? 0) !== 200 || !is_array($plainData)
            || !is_numeric($plainData['price'] ?? null)
            || bccomp((string) $plainData['price'], (string) $data['price'], 2) !== 0
            || array_key_exists('discount_order_price', $plainData) !== array_key_exists('discount_order_price', $data)
            || (isset($plainData['discount_order_price']) && (!is_numeric($data['discount_order_price'] ?? null)
                || bccomp((string) $plainData['discount_order_price'], (string) $data['discount_order_price'], 2) !== 0))
            || !is_numeric($plainData['discount'] ?? null)
            || !is_numeric($plainData['price_client_level_discount'] ?? null)
            || bccomp((string) $plainData['discount'], '0', 2) <= 0
            || ($plainData['duration'] ?? null) !== ($data['duration'] ?? null)
            || ($plainData['sub_host'] ?? null) !== ($data['sub_host'] ?? null)) {
            return $result;
        }
        $own = self::ownNativeGrade($capturedPlain['own'], $clientId, $productId);
        if (!$own || !is_numeric($own['amount'] ?? null)
            || (isset($plainData['discount_order_price']) && bccomp((string) $own['amount'],
                (string) $plainData['discount_order_price'], 2) !== 0)) {
            return $result;
        }
        $ownDiscount = $own['discount'];
        if (!is_numeric($ownDiscount)
            || bccomp((string) $ownDiscount, (string) $plainData['discount'], 2) !== 0) {
            return $result;
        }
        $plainGrade = (string) $plainData['price_client_level_discount'];
        $fullGrade = bcmul((string) $ownDiscount, (string) $qty, 2);
        $partialGrade = bcmul((string) $ownDiscount, (string) ($qty - 1), 2);
        // A fully exclusive event promotion owns every unit. A once-only event
        // may already leave precisely the remaining units to this grade.
        if (bccomp($plainGrade, $fullGrade, 2) !== 0
            && bccomp($plainGrade, $partialGrade, 2) !== 0) {
            return $result;
        }
        $gradeTotal = $partialGrade;
        $remaining = bcsub((string) $data['price_total'], $gradeTotal, 2);
        if (bccomp($remaining, '0', 2) < 0) {
            return $result;
        }
        $result['data']['discount'] = (string) $ownDiscount;
        $result['data']['price_client_level_discount'] = $gradeTotal;
        $result['data']['price_total'] = $remaining;
        return $result;
    }

    public static function before(array $event)
    {
        self::$pending = null;
        $clientId = (int) ($event['client_id'] ?? 0);
        if ($clientId <= 0 || !function_exists('get_client_id') || (int) get_client_id() !== $clientId
            || app('http')->getName() !== 'home'
            || (int) (request()->param('is_downstream') ?? 0) === 1) {
            return ['status' => 200];
        }
        $entries = isset($event['cart']) && is_array($event['cart']) ? $event['cart']
            : (isset($event['param']) && is_array($event['param']) ? [$event['param']] : []);
        $plan = [];
        $hasDiscount = false;
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                return ['status' => 200];
            }
            $productId = (int) ($entry['product_id'] ?? 0);
            $qty = (int) ($entry['qty'] ?? 1);
            if ($productId <= 0 || $qty < 1) {
                return ['status' => 200];
            }
            $amounts = array_fill(0, $qty, '0.00');
            // A module that already returned a grade discount owns its own bill.
            if (!empty($entry['config_options']['host_id'])
                || (float) ($entry['discount'] ?? 0) > 0
                || self::containsOwnItem($entry['order_item'] ?? [])) {
                self::appendPlan($plan, $productId, $amounts);
                continue;
            }
            $options = $entry['config_options'] ?? [];
            if (!is_array($options)) {
                return ['status' => 200];
            }
            // CartModel passes each row's customfield into the newly created
            // host_customfield map. PromoCode redeems that host value, even if
            // checkout's global customfield contains another code.
            $couponCode = $entry['customfield']['promo_code'] ?? '';
            if ($couponCode !== '' && !is_string($couponCode)) {
                return ['status' => 200];
            }
            unset($options['promo_code']);
            if (isset($options['customfield']) && is_array($options['customfield'])) {
                unset($options['customfield']['promo_code']);
            }
            if ($couponCode !== '') {
                $options['promo_code'] = $couponCode;
            }
            // Preserve the same checkout configuration and upstream-specific
            // fields; the native quote recalculates price and duration itself.
            $input = $entry;
            unset($input['price'], $input['discount'], $input['order_item'], $input['duration']);
            $input['product_id'] = $productId;
            $input['qty'] = $qty;
            $input['config_options'] = $options;
            $nativeCaptured = self::captureNativeQuote($input);
            $native = $nativeCaptured['quote'];
            if ((int) ($native['status'] ?? 0) !== 200 || !is_array($native['data'] ?? null)) {
                self::appendPlan($plan, $productId, $amounts);
                continue;
            }
            $plainInput = $input;
            unset($plainInput['config_options']['promo_code']);
            if (isset($plainInput['config_options']['customfield'])
                && is_array($plainInput['config_options']['customfield'])) {
                unset($plainInput['config_options']['customfield']['promo_code']);
            }
            $plainCaptured = $couponCode !== '' ? self::captureNativeQuote($plainInput) : $nativeCaptured;
            $native = self::adjustQuote($input, $native, $plainCaptured);
            $data = $native['data'];
            if (!is_numeric($data['price'] ?? null)
                || (isset($entry['price']) && (!is_numeric($entry['price'])
                    || bccomp((string) $entry['price'], bcdiv((string) $data['price'], (string) $qty, 2), 2) !== 0))) {
                self::appendPlan($plan, $productId, $amounts);
                continue;
            }
            $own = self::ownNativeGrade($plainCaptured['own'], $clientId, $productId);
            if (!$own || !is_numeric($own['amount'] ?? null)
                || (isset($plainCaptured['quote']['data']['discount_order_price'])
                    && bccomp((string) $own['amount'],
                        (string) $plainCaptured['quote']['data']['discount_order_price'], 2) !== 0)) {
                self::appendPlan($plan, $productId, $amounts);
                continue;
            }
            $per = $own['discount'];
            if (!is_numeric($per) || (float) $per <= 0) {
                self::appendPlan($plan, $productId, $amounts);
                continue;
            }
            $total = $data['price_client_level_discount'] ?? 0;
            $full = bcmul((string) $per, (string) $qty, 2);
            $partial = bcmul((string) $per, (string) ($qty - 1), 2);
            if (!is_numeric($total) || (bccomp((string) $total, $full, 2) !== 0
                && bccomp((string) $total, $partial, 2) !== 0
                && bccomp((string) $total, '0', 2) !== 0)) {
                self::appendPlan($plan, $productId, $amounts);
                continue;
            }
            $firstExcluded = bccomp((string) $total, $partial, 2) === 0 && $qty > 1;
            for ($i = 0; $i < $qty; $i++) {
                $amounts[$i] = (bccomp((string) $total, '0', 2) === 0 || ($firstExcluded && $i === 0)) ? '0.00'
                    : number_format((float) $per, 2, '.', '');
                if ($amounts[$i] !== '0.00') {
                    $hasDiscount = true;
                }
            }
            self::appendPlan($plan, $productId, $amounts);
        }
        if ($hasDiscount) {
            self::$pending = ['client_id' => $clientId, 'items' => $plan];
        }
        return ['status' => 200];
    }

    public static function after(int $orderId)
    {
        $plan = self::$pending;
        self::$pending = null;
        if (!$plan || $orderId <= 0) {
            return true;
        }
        $order = Db::name('order')->where('id', $orderId)->find();
        if (!$order || (int) $order['client_id'] !== $plan['client_id']
            || ($order['type'] ?? '') !== 'new' || ($order['status'] ?? '') !== 'Unpaid') {
            throw new \RuntimeException('用户等级订单上下文不匹配');
        }
        $items = Db::name('order_item')->where('order_id', $orderId)->order('id', 'asc')->select()->toArray();
        $queue = $plan['items'];
        foreach ($items as $item) {
            if (($item['type'] ?? '') !== 'host'
                || (int) Db::name('host')->where('id', (int) ($item['host_id'] ?? 0))->value('is_sub') === 1
                || !$queue
                || (int) $item['product_id'] !== $queue[0]['product_id']) {
                continue;
            }
            $expected = array_shift($queue);
            if ($expected['amount'] === '0.00') {
                continue;
            }
            if ((int) $item['client_id'] !== $plan['client_id'] || (int) $item['host_id'] <= 0) {
                throw new \RuntimeException('用户等级订单子项归属不匹配');
            }
            foreach ($items as $existing) {
                if (($existing['type'] ?? '') === 'manual'
                    && ($existing['description'] ?? '') === self::DESCRIPTION
                    && (int) ($existing['host_id'] ?? 0) === (int) $item['host_id']) {
                    if (!is_numeric($existing['amount'] ?? null)
                        || bccomp((string) $existing['amount'], '-' . $expected['amount'], 2) !== 0) {
                        throw new \RuntimeException('用户等级订单已有不一致的减免');
                    }
                    continue 2;
                }
            }
            $result = (new OrderModel())->updateAmount([
                'id' => $orderId, 'order_item_id' => (int) $item['id'],
                'amount' => '-' . $expected['amount'], 'description' => self::DESCRIPTION,
            ]);
            if ((int) ($result['status'] ?? 0) !== 200) {
                throw new \RuntimeException('用户等级原生订单调额失败');
            }
        }
        if ($queue) {
            throw new \RuntimeException('用户等级订单商品数量不匹配');
        }
        return true;
    }

    private static function containsOwnItem($items): bool
    {
        if (!is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if (is_array($item) && ($item['type'] ?? '') === 'addon_idcsmart_client_level') {
                return true;
            }
        }
        return false;
    }

    private static function appendPlan(array &$plan, int $productId, array $amounts): void
    {
        foreach ($amounts as $amount) {
            $plan[] = ['product_id' => $productId, 'amount' => $amount];
        }
    }

    private static function oneCoupon($results)
    {
        if (!is_array($results)) {
            return null;
        }
        $matched = [];
        foreach ($results as $result) {
            if (is_array($result) && (int) ($result['status'] ?? 0) === 200) {
                if (!isset($result['data']) || !is_array($result['data'])) {
                    return null;
                }
                $matched[] = $result['data'];
            }
        }
        return count($matched) === 1 ? $matched[0] : null;
    }
}
