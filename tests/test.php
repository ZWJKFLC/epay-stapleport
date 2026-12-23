<?php

declare(strict_types=1);

use Stapleport\Epay\Collect;
use Stapleport\Epay\Quote;

if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../plugins/stapleport/Gateway.php';

$count = 0;
function check(bool $ok): void
{
    global $count;
    if (!$ok) throw new LogicException('Check failed at '.($count+1));
    ++$count;
}

function rejects(callable $fn): void
{
    try {
        $fn();
    } catch (RuntimeException $e) {
        check(true);
        return;
    }
    check(false);
}

$rate = ['base'=>'EUR','quote'=>'USD','rate'=>'1.12','date'=>gmdate('Y-m-d')];
check(Quote::convert('EUR','1.01',$rate)['amount'] === '1.14');
check(Quote::convert('CNY','6.66',['rate'=>'0.14917','base'=>'CNY']+$rate)['amount'] === '1.00');
check(Quote::fetch('USD','99999999.99')['amount'] === '99999999.99');
foreach (['1e2','-1','1.001','0','01.00','100000000'] as $bad) {
    rejects(fn()=>Quote::convert('EUR',$bad,$rate));
}
foreach ([['date'=>gmdate('Y-m-d', time()-432000)],['date'=>gmdate('Y-m-d',time()+86400)],
    ['rate'=>'0'],['rate'=>'-1'],['quote'=>'EUR'],['base'=>'USD']] as $bad) {
    rejects(fn()=>Quote::convert('EUR','1.00',$bad+$rate));
}

$zero = '0x'.str_repeat('0',40);
$owner = '0x'.str_repeat('1',40);
foreach ([$zero,'[appid]','0x123',$owner.'0','0x55d398326f99059fF775485246999027B3197955'] as $bad) {
    check(!Collect::valid_treasury($bad));
}
check(Collect::valid_treasury($owner));
$client = new Collect(true);
$key = str_repeat('a',32);
$snap = ['wallet'=>'0x'.str_repeat('2',40),'path'=>'0x'.str_repeat('3',64)];
$now = time()*1000;
$order = ['id'=>'demo123','kind'=>'order','channel'=>$key,'chain_id'=>78756,'treasury'=>$owner,
    'wallet_address'=>$snap['wallet'],'path'=>$snap['path'],'created_at'=>['ms'=>$now],
    'expires_at'=>['ms'=>$now+600000],'expect_amount'=>'1000000000000000000','received_base'=>'0',
    'token'=>['address'=>$zero,'decimals'=>18,'is_native'=>true]];
$verify = new ReflectionMethod(Collect::class,'verify');
$run = fn($data)=>$verify->invoke($client,$data,$owner,$key,'1.00',$snap);
check($run($order)['chain'] === 78756);
foreach (['id'=>'','kind'=>'other','chain_id'=>56,'channel'=>'other','treasury'=>$snap['wallet'],
    'wallet_address'=>$owner,'path'=>'','token'=>['address'=>$zero,'decimals'=>6,'is_native'=>true],
    'expect_amount'=>'1000000000000000001','received_base'=>'-1','expires_at'=>['ms'=>$now]] as $field=>$bad) {
    rejects(fn()=>$run([$field=>$bad]+$order));
}
require __DIR__.'/gateway.php';
echo $count." checks passed\n";
