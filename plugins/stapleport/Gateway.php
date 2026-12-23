<?php

declare(strict_types=1);

namespace Stapleport\Epay;

use RuntimeException;
use Throwable;

require_once __DIR__.'/Collect.php';
require_once __DIR__.'/Quote.php';

final class Gateway
{
    private static function ensure(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('Stapleport order unavailable');
        }
    }

    public static function trade(): string
    {
        self::ensure(defined('TRADE_NO') && is_string(TRADE_NO) && preg_match('/^[0-9]{1,64}$/D', TRADE_NO) === 1);
        return TRADE_NO;
    }

    private static function context(string $trade, ?int $expected, ?array $payload = null): array
    {
        global $DB;
        $order = $DB->getRow('SELECT a.*,b.name typename,b.showname typeshowname FROM pre_order a
            JOIN pre_type b ON a.type=b.id WHERE a.trade_no=:trade', [':trade'=>$trade]);
        self::ensure($order && $order['trade_no'] === $trade && $order['typename'] === 'usdt'
            && (int)$order['subchannel'] === 0 && (int)$order['tid'] === 0
            && ($expected === null || $expected === (int)$order['channel']));
        $ch = $DB->getRow('SELECT * FROM pre_channel WHERE id=:cid', [':cid'=>$order['channel']]);
        self::ensure($ch && $ch['plugin'] === 'stapleport' && (int)$ch['mode'] === 0 &&
            (int)$ch['type'] === (int)$order['type']);
        if (isset($payload['invoice'])) {
            $treasury = $payload['invoice']['treasury'];
            $currency = $payload['currency'] ?? (explode(' ', $payload['label'])[1] ?? '');
            $network = $payload['invoice']['chain'] === 56 ? 'bsc' : 'sp-testnet';
        } else {
            self::ensure((int)$ch['status'] === 1 && (string)$order['status'] === '0' && empty($order['api_trade_no']));
            $config = json_decode($ch['config'], true, 8, JSON_THROW_ON_ERROR);
            $treasury = strtolower(trim($config['appid'] ?? ''));
            $currency = $config['currency'] ?? 'CNY';
            $network = $config['network'] ?? 'sp-testnet';
        }
        self::ensure(Collect::valid_treasury($treasury) && in_array($network, ['sp-testnet','bsc'], true)
            && in_array($currency, ['USD','EUR','CNY'], true));
        $order['plugin'] = 'stapleport';
        $fields = array_intersect_key($order, array_flip(['trade_no','out_trade_no','uid','type','channel','money',
            'realmoney','getmoney','addtime','notify_url','return_url','param','version','name']));
        $binding = hash('sha256', json_encode([$fields,$treasury,$currency,$network], JSON_THROW_ON_ERROR));
        return [$order,$binding,$treasury,$currency,$network === 'sp-testnet'];
    }

    private static function table(): void
    {
        global $DB;
        try {
            if ($DB->query('SELECT trade_no FROM pre_stapleport LIMIT 0') !== false) {
                return;
            }
        } catch (Throwable $e) {
        }
        self::ensure($DB->exec('CREATE TABLE IF NOT EXISTS pre_stapleport (
            trade_no VARCHAR(64) PRIMARY KEY, channel_id INT NOT NULL, binding CHAR(64) NOT NULL,
            payload TEXT NOT NULL, state VARCHAR(20) NOT NULL, checked BIGINT NOT NULL
        ) ENGINE=InnoDB') !== false);
    }

    private static function load(string $trade): ?array
    {
        global $DB;
        $row = $DB->getRow('SELECT * FROM pre_stapleport WHERE trade_no=:trade', [':trade'=>$trade]);
        return $row ?: null;
    }

    private static function save(string $trade, string $state, array $payload): void
    {
        global $DB;
        self::ensure($DB->exec('UPDATE pre_stapleport SET payload=:data,state=:state,checked=:now WHERE trade_no=:trade',
            [':data'=>json_encode($payload, JSON_THROW_ON_ERROR),':state'=>$state,':now'=>time(),':trade'=>$trade]) !== false);
    }

    private static function settle(string $trade, string $binding, array $payload): void
    {
        global $channel;
        [$order,$current,,,$test] = self::context($trade, null, $payload);
        self::ensure(!$test && $binding === $current && (string)$order['status'] === '0' && empty($order['api_trade_no']));
        self::save($trade, 'settling', $payload);
        $previous = $channel;
        try {
            $channel = \lib\Channel::get($order['channel']);
            self::ensure($channel && $channel['plugin'] === 'stapleport' && (int)$channel['mode'] === 0);
            \processNotify($order, 'sp_'.$payload['invoice']['id']);
        } finally {
            $channel = $previous;
        }
        self::receipt($trade);
        self::save($trade, 'paid', $payload);
    }

    public static function receipt(string $trade): array
    {
        $row = self::load($trade);
        self::ensure($row && in_array($row['state'], ['settling','paid'], true));
        $payload = json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR);
        [$order,$binding,,,$test] = self::context($trade, null, $payload);
        self::ensure(!$test && $row['binding'] === $binding && (string)$order['status'] === '1');
        self::ensure($order['api_trade_no'] === 'sp_'.$payload['invoice']['id']);
        return $order;
    }

    public static function poll(string $trade, ?int $cron = null): array
    {
        global $DB;
        $key = 'stapleport:'.substr(hash('sha256',$trade),0,48);
        self::ensure((int)$DB->getColumn('SELECT GET_LOCK(:name, 1)', [':name'=>$key]) === 1);
        try {
            return self::refresh($trade, $cron);
        } finally {
            $DB->getColumn('SELECT RELEASE_LOCK(:name)', [':name'=>$key]);
        }
    }

    private static function refresh(string $trade, ?int $cron): array
    {
        global $DB;
        self::table();
        $row = self::load($trade);
        $payload = $row ? json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR) : null;
        [$order,$binding,$treasury,$currency,$test] = self::context($trade, $cron, $payload);
        $client = new Collect($test);
        if ($row) {
            self::ensure(hash_equals($row['binding'], $binding));
            $state = $row['state'];
        } else {
            self::ensure($cron === null && (string)$order['status'] === '0' && empty($order['api_trade_no'])
                && strtotime($order['addtime']) >= time()-1800);
            $payload = Quote::fetch($currency, (string)$order['realmoney']) + ['key'=>bin2hex(random_bytes(16)), 'currency'=>$currency];
            $state = 'new';
            self::ensure($DB->exec('INSERT INTO pre_stapleport (trade_no,channel_id,binding,payload,state,checked)
                VALUES (:trade,:cid,:binding,:data,:state,0)', [':trade'=>$trade,':cid'=>$order['channel'],
                ':binding'=>$binding,':data'=>json_encode($payload, JSON_THROW_ON_ERROR),':state'=>$state]) === 1);
        }
        if (in_array($state, ['settling','paid'], true)) {
            self::receipt($trade);
            if ($state === 'settling') {
                $state = 'paid';
                self::save($trade, $state, $payload);
            }
        } else {
            self::ensure((string)$order['status'] === '0' && empty($order['api_trade_no']));
        }
        if ($state === 'new') {
            self::ensure($cron === null && strtotime($order['addtime']) >= time()-1800);
            $payload['invoice'] = $client->create($treasury, $payload['key'], $payload['amount']);
            $state = 'pending';
            self::save($trade, $state, $payload);
        }
        $i = $payload['invoice'];
        self::ensure($i['chain'] === ($test ? 78756 : 56) && $i['treasury'] === $treasury &&
            $i['channel'] === $payload['key'] && $i['amount'] === $payload['amount']);
        if (in_array($state, ['pending','confirming'], true)) {
            $observed = $state === 'confirming';
            $state = $client->check($i, static function () use (&$observed, $trade, $payload): void {
                if (!$observed) {
                    self::save($trade, 'confirming', $payload);
                    $observed = true;
                }
            });
            if ($observed && in_array($state, ['pending','expired'], true)) {
                $state = $state === 'pending' ? 'confirming' : 'review';
            }
            self::ensure(in_array($state, ['pending','confirming','review','expired',$test?'simulated':'paid'], true));
            if ($state === 'paid') {
                self::settle($trade, $binding, $payload);
            } else {
                self::save($trade, $state, $payload);
            }
        }
        if ($state === 'pending' && $cron === null) {
            [, $active] = self::context($trade, null);
            self::ensure(hash_equals($binding, $active));
        }
        return [
            'invoice'=>['id'=>$i['id'],'amount'=>$i['amount'],'address'=>$state === 'pending' && $cron === null ? $i['wallet'] : null,'chainId'=>$i['chain'],
                'expiresAt'=>$i['expires']*1000,'symbol'=>$test?'USDSP':'USDT',
                'token'=>$test?'0x0000000000000000000000000000000000000000':'0x55d398326f99059fF775485246999027B3197955'],
            'state'=>$state === 'simulated'?'test_paid':$state, 'rate'=>$payload['label'],
            'back'=>$state === 'paid'?'/pay/return/'.$trade.'/':null
        ];
    }

    public static function scan(int $channel): void
    {
        global $DB;
        self::table();
        $rows = $DB->getAll("SELECT trade_no FROM pre_stapleport WHERE channel_id=:cid
            AND state IN ('pending','confirming','settling') AND checked<=:due ORDER BY checked ASC LIMIT 30",
            [':cid'=>$channel,':due'=>time()-3]);
        $errors = 0;
        foreach ($rows as $row) {
            try {
                self::poll($row['trade_no'], $channel);
            } catch (Throwable $e) {
                $errors++;
                $DB->exec("UPDATE pre_stapleport SET checked=:now WHERE trade_no=:trade AND channel_id=:cid
                    AND state IN ('pending','confirming','settling') AND checked<=:due",
                    [':now'=>time(),':trade'=>$row['trade_no'],':cid'=>$channel,':due'=>time()-3]);
            }
        }
        echo 'Collect checked '.count($rows).', errors '.$errors;
    }
}
