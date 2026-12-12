<?php

namespace addon\idcsmart_client_level\middleware;

use addon\idcsmart_client_level\model\OrderPricingService;
use think\response\Json;

final class QuoteMiddleware
{
    public function handle($request, \Closure $next)
    {
        $response = $next($request);
        if (strtoupper((string) $request->method()) !== 'POST'
            || !preg_match('~^console/v1/product/([1-9][0-9]*)/config_option$~',
                trim((string) $request->pathinfo(), '/'), $match)
            || app('http')->getName() !== 'home' || (int) get_client_id() <= 0
            || !($response instanceof Json) || (int) $response->getCode() !== 200) {
            return $response;
        }
        $body = $response->getData();
        if (!is_array($body) || (int) ($body['status'] ?? 0) !== 200) {
            return $response;
        }
        $input = $request->param();
        if (!is_array($input)) {
            return $response;
        }
        $input['product_id'] = (int) $match[1];
        $adjusted = OrderPricingService::adjustQuote($input, $body);
        if ($adjusted !== $body) {
            $response->data($adjusted)->content(json_encode($adjusted, JSON_UNESCAPED_UNICODE));
        }
        return $response;
    }
}
