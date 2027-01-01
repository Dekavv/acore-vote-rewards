<?php

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

class Client_Ip
{
    /** https://www.cloudflare.com/ips/ (checked on 2026-12-31) */
    const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** Address of whoever is calling. Cloudflare's header only counts when the request does come from Cloudflare. */
    public static function caller(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $header = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
        if (Settings::get('cloudflare') && filter_var($header, FILTER_VALIDATE_IP) && self::in_list($remote, self::CLOUDFLARE)) {
            return $header;
        }
        return $remote;
    }

    public static function in_list(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::in_range($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    public static function in_range(string $ip, string $range): bool
    {
        [$net, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $ip = @inet_pton($ip);
        $net = @inet_pton($net);
        if ($ip === false || $net === false || strlen($ip) !== strlen($net)) {
            return false;
        }
        $bits = $bits === null ? strlen($net) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ip, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = 0xFF << (8 - $rest) & 0xFF;
        return (ord($ip[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }

    /** Keyed hash, so the address itself is never stored. An IPv6 home gets a whole /64, so only that part counts. */
    public static function hash(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return '';
        }
        if (strlen($packed) === 16) {
            $packed = substr($packed, 0, 8);
        }
        return hash_hmac('sha256', $packed, wp_salt('nonce'));
    }
}
