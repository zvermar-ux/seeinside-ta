<?php

defined('ABSPATH') || exit;

/** Shortcodes, automatic page layout, assets and the secure bridge (REST proxy) to SeeInside for forms */
class STA_Frontend
{
    public static function init(): void
    {
        add_action('wp_enqueue_scripts', [self::class, 'assets']);
        add_action('init', [self::class, 'shortcodes']);
        add_filter('the_content', [self::class, 'auto_layout'], 20);
        // the automatic layout has its own gallery: hide the theme's big featured image on those pages
        add_filter('post_thumbnail_html', function ($html, $postId) {
            return is_singular(array_values(STA_Schema::TYPES)) && (int) $postId === (int) get_queried_object_id() && ! doing_filter('the_content')
                && STA_Templates::use_auto_layout(get_post_type($postId), (int) $postId) ? '' : $html;
        }, 10, 2);
        add_filter('template_include', [self::class, 'archive_template'], 99);
        add_action('pre_get_posts', [self::class, 'filter_query']);
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('wp_head', [self::class, 'css_vars'], 20);
    }

    public static function assets(): void
    {
        wp_enqueue_style('sta', STA_URL.'assets/css/frontend.css', [], STA_VERSION);
        wp_enqueue_script('sta', STA_URL.'assets/js/frontend.js', [], STA_VERSION, ['strategy' => 'defer', 'in_footer' => true]);
        wp_localize_script('sta', 'STA', [
            'rest' => esc_url_raw(rest_url('seeinside-travel/v1/')),
            // push mode: this server cannot reach the app, so forms go straight from the browser to the app
            'direct' => sta_push_mode() ? esc_url_raw(sta_public_api()) : '',
            'site' => home_url('/'),
            'lang' => sta_lang(),
            'currency' => (get_option('sta_meta', [])['agency']['currency'] ?? 'EUR'),
            'i18n' => [
                'sending' => __('Sending…', 'seeinside-travel'),
                'error' => __('Something went wrong. Please try again or call us.', 'seeinside-travel'),
                'thanks' => __('Thank you! Your request was received.', 'seeinside-travel'),
                'reference' => __('Reference number', 'seeinside-travel'),
                'total' => __('Total', 'seeinside-travel'),
                'estimate' => __('Estimated price', 'seeinside-travel'),
                'checking' => __('Checking prices…', 'seeinside-travel'),
                'noOffers' => __('No free rooms for these dates. Send an inquiry and we will find an option.', 'seeinside-travel'),
                'nights' => __('nights', 'seeinside-travel'),
                'book' => __('Book', 'seeinside-travel'),
                'free' => __('Free', 'seeinside-travel'),
                'sbDays' => implode(',', [__('Mon', 'seeinside-travel'), __('Tue', 'seeinside-travel'), __('Wed', 'seeinside-travel'), __('Thu', 'seeinside-travel'), __('Fri', 'seeinside-travel'), __('Sat', 'seeinside-travel'), __('Sun', 'seeinside-travel')]),
                'sbDest' => __('Destinations', 'seeinside-travel'), 'sbPlace' => __('Places', 'seeinside-travel'), 'sbGroup' => __('Categories', 'seeinside-travel'), 'sbItem' => __('Offers', 'seeinside-travel'),
                'sbNone' => __('Nothing found – press Search to search by text.', 'seeinside-travel'), 'sbDates' => __('dd.mm.yyyy - dd.mm.yyyy', 'seeinside-travel'),
                'sbHotels' => __('Hotels', 'seeinside-travel'), 'sbAir' => __('Airports', 'seeinside-travel'), 'sbAirNone' => __('Type the city or the 3-letter airport code (e.g. IST).', 'seeinside-travel'),
                'sbDate' => __('dd.mm.yyyy', 'seeinside-travel'), 'room1' => __('room', 'seeinside-travel'), 'roomN' => __('rooms', 'seeinside-travel'),
                'passenger1' => __('passenger', 'seeinside-travel'), 'passengerN' => __('passengers', 'seeinside-travel'),
                'adult1' => __('adult', 'seeinside-travel'), 'adultN' => __('adults', 'seeinside-travel'), 'child1' => __('child', 'seeinside-travel'), 'childN' => __('children', 'seeinside-travel'),
                'freePlaces' => __('free for your dates', 'seeinside-travel'),
                'payGo' => __('Booking received – opening the card payment…', 'seeinside-travel'),
                'payNow' => __('now', 'seeinside-travel'),
                'bookAndPay' => __('Book and pay', 'seeinside-travel'),
                'qsNone' => __('Nothing found – try another word or the search with dates below.', 'seeinside-travel'),
                'qsHotels' => __('Hotels', 'seeinside-travel'),
                'psNoPhotos' => __('Choose at least one photo.', 'seeinside-travel'),
                'psThanks' => __('Thank you for sharing!', 'seeinside-travel'),
                'selRoom' => __('Chosen room', 'seeinside-travel'),
                'otherRoom' => __('Other room', 'seeinside-travel'),
                'roomCap' => __('This room takes max. %a adults + %c children.', 'seeinside-travel'),
                'roomCapMore' => __('Choose another room or fewer guests.', 'seeinside-travel'),
                'free' => __('free', 'seeinside-travel'),
                'full' => __('full', 'seeinside-travel'),
                'from' => __('from', 'seeinside-travel'),
                'person' => __('person', 'seeinside-travel'),
                'nightsShort' => __('nights', 'seeinside-travel'),
                'noTerms' => __('No terms at the moment.', 'seeinside-travel'),
                'youBook' => __('You book', 'seeinside-travel'),
                'adultsShort' => __('adults', 'seeinside-travel'),
                'childrenShort' => __('children', 'seeinside-travel'),
                'psThanksNote' => __('The photos are published on the website after the agency approves them.', 'seeinside-travel'),
                'payAgencyThanks' => __('You pay at the agency – we will contact you with the confirmation and the payment details.', 'seeinside-travel'),
                'freeNote' => __('Showing only places that are free for your dates, with the total price.', 'seeinside-travel'),
                'hasTerm' => __('Has a term for the selected period', 'seeinside-travel'),
                'noTerm' => __('No free places for the selected period', 'seeinside-travel'),
                'nearTerms' => __('Closest free terms:', 'seeinside-travel'),
                'nearNote' => __('Your dates do not match a term – the closest free terms are shown.', 'seeinside-travel'),
                'freeOf' => __('%1$d of %2$d free for your dates', 'seeinside-travel'),
                'freeFirst' => __('The places free for your dates are shown first, the others below.', 'seeinside-travel'),
                'available' => __('available', 'seeinside-travel'),
                'childAge' => __('Age of child', 'seeinside-travel'),
                'free' => __('Free', 'seeinside-travel'),
                'booked' => __('Booked', 'seeinside-travel'),
                'onlyLeft' => _n('Only %d left!', 'Only %d left!', 2, 'seeinside-travel'),
                'notFound' => __('Nothing found. Check the number and e-mail.', 'seeinside-travel'),
                'status' => __('Status', 'seeinside-travel'),
                'payment' => __('Payment', 'seeinside-travel'),
                'paid' => __('Paid', 'seeinside-travel'),
                'reviewThanks' => __('Thank you! Your review will appear after the agency checks it.', 'seeinside-travel'),
                'chooseRating' => __('Please choose a rating.', 'seeinside-travel'),
                'close' => __('Close', 'seeinside-travel'),
                'quickBook' => __('Book now', 'seeinside-travel'),
                'change' => __('Change dates', 'seeinside-travel'),
                'notFree' => __('This room is not free for all the chosen nights. Choose other dates.', 'seeinside-travel'),
                'pickArrival' => __('Click the day of arrival, then the day of departure.', 'seeinside-travel'),
                'pickDeparture' => __('Now click the day of departure.', 'seeinside-travel'),
                'needConsent' => __('Please tick the consent box above the button.', 'seeinside-travel'),
                'manage' => __('My booking', 'seeinside-travel'),
                'qrTitle' => __('QR code of your booking', 'seeinside-travel'),
                'qrHint' => __('Show it at the hotel, to the guide or on the bus.', 'seeinside-travel'),
                'qrSave' => __('Save the QR code', 'seeinside-travel'),
                'manageHint' => __('Status, documents, payments and messages with the agency – the link is also in your e-mail.', 'seeinside-travel'),
                'firstName' => __('First name', 'seeinside-travel'),
                'lastName' => __('Last name', 'seeinside-travel'),
                'birthDate' => __('Date of birth', 'seeinside-travel'),
                'passport' => __('Passport no.', 'seeinside-travel'),
                'phone' => __('Phone', 'seeinside-travel'),
                'passenger' => __('Passenger', 'seeinside-travel'),
                'adult' => __('adult', 'seeinside-travel'),
                'child' => __('child', 'seeinside-travel'),
                'termFull' => __('This room is not free in the chosen term any more.', 'seeinside-travel'),
                'freeUnits' => __('free', 'seeinside-travel'),
                'needFields' => __('Please fill in the fields marked in red.', 'seeinside-travel'),
                'months' => [__('January', 'seeinside-travel'), __('February', 'seeinside-travel'), __('March', 'seeinside-travel'), __('April', 'seeinside-travel'), __('May', 'seeinside-travel'), __('June', 'seeinside-travel'), __('July', 'seeinside-travel'), __('August', 'seeinside-travel'), __('September', 'seeinside-travel'), __('October', 'seeinside-travel'), __('November', 'seeinside-travel'), __('December', 'seeinside-travel')],
                'weekdays' => [__('Mo', 'seeinside-travel'), __('Tu', 'seeinside-travel'), __('We', 'seeinside-travel'), __('Th', 'seeinside-travel'), __('Fr', 'seeinside-travel'), __('Sa', 'seeinside-travel'), __('Su', 'seeinside-travel')],
            ],
        ]);
    }

    /** Colours for the components (Settings → Display) */
    public static function css_vars(): void
    {
        $primary = sanitize_hex_color((string) sta_setting('color_primary', '')) ?: '';
        $accent = sanitize_hex_color((string) sta_setting('color_accent', '')) ?: '';
        if (! $primary && ! $accent) {
            return;
        }
        echo '<style id="sta-vars">html:root{'.($primary ? '--sta-primary:'.$primary.';' : '').($accent ? '--sta-accent:'.$accent.';' : '').'}</style>';
    }

    /* ======================== shortcodes ======================== */

    public static function shortcodes(): void
    {
        add_shortcode('sta_section', fn ($a) => STA_Render::section(sanitize_key($a['name'] ?? 'layout'), ! empty($a['id']) ? (int) $a['id'] : null, self::title_arg((array) $a)));
        foreach (array_keys(STA_Render::SECTIONS) as $name) {
            add_shortcode('sta_'.$name, fn ($a) => STA_Render::section($name, ! empty($a['id']) ? (int) $a['id'] : null, self::title_arg((array) $a)));
        }
        add_shortcode('sta_list', [self::class, 'sc_list']);
        add_shortcode('sta_last_minute', fn ($a) => self::sc_list(array_merge(['type' => 'all', 'last_minute' => '1'], (array) $a)));
        add_shortcode('sta_first_minute', fn ($a) => self::sc_list(array_merge(['type' => 'all', 'first_minute' => '1'], (array) $a)));
        add_shortcode('sta_slider', [self::class, 'sc_slider']);
        add_shortcode('sta_search', [self::class, 'sc_search']);
        add_shortcode('sta_flight_search', [self::class, 'sc_flights']);
        add_shortcode('sta_charters', [self::class, 'sc_charters']);
        add_shortcode('sta_booking_status', [self::class, 'sc_status']);
        add_shortcode('sta_destinations', [self::class, 'sc_destinations']);
    }

    protected static function title_arg(array $a): array
    {
        $out = isset($a['title']) ? ['title' => in_array($a['title'], ['0', 'no', 'false'], true) ? false : $a['title']] : [];
        // gallery look: layout="slider|mosaic|mosaic3|grid" height="500" height_mobile="280"
        foreach (['layout', 'height', 'height_mobile'] as $k) {
            if (isset($a[$k]) && $a[$k] !== '') {
                $out[$k] = sanitize_key((string) $a[$k]);
            }
        }

        return $out;
    }

    /** Grid of cards (tours / hotels / events / visas) */
    public static function sc_list($atts = []): string
    {
        $a = shortcode_atts([
            'type' => 'tour', 'limit' => 9, 'columns' => 3, 'destination' => '', 'place' => '', 'group' => '', 'tour_type' => '', 'category' => '',
            'country' => '', 'last_minute' => '', 'first_minute' => '', 'featured' => '', 'orderby' => 'date', 'order' => '', 'pagination' => '', 'search' => '', 'ids' => '',
            'query' => '',
        ], $atts, 'sta_list');

        if ($a['query'] === 'current' && (is_post_type_archive(array_values(STA_Schema::TYPES)) || is_tax(array_keys(STA_Schema::taxonomies())))) {
            global $wp_query;
            $q = $wp_query;
        } else {
            $alias = ['tour' => 'sta_tour', 'tours' => 'sta_tour', 'event' => 'sta_event', 'events' => 'sta_event', 'hotel' => 'sta_hotel', 'hotels' => 'sta_hotel',
                'accommodation' => 'sta_hotel', 'visa' => 'sta_visa', 'visas' => 'sta_visa', 'custom' => 'sta_offer', 'offers' => 'sta_offer'];
            $types = $a['type'] === 'all' ? array_values(STA_Schema::TYPES)
                : array_values(array_filter(array_map(fn ($t) => $alias[trim($t)] ?? (in_array(trim($t), STA_Schema::TYPES, true) ? trim($t) : null), explode(',', $a['type']))));
            $args = [
                'post_type' => $types ?: ['sta_tour'],
                'post_status' => 'publish',
                'posts_per_page' => (int) $a['limit'],
                'paged' => $a['pagination'] ? max(1, (int) get_query_var('paged'), (int) ($_GET['sta_page'] ?? 1)) : 1,
                'tax_query' => [],
                'meta_query' => [],
            ];
            foreach (['destination' => 'sta_destination', 'place' => 'sta_place', 'group' => 'sta_group', 'tour_type' => 'sta_tour_type', 'category' => 'sta_event_category', 'country' => 'sta_country'] as $att => $tax) {
                if ($a[$att] !== '') {
                    $args['tax_query'][] = ['taxonomy' => $tax, 'field' => 'slug', 'terms' => array_map('trim', explode(',', $a[$att])), 'include_children' => true];
                }
            }
            if ($a['last_minute']) {
                $args['meta_query'][] = ['key' => '_sta_last_minute', 'value' => 1];
            }
            if ($a['first_minute']) {
                $args['meta_query'][] = ['key' => '_sta_first_minute', 'value' => 1];
            }
            if ($a['featured']) {
                $args['meta_query'][] = ['key' => 'is_featured', 'value' => 1];
            }
            if ($a['ids']) {
                $args['post__in'] = array_map('intval', explode(',', $a['ids']));
                $args['orderby'] = 'post__in';
            } else {
                self::apply_order($args, $a['orderby'], $a['order']);
            }
            if ($a['search']) {
                self::apply_filters_from_request($args);
            }
            $q = new WP_Query(apply_filters('sta_list_query', $args, $a));
        }

        if (! $q->have_posts()) {
            return '<div class="sta sta-empty">'.esc_html__('No offers at the moment.', 'seeinside-travel').'</div>';
        }
        STA_Listings::enqueue();
        $cols = max(1, min(6, (int) $a['columns']));
        $html = '<div class="sta sta-l sta-l--grid" style="--l-cols:'.$cols.';--l-cols-t:'.min($cols, 2).';--l-cols-m:1"><div class="sta-l-items">';
        foreach ($q->posts as $p) {
            $card = STA_Render::card($p->ID);
            $html .= $card ? '<div class="sta-l-cell">'.$card.'</div>' : '';
        }
        $html .= '</div>';
        $html .= '</div>';
        if ($a['pagination'] && $q->max_num_pages > 1) {
            $html .= '<nav class="sta sta-pagination">'.paginate_links(['total' => $q->max_num_pages, 'current' => max(1, (int) get_query_var('paged'), (int) ($_GET['sta_page'] ?? 1))]).'</nav>';
        }

        return $html;
    }

    protected static function apply_order(array &$args, string $orderby, string $order): void
    {
        switch ($orderby) {
            case 'price':
                $args['meta_key'] = '_sta_price';
                $args['orderby'] = 'meta_value_num';
                $args['order'] = $order ?: 'ASC';
                break;
            case 'departure':
                $args['meta_key'] = '_sta_date';
                $args['orderby'] = 'meta_value';
                $args['order'] = $order ?: 'ASC';
                break;
            case 'title':   // the order set in the app ("Order on the website") first, then A–Z
                $args['orderby'] = ['menu_order' => 'ASC', 'title' => $order ?: 'ASC'];
                break;
            case 'random':
                $args['orderby'] = 'rand';
                break;
            default:   // menu / date: the order set in the app first, then the newest
                $args['orderby'] = ['menu_order' => 'ASC', 'date' => $order ?: 'DESC'];
        }
    }

    /** Filters from the search form (?sta_q, sta_dest, sta_type, sta_max, sta_lm, sta_month, sta_sort) */
    public static function apply_filters_from_request(array &$args): void
    {
        $g = fn ($k) => isset($_GET[$k]) ? sanitize_text_field(wp_unslash($_GET[$k])) : '';
        if ($g('sta_q')) {
            $args['s'] = $g('sta_q');
        }
        if ($g('sta_dest')) {
            $args['tax_query'][] = ['taxonomy' => 'sta_destination', 'field' => 'slug', 'terms' => sanitize_title($g('sta_dest')), 'include_children' => true];
        }
        if ($g('sta_place')) {
            $args['tax_query'][] = ['taxonomy' => 'sta_place', 'field' => 'slug', 'terms' => sanitize_title($g('sta_place')), 'include_children' => true];
        }
        // categories from the search box (several groups / tour types)
        $list = fn ($k) => array_values(array_filter(array_map(fn ($v) => sanitize_title(wp_unslash((string) $v)), (array) ($_GET[$k] ?? []))));
        if ($list('sta_group')) {
            $args['tax_query'][] = ['taxonomy' => 'sta_group', 'field' => 'slug', 'terms' => $list('sta_group'), 'include_children' => true];
        }
        if ($list('sta_types')) {
            $args['tax_query'][] = ['taxonomy' => 'sta_tour_type', 'field' => 'slug', 'terms' => $list('sta_types')];
        }
        if ($g('sta_min')) {
            $args['meta_query'][] = ['key' => '_sta_price', 'value' => (float) $g('sta_min'), 'compare' => '>=', 'type' => 'NUMERIC'];
        }
        // departure between two dates (any departure; offers synced before 1.9 by their next departure)
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $g('sta_from')) ? $g('sta_from') : '';
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $g('sta_to')) ? $g('sta_to') : '';
        if ($from || $to) {
            $range = [$from ?: '1970-01-01', $to ?: '2999-12-31'];
            $args['meta_query'][] = ['relation' => 'OR',
                ['key' => '_sta_day', 'value' => $range, 'compare' => 'BETWEEN', 'type' => 'DATE'],
                ['key' => '_sta_date', 'value' => $range, 'compare' => 'BETWEEN', 'type' => 'DATE'],
            ];
        }
        if ($g('sta_kind')) {
            $args['tax_query'][] = ['taxonomy' => 'sta_tour_type', 'field' => 'slug', 'terms' => $g('sta_kind')];
        }
        if ($g('sta_max')) {
            $args['meta_query'][] = ['key' => '_sta_price', 'value' => (float) $g('sta_max'), 'compare' => '<=', 'type' => 'NUMERIC'];
        }
        if ($g('sta_lm')) {
            $args['meta_query'][] = ['key' => '_sta_last_minute', 'value' => 1];
        }
        if ($g('sta_month') && preg_match('/^\d{4}-\d{2}$/', $g('sta_month'))) {
            $args['meta_query'][] = ['key' => '_sta_date', 'value' => [$g('sta_month').'-01', $g('sta_month').'-31'], 'compare' => 'BETWEEN'];
        }
        if ($g('sta_sort')) {
            self::apply_order($args, $g('sta_sort'), '');
        }
    }

    /** Search filters also work on the archives of the post types */
    public static function filter_query(WP_Query $q): void
    {
        if (is_admin() || ! $q->is_main_query()) {
            return;
        }
        if ($q->is_post_type_archive(array_values(STA_Schema::TYPES)) || $q->is_tax(array_keys(STA_Schema::taxonomies()))) {
            $args = ['tax_query' => (array) $q->get('tax_query'), 'meta_query' => (array) $q->get('meta_query')];
            self::apply_filters_from_request($args);
            foreach ($args as $k => $v) {
                $q->set($k, $v);
            }
            if (! $q->get('posts_per_page') || $q->get('posts_per_page') == get_option('posts_per_page')) {
                $q->set('posts_per_page', (int) sta_setting('per_page', 12));
            }
            if (! $q->get('orderby')) {   // the order set in the app ("Order on the website"), then the newest
                $q->set('orderby', ['menu_order' => 'ASC', 'date' => 'DESC']);
            }
        }
    }

    public static function sc_slider($atts = []): string
    {
        return STA_Slider::render(is_array($atts) ? $atts : []);
    }

    public static function sc_search($atts = []): string
    {
        $a = shortcode_atts(['types' => 'tour,accommodation,event', 'action' => ''], $atts, 'sta_search');
        $types = array_filter(array_map('trim', explode(',', $a['types'])), fn ($t) => isset(STA_Schema::TYPES[$t]));
        $labels = ['tour' => __('Tours', 'seeinside-travel'), 'accommodation' => __('Hotels', 'seeinside-travel'), 'event' => __('Events', 'seeinside-travel'), 'visa' => __('Visas', 'seeinside-travel')];
        $dests = get_terms(['taxonomy' => 'sta_destination', 'hide_empty' => true]);

        $html = '<form class="sta sta-search" method="get" data-sta-search>';
        if (count($types) > 1) {
            $html .= '<div class="sta-search-tabs">';
            foreach ($types as $i => $t) {
                $html .= '<label><input type="radio" name="sta_t" value="'.esc_attr(get_post_type_archive_link(STA_Schema::TYPES[$t])).'"'.($i === 0 ? ' checked' : '').'><span>'.esc_html($labels[$t]).'</span></label>';
            }
            $html .= '</div>';
        } else {
            $html .= '<input type="hidden" name="sta_t" value="'.esc_attr($a['action'] ?: get_post_type_archive_link(STA_Schema::TYPES[$types[0] ?? 'tour'])).'">';
        }
        $html .= '<div class="sta-search-row">'
            .'<label class="sta-field"><span>'.esc_html__('Where to?', 'seeinside-travel').'</span><select name="sta_dest"><option value="">'.esc_html__('All destinations', 'seeinside-travel').'</option>';
        foreach (is_wp_error($dests) ? [] : $dests as $t) {
            $name = sta_lang() === 'en' ? (get_term_meta($t->term_id, 'name_en', true) ?: $t->name) : $t->name;
            $html .= '<option value="'.esc_attr($t->slug).'"'.selected($_GET['sta_dest'] ?? '', $t->slug, false).'>'.esc_html(($t->parent ? '— ' : '').$name).'</option>';
        }
        $html .= '</select></label>'
            .'<label class="sta-field"><span>'.esc_html__('When?', 'seeinside-travel').'</span><input type="month" name="sta_month" value="'.esc_attr(sanitize_text_field($_GET['sta_month'] ?? '')).'"></label>'
            .'<label class="sta-field"><span>'.esc_html__('Budget up to', 'seeinside-travel').'</span><input type="number" min="0" step="50" name="sta_max" placeholder="€" value="'.esc_attr(sanitize_text_field($_GET['sta_max'] ?? '')).'"></label>'
            .'<label class="sta-check"><input type="checkbox" name="sta_lm" value="1"'.checked(! empty($_GET['sta_lm']), true, false).'> Last minute</label>'
            .'<button class="sta-btn" type="submit">'.esc_html__('Search', 'seeinside-travel').'</button></div></form>';

        return $html;
    }

    public static function sc_flights($atts = []): string
    {
        $f = (get_option('sta_meta', [])['flights'] ?? []);
        // official GOL IBE plugin ("GOL IBE Search Form") installed → its search form with the agency's booking engine
        if (shortcode_exists('iforma-golibe')) {
            return '<div class="sta sta-flights sta-golibe">'.do_shortcode('[iforma-golibe]').'</div>';
        }
        $widget = $f['widget_code'] ?? '';
        if ($widget) {
            // embed code from the flight partner (GOL IBE), set by the agency in SeeInside
            return '<div class="sta sta-flights">'.$widget.'</div>';
        }
        // our search form → results on the agency's GOL IBE site (aviokarti.golibe.com/results?from=…&to=…)
        return STA_Search_Box::shortcode(['tabs' => 'flights']);
    }

    public static function sc_charters($atts = []): string
    {
        $rows = get_option('sta_charters', []);
        if (! $rows) {
            return '<div class="sta sta-empty">'.esc_html__('No charter seats at the moment.', 'seeinside-travel').'</div>';
        }

        return sta_part('charters', ['rows' => $rows]);
    }

    public static function sc_status($atts = []): string
    {
        return sta_part('status', ['kind' => sanitize_key($atts['kind'] ?? 'booking')]);
    }

    public static function sc_destinations($atts = []): string
    {
        $a = shortcode_atts(['taxonomy' => 'sta_destination', 'parent' => '', 'limit' => 12, 'columns' => 4], $atts, 'sta_destinations');
        $args = ['taxonomy' => $a['taxonomy'], 'hide_empty' => true, 'number' => (int) $a['limit']];
        if ($a['parent'] !== '') {
            $parent = get_term_by('slug', $a['parent'], $a['taxonomy']);
            $args['parent'] = $parent ? $parent->term_id : 0;
        }
        $terms = get_terms($args);
        if (is_wp_error($terms) || ! $terms) {
            return '';
        }
        $html = '<div class="sta sta-grid sta-dest-grid" style="--sta-cols:'.(int) $a['columns'].'">';
        foreach ($terms as $t) {
            $img = get_term_meta($t->term_id, 'sta_image', true);
            $name = sta_lang() === 'en' ? (get_term_meta($t->term_id, 'name_en', true) ?: $t->name) : $t->name;
            $html .= '<a class="sta-dest" href="'.esc_url(get_term_link($t)).'"'.($img ? ' style="background-image:url(\''.esc_url($img).'\')"' : '').'><span>'.esc_html($name).'</span><small>'.esc_html(sprintf(_n('%d offer', '%d offers', $t->count, 'seeinside-travel'), $t->count)).'</small></a>';
        }

        return $html.'</div>';
    }

    /* ======================== automatic layout ======================== */

    public static function auto_layout($content)
    {
        if (! is_singular(array_values(STA_Schema::TYPES)) || ! in_the_loop() || ! is_main_query()) {
            return $content;
        }
        $postId = get_the_ID();
        if (! STA_Templates::use_auto_layout(get_post_type($postId), $postId)) {
            return $content;
        }
        remove_filter('the_content', [self::class, 'auto_layout'], 20);
        $html = STA_Render::section('layout', $postId);
        add_filter('the_content', [self::class, 'auto_layout'], 20);

        return $html;
    }

    /** Archive of a post type / destination: our grid with search (classic themes, no builder template) */
    public static function archive_template($template)
    {
        if (! (is_post_type_archive(array_values(STA_Schema::TYPES)) || is_tax(array_keys(STA_Schema::taxonomies())))) {
            return $template;
        }
        if (! STA_Templates::use_auto_archive() || wp_is_block_theme()) {
            return $template;
        }
        $theme = locate_template('seeinside-travel/archive.php');

        return $theme ?: STA_DIR.'templates/archive.php';
    }

    /* ======================== REST bridge to SeeInside ======================== */

    public static function routes(): void
    {
        $ns = 'seeinside-travel/v1';
        register_rest_route($ns, '/booking', ['methods' => 'POST', 'callback' => [self::class, 'r_booking'], 'permission_callback' => '__return_true']);
        register_rest_route($ns, '/visa', ['methods' => 'POST', 'callback' => [self::class, 'r_visa'], 'permission_callback' => '__return_true']);
        register_rest_route($ns, '/quote', ['methods' => 'GET', 'callback' => [self::class, 'r_quote'], 'permission_callback' => '__return_true']);
        register_rest_route($ns, '/terms', ['methods' => 'GET', 'callback' => [self::class, 'r_terms'], 'permission_callback' => '__return_true']);
        register_rest_route($ns, '/availability', ['methods' => 'GET', 'callback' => [self::class, 'r_availability'], 'permission_callback' => '__return_true']);
        register_rest_route($ns, '/available', ['methods' => 'GET', 'callback' => [self::class, 'r_available'], 'permission_callback' => '__return_true']);
        register_rest_route($ns, '/status', ['methods' => 'GET', 'callback' => [self::class, 'r_status'], 'permission_callback' => '__return_true']);
    }

    /** Simple spam protection: hidden field must stay empty, form not sent too fast, max 10 forms per 10 min per visitor */
    protected static function guard(WP_REST_Request $r, bool $checkSpeed = true): ?WP_REST_Response
    {
        if (trim((string) $r->get_param('website')) !== '') {
            return new WP_REST_Response(['ok' => true], 200);   // bots: pretend success
        }
        $ts = (int) $r->get_param('sta_ts');
        if ($checkSpeed && $ts && (microtime(true) * 1000 - $ts) < 1200) {
            return new WP_REST_Response(['message' => __('Please try again.', 'seeinside-travel')], 429);
        }
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
        $key = 'sta_rl_'.md5($ip);
        $n = (int) get_transient($key);
        if ($n >= 10) {
            return new WP_REST_Response(['message' => __('Too many requests. Please call us.', 'seeinside-travel')], 429);
        }
        set_transient($key, $n + 1, 10 * MINUTE_IN_SECONDS);

        return null;
    }

    public static function check(WP_REST_Request $r, bool $checkSpeed = true): ?WP_REST_Response
    {
        return self::guard($r, $checkSpeed);
    }

    public static function pass(array $res): WP_REST_Response
    {
        return self::relay($res);
    }

    protected static function relay(array $res): WP_REST_Response
    {
        [$code, $body] = $res;
        if ($code === 0) {
            return new WP_REST_Response(['message' => __('Booking system is not reachable at the moment. Please call us.', 'seeinside-travel')], 502);
        }

        return new WP_REST_Response($body, $code);
    }

    public static function r_booking(WP_REST_Request $r): WP_REST_Response
    {
        if ($blocked = self::guard($r)) {
            return $blocked;
        }
        $p = $r->get_json_params() ?: $r->get_body_params();
        $allowed = ['type', 'slug', 'charter_id', 'transport_only', 'departure_id', 'departure_place_id', 'with_transport', 'room_id', 'term_id', 'ticket_id', 'date_from', 'date_to', 'adults', 'children', 'children_ages', 'quantity', 'extras', 'customer', 'passengers', 'message', 'payment_method', 'return_url', 'terms_accepted', 'terms_url'];
        $data = array_intersect_key((array) $p, array_flip($allowed));
        $data['locale'] = sta_lang();
        $data['message'] = trim(($data['message'] ?? '')."\n\n[".home_url('/').']');

        $res = STA_Api::post('bookings', $data);
        if ($res[0] === 201) {
            do_action('sta_booking_created', $res[1]['data'] ?? [], $data);
            sta_log('booking '.($res[1]['data']['reference'] ?? '').' ('.($data['type'] ?? '').' '.($data['slug'] ?? '').')');
        }

        return self::relay($res);
    }

    public static function r_visa(WP_REST_Request $r): WP_REST_Response
    {
        if ($blocked = self::guard($r)) {
            return $blocked;
        }
        $fields = [];
        foreach (['visa', 'first_name', 'last_name', 'email', 'phone', 'nationality', 'travel_date', 'express', 'payment_method', 'return_url'] as $k) {
            if ($r->get_param($k) !== null) {
                $fields[$k] = sanitize_text_field((string) $r->get_param($k));
            }
        }
        $fields['locale'] = sta_lang();
        $answers = (array) $r->get_param('answers');
        // name / e-mail / phone are asked once at the top of the form; questionnaires may contain them too
        foreach (['first_name', 'last_name', 'email', 'phone'] as $k) {
            if (! isset($answers[$k]) && isset($fields[$k])) {
                $answers[$k] = $fields[$k];
            }
        }
        $fields['answers'] = array_map(fn ($v) => is_array($v) ? implode(', ', array_map('sanitize_text_field', $v)) : sanitize_textarea_field((string) $v), $answers);

        // uploaded documents (validated again by SeeInside: pdf/jpg/png/webp/heic, max 10 MB)
        $files = [];
        $raw = $_FILES['documents'] ?? null;
        if ($raw && is_array($raw['name'])) {
            foreach ($raw['name'] as $key => $names) {
                $names = (array) $names;
                foreach ($names as $i => $name) {
                    $tmp = is_array($raw['tmp_name'][$key]) ? $raw['tmp_name'][$key][$i] : $raw['tmp_name'][$key];
                    $err = is_array($raw['error'][$key]) ? $raw['error'][$key][$i] : $raw['error'][$key];
                    $size = is_array($raw['size'][$key]) ? $raw['size'][$key][$i] : $raw['size'][$key];
                    if ($err !== UPLOAD_ERR_OK || ! is_uploaded_file($tmp) || $size > 10 * MB_IN_BYTES) {
                        continue;
                    }
                    $check = wp_check_filetype_and_ext($tmp, $name, ['pdf' => 'application/pdf', 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic']);
                    $mime = $check['type'] ?: (str_ends_with(strtolower($name), '.heic') ? 'image/heic' : null);
                    if (! $mime) {
                        continue;
                    }
                    $files['documents['.sanitize_key($key).']'.(is_array($raw['name'][$key]) ? '[]' : '')][] = [$tmp, sanitize_file_name($name), $mime];
                }
            }
        }

        $res = STA_Api::post_multipart('visa-applications', $fields, $files);
        if ($res[0] === 201) {
            sta_log('visa application '.($res[1]['data']['reference'] ?? ''));
        }

        return self::relay($res);
    }

    public static function r_quote(WP_REST_Request $r): WP_REST_Response
    {
        $slug = sanitize_title((string) $r->get_param('slug'));

        return self::relay(STA_Api::get('accommodations/'.$slug.'/quote', array_filter([
            'from' => sanitize_text_field((string) $r->get_param('from')),
            'to' => sanitize_text_field((string) $r->get_param('to')),
            'adults' => (int) $r->get_param('adults') ?: 2,
            'children' => (int) $r->get_param('children'),
        ], fn ($v) => $v !== '' && $v !== null)));
    }

    /** Which hotels are free for the dates (hotel finder) */
    public static function r_available(WP_REST_Request $r): WP_REST_Response
    {
        $q = [];
        foreach (['from', 'to', 'adults', 'children'] as $k) {
            $q[$k] = sanitize_text_field((string) $r->get_param($k));
        }
        $key = 'sta_avl_'.md5(wp_json_encode($q));
        if ($cached = get_transient($key)) {
            return new WP_REST_Response($cached, 200);
        }
        $res = STA_Api::get('accommodations-available', $q, 30);
        if ($res[0] === 200) {
            set_transient($key, $res[1], 5 * MINUTE_IN_SECONDS);
        }

        return self::relay($res);
    }

    public static function r_availability(WP_REST_Request $r): WP_REST_Response
    {
        $slug = sanitize_title((string) $r->get_param('slug'));
        $from = sanitize_text_field((string) $r->get_param('from'));
        $to = sanitize_text_field((string) $r->get_param('to'));
        $key = 'sta_av_'.md5($slug.$from.$to);
        $cached = get_transient($key);
        if ($cached) {
            return new WP_REST_Response($cached, 200);
        }
        $res = STA_Api::get('accommodations/'.$slug.'/availability', ['from' => $from, 'to' => $to]);
        if ($res[0] === 200) {
            set_transient($key, $res[1], 5 * MINUTE_IN_SECONDS);
        }

        return self::relay($res);
    }

    public static function r_terms(WP_REST_Request $r): WP_REST_Response
    {
        $slug = sanitize_title((string) $r->get_param('slug'));
        $key = 'sta_tr_'.md5($slug);
        $cached = get_transient($key);
        if ($cached) {
            return new WP_REST_Response($cached, 200);
        }
        $res = STA_Api::get('accommodations/'.$slug.'/terms');
        if ($res[0] === 200) {
            set_transient($key, $res[1], 2 * MINUTE_IN_SECONDS);
        }

        return self::relay($res);
    }

    public static function r_status(WP_REST_Request $r): WP_REST_Response
    {
        if ($blocked = self::guard($r, false)) {
            return $blocked;
        }
        $ref = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string) $r->get_param('reference')));
        $email = sanitize_email((string) $r->get_param('email'));
        $path = (str_starts_with($ref, 'V') ? 'visa-applications/' : 'bookings/').rawurlencode($ref);

        return self::relay(STA_Api::get($path, ['email' => $email]));
    }
}
