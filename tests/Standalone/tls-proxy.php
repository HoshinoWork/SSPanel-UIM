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
DB::statement('CREATE TABLE config (item TEXT, value TEXT, type TEXT)');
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
    $traffic = $request->withBody($factory->createStream(json_encode($payload)));
    foreach (['ok', 'duplicate'] as $message) {
        $reply = $userController->addTraffic($traffic, $responses->createResponse(), []);
        verify(json_decode((string) $reply->getBody(), true)['msg'] === $message, 'traffic acknowledgement mismatch');
    }
    verify((int) Node::query()->findOrFail($sort)->node_bandwidth === 31, 'traffic billed more than once');
    verify((int) Node::query()->findOrFail($sort)->online_user === 1, 'traffic report overwrote online user count');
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
    Node::query()->whereKey($sort)->delete();
    $reply = $nodeController->getInfo($request, $responses->createResponse(), ['id' => $sort]);
    verify($reply->getStatusCode() === 404, 'deleted node not communicated');
}
echo "TUIC and AnyTLS panel contracts passed\n";
