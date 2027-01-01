<?php

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

/**
 * One row per click on "Vote". The table is shared by the whole network, so a player can't collect the same vote
 * on every site of a multisite installation.
 */
class Store
{
    const TOKEN_TTL = DAY_IN_SECONDS;
    const MAX_PENDING = 10;

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->base_prefix . 'acore_vote_rewards';
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        dbDelta("CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            token_hash char(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            site varchar(32) NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'pending',
            points int(10) unsigned NOT NULL DEFAULT 0,
            ip_hash char(64) NOT NULL DEFAULT '',
            created_at int(10) unsigned NOT NULL,
            voted_at int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY user_site (user_id,site,status,voted_at),
            KEY ip_site (ip_hash,site,status,voted_at)
        ) {$wpdb->get_charset_collate()};");
    }

    /** Creates a one-time code. Only its hash is stored. Returns an empty string if the player has too many open. */
    public static function create_token(int $userId, string $site): string
    {
        global $wpdb;
        $table = self::table();
        $open = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE user_id = %d AND site = %s AND status = 'pending' AND created_at > %d",
            $userId, $site, time() - self::TOKEN_TTL
        ));
        if ($open >= self::MAX_PENDING) {
            // Keep the newest ones: the oldest was most likely abandoned
            $wpdb->query($wpdb->prepare(
                "DELETE FROM $table WHERE user_id = %d AND site = %s AND status = 'pending' ORDER BY id ASC LIMIT 1",
                $userId, $site
            ));
        }
        $token = bin2hex(random_bytes(16));
        $ok = $wpdb->insert($table, [
            'token_hash' => hash('sha256', $token),
            'user_id'    => $userId,
            'site'       => $site,
            'created_at' => time(),
        ]);
        return $ok ? $token : '';
    }

    public static function find(string $token, string $site): ?object
    {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table WHERE token_hash = %s AND site = %s", hash('sha256', $token), $site
        ));
    }

    /** Moves a row on from 'pending'. False if another request got there first. */
    public static function settle(int $id, string $status, string $ipHash, int $points = 0): bool
    {
        global $wpdb;
        return 1 === $wpdb->update(
            self::table(),
            ['status' => $status, 'points' => $points, 'ip_hash' => $ipHash, 'voted_at' => time()],
            ['id' => $id, 'status' => 'pending']
        );
    }

    public static function reopen(int $id): void
    {
        global $wpdb;
        $wpdb->update(self::table(), ['status' => 'pending', 'points' => 0, 'voted_at' => 0], ['id' => $id]);
    }

    public static function last_rewarded(int $userId, string $site): int
    {
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(voted_at) FROM $table WHERE user_id = %d AND site = %s AND status = 'rewarded'", $userId, $site
        ));
    }

    public static function points_since(int $userId, int $since): int
    {
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(points) FROM $table WHERE user_id = %d AND status = 'rewarded' AND voted_at >= %d", $userId, $since
        ));
    }

    /** How many other accounts were rewarded from the same address since $since. */
    public static function accounts_on_ip(string $ipHash, string $site, int $since, int $exceptUser): int
    {
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT user_id) FROM $table
             WHERE ip_hash = %s AND site = %s AND status = 'rewarded' AND voted_at > %d AND user_id <> %d",
            $ipHash, $site, $since, $exceptUser
        ));
    }

    /** Changes whenever one of the player's votes gets an answer, so the page knows when to refresh. */
    public static function last_settled(int $userId): string
    {
        global $wpdb;
        $table = self::table();
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT CONCAT(COUNT(*), '-', COALESCE(MAX(voted_at), 0)) FROM $table WHERE user_id = %d AND status <> 'pending'", $userId
        ));
    }

    /** Votes already answered by the toplist, newest first. For everybody when $userId is 0. */
    public static function history(int $userId, int $limit): array
    {
        global $wpdb;
        $table = self::table();
        $where = $userId ? $wpdb->prepare('AND user_id = %d', $userId) : '';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE status <> 'pending' $where ORDER BY voted_at DESC, id DESC LIMIT %d", $limit
        ));
    }

    /** Has the player gone to this toplist a moment ago without an answer yet? */
    public static function is_waiting(int $userId, string $site): bool
    {
        global $wpdb;
        $table = self::table();
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM $table WHERE user_id = %d AND site = %s AND status = 'pending' AND created_at > %d LIMIT 1",
            $userId, $site, time() - 15 * MINUTE_IN_SECONDS
        ));
    }

    /** Rewarded votes of the whole server. */
    public static function votes_since(int $since): int
    {
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE status = 'rewarded' AND voted_at >= %d", $since));
    }

    /** Totals for the administrator: [toplist => [rewarded, refused, points, accounts]]. */
    public static function totals(int $since): array
    {
        global $wpdb;
        $table = self::table();
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT site, SUM(status = 'rewarded') AS rewarded, SUM(status <> 'rewarded') AS refused, SUM(points) AS points,
                COUNT(DISTINCT IF(status = 'rewarded', user_id, NULL)) AS accounts
             FROM $table WHERE status <> 'pending' AND voted_at >= %d GROUP BY site", $since
        ), OBJECT_K);
    }

    /** One vote at a time, so two calls can't both pass the checks. Not even from two toplists: they share the monthly limit. */
    public static function lock(): bool
    {
        global $wpdb;
        return '1' === $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 4)', self::lock_name()));
    }

    public static function unlock(): void
    {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lock_name()));
    }

    private static function lock_name(): string
    {
        return 'avr_' . md5(DB_NAME . self::table());
    }

    public static function purge(): void
    {
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare(
            "DELETE FROM $table WHERE (status = 'pending' AND created_at < %d) OR (status <> 'pending' AND voted_at < %d)",
            time() - self::TOKEN_TTL, time() - Settings::get('retention_days') * DAY_IN_SECONDS
        ));
    }
}
