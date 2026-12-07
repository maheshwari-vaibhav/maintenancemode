<?php

namespace Daycry\Maintenance\Libraries;

/**
 * Built-in trusted-proxy presets used by
 * {@see \Daycry\Maintenance\Services\MaintenanceService} to recover the real
 * client IP behind a CDN, so the IP allow-list works without hand-configuring
 * Config\App::$proxyIPs.
 *
 * The preset only applies when the connecting address (REMOTE_ADDR) is inside
 * the provider's published ranges, so a client cannot spoof the header by
 * talking to the origin directly.
 */
final class TrustedProxies
{
    /**
     * Cloudflare edge ranges — https://www.cloudflare.com/ips/
     * (list last changed by Cloudflare on 2023-09-28).
     */
    public const CLOUDFLARE = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /**
     * Preset name => [proxy ranges, header carrying the client IP].
     *
     * @return array<string, array{ranges: list<string>, header: string}>
     */
    public static function presets(): array
    {
        return [
            'cloudflare' => [
                'ranges' => self::CLOUDFLARE,
                'header' => 'CF-Connecting-IP',
            ],
        ];
    }

    /**
     * @return array{ranges: list<string>, header: string}|null
     */
    public static function get(string $name): ?array
    {
        return self::presets()[strtolower($name)] ?? null;
    }
}
