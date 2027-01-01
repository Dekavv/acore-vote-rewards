<?php

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

class Vote_Page
{
    const ACTION = 'acore_vote_rewards_go';
    const STATUS = 'acore_vote_rewards_status';

    public static function register(): void
    {
        add_shortcode('vote_rewards', [self::class, 'render']);
        add_action('admin_post_' . self::ACTION, [self::class, 'go']);
        add_action('admin_post_nopriv_' . self::ACTION, function () {
            wp_safe_redirect(wp_login_url(wp_get_referer() ?: home_url('/')));
            exit;
        });
        add_action('wp_ajax_' . self::STATUS, function () {
            nocache_headers();
            header('Content-Type: text/plain; charset=utf-8');
            wp_die((string) Store::last_settled(get_current_user_id()));
        });
        add_filter('mycred_all_references', function ($references) {
            $references[Rewards::REFERENCE] = __('Vote on a toplist', 'acore-vote-rewards');
            return $references;
        });
    }

    /** The player pressed "Vote": create the one-time code and send them to the toplist. */
    public static function go(): void
    {
        $slug = sanitize_key(wp_unslash($_POST['site'] ?? ''));
        check_admin_referer(self::ACTION . $slug);
        $userId = get_current_user_id();
        $back = wp_get_referer() ?: home_url('/');
        if (!isset(Sites::active()[$slug]) || !Characters::meets_level($userId) || Rewards::next_vote($userId, $slug) > time()) {
            wp_safe_redirect($back);
            exit;
        }
        $token = Store::create_token($userId, $slug);
        if ($token === '') {
            wp_die(esc_html__('The vote could not be started. Please try again.', 'acore-vote-rewards'), '', ['back_link' => true]);
        }
        nocache_headers();
        header('Referrer-Policy: origin');
        wp_redirect(Sites::vote_url($slug, $token)); // The toplist is usually another site, so not wp_safe_redirect()
        exit;
    }

    public static function render(): string
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // Every player sees their own waiting times
        }
        $base = plugins_url('assets/', PLUGIN_FILE);
        wp_enqueue_style('acore-vote-rewards', $base . 'vote.css', [], VERSION);
        if (Settings::theme_url()) {
            wp_enqueue_style('acore-vote-rewards-theme', Settings::theme_url(), ['acore-vote-rewards'], VERSION);
        }
        wp_enqueue_script('acore-vote-rewards', $base . 'vote.js', [], VERSION, true);

        $server = Settings::server_name();
        $userId = get_current_user_id();
        $sites = Sites::active();
        $history = $userId ? Store::history($userId, 10) : [];
        $allowed = $userId ? Characters::meets_level($userId) : null;
        ob_start();
        ?>
        <div class="avr avr-theme-<?php echo esc_attr(Settings::get('theme')); ?>"<?php if ($userId) : ?>
            data-status="<?php echo esc_url(admin_url('admin-ajax.php?action=' . self::STATUS)); ?>"
            data-last="<?php echo esc_attr(Store::last_settled($userId)); ?>"
            data-news="<?php echo esc_attr($history ? self::sentence($history[0]) : ''); ?>"<?php endif; ?>>
            <p class="avr-intro"><?php
                printf(
                    $server === ''
                        ? esc_html__('Help more players find the server: vote for it on these toplists and get %1$s per vote, every %2$d hours on each one.', 'acore-vote-rewards')
                        : esc_html__('Help more players find %3$s: vote for it on these toplists and get %1$s per vote, every %2$d hours on each one.', 'acore-vote-rewards'),
                    '<strong>' . esc_html(self::points(Rewards::points_per_vote())) . '</strong>',
                    (int) Settings::get('cooldown_hours'), esc_html($server)
                );
            ?></p>
            <p class="avr-toast" role="status" hidden></p>
            <?php
            if (!$sites) {
                echo '<p>' . esc_html__('There are no toplists to vote on right now.', 'acore-vote-rewards') . '</p>';
            } else {
                if ($userId) {
                    self::panel($userId, $sites);
                    self::requirement($userId, $allowed);
                } else {
                    self::login();
                }
                $demo = $userId ? array_intersect_key($sites, Sites::ready('demo')) : [];
                if ($demo) {
                    echo '<p class="avr-box avr-warning">' . esc_html(sprintf(
                        __('In demo mode: %s. The real toplists are not contacted.', 'acore-vote-rewards'), implode(', ', array_column($demo, 'name'))
                    )) . '</p>';
                }
                self::cards($userId, $sites, (bool) $allowed);
            }
            if ($userId && $sites) : ?>
                <h3 class="avr-title"><?php esc_html_e('Your latest votes', 'acore-vote-rewards'); ?></h3>
                <?php self::history_table($history, false); ?>
            <?php endif;
            self::help(); ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    private static function login(): void
    {
        ?>
        <div class="avr-box avr-login">
            <p><?php esc_html_e('Log in with your game account to vote and get the points.', 'acore-vote-rewards'); ?></p>
            <a class="avr-button" href="<?php echo esc_url(wp_login_url(get_permalink() ?: home_url('/'))); ?>"><?php
                esc_html_e('Log in to vote', 'acore-vote-rewards'); ?></a>
        </div>
        <?php
    }

    /** Balance, what was earned this month and how many toplists are ready. */
    private static function panel(int $userId, array $sites): void
    {
        $limit = Settings::get('monthly_limit');
        $left = Rewards::left_this_month($userId);
        $ready = count(array_filter(array_keys($sites), function ($slug) use ($userId) {
            return Rewards::next_vote($userId, $slug) <= time();
        }));
        ?>
        <dl class="avr-box avr-panel">
            <div>
                <dt><?php esc_html_e('Your balance', 'acore-vote-rewards'); ?></dt>
                <dd><?php echo esc_html(self::balance($userId)); ?></dd>
            </div>
            <div>
                <dt><?php esc_html_e('Earned by voting this month', 'acore-vote-rewards'); ?></dt>
                <dd><?php printf(
                    esc_html__('%1$s of %2$s', 'acore-vote-rewards'),
                    esc_html(number_format_i18n($limit - $left)), esc_html(number_format_i18n($limit))
                ); ?></dd>
                <?php self::bar(($limit - $left) / $limit); ?>
            </div>
            <div>
                <dt><?php esc_html_e('Toplists ready', 'acore-vote-rewards'); ?></dt>
                <dd><?php printf(esc_html__('%1$s of %2$s', 'acore-vote-rewards'), (int) $ready, count($sites)); ?></dd>
            </div>
        </dl>
        <?php if ($left < 1) : ?>
            <p class="avr-box avr-warning"><?php printf(
                esc_html__('You have reached this month\'s limit. Your votes still help the server, and they will give points again on %s.', 'acore-vote-rewards'),
                esc_html(wp_date(get_option('date_format'), (new \DateTimeImmutable('first day of next month 00:00', wp_timezone()))->getTimestamp()))
            ); ?></p>
        <?php endif;
    }

    private static function requirement(int $userId, ?bool $allowed): void
    {
        $needed = Settings::get('min_level');
        if (!$needed) {
            return;
        }
        if ($allowed === null) {
            echo '<p class="avr-box avr-warning">' . esc_html__('Your characters can\'t be checked right now, so voting is paused. Please try again in a few minutes.', 'acore-vote-rewards') . '</p>';
            return;
        }
        $highest = Characters::highest($userId);
        if ($allowed) {
            echo '<p class="avr-met">' . esc_html(sprintf(
                __('You can vote: %1$s is level %2$d (level %3$d needed).', 'acore-vote-rewards'), $highest['name'], $highest['level'], $needed
            )) . '</p>';
            return;
        }
        ?>
        <div class="avr-box avr-warning">
            <p><strong><?php printf(esc_html__('You need a character of level %d to vote.', 'acore-vote-rewards'), (int) $needed); ?></strong>
                <?php echo esc_html($highest['level']
                    ? sprintf(__('Your highest one is %1$s, level %2$d.', 'acore-vote-rewards'), $highest['name'], $highest['level'])
                    : __('This account has no characters yet.', 'acore-vote-rewards')); ?></p>
            <?php self::bar($highest['level'] / $needed); ?>
        </div>
        <?php
    }

    private static function cards(int $userId, array $sites, bool $allowed): void
    {
        ?>
        <ul class="avr-sites" style="--avr-columns:<?php echo (int) min(5, count($sites)); ?>">
            <?php foreach ($sites as $slug => $site) :
                $next = $userId ? Rewards::next_vote($userId, $slug) : 0;
                $wait = max(0, $next - time());
                $waiting = !$wait && $userId && Store::is_waiting($userId, $slug);
                $logo = Sites::logo($slug);
                $state = $wait ? 'done' : ($waiting ? 'waiting' : 'ready');
                ?>
                <li class="avr-site avr-site--<?php echo esc_attr($userId && !$allowed ? 'locked' : $state); ?>">
                    <?php if ($logo) : ?>
                        <img class="avr-logo" src="<?php echo esc_url($logo); ?>" alt="" referrerpolicy="no-referrer">
                    <?php endif; ?>
                    <h4 class="avr-name"><?php echo esc_html($site['name']); ?></h4>
                    <?php if ($userId) : ?>
                        <form method="post" target="_blank" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                            <input type="hidden" name="site" value="<?php echo esc_attr($slug); ?>">
                            <?php wp_nonce_field(self::ACTION . $slug, '_wpnonce', true); ?>
                            <button type="submit" class="avr-button" <?php disabled($wait > 0 || !$allowed); ?>
                                aria-label="<?php echo esc_attr(__('Vote', 'acore-vote-rewards') . ': ' . $site['name']); ?>"><?php
                                echo $wait ? esc_html__('Voted', 'acore-vote-rewards') : esc_html__('Vote', 'acore-vote-rewards'); ?></button>
                        </form>
                        <?php if ($allowed) : ?>
                            <p class="avr-state" data-wait="<?php echo esc_attr($wait); ?>"
                                data-text="<?php esc_attr_e('Again in %s', 'acore-vote-rewards'); ?>"
                                data-waiting="<?php esc_attr_e('Waiting for the toplist…', 'acore-vote-rewards'); ?>"><?php
                                if ($wait) {
                                    echo esc_html(sprintf(__('Again in %s', 'acore-vote-rewards'), human_time_diff(time(), $next)));
                                } elseif ($waiting) {
                                    esc_html_e('Waiting for the toplist…', 'acore-vote-rewards');
                                } else {
                                    esc_html_e('Ready', 'acore-vote-rewards');
                                } ?></p>
                            <?php if ($wait) {
                                self::bar(1 - $wait / Rewards::cooldown());
                            } ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
        $votes = Store::votes_since(Rewards::month_start());
        if ($votes) {
            echo '<p class="avr-community">' . esc_html(sprintf(
                _n('The community has voted %s time this month.', 'The community has voted %s times this month.', $votes, 'acore-vote-rewards'),
                number_format_i18n($votes)
            )) . '</p>';
        }
    }

    private static function help(): void
    {
        $level = Settings::get('min_level');
        ?>
        <details class="avr-help">
            <summary><?php esc_html_e('How does it work?', 'acore-vote-rewards'); ?></summary>
            <ol>
                <?php if ($level) : ?><li><?php printf(esc_html__('You need at least one character of level %d on your account.', 'acore-vote-rewards'), (int) $level); ?></li><?php endif; ?>
                <li><?php esc_html_e('Press "Vote". The toplist opens in a new tab: finish the vote there.', 'acore-vote-rewards'); ?></li>
                <li><?php esc_html_e('The points arrive on their own when the toplist confirms your vote. It can take up to ten minutes.', 'acore-vote-rewards'); ?></li>
                <li><?php esc_html_e('Toplists count one vote per connection, so two accounts at home can\'t both get the points for the same toplist.', 'acore-vote-rewards'); ?></li>
            </ol>
        </details>
        <?php
    }

    /** Decorative: the figures are always written next to it. */
    private static function bar(float $share): void
    {
        printf('<span class="avr-bar" aria-hidden="true"><span style="width:%s%%"></span></span>', esc_attr((string) round(100 * min(1, max(0, $share)), 1)));
    }

    public static function result(object $vote): string
    {
        $results = [
            'low_level'    => __('No points: no character of the level needed', 'acore-vote-rewards'),
            'too_soon'     => __('No points: too soon', 'acore-vote-rewards'),
            'month_limit'  => __('No points: monthly limit reached', 'acore-vote-rewards'),
            'ip_limit'     => __('No points: another account already voted from this connection', 'acore-vote-rewards'),
            'not_eligible' => __('No points: this account can\'t earn them yet', 'acore-vote-rewards'),
            'expired'      => __('No points: the vote link had expired', 'acore-vote-rewards'),
        ];
        return $vote->status === 'rewarded' ? '+' . self::points((int) $vote->points) : ($results[$vote->status] ?? $vote->status);
    }

    /** "TopG: +16 Points", for the notice after a vote. */
    private static function sentence(object $vote): string
    {
        return (Sites::get($vote->site)['name'] ?? $vote->site) . ': ' . self::result($vote);
    }

    public static function history_table(array $votes, bool $withUser): void
    {
        if (!$votes) {
            echo '<p>' . esc_html__('No votes yet.', 'acore-vote-rewards') . '</p>';
            return;
        }
        $format = get_option('date_format') . ' ' . get_option('time_format');
        ?>
        <div class="avr-scroll">
            <table class="avr-history widefat striped">
                <thead><tr>
                    <th scope="col"><?php esc_html_e('Date', 'acore-vote-rewards'); ?></th>
                    <?php if ($withUser) : ?><th scope="col"><?php esc_html_e('Account', 'acore-vote-rewards'); ?></th><?php endif; ?>
                    <th scope="col"><?php esc_html_e('Toplist', 'acore-vote-rewards'); ?></th>
                    <th scope="col"><?php esc_html_e('Result', 'acore-vote-rewards'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($votes as $vote) :
                    $user = $withUser ? get_userdata((int) $vote->user_id) : null; ?>
                    <tr>
                        <td><?php echo esc_html(wp_date($format, (int) $vote->voted_at)); ?></td>
                        <?php if ($withUser) : ?><td><?php echo esc_html($user ? $user->user_login : '#' . $vote->user_id); ?></td><?php endif; ?>
                        <td><?php echo esc_html(Sites::get($vote->site)['name'] ?? $vote->site); ?></td>
                        <td class="avr-<?php echo $vote->status === 'rewarded' ? 'yes' : 'no'; ?>"><?php echo esc_html(self::result($vote)); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    private static function point_name(int $amount): string
    {
        if (!function_exists('mycred')) {
            return __('points', 'acore-vote-rewards');
        }
        $type = mycred(Settings::get('point_type'));
        return $amount === 1 ? $type->singular() : $type->plural();
    }

    /** "16 Points", with the name set in myCred. */
    public static function points(int $amount): string
    {
        return number_format_i18n($amount) . ' ' . self::point_name($amount);
    }

    private static function balance(int $userId): string
    {
        return Rewards::available() ? self::points((int) mycred_get_users_balance($userId, Settings::get('point_type'))) : '-';
    }
}
