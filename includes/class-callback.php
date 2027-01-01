<?php

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

/**
 * Receives the call a toplist makes after a vote, at /vote-callback/<toplist>/<key>/.
 *
 * It is a plain address on purpose. The REST API may be closed to visitors, and some toplists add their
 * parameters to the address, which could break one that already has a query string.
 */
class Callback
{
    const PATH = 'vote-callback';
    const PING = 'vote-callback-ok';
    const LAST_CALL = 'acore_vote_rewards_call_';

    public static function register(): void
    {
        // Before the canonical redirect: toplists don't follow redirects
        add_action('init', [self::class, 'listen'], 20);
    }

    public static function listen(): void
    {
        $path = (string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        $home = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        if ($home !== '' && strpos($path, $home) === 0) {
            $path = substr($path, strlen($home));
        }
        $parts = explode('/', trim($path, '/'));
        if ($parts[0] !== self::PATH) {
            return;
        }
        [$code, $result] = self::handle((string) ($parts[1] ?? ''), (string) ($parts[2] ?? ''));
        status_header($code);
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        echo $result;
        exit;
    }

    private static function handle(string $slug, string $key): array
    {
        $site = Sites::get($slug);
        if (!$site || Sites::problem($slug) !== '') {
            return [404, 'unknown toplist'];
        }
        $conf = Settings::site($slug);
        if ($conf['key'] === '' || !hash_equals($conf['key'], $key)) {
            return [403, 'forbidden'];
        }
        $data = self::data();
        if (isset($data[self::PING])) {
            return [200, self::PING];
        }
        // Only calls with the right key get this far, so a stranger can't write here
        $demo = Sites::mode($slug) === 'demo'; // The call comes from this server, not from the toplist
        $allowed = $demo ? [] : preg_split('/[\s,]+/', $conf['ips'], -1, PREG_SPLIT_NO_EMPTY);
        if ($allowed && !Client_Ip::in_list(Client_Ip::caller(), $allowed)) {
            return self::answer($slug, 403, 'forbidden', 'wrong_ip');
        }
        if (!empty($site['secret']) && !hash_equals(Sites::secret($slug), self::text($data, $site['secret']))) {
            return self::answer($slug, 403, 'forbidden', 'wrong_secret');
        }
        if (!empty($data['test'])) {
            return self::answer($slug, 200, 'test received');
        }
        if (!empty($site['counted']) && self::text($data, $site['counted'][0]) !== $site['counted'][1]) {
            return self::answer($slug, 200, 'vote not counted');
        }

        $voterIp = empty($site['ip']) ? '' : self::text($data, $site['ip']);
        $result = Rewards::process($slug, self::text($data, $site['token']), $voterIp);
        return self::answer($slug, $result === 'retry' ? 503 : 200, $result);
    }

    /** Remembers the last call of each toplist, to show the administrator what is wrong. */
    private static function answer(string $slug, int $code, string $result, string $detail = ''): array
    {
        set_site_transient(self::LAST_CALL . $slug, [
            'time' => time(), 'code' => $code, 'result' => $detail ?: $result, 'ip' => Client_Ip::caller(),
        ], 30 * DAY_IN_SECONDS);
        return [$code, $result];
    }

    public static function last_call(string $slug): ?array
    {
        return get_site_transient(self::LAST_CALL . $slug) ?: null;
    }

    /** What an answer means, for people. */
    public static function explain(string $result): string
    {
        $meanings = [
            'wrong_ip'         => __('refused: it came from an address that is not in the list', 'acore-vote-rewards'),
            'wrong_secret'     => __('refused: the secret is not the same', 'acore-vote-rewards'),
            'forbidden'        => __('refused: the key or the secret is wrong', 'acore-vote-rewards'),
            'rewarded'         => __('points given', 'acore-vote-rewards'),
            'repeated'         => __('the vote had already been answered', 'acore-vote-rewards'),
            'unknown'          => __('correct, but the code doesn\'t belong to any player', 'acore-vote-rewards'),
            'retry'            => __('asked to try again: the database or myCred did not answer', 'acore-vote-rewards'),
            'vote not counted' => __('no points: the toplist says it did not count the vote', 'acore-vote-rewards'),
            'test received'    => __('test received, without points', 'acore-vote-rewards'),
        ];
        return $meanings[$result] ?? Vote_Page::result((object) ['status' => $result, 'points' => 0]);
    }

    /** Calls the postback address from the server itself. Returns an empty string if it answers, or what went wrong. */
    public static function test_address(string $slug): string
    {
        $response = wp_remote_get(add_query_arg(self::PING, '1', Sites::callback_url($slug)), ['redirection' => 0, 'timeout' => 5]);
        if (is_wp_error($response)) {
            return $response->get_error_message();
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 300 && $code < 400) {
            return sprintf(__('It redirects to %s. Toplists need the final address.', 'acore-vote-rewards'), wp_remote_retrieve_header($response, 'location'));
        }
        if ($code !== 200 || trim(wp_remote_retrieve_body($response)) !== self::PING) {
            return sprintf(__('Something else answers with code %d. Check Cloudflare, the firewall and the page cache.', 'acore-vote-rewards'), $code);
        }
        return '';
    }

    /** JSON body, form fields and address parameters, in that order of preference. */
    private static function data(): array
    {
        $json = [];
        if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === 0) {
            $json = json_decode((string) file_get_contents('php://input', false, null, 0, 16384), true);
        }
        return (is_array($json) ? $json : []) + wp_unslash($_POST) + wp_unslash($_GET);
    }

    private static function text(array $data, string $name): string
    {
        $value = $data[$name] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }
}
