<?php
/**
 * Plugin Name: ACore Vote Rewards
 * Description: Players vote for the server on toplists and get myCred points once the toplist confirms the vote.
 * Version: 0.3.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: acore-vote-rewards
 * Domain Path: /languages
 */

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

const VERSION = '0.3.0';
const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-sites.php';
require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-client-ip.php';
require_once __DIR__ . '/includes/class-characters.php';
require_once __DIR__ . '/includes/class-rewards.php';
require_once __DIR__ . '/includes/class-callback.php';
require_once __DIR__ . '/includes/class-demo.php';
require_once __DIR__ . '/includes/class-vote-page.php';

register_activation_hook(__FILE__, function () {
    Store::install();
    Settings::ensure_keys();
    if (!wp_next_scheduled('acore_vote_rewards_purge')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'acore_vote_rewards_purge');
    }
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('acore_vote_rewards_purge');
});

add_action('init', function () {
    load_plugin_textdomain('acore-vote-rewards', false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 0);

add_action('acore_vote_rewards_purge', [Store::class, 'purge']);

Callback::register();
Demo::register();
Vote_Page::register();
Settings::register();
