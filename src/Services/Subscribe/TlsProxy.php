<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

final class TlsProxy
{
    public static function validate(int $sort, array $config): ?string
    {
        foreach (['offset_port_node', 'offset_port_user'] as $key) {
            if (array_key_exists($key, $config) && self::port($config[$key]) === null) {
                return "{$key} 必须是 1-65535 的端口";
            }
        }

        if (array_key_exists('host', $config) && ! is_string($config['host'])) {
            return 'TLS host 必须是字符串';
        }
        if (array_key_exists('allow_insecure', $config) &&
            (! is_scalar($config['allow_insecure']) ||
                filter_var($config['allow_insecure'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null)
        ) {
            return 'allow_insecure 必须是布尔值';
        }
        if ($sort === 2 && ! in_array($config['congestion_control'] ?? 'bbr', ['bbr', 'cubic', 'new_reno'], true)) {
            return 'TUIC congestion_control 必须为 bbr、cubic 或 new_reno';
        }

        return null;
    }

    public static function singBox(object $node, object $user, array $config): array
    {
        $tuic = (int) $node->sort === 2;
        $outbound = [
            'type' => $tuic ? 'tuic' : 'anytls',
            'tag' => $node->name,
            'server' => $node->server,
            'server_port' => self::clientPort($config),
            'password' => $user->passwd,
            'tls' => [
                'enabled' => true,
                'server_name' => self::serverName($node, $config),
                'insecure' => self::insecure($config),
            ],
        ];

        if ($tuic) {
            $outbound['uuid'] = $user->uuid;
            $outbound['congestion_control'] = $config['congestion_control'] ?? 'bbr';
            $outbound['zero_rtt_handshake'] = true;
        }

        return $outbound;
    }

    public static function mihomo(object $node, object $user, array $config): array
    {
        $tuic = (int) $node->sort === 2;
        $proxy = [
            'name' => $node->name,
            'type' => $tuic ? 'tuic' : 'anytls',
            'server' => $node->server,
            'port' => self::clientPort($config),
            'password' => $user->passwd,
            'sni' => self::serverName($node, $config),
            'skip-cert-verify' => self::insecure($config),
        ];

        if ($tuic) {
            $proxy['uuid'] = $user->uuid;
            $proxy['congestion-controller'] = $config['congestion_control'] ?? 'bbr';
            $proxy['reduce-rtt'] = true;
        } else {
            $proxy['udp'] = true;
        }

        return $proxy;
    }

    private static function clientPort(array $config): int
    {
        return self::port($config['offset_port_user'] ?? null) ?? self::port($config['offset_port_node'] ?? null) ?? 443;
    }

    private static function port(mixed $value): ?int
    {
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            return null;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    private static function serverName(object $node, array $config): string
    {
        $host = trim((string) ($config['host'] ?? ''));

        return $host === '' ? $node->server : $host;
    }

    private static function insecure(array $config): bool
    {
        return filter_var($config['allow_insecure'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
