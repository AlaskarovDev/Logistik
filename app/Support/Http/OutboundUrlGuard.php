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

    public static function assertAllowed(string $url): void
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
            return;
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
