<?php

defined('ABSPATH') || exit;

/**
 * Client profile on the website ("Мој профил"), like the account on Booking.com:
 * sign up (also with one tick in the booking form), confirm the e-mail, log in;
 * my bookings (from SeeInside – details, documents, payments and messages open in the booking's own page),
 * visa applications, offers sent by the agency, wish list (heart on every card), my data, password.
 * The bookings of an e-mail are shown only after the client confirmed that e-mail.
 */
class STA_Account
{
    public static function init(): void
    {
        add_action('init', fn () => add_shortcode('sta_account', [self::class, 'shortcode']));
        add_action('admin_init', [self::class, 'ensure_page']);
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('template_redirect', [self::class, 'verify_link'], 1);
        add_action('template_redirect', [self::class, 'no_cache'], 3);
        add_action('wp_enqueue_scripts', [self::class, 'assets'], 20);
        add_action('wp_footer', [self::class, 'header_icon'], 2);
        // clients never see the dashboard or the admin bar
        add_filter('show_admin_bar', fn ($show) => $show && current_user_can('edit_posts'));
        add_action('admin_init', function () {
            if (is_user_logged_in() && ! current_user_can('edit_posts') && ! wp_doing_ajax() && ! (defined('REST_REQUEST') && REST_REQUEST)) {
                wp_safe_redirect(self::url());
                exit;
            }
        }, 1);
        add_filter('login_redirect', fn ($to, $req, $user) => $user instanceof WP_User && ! $user->has_cap('edit_posts') ? self::url() : $to, 10, 3);
    }

    /* ------------------------------------------------------------------ page */

    public static function page_id(): int
    {
        $id = (int) get_option('sta_account_page', 0);

        return $id && get_post_status($id) === 'publish' ? $id : 0;
    }

    public static function url(string $tab = ''): string
    {
        $id = self::page_id();
        $base = $id ? (string) get_permalink($id) : home_url('/moj-profil/');

        return $tab !== '' ? add_query_arg('tab', $tab, $base) : $base;
    }

    /** The page "Мој профил" with [sta_account] (made once) */
    public static function ensure_page(): void
    {
        if (self::page_id() || ! current_user_can('manage_options')) {
            return;
        }
        $found = get_posts(['post_type' => 'page', 'post_status' => 'publish', 's' => '[sta_account', 'numberposts' => 1, 'fields' => 'ids']);
        $id = $found ? (int) $found[0] : (int) wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Мој профил', 'post_name' => 'moj-profil', 'post_content' => '[sta_account]']);
        if ($id) {
            update_option('sta_account_page', $id);
        }
    }

    /** The profile page and the logged-in parts are never cached (LiteSpeed etc.) */
    public static function no_cache(): void
    {
        if (self::page_id() && is_page(self::page_id())) {
            do_action('litespeed_control_set_nocache', 'client profile');
            nocache_headers();
        }
    }

    public static function assets(): void
    {
        wp_enqueue_script('sta-account', STA_URL.'assets/js/account.js', ['sta'], STA_VERSION, ['strategy' => 'defer', 'in_footer' => true]);
        $u = wp_get_current_user();
        $wish = $u->ID ? array_map('intval', (array) get_user_meta($u->ID, 'sta_wishlist', true)) : [];
        wp_localize_script('sta-account', 'STA_ACC', [
            'rest' => esc_url_raw(rest_url('seeinside-travel/v1/account/')),
            'nonce' => $u->ID ? wp_create_nonce('wp_rest') : '',
            'logged' => (bool) $u->ID,
            'url' => self::url(),
            'wish' => array_values(array_filter($wish)),
            'single' => is_singular(array_values(STA_Schema::TYPES)) ? (int) get_queried_object_id() : 0,
            'wishOn' => (get_option('sta_settings', [])['acc_wish'] ?? '1') === '1',
            'me' => $u->ID ? ['name' => $u->display_name, 'email' => $u->user_email, 'phone' => (string) get_user_meta($u->ID, 'sta_phone', true)] : null,
            'i18n' => [
                'saved' => __('Saved to your wish list', 'seeinside-travel'),
                'removed' => __('Removed from your wish list', 'seeinside-travel'),
                'loginWish' => __('Log in to keep your wish list on every device', 'seeinside-travel'),
                'error' => __('Something went wrong. Please try again.', 'seeinside-travel'),
                'accCreated' => __('Your profile was created – confirm it with the link we sent to your e-mail.', 'seeinside-travel'),
                'accExists' => __('You already have a profile with this e-mail – log in to see the booking.', 'seeinside-travel'),
                'loading' => __('Loading…', 'seeinside-travel'),
                'noBookings' => __('No bookings yet.', 'seeinside-travel'),
                'upcoming' => __('Upcoming', 'seeinside-travel'),
                'past' => __('Past', 'seeinside-travel'),
                'details' => __('Details, documents & payment', 'seeinside-travel'),
                'paid' => __('Paid', 'seeinside-travel'),
                'total' => __('Total', 'seeinside-travel'),
                'left' => __('To pay', 'seeinside-travel'),
                'adults' => __('adults', 'seeinside-travel'),
                'children' => __('children', 'seeinside-travel'),
                'visas' => __('Visa applications', 'seeinside-travel'),
                'reference' => __('Reference', 'seeinside-travel'),
                'unreachable' => __('The bookings cannot be loaded right now. Please try again later.', 'seeinside-travel'),
                'confirmDelete' => __('Delete your profile? Your bookings stay with the agency.', 'seeinside-travel'),
            ],
        ]);
    }

    /* ------------------------------------------------------------------ header icon */

    public static function header_icon(): void
    {
        if (is_admin() || isset($_GET['elementor-preview']) || (get_option('sta_settings', [])['acc_header'] ?? '1') !== '1') {   // phpcs:ignore
            return;
        }
        $u = wp_get_current_user();
        $label = $u->ID ? __('My profile', 'seeinside-travel') : __('Log in', 'seeinside-travel');
        $ini = $u->ID ? mb_strtoupper(mb_substr(trim($u->display_name ?: $u->user_email), 0, 1)) : '';
        echo '<template data-sta-acc-icon><a class="sta-qs-open is-icon sta-acc-open'.($u->ID ? ' is-in' : '').'" href="'.esc_url(self::url()).'" aria-label="'.esc_attr($label).'" title="'.esc_attr($label).'">'
            .($ini !== '' ? '<span class="sta-acc-ini">'.esc_html($ini).'</span>' : sta_icon('user')).'</a></template>';   // phpcs:ignore
    }

    /* ------------------------------------------------------------------ token for SeeInside (bookings of a verified e-mail) */

    public static function verified(?WP_User $u = null): bool
    {
        $u = $u ?: wp_get_current_user();

        return $u && $u->ID && (get_user_meta($u->ID, 'sta_verified', true) === '1' || $u->has_cap('edit_posts'));
    }

    /** base64url({"e":email,"x":expires}).hmac – the app checks it with the same secret as the sync */
    public static function token(string $email, int $ttl = 7200): string
    {
        $payload = rtrim(strtr(base64_encode((string) wp_json_encode(['e' => strtolower(trim($email)), 'x' => time() + $ttl])), '+/', '-_'), '=');

        return $payload.'.'.hash_hmac('sha256', $payload, (string) sta_setting('webhook_secret'));
    }

    /* ------------------------------------------------------------------ REST */

    public static function routes(): void
    {
        $ns = 'seeinside-travel/v1';
        $open = '__return_true';
        $logged = fn () => is_user_logged_in();
        register_rest_route($ns, '/account/login', ['methods' => 'POST', 'callback' => [self::class, 'r_login'], 'permission_callback' => $open]);
        register_rest_route($ns, '/account/register', ['methods' => 'POST', 'callback' => [self::class, 'r_register'], 'permission_callback' => $open]);
        register_rest_route($ns, '/account/from-booking', ['methods' => 'POST', 'callback' => [self::class, 'r_from_booking'], 'permission_callback' => $open]);
        register_rest_route($ns, '/account/logout', ['methods' => 'POST', 'callback' => [self::class, 'r_logout'], 'permission_callback' => $logged]);
        register_rest_route($ns, '/account/resend', ['methods' => 'POST', 'callback' => [self::class, 'r_resend'], 'permission_callback' => $logged]);
        register_rest_route($ns, '/account/profile', ['methods' => 'POST', 'callback' => [self::class, 'r_profile'], 'permission_callback' => $logged]);
        register_rest_route($ns, '/account/delete', ['methods' => 'POST', 'callback' => [self::class, 'r_delete'], 'permission_callback' => $logged]);
        register_rest_route($ns, '/account/wish', ['methods' => 'POST', 'callback' => [self::class, 'r_wish'], 'permission_callback' => $logged]);
        register_rest_route($ns, '/account/bookings', ['methods' => 'GET', 'callback' => [self::class, 'r_bookings'], 'permission_callback' => $logged]);
    }

    /** A few tries per minute from one address (login / sign up) */
    protected static function throttle(string $what, int $max = 8): bool
    {
        $k = 'sta_acc_'.$what.'_'.md5((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $n = (int) get_transient($k);
        if ($n >= $max) {
            return false;
        }
        set_transient($k, $n + 1, MINUTE_IN_SECONDS * 5);

        return true;
    }

    protected static function err(string $msg, int $code = 422): WP_REST_Response
    {
        return new WP_REST_Response(['ok' => false, 'message' => $msg], $code);
    }

    public static function r_login(WP_REST_Request $r): WP_REST_Response
    {
        if (! self::throttle('login')) {
            return self::err(__('Too many tries. Wait a few minutes.', 'seeinside-travel'), 429);
        }
        $email = sanitize_email((string) $r->get_param('email'));
        $user = $email ? get_user_by('email', $email) : null;
        $res = wp_signon(['user_login' => $user ? $user->user_login : $email, 'user_password' => (string) $r->get_param('password'), 'remember' => true], is_ssl());
        if (is_wp_error($res)) {
            return self::err(__('Wrong e-mail or password.', 'seeinside-travel'), 401);
        }
        wp_set_current_user($res->ID);
        self::merge_wish($res->ID, (array) $r->get_param('wish'));

        return new WP_REST_Response(['ok' => true, 'url' => $res->has_cap('edit_posts') && ! $r->get_param('stay') ? admin_url() : self::url()], 200);
    }

    public static function r_register(WP_REST_Request $r): WP_REST_Response
    {
        if (sta_honeypot_filled($r) || ! self::throttle('register', 5)) {
            return self::err(__('Too many tries. Wait a few minutes.', 'seeinside-travel'), 429);
        }
        if (! get_option('users_can_register') && (get_option('sta_settings', [])['acc_register'] ?? '1') !== '1') {
            return self::err(__('Signing up is turned off.', 'seeinside-travel'), 403);
        }
        $email = sanitize_email((string) $r->get_param('email'));
        $pass = (string) $r->get_param('password');
        $name = sanitize_text_field((string) $r->get_param('name'));
        if (! is_email($email)) {
            return self::err(__('Enter a valid e-mail.', 'seeinside-travel'));
        }
        if (strlen($pass) < 8) {
            return self::err(__('The password needs at least 8 characters.', 'seeinside-travel'));
        }
        if (email_exists($email)) {
            return new WP_REST_Response(['ok' => false, 'exists' => true, 'message' => __('You already have a profile with this e-mail – log in.', 'seeinside-travel')], 409);
        }
        $login = sanitize_user(strstr($email, '@', true), true) ?: 'client';
        $base = $login;
        $i = 2;
        while (username_exists($login)) {
            $login = $base.$i++;
        }
        $uid = wp_insert_user(['user_login' => $login, 'user_email' => $email, 'user_pass' => $pass, 'display_name' => $name ?: $login,
            'first_name' => trim(strtok($name, ' ') ?: ''), 'last_name' => trim((string) substr($name, strlen((string) strtok($name, ' ')))), 'role' => get_role('sta_client') ? 'sta_client' : 'subscriber']);
        if (is_wp_error($uid)) {
            return self::err($uid->get_error_message());
        }
        update_user_meta($uid, 'sta_phone', sanitize_text_field((string) $r->get_param('phone')));
        update_user_meta($uid, 'sta_verified', '0');
        self::merge_wish($uid, (array) $r->get_param('wish'));
        self::send_verify($uid);
        wp_set_current_user($uid);
        wp_set_auth_cookie($uid, true, is_ssl());
        sta_log('account: new client profile '.$email);

        return new WP_REST_Response(['ok' => true, 'url' => self::url(), 'message' => __('Your profile was created – confirm it with the link we sent to your e-mail.', 'seeinside-travel')], 201);
    }

    /**
     * "Create my profile" ticked in the booking form: the profile is made with a password of its own and the client
     * gets an e-mail with the password and a link that logs in at once (and confirms the e-mail).
     * Nobody is logged in here – only the owner of the e-mail gets in. An existing profile gets just the login link.
     */
    public static function r_from_booking(WP_REST_Request $r): WP_REST_Response
    {
        if (sta_honeypot_filled($r) || ! self::throttle('booking_acc', 5)) {
            return self::err(__('Too many tries. Wait a few minutes.', 'seeinside-travel'), 429);
        }
        $email = sanitize_email((string) $r->get_param('email'));
        $name = sanitize_text_field((string) $r->get_param('name'));
        $ref = preg_replace('/[^A-Za-z0-9\-]/', '', (string) $r->get_param('reference'));
        if (! is_email($email)) {
            return self::err(__('Enter a valid e-mail.', 'seeinside-travel'));
        }
        $user = get_user_by('email', $email);
        if ($user) {
            self::send_access($user->ID, null, $ref);

            return new WP_REST_Response(['ok' => true, 'exists' => true, 'message' => sprintf(__('You already have a profile – we sent a login link to %s. The booking is in it.', 'seeinside-travel'), $email)], 200);
        }
        $login = sanitize_user(strstr($email, '@', true), true) ?: 'client';
        $base = $login;
        $i = 2;
        while (username_exists($login)) {
            $login = $base.$i++;
        }
        $pass = wp_generate_password(10, false);
        $uid = wp_insert_user(['user_login' => $login, 'user_email' => $email, 'user_pass' => $pass, 'display_name' => $name ?: $login,
            'first_name' => trim(strtok($name, ' ') ?: ''), 'last_name' => trim((string) substr($name, strlen((string) strtok($name, ' ')))), 'role' => get_role('sta_client') ? 'sta_client' : 'subscriber']);
        if (is_wp_error($uid)) {
            return self::err($uid->get_error_message());
        }
        update_user_meta($uid, 'sta_phone', sanitize_text_field((string) $r->get_param('phone')));
        update_user_meta($uid, 'sta_verified', '0');
        self::merge_wish($uid, (array) $r->get_param('wish'));
        self::send_access($uid, $pass, $ref);
        sta_log('account: profile from booking '.$ref.' '.$email);

        return new WP_REST_Response(['ok' => true, 'message' => sprintf(__('Your profile is ready – we sent the login link and the password to %s.', 'seeinside-travel'), $email)], 201);
    }

    /** E-mail: login link (7 days, confirms the e-mail) + the password of a new profile */
    public static function send_access(int $uid, ?string $password, string $reference = ''): void
    {
        $u = get_userdata($uid);
        if (! $u) {
            return;
        }
        $token = wp_generate_password(32, false);
        update_user_meta($uid, 'sta_verify_token', wp_hash_password($token));
        update_user_meta($uid, 'sta_verify_until', time() + 7 * DAY_IN_SECONDS);
        $link = add_query_arg('sta_verify', $uid.'.'.$token, home_url('/'));
        $agency = (array) (get_option('sta_meta', [])['agency'] ?? []);
        $from = (string) ($agency['name'] ?? get_bloginfo('name'));
        $color = (string) (get_option('sta_settings', [])['color_primary'] ?? '#0e7490') ?: '#0e7490';
        $row = fn ($k, $v) => '<tr><td style="padding:6px 0;color:#64748b;width:120px">'.esc_html($k).'</td><td style="padding:6px 0;font-weight:700;color:#0f172a;font-family:Consolas,monospace">'.esc_html($v).'</td></tr>';
        $html = '<div style="background:#f1f5f9;padding:24px 12px;font-family:Arial,Helvetica,sans-serif"><div style="max-width:520px;margin:0 auto;background:#fff;border-radius:14px;padding:26px 24px;color:#334155">'
            .'<h2 style="margin:0 0 10px;color:#0f172a;font-size:20px">'.esc_html($password ? sprintf(__('Your profile is ready, %s!', 'seeinside-travel'), $u->first_name ?: $u->display_name) : sprintf(__('Hello, %s', 'seeinside-travel'), $u->first_name ?: $u->display_name)).'</h2>'
            .'<p style="margin:0 0 16px">'.esc_html(($reference ? sprintf(__('Your booking %s is in your profile.', 'seeinside-travel'), $reference).' ' : '').__('There you follow all your bookings, documents, payments, offers and your wish list.', 'seeinside-travel')).'</p>'
            .'<p style="text-align:center;margin:0 0 18px"><a href="'.esc_url($link).'" style="display:inline-block;background:'.esc_attr($color).';color:#fff;text-decoration:none;font-weight:700;padding:13px 26px;border-radius:999px">'.esc_html__('Open my profile', 'seeinside-travel').'</a></p>'
            .($password ? '<p style="margin:0 0 6px">'.esc_html__('Next time log in with:', 'seeinside-travel').'</p><table style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:14px">'.$row(__('E-mail', 'seeinside-travel'), $u->user_email).$row(__('Password', 'seeinside-travel'), $password).'</table>'
                .'<p style="margin:0 0 14px;font-size:13px">'.esc_html__('You can change the password in your profile under "My data".', 'seeinside-travel').'</p>' : '')
            .'<p style="font-size:12px;color:#94a3b8;margin:0">'.esc_html__('The button works for 7 days. Log in page:', 'seeinside-travel').' <a href="'.esc_url(self::url()).'" style="color:#94a3b8">'.esc_html(self::url()).'</a> · '.esc_html($from).'</p></div></div>';
        $headers = ['Content-Type: text/html; charset=UTF-8'];
        if (! empty($agency['email']) && is_email($agency['email'])) {
            $headers[] = 'Reply-To: '.$from.' <'.$agency['email'].'>';
        }
        wp_mail($u->user_email, $password ? sprintf(__('Your profile at %s – login details', 'seeinside-travel'), $from) : sprintf(__('Log in to your profile – %s', 'seeinside-travel'), $from), $html, $headers);
    }

    public static function r_logout(): WP_REST_Response
    {
        wp_logout();

        return new WP_REST_Response(['ok' => true, 'url' => home_url('/')], 200);
    }

    public static function r_resend(): WP_REST_Response
    {
        if (! self::throttle('resend', 3)) {
            return self::err(__('Too many tries. Wait a few minutes.', 'seeinside-travel'), 429);
        }
        self::send_verify(get_current_user_id());

        return new WP_REST_Response(['ok' => true, 'message' => __('We sent the link again – check your e-mail (and the spam folder).', 'seeinside-travel')], 200);
    }

    public static function r_profile(WP_REST_Request $r): WP_REST_Response
    {
        $u = wp_get_current_user();
        $name = sanitize_text_field((string) $r->get_param('name'));
        $data = ['ID' => $u->ID];
        if ($name !== '') {
            $data['display_name'] = $name;
            $data['first_name'] = trim(strtok($name, ' ') ?: '');
            $data['last_name'] = trim((string) substr($name, strlen((string) strtok($name, ' '))));
        }
        $new = (string) $r->get_param('new_password');
        if ($new !== '') {
            if (! wp_check_password((string) $r->get_param('password'), $u->user_pass, $u->ID)) {
                return self::err(__('The current password is not right.', 'seeinside-travel'));
            }
            if (strlen($new) < 8) {
                return self::err(__('The password needs at least 8 characters.', 'seeinside-travel'));
            }
            $data['user_pass'] = $new;
        }
        $res = wp_update_user($data);
        if (is_wp_error($res)) {
            return self::err($res->get_error_message());
        }
        if ($r->get_param('phone') !== null) {
            update_user_meta($u->ID, 'sta_phone', sanitize_text_field((string) $r->get_param('phone')));
        }
        update_user_meta($u->ID, 'sta_newsletter', $r->get_param('newsletter') ? '1' : '0');
        if ($new !== '') {   // a new password logs out other devices; this one stays logged in
            wp_set_auth_cookie($u->ID, true, is_ssl());
        }

        return new WP_REST_Response(['ok' => true, 'message' => __('Saved.', 'seeinside-travel')], 200);
    }

    public static function r_delete(WP_REST_Request $r): WP_REST_Response
    {
        $u = wp_get_current_user();
        if ($u->has_cap('edit_posts')) {
            return self::err(__('Staff profiles are deleted in WordPress.', 'seeinside-travel'), 403);
        }
        if (! wp_check_password((string) $r->get_param('password'), $u->user_pass, $u->ID)) {
            return self::err(__('The current password is not right.', 'seeinside-travel'));
        }
        require_once ABSPATH.'wp-admin/includes/user.php';
        wp_logout();
        wp_delete_user($u->ID);

        return new WP_REST_Response(['ok' => true, 'url' => home_url('/')], 200);
    }

    public static function r_wish(WP_REST_Request $r): WP_REST_Response
    {
        $uid = get_current_user_id();
        $id = (int) $r->get_param('id');
        $list = array_values(array_filter(array_map('intval', (array) get_user_meta($uid, 'sta_wishlist', true))));
        if ($r->get_param('sync')) {
            self::merge_wish($uid, (array) $r->get_param('sync'));
            $list = array_values(array_filter(array_map('intval', (array) get_user_meta($uid, 'sta_wishlist', true))));

            return new WP_REST_Response(['ok' => true, 'wish' => $list], 200);
        }
        if (! $id || ! get_post_status($id)) {
            return self::err('Unknown.');
        }
        $on = in_array($id, $list, true);
        $list = $on ? array_values(array_diff($list, [$id])) : array_merge([$id], $list);
        update_user_meta($uid, 'sta_wishlist', array_slice($list, 0, 200));

        return new WP_REST_Response(['ok' => true, 'on' => ! $on, 'wish' => $list], 200);
    }

    protected static function merge_wish(int $uid, array $ids): void
    {
        $ids = array_filter(array_map('intval', $ids), fn ($i) => $i > 0 && get_post_status($i) === 'publish');
        if (! $ids) {
            return;
        }
        $list = array_map('intval', (array) get_user_meta($uid, 'sta_wishlist', true));
        update_user_meta($uid, 'sta_wishlist', array_slice(array_values(array_unique(array_filter(array_merge($ids, $list)))), 0, 200));
    }

    /** Bookings of the verified e-mail (sites whose server reaches SeeInside; the others ask the app from the browser) */
    public static function r_bookings(): WP_REST_Response
    {
        $u = wp_get_current_user();
        if (! self::verified($u)) {
            return self::err(__('Confirm your e-mail first.', 'seeinside-travel'), 403);
        }
        [$code, $body] = STA_Api::get('client/bookings', ['t' => self::token($u->user_email)], 20);

        return new WP_REST_Response($code ? $body : ['message' => 'unreachable'], $code ?: 502);
    }

    /* ------------------------------------------------------------------ e-mail confirmation */

    public static function send_verify(int $uid): void
    {
        $u = get_userdata($uid);
        if (! $u) {
            return;
        }
        $token = wp_generate_password(32, false);
        update_user_meta($uid, 'sta_verify_token', wp_hash_password($token));
        delete_user_meta($uid, 'sta_verify_until');
        $link = add_query_arg('sta_verify', $uid.'.'.$token, home_url('/'));
        $agency = (array) (get_option('sta_meta', [])['agency'] ?? []);
        $from = (string) ($agency['name'] ?? get_bloginfo('name'));
        $color = (string) (get_option('sta_settings', [])['color_primary'] ?? '#0e7490') ?: '#0e7490';
        $html = '<div style="background:#f1f5f9;padding:24px 12px;font-family:Arial,Helvetica,sans-serif"><div style="max-width:520px;margin:0 auto;background:#fff;border-radius:14px;padding:26px 24px;color:#334155">'
            .'<h2 style="margin:0 0 10px;color:#0f172a;font-size:20px">'.esc_html(sprintf(__('Welcome, %s!', 'seeinside-travel'), $u->display_name)).'</h2>'
            .'<p style="margin:0 0 18px">'.esc_html__('Confirm your e-mail and your profile is ready: all your bookings, documents, offers and your wish list in one place.', 'seeinside-travel').'</p>'
            .'<p style="text-align:center;margin:0 0 18px"><a href="'.esc_url($link).'" style="display:inline-block;background:'.esc_attr($color).';color:#fff;text-decoration:none;font-weight:700;padding:13px 26px;border-radius:999px">'.esc_html__('Confirm my e-mail', 'seeinside-travel').'</a></p>'
            .'<p style="font-size:12px;color:#94a3b8;margin:0">'.esc_html__('If you did not sign up, ignore this e-mail.', 'seeinside-travel').' · '.esc_html($from).'</p></div></div>';
        wp_mail($u->user_email, sprintf(__('Confirm your profile – %s', 'seeinside-travel'), $from), $html, ['Content-Type: text/html; charset=UTF-8']);
    }

    /** /?sta_verify=uid.token */
    public static function verify_link(): void
    {
        $v = isset($_GET['sta_verify']) ? sanitize_text_field(wp_unslash($_GET['sta_verify'])) : '';   // phpcs:ignore
        if ($v === '' || ! str_contains($v, '.')) {
            return;
        }
        [$uid, $token] = explode('.', $v, 2);
        $hash = (string) get_user_meta((int) $uid, 'sta_verify_token', true);
        $until = (int) get_user_meta((int) $uid, 'sta_verify_until', true);
        if ($hash !== '' && wp_check_password($token, $hash) && (! $until || $until >= time())) {
            update_user_meta((int) $uid, 'sta_verified', '1');
            delete_user_meta((int) $uid, 'sta_verify_token');
            delete_user_meta((int) $uid, 'sta_verify_until');
            // whoever was logged in to this profile before the e-mail was confirmed is logged out
            WP_Session_Tokens::get_instance((int) $uid)->destroy_all();
            wp_set_current_user((int) $uid);
            wp_set_auth_cookie((int) $uid, true, is_ssl());
            wp_safe_redirect(add_query_arg('verified', '1', self::url()));
        } else {
            wp_safe_redirect(add_query_arg('verified', '0', self::url()));
        }
        exit;
    }

    /* ------------------------------------------------------------------ the page */

    public static function shortcode(): string
    {
        wp_enqueue_style('sta');
        wp_enqueue_script('sta-account');
        $u = wp_get_current_user();
        $flash = '';
        if (isset($_GET['verified'])) {   // phpcs:ignore
            $flash = $_GET['verified'] === '1'   // phpcs:ignore
                ? '<p class="sta-msg is-ok">'.esc_html__('Your e-mail is confirmed – welcome!', 'seeinside-travel').'</p>'
                : '<p class="sta-msg is-error">'.esc_html__('The link is not valid any more. Log in and ask for a new one.', 'seeinside-travel').'</p>';
        }
        if (! $u->ID) {
            return '<div class="sta sta-acc">'.$flash.self::auth_forms().'</div>';
        }
        $tabs = [
            'bookings' => [__('My bookings', 'seeinside-travel'), 'calendar'],
            'offers' => [__('Offers for me', 'seeinside-travel'), 'mail'],
            'wish' => [__('Wish list', 'seeinside-travel'), 'heart'],
            'profile' => [__('My data', 'seeinside-travel'), 'user'],
        ];
        $tab = isset($_GET['tab'], $tabs[$_GET['tab']]) ? (string) $_GET['tab'] : 'bookings';   // phpcs:ignore
        $nav = '';
        foreach ($tabs as $k => [$label, $icon]) {
            $count = $k === 'offers' ? count(STA_Offers::for_email($u->user_email)) : ($k === 'wish' ? count(array_filter((array) get_user_meta($u->ID, 'sta_wishlist', true))) : 0);
            $nav .= '<a href="'.esc_url(self::url($k)).'" class="'.($k === $tab ? 'is-on' : '').'">'.sta_icon($icon).'<span>'.esc_html($label).'</span>'.($count ? '<em>'.(int) $count.'</em>' : '').'</a>';
        }
        $nav .= '<button type="button" data-sta-acc-logout>'.sta_icon('logout').'<span>'.esc_html__('Log out', 'seeinside-travel').'</span></button>';
        $verifyNote = self::verified($u) ? '' : '<div class="sta-msg is-warn sta-acc-verify">'.esc_html(sprintf(__('Confirm your e-mail %s with the link we sent you – then your bookings show here.', 'seeinside-travel'), $u->user_email))
            .' <button type="button" class="sta-linkbtn" data-sta-acc-resend>'.esc_html__('Send the link again', 'seeinside-travel').'</button></div>';
        $body = match ($tab) {
            'offers' => self::tab_offers($u),
            'wish' => self::tab_wish($u),
            'profile' => self::tab_profile($u),
            default => self::tab_bookings($u),
        };

        return '<div class="sta sta-acc is-in">'.$flash
            .'<div class="sta-acc-head"><span class="sta-acc-ava">'.esc_html(mb_strtoupper(mb_substr(trim($u->display_name ?: $u->user_email), 0, 1))).'</span><div><h2>'.esc_html(sprintf(__('Hello, %s', 'seeinside-travel'), $u->first_name ?: $u->display_name)).'</h2><small>'.esc_html($u->user_email).'</small></div></div>'
            .$verifyNote
            .'<div class="sta-acc-grid"><nav class="sta-acc-nav">'.$nav.'</nav><div class="sta-acc-main">'.$body.'</div></div></div>';
    }

    protected static function auth_forms(): string
    {
        $hp = '<input type="text" name="website" value="" tabindex="-1" autocomplete="off" class="sta-hp" aria-hidden="true">';
        $login = '<form class="sta-form sta-acc-card" data-sta-acc-form="login" novalidate><h2 class="sta-h">'.esc_html__('Log in', 'seeinside-travel').'</h2>'
            .'<label class="sta-field"><span>'.esc_html__('E-mail', 'seeinside-travel').'</span><input type="email" name="email" required autocomplete="email"></label>'
            .'<label class="sta-field"><span>'.esc_html__('Password', 'seeinside-travel').'</span><input type="password" name="password" required autocomplete="current-password"></label>'
            .'<button class="sta-btn sta-btn-block" type="submit">'.esc_html__('Log in', 'seeinside-travel').'</button>'
            .'<p class="sta-acc-small"><a href="'.esc_url(wp_lostpassword_url(self::url())).'">'.esc_html__('Forgot your password?', 'seeinside-travel').'</a></p><div data-sta-msg></div></form>';
        $reg = '<form class="sta-form sta-acc-card" data-sta-acc-form="register" novalidate><h2 class="sta-h">'.esc_html__('New here? Create a profile', 'seeinside-travel').'</h2>'.$hp
            .'<ul class="sta-acc-perks"><li>'.esc_html__('All your bookings, documents and payments in one place', 'seeinside-travel').'</li><li>'.esc_html__('Offers prepared for you by our team', 'seeinside-travel').'</li><li>'.esc_html__('Wish list – save tours and apartments with the heart', 'seeinside-travel').'</li><li>'.esc_html__('Faster booking – your data is filled in', 'seeinside-travel').'</li></ul>'
            .'<label class="sta-field"><span>'.esc_html__('Full name', 'seeinside-travel').'</span><input name="name" required autocomplete="name"></label>'
            .'<label class="sta-field"><span>'.esc_html__('E-mail', 'seeinside-travel').'</span><input type="email" name="email" required autocomplete="email"></label>'
            .'<label class="sta-field"><span>'.esc_html__('Phone', 'seeinside-travel').'</span><input type="tel" name="phone" autocomplete="tel"></label>'
            .'<label class="sta-field"><span>'.esc_html__('Password (at least 8 characters)', 'seeinside-travel').'</span><input type="password" name="password" required minlength="8" autocomplete="new-password"></label>'
            .'<button class="sta-btn sta-btn-block" type="submit">'.esc_html__('Create profile', 'seeinside-travel').'</button><div data-sta-msg></div></form>';

        return '<div class="sta-acc-auth">'.$login.$reg.'</div>';
    }

    protected static function tab_bookings(WP_User $u): string
    {
        if (! self::verified($u)) {
            return '<p class="sta-muted">'.esc_html__('Your bookings show here once your e-mail is confirmed.', 'seeinside-travel').'</p>';
        }
        $direct = sta_push_mode() ? esc_url_raw(sta_public_api().'client/bookings?t='.rawurlencode(self::token($u->user_email))) : '';

        return '<h3 class="sta-acc-h">'.esc_html__('My bookings', 'seeinside-travel').'</h3><div class="sta-acc-bookings" data-sta-acc-bookings data-direct="'.esc_attr($direct).'"><p class="sta-muted">'.esc_html__('Loading…', 'seeinside-travel').'</p></div>'
            .'<p class="sta-acc-small">'.esc_html__('A booking made with another e-mail is not shown here. Check it with its reference number on the booking status page, or ask us to change the e-mail.', 'seeinside-travel').'</p>';
    }

    protected static function tab_offers(WP_User $u): string
    {
        $list = STA_Offers::for_email($u->user_email);
        if (! $list) {
            return '<h3 class="sta-acc-h">'.esc_html__('Offers for me', 'seeinside-travel').'</h3><p class="sta-muted">'.esc_html__('When our team prepares an offer for you, it shows here.', 'seeinside-travel').'</p>';
        }
        $out = '';
        foreach ($list as $o) {
            $exp = STA_Offers::expired($o);
            $people = $o['adults'].' '.__('adults', 'seeinside-travel').($o['children'] ? ' + '.$o['children'].' '.__('children', 'seeinside-travel') : '');
            $out .= '<article class="sta-acc-item'.($exp ? ' is-past' : '').'">'
                .($o['image'] ? '<img src="'.esc_url($o['image']).'" alt="" loading="lazy">' : '<span class="sta-acc-noimg"></span>')
                .'<div><h4>'.esc_html($o['title']).'</h4><p>'.esc_html(implode(' · ', array_filter([$o['when'], $o['room_name'], $people]))).'</p>'
                .($o['price'] ? '<p class="sta-acc-price">'.esc_html($o['price']).'</p>' : '')
                .($o['note'] ? '<p class="sta-acc-note">'.nl2br(esc_html($o['note'])).'</p>' : '')
                .'<small>'.esc_html($o['valid'] ? ($exp ? __('Expired', 'seeinside-travel') : sprintf(__('Valid until %s', 'seeinside-travel'), sta_date($o['valid']))) : sta_date(substr($o['created'], 0, 10))).'</small></div>'
                .'<a class="sta-btn" href="'.esc_url(STA_Offers::link($o)).'">'.esc_html($exp ? __('See', 'seeinside-travel') : __('Book', 'seeinside-travel')).'</a></article>';
        }

        return '<h3 class="sta-acc-h">'.esc_html__('Offers for me', 'seeinside-travel').'</h3><div class="sta-acc-list">'.$out.'</div>';
    }

    protected static function tab_wish(WP_User $u): string
    {
        $ids = array_values(array_filter(array_map('intval', (array) get_user_meta($u->ID, 'sta_wishlist', true)), fn ($i) => get_post_status($i) === 'publish'));
        if (! $ids) {
            return '<h3 class="sta-acc-h">'.esc_html__('Wish list', 'seeinside-travel').'</h3><p class="sta-muted">'.esc_html__('Tap the heart on a tour or apartment to save it here.', 'seeinside-travel').'</p>';
        }

        return '<h3 class="sta-acc-h">'.esc_html__('Wish list', 'seeinside-travel').'</h3>'
            .STA_Frontend::sc_list(['type' => 'all', 'ids' => implode(',', $ids), 'columns' => 3, 'pagination' => '0', 'limit' => 200]);
    }

    protected static function tab_profile(WP_User $u): string
    {
        $f = fn ($label, $html) => '<label class="sta-field"><span>'.esc_html($label).'</span>'.$html.'</label>';

        return '<h3 class="sta-acc-h">'.esc_html__('My data', 'seeinside-travel').'</h3>'
            .'<form class="sta-form sta-acc-card" data-sta-acc-form="profile" novalidate><div class="sta-row">'
            .$f(__('Full name', 'seeinside-travel'), '<input name="name" value="'.esc_attr($u->display_name).'" autocomplete="name">')
            .$f(__('Phone', 'seeinside-travel'), '<input type="tel" name="phone" value="'.esc_attr((string) get_user_meta($u->ID, 'sta_phone', true)).'" autocomplete="tel">')
            .'<label class="sta-field sta-col-2"><span>'.esc_html__('E-mail', 'seeinside-travel').'</span><input type="email" value="'.esc_attr($u->user_email).'" disabled><small class="sta-muted">'.esc_html__('To change the e-mail, write to us.', 'seeinside-travel').'</small></label>'
            .'<label class="sta-check sta-col-2"><input type="checkbox" name="newsletter" value="1"'.checked(get_user_meta($u->ID, 'sta_newsletter', true), '1', false).'> <span>'.esc_html__('Send me news and special offers', 'seeinside-travel').'</span></label>'
            .'</div><h4>'.esc_html__('Change password', 'seeinside-travel').'</h4><div class="sta-row">'
            .$f(__('Current password', 'seeinside-travel'), '<input type="password" name="password" autocomplete="current-password">')
            .$f(__('New password', 'seeinside-travel'), '<input type="password" name="new_password" minlength="8" autocomplete="new-password">')
            .'</div><button type="submit" class="sta-btn">'.esc_html__('Save', 'seeinside-travel').'</button><div data-sta-msg></div></form>'
            .(! $u->has_cap('edit_posts') ? '<details class="sta-acc-del"><summary>'.esc_html__('Delete my profile', 'seeinside-travel').'</summary><form class="sta-form" data-sta-acc-form="delete" novalidate>'
                .'<p class="sta-muted">'.esc_html__('The profile is deleted from the website. Your bookings stay with the agency (we need them for the contract and the invoices).', 'seeinside-travel').'</p>'
                .$f(__('Current password', 'seeinside-travel'), '<input type="password" name="password" required autocomplete="current-password">')
                .'<button type="submit" class="sta-btn sta-btn-ghost">'.esc_html__('Delete my profile', 'seeinside-travel').'</button><div data-sta-msg></div></form></details>' : '');
    }
}

/** "Create my profile" tick for every booking form (tours, apartments, events, visas, hotels, charters) */
function sta_account_checkbox(): string
{
    if (! class_exists('STA_Account') || (get_option('sta_settings', [])['acc_booking'] ?? '1') !== '1' || (is_user_logged_in() && ! current_user_can('edit_posts'))) {
        return '';
    }

    return '<div class="sta-acc-opt" data-sta-acc-opt><label class="sta-check"><input type="checkbox" data-sta-acc-create> <span><b>'.esc_html__('Create my profile', 'seeinside-travel').'</b> – '
        .esc_html__('follow this and every next booking, documents, offers and the wish list in one place. We send you the login link and the password by e-mail.', 'seeinside-travel').'</span></label></div>';
}

/** The hidden field of the forms is filled (a bot) */
function sta_honeypot_filled(WP_REST_Request $r): bool
{
    return trim((string) $r->get_param('website')) !== '';
}
