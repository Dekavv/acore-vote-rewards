<?php

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

/** Reads the player's highest character through the AzerothCore WordPress plugin (acore-cms). */
class Characters
{
    /** @var array<int, array> */
    private static $cache = [];

    /**
     * ['name' => string, 'level' => int]; an empty name and level 0 if the account has no characters.
     * Null when it can't be known: the plugin is missing or the database doesn't answer.
     */
    public static function highest(int $userId): ?array
    {
        if (!array_key_exists($userId, self::$cache)) {
            /** Return an array like the one above to read the characters some other way. */
            self::$cache[$userId] = apply_filters('acore_vote_rewards_highest_character', null, $userId) ?? self::query($userId);
        }
        return self::$cache[$userId];
    }

    public static function connected(): bool
    {
        return class_exists('\ACore\Manager\ACoreServices') || has_filter('acore_vote_rewards_highest_character');
    }

    private static function query(int $userId): ?array
    {
        $user = get_userdata($userId);
        if (!$user || !class_exists('\ACore\Manager\ACoreServices')) {
            return null;
        }
        try {
            $services = \ACore\Manager\ACoreServices::I();
            $account = $services->getAcoreAccountIdByName($user->user_login);
            $row = $account ? $services->getCharacterEm()->getConnection()->executeQuery(
                'SELECT `name`, `level` FROM `characters` WHERE `account` = ? AND `deleteDate` IS NULL ORDER BY `level` DESC, `guid` LIMIT 1',
                [(int) $account]
            )->fetchAssociative() : false;
        } catch (\Throwable $e) {
            error_log('ACore Vote Rewards: could not read the characters: ' . $e->getMessage());
            return null;
        }
        return ['name' => (string) ($row['name'] ?? ''), 'level' => (int) ($row['level'] ?? 0)];
    }

    /** True or false, or null when the characters can't be read. */
    public static function meets_level(int $userId): ?bool
    {
        $needed = Settings::get('min_level');
        if (!$needed) {
            return true;
        }
        $highest = self::highest($userId);
        return $highest === null ? null : $highest['level'] >= $needed;
    }
}
