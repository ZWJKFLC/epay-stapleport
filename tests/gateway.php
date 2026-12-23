<?php
declare(strict_types=1);

use Stapleport\Epay\Gateway;
use Stapleport\Epay\Remote;

if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/transport.php';

final class TestChannel
{
    public static function get($id): array
    {
        return $GLOBALS['DB']->getRow('SELECT * FROM pre_channel WHERE id=?', [$id]);
    }
}
class_alias(TestChannel::class, 'lib\Channel');
function processNotify(array $order, string $ref): void
{
    global $DB, $settled;
    ++$settled;
    check($DB->exec('UPDATE pre_order SET status=1,api_trade_no=? WHERE trade_no=? AND status=0', [$ref,$order['trade_no']]) === 1);
}

$DB = new class {
    private PDO $db;
    public function __construct()
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->sqliteCreateFunction('GET_LOCK', static fn()=>1);
        $this->db->sqliteCreateFunction('RELEASE_LOCK', static fn()=>1);
    }
    public function query(string $sql, array $args=[]): PDOStatement
    {
        $q = $this->db->prepare(str_replace(' ENGINE=InnoDB','',$sql));
        $q->execute($args);
        return $q;
    }
    public function exec(string $sql, array $args=[]): int { return $this->query($sql, $args)->rowCount(); }
    public function getRow(string $sql, array $args=[]): array|false { return $this->query($sql, $args)->fetch(PDO::FETCH_ASSOC); }
    public function getAll(string $sql, array $args=[]): array { return $this->query($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }
    public function getColumn(string $sql, array $args=[]): mixed { return $this->query($sql, $args)->fetchColumn(); }
};

$DB->exec('CREATE TABLE pre_type(id INTEGER PRIMARY KEY, name TEXT, showname TEXT)');
$DB->exec("INSERT INTO pre_type VALUES(1,'usdt','USDT')");
$DB->exec('CREATE TABLE pre_channel(id INTEGER PRIMARY KEY, type INT, plugin TEXT, mode INT, status INT, config TEXT)');
$DB->exec("INSERT INTO pre_channel VALUES(1,1,'stapleport',0,1,''),(2,1,'other',0,1,'')");
$DB->exec('CREATE TABLE pre_order(trade_no TEXT PRIMARY KEY, type INT, subchannel INT, tid INT, channel INT,
    status INT, api_trade_no TEXT, addtime TEXT, realmoney TEXT)');
$settled = 0;
$channel = ['plugin'=>'other'];
foreach (['101','102'] as $trade) {
    Remote::$test = $trade === '101';
    Remote::$live = Remote::$received = '0';
    $config = ['network'=>Remote::$test?'sp-testnet':'bsc','appid'=>$owner,'currency'=>'CNY'];
    $DB->exec('UPDATE pre_channel SET status=1,config=? WHERE id=1', [json_encode($config)]);
    $DB->exec("INSERT INTO pre_order VALUES(?,1,0,0,1,0,NULL,?,'6.66')", [$trade,date('Y-m-d H:i:s')]);
    $view = Gateway::poll($trade);
    check($view['state'] === 'pending' && $view['invoice']['address'] === Remote::$order['wallet_address']);
    $payload = json_decode($DB->getColumn('SELECT payload FROM pre_stapleport WHERE trade_no=?', [$trade]), true);
    unset($payload['currency']);
    $DB->exec("UPDATE pre_stapleport SET payload=? WHERE trade_no=?", [json_encode($payload),$trade]);
    check(Gateway::poll($trade)['state'] === 'pending');
    Remote::$mutate = static fn()=>$DB->exec("UPDATE pre_order SET realmoney='6.67' WHERE trade_no=?", [$trade]);
    rejects(fn()=>Gateway::poll($trade));
    Remote::$mutate = null;
    $DB->exec("UPDATE pre_order SET realmoney='6.66',channel=2 WHERE trade_no=?", [$trade]);
    rejects(fn()=>Gateway::poll($trade));
    $DB->exec('UPDATE pre_order SET channel=1,status=2 WHERE trade_no=?', [$trade]);
    rejects(fn()=>Gateway::poll($trade));
    $DB->exec('UPDATE pre_order SET status=0 WHERE trade_no=?', [$trade]);
    $rotated = ['network'=>Remote::$test?'bsc':'sp-testnet','currency'=>'USD','appid'=>'0x'.str_repeat('7',40)];
    $DB->exec('UPDATE pre_channel SET config=? WHERE id=1', [json_encode($rotated)]);
    rejects(fn()=>Gateway::poll($trade));
    $DB->exec('UPDATE pre_channel SET status=0 WHERE id=1');
    Remote::$failApi = Remote::$test;
    Remote::$failRpc = !Remote::$test;
    Remote::$live = Remote::$received = '1';
    rejects(fn()=>Gateway::poll($trade));
    Remote::$failApi = Remote::$failRpc = false;
    Remote::$live = Remote::$received = '0';
    $view = Gateway::poll($trade);
    check($view['state'] === 'confirming' && $view['invoice']['address'] === null);
    Remote::$live = Remote::$received = '1000000000000000000';
    if (Remote::$test) {
        check(Gateway::poll($trade)['state'] === 'test_paid' && $settled === 0);
        rejects(fn()=>Gateway::receipt($trade));
        continue;
    }
    Remote::$mutate = static fn()=>$DB->exec('UPDATE pre_order SET channel=2 WHERE trade_no=?', [$trade]);
    rejects(fn()=>Gateway::poll($trade));
    check($settled === 0);
    Remote::$mutate = null;
    $DB->exec('UPDATE pre_order SET channel=1 WHERE trade_no=?', [$trade]);
    $DB->exec('UPDATE pre_stapleport SET checked=0 WHERE trade_no=?', [$trade]);
    ob_start();
    Gateway::scan(1);
    check(ob_get_clean() === 'Collect checked 1, errors 0');
    check(Gateway::poll($trade)['state'] === 'paid' && $settled === 1);
    check(Gateway::receipt($trade)['api_trade_no'] === 'sp_order123' && $channel === ['plugin'=>'other']);
}
$DB->exec("UPDATE pre_stapleport SET state='settling',checked=0 WHERE trade_no='102'");
$DB->exec("UPDATE pre_order SET api_trade_no='foreign' WHERE trade_no='102'");
rejects(fn()=>Gateway::poll('102'));
ob_start();
Gateway::scan(1);
check(ob_get_clean()==='Collect checked 1, errors 1');
check($DB->getColumn("SELECT state FROM pre_stapleport WHERE trade_no='102'")==='settling');
$DB->exec("UPDATE pre_order SET api_trade_no=NULL,status=0 WHERE trade_no='102'");
rejects(fn()=>Gateway::poll('102'));
check($settled===1);
$DB->exec("UPDATE pre_order SET api_trade_no='sp_order123',status=1 WHERE trade_no='102'");
$DB->exec("UPDATE pre_stapleport SET checked=0 WHERE trade_no='102'");
ob_start();
Gateway::scan(1);
check(ob_get_clean()==='Collect checked 1, errors 0');
check($DB->getColumn("SELECT state FROM pre_stapleport WHERE trade_no='102'")==='paid');
check(Gateway::poll('102')['state']==='paid' && $settled===1);
$DB->exec("UPDATE pre_stapleport SET state='settling' WHERE trade_no='101'");
rejects(fn()=>Gateway::poll('101'));
check($settled===1);
