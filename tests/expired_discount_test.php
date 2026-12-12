<?php

namespace think {
    class Model
    {
        public static function alias($alias)
        {
            return new \LevelQuery('link');
        }
    }
}

namespace think\facade {
    class Db
    {
        public static function name($name)
        {
            return new \LevelQuery($name);
        }
    }
}

namespace addon\idcsmart_client_level\model {
    class ClientLevelService
    {
        public static $calls = 0;

        public static function recalculateClient($clientId, $source = 'auto')
        {
            self::$calls++;
            $GLOBALS['level_link']['discount_percent'] = '0.00';
            $GLOBALS['level_link']['manual_lock'] = 0;
            return ['status' => 200];
        }
    }
}

namespace {
    class LevelQuery
    {
        private $table;
        private $conditions = [];

        public function __construct($table) { $this->table = $table; }
        public function where(...$args) { $this->conditions[] = $args; return $this; }
        public function __call($method, $args) { return $this; }
        public function find()
        {
            return $this->table === 'link' ? $GLOBALS['level_link'] : null;
        }
        public function value($field)
        {
            if ($this->table === 'plugin') {
                return !empty($GLOBALS['official_grade_active']) ? 1 : null;
            }
            if ($this->table === 'addon_idcsmart_client_level_manual_override') {
                return $GLOBALS['override_end'] <= time() ? 1 : null;
            }
            return null;
        }
    }

    require dirname(__DIR__) . '/lib/Money.php';
    require dirname(__DIR__) . '/model/IdcsmartClientLevelClientLinkModel.php';
    require dirname(__DIR__) . '/model/IdcsmartClientLevelModel.php';

    $model = new \addon\idcsmart_client_level\model\IdcsmartClientLevelModel();
    $GLOBALS['level_link'] = [
        'id' => 5, 'name' => 'manual', 'discount_percent' => '20.00',
        'background_color' => '#fff', 'discount_status' => 1,
        'status' => 1, 'manual_lock' => 1,
    ];
    $GLOBALS['override_end'] = time() + 3600;
    $normal = $model->productDiscount(['client_id' => 7, 'product_id' => 8, 'amount' => '100.00']);
    if ($normal !== '20.00' || \addon\idcsmart_client_level\model\ClientLevelService::$calls !== 0) {
        fwrite(STDERR, "FAIL: 未到期人工等级应保留原折扣\n");
        exit(1);
    }

    $GLOBALS['override_end'] = time() - 3600;
    $expired = $model->productDiscount(['client_id' => 7, 'product_id' => 8, 'amount' => '100.00']);
    if ($expired !== '0.00' || \addon\idcsmart_client_level\model\ClientLevelService::$calls !== 1) {
        fwrite(STDERR, "FAIL: 到期人工等级在直接报价时必须先刷新\n");
        exit(1);
    }
    $GLOBALS['official_grade_active'] = true;
    $official = $model->productDiscount(['client_id' => 7, 'product_id' => 8, 'amount' => '100.00']);
    if ($official !== '0.00') {
        fwrite(STDERR, "FAIL: 官方等级启用后直连模块仍计算旧等级折扣\n");
        exit(1);
    }
    fwrite(STDOUT, "expired_discount_test: OK\n");
}
