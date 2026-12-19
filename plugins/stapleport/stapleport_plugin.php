<?php

declare(strict_types=1);

use Stapleport\Epay\Gateway;

require_once __DIR__.'/Gateway.php';

final class stapleport_plugin
{
    public static $info = [
        'name'=>'stapleport', 'showname'=>'Stapleport Collect', 'author'=>'ZWJKFLC',
        'link'=>'https://github.com/ZWJKFLC/epay-stapleport', 'types'=>['usdt'], 'transtypes'=>[],
        'inputs'=>[
            'appid'=>['name'=>'收款钱包地址', 'type'=>'input', 'note'=>'本人控制的 0x 地址，切勿填写私钥或助记词'],
            'network'=>['name'=>'网络', 'type'=>'select', 'options'=>[
                'sp-testnet'=>'测试 · Stapleport Testnet · USDSP（不入账）', 'bsc'=>'正式 · BSC · USDT']],
            'currency'=>['name'=>'原订单计价币种', 'type'=>'select', 'options'=>[
                'CNY'=>'人民币 CNY', 'USD'=>'美元 USD', 'EUR'=>'欧元 EUR']]
        ],
        'bindwxmp'=>false, 'bindwxa'=>false,
        'note'=>'使用固定地址、普通代收通道。默认测试，不发货。正式通道请独立配置，开启插件监控任务。'
    ];

    public static function submit(): array
    {
        global $siteurl;
        return ['type'=>'jump','url'=>$siteurl.'pay/checkout/'.Gateway::trade().'/'];
    }

    public static function mapi(): array
    {
        return self::submit();
    }

    public static function checkout(): array
    {
        Gateway::trade();
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        return ['type'=>'html','data'=>file_get_contents(__DIR__.'/checkout.html')];
    }

    public static function status(): array
    {
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=UTF-8');
        try {
            $data = Gateway::poll(Gateway::trade());
        } catch (Throwable $e) {
            $data = ['state'=>'unavailable'];
        }
        return ['type'=>'json','data'=>$data];
    }

    public static function return(): array
    {
        try {
            $order = Gateway::receipt(Gateway::trade());
        } catch (Throwable $e) {
            return ['type'=>'error','msg'=>'尚未确认正式付款'];
        }
        processReturn($order, $order['api_trade_no']);
        return ['type'=>'html','data'=>''];
    }

    public static function _cron(array $channel): void
    {
        if (defined('TRADE_NO') || !defined('IN_PLUGIN')) {
            throw new RuntimeException('Admin only');
        }
        Gateway::scan((int)$channel['id']);
    }
}
