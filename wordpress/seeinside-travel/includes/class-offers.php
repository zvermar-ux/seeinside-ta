<?php

defined('ABSPATH') || exit;

/**
 * Offers to a client, made on the website by the agency's staff (logged-in users who can edit posts):
 * on a tour / apartment page "Offer to a client" → term, room, people, price, note → a link
 * (copy, Viber, WhatsApp or e-mail). The client opens the link and lands on the page with the booking
 * form already filled (the same tour / apartment, the same term, room and people) and a note of the offer.
 * Offers are kept (SeeInside Travel → Client offers) and shown in the client's profile.
 */
class STA_Offers
{
    public const PT = 'sta_client_offer';

    public static function init(): void
    {
        add_action('init', [self::class, 'register']);
        add_action('admin_menu', fn () => add_submenu_page('seeinside-travel', __('Client offers', 'seeinside-travel'), __('Client offers', 'seeinside-travel'), 'edit_posts', 'edit.php?post_type='.self::PT), 30);
        add_action('wp_footer', [self::class, 'staff_ui'], 30);
        add_action('wp_footer', [self::class, 'client_banner'], 31);
        add_action('template_redirect', [self::class, 'open_link'], 2);
        add_action('rest_api_init', fn () => register_rest_route('seeinside-travel/v1', '/offer', [
            'methods' => 'POST', 'callback' => [self::class, 'r_create'], 'permission_callback' => fn () => current_user_can('edit_posts'),
        ]));
        add_filter('manage_'.self::PT.'_posts_columns', [self::class, 'columns']);
        add_action('manage_'.self::PT.'_posts_custom_column', [self::class, 'column'], 10, 2);
    }

    public static function register(): void
    {
        register_post_type(self::PT, [
            'labels' => ['name' => __('Client offers', 'seeinside-travel'), 'singular_name' => __('Client offer', 'seeinside-travel'), 'menu_name' => __('Client offers', 'seeinside-travel')],
            'public' => false, 'show_ui' => true, 'show_in_menu' => false,   // linked under SeeInside Travel below (as the last item, not the first) 'supports' => ['title', 'author'],
            'capability_type' => 'post', 'capabilities' => ['create_posts' => 'do_not_allow'], 'map_meta_cap' => true,
        ]);
    }

    /** Fields of an offer */
    public static function get(int $id): array
    {
        $m = fn ($k) => get_post_meta($id, '_o_'.$k, true);
        $item = (int) $m('item');

        return [
            'id' => $id, 'token' => (string) $m('token'), 'item' => $item, 'type' => (string) $m('type'),
            'title' => $item ? get_the_title($item) : '', 'url' => $item ? (string) get_permalink($item) : '',
            'image' => $item ? (string) get_the_post_thumbnail_url($item, 'medium_large') : '',
            'dep' => (int) $m('dep'), 'term' => (int) $m('term'), 'from' => (string) $m('from'), 'to' => (string) $m('to'), 'room' => (int) $m('room'),
            'room_name' => (string) $m('room_name'), 'when' => (string) $m('when'),
            'adults' => max(1, (int) $m('adults')), 'children' => (int) $m('children'), 'ages' => (string) $m('ages'),
            'price' => (string) $m('price'), 'note' => (string) $m('note'),
            'name' => (string) $m('name'), 'email' => (string) $m('email'), 'phone' => (string) $m('phone'),
            'valid' => (string) $m('valid'), 'views' => (int) $m('views'), 'last_view' => (string) $m('last_view'),
            'author' => (int) get_post_field('post_author', $id), 'created' => (string) get_post_field('post_date', $id),
        ];
    }

    public static function link(array $o): string
    {
        return add_query_arg('sta_offer', $o['token'], home_url('/'));
    }

    public static function expired(array $o): bool
    {
        return $o['valid'] !== '' && $o['valid'] < wp_date('Y-m-d');
    }

    /** Offers sent to an e-mail (newest first) */
    public static function for_email(string $email): array
    {
        $ids = get_posts(['post_type' => self::PT, 'post_status' => 'publish', 'numberposts' => 100, 'fields' => 'ids',
            'meta_query' => [['key' => '_o_email', 'value' => strtolower(trim($email))]], 'orderby' => 'date', 'order' => 'DESC']);

        return array_map([self::class, 'get'], $ids);
    }

    /* ------------------------------------------------------------------ staff: the window on the page */

    protected static function staff_item(): ?array
    {
        if (! is_singular(['sta_tour', 'sta_hotel']) || ! current_user_can('edit_posts')) {
            return null;
        }
        $id = (int) get_queried_object_id();
        $d = sta_data($id);

        return $d ? ['id' => $id, 'd' => $d, 'type' => get_post_type($id) === 'sta_tour' ? 'tour' : 'accommodation'] : null;
    }

    public static function staff_ui(): void
    {
        $it = self::staff_item();
        if (! $it) {
            return;
        }
        $d = $it['d'];
        $cur = $d['currency'] ?? 'EUR';
        $opts = '';
        if ($it['type'] === 'tour') {
            foreach ((array) ($d['departures'] ?? []) as $dep) {
                if (in_array($dep['status'] ?? '', ['sold_out', 'cancelled'], true) || ($dep['start_date'] ?? '') < wp_date('Y-m-d')) {
                    continue;
                }
                $label = sta_date($dep['start_date']).(! empty($dep['end_date']) ? ' – '.sta_date($dep['end_date']) : '').' · '.sta_money($dep['price_adult'] ?? null, $cur);
                $opts .= '<option value="dep:'.(int) $dep['id'].'" data-label="'.esc_attr($label).'">'.esc_html($label).'</option>';
            }
        } elseif (! empty($d['book_by_terms'])) {
            foreach ((array) ($d['terms']['terms'] ?? []) as $t) {
                if (($t['from'] ?? '') < wp_date('Y-m-d')) {
                    continue;
                }
                $label = sta_date($t['from']).' – '.sta_date($t['to']).' · '.(int) $t['nights'].' '.__('nights', 'seeinside-travel').(! empty($t['label']) ? ' · '.$t['label'] : '');
                $opts .= '<option value="term:'.(int) $t['id'].'" data-from="'.esc_attr($t['from']).'" data-to="'.esc_attr($t['to']).'" data-label="'.esc_attr($label).'">'.esc_html($label).'</option>';
            }
        }
        $rooms = '';
        foreach ($it['type'] === 'accommodation' ? (array) ($d['rooms'] ?? []) : [] as $r) {
            $rooms .= '<option value="'.(int) $r['id'].'">'.esc_html(sta_t($r['name'] ?? '')).'</option>';
        }
        $free = $it['type'] === 'accommodation' && empty($d['book_by_terms']);
        $f = fn ($label, $html, $cls = '') => '<label class="sta-field '.$cls.'"><span>'.esc_html($label).'</span>'.$html.'</label>';
        $agency = (array) (get_option('sta_meta', [])['agency'] ?? []);
        ?>
        <button type="button" class="sta-ofr-open" data-sta-ofr-open><?php echo sta_icon('mail'); // phpcs:ignore ?><span><?php esc_html_e('Offer to a client', 'seeinside-travel'); ?></span></button>
        <dialog class="sta-ofr" data-sta-ofr aria-label="<?php esc_attr_e('Offer to a client', 'seeinside-travel'); ?>">
            <form class="sta-form sta-ofr-in" data-sta-ofr-form data-item="<?php echo (int) $it['id']; ?>" data-type="<?php echo esc_attr($it['type']); ?>">
                <button type="button" class="sta-qs-x" data-sta-ofr-close aria-label="<?php esc_attr_e('Close', 'seeinside-travel'); ?>">×</button>
                <h3 class="sta-h"><?php esc_html_e('Offer to a client', 'seeinside-travel'); ?></h3>
                <p class="sta-muted" style="margin-top:-.4rem"><?php echo esc_html(get_the_title($it['id'])); ?> · <?php esc_html_e('only staff see this button', 'seeinside-travel'); ?></p>
                <div class="sta-row">
                    <?php if ($opts !== '') :
                        echo $f($it['type'] === 'tour' ? __('Departure date', 'seeinside-travel') : __('Term', 'seeinside-travel'), '<select name="when" required><option value="">'.esc_html__('Choose…', 'seeinside-travel').'</option>'.$opts.'</select>', 'sta-col-2'); // phpcs:ignore
                    elseif ($free) :
                        echo $f(__('Check-in', 'seeinside-travel'), '<input type="date" name="from" required min="'.esc_attr(wp_date('Y-m-d')).'">').$f(__('Check-out', 'seeinside-travel'), '<input type="date" name="to" required min="'.esc_attr(wp_date('Y-m-d')).'">'); // phpcs:ignore
                    else : ?>
                        <p class="sta-muted sta-col-2"><?php esc_html_e('No future dates on this offer.', 'seeinside-travel'); ?></p>
                    <?php endif; ?>
                    <?php if ($rooms !== '') {
                        echo $f(__('Room / unit', 'seeinside-travel'), '<select name="room"><option value="">'.esc_html__('Any (the client chooses)', 'seeinside-travel').'</option>'.$rooms.'</select>', 'sta-col-2'); // phpcs:ignore
                    } ?>
                    <?php echo $f(__('Adults', 'seeinside-travel'), '<input type="number" name="adults" min="1" max="20" value="2">').$f(__('Children', 'seeinside-travel'), '<input type="number" name="children" min="0" max="10" value="0">'); // phpcs:ignore ?>
                    <?php echo $f(__('Children ages (e.g. 4, 9)', 'seeinside-travel'), '<input name="ages" placeholder="4, 9">', 'sta-col-2'); // phpcs:ignore ?>
                    <?php echo $f(__('Price in the offer (optional)', 'seeinside-travel'), '<input name="price" placeholder="'.esc_attr__('e.g. 1.250 € for 2 adults + child', 'seeinside-travel').'">', 'sta-col-2'); // phpcs:ignore ?>
                    <?php echo $f(__('Note for the client', 'seeinside-travel'), '<textarea name="note" rows="3" placeholder="'.esc_attr__('e.g. sea view, transfer included, offer valid until Friday…', 'seeinside-travel').'"></textarea>', 'sta-col-2'); // phpcs:ignore ?>
                    <?php echo $f(__('Client name', 'seeinside-travel'), '<input name="name" autocomplete="off">').$f(__('Client e-mail', 'seeinside-travel'), '<input type="email" name="email" autocomplete="off">'); // phpcs:ignore ?>
                    <?php echo $f(__('Client phone (Viber / WhatsApp)', 'seeinside-travel'), '<input type="tel" name="phone" autocomplete="off">').$f(__('Valid until', 'seeinside-travel'), '<input type="date" name="valid" min="'.esc_attr(wp_date('Y-m-d')).'" value="'.esc_attr(wp_date('Y-m-d', strtotime('+7 days'))).'">'); // phpcs:ignore ?>
                    <label class="sta-check sta-col-2"><input type="checkbox" name="send" value="1" checked> <span><?php esc_html_e('Send the offer to the client\'s e-mail', 'seeinside-travel'); ?></span></label>
                </div>
                <button type="submit" class="sta-btn sta-btn-block"><?php esc_html_e('Create the offer', 'seeinside-travel'); ?></button>
                <div class="sta-ofr-done" data-sta-ofr-done hidden>
                    <p><b><?php esc_html_e('The offer is ready.', 'seeinside-travel'); ?></b> <span data-sta-ofr-mail></span></p>
                    <div class="sta-ofr-link"><input type="text" readonly data-sta-ofr-url><button type="button" class="sta-btn" data-sta-ofr-copy><?php esc_html_e('Copy', 'seeinside-travel'); ?></button></div>
                    <div class="sta-ofr-share">
                        <a class="sta-btn sta-btn-ghost" data-sta-ofr-viber target="_blank" rel="noopener">Viber</a>
                        <a class="sta-btn sta-btn-ghost" data-sta-ofr-wa target="_blank" rel="noopener">WhatsApp</a>
                        <a class="sta-btn sta-btn-ghost" data-sta-ofr-open-link target="_blank" rel="noopener"><?php esc_html_e('Open as the client', 'seeinside-travel'); ?></a>
                        <button type="button" class="sta-btn sta-btn-ghost" data-sta-ofr-new><?php esc_html_e('New offer', 'seeinside-travel'); ?></button>
                    </div>
                </div>
                <div data-sta-msg></div>
            </form>
        </dialog>
        <script>window.STA_OFR = <?php echo wp_json_encode(['rest' => esc_url_raw(rest_url('seeinside-travel/v1/offer')), 'nonce' => wp_create_nonce('wp_rest'), 'agency' => (string) ($agency['name'] ?? get_bloginfo('name')),
            'copied' => __('Copied', 'seeinside-travel'), 'sent' => __('It was sent to the client\'s e-mail.', 'seeinside-travel'), 'notSent' => __('The e-mail could not be sent – send the link yourself.', 'seeinside-travel'),
            'msg' => __('Hello%s, here is our offer for you:', 'seeinside-travel')]); ?>;</script>
        <?php
    }

    /** POST /offer */
    public static function r_create(WP_REST_Request $r): WP_REST_Response
    {
        $item = (int) $r->get_param('item');
        if (! in_array(get_post_type($item), ['sta_tour', 'sta_hotel'], true)) {
            return new WP_REST_Response(['message' => 'Unknown offer.'], 422);
        }
        $d = sta_data($item);
        $type = get_post_type($item) === 'sta_tour' ? 'tour' : 'accommodation';
        $when = sanitize_text_field((string) $r->get_param('when'));
        $email = sanitize_email((string) $r->get_param('email'));
        $meta = ['item' => $item, 'type' => $type, 'adults' => max(1, min(20, (int) $r->get_param('adults'))), 'children' => max(0, min(10, (int) $r->get_param('children'))),
            'ages' => preg_replace('/[^0-9, ]/', '', (string) $r->get_param('ages')),
            'price' => sanitize_text_field((string) $r->get_param('price')), 'note' => sanitize_textarea_field((string) $r->get_param('note')),
            'name' => sanitize_text_field((string) $r->get_param('name')), 'email' => strtolower($email), 'phone' => sanitize_text_field((string) $r->get_param('phone')),
            'valid' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->get_param('valid')) ? (string) $r->get_param('valid') : '',
            'room' => (int) $r->get_param('room'), 'token' => wp_generate_password(24, false), 'views' => 0];
        $cur = $d['currency'] ?? 'EUR';
        if (str_starts_with($when, 'dep:')) {
            $dep = sta_first_where((array) ($d['departures'] ?? []), fn ($x) => (int) $x['id'] === (int) substr($when, 4));
            if (! $dep) {
                return new WP_REST_Response(['message' => __('Choose a date.', 'seeinside-travel')], 422);
            }
            $meta += ['dep' => (int) $dep['id'], 'from' => (string) $dep['start_date'], 'to' => (string) ($dep['end_date'] ?? ''),
                'when' => sta_date($dep['start_date']).(! empty($dep['end_date']) ? ' – '.sta_date($dep['end_date']) : '')];
        } elseif (str_starts_with($when, 'term:')) {
            $t = sta_first_where((array) ($d['terms']['terms'] ?? []), fn ($x) => (int) $x['id'] === (int) substr($when, 5));
            if (! $t) {
                return new WP_REST_Response(['message' => __('Choose a term.', 'seeinside-travel')], 422);
            }
            $meta += ['term' => (int) $t['id'], 'from' => (string) $t['from'], 'to' => (string) $t['to'],
                'when' => sta_date($t['from']).' – '.sta_date($t['to']).' · '.(int) $t['nights'].' '.__('nights', 'seeinside-travel')];
        } else {
            $from = (string) $r->get_param('from');
            $to = (string) $r->get_param('to');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to <= $from) {
                return new WP_REST_Response(['message' => __('Enter the dates.', 'seeinside-travel')], 422);
            }
            $meta += ['from' => $from, 'to' => $to, 'when' => sta_date($from).' – '.sta_date($to)];
        }
        if ($meta['room']) {
            foreach ((array) ($d['rooms'] ?? []) as $rm) {
                if ((int) $rm['id'] === $meta['room']) {
                    $meta['room_name'] = sta_t($rm['name'] ?? '');
                }
            }
        }
        $id = wp_insert_post(['post_type' => self::PT, 'post_status' => 'publish', 'post_author' => get_current_user_id(),
            'post_title' => trim(($meta['name'] ?: $meta['email'] ?: __('Client', 'seeinside-travel')).' – '.get_the_title($item).' – '.$meta['when'])]);
        if (! $id || is_wp_error($id)) {
            return new WP_REST_Response(['message' => 'Not saved.'], 500);
        }
        foreach ($meta as $k => $v) {
            update_post_meta($id, '_o_'.$k, $v);
        }
        $o = self::get($id);
        $sent = null;
        if ($r->get_param('send') && is_email($o['email'])) {
            $sent = self::mail($o);
        }
        sta_log(sprintf('offer #%d: %s (%s) by user %d', $id, get_the_title($item), $o['when'], get_current_user_id()));

        return new WP_REST_Response(['ok' => true, 'id' => $id, 'url' => self::link($o), 'sent' => $sent, 'title' => get_the_title($item), 'when' => $o['when'], 'name' => $o['name'], 'phone' => preg_replace('/[^0-9+]/', '', $o['phone'])], 201);
    }

    /** The offer by e-mail (HTML) */
    public static function mail(array $o): bool
    {
        $agency = (array) (get_option('sta_meta', [])['agency'] ?? []);
        $from = (string) ($agency['name'] ?? get_bloginfo('name'));
        $people = $o['adults'].' '.__('adults', 'seeinside-travel').($o['children'] ? ' + '.$o['children'].' '.__('children', 'seeinside-travel').($o['ages'] ? ' ('.$o['ages'].')' : '') : '');
        $rows = [
            [__('Offer', 'seeinside-travel'), $o['title']],
            [__('Date', 'seeinside-travel'), $o['when']],
        ];
        if ($o['room_name']) {
            $rows[] = [__('Room / unit', 'seeinside-travel'), $o['room_name']];
        }
        $rows[] = [__('Guests', 'seeinside-travel'), $people];
        if ($o['price']) {
            $rows[] = [__('Price', 'seeinside-travel'), $o['price']];
        }
        if ($o['valid']) {
            $rows[] = [__('Valid until', 'seeinside-travel'), sta_date($o['valid'])];
        }
        $tr = '';
        foreach ($rows as [$k, $v]) {
            $tr .= '<tr><td style="padding:6px 0;color:#64748b;width:130px;vertical-align:top">'.esc_html($k).'</td><td style="padding:6px 0;font-weight:600;color:#0f172a">'.esc_html($v).'</td></tr>';
        }
        $color = (string) (get_option('sta_settings', [])['color_primary'] ?? '#0e7490') ?: '#0e7490';
        $html = '<div style="background:#f1f5f9;padding:24px 12px;font-family:Arial,Helvetica,sans-serif"><div style="max-width:560px;margin:0 auto;background:#fff;border-radius:14px;overflow:hidden">'
            .($o['image'] ? '<img src="'.esc_url($o['image']).'" alt="" style="display:block;width:100%;height:auto">' : '')
            .'<div style="padding:22px 24px"><p style="margin:0 0 12px;color:#334155">'.esc_html(sprintf(__('Hello%s, here is our offer for you:', 'seeinside-travel'), $o['name'] ? ' '.$o['name'] : '')).'</p>'
            .'<h2 style="margin:0 0 12px;font-size:20px;color:#0f172a">'.esc_html($o['title']).'</h2>'
            .'<table style="width:100%;border-collapse:collapse;font-size:14px">'.$tr.'</table>'
            .($o['note'] ? '<p style="margin:16px 0 0;padding:12px 14px;background:#f8fafc;border-left:3px solid '.esc_attr($color).';color:#334155;white-space:pre-line">'.esc_html($o['note']).'</p>' : '')
            .'<p style="margin:22px 0 6px;text-align:center"><a href="'.esc_url(self::link($o)).'" style="display:inline-block;background:'.esc_attr($color).';color:#fff;text-decoration:none;font-weight:700;padding:13px 26px;border-radius:999px">'.esc_html__('See the offer and book', 'seeinside-travel').'</a></p>'
            .'<p style="margin:14px 0 0;font-size:12px;color:#94a3b8;text-align:center">'.esc_html($from).(! empty($agency['phone']) ? ' · '.esc_html($agency['phone']) : '').(! empty($agency['email']) ? ' · '.esc_html($agency['email']) : '').'</p>'
            .'</div></div></div>';
        $headers = ['Content-Type: text/html; charset=UTF-8'];
        if (! empty($agency['email']) && is_email($agency['email'])) {
            $headers[] = 'Reply-To: '.$from.' <'.$agency['email'].'>';
        }

        return (bool) wp_mail($o['email'], sprintf(__('Offer: %1$s – %2$s', 'seeinside-travel'), $o['title'], $o['when']), $html, $headers);
    }

    /* ------------------------------------------------------------------ the client opens the link */

    public static function by_token(string $token): ?array
    {
        if (strlen($token) < 16) {
            return null;
        }
        $ids = get_posts(['post_type' => self::PT, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'meta_query' => [['key' => '_o_token', 'value' => $token]]]);

        return $ids ? self::get((int) $ids[0]) : null;
    }

    /** /?sta_offer=token → the page of the tour / apartment with everything filled in */
    public static function open_link(): void
    {
        $token = isset($_GET['sta_offer']) ? sanitize_text_field(wp_unslash($_GET['sta_offer'])) : '';   // phpcs:ignore
        if ($token === '') {
            return;
        }
        $o = self::by_token($token);
        if (! $o || ! $o['url']) {
            wp_safe_redirect(home_url('/'));
            exit;
        }
        if (! current_user_can('edit_posts')) {   // staff checking the link do not count
            update_post_meta($o['id'], '_o_views', $o['views'] + 1);
            update_post_meta($o['id'], '_o_last_view', current_time('mysql'));
        }
        $args = ['sta_o' => $o['token'], 'adults' => $o['adults'], 'children' => $o['children']];
        if ($o['type'] === 'accommodation' && $o['from']) {
            $args += ['from' => $o['from'], 'to' => $o['to']];
        }
        nocache_headers();
        wp_safe_redirect(add_query_arg($args, $o['url']).'#sta-book');
        exit;
    }

    /** On the page of the offer: a note on top of the booking form, and the form filled in */
    public static function client_banner(): void
    {
        $token = isset($_GET['sta_o']) ? sanitize_text_field(wp_unslash($_GET['sta_o'])) : '';   // phpcs:ignore
        if ($token === '' || ! is_singular(['sta_tour', 'sta_hotel'])) {
            return;
        }
        $o = self::by_token($token);
        if (! $o || (int) $o['item'] !== (int) get_queried_object_id()) {
            return;
        }
        do_action('litespeed_control_set_nocache', 'client offer');
        $expired = self::expired($o);
        $people = $o['adults'].' '.__('adults', 'seeinside-travel').($o['children'] ? ' + '.$o['children'].' '.__('children', 'seeinside-travel') : '');
        $html = '<div class="sta-ofr-note'.($expired ? ' is-expired' : '').'"><div class="sta-ofr-note-h">'.sta_icon('mail').'<b>'.esc_html($o['name'] ? sprintf(__('Offer for %s', 'seeinside-travel'), $o['name']) : __('Your offer', 'seeinside-travel')).'</b></div>'
            .'<ul><li><span>'.esc_html__('Date', 'seeinside-travel').'</span><b>'.esc_html($o['when']).'</b></li>'
            .($o['room_name'] ? '<li><span>'.esc_html__('Room / unit', 'seeinside-travel').'</span><b>'.esc_html($o['room_name']).'</b></li>' : '')
            .'<li><span>'.esc_html__('Guests', 'seeinside-travel').'</span><b>'.esc_html($people).'</b></li>'
            .($o['price'] ? '<li><span>'.esc_html__('Price', 'seeinside-travel').'</span><b>'.esc_html($o['price']).'</b></li>' : '')
            .($o['valid'] ? '<li><span>'.esc_html__('Valid until', 'seeinside-travel').'</span><b>'.esc_html(sta_date($o['valid'])).'</b></li>' : '')
            .'</ul>'
            .($o['note'] ? '<p class="sta-ofr-note-t">'.nl2br(esc_html($o['note'])).'</p>' : '')
            .($expired ? '<p class="sta-ofr-note-x">'.esc_html__('This offer has expired – the prices and free places may have changed. Send the request and we will confirm.', 'seeinside-travel').'</p>' : '')
            .'</div>';
        $data = ['token' => $o['token'], 'type' => $o['type'], 'dep' => $o['dep'], 'term' => $o['term'], 'from' => $o['from'], 'to' => $o['to'], 'room' => $o['room'],
            'adults' => $o['adults'], 'children' => $o['children'], 'ages' => array_values(array_filter(array_map('intval', explode(',', $o['ages'])), fn ($a) => $a >= 0)),
            'message' => sprintf(__('Booking from offer #%1$d (%2$s)', 'seeinside-travel'), $o['id'], $o['when']).($o['price'] ? ' · '.__('price in the offer', 'seeinside-travel').': '.$o['price'] : ''),
            'name' => $o['name'], 'email' => $o['email'], 'phone' => $o['phone']];
        echo '<template data-sta-ofr-note>'.$html.'</template><script>window.STA_OFFER='.wp_json_encode($data).';</script>';   // phpcs:ignore
    }

    /* ------------------------------------------------------------------ admin list */

    public static function columns(array $c): array
    {
        return ['cb' => $c['cb'] ?? '', 'title' => __('Offer', 'seeinside-travel'), 'sta_client' => __('Client', 'seeinside-travel'), 'sta_views' => __('Opened', 'seeinside-travel'),
            'sta_valid' => __('Valid until', 'seeinside-travel'), 'sta_link' => __('Link', 'seeinside-travel'), 'author' => __('By', 'seeinside-travel'), 'date' => $c['date'] ?? __('Date')];
    }

    public static function column(string $col, int $id): void
    {
        $o = self::get($id);
        if ($col === 'sta_client') {
            echo esc_html(trim($o['name'].' '.$o['email'].' '.$o['phone']));
        } elseif ($col === 'sta_views') {
            echo $o['views'] ? esc_html($o['views'].'× · '.mysql2date('d.m. H:i', $o['last_view'])) : '—';
        } elseif ($col === 'sta_valid') {
            echo $o['valid'] ? esc_html(sta_date($o['valid'])).(self::expired($o) ? ' <span style="color:#b32d2e">('.esc_html__('expired', 'seeinside-travel').')</span>' : '') : '—';
        } elseif ($col === 'sta_link') {
            echo '<input type="text" readonly value="'.esc_attr(self::link($o)).'" onclick="this.select()" style="width:100%;font-size:11px">';
        }
    }
}

/** First element of a list that passes the test */
function sta_first_where(array $list, callable $fn)
{
    foreach ($list as $x) {
        if (is_array($x) && $fn($x)) {
            return $x;
        }
    }

    return null;
}
