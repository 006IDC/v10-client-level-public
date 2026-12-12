<?php
// Native checkout seam: one paid product with a 10% member grade must bill 140.40.
namespace app\common\lib { class Plugin {} }
namespace app\common\model {
    class ProductModel {
        public function productCalculatePrice($param) {
            if (!empty($GLOBALS['expectSelfDefined'])
                && ($param['self_defined_field']['42'] ?? null) !== 'fixture-value') {
                throw new \RuntimeException('native checkout self-defined field was dropped');
            }
            $qty=(int)($param['qty'] ?? 1);
            $coupon=!empty($param['config_options']['promo_code']);
            $exclusive=(int)($GLOBALS['couponExclusive'] ?? 1)===1;
            $grade=($coupon && $exclusive ? 0 : 15.6*$qty);
            $base=156*$qty;
            if ($grade > 0) {
                \addon\idcsmart_client_level\model\OrderPricingService::recordNativeGrade(
                    ['client_id'=>1,'product_id'=>$param['product_id'],'amount'=>'156.00','scene'=>'host'],
                    ['status'=>200,'data'=>['discount'=>'15.60']]);
            }
            return ['status'=>200,'data'=>[
                'price'=>number_format($base,2,'.',''),
                'discount'=>$grade>0?'15.60':'0.00',
                'price_client_level_discount'=>number_format($grade,2,'.',''),
                'price_promo_code_discount'=>$coupon?'31.20':'0.00',
                'price_total'=>number_format($base-($coupon?31.2:0)-$grade,2,'.',''),
                'duration'=>2592000,
            ]];
        }
    }
    class OrderModel {
        public function updateAmount($param) {
            \think\facade\Db::$order['amount'] = number_format((float)\think\facade\Db::$order['amount'] + (float)$param['amount'], 2, '.', '');
            $hostId = 0;
            foreach (\think\facade\Db::$items as $item) {
                if (($item['id'] ?? 0) === $param['order_item_id']) $hostId = $item['host_id'];
            }
            \think\facade\Db::$items[] = ['order_id'=>$param['id'], 'host_id'=>$hostId, 'type'=>'manual',
                'amount'=>$param['amount'], 'description'=>$param['description']];
            return ['status'=>200];
        }
    }
}
namespace think\facade {
    class Db {
        public static $order = ['id'=>10,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'156.00'];
        public static $items = [['id'=>1,'order_id'=>10,'client_id'=>1,'host_id'=>1,'product_id'=>3,'type'=>'host','amount'=>'156.00']];
        public static $subHosts = [];
        public static function name($table) { return new Query($table); }
    }
    class Query {
        private $table;
        private $where = [];
        public function __construct($table) { $this->table=$table; }
        public function where($field,$value) { $this->where[$field]=$value; return $this; }
        public function whereIn($field,$values) { return $this; }
        public function order($field,$direction='asc') { return $this; }
        public function field($fields) { return $this; }
        public function find() { return $this->table==='order' ? Db::$order : null; }
        public function value($field) {
            if ($this->table==='host' && $field==='is_sub') return Db::$subHosts[$this->where['id'] ?? 0] ?? 0;
            if ($this->table==='plugin' && $field==='name' && !empty($GLOBALS['installConflict'])) return 'SixCustomerGrade';
            if ($this->table==='plugin' && !empty($GLOBALS['officialGradeActive'])) return 1;
            return 0;
        }
        public function select() { return new Rows($this->table==='order_item' ? Db::$items : []); }
    }
    class Rows { private $rows; public function __construct($rows) {$this->rows=$rows;} public function toArray() {return $this->rows;} }
}
namespace addon\idcsmart_client_level\model {
    class IdcsmartClientLevelModel {
        public function clientDiscountByAmount($param) {
            return ['status'=>200,'data'=>['discount'=>'15.60']];
        }
    }
}
namespace {
    class FakeHttp {public function getName(){return $GLOBALS['httpName'] ?? 'home';}}
    class FakeRequest {public function param($name){return 0;}}
    function app($name) {return new FakeHttp();}
    function request() {return new FakeRequest();}
    function get_client_id() { return 1; }
    function hook($name, $param) {
        if ($name !== 'apply_promo_code') throw new \RuntimeException('unexpected hook');
        if (isset($GLOBALS['expectedCouponCode']) && $param['promo_code'] !== $GLOBALS['expectedCouponCode']) {
            throw new \RuntimeException('checkout did not use the native global coupon');
        }
        return [['status'=>200,'data'=>[
            'id'=>11,'discount'=>'31.20','exclude_with_client_level'=>$GLOBALS['couponExclusive'] ?? 1,
        ]]];
    }
    require dirname(__DIR__).'/model/OrderPricingService.php';
    require dirname(__DIR__).'/IdcsmartClientLevel.php';
    $plugin = new \addon\idcsmart_client_level\IdcsmartClientLevel();
    $entry = ['product_id'=>3,'qty'=>1,'price'=>'156.00','discount'=>'0.00',
        'config_options'=>['cycle'=>7,'configoption'=>['1'=>3]],'customfield'=>[]];
    $before = $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$entry]]);
    if (($before['status'] ?? 200) !== 200) throw new \RuntimeException('valid grade cart rejected');
    $plugin->afterOrderCreate(['id'=>10,'customfield'=>[]]);
    if (\think\facade\Db::$order['amount'] !== '140.40') throw new \RuntimeException('checkout did not apply the earned grade');
    $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$entry]]);
    $plugin->afterOrderCreate(['id'=>10,'customfield'=>[]]);
    if (count(\think\facade\Db::$items) !== 2 || \think\facade\Db::$order['amount'] !== '140.40') {
        throw new \RuntimeException('repeated order hook changed the bill');
    }
    \think\facade\Db::$order = ['id'=>22,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'280.80'];
    \think\facade\Db::$items = [
        ['id'=>21,'order_id'=>22,'client_id'=>1,'host_id'=>21,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>22,'order_id'=>22,'client_id'=>1,'host_id'=>22,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>23,'order_id'=>22,'client_id'=>1,'host_id'=>21,'product_id'=>3,'type'=>'addon_promo_code','amount'=>'-31.20'],
    ];
    $entry['qty'] = 2;
    $entry['config_options']['customfield'] = ['promo_code'=>'Global999'];
    $entry['config_options']['promo_code'] = 'Stale123';
    $entry['customfield'] = ['promo_code'=>'Once1234'];
    $GLOBALS['expectedCouponCode']='Once1234';
    $before = $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$entry]]);
    unset($GLOBALS['expectedCouponCode']);
    if (($before['status'] ?? 200) !== 200) throw new \RuntimeException('valid once-only coupon cart rejected');
    $plugin->afterOrderCreate(['id'=>22,'customfield'=>[]]);
    if (\think\facade\Db::$order['amount'] !== '265.20') {
        throw new \RuntimeException('remaining host did not receive earned grade');
    }
    $manual = array_values(array_filter(\think\facade\Db::$items, function($item) { return $item['type']==='manual'; }));
    if (count($manual)!==1 || $manual[0]['host_id']!==22) {
        throw new \RuntimeException('once-only coupon did not leave the first host to the coupon');
    }
    \think\facade\Db::$order=['id'=>29,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'312.00'];
    \think\facade\Db::$items=[
        ['id'=>91,'order_id'=>29,'client_id'=>1,'host_id'=>91,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>92,'order_id'=>29,'client_id'=>1,'host_id'=>92,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
    ];
    $globalOnly=$entry;
    $globalOnly['customfield']=[];
    $globalOnly['config_options']['customfield']=['promo_code'=>'Global999'];
    $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$globalOnly]]);
    $plugin->afterOrderCreate(['id'=>29,'customfield'=>[]]);
    if (\think\facade\Db::$order['amount']!=='280.80') {
        throw new \RuntimeException('global checkout code or stale option displaced the row coupon authority');
    }
    \think\facade\Db::$order=['id'=>30,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'312.00'];
    \think\facade\Db::$items=[
        ['id'=>101,'order_id'=>30,'client_id'=>1,'host_id'=>101,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>102,'order_id'=>30,'client_id'=>1,'host_id'=>102,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
    ];
    $ghostOnly=$globalOnly;
    $ghostOnly['config_options']['customfield']=[];
    $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$ghostOnly]]);
    $plugin->afterOrderCreate(['id'=>30,'customfield'=>[]]);
    if (\think\facade\Db::$order['amount']!=='280.80') {
        throw new \RuntimeException('stale config option coupon changed a no-coupon checkout');
    }
    \think\facade\Db::$order=['id'=>31,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'280.80'];
    \think\facade\Db::$items=[
        ['id'=>111,'order_id'=>31,'client_id'=>1,'host_id'=>111,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>112,'order_id'=>31,'client_id'=>1,'host_id'=>112,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>113,'order_id'=>31,'client_id'=>1,'host_id'=>111,'product_id'=>3,'type'=>'addon_promo_code','amount'=>'-31.20'],
    ];
    $rowOnly=$entry;
    $rowOnly['config_options']['customfield']=[];
    unset($rowOnly['config_options']['promo_code']);
    $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$rowOnly]]);
    $plugin->afterOrderCreate(['id'=>31,'customfield'=>[]]);
    if (\think\facade\Db::$order['amount']!=='265.20') {
        throw new \RuntimeException('cart row coupon without global code lost the remaining grade');
    }
    unset($entry['config_options']['promo_code']);
    \think\facade\Db::$order = ['id'=>23,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'296.40'];
    \think\facade\Db::$items = [
        ['id'=>31,'order_id'=>23,'client_id'=>1,'host_id'=>31,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>32,'order_id'=>23,'client_id'=>1,'host_id'=>32,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>33,'order_id'=>23,'client_id'=>1,'host_id'=>31,'product_id'=>3,'type'=>'addon_idcsmart_client_level','amount'=>'-15.60'],
    ];
    $first=$entry;
    $first['qty']=1;
    $first['customfield']=[];
    $first['config_options']['customfield']=[];
    $first['discount']='15.60';
    $first['order_item']=[['type'=>'addon_idcsmart_client_level','amount'=>'-15.60']];
    $second=$entry;
    $second['qty']=1;
    $second['customfield']=[];
    $second['config_options']['customfield']=[];
    $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$first,$second]]);
    $plugin->afterOrderCreate(['id'=>23,'customfield'=>[]]);
    $manual=array_values(array_filter(\think\facade\Db::$items,function($item){return $item['type']==='manual';}));
    if (count($manual)!==1 || $manual[0]['host_id']!==32 || \think\facade\Db::$order['amount']!=='280.80') {
        throw new \RuntimeException('module-owned grade was charged to the wrong host');
    }
    \think\facade\Db::$order = ['id'=>24,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'166.00'];
    \think\facade\Db::$subHosts = [41=>1,42=>0];
    \think\facade\Db::$items = [
        ['id'=>41,'order_id'=>24,'client_id'=>1,'host_id'=>41,'product_id'=>3,'type'=>'host','amount'=>'10.00'],
        ['id'=>42,'order_id'=>24,'client_id'=>1,'host_id'=>42,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
    ];
    $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$second]]);
    $plugin->afterOrderCreate(['id'=>24,'customfield'=>[]]);
    $manual=array_values(array_filter(\think\facade\Db::$items,function($item){return $item['type']==='manual';}));
    if (count($manual)!==1 || $manual[0]['host_id']!==42 || \think\facade\Db::$order['amount']!=='150.40') {
        throw new \RuntimeException('sub-host consumed the parent grade plan');
    }
    $GLOBALS['couponExclusive']=0;
    \think\facade\Db::$order = ['id'=>25,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'124.80'];
    \think\facade\Db::$subHosts = [];
    \think\facade\Db::$items = [
        ['id'=>51,'order_id'=>25,'client_id'=>1,'host_id'=>51,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>52,'order_id'=>25,'client_id'=>1,'host_id'=>51,'product_id'=>3,'type'=>'addon_promo_code','amount'=>'-31.20'],
    ];
    $stackable=$second;
    $stackable['config_options']['customfield']=['promo_code'=>'Stack123'];
    $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$stackable]]);
    $plugin->afterOrderCreate(['id'=>25,'customfield'=>[]]);
    if (\think\facade\Db::$order['amount']!=='109.20') {
        throw new \RuntimeException('stackable coupon lost the earned grade');
    }
    $GLOBALS['httpName']='admin';
    \think\facade\Db::$order=['id'=>26,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'156.00'];
    \think\facade\Db::$items=[
        ['id'=>61,'order_id'=>26,'client_id'=>1,'host_id'=>61,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
    ];
    $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$second]]);
    $plugin->afterOrderCreate(['id'=>26,'customfield'=>[]]);
    if (\think\facade\Db::$order['amount']!=='156.00') {
        throw new \RuntimeException('non-home order received client grade');
    }
    $GLOBALS['httpName']='home';
    \think\facade\Db::$order=['id'=>27,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'146.00'];
    \think\facade\Db::$items=[
        ['id'=>71,'order_id'=>27,'client_id'=>1,'host_id'=>71,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
        ['id'=>72,'order_id'=>27,'client_id'=>1,'host_id'=>71,'product_id'=>3,'type'=>'manual',
            'amount'=>'-10.00','description'=>'用户等级新购减免[IdcsmartClientLevel]'],
    ];
    $plugin->beforeOrderCreate(['client_id'=>1,'cart'=>[$second]]);
    $rejected=false;
    try {$plugin->afterOrderCreate(['id'=>27,'customfield'=>[]]);}
    catch (\RuntimeException $e) {$rejected=true;}
    if (!$rejected || \think\facade\Db::$order['amount']!=='146.00' || count(\think\facade\Db::$items)!==2) {
        throw new \RuntimeException('conflicting prior grade amount was silently accepted');
    }
    \think\facade\Db::$order=['id'=>28,'client_id'=>1,'type'=>'new','status'=>'Unpaid','amount'=>'156.00'];
    \think\facade\Db::$items=[
        ['id'=>81,'order_id'=>28,'client_id'=>1,'host_id'=>81,'product_id'=>3,'type'=>'host','amount'=>'156.00'],
    ];
    $direct=$second;
    unset($direct['price'],$direct['duration']);
    $direct['self_defined_field']=['42'=>'fixture-value'];
    $GLOBALS['expectSelfDefined']=true;
    $plugin->beforeOrderCreate(['client_id'=>1,'param'=>$direct]);
    $GLOBALS['expectSelfDefined']=false;
    $plugin->afterOrderCreate(['id'=>28,'customfield'=>[]]);
    if (\think\facade\Db::$order['amount']!=='140.40') {
        throw new \RuntimeException('direct product settle without input price lost the grade');
    }
    $GLOBALS['officialGradeActive']=true;
    if ($plugin->clientDiscountByAmount(['client_id'=>1,'product_id'=>3,'scene'=>'host','amount'=>'156.00'])['status']!==400) {
        throw new \RuntimeException('official grade did not take priority at quote hook');
    }
    $GLOBALS['officialGradeActive']=false;
    $GLOBALS['installConflict']=true;
    $rejected=false;
    try { $plugin->install(); } catch (\RuntimeException $e) { $rejected=true; }
    if (!$rejected) throw new \RuntimeException('new install accepted another active grade provider');
    echo "new_order_amount_test: OK\n";
}
