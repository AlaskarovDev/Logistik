<?php

namespace App\Support\Http;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * SSRF protection for URLs supplied by tenants (webhooks, connectors):
 * only http(s) to public addresses, unless the install is on-prem and the
 * operator explicitly allows private targets (QSL_ALLOW_PRIVATE_WEBHOOKS).
 */
final class OutboundUrlGuard
{
    private const PRIVATE_RANGES = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.168.0.0/16', '198.18.0.0/15', '224.0.0.0/4', '240.0.0.0/4',
        '::1/128', 'fc00::/7', 'fe80::/10', '::/128', '::ffff:0:0/96',
    ];

    /**
     * Guzzle options that pin the connection to the IP validated here, so a
     * second DNS lookup (DNS rebinding) cannot redirect the request inward.
     *
     * @return array<string, mixed>
     */
    public static function pinnedOptions(string $url): array
    {
        $ip = self::assertAllowed($url);
        $parts = parse_url($url);
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        if ($ip === null || filter_var($host, FILTER_VALIDATE_IP)) {
            return [];
        }
        $port = $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80);
        $pinned = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        return ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"]]];
    }

    /** Validated IP to connect to for a non-HTTP service (e.g. MSSQL); the host itself when private targets are allowed. */
    public static function resolveHost(string $host, int $port): string
    {
        return self::assertAllowed("https://{$host}:{$port}/") ?? $host;
    }

    /** @return string|null the validated IP (null when private targets are allowed and nothing was resolved) */
    public static function assertAllowed(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? null;

        if (! in_array($scheme, ['http', 'https'], true) || $host === null || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException(__('Yalnız http(s) ünvanlarına icazə verilir.'));
        }

        if (app()->isProduction() && $scheme !== 'https' && ! config('integrations.allow_insecure_webhooks')) {
            throw new InvalidArgumentException(__('Webhook ünvanı https olmalıdır.'));
        }

        if (config('integrations.allow_private_webhooks')) {
            return null;
        }

        $host = trim($host, '[]');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($ips === []) {
            throw new InvalidArgumentException(__('Host ünvanı tapılmadı: :host', ['host' => $host]));
        }

        foreach ($ips as $ip) {
            if (IpUtils::checkIp($ip, self::PRIVATE_RANGES)) {
                throw new InvalidArgumentException(__('Daxili şəbəkə ünvanlarına göndərişə icazə verilmir.'));
            }
        }

        return $ips[0];
    }

    public static function isAllowed(string $url): bool
    {
        try {
            self::assertAllowed($url);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records)));
    }
}
