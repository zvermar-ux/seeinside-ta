<?php

defined('ABSPATH') || exit;

/**
 * Pages of a group / destination / place / tour type / accommodation type:
 * [sta_term_header] – banner with photo, title, path (Greece › Lefkada) and description
 * [sta_term_offers] – sub-destinations / places, then the tours and the accommodation of this page
 */
class STA_Term_Page
{
    public static function init(): void
    {
        add_action('init', function () {
            add_shortcode('sta_term_header', [self::class, 'header']);
            add_shortcode('sta_term_offers', [self::class, 'offers']);
        });
        // a photo of the destination / place / group / type chosen in WordPress (Travel → Destinations → edit)
        foreach (['sta_destination', 'sta_place', 'sta_country', 'sta_group', 'sta_tour_type', 'sta_hotel_type', 'sta_event_category', 'sta_offer_type'] as $tax) {
            add_action($tax.'_edit_form_fields', [self::class, 'image_field'], 10, 2);
            add_action('edited_'.$tax, [self::class, 'save_image_field']);
        }
        // the photos of the offers are collected again when an offer changes
        $bump = function ($id = 0) {
            if (! $id || in_array(get_post_type($id), STA_Schema::TYPES, true)) {
                delete_transient('sta_term_imgs_v'.get_option('sta_term_imgs_v', 1));
            }
        };
        add_action('save_post', $bump);
        add_action('deleted_post', $bump);
        add_action('set_object_terms', $bump);
    }

    public static function image_field(WP_Term $t): void
    {
        wp_enqueue_media();
        $v = (string) get_term_meta($t->term_id, 'sta_wp_image', true);
        echo '<tr class="form-field"><th scope="row"><label for="sta_wp_image">'.esc_html__('Photo of the page header', 'seeinside-travel').'</label></th><td>'
            .'<div style="display:flex;gap:8px;align-items:center"><input type="url" id="sta_wp_image" name="sta_wp_image" value="'.esc_attr($v).'" class="regular-text" placeholder="https://…">'
            .'<button type="button" class="button" onclick="var i=document.getElementById(\'sta_wp_image\'),f=wp.media({title:this.textContent,multiple:false,library:{type:\'image\'}});f.on(\'select\',function(){var a=f.state().get(\'selection\').first().toJSON();i.value=a.url;document.getElementById(\'sta_wp_image_p\').src=a.url;document.getElementById(\'sta_wp_image_p\').hidden=false;});f.open();">'.esc_html__('Choose photo', 'seeinside-travel').'</button></div>'
            .'<img id="sta_wp_image_p" src="'.esc_url($v).'" alt="" style="max-width:320px;margin-top:8px;border-radius:8px"'.($v ? '' : ' hidden').'>'
            .'<p class="description">'.esc_html__('Shown on top of the page of this destination / place / group / type. It comes before the photo from SeeInside. Leave it empty to use the photo from SeeInside or a photo of the offers on the page.', 'seeinside-travel').'</p></td></tr>';
    }

    public static function save_image_field(int $termId): void
    {
        if (isset($_POST['sta_wp_image']) && current_user_can('manage_categories')) {   // phpcs:ignore
            $v = esc_url_raw(wp_unslash($_POST['sta_wp_image']));   // phpcs:ignore
            $v ? update_term_meta($termId, 'sta_wp_image', $v) : delete_term_meta($termId, 'sta_wp_image');
        }
    }

    /**
     * Photos of the offers listed on a page (the cover and the gallery of every tour / apartment / visa / event),
     * so a summer page gets summer photos and a winter page winter ones. Cached; null term = all offers of a kind.
     */
    public static function offer_images(?WP_Term $t, string $type = ''): array
    {
        $key = 'sta_term_imgs_v'.get_option('sta_term_imgs_v', 1);   // one cache for all pages
        $all = get_transient($key);
        $all = is_array($all) ? $all : [];
        $k = $t ? $t->taxonomy.':'.$t->term_id : 'type:'.$type;
        if (isset($all[$k])) {
            return $all[$k];
        }
        $args = ['post_status' => 'publish', 'numberposts' => 40, 'fields' => 'ids', 'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => true];
        if ($t) {
            $args['post_type'] = array_values(STA_Schema::TYPES);
            $args['tax_query'] = [['taxonomy' => $t->taxonomy, 'terms' => [$t->term_id], 'include_children' => true]];
        } else {
            $args['post_type'] = STA_Schema::TYPES[$type] ?? array_values(STA_Schema::TYPES);
        }
        $urls = [];
        foreach (get_posts($args) as $id) {
            $d = sta_data($id);
            $own = array_filter(array_merge([(string) get_the_post_thumbnail_url($id, 'full'), (string) ($d['cover_image'] ?? '')], array_map(fn ($g) => is_array($g) ? (string) ($g['url'] ?? '') : (string) $g, (array) ($d['images'] ?? []))));
            foreach (array_slice(array_values(array_unique($own)), 0, 8) as $u) {
                $urls[] = $u;
            }
        }
        $urls = array_values(array_unique($urls));
        $all[$k] = $urls;
        set_transient($key, $all, 12 * HOUR_IN_SECONDS);

        return $urls;
    }

    /** One photo of the offers – the same for the whole day, another one tomorrow */
    public static function offer_image(?WP_Term $t, string $type = ''): string
    {
        $urls = self::offer_images($t, $type);

        return $urls ? $urls[abs(crc32(wp_date('Y-m-d').($t ? $t->term_id : $type))) % count($urls)] : '';
    }

    /** The term of the page (or ?taxonomy=…&term=… in the Elementor editor preview) */
    public static function term(array $a = []): ?WP_Term
    {
        if (! empty($a['taxonomy']) && ! empty($a['term'])) {
            $t = get_term_by('slug', sanitize_title($a['term']), $a['taxonomy']);

            return $t instanceof WP_Term ? $t : null;
        }
        $qo = get_queried_object();
        if ($qo instanceof WP_Term && strpos($qo->taxonomy, 'sta_') === 0) {
            return $qo;
        }
        // Elementor editor: show the first term of the template's taxonomy
        if (! empty($a['preview_tax'])) {
            $first = get_terms(['taxonomy' => $a['preview_tax'], 'hide_empty' => true, 'number' => 1]);

            return $first && ! is_wp_error($first) ? $first[0] : null;
        }

        return null;
    }

    public static function name(WP_Term $t): string
    {
        return sta_lang() === 'en' ? (get_term_meta($t->term_id, 'name_en', true) ?: $t->name) : $t->name;
    }

    public static function header($atts = []): string
    {
        $a = shortcode_atts(['taxonomy' => '', 'term' => '', 'preview_tax' => '', 'height' => 340, 'kind' => '1', 'crumbs' => '1', 'count' => '1', 'desc' => '1', 'image' => '', 'image_mode' => 'fallback',
            'page_type' => '', 'title' => '', 'label' => ''], $atts, 'sta_term_header');
        // listing pages (tours, hotels, apartments, events): the same header with the page title
        if ($a['page_type'] && ! (get_queried_object() instanceof WP_Term)) {
            return self::page_header($a);
        }
        $t = self::term($a);
        if (! $t) {
            return '';
        }
        wp_enqueue_style('sta');
        // photo: chosen in WordPress for this page → from SeeInside → the one in Elementor → a photo of the offers on the page
        $img = (string) (get_term_meta($t->term_id, 'sta_wp_image', true) ?: get_term_meta($t->term_id, 'sta_image', true));
        if ($a['image_mode'] === 'items') {
            $img = self::offer_image($t) ?: $img ?: $a['image'];
        } elseif ($a['image'] && ($a['image_mode'] === 'always' || ! $img)) {
            $img = $a['image'];
        }
        if (! $img) {
            $img = self::offer_image($t);
        }
        $tax = get_taxonomy($t->taxonomy);
        $crumbs = [];
        foreach (array_reverse(get_ancestors($t->term_id, $t->taxonomy)) as $id) {
            $p = get_term($id, $t->taxonomy);
            if ($p instanceof WP_Term) {
                $crumbs[] = '<a href="'.esc_url(get_term_link($p)).'">'.esc_html(self::name($p)).'</a>';
            }
        }
        // a place shows its destination first: Greece › Lefkada › Nikiana
        if ($t->taxonomy === 'sta_place' && ($dest = self::destination_of_place($t))) {
            array_unshift($crumbs, '<a href="'.esc_url(get_term_link($dest)).'">'.esc_html(self::name($dest)).'</a>');
        }
        $desc = term_description($t);

        return '<header class="sta sta-term-head'.($img ? ' has-img' : '').'" style="--th-h:'.max(160, (int) $a['height']).'px'.($img ? ';background-image:url(\''.esc_url($img).'\')' : '').'">'
            .'<div class="sta-term-head-in">'
            .($a['kind'] ? '<span class="sta-term-kind">'.esc_html($tax ? $tax->labels->singular_name : '').'</span>' : '')
            .($crumbs && $a['crumbs'] ? '<nav class="sta-term-crumbs">'.implode(' › ', $crumbs).'</nav>' : '')
            .'<h1>'.esc_html(self::name($t)).'</h1>'
            .($a['count'] ? '<span class="sta-term-count">'.esc_html(sprintf(_n('%d offer', '%d offers', self::count($t), 'seeinside-travel'), self::count($t))).'</span>' : '')
            .'</div></header>'
            .($desc && $a['desc'] ? '<div class="sta sta-term-desc sta-prose">'.wp_kses_post($desc).'</div>' : '');
    }

    /** Labels of the listing pages: badge and what is counted */
    protected static function page_kinds(): array
    {
        return [
            'tour' => __('Travel offer', 'seeinside-travel'), 'accommodation' => __('Accommodation', 'seeinside-travel'),
            'event' => __('Events', 'seeinside-travel'), 'hotels' => __('Hotels', 'seeinside-travel'),
        ];
    }

    /** Photo of the newest offer of a kind (for a listing page without its own photo) */
    protected static function sample_image(string $type): string
    {
        $pt = STA_Schema::TYPES[$type] ?? null;
        if (! $pt) {
            return '';
        }
        $ids = get_posts(['post_type' => $pt, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'meta_query' => [['key' => '_thumbnail_id', 'compare' => 'EXISTS']]]);
        if ($ids) {
            return (string) get_the_post_thumbnail_url($ids[0], 'full');
        }
        foreach (get_posts(['post_type' => $pt, 'post_status' => 'publish', 'numberposts' => 5, 'fields' => 'ids']) as $id) {
            $it = STA_Items::from_post($id);
            if (! empty($it['image'])) {
                return (string) $it['image'];
            }
        }

        return '';
    }

    /** Header of a listing page: same look as the destination / type pages */
    protected static function page_header(array $a): string
    {
        if ($a['page_type'] === 'hotels') {
            return self::hotels_header($a);
        }
        wp_enqueue_style('sta');
        $type = $a['page_type'];
        $pid = (int) get_queried_object_id();
        $img = $a['image_mode'] === 'always' && $a['image'] ? $a['image'] : ((string) get_the_post_thumbnail_url($pid ?: null, 'full') ?: $a['image']);
        if ($a['image_mode'] === 'items' && $type !== 'hotels') {
            $img = self::offer_image(null, $type) ?: $img;
        }
        // no photo chosen: the photo of a hotel (booking system) or of the newest offer of this kind
        if (! $img) {
            $img = $type === 'hotels' ? (string) ((get_option('sta_meta', [])['hotels']['cover'] ?? '') ?: '') : self::sample_image($type);
        }
        $qo = get_queried_object();
        if ($qo instanceof WP_Post_Type) {
            $pid = 0;   // the archive of tours / events (its address can be /aranzmani/)
        }
        $title = $a['title'] ?: ($pid ? get_the_title($pid) : ($qo instanceof WP_Post_Type ? $qo->labels->name : (self::page_kinds()[$type] ?? '')));
        if ($type === 'hotels') {
            $n = array_sum(array_map(fn ($d) => (int) ($d['hotels'] ?? 0), STA_Hotels::destinations()));
        } else {
            $pt = STA_Schema::TYPES[$type] ?? null;
            $n = $pt ? (int) (wp_count_posts($pt)->publish ?? 0) : 0;
        }
        $desc = $pid ? (string) get_post_field('post_excerpt', $pid) : '';

        return '<header class="sta sta-term-head'.($img ? ' has-img' : '').'" style="--th-h:'.max(160, (int) $a['height']).'px'.($img ? ';background-image:url(\''.esc_url($img).'\')' : '').'">'
            .'<div class="sta-term-head-in">'
            .($a['kind'] ? '<span class="sta-term-kind">'.esc_html($a['label'] ?: (self::page_kinds()[$type] ?? '')).'</span>' : '')
            .'<h1>'.esc_html($title).'</h1>'
            .($a['count'] && $n ? '<span class="sta-term-count">'.esc_html(sprintf(_n('%d offer', '%d offers', $n, 'seeinside-travel'), $n)).'</span>' : '')
            .'</div></header>'
            .($desc && $a['desc'] ? '<div class="sta sta-term-desc sta-prose">'.wp_kses_post(wpautop($desc)).'</div>' : '');
    }

    /**
     * Header of the hotels page opened from the menu (?country= / ?destination= / ?zone=): like a destination page –
     * Hotels badge, Greece › Halkidiki, the name, how many hotels, a photo of its best hotel. The plain hotels page stays without a header.
     */
    public static bool $hotels_head = false;

    public static function hotels_header(array $a): string
    {
        $a += ['height' => 340, 'image' => '', 'image_mode' => 'fallback', 'kind' => '1', 'crumbs' => '1', 'count' => '1', 'label' => '', 'title' => ''];
        $country = strtoupper(sanitize_text_field(wp_unslash($_GET['country'] ?? '')));
        $destId = sanitize_text_field(wp_unslash($_GET['destination'] ?? ''));
        $zone = sanitize_text_field(rawurldecode(wp_unslash($_GET['zone'] ?? '')));
        $all = STA_Hotels::destinations();
        // in the Elementor editor: preview with the first region, so the header can be designed
        $editing = class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->preview) && \Elementor\Plugin::$instance->preview->is_preview_mode();
        if ($country === '' && $destId === '' && $editing && $all) {
            $destId = (string) ($all[0]['id'] ?? '');
        }
        $base = STA_Hotels::page_url();
        $crumbs = [];
        $img = '';
        if ($country === '' && $destId === '') {
            // the hotels page itself: all hotels
            $title = (string) ($a['title'] ?? '') ?: __('Hotels', 'seeinside-travel');
            $n = array_sum(array_map(fn ($x) => (int) ($x['hotels'] ?? 0), $all));
        } elseif ($destId !== '') {
            $d = null;
            foreach ($all as $x) {
                if ((string) ($x['id'] ?? '') === $destId) {
                    $d = $x;
                    break;
                }
            }
            if (! $d) {
                $title = __('Hotels', 'seeinside-travel');
                $n = 0;
                $d = ['name' => $title, 'hotels' => 0];
            }
            if (! empty($d['country_code'])) {
                $crumbs[] = '<a href="'.esc_url(add_query_arg('country', $d['country_code'], $base)).'">'.esc_html($d['country'] ?? $d['country_code']).'</a>';
            }
            $title = (string) $d['name'];
            $n = (int) ($d['hotels'] ?? 0);
            $img = (string) ($d['image'] ?? '');
            if ($zone !== '') {
                foreach ((array) ($d['zones'] ?? []) as $z) {
                    if (strcasecmp((string) $z['name'], $zone) === 0) {
                        $crumbs[] = '<a href="'.esc_url(add_query_arg('destination', $destId, $base)).'">'.esc_html($title).'</a>';
                        $title = (string) ($z['label'] ?? $z['name']);
                        $n = (int) ($z['hotels'] ?? 0);
                        $img = (string) ($z['image'] ?? '') ?: $img;
                        break;
                    }
                }
            }
        } else {
            $list = array_values(array_filter($all, fn ($x) => strtoupper((string) ($x['country_code'] ?? '')) === $country));
            $title = (string) ($list[0]['country'] ?? '') ?: __('Hotels', 'seeinside-travel');
            $n = array_sum(array_map(fn ($x) => (int) ($x['hotels'] ?? 0), $list));
            usort($list, fn ($x, $y) => ((int) ($y['hotels'] ?? 0)) <=> ((int) ($x['hotels'] ?? 0)));
            foreach ($list as $x) {
                if (! empty($x['image'])) {
                    $img = (string) $x['image'];
                    break;
                }
            }
        }
        // a photo chosen in Elementor / on the page wins when "always"; otherwise the page photo is the fallback
        if ($a['image_mode'] === 'always' && $a['image']) {
            $img = $a['image'];
        }
        // no photo of its own: the photo of the page, then any hotel photo (the cover of the hotels, any region)
        $img = $img ?: ((string) get_the_post_thumbnail_url((int) get_queried_object_id() ?: null, 'full') ?: (string) $a['image']);
        if (! $img) {
            $img = (string) (get_option('sta_meta', [])['hotels']['cover'] ?? '');
        }
        if (! $img) {
            foreach ($all as $x) {
                if (! empty($x['image'])) {
                    $img = (string) $x['image'];
                    break;
                }
            }
        }
        wp_enqueue_style('sta');
        self::$hotels_head = true;

        return '<header class="sta sta-term-head'.($img ? ' has-img' : '').'" style="--th-h:'.max(160, (int) $a['height']).'px'.($img ? ';background-image:url(\''.esc_url($img).'\')' : '').'">'
            .'<div class="sta-term-head-in">'
            .($a['kind'] ? '<span class="sta-term-kind">'.esc_html($a['label'] ?: __('Hotels', 'seeinside-travel')).'</span>' : '')
            .($crumbs && $a['crumbs'] ? '<nav class="sta-term-crumbs"><a href="'.esc_url($base).'">'.esc_html__('Hotels', 'seeinside-travel').'</a> › '.implode(' › ', $crumbs).'</nav>' : '')
            .'<h1>'.esc_html($title).'</h1>'
            .($a['count'] && $n ? '<span class="sta-term-count">'.esc_html(sprintf(_n('%d hotel', '%d hotels', $n, 'seeinside-travel'), $n)).'</span>' : '')
            .'</div></header>';
    }

    /** List of a listing page: tours / events / apartments with the filters, hotels with the hotel search */
    protected static function page_offers(array $a): string
    {
        $head = fn (string $text) => $a['titles'] && $text !== '' ? '<h2 class="sta-h">'.esc_html($text).'</h2>' : '';
        $type = $a['page_type'];
        $body = match ($type) {
            'accommodation' => STA_Finder::shortcode(['columns' => $a['columns']]),
            'hotels' => STA_Hotels::shortcode(['columns' => $a['columns']]),
            'event' => STA_Offer_Finder::shortcode(['type' => 'event', 'columns' => $a['columns']]),
            default => STA_Offer_Finder::shortcode(['type' => 'tour', 'columns' => $a['columns']]),
        };
        $title = ['tour' => $a['title_tour'], 'accommodation' => $a['title_accommodation'], 'event' => $a['title_event']][$type] ?? '';

        return '<section class="sta sta-term-sec">'.$head((string) $title).$body.'</section>';
    }

    /** Offers on this term and its children (the term count does not include children) */
    protected static function count(WP_Term $t): int
    {
        return (int) (new WP_Query(['post_type' => array_values(STA_Schema::TYPES), 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids',
            'tax_query' => [['taxonomy' => $t->taxonomy, 'terms' => $t->term_id, 'include_children' => true]]]))->found_posts;
    }

    protected static function destination_of_place(WP_Term $place): ?WP_Term
    {
        $top = $place;
        foreach (get_ancestors($place->term_id, 'sta_place') as $id) {
            $top = get_term($id, 'sta_place') ?: $top;
        }
        $remote = (int) get_term_meta($top->term_id, 'sta_destination_id', true);
        if (! $remote) {
            return null;
        }
        $f = get_terms(['taxonomy' => 'sta_destination', 'hide_empty' => false, 'meta_key' => 'sta_id', 'meta_value' => $remote, 'number' => 1]);

        return $f && ! is_wp_error($f) ? $f[0] : null;
    }

    /** Sub-destinations, places of a destination, child places / groups */
    protected static function children(WP_Term $t): array
    {
        $kids = get_terms(['taxonomy' => $t->taxonomy, 'parent' => $t->term_id, 'hide_empty' => false]);
        $kids = is_wp_error($kids) ? [] : $kids;
        if ($t->taxonomy === 'sta_destination' && ($sid = (int) get_term_meta($t->term_id, 'sta_id', true))) {
            $places = get_terms(['taxonomy' => 'sta_place', 'parent' => 0, 'hide_empty' => false, 'meta_key' => 'sta_destination_id', 'meta_value' => $sid]);
            $kids = array_merge($kids, is_wp_error($places) ? [] : $places);
        }

        $kids = array_values(array_filter($kids, fn ($k) => self::count($k) > 0));
        // a group: also the destinations / places chosen for it in SeeInside (Зима 26/27 → Србија, Бугарија …)
        if ($t->taxonomy === 'sta_group') {
            foreach (array_filter((array) get_term_meta($t->term_id, 'sta_menu_dest', true)) as $rid) {
                foreach (['sta_destination', 'sta_place'] as $tax) {
                    $f = get_terms(['taxonomy' => $tax, 'hide_empty' => false, 'meta_key' => 'sta_id', 'meta_value' => (int) $rid, 'number' => 1]);
                    if (is_array($f) && isset($f[0]) && ($tax === 'sta_destination' || self::count($f[0]) > 0)) {
                        $kids[] = $f[0];
                        break;
                    }
                }
            }
            $seen = [];
            $kids = array_values(array_filter($kids, function ($k) use (&$seen) {
                $id = $k->taxonomy.$k->term_id;
                if (isset($seen[$id])) {
                    return false;
                }

                return $seen[$id] = true;
            }));
        }

        return $kids;
    }

    public static function offers($atts = []): string
    {
        $a = shortcode_atts(['taxonomy' => '', 'term' => '', 'preview_tax' => '', 'types' => 'tour,accommodation,event', 'children' => '1', 'columns' => 3, 'limit' => 12,
            'titles' => '1', 'title_accommodation' => '', 'title_tour' => '', 'title_event' => '', 'title_children' => '', 'page_type' => ''], $atts, 'sta_term_offers');
        if ($a['page_type'] && ! (get_queried_object() instanceof WP_Term)) {
            return self::page_offers($a);
        }
        // section title (or none)
        $head = fn (string $text) => $a['titles'] ? '<h2 class="sta-h">'.esc_html($text).'</h2>' : '';
        $t = self::term($a);
        if (! $t) {
            return '';
        }
        wp_enqueue_style('sta');
        $h = '';
        if ($a['children'] && ($kids = self::children($t))) {
            $h .= '<section class="sta sta-term-sec">'.$head($a['title_children'] ?: ($t->taxonomy === 'sta_destination' ? __('Places and regions', 'seeinside-travel') : __('Also here', 'seeinside-travel'))).'<div class="sta-grid sta-dest-grid" style="--sta-cols:4">';
            foreach ($kids as $k) {
                $img = get_term_meta($k->term_id, 'sta_image', true);
                $n = self::count($k);
                $h .= '<a class="sta-dest" href="'.esc_url(add_query_arg(array_filter(['tip' => sanitize_key((string) ($_GET['tip'] ?? '')), 'grupa' => sanitize_title((string) ($_GET['grupa'] ?? ''))]), get_term_link($k))).'"'.($img ? ' style="background-image:url(\''.esc_url($img).'\')"' : '').'><span>'.esc_html(self::name($k)).'</span>'.($n ? '<small>'.esc_html(sprintf(_n('%d offer', '%d offers', $n, 'seeinside-travel'), $n)).'</small>' : '').'</a>';
            }
            $h .= '</div></section>';
        }
        $attr = ['sta_destination' => 'destination', 'sta_place' => 'place', 'sta_group' => 'group', 'sta_tour_type' => 'tour_type', 'sta_event_category' => 'category', 'sta_country' => 'country'][$t->taxonomy] ?? null;
        $types = array_map('trim', explode(',', $a['types']));
        // from the menu: only one kind (?tip=accommodation – "Greece" under Apartments) and / or one group (?grupa=leto-2027)
        $tip = sanitize_key((string) ($_GET['tip'] ?? ''));   // phpcs:ignore
        if (isset(STA_Schema::TYPES[$tip])) {
            $types = [$tip];
        }
        $grupa = sanitize_title(rawurldecode((string) ($_GET['grupa'] ?? '')));   // phpcs:ignore
        $grupa = $grupa !== '' && get_term_by('slug', $grupa, 'sta_group') ? $grupa : '';
        $titles = ['tour' => $a['title_tour'] ?: __('Organized tours', 'seeinside-travel'), 'accommodation' => $a['title_accommodation'] ?: __('Apartments', 'seeinside-travel'), 'event' => $a['title_event'] ?: __('Events', 'seeinside-travel')];
        $slug = rawurldecode($t->slug);
        foreach ($types as $type) {
            $pt = STA_Schema::TYPES[$type] ?? null;
            if (! $pt || ! is_object_in_taxonomy($pt, $t->taxonomy)) {
                continue;
            }
            $has = (new WP_Query(['post_type' => $pt, 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'tax_query' => [['taxonomy' => $t->taxonomy, 'terms' => $t->term_id, 'include_children' => true]]]))->found_posts;
            if (! $has) {
                continue;
            }
            if ($type === 'accommodation') {
                // hotels with the filters on the left, this destination / place / group / type already chosen
                $preset = match ($t->taxonomy) {
                    'sta_destination' => ['destination' => $slug], 'sta_place' => ['place' => $slug], 'sta_hotel_type' => ['type' => $slug], 'sta_group' => ['group' => $slug], default => [],
                };
                $h .= '<section class="sta sta-term-sec">'.$head($titles[$type]).STA_Finder::shortcode($preset + ($grupa ? ['group' => $grupa] : []) + ['columns' => $a['columns']]).'</section>';
                continue;
            }
            if ($type === 'tour' || $type === 'event') {
                // tours / events of this destination, place, group or type – with the same filter column
                $kindTax = $type === 'event' ? 'sta_event_category' : 'sta_tour_type';
                $preset = match ($t->taxonomy) {
                    'sta_destination' => ['destination' => $slug], 'sta_place' => ['place' => $slug], 'sta_group' => ['group' => $slug], $kindTax => ['kind' => $slug], default => [],
                };
                $h .= '<section class="sta sta-term-sec">'.$head($titles[$type]).STA_Offer_Finder::shortcode($preset + ($grupa ? ['group' => $grupa] : []) + ['type' => $type, 'columns' => $a['columns']]).'</section>';
                continue;
            }
            if (! $attr) {
                continue;
            }
            $h .= '<section class="sta sta-term-sec">'.$head($titles[$type])
                .STA_Frontend::sc_list(['type' => $type, $attr => $slug, 'limit' => (int) $a['limit'], 'columns' => (int) $a['columns'], 'pagination' => '1', 'orderby' => $type === 'tour' ? 'departure' : 'date'])
                .'</section>';
        }

        return $h ?: '<div class="sta sta-empty">'.esc_html__('No offers here at the moment.', 'seeinside-travel').'</div>';
    }
}
