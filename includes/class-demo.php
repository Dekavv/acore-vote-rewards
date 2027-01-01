<?php

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

/**
 * Stands in for a toplist until the real one is set up. Its vote page is part of this site and makes the same call the
 * toplist makes, to the same address, so everything but the toplist itself is tried out.
 */
class Demo
{
    const ACTION = 'acore_vote_rewards_demo';

    public static function register(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'page']);
    }

    /** Demo votes give real points, so by default only administrators can make them. */
    public static function allowed(): bool
    {
        return (bool) apply_filters('acore_vote_rewards_can_use_demo', current_user_can('manage_options'));
    }

    public static function url(string $slug, string $token): string
    {
        return add_query_arg(['action' => self::ACTION, 'site' => $slug, 'token' => $token], admin_url('admin-post.php'));
    }

    /** Makes the call the way the toplist does. Returns [code, answer]. */
    public static function send(string $slug, string $token, string $ip, bool $counted = true, bool $false = false): array
    {
        $site = Sites::get($slug);
        $url = Sites::callback_url($slug);
        $fields = ($site['sample'] ?? []) + [$site['token'] => $token];
        if (!empty($site['ip'])) {
            $fields[$site['ip']] = $ip;
        }
        if (!empty($site['counted'])) {
            $fields[$site['counted'][0]] = $counted ? $site['counted'][1] : '0';
        }
        if (!empty($site['secret'])) {
            $fields[$site['secret']] = $false ? 'wrong' : Sites::secret($slug);
        }
        if ($false) {
            $url = str_replace(Settings::site($slug)['key'], str_repeat('0', 32), $url);
        }

        $format = $site['send'] ?? 'form';
        $args = ['method' => $format === 'get' ? 'GET' : 'POST', 'redirection' => 0, 'timeout' => 5];
        if ($format === 'get' || $format === 'query') {
            $url = add_query_arg(array_map('rawurlencode', $fields), $url);
        } elseif ($format === 'json') {
            $args['headers'] = ['Content-Type' => 'application/json'];
            $args['body'] = wp_json_encode($fields);
        } else {
            $args['body'] = $fields;
        }
        $response = wp_remote_request($url, $args);
        return is_wp_error($response)
            ? [0, $response->get_error_message()]
            : [(int) wp_remote_retrieve_response_code($response), trim(wp_strip_all_tags(substr(wp_remote_retrieve_body($response), 0, 300)))];
    }

    public static function page(): void
    {
        $slug = sanitize_key(wp_unslash($_GET['site'] ?? ''));
        $token = sanitize_key(wp_unslash($_GET['token'] ?? ''));
        if (!self::allowed() || Sites::mode($slug) !== 'demo') {
            wp_die(esc_html__('You are not allowed to do this.', 'acore-vote-rewards'), '', ['response' => 403]);
        }
        $site = Sites::get($slug);
        // Addresses reserved for documentation, one per account, so that two accounts don't share the limit per IP
        $ip = '203.0.113.' . (get_current_user_id() % 254 + 1);
        $answers = [];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            check_admin_referer(self::ACTION . $slug);
            $what = sanitize_key(wp_unslash($_POST['what'] ?? ''));
            $ip = filter_var(wp_unslash($_POST['ip'] ?? ''), FILTER_VALIDATE_IP) ?: $ip;
            for ($i = 0; $i < ($what === 'twice' ? 2 : 1); $i++) {
                $answers[] = self::send($slug, $token, $ip, $what !== 'uncounted', $what === 'false');
            }
        }
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        self::html($slug, $site, $ip, $answers);
        exit;
    }

    private static function html(string $slug, array $site, string $ip, array $answers): void
    {
        $title = sprintf(__('Demo of %s', 'acore-vote-rewards'), $site['name']);
        $tests = ['twice' => __('Send the call twice', 'acore-vote-rewards'), 'false' => __('Send a false call', 'acore-vote-rewards')];
        if (!empty($site['counted'])) {
            $tests['uncounted'] = __('Send a vote that was not counted', 'acore-vote-rewards');
        }
        ?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width">
    <meta name="robots" content="noindex">
    <title><?php echo esc_html($title); ?></title>
    <link rel="stylesheet" href="<?php echo esc_url(add_query_arg('ver', VERSION, plugins_url('assets/demo.css', PLUGIN_FILE))); ?>">
    <?php if (Settings::theme_url()) : ?>
        <link rel="stylesheet" href="<?php echo esc_url(add_query_arg('ver', VERSION, Settings::theme_url())); ?>">
    <?php endif; ?>
</head>
<body class="avr-theme-<?php echo esc_attr(Settings::get('theme')); ?>">
    <h1><?php echo esc_html($title); ?></h1>
    <p class="note"><?php echo esc_html(sprintf(
        __('This page belongs to this website, not to %1$s, and nothing is sent there. It makes the same call %1$s makes after a vote.', 'acore-vote-rewards'), $site['name']
    )); ?></p>
    <?php if ($answers) : ?>
        <div class="answer" role="status">
            <h2><?php esc_html_e('Answer of the website', 'acore-vote-rewards'); ?></h2>
            <?php foreach ($answers as [$code, $answer]) : ?>
                <p><code><?php echo esc_html("$code $answer"); ?></code> <?php echo esc_html(Callback::explain($answer)); ?></p>
            <?php endforeach; ?>
            <p><?php esc_html_e('You can close this tab: the vote page updates on its own.', 'acore-vote-rewards'); ?></p>
        </div>
    <?php endif; ?>
    <form method="post">
        <?php wp_nonce_field(self::ACTION . $slug); ?>
        <button class="main" name="what" value="vote"><?php esc_html_e('Vote', 'acore-vote-rewards'); ?></button>
        <h2><?php esc_html_e('More tests', 'acore-vote-rewards'); ?></h2>
        <?php foreach ($tests as $value => $label) : ?>
            <button name="what" value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></button>
        <?php endforeach; ?>
        <?php if (!empty($site['ip'])) : ?>
            <p><label><?php esc_html_e('IP address of the voter', 'acore-vote-rewards'); ?> <input name="ip" value="<?php echo esc_attr($ip); ?>"></label></p>
        <?php endif; ?>
    </form>
</body>
</html><?php
    }
}
