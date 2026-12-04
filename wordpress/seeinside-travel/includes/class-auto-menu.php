<?php

defined('ABSPATH') || exit;

/**
 * Menu items that fill themselves: an item with the CSS class "sta-auto-dest" (set in the app's menu editor:
 * "Destinations automatically") gets the countries / destinations that have offers, with their regions under them:
 *  – on a group (e.g. "Summer 2027"):   Greece › Olympic Riviera, Halkidiki … – only destinations with offers of that group
 *  – on the apartments / tours list:    only destinations with apartments / tours
 *  – on "Fixed rental apartments" etc.: only destinations with those apartments
 * A new destination with offers shows up by itself; the links open the destination page with the same filter.
 */
class STA_Auto_Menu
{
    public const CLS = 'sta-auto-dest';

    public static function init(): void
    {
        add_filter('wp_nav_menu_objects', [self::class, 'expand'], 20, 2);
        add_action('wp_head', [self::class, 'css'], 50);
        $bump = function ($id = 0) {
            if (! $id || in_array(get_post_type($id), STA_Schema::TYPES, true)) {
                update_option('sta_automenu_v', (int) get_option('sta_automenu_v', 1) + 1, false);
            }
        };
        add_action('save_post', $bump);
        add_action('deleted_post', $bump);
        add_action('edited_term', fn () => update_option('sta_automenu_v', (int) get_option('sta_automenu_v', 1) + 1, false));
    }

    /** Desktop: the countries side by side, their destinations listed under them (mobile: the theme's dropdowns) */
    public static function css(): void
    {
        echo '<style id="sta-mega">'
            .'.main-menu ul li.sta-mega>ul.sub-menu{display:flex;flex-wrap:wrap;align-items:flex-start;gap:4px 18px;width:max-content;max-width:min(1040px,94vw);padding:20px 22px;left:50%;transform:translateX(-50%) scaleY(0)}'
            .'.main-menu ul li.sta-mega:hover>ul.sub-menu{transform:translateX(-50%) scaleY(1)}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li{width:215px;padding:0 4px}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li>a{font-weight:700}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li>a::after{display:none!important}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li>ul.sub-menu{position:static;visibility:inherit;opacity:1;transform:none;box-shadow:none;background:transparent;margin:0;padding:0 0 8px;min-width:0;width:auto;z-index:auto;left:auto;border:0}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li>ul.sub-menu a{font-size:14px;line-height:26px;font-weight:400;white-space:nowrap}'
            .'</style>';
    }

    /** What an auto item lists: post types, group, kind (for the links) and rental */
    public static function filter_of($item): ?array
    {
        $types = array_values(STA_Schema::TYPES);
        if ($item->type === 'taxonomy' && $item->object === 'sta_group') {
            $g = get_term((int) $item->object_id, 'sta_group');

            return $g instanceof WP_Term ? ['types' => $types, 'group' => $g->term_id, 'group_slug' => rawurldecode($g->slug), 'tip' => '', 'zakup' => ''] : null;
        }
        if ($item->type === 'post_type_archive' && in_array($item->object, $types, true)) {
            return ['types' => [$item->object], 'group' => 0, 'group_slug' => '', 'tip' => (string) array_search($item->object, STA_Schema::TYPES, true), 'zakup' => ''];
        }
        // a link: /smestuvanje/?zakup=fiksen, /destinacija/x/?tip=accommodation, the address of a list
        $url = (string) $item->url;
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $q);
        $path = untrailingslashit((string) wp_parse_url($url, PHP_URL_PATH));
        foreach (STA_Schema::TYPES as $kind => $pt) {
            $arch = untrailingslashit((string) wp_parse_url((string) get_post_type_archive_link($pt), PHP_URL_PATH));
            if (($arch !== '' && $path === $arch) || ($q['tip'] ?? '') === $kind) {
                return ['types' => [$pt], 'group' => 0, 'group_slug' => '', 'tip' => $kind, 'zakup' => STA_Finder::contract((string) ($q['zakup'] ?? '')) ? (string) $q['zakup'] : ''];
            }
        }
        if (! empty($q['grupa']) && ($g = get_term_by('slug', sanitize_title((string) $q['grupa']), 'sta_group'))) {
            return ['types' => $types, 'group' => $g->term_id, 'group_slug' => rawurldecode($g->slug), 'tip' => '', 'zakup' => ''];
        }

        return null;
    }

    /** [ [term, children:[term…]] … ] – destinations with offers that pass the filter (cached) */
    public static function tree(array $f): array
    {
        $key = 'sta_automenu_'.get_option('sta_automenu_v', 1).'_'.md5(wp_json_encode($f));
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }
        $args = ['post_type' => $f['types'], 'post_status' => 'publish', 'numberposts' => 2000, 'fields' => 'ids', 'suppress_filters' => true];
        if ($f['group']) {
            $args['tax_query'] = [['taxonomy' => 'sta_group', 'terms' => [$f['group']], 'include_children' => true]];
        }
        $ids = get_posts($args);
        if ($f['zakup'] !== '') {
            $want = STA_Finder::contract($f['zakup']);
            $ids = array_values(array_filter($ids, fn ($id) => ((sta_data($id)['contract_type'] ?? 'fixed') === 'on_request' ? 'on_request' : 'fixed') === $want));
        }
        $dest = [];
        $places = [];
        foreach ($ids as $id) {
            foreach ((array) get_the_terms($id, 'sta_destination') as $t) {
                if ($t instanceof WP_Term) {
                    $dest[$t->term_id] = $t;
                    foreach (get_ancestors($t->term_id, 'sta_destination') as $a) {
                        $p = get_term($a, 'sta_destination');
                        if ($p instanceof WP_Term) {
                            $dest[$p->term_id] = $p;
                        }
                    }
                }
            }
            foreach ((array) get_the_terms($id, 'sta_place') as $t) {
                if ($t instanceof WP_Term) {
                    $places[$t->term_id] = $t;
                }
            }
        }
        $ord = fn ($t) => [(int) get_term_meta($t->term_id, 'sta_order', true) ?: 10000, $t->name];
        $sort = function (array $list) use ($ord) {
            usort($list, fn ($a, $b) => $ord($a) <=> $ord($b));

            return $list;
        };
        $out = [];
        foreach ($sort(array_filter($dest, fn ($t) => ! $t->parent || ! isset($dest[$t->parent]))) as $top) {
            $kids = array_filter($dest, fn ($t) => (int) $t->parent === (int) $top->term_id);
            if (! $kids) {   // no regions: the places of this destination (Ohrid, Pelister …)
                $sid = (int) get_term_meta($top->term_id, 'sta_id', true);
                $kids = array_filter($places, fn ($p) => ! $p->parent && $sid && (int) get_term_meta($p->term_id, 'sta_destination_id', true) === $sid);
            }
            $out[] = ['term' => $top, 'children' => $sort(array_values($kids))];
        }
        set_transient($key, $out, 12 * HOUR_IN_SECONDS);

        return $out;
    }

    public static function link(WP_Term $t, array $f): string
    {
        $url = get_term_link($t);

        return is_wp_error($url) ? '#' : add_query_arg(array_filter(['tip' => $f['tip'], 'grupa' => $f['group_slug'], 'zakup' => $f['zakup']]), $url);
    }

    /** Adds the destinations under every auto item (the theme shows them as its dropdown) */
    public static function expand($items, $args)
    {
        if (is_admin()) {
            return $items;
        }
        static $n = 0;
        $out = [];
        foreach ($items as $item) {
            $out[] = $item;
            if (! in_array(self::CLS, (array) $item->classes, true) || ! ($f = self::filter_of($item))) {
                continue;
            }
            $tree = self::tree($f);
            if (! $tree) {
                continue;
            }
            $item->classes[] = 'menu-item-has-children';
            $item->classes[] = 'sta-mega';
            $current = isset($_SERVER['REQUEST_URI']) ? untrailingslashit((string) wp_parse_url(home_url(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH)) : '';   // phpcs:ignore
            foreach ($tree as $branch) {
                $top = self::fake(++$n, (int) $item->ID, self::name($branch['term']), self::link($branch['term'], $f), $branch['children'] ? ['menu-item-has-children', 'sta-mega-col'] : ['sta-mega-col'], $current);
                $out[] = $top;
                foreach ($branch['children'] as $c) {
                    $out[] = self::fake(++$n, (int) $top->ID, self::name($c), self::link($c, $f), [], $current);
                }
            }
        }

        return $out;
    }

    protected static function name(WP_Term $t): string
    {
        return (string) STA_Term_Page::name($t);
    }

    protected static function fake(int $n, int $parent, string $title, string $url, array $classes, string $current): WP_Post
    {
        $id = 900000000 + $n;
        $is = $current !== '' && untrailingslashit((string) wp_parse_url($url, PHP_URL_PATH)) === $current;

        return new WP_Post((object) [
            'ID' => $id, 'db_id' => $id, 'menu_item_parent' => (string) $parent, 'object_id' => (string) $id, 'object' => 'custom', 'type' => 'custom', 'type_label' => '',
            'title' => $title, 'post_title' => $title, 'url' => $url, 'target' => '', 'attr_title' => '', 'description' => '', 'xfn' => '', 'status' => 'publish', 'post_type' => 'nav_menu_item',
            'classes' => array_merge(['menu-item', 'menu-item-type-custom', 'sta-auto-item'], $classes, $is ? ['current-menu-item'] : []),
            'current' => $is, 'current_item_ancestor' => false, 'current_item_parent' => false, 'menu_order' => 0, 'post_parent' => 0, 'filter' => 'raw',
        ]);
    }
}
