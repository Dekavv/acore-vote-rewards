<?php

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

class Rewards
{
    const REFERENCE = 'vote_reward';

    public static function available(): bool
    {
        return function_exists('mycred_add') && function_exists('mycred_get_users_balance');
    }

    /**
     * Handles a vote the toplist has confirmed.
     * Returns rewarded, low_level, too_soon, month_limit, ip_limit, not_eligible, expired, repeated, unknown, or retry
     * when it must be sent again.
     */
    public static function process(string $slug, string $token, string $voterIp): string
    {
        if (!self::available() || !Store::lock()) {
            return 'retry';
        }
        try {
            return self::process_locked($slug, $token, $voterIp);
        } finally {
            Store::unlock();
        }
    }

    private static function process_locked(string $slug, string $token, string $voterIp): string
    {
        $vote = Store::find($token, $slug);
        if (!$vote) {
            return 'unknown';
        }
        if ($vote->status !== 'pending') {
            return 'repeated';
        }

        $id = (int) $vote->id;
        $userId = (int) $vote->user_id;
        $ipHash = Client_Ip::hash($voterIp);
        if (Characters::meets_level($userId) === null) {
            return 'retry'; // The vote stays open: the toplist will call again when the database is back
        }
        $refusal = self::refusal($vote, $slug, $ipHash);
        if ($refusal !== '') {
            return Store::settle($id, $refusal, $ipHash) ? $refusal : 'repeated';
        }

        $points = min(self::points_per_vote(), self::left_this_month($userId));
        if (!Store::settle($id, 'rewarded', $ipHash, $points)) {
            return 'repeated';
        }
        $entry = sprintf(__('Vote on %s', 'acore-vote-rewards'), Sites::get($slug)['name']);
        if (!mycred_add(self::REFERENCE, $userId, $points, $entry, $id, '', Settings::get('point_type'))) {
            Store::reopen($id);
            return 'retry';
        }
        do_action('acore_vote_rewards_rewarded', $userId, $slug, $points);
        return 'rewarded';
    }

    private static function refusal(object $vote, string $slug, string $ipHash): string
    {
        $userId = (int) $vote->user_id;
        if ((int) $vote->created_at < time() - Store::TOKEN_TTL || !get_userdata($userId)) {
            return 'expired';
        }
        if (!Characters::meets_level($userId)) {
            return 'low_level';
        }
        if (self::next_vote($userId, $slug) > time()) {
            return 'too_soon';
        }
        if (self::left_this_month($userId) < 1) {
            return 'month_limit';
        }
        $limit = Settings::get('accounts_per_ip');
        $since = time() - self::cooldown();
        if ($limit && $ipHash !== '' && Store::accounts_on_ip($ipHash, $slug, $since, $userId) >= $limit) {
            return 'ip_limit';
        }
        /** Return false to refuse the points for a reason of your own. */
        if (!apply_filters('acore_vote_rewards_can_earn', true, $userId, $slug)) {
            return 'not_eligible';
        }
        return '';
    }

    public static function cooldown(): int
    {
        return Settings::get('cooldown_hours') * HOUR_IN_SECONDS;
    }

    /** Votes a player can fit on one toplist in the longest month. */
    public static function votes_per_month(): int
    {
        return (int) ceil(31 * DAY_IN_SECONDS / self::cooldown());
    }

    /**
     * The value set by the administrator or, without one, the monthly limit shared out between every vote a player can
     * make, so that voting always doesn't exceed it.
     */
    public static function points_per_vote(): int
    {
        $fixed = Settings::get('points_per_vote');
        if ($fixed) {
            return min($fixed, Settings::get('monthly_limit'));
        }
        $votes = max(1, self::toplists()) * self::votes_per_month();
        return max(1, intdiv(Settings::get('monthly_limit'), $votes));
    }

    /** Toplists the points are shared out between. The ones in demo only count while there are no others. */
    public static function toplists(): int
    {
        return count(Sites::ready('live')) ?: count(Sites::ready('demo'));
    }

    /** Still needed on top of points_per_vote(): the value of a vote changes if a toplist is added or removed mid-month. */
    public static function left_this_month(int $userId): int
    {
        return max(0, Settings::get('monthly_limit') - Store::points_since($userId, self::month_start()));
    }

    public static function month_start(): int
    {
        return (new \DateTimeImmutable('first day of this month 00:00', wp_timezone()))->getTimestamp();
    }

    /** When the player can vote again on a toplist and get points. 0 if they never have. */
    public static function next_vote(int $userId, string $slug): int
    {
        $last = Store::last_rewarded($userId, $slug);
        return $last ? $last + self::cooldown() : 0;
    }
}
