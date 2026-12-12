<?php

declare(strict_types=1);

namespace App\Controllers\WebAPI;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Models\DetectLog;
use App\Models\HourlyUsage;
use App\Models\Node;
use App\Models\OnlineLog;
use App\Models\User;
use App\Services\DB;
use App\Services\DynamicRate;
use App\Utils\ResponseHelper;
use App\Utils\Tools;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_unique;
use function count;
use function date;
use function filter_var;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function preg_match;
use function round;
use function str_contains;
use function time;
use const FILTER_VALIDATE_INT;
use const PHP_INT_MAX;
use const SORT_REGULAR;

final class UserController extends BaseController
{
    /**
     * GET /mod_mu/users
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $node_id = $request->getQueryParam('node_id');
        $node = (new Node())->find($node_id);

        if ($node === null) {
            return ResponseHelper::error($response, 'Node not found.');
        }

        if ($node->type === 0) {
            return ResponseHelper::error($response, 'Node is not enabled.');
        }

        $node->update(['node_heartbeat' => time()]);

        if ($node->node_bandwidth_limit !== 0 && $node->node_bandwidth_limit <= $node->node_bandwidth) {
            return ResponseHelper::error($response, 'Node out of bandwidth.');
        }

        $users_raw = (new User())->where(
            'is_banned',
            0
        )->where(
            'class_expire',
            '>',
            date('Y-m-d H:i:s')
        )->where(
            static function ($query) use ($node): void {
                $query->where('class', '>=', $node->node_class)
                    ->where(static function ($query) use ($node): void {
                        if ($node->node_group !== 0) {
                            $query->where('node_group', $node->node_group);
                        }
                    });
            }
        )->orWhere(
            'is_admin',
            1
        )->get([
            'id',
            'is_admin',
            'u',
            'd',
            'transfer_enable',
            'node_speedlimit',
            'node_iplimit',
            'method',
            'port',
            'passwd',
            'uuid',
        ]);

        $singBox = $this->usesSingBoxProxy($request, $node);
        $keys_unset = match ((int) $node->sort) {
            15, 14, 11 => ['u', 'd', 'transfer_enable', 'method', 'port', 'passwd'],
            2 => ['u', 'd', 'transfer_enable', 'method', 'port'],
            1, 16 => ['u', 'd', 'transfer_enable', 'method', 'port', 'uuid'],
            default => ['u', 'd', 'transfer_enable', 'uuid'],
        };
        $keys_unset[] = 'is_admin';
        if (! $singBox) {
            $keys_unset[] = 'node_iplimit';
        }

        $users = [];
        $aliveIpCounts = [];
        if ($users_raw->isNotEmpty()) {
            $aliveIps = (new OnlineLog())
                ->whereIn('user_id', $users_raw->pluck('id'))
                ->where('last_time', '>', time() - 90);
            if ($singBox) {
                $aliveIps->where('node_id', '<>', $node->id);
            }
            $aliveIpCounts = $aliveIps->selectRaw('user_id, COUNT(*) AS alive_ip')
                ->groupBy('user_id')
                ->pluck('alive_ip', 'user_id')
                ->all();
        }

        foreach ($users_raw as $user_raw) {
            // Admin access survives quota exhaustion. Explicit speed and IP caps still apply.
            $admin = $singBox && (int) $user_raw->is_admin === 1;
            if (! $admin && $user_raw->transfer_enable <= $user_raw->u + $user_raw->d) {
                if ($_ENV['keep_connect']) {
                    // 流量耗尽用户限速至 1Mbps
                    $user_raw->node_speedlimit = 1;
                } else {
                    continue;
                }
            }

            $aliveIp = (int) ($aliveIpCounts[$user_raw->id] ?? 0);
            if ((int) $user_raw->node_iplimit !== 0 && $user_raw->node_iplimit < $aliveIp) {
                continue;
            }
            if ($singBox) {
                $user_raw->alive_ip = $aliveIp;
            }

            if ($node->sort === 1) {
                $method = json_decode($node->custom_config)->method ?? '2022-blake3-aes-128-gcm';
                $user_pk = Tools::genSs2022UserPk($user_raw->passwd, $method);

                if (! $user_pk) {
                    continue;
                }

                $user_raw->passwd = $user_pk;
            }

            foreach ($keys_unset as $key) {
                unset($user_raw->$key);
            }

            $users[] = $user_raw;
        }

        return ResponseHelper::successWithDataEtag($request, $response, $users);
    }

    /**
     * POST /mod_mu/users/traffic
     */
    public function addTraffic(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $payload = json_decode($request->getBody()->__toString());

        if (! is_array($payload->data ?? null)) {
            return ResponseHelper::error($response, 'Invalid data.');
        }

        $reportId = $payload->report_id ?? null;
        if ($reportId !== null && (! is_string($reportId) || preg_match('/^[a-f0-9]{32}$/D', $reportId) !== 1)) {
            return ResponseHelper::error($response, 'Invalid report id.');
        }
        $canFinalizeDisabledNode = $reportId !== null &&
            str_contains($request->getHeaderLine('X-XrayR-Capabilities'), 'traffic-report-id-v1');

        $data = $payload->data;
        $node_id = $request->getQueryParam('node_id');
        $node = (new Node())->find($node_id);

        if ($node === null) {
            return ResponseHelper::error($response, 'Node not found.');
        }

        if ((int) $node->type === 0 && ! $canFinalizeDisabledNode) {
            return ResponseHelper::error($response, 'Node is not enabled.');
        }

        $singBox = $this->usesSingBoxProxy($request, $node);
        if ($singBox && ($reportId === null || $data === [])) {
            return ResponseHelper::error($response, 'Missing traffic batch.');
        }

        $rate = 1;

        if ($node->is_dynamic_rate) {
            $dynamic_rate_config = json_decode($node->dynamic_rate_config);

            $dynamic_rate_type = match ($node->dynamic_rate_type) {
                1 => 'linear',
                default => 'logistic',
            };

            $rate = DynamicRate::getRateByTime(
                (float) $dynamic_rate_config?->max_rate,
                (int) $dynamic_rate_config?->max_rate_time,
                (float) $dynamic_rate_config?->min_rate,
                (int) $dynamic_rate_config?->min_rate_time,
                (int) date('H'),
                $dynamic_rate_type
            );
        } else {
            $rate = $node->traffic_rate;
        }

        if ($singBox) {
            $seen = [];
            $remaining = PHP_INT_MAX;
            foreach ($data as $log) {
                if (! is_int($log->user_id ?? null) || $log->user_id <= 0 || isset($seen[$log->user_id]) ||
                    ! is_int($log->u ?? null) || $log->u < 0 || $log->u > $remaining ||
                    ! is_int($log->d ?? null) || $log->d < 0 || $log->d > $remaining - $log->u ||
                    $rate < 0 || ($log->u + $log->d) * $rate >= PHP_INT_MAX
                ) {
                    return ResponseHelper::error($response, 'Invalid traffic item.');
                }
                $remaining -= $log->u + $log->d;
                $seen[$log->user_id] = true;
            }
        }

        $is_traffic_log = Config::obtain('traffic_log');

        // 整批一个事务，要么全落要么全不落；先按 id 升序一次锁住本批用户，两个节点同时上报交叠用户时取锁顺序一致，且锁在任何一致性读之前取得，HourlyUsage 的读改写由用户行锁串行化；库中不存在的用户整条忽略，不记入用户、HourlyUsage、节点流量与在线人数
        $duplicate = DB::connection()->transaction(static function () use ($data, $node, $rate, $is_traffic_log, $reportId, $singBox): bool {
            if ($reportId !== null && DB::table('xrayr_traffic_reports')->insertOrIgnore([
                'report_id' => $reportId,
                'node_id' => $node->id,
                'created_at' => date('Y-m-d H:i:s'),
            ]) === 0) {
                return true;
            }

            $ids = [];

            foreach ($data as $log) {
                if ($log?->user_id) {
                    $ids[] = $log->user_id;
                }
            }

            $locked = [];

            if ($ids !== []) {
                $locked = (new User())->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id')->map(
                    static fn ($id): int => (int) $id
                )->all();
            }

            $logs = [];
            $kept_ids = [];

            foreach ($data as $log) {
                $user_id = $log?->user_id;
                $int_id = $user_id ? filter_var($user_id, FILTER_VALIDATE_INT) : false;

                if ($int_id !== false && ! in_array($int_id, $locked, true)) {
                    continue;
                }

                $logs[] = $log;

                if ($user_id) {
                    $kept_ids[] = $user_id;
                }
            }

            if ($kept_ids !== [] && count($locked) !== count(array_unique($kept_ids, SORT_REGULAR))) {
                throw new RuntimeException('User not found.');
            }

            $sum = 0;

            foreach ($logs as $log) {
                $u = $log?->u;
                $d = $log?->d;
                $user_id = $log?->user_id;

                if ($user_id) {
                    $billed_u = $u * $rate;
                    $billed_d = $d * $rate;
                    if ($singBox) {
                        // Match integer byte counters and keep transfer_today equal to u + d.
                        $billed_u = (int) round($billed_u);
                        $billed_d = (int) round($billed_d);
                    }

                    (new User())->where('id', $user_id)->incrementEach([
                        'u' => $billed_u,
                        'd' => $billed_d,
                        'transfer_total' => $u + $d,
                        'transfer_today' => $billed_u + $billed_d,
                    ], ['last_use_time' => time()]);
                }

                if ($is_traffic_log) {
                    (new HourlyUsage())->add((int) $user_id, (int) ($u + $d));
                }

                $sum += $u + $d;
            }

            $online = $singBox ? [] : ['online_user' => count($logs) - 1];
            (new Node())->where('id', $node->id)->incrementEach(['node_bandwidth' => $sum], $online);

            return false;
        }, 3);

        return ResponseHelper::success($response, $duplicate ? 'duplicate' : 'ok');
    }

    /**
     * POST /mod_mu/users/aliveip
     */
    public function addAliveIp(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $data = json_decode($request->getBody()->__toString());

        if (! $data || ! is_array($data->data)) {
            return ResponseHelper::error($response, 'Invalid data.');
        }

        $data = $data->data;
        $node_id = $request->getQueryParam('node_id');
        $node = (new Node())->find($node_id);

        if ($node === null) {
            return ResponseHelper::error($response, 'Node not found.');
        }

        if ($node->type === 0) {
            return ResponseHelper::error($response, 'Node is not enabled.');
        }

        $onlineUsers = [];
        foreach ($data as $log) {
            $ip = (string) $log?->ip;
            $user_id = (int) $log?->user_id;

            if (Tools::isIPv4($ip)) {
                // convert IPv4 Address to IPv4-mapped IPv6 Address
                $ip = '::ffff:' . $ip;
            } elseif (! Tools::isIPv6($ip)) {
                // either IPv4 or IPv6 Address
                continue;
            }

            (new OnlineLog())->upsert(
                [
                    'user_id' => $user_id,
                    'ip' => $ip,
                    'node_id' => $node_id,
                    'first_time' => time(),
                    'last_time' => time(),
                ],
                ['user_id', 'ip'],
                ['node_id', 'last_time']
            );
            $onlineUsers[$user_id] = true;
        }

        if ($this->usesSingBoxProxy($request, $node)) {
            $node->update(['online_user' => count($onlineUsers)]);
        }

        return ResponseHelper::success($response, 'ok');
    }

    /**
     * POST /mod_mu/users/detectlog
     */
    public function addDetectLog(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $data = json_decode($request->getBody()->__toString());

        if (! $data || ! is_array($data->data)) {
            return ResponseHelper::error($response, 'Invalid data.');
        }

        $data = $data->data;
        $node_id = $request->getQueryParam('node_id');
        $node = (new Node())->find($node_id);

        if ($node === null) {
            return ResponseHelper::error($response, 'Node not found.');
        }

        if ($node->type === 0) {
            return ResponseHelper::error($response, 'Node is not enabled.');
        }

        foreach ($data as $log) {
            $list_id = (int) $log?->list_id;
            $user_id = (int) $log?->user_id;

            (new DetectLog())->insert([
                'user_id' => $user_id,
                'list_id' => $list_id,
                'node_id' => $node_id,
                'datetime' => time(),
            ]);
        }

        return ResponseHelper::success($response, 'ok');
    }

    private function usesSingBoxProxy(ServerRequest $request, Node $node): bool
    {
        return in_array((int) $node->sort, [2, 16], true) &&
            str_contains($request->getHeaderLine('X-XrayR-Capabilities'), 'singbox-proxy-v1');
    }
}
