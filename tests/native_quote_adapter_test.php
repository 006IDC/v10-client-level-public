<?php
namespace app\common\model {
    class ProductModel {
        public function productCalculatePrice($param) {
            if (!empty($param['config_options']['promo_code'])) throw new \RuntimeException('plain quote still has coupon');
            $grade = $GLOBALS['eventGrade'] ?? '31.20';
            if ($grade !== '0.00') {
                \addon\idcsmart_client_level\model\OrderPricingService::recordNativeGrade(
                    ['client_id'=>1,'product_id'=>$param['product_id'],'amount'=>'156.00','scene'=>'host'],
                    ['status'=>200,'data'=>['discount'=>'15.60']]);
            }
            $data=[
                'price'=>'312.00','price_total'=>'280.80','discount'=>'15.60',
                'price_client_level_discount'=>$grade,'duration'=>2592000,
            ];
            if (isset($GLOBALS['plainBase'])) $data['discount_order_price']=$GLOBALS['plainBase'];
            return ['status'=>200,'data'=>$data];
        }
    }
}
namespace addon\idcsmart_client_level\model {
    class IdcsmartClientLevelModel {
        public function clientDiscountByAmount($param) {
            return ['status'=>200,'data'=>['discount'=>'15.60']];
        }
    }
}
namespace think\response {
    class Json {
        private $data;
        public function __construct($data) {$this->data=$data;}
        public function getCode() {return 200;}
        public function getData() {return $this->data;}
        public function data($data) {$this->data=$data; return $this;}
        public function content($data) {return $this;}
    }
}
namespace {
    class FakeRequest {
        public function method() {return 'POST';}
        public function pathinfo() {return 'console/v1/product/3/config_option';}
        public function param() {return ['qty'=>2,'config_options'=>['cycle'=>7,'configoption'=>['1'=>3],'promo_code'=>'Once1234']];}
    }
    class FakeHttp { public function getName() {return 'home';} }
    function app($name) {return new FakeHttp();}
    function get_client_id() {return 1;}
    function hook($name,$param) {
        if ($name!=='apply_promo_code') throw new \RuntimeException('unexpected hook');
        return [['status'=>200,'data'=>['id'=>11,'discount'=>'31.20','exclude_with_client_level'=>1]]];
    }
    require dirname(__DIR__).'/model/OrderPricingService.php';
    require dirname(__DIR__).'/middleware/QuoteMiddleware.php';
    $native = ['status'=>200,'data'=>[
        'price'=>'312.00','price_total'=>'280.80','discount'=>'0.00',
        'price_client_level_discount'=>'0.00','price_promo_code_discount'=>'31.20',
        'duration'=>2592000,
    ]];
    $response = (new \addon\idcsmart_client_level\middleware\QuoteMiddleware())->handle(
        new FakeRequest(),function() use ($native) {return new \think\response\Json($native);});
    $data=$response->getData()['data'];
    if ($data['price_total']!=='265.20' || $data['price_client_level_discount']!=='15.60') {
        throw new \RuntimeException('native quote did not include the remaining grade');
    }
    $input=(new FakeRequest())->param();
    $input['product_id']=3;
    $missing=$native;
    unset($missing['data']['discount'],$missing['data']['price_client_level_discount']);
    $adjusted=\addon\idcsmart_client_level\model\OrderPricingService::adjustQuote($input,$missing);
    if ($adjusted['data']['price_total']!=='265.20') {
        throw new \RuntimeException('optional native zero fields blocked the once-only coupon');
    }
    $input['config_options']['event_promotion']=9;
    $GLOBALS['eventGrade']='15.60';
    $adjusted=\addon\idcsmart_client_level\model\OrderPricingService::adjustQuote($input,$missing);
    if ($adjusted['data']['price_total']!=='265.20') {
        throw new \RuntimeException('once-only event grade blocked the coupon remaining-unit grade');
    }
    $GLOBALS['eventGrade']='0.00';
    if (\addon\idcsmart_client_level\model\OrderPricingService::adjustQuote($input,$missing)!==$missing) {
        throw new \RuntimeException('fully exclusive event promotion was inferred as a partial grade');
    }
    if (\addon\idcsmart_client_level\model\OrderPricingService::adjustQuote($input,['status'=>400,'data'=>$native['data']])['status']!==400) {
        throw new \RuntimeException('failed native quote was adjusted');
    }
    unset($GLOBALS['eventGrade']);
    $withBase=$native;
    $withBase['data']['discount_order_price']='156.00';
    $GLOBALS['plainBase']='156.00';
    if (\addon\idcsmart_client_level\model\OrderPricingService::adjustQuote($input,$withBase)['data']['price_total']!=='265.20') {
        throw new \RuntimeException('matching native discount base was not accepted');
    }
    $GLOBALS['plainBase']='150.00';
    if (\addon\idcsmart_client_level\model\OrderPricingService::adjustQuote($input,$withBase)!==$withBase) {
        throw new \RuntimeException('changed native discount base was accepted');
    }
    echo "native_quote_adapter_test: OK\n";
}
