<?php

declare(strict_types=1);

use App\Controllers\Admin\NodeController as AdminNodeController;
use App\Controllers\WebAPI\NodeController;
use App\Controllers\WebAPI\UserController;
use App\Models\Node;
use App\Services\DB;
use App\Services\Subscribe;
use App\Services\Subscribe\TlsProxy;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Database\QueryException;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

define('VERSION', '26.3.0');
$_ENV['appName'] = 'TLS proxy test';
$_ENV['keep_connect'] = false;
$_ENV['SingBox_Config'] = [
    'outbounds' => [
        ['type' => 'selector', 'tag' => 'select', 'outbounds' => ['auto']],
        ['type' => 'urltest', 'tag' => 'auto', 'outbounds' => []],
    ],
    'experimental' => ['cache_file' => []],
];
$_ENV['Clash_Config'] = [];
$_ENV['Clash_Group_Indexes'] = [];
$_ENV['Clash_Group_Config'] = ['proxy-groups' => []];

$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setAsGlobal();
$db->bootEloquent();
DB::statement('CREATE TABLE node (
    id INTEGER PRIMARY KEY, sort INTEGER, name TEXT, server TEXT, custom_config TEXT,
    type INTEGER DEFAULT 1, node_group INTEGER DEFAULT 0, node_class INTEGER DEFAULT 0,
    node_bandwidth_limit INTEGER DEFAULT 0, node_bandwidth INTEGER DEFAULT 0,
    node_heartbeat INTEGER DEFAULT 0, node_speedlimit INTEGER DEFAULT 0, online_user INTEGER DEFAULT 0,
    is_dynamic_rate INTEGER DEFAULT 0, traffic_rate REAL DEFAULT 1
)');
DB::statement('CREATE TABLE user (
    id INTEGER PRIMARY KEY, uuid TEXT, passwd TEXT, class_expire TEXT,
    class INTEGER DEFAULT 0, node_group INTEGER DEFAULT 0, is_admin INTEGER DEFAULT 0, is_banned INTEGER DEFAULT 0,
    u INTEGER DEFAULT 0, d INTEGER DEFAULT 0, transfer_enable INTEGER DEFAULT 1000000,
    node_speedlimit INTEGER DEFAULT 0, node_iplimit INTEGER DEFAULT 0, method TEXT, port INTEGER,
    last_use_time INTEGER DEFAULT 0, transfer_total INTEGER DEFAULT 0, transfer_today INTEGER DEFAULT 0
)');
DB::statement('CREATE TABLE online_log (
    user_id INTEGER, ip TEXT, node_id INTEGER, first_time INTEGER, last_time INTEGER, UNIQUE (user_id, ip)
)');
DB::statement('CREATE TABLE xrayr_traffic_reports (
    report_id TEXT, node_id INTEGER, created_at TEXT, PRIMARY KEY (report_id, node_id)
)');
DB::statement('CREATE TABLE hourly_usage (id INTEGER PRIMARY KEY, user_id INTEGER, date TEXT, usage TEXT)');
DB::statement('CREATE TABLE config (item TEXT, value TEXT, type TEXT)');
DB::table('config')->insert(['item' => 'traffic_log', 'type' => 'bool', 'value' => '1']);
$user = (object) [
    'id' => 10, 'uuid' => '123e4567-e89b-42d3-a456-426614174000', 'passwd' => 'test-node-password',
    'class' => 0, 'node_group' => 0, 'is_admin' => 0,
];
DB::table('user')->insert((array) $user + ['class_expire' => '2099-01-01']);
$factory = new HttpFactory();
$requests = new DecoratedServerRequestFactory($factory);
$responses = new DecoratedResponseFactory($factory, $factory);
$nodeController = (new ReflectionClass(NodeController::class))->newInstanceWithoutConstructor();
$userController = (new ReflectionClass(UserController::class))->newInstanceWithoutConstructor();
$admin = (new ReflectionClass(AdminNodeController::class))->newInstanceWithoutConstructor();
$validate = new ReflectionMethod($admin, 'validateCustomConfig');

foreach ([2 => 'tuic', 16 => 'anytls'] as $sort => $protocol) {
    $custom = ['offset_port_node' => '443', 'offset_port_user' => 8443, 'host' => 'tls.example.test', 'allow_insecure' => 'false'];
    verify($validate->invoke($admin, $sort, '') === null, 'legacy empty node configuration rejected');
    verify($validate->invoke($admin, $sort, json_encode($custom)) === null, 'valid node configuration rejected');
    verify($validate->invoke($admin, $sort, '{"offset_port_node":65536}') !== null, 'invalid port accepted');

    DB::table('online_log')->delete();
    DB::table('node')->delete();
    DB::table('node')->insert([
        'id' => $sort, 'sort' => $sort, 'name' => $protocol,
        'server' => 'node.example.test', 'custom_config' => json_encode($custom),
    ]);
    $request = $requests->createServerRequest('GET', 'https://panel.example.test/mod_mu/nodes/' . $sort . '/info')
        ->withHeader('X-XrayR-Capabilities', 'node-state-v1,traffic-report-id-v1,singbox-proxy-v1')
        ->withQueryParams(['node_id' => $sort]);
    $reply = $nodeController->getInfo($request, $responses->createResponse(), ['id' => $sort]);
    $info = json_decode((string) $reply->getBody(), true)['data'];
    verify($info['sort'] === $sort && $info['enabled'] && $info['custom_config'] === $custom, 'node info mismatch');
    verify($info['version'] === '2026.3.0', 'unexpected API version');

    $reply = $userController->index($request, $responses->createResponse(), []);
    $credential = json_decode((string) $reply->getBody(), true)['data'][0];
    verify($credential['passwd'] === $user->passwd, 'wrong password field');
    verify(($credential['uuid'] ?? null) === ($sort === 2 ? $user->uuid : null), 'wrong UUID field');

    $list = static function () use ($userController, $request, $responses): array {
        $reply = $userController->index($request, $responses->createResponse(), []);

        return json_decode((string) $reply->getBody(), true)['data'];
    };
    $account = DB::table('user')->where('id', 10);
    $original = (array) DB::table('user')->find(10);
    foreach ([
        ['is_banned' => 1],
        ['class_expire' => '2000-01-01'],
        ['transfer_enable' => $original['u'] + $original['d']],
    ] as $changes) {
        $account->update($changes);
        verify($list() === [], 'unauthorized user returned for ' . json_encode($changes));
        $account->update($original);
    }
    $account->update(['transfer_enable' => 0, 'node_speedlimit' => 20]);
    $_ENV['keep_connect'] = true;
    verify($list()[0]['node_speedlimit'] === 1, 'exhausted user retained full speed');
    $_ENV['keep_connect'] = false;
    $account->update($original);
    Node::query()->whereKey($sort)->update(['node_class' => 2, 'node_group' => 3]);
    $account->update(['class' => 1, 'node_group' => 3]);
    verify($list() === [], 'insufficient class');
    $account->update(['class' => 2, 'node_group' => 4]);
    verify($list() === [], 'wrong node group');
    $account->update(['class' => 2, 'node_group' => 3]);
    verify(count($list()) === 1, 'matching user excluded');
    $account->update([
        'class' => 0, 'node_group' => 0, 'is_admin' => 1, 'is_banned' => 1, 'class_expire' => '2000-01-01',
        'transfer_enable' => 0, 'node_speedlimit' => 20, 'node_iplimit' => 2,
    ]);
    foreach ([true, false] as $keep) {
        $_ENV['keep_connect'] = $keep;
        $admins = $list();
        verify(count($admins) === 1 && $admins[0]['node_speedlimit'] === 20 && $admins[0]['node_iplimit'] === 2, 'admin access or explicit caps changed');
        verify(! isset($admins[0]['is_admin']), 'admin status leaked to backend');
    }
    Node::query()->whereKey($sort)->update(['node_class' => 0, 'node_group' => 0]);
    $account->update($original);

    $profile = json_decode(Subscribe::getContent($user, 'singbox'), true);
    $outbound = $profile['outbounds'][2];
    verify($outbound['type'] === $protocol && $outbound['password'] === $credential['passwd'], 'sing-box auth mismatch');
    verify(($outbound['uuid'] ?? null) === ($credential['uuid'] ?? null), 'sing-box UUID mismatch');
    verify($outbound['server_port'] === 8443 && $outbound['tls'] === [
        'enabled' => true, 'server_name' => 'tls.example.test', 'insecure' => false,
    ], 'sing-box port or TLS mismatch');
    $proxy = function_exists('yaml_parse')
        ? yaml_parse(Subscribe::getContent($user, 'clash'))['proxies'][0]
        : TlsProxy::mihomo(Node::query()->findOrFail($sort), $user, $custom);
    verify($proxy['type'] === $protocol && $proxy['port'] === 8443 && $proxy['password'] === $credential['passwd'], 'Mihomo port or auth mismatch');
    verify($proxy['sni'] === 'tls.example.test' && ! $proxy['skip-cert-verify'], 'Mihomo TLS mismatch');

    $alive = $request->withBody($factory->createStream('{"data":[{"user_id":10,"ip":"127.0.0.1"},{"user_id":10,"ip":"2001:db8::1"}]}'));
    $reply = $userController->addAliveIp($alive, $responses->createResponse(), []);
    verify(json_decode((string) $reply->getBody(), true)['ret'] === 1, 'online IP report rejected');
    verify((int) Node::query()->findOrFail($sort)->online_user === 1, 'one user counted twice');
    $reply = $userController->index($request, $responses->createResponse(), []);
    verify(json_decode((string) $reply->getBody(), true)['data'][0]['alive_ip'] === 0, 'same-node IPs consumed remote quota');
    DB::table('user')->where('id', 10)->update(['node_iplimit' => 1]);
    $reply = $userController->index($request->withoutHeader('X-XrayR-Capabilities'), $responses->createResponse(), []);
    verify(json_decode((string) $reply->getBody(), true)['data'] === [], 'legacy IP limit changed');
    $reply = $userController->index($request, $responses->createResponse(), []);
    $credential = json_decode((string) $reply->getBody(), true)['data'][0];
    verify($credential['node_iplimit'] === 1 && $credential['alive_ip'] === 0, 'sing-box local IP limit changed');
    DB::table('user')->where('id', 10)->update(['node_iplimit' => 0]);
    $payload = ['report_id' => str_repeat('a', 32), 'data' => [['user_id' => 10, 'u' => 11, 'd' => 20]]];
    foreach ([
        ['data' => $payload['data']],
        ['report_id' => str_repeat('f', 32), 'data' => [['user_id' => 10, 'u' => -1, 'd' => 0]]],
        ['report_id' => str_repeat('f', 32), 'data' => [['user_id' => 10, 'u' => 1, 'd' => PHP_INT_MAX]]],
        ['report_id' => str_repeat('f', 32), 'data' => array_merge($payload['data'], $payload['data'])],
    ] as $invalid) {
        $bad = $request->withBody($factory->createStream(json_encode($invalid)));
        $reply = $userController->addTraffic($bad, $responses->createResponse(), []);
        verify(json_decode((string) $reply->getBody(), true)['ret'] === 0, 'invalid report accepted');
    }
    verify(DB::table('xrayr_traffic_reports')->where('node_id', $sort)->count() === 0, 'invalid report claimed an ID');
    Node::query()->whereKey($sort)->update(['traffic_rate' => 1.5]);
    $rawBefore = array_sum(json_decode(DB::table('hourly_usage')->value('usage') ?? '[]', true));
    $traffic = $request->withBody($factory->createStream(json_encode($payload)));
    foreach (['ok', 'duplicate'] as $message) {
        $reply = $userController->addTraffic($traffic, $responses->createResponse(), []);
        verify(json_decode((string) $reply->getBody(), true)['msg'] === $message, 'traffic acknowledgement mismatch');
    }
    verify((int) Node::query()->findOrFail($sort)->node_bandwidth === 31, 'traffic billed more than once');
    verify((int) Node::query()->findOrFail($sort)->online_user === 1, 'traffic report overwrote online user count');
    $charged = DB::table('user')->find(10);
    verify($charged->u - $original['u'] === 17 && $charged->d - $original['d'] === 30, 'incorrect fractional rate');
    verify($charged->transfer_today - $original['transfer_today'] === 47, 'daily billed total mismatch');
    verify($charged->transfer_total - $original['transfer_total'] === 31, 'raw user total mismatch');
    verify(array_sum(json_decode(DB::table('hourly_usage')->value('usage'), true)) === $rawBefore + 31, 'hourly log mismatch');
    Node::query()->whereKey($sort)->update(['traffic_rate' => 0]);
    $savedReports = DB::table('xrayr_traffic_reports')->where('node_id', $sort)->count();
    DB::statement("CREATE TRIGGER fail_test_traffic BEFORE UPDATE OF u ON user BEGIN SELECT RAISE(ABORT, 'test failure'); END");
    $payload['report_id'] = str_repeat('b', 32);
    try {
        $failed = $request->withBody($factory->createStream(json_encode($payload)));
        $userController->addTraffic($failed, $responses->createResponse(), []);
        throw new RuntimeException('traffic failure was not propagated');
    } catch (QueryException) {
        verify(DB::table('xrayr_traffic_reports')->where('node_id', $sort)->count() === $savedReports, 'failed transaction claimed report ID');
    } finally {
        DB::statement('DROP TRIGGER fail_test_traffic');
    }

    Node::query()->whereKey($sort)->update(['node_bandwidth_limit' => 31]);
    $reply = $nodeController->getInfo($request, $responses->createResponse(), ['id' => $sort]);
    verify(json_decode((string) $reply->getBody(), true)['data']['enabled'] === false, 'exhausted node left enabled');
    Node::query()->whereKey($sort)->update(['node_bandwidth_limit' => 0]);

    Node::query()->whereKey($sort)->update(['type' => 0]);
    $reply = $nodeController->getInfo($request, $responses->createResponse(), ['id' => $sort]);
    verify(json_decode((string) $reply->getBody(), true)['data']['enabled'] === false, 'disabled node not communicated');
    $late = $request->withBody($factory->createStream(json_encode($payload)));
    $legacy = $userController->addTraffic($late->withoutHeader('X-XrayR-Capabilities'), $responses->createResponse(), []);
    verify(json_decode((string) $legacy->getBody(), true)['ret'] === 0, 'legacy report accepted after node was disabled');
    $reply = $userController->addTraffic($late, $responses->createResponse(), []);
    verify(json_decode((string) $reply->getBody(), true)['msg'] === 'ok', 'retry after rollback or disable was lost');
    verify((int) Node::query()->findOrFail($sort)->node_bandwidth === 62, 'retry traffic was not billed');
    $free = DB::table('user')->find(10);
    verify($free->u === $charged->u && $free->d === $charged->d && $free->transfer_today === $charged->transfer_today, 'zero rate billed');
    verify($free->transfer_total === $charged->transfer_total + 31, 'zero rate dropped raw traffic');
    // Both directions have a half-byte remainder. Rounding the combined
    // traffic separately would make the daily counter differ by one byte.
    $account->update(['is_admin' => 1, 'transfer_enable' => 0]);
    Node::query()->whereKey($sort)->update(['type' => 1, 'traffic_rate' => 1.5]);
    $adminBatch = [
        'report_id' => str_repeat('c', 32),
        'data' => [['user_id' => 10, 'u' => 1, 'd' => 1]],
    ];
    $reply = $userController->addTraffic($request->withBody($factory->createStream(json_encode($adminBatch))), $responses->createResponse(), []);
    verify(json_decode((string) $reply->getBody(), true)['ret'] === 1, 'admin report rejected');
    $billed = DB::table('user')->find(10);
    verify($billed->u === $free->u + 2 && $billed->d === $free->d + 2, 'admin traffic not charged');
    verify($billed->transfer_today === $free->transfer_today + 4, 'incorrect daily rounding');
    verify(count($list()) === 1, 'admin quota blocked access');
    $account->update(['is_admin' => 0, 'transfer_enable' => $original['transfer_enable']]);
    Node::query()->whereKey($sort)->delete();
    $reply = $nodeController->getInfo($request, $responses->createResponse(), ['id' => $sort]);
    verify($reply->getStatusCode() === 404, 'deleted node not communicated');
}
echo "TUIC and AnyTLS panel contracts passed\n";
