<?php

defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->base_prefix}acore_vote_rewards");
delete_option('acore_vote_rewards');
