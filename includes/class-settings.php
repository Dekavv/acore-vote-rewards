<?php

namespace ACoreVoteRewards;

defined('ABSPATH') || exit;

class Settings
{
    const OPTION = 'acore_vote_rewards';
    const PAGE = 'acore-vote-rewards';
    const TEST = 'acore_vote_rewards_test';
    const MODES = ['off', 'demo', 'live'];

    /** name => [default, minimum, maximum] */
    const NUMBERS = [
        'min_level'       => [60, 0, 80],
        'monthly_limit'   => [5000, 1, 1000000],
        'points_per_vote' => [0, 0, 100000], // 0 = worked out from the monthly limit
        'cooldown_hours'  => [12, 1, 168],
        'accounts_per_ip' => [1, 0, 100],
        'retention_days'  => [60, 32, 365], // At least a whole month, or the monthly limit can't be counted
    ];

    /** Looks of the vote page: slug => name of the server it was made for. Each one but the default has its file in assets/themes. */
    const THEMES = ['modern' => '', 'chromiecraft' => 'ChromieCraft'];

    private static function all(): array
    {
        $all = get_option(self::OPTION, []);
        return is_array($all) ? $all : [];
    }

    /** @return int|string */
    public static function get(string $name)
    {
        $all = self::all();
        if (isset(self::NUMBERS[$name])) {
            return (int) ($all[$name] ?? self::NUMBERS[$name][0]);
        }
        if ($name === 'cloudflare') {
            return (int) ($all[$name] ?? 0);
        }
        if ($name === 'point_type') {
            return (string) ($all[$name] ?? 'mycred_default');
        }
        if ($name === 'theme') {
            return isset(self::THEMES[$all[$name] ?? '']) ? $all[$name] : 'modern';
        }
        if ($name === 'server_name') {
            return (string) ($all[$name] ?? '');
        }
        return '';
    }

    /** What players read as the name of the server. Empty = the page just says "the server". */
    public static function server_name(): string
    {
        return self::get('server_name') ?: self::THEMES[self::get('theme')];
    }

    /** Address of the stylesheet of the chosen look, empty for the default one. */
    public static function theme_url(): string
    {
        $theme = self::get('theme');
        return $theme === 'modern' ? '' : plugins_url("assets/themes/$theme.css", PLUGIN_FILE);
    }

    public static function site(string $slug): array
    {
        $site = Sites::get($slug) ?: [];
        $conf = array_merge(
            ['mode' => 'demo', 'server' => '', 'url' => '', 'secret' => '', 'ips' => $site['ips'] ?? '', 'key' => '', 'image' => ''],
            self::all()['sites'][$slug] ?? []
        );
        $conf['url'] = $conf['url'] ?: ($site['url'] ?? '');
        return $conf;
    }

    /** Every toplist gets its own random key, which is part of the address it has to call. */
    public static function ensure_keys(): void
    {
        $all = self::all();
        $changed = false;
        foreach (array_keys(Sites::all()) as $slug) {
            if (empty($all['sites'][$slug]['key'])) {
                $all['sites'][$slug]['key'] = bin2hex(random_bytes(16));
                $changed = true;
            }
        }
        if ($changed) {
            update_option(self::OPTION, $all);
        }
    }

    public static function register(): void
    {
        add_action('admin_menu', function () {
            add_options_page(
                __('Vote Rewards', 'acore-vote-rewards'), __('Vote Rewards', 'acore-vote-rewards'),
                'manage_options', self::PAGE, [self::class, 'render']
            );
        });
        add_action('admin_init', function () {
            self::ensure_keys();
            add_action('admin_post_' . self::TEST, [self::class, 'test']);
            register_setting(self::PAGE, self::OPTION, ['sanitize_callback' => [self::class, 'sanitize']]);
        });
    }

    public static function sanitize($input): array
    {
        $input = is_array($input) ? $input : [];
        $old = self::all();
        $clean = [];
        foreach (self::NUMBERS as $name => [$default, $min, $max]) {
            $clean[$name] = min($max, max($min, (int) ($input[$name] ?? $old[$name] ?? $default)));
        }
        $clean['cloudflare'] = empty($input['cloudflare']) ? 0 : 1;
        $clean['point_type'] = sanitize_key($input['point_type'] ?? self::get('point_type'));
        $clean['theme'] = isset(self::THEMES[$input['theme'] ?? '']) ? $input['theme'] : self::get('theme');
        $clean['server_name'] = sanitize_text_field((string) ($input['server_name'] ?? self::get('server_name')));

        foreach (array_keys(Sites::all()) as $slug) {
            $site = (array) ($input['sites'][$slug] ?? []);
            $before = self::site($slug);
            $ips = preg_split('/[\s,]+/', (string) ($site['ips'] ?? $before['ips']), -1, PREG_SPLIT_NO_EMPTY);
            $url = self::clean_url((string) ($site['url'] ?? $before['url']));
            $clean['sites'][$slug] = [
                'mode'    => in_array($site['mode'] ?? '', self::MODES, true) ? $site['mode'] : $before['mode'],
                'server'  => trim(sanitize_text_field((string) ($site['server'] ?? $before['server'])), " \t/"),
                'url'     => $url === Sites::get($slug)['url'] ? '' : $url, // Empty = the usual one
                'secret'  => trim((string) ($site['secret'] ?? $before['secret'])),
                'ips'     => implode(' ', array_filter($ips, [self::class, 'is_range'])),
                'key'     => $before['key'],
                'image'   => esc_url_raw((string) ($site['image'] ?? $before['image']), ['https', 'http']),
            ];
        }
        return $clean;
    }

    /** esc_url_raw() drops the braces, so they are put back afterwards. */
    private static function clean_url(string $url): string
    {
        $marks = ['{token}' => '__TOKEN__', '{server}' => '__SERVER__'];
        return strtr(esc_url_raw(strtr(trim($url), $marks), ['https', 'http']), array_flip($marks));
    }

    private static function is_range(string $range): bool
    {
        [$ip, $bits] = array_pad(explode('/', $range, 2), 2, '0');
        return (bool) filter_var($ip, FILTER_VALIDATE_IP) && ctype_digit($bits) && (int) $bits <= 128;
    }

    /** The administrator pressed "Check this address". */
    public static function test(): void
    {
        $slug = sanitize_key(wp_unslash($_GET['site'] ?? ''));
        check_admin_referer(self::TEST . $slug);
        if (!current_user_can('manage_options') || !Sites::get($slug)) {
            wp_die(esc_html__('You are not allowed to do this.', 'acore-vote-rewards'), '', ['response' => 403]);
        }
        set_transient(self::TEST . get_current_user_id(), ['site' => $slug, 'problem' => Callback::test_address($slug)], MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE . '#avr-' . $slug));
        exit;
    }

    public static function render(): void
    {
        wp_enqueue_style('acore-vote-rewards-admin', plugins_url('assets/admin.css', PLUGIN_FILE), [], VERSION);
        $test = get_transient(self::TEST . get_current_user_id()) ?: null;
        delete_transient(self::TEST . get_current_user_id());
        ?>
        <div class="wrap avr-admin">
            <h1><?php esc_html_e('Vote Rewards', 'acore-vote-rewards'); ?></h1>
            <?php if (!Rewards::available()) : ?>
                <div class="notice notice-error"><p><?php esc_html_e('myCred is not active, so no points can be given.', 'acore-vote-rewards'); ?></p></div>
            <?php endif; ?>
            <?php if (self::get('min_level') && !Characters::connected()) : ?>
                <div class="notice notice-error"><p><?php esc_html_e('The AzerothCore WordPress plugin is not active, so the character level can\'t be checked and nobody can vote. Activate it, or set the minimum level to 0.', 'acore-vote-rewards'); ?></p></div>
            <?php endif; ?>
            <p><?php printf(esc_html__('Put the shortcode %s on the page where players vote.', 'acore-vote-rewards'), '<code>[vote_rewards]</code>'); ?></p>
            <?php self::summary(); ?>
            <form method="post" action="options.php">
                <?php
                settings_fields(self::PAGE);
                self::look();
                self::rules();
                echo '<h2>' . esc_html__('Toplists', 'acore-vote-rewards') . '</h2><p>' . esc_html__('Demo: only administrators see it, and they vote on an imitation inside this website. The points are real. Live: all players see it and vote on the real toplist.', 'acore-vote-rewards') . '</p>';
                foreach (Sites::all() as $slug => $site) {
                    self::toplist($slug, $site, $test && $test['site'] === $slug ? $test : null);
                }
                submit_button();
                ?>
            </form>
            <h2><?php esc_html_e('Latest votes', 'acore-vote-rewards'); ?></h2>
            <?php Vote_Page::history_table(Store::history(0, 50), true); ?>
        </div>
        <?php
    }

    private static function summary(): void
    {
        $totals = Store::totals(Rewards::month_start());
        if (!$totals) {
            return;
        }
        ?>
        <h2><?php esc_html_e('This month', 'acore-vote-rewards'); ?></h2>
        <table class="widefat striped avr-summary">
            <thead><tr>
                <th scope="col"><?php esc_html_e('Toplist', 'acore-vote-rewards'); ?></th>
                <th scope="col"><?php esc_html_e('Votes with points', 'acore-vote-rewards'); ?></th>
                <th scope="col"><?php esc_html_e('Votes without points', 'acore-vote-rewards'); ?></th>
                <th scope="col"><?php esc_html_e('Accounts', 'acore-vote-rewards'); ?></th>
                <th scope="col"><?php esc_html_e('Points given', 'acore-vote-rewards'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($totals as $slug => $row) : ?>
                <tr>
                    <th scope="row"><?php echo esc_html(Sites::get($slug)['name'] ?? $slug); ?></th>
                    <?php foreach (['rewarded', 'refused', 'accounts', 'points'] as $column) : ?>
                        <td><?php echo esc_html(number_format_i18n((int) $row->$column)); ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private static function look(): void
    {
        $name = self::OPTION;
        $labels = ['modern' => __('Modern', 'acore-vote-rewards')] + self::THEMES;
        ?>
        <h2><?php esc_html_e('Look', 'acore-vote-rewards'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="avr-theme"><?php esc_html_e('Colours of the vote page', 'acore-vote-rewards'); ?></label></th>
                <td><select id="avr-theme" name="<?php echo esc_attr($name); ?>[theme]">
                    <?php foreach ($labels as $theme => $label) : ?>
                        <option value="<?php echo esc_attr($theme); ?>" <?php selected($theme, self::get('theme')); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select></td>
            </tr>
            <tr>
                <th scope="row"><label for="avr-server-name"><?php esc_html_e('Name of your server', 'acore-vote-rewards'); ?></label></th>
                <td><input type="text" class="regular-text" id="avr-server-name" name="<?php echo esc_attr($name); ?>[server_name]"
                        value="<?php echo esc_attr(self::get('server_name')); ?>" placeholder="<?php echo esc_attr(self::THEMES[self::get('theme')]); ?>">
                    <p class="description"><?php esc_html_e('Optional. Players read it at the top of the vote page.', 'acore-vote-rewards'); ?></p></td>
            </tr>
        </table>
        <?php
    }

    private static function rules(): void
    {
        $name = self::OPTION;
        $types = function_exists('mycred_get_types') ? mycred_get_types() : ['mycred_default' => 'mycred_default'];
        $labels = [
            'min_level'       => __('Character level needed to vote (0 = none)', 'acore-vote-rewards'),
            'monthly_limit'   => __('Points an account can earn per month', 'acore-vote-rewards'),
            'points_per_vote' => __('Fixed points per vote (0 = share out the monthly points)', 'acore-vote-rewards'),
            'cooldown_hours'  => __('Hours between rewarded votes on the same toplist', 'acore-vote-rewards'),
            'accounts_per_ip' => __('Accounts rewarded per IP address in that time (0 = no limit)', 'acore-vote-rewards'),
            'retention_days'  => __('Days the vote history is kept', 'acore-vote-rewards'),
        ];
        ?>
        <h2><?php esc_html_e('Rules', 'acore-vote-rewards'); ?></h2>
        <table class="form-table" role="presentation">
            <?php foreach (self::NUMBERS as $field => [$default, $min, $max]) : ?>
                <tr>
                    <th scope="row"><label for="avr-<?php echo esc_attr($field); ?>"><?php echo esc_html($labels[$field]); ?></label></th>
                    <td><input type="number" class="small-text" id="avr-<?php echo esc_attr($field); ?>"
                        name="<?php echo esc_attr("{$name}[$field]"); ?>" value="<?php echo esc_attr(self::get($field)); ?>"
                        min="<?php echo esc_attr($min); ?>" max="<?php echo esc_attr($max); ?>"></td>
                </tr>
            <?php endforeach; ?>
            <tr>
                <th scope="row"><?php esc_html_e('Points per vote', 'acore-vote-rewards'); ?></th>
                <td><strong><?php echo esc_html(number_format_i18n(Rewards::points_per_vote())); ?></strong>
                    <p class="description"><?php if (self::get('points_per_vote')) {
                        printf(
                            esc_html__('Fixed value. An account reaches the monthly limit after %d votes.', 'acore-vote-rewards'),
                            (int) ceil(self::get('monthly_limit') / Rewards::points_per_vote())
                        );
                    } else {
                        printf(
                            esc_html__('Worked out from the monthly limit: %1$d active toplists, %2$d votes on each in a 31-day month.', 'acore-vote-rewards'),
                            Rewards::toplists(), Rewards::votes_per_month()
                        );
                    } ?></p></td>
            </tr>
            <tr>
                <th scope="row"><label for="avr-type"><?php esc_html_e('Point type', 'acore-vote-rewards'); ?></label></th>
                <td><select id="avr-type" name="<?php echo esc_attr($name); ?>[point_type]">
                    <?php foreach ($types as $type => $label) : ?>
                        <option value="<?php echo esc_attr($type); ?>" <?php selected($type, self::get('point_type')); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select></td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Cloudflare', 'acore-vote-rewards'); ?></th>
                <td><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[cloudflare]" value="1" <?php checked(self::get('cloudflare')); ?>>
                    <?php esc_html_e('The site is behind Cloudflare: read the caller address from its header', 'acore-vote-rewards'); ?></label></td>
            </tr>
        </table>
        <?php
    }

    private static function toplist(string $slug, array $site, ?array $test): void
    {
        $conf = self::site($slug);
        $field = self::OPTION . "[sites][$slug]";
        $id = "avr-$slug";
        $mode = Sites::mode($slug);
        $problem = Sites::problem($slug);
        $modes = ['off' => __('Off', 'acore-vote-rewards'), 'demo' => __('Demo', 'acore-vote-rewards'), 'live' => __('Live', 'acore-vote-rewards')];
        $problems = [
            'server' => __('Write your server on this toplist.', 'acore-vote-rewards'),
            'url'    => __('The vote link needs {token} where the player name goes.', 'acore-vote-rewards'),
            'secret' => __('This toplist signs its calls: paste its secret.', 'acore-vote-rewards'),
        ];
        $class = isset($problems[$problem]) ? 'problem' : $mode;
        ?>
        <details class="avr-toplist" id="<?php echo esc_attr($id); ?>" <?php echo $test || $class === 'problem' ? 'open' : ''; ?>>
            <summary><strong><?php echo esc_html($site['name']); ?></strong>
                <span class="avr-pill avr-pill--<?php echo esc_attr($class); ?>"><?php echo esc_html($problems[$problem] ?? $modes[$mode]); ?></span></summary>
            <?php self::steps($site); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('State', 'acore-vote-rewards'); ?></th>
                    <td><fieldset><legend class="screen-reader-text"><?php esc_html_e('State', 'acore-vote-rewards'); ?></legend>
                        <?php foreach ($modes as $value => $label) : ?>
                            <label class="avr-mode"><input type="radio" name="<?php echo esc_attr($field); ?>[mode]" value="<?php echo esc_attr($value); ?>" <?php checked($mode, $value); ?>>
                                <?php echo esc_html($label); ?></label>
                        <?php endforeach; ?></fieldset></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Postback address', 'acore-vote-rewards'); ?></th>
                    <td><code class="avr-address"><?php echo esc_html(Sites::callback_url($slug)); ?></code>
                        <p class="description"><?php esc_html_e('It is the same in demo and live. Keep it private.', 'acore-vote-rewards'); ?></p>
                        <?php if (wp_parse_url(home_url(), PHP_URL_SCHEME) !== 'https' || wp_parse_url(home_url(), PHP_URL_PORT)) : ?>
                            <p class="avr-bad"><?php esc_html_e('Real toplists can\'t call this address: it has to be public, with https and without a port.', 'acore-vote-rewards'); ?></p>
                        <?php endif; ?>
                        <?php if ($problem === '') : ?>
                            <p><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=' . self::TEST . '&site=' . $slug), self::TEST . $slug)); ?>"><?php
                                esc_html_e('Check this address', 'acore-vote-rewards'); ?></a></p>
                        <?php endif; ?>
                        <?php if ($test) : ?>
                            <p class="avr-<?php echo $test['problem'] === '' ? 'good' : 'bad'; ?>" role="status"><?php
                                echo esc_html($test['problem'] === '' ? __('The address answers correctly from this server.', 'acore-vote-rewards') : $test['problem']); ?></p>
                        <?php endif; ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="<?php echo esc_attr($id); ?>-server"><?php esc_html_e('Your server on this toplist', 'acore-vote-rewards'); ?></label></th>
                    <td><input type="text" class="regular-text code" id="<?php echo esc_attr($id); ?>-server" name="<?php echo esc_attr($field); ?>[server]" value="<?php echo esc_attr($conf['server']); ?>"
                            placeholder="<?php echo esc_attr($site['example'] ?? ''); ?>">
                        <p class="description"><?php printf(
                            esc_html__('Players will vote at %s', 'acore-vote-rewards'),
                            '<code class="avr-address">' . esc_html($conf['server'] === '' ? $conf['url'] : Sites::real_url($slug, '{token}')) . '</code>'
                        ); ?></p></td>
                </tr>
                <?php if (!empty($site['secret'])) : ?>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($id); ?>-secret"><?php esc_html_e('Toplist secret', 'acore-vote-rewards'); ?></label></th>
                        <td><input type="password" autocomplete="new-password" class="regular-text" id="<?php echo esc_attr($id); ?>-secret"
                            name="<?php echo esc_attr($field); ?>[secret]" value="<?php echo esc_attr($conf['secret']); ?>"></td>
                    </tr>
                <?php endif; ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Last call received', 'acore-vote-rewards'); ?></th>
                    <td><?php echo esc_html(self::last_call($slug)); ?></td>
                </tr>
            </table>
            <details class="avr-advanced">
                <summary><?php esc_html_e('Advanced', 'acore-vote-rewards'); ?></summary>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($id); ?>-url"><?php esc_html_e('Vote link', 'acore-vote-rewards'); ?></label></th>
                        <td><input type="text" class="large-text code" id="<?php echo esc_attr($id); ?>-url" name="<?php echo esc_attr($field); ?>[url]" value="<?php echo esc_attr($conf['url']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($id); ?>-ips"><?php esc_html_e('Accept calls only from', 'acore-vote-rewards'); ?></label></th>
                        <td><input type="text" class="regular-text code" id="<?php echo esc_attr($id); ?>-ips" name="<?php echo esc_attr($field); ?>[ips]" value="<?php echo esc_attr($conf['ips']); ?>">
                            <p class="description"><?php esc_html_e('IP addresses or ranges. Empty = any address that knows the key.', 'acore-vote-rewards'); ?></p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($id); ?>-image"><?php esc_html_e('Another logo (address, optional)', 'acore-vote-rewards'); ?></label></th>
                        <td><input type="url" class="large-text code" id="<?php echo esc_attr($id); ?>-image" name="<?php echo esc_attr($field); ?>[image]" value="<?php echo esc_attr($conf['image']); ?>" placeholder="https://"></td>
                    </tr>
                </table>
            </details>
        </details>
        <?php
    }

    /** What the owner of the server has to do to go live. */
    private static function steps(array $site): void
    {
        if (empty($site['home']) || empty($site['field'])) {
            return;
        }
        ?>
        <ol class="avr-steps">
            <li><?php printf(
                esc_html__('Add the server on %s, with the account of its owner.', 'acore-vote-rewards'),
                '<a href="' . esc_url($site['home']) . '" target="_blank" rel="noopener noreferrer">' . esc_html($site['name']) . '</a>'
            ); ?></li>
            <li><?php printf(esc_html__('Paste the postback address there, in %s.', 'acore-vote-rewards'), '<strong>' . esc_html($site['field']) . '</strong>'); ?>
                <?php if (!empty($site['guide'])) : ?>
                    <a href="<?php echo esc_url($site['guide']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Official guide', 'acore-vote-rewards'); ?></a>
                <?php endif; ?></li>
            <li><?php esc_html_e('Fill in the data below, choose Live and save.', 'acore-vote-rewards'); ?></li>
            <li><?php esc_html_e('Vote once and look at "Last call received".', 'acore-vote-rewards'); ?></li>
        </ol>
        <?php
    }

    private static function last_call(string $slug): string
    {
        $call = Callback::last_call($slug);
        if (!$call) {
            return __('None yet. Calls with a wrong key are not shown.', 'acore-vote-rewards');
        }
        return sprintf(
            /* translators: 1: time ago, 2: IP address, 3: what happened */
            __('%1$s ago, from %2$s: %3$s', 'acore-vote-rewards'),
            human_time_diff($call['time']), $call['ip'], Callback::explain($call['result'])
        );
    }
}
