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
            .'.main-menu{position:relative}.main-menu ul li.sta-mega{position:static!important}'
            // under the whole menu, centred and never out of the screen
            .'.main-menu ul li.sta-mega>ul.sub-menu{display:flex;flex-wrap:wrap;align-items:flex-start;gap:4px 18px;width:max-content;max-width:min(1040px,94vw);padding:20px 22px;left:50%;right:auto;top:100%;transform:translateX(-50%) scaleY(0)}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li.sta-mega-col{order:2}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li.sta-mega-head{order:1;flex:0 0 100%;width:100%!important;margin:10px 0 2px;padding:10px 4px 0!important;border-top:1px solid rgba(0,0,0,.08)}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li.sta-mega-head>a{color:var(--theme-color,#0d9fd8)!important;pointer-events:none}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li.sta-mega-link{order:0;flex:0 0 100%;width:100%!important;padding:0 4px!important;margin:0}'
                        .'.main-menu ul li.sta-mega>ul.sub-menu>li.sta-mega-link>a{color:var(--theme-color,#0d9fd8)!important}'
            
            .'.main-menu ul li.sta-mega:hover>ul.sub-menu{transform:translateX(-50%) scaleY(1)}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li{width:215px;padding:0 4px}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li>a{font-weight:700}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li>a::after{display:none!important}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li>ul.sub-menu{position:static;visibility:inherit;opacity:1;transform:none;box-shadow:none;background:transparent;margin:0;padding:0 0 8px;min-width:0;width:auto;z-index:auto;left:auto;border:0}'
            .'.main-menu ul li.sta-mega>ul.sub-menu>li>ul.sub-menu a{font-size:14px;line-height:26px;font-weight:400;white-space:nowrap}'
            .'</style>';
        if ((get_option('sta_settings', [])['menu_more'] ?? '1') === '1') {
            // compact header: menu 14px in one row, button and icons close together and never pushed to a new row
            // (what does not fit goes under "⋯ More")
            echo '<style id="sta-head-compact">@media (min-width:1200px){'
                .'.sta-mh-row,.menu-area .row{flex-wrap:nowrap!important}'
                .'.menu-area .row>.col-auto:has(>.main-menu),.sta-mh-row>.col-auto:has(>.main-menu){flex:1 1 auto!important;min-width:0!important;display:flex;justify-content:center}'
                .'.main-menu{min-width:0;max-width:100%}'
                .'.main-menu>ul{display:flex!important;flex-wrap:nowrap!important;white-space:nowrap;align-items:center}'
                .'.main-menu>ul>li{margin:0 11px!important;flex:none}'
                .'.main-menu>ul>li>a{font-size:14px!important}'
                .'.menu-area .row>.col-auto:last-child,.sta-mh-row>.sta-mh-btn-col,.header-button{display:flex!important;align-items:center;flex-wrap:nowrap!important;gap:6px!important;flex:none!important}'
                .'.menu-area .row>.col-auto:last-child>*,.sta-mh-row>.sta-mh-btn-col>*{margin:0!important;flex:none}'
                .'.header-button>*{margin:0!important;flex:none}'
                .'.header-button .th-btn{font-size:14px!important;padding:10px 18px!important;line-height:1.2!important;min-height:0!important}'
                .'.header-button .th-btn img,.header-button .th-btn i{max-height:14px}'
                .'.menu-area .sta-qs-open.is-icon,.menu-area .sta-acc-open,.header-button .sta-qs-open.is-icon,.header-button .sta-acc-open{width:38px!important;height:38px!important;padding:0!important;margin:0!important}'
                .'.menu-area .sta-acc-ini,.header-button .sta-acc-ini{width:30px;height:30px;font-size:.85rem}'
                .'.header-button .sideMenuToggler img{max-width:24px}'
                .'}</style>';
        }
    }

    /** What an auto item lists: post types, group, kind (for the links) and rental */
    public static function filter_of($item): ?array
    {
        $types = array_values(STA_Schema::TYPES);
        // a page with the tours / apartments / events finder (e.g. "По дестинација" → /organizirani-patuvanja/):
        // its destinations link back to that page filtered: ?f_dest=malta&f_place=sliema
        $pid = $item->type === 'post_type' && $item->object === 'page' ? (int) $item->object_id : ($item->type === 'custom' ? url_to_postid((string) $item->url) : 0);
        if ($pid && ($pt = self::finder_of($pid))) {
            parse_str((string) wp_parse_url((string) $item->url, PHP_URL_QUERY), $q0);

            return ['types' => [$pt], 'group' => 0, 'group_slug' => '', 'tip' => (string) array_search($pt, STA_Schema::TYPES, true),
                'zakup' => STA_Finder::contract((string) ($q0['zakup'] ?? '')) ? (string) $q0['zakup'] : '',
                'base' => remove_query_arg(['f_dest', 'f_place', 'f_page'], (string) $item->url)];
        }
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
        // a link to a group page (/grupa/zima-2026-2027/) – same as the group itself
        if ($path !== '' && ($g = self::group_of_path($path))) {
            return ['types' => $types, 'group' => $g->term_id, 'group_slug' => rawurldecode($g->slug), 'tip' => '', 'zakup' => ''];
        }
        if (! empty($q['grupa']) && ($g = get_term_by('slug', sanitize_title((string) $q['grupa']), 'sta_group'))) {
            return ['types' => $types, 'group' => $g->term_id, 'group_slug' => rawurldecode($g->slug), 'tip' => '', 'zakup' => ''];
        }

        return null;
    }

    /** Destinations chosen in SeeInside for a group (also from a group of the same name – an older copy of the term) */
    public static function pins(int $groupId): array
    {
        $p = array_filter((array) get_term_meta($groupId, 'sta_menu_dest', true));
        $g = $p ? null : get_term($groupId, 'sta_group');
        if ($g instanceof WP_Term) {
            foreach ((array) get_terms(['taxonomy' => 'sta_group', 'hide_empty' => false, 'name' => $g->name]) as $o) {
                if ($o instanceof WP_Term && $o->term_id !== $groupId && ($p = array_filter((array) get_term_meta($o->term_id, 'sta_menu_dest', true)))) {
                    break;
                }
            }
        }

        return $p;
    }

    /** The group whose page has this address, or null */
    public static function group_of_path(string $path): ?WP_Term
    {
        $slug = sanitize_title(rawurldecode((string) basename($path)));
        $g = $slug !== '' ? get_term_by('slug', $slug, 'sta_group') : null;
        if (! $g instanceof WP_Term) {
            return null;
        }
        $link = get_term_link($g);

        return ! is_wp_error($link) && untrailingslashit((string) wp_parse_url($link, PHP_URL_PATH)) === $path ? $g : null;
    }

    /** The post type a page lists with its finder ([sta_offer_finder] tours / events, [sta_finder] apartments), or null */
    public static function finder_of(int $pageId): ?string
    {
        static $memo = [];
        if (isset($memo[$pageId])) {
            return $memo[$pageId] ?: null;
        }
        $pt = '';
        foreach (['aranzmani' => 'sta_tour', 'apartmani' => 'sta_hotel', 'nastani' => 'sta_event'] as $key => $type) {
            if ((int) (get_option('sta_pages', [])[$key] ?? 0) === $pageId) {
                $pt = $type;
            }
        }
        if ($pt === '' && get_post_type($pageId) === 'page') {
            $c = (string) get_post_field('post_content', $pageId).' '.(string) get_post_meta($pageId, '_elementor_data', true);
            if (preg_match('/\[sta_offer_finder([^\]]*)\]/', $c, $m)) {
                $pt = preg_match('/type=\\?["\']?event/', $m[1]) ? 'sta_event' : 'sta_tour';
            } elseif (preg_match('/\[sta_finder\b/', $c)) {
                $pt = 'sta_hotel';
            }
        }
        $memo[$pageId] = $pt;

        return $pt ?: null;
    }

    /** [ [term, children:[term…]] … ] – destinations with offers that pass the filter (cached) */
    public static function tree(array $f): array
    {
        $key = 'sta_automenu2_'.get_option('sta_automenu_v', 1).'_'.md5(wp_json_encode($f));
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
        // with offers of this group (their links keep ?grupa=); the chosen ones below may have none – they link to all their offers
        $has = array_fill_keys(array_merge(array_keys($dest), array_keys($places)), true);
        // destinations / places chosen in SeeInside for this group: always shown, also without offers
        $pinned = [];
        $pos = [];
        if ($f['group']) {
            foreach (self::pins((int) $f['group']) as $rid) {
                foreach (['sta_destination', 'sta_place'] as $tax) {
                    $found = get_terms(['taxonomy' => $tax, 'hide_empty' => false, 'meta_key' => 'sta_id', 'meta_value' => (int) $rid, 'number' => 1]);
                    $t = is_array($found) ? ($found[0] ?? null) : null;
                    if (! $t instanceof WP_Term) {
                        continue;
                    }
                    $pos[$t->term_id] ??= count($pos);   // shown in the order chosen in SeeInside
                    if ($tax === 'sta_place') {
                        $places[$t->term_id] = $t;
                        $pinned[$t->term_id] = true;
                        $did = (int) get_term_meta($t->term_id, 'sta_destination_id', true);
                        $d = $did ? get_terms(['taxonomy' => 'sta_destination', 'hide_empty' => false, 'meta_key' => 'sta_id', 'meta_value' => $did, 'number' => 1]) : [];
                        $t = is_array($d) ? ($d[0] ?? null) : null;
                        if (! $t instanceof WP_Term) {
                            break;
                        }
                    }
                    $dest[$t->term_id] = $t;
                    $pos[$t->term_id] ??= count($pos);
                    foreach (get_ancestors($t->term_id, 'sta_destination') as $a) {
                        $p = get_term($a, 'sta_destination');
                        if ($p instanceof WP_Term) {
                            $dest[$p->term_id] = $p;
                        }
                    }
                    break;
                }
            }
        }
        $ord = fn ($t) => [$pos[$t->term_id] ?? 100000, (int) get_term_meta($t->term_id, 'sta_order', true) ?: 10000, $t->name];
        $sort = function (array $list) use ($ord) {
            usort($list, fn ($a, $b) => $ord($a) <=> $ord($b));

            return $list;
        };
        $out = [];
        foreach ($sort(array_filter($dest, fn ($t) => ! $t->parent || ! isset($dest[$t->parent]))) as $top) {
            $kids = array_filter($dest, fn ($t) => (int) $t->parent === (int) $top->term_id);
            // the places of this destination (Ohrid, Pelister …): when it has no regions, or the ones chosen for the group
            $sid = (int) get_term_meta($top->term_id, 'sta_id', true);
            $names = array_map(fn ($t) => mb_strtolower($t->name), $kids);
            foreach ($places as $p) {
                if (! $p->parent && $sid && (int) get_term_meta($p->term_id, 'sta_destination_id', true) === $sid
                    && (! $names || isset($pinned[$p->term_id])) && ! in_array(mb_strtolower($p->name), $names, true)) {
                    $kids[] = $p;
                }
            }
            $out[] = ['term' => $top, 'children' => $sort(array_values($kids)), 'has' => $has];
        }
        set_transient($key, $out, 12 * HOUR_IN_SECONDS);

        return $out;
    }

    public static function link(WP_Term $t, array $f): string
    {
        if (! empty($f['base'])) {   // the finder page, filtered by this destination / place
            $q = ['f_dest' => rawurldecode($t->slug)];
            if ($t->taxonomy === 'sta_place') {
                $did = (int) get_term_meta($t->term_id, 'sta_destination_id', true);
                $d = $did ? get_terms(['taxonomy' => 'sta_destination', 'hide_empty' => false, 'meta_key' => 'sta_id', 'meta_value' => $did, 'number' => 1]) : [];
                $q = array_filter(['f_dest' => is_array($d) && isset($d[0]) ? rawurldecode($d[0]->slug) : '', 'f_place' => rawurldecode($t->slug)]);
            }

            return add_query_arg(array_map('rawurlencode', $q), $f['base']);
        }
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
        $tail = [];   // the added items go after the item's own links (the theme orders sub-items as listed)
        // old fixed destination links under an automatic item (made once, e.g. "По дестинација" › Италија › …) give way to the fresh ones
        $auto = [];
        $drop = [];
        $own = [];
        foreach ($items as $item) {
            // a group with destinations chosen in SeeInside ("Destinations in the website menu") is automatic by itself
            $gid = $item->type === 'taxonomy' && $item->object === 'sta_group' ? (int) $item->object_id
                : ($item->type === 'custom' && ($g = self::group_of_path(untrailingslashit((string) wp_parse_url((string) $item->url, PHP_URL_PATH)))) ? $g->term_id : 0);
            if (! in_array(self::CLS, (array) $item->classes, true) && $gid && self::pins($gid)) {
                $item->classes = array_merge((array) $item->classes, [self::CLS]);
            }
            if (in_array(self::CLS, (array) $item->classes, true)) {
                $auto[(int) $item->ID] = true;
            }
            $p = (int) $item->menu_item_parent;
            if (($p && (isset($auto[$p]) || isset($drop[$p]))) && preg_match('/[?&](f_dest|f_place)=/', (string) $item->url)) {
                $drop[(int) $item->ID] = true;
            } elseif ($p && isset($auto[$p])) {
                $own[$p] = true;
            }
        }
        foreach ($items as $item) {
            if (isset($drop[(int) $item->ID])) {
                continue;
            }
            if (isset($auto[(int) $item->menu_item_parent])) {   // own links of an automatic item (Фиксен закуп …): one row above the countries
                $item->classes = array_merge((array) $item->classes, ['sta-mega-link']);
            }
            $out[] = $item;
            if (! in_array(self::CLS, (array) $item->classes, true) || ! ($f = self::filter_of($item))) {
                continue;
            }
            $tree = self::tree($f);
            if (! $tree) {
                continue;
            }
            $item->classes[] = 'menu-item-has-children';
            // the theme's normal dropdowns (country › its places on hover); side by side only when switched on
            $mega = (get_option('sta_settings', [])['menu_mega'] ?? '0') === '1';
            if ($mega && ! (int) $item->menu_item_parent) {
                $item->classes[] = 'sta-mega';
            }
            $under = (int) $item->ID;
            if ($own[(int) $item->ID] ?? false) {   // own links (Фиксен закуп …): the countries go under "По дестинација", like Аранжмани
                $head = self::fake(++$n, (int) $item->ID, __('By destination', 'seeinside-travel'), (string) $item->url, $mega ? ['sta-mega-head'] : ['menu-item-has-children'], '');
                $tail[] = $head;
                if (! $mega) {
                    $under = (int) $head->ID;
                }
            }
            $current = isset($_SERVER['REQUEST_URI']) ? untrailingslashit((string) wp_parse_url(home_url(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH)) : '';   // phpcs:ignore
            foreach ($tree as $branch) {
                $has = $branch['has'] ?? null;
                // a destination without offers of the group (only chosen for the menu): its page with all its offers
                $lf = fn (WP_Term $t) => $has !== null && ! isset($has[$t->term_id]) ? ['group_slug' => ''] + $f : $f;
                $top = self::fake(++$n, $under, self::name($branch['term']), self::link($branch['term'], $lf($branch['term'])), $branch['children'] ? ['menu-item-has-children', 'sta-mega-col'] : ['sta-mega-col'], $current);
                $tail[] = $top;
                foreach ($branch['children'] as $c) {
                    $tail[] = self::fake(++$n, (int) $top->ID, self::name($c), self::link($c, $lf($c)), [], $current);
                }
            }
        }

        return array_merge($out, $tail);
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
