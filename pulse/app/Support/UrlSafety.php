<?php

namespace App\Support;

/**
 * Is a URL safe to fetch on behalf of model-requested research? Only http(s) on the default ports, a real
 * public hostname (no IP literals, no localhost/internal names), and every address it resolves to public:
 * never a private, loopback, link-local, reserved or metadata address. Used before every fetch and on
 * every redirect, so a search result cannot point the server at the desktop or the internal network.
 */
final class UrlSafety
{
    /** @var (callable(string): array<int,string>)|null  test hook: host => resolved IPs */
    public static $resolver = null;

    public static function isPublic(string $url): bool
    {
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower(rtrim((string) ($p['host'] ?? ''), '.'));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        if (isset($p['port']) && ! in_array((int) $p['port'], [80, 443], true)) {
            return false;
        }
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) || ! str_contains($host, '.')
            || preg_match('/(^|\.)(localhost|local|internal|intranet|lan|home|corp|localdomain)$/', $host)
            || str_contains($host, 'host.docker.internal')) {
            return false;
        }
        $ips = self::resolve($host);
        if ($ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (! self::publicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    /** The first public address of a host (pinned for the fetch), or null. */
    public static function pinnedIp(string $host): ?string
    {
        $ips = self::resolve(strtolower($host));

        return $ips && array_filter($ips, fn ($ip) => ! self::publicIp($ip)) === [] ? $ips[0] : null;
    }

    public static function publicIp(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // Ranges PHP's flags miss: carrier-grade NAT (Tailscale), benchmarking, 6to4/Teredo-mapped, unique-local v6.
        foreach (['100.64.0.0/10', '198.18.0.0/15', '192.0.0.0/24', '169.254.0.0/16'] as $cidr) {
            if (self::inV4($ip, $cidr)) {
                return false;
            }
        }

        return ! preg_match('/^(fc|fd|fe80|::ffff:|64:ff9b:)/i', $ip);
    }

    /** @return array<int,string> */
    private static function resolve(string $host): array
    {
        if (self::$resolver) {
            return array_values((array) (self::$resolver)($host));
        }
        $v4 = @gethostbynamel($host) ?: [];
        $v6 = [];
        foreach ((array) @dns_get_record($host, DNS_AAAA) as $r) {
            if (! empty($r['ipv6'])) {
                $v6[] = $r['ipv6'];
            }
        }

        return array_values(array_unique(array_merge($v4, $v6)));
    }

    private static function inV4(string $ip, string $cidr): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        [$net, $bits] = explode('/', $cidr);
        $mask = -1 << (32 - (int) $bits);

        return (ip2long($ip) & $mask) === (ip2long($net) & $mask);
    }
}
