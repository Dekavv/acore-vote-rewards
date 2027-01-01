<?php

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

/**
 * What each toplist sends when somebody votes. Every entry comes from the toplist's own documentation.
 *
 * - url:     vote link; {server} is the server on that toplist and {token} the one-time code
 * - example: what {server} looks like
 * - home:    where the owner adds the server
 * - field:   where the postback address goes, with the words the toplist uses
 * - guide:   documentation of the toplist
 * - send:    how it calls: get, query (POST with the data in the address), form or json
 * - sample:  other data it sends, only for the demo
 * - token:   parameter that brings the code back
 * - ip:      parameter with the voter's IP
 * - secret:  parameter with the shared secret, if the toplist signs its calls
 * - counted: parameter and value that say the vote was counted
 * - ips:     addresses the calls come from, when the toplist publishes a fixed one
 */
class Sites
{
    public static function all(): array
    {
        $sites = [
            'topg' => [
                'name'    => 'TopG',
                'url'     => 'https://topg.org/wow-private-servers/server-{server}-{token}',
                'example' => '123456',
                'home'    => 'https://topg.org/',
                'field'   => 'Edit server > Postback URL',
                'guide'   => 'https://topg.org/postback-help',
                'send'    => 'get',
                'token'   => 'p_resp',
                'ip'      => 'ip',
                'ips'     => '145.239.130.28',
            ],
            'arena-top100' => [
                'name'    => 'Arena-Top100',
                'url'     => 'https://www.arena-top100.com/index.php?a=in&u={server}&id={token}',
                'example' => 'username',
                'home'    => 'https://www.arena-top100.com/',
                'field'   => 'Dashboard > Callback URL',
                'guide'   => 'https://www.arena-top100.com/incentive/',
                'send'    => 'form',
                'token'   => 'userid',
                'ip'      => 'userip',
                'secret'  => 'secret',
                'counted' => ['voted', '1'],
            ],
            // It sends no secret and no IP, so only the key in the address protects it
            'topserver' => [
                'name'    => 'TopServer',
                'url'     => 'https://topserver.live/{server}/vote/{token}',
                'example' => 'server-name',
                'home'    => 'https://topserver.live/',
                'field'   => 'Servers > Edit > Callback URL',
                'guide'   => 'https://topserver.live/faq#callback',
                'send'    => 'query',
                'token'   => 'reward',
            ],
            'mmtop200' => [
                'name'    => 'MMTop200',
                'url'     => 'https://mmtop200.com/vote/{server}/{token}',
                'example' => '1234',
                'home'    => 'https://mmtop200.com/',
                'field'   => 'Settings > Postback URL',
                'guide'   => 'https://mmtop200.com/postback',
                'send'    => 'form',
                'token'   => 'uid',
                'ip'      => 'ip_addr',
                'secret'  => 'postback_password',
                'counted' => ['vote_counted', '1'],
            ],
            'gametop' => [
                'name'    => 'GameTop',
                'url'     => 'https://gametop.gg/vote/{server}?username={token}',
                'example' => 'server-name',
                'home'    => 'https://gametop.gg/',
                'field'   => 'My Servers > Website Callback',
                'guide'   => 'https://gametop.gg/vote-api',
                'send'    => 'json',
                'sample'  => ['event' => 'vote', 'server_id' => 1],
                'token'   => 'username',
                'ip'      => 'voter_ip',
                'secret'  => 'secret',
            ],
        ];

        /** Add or change toplists. */
        return apply_filters('acore_vote_rewards_sites', $sites);
    }

    public static function get(string $slug): ?array
    {
        return self::all()[$slug] ?? null;
    }

    /** off, demo or live */
    public static function mode(string $slug): string
    {
        return self::get($slug) ? Settings::site($slug)['mode'] : 'off';
    }

    /** Toplists in that mode that have everything they need. */
    public static function ready(string $mode): array
    {
        return array_filter(self::all(), function ($slug) use ($mode) {
            return self::mode($slug) === $mode && self::problem($slug) === '';
        }, ARRAY_FILTER_USE_KEY);
    }

    /** The ones the current visitor can vote on. */
    public static function active(): array
    {
        $demo = Demo::allowed() ? self::ready('demo') : [];
        return array_intersect_key(self::all(), self::ready('live') + $demo);
    }

    /** Why a toplist can't be used yet, or an empty string. */
    public static function problem(string $slug): string
    {
        $mode = self::mode($slug);
        if ($mode !== 'live') {
            return $mode === 'demo' ? '' : 'off';
        }
        $conf = Settings::site($slug);
        if (strpos($conf['url'], '{token}') === false) {
            return 'url';
        }
        if ($conf['server'] === '' && strpos($conf['url'], '{server}') !== false) {
            return 'server';
        }
        if (!empty(self::get($slug)['secret']) && $conf['secret'] === '') {
            return 'secret';
        }
        return '';
    }

    public static function vote_url(string $slug, string $token): string
    {
        return self::mode($slug) === 'demo' ? Demo::url($slug, $token) : self::real_url($slug, rawurlencode($token));
    }

    public static function real_url(string $slug, string $token): string
    {
        $conf = Settings::site($slug);
        return strtr($conf['url'], ['{server}' => rawurlencode($conf['server']), '{token}' => $token]);
    }

    /** The demo has its own secret, so the real one can already be filled in. */
    public static function secret(string $slug): string
    {
        $conf = Settings::site($slug);
        return $conf['mode'] === 'demo' ? hash('sha256', 'demo' . $conf['key']) : $conf['secret'];
    }

    /** The logo set by the administrator, or the one that comes with the plugin. Empty if there is none. */
    public static function logo(string $slug): string
    {
        $own = Settings::site($slug)['image'];
        $file = "assets/logos/$slug.webp";
        if ($own !== '' || !is_file(plugin_dir_path(PLUGIN_FILE) . $file)) {
            return $own;
        }
        return plugins_url($file, PLUGIN_FILE);
    }

    public static function callback_url(string $slug): string
    {
        return home_url('/' . Callback::PATH . '/' . $slug . '/' . Settings::site($slug)['key'] . '/');
    }
}
