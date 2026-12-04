<?php

defined('ABSPATH') || exit;

/**
 * The WordPress menu edited from the SeeInside app (signed webhook events):
 *  menu.get  → the menu as it is now in WordPress (items, tree) + everything that can be added
 *  menu.save → the app's version replaces the items of the menu (order, names, parents, new / removed items)
 * WordPress stays the place the menu lives in: the app always loads it fresh before editing,
 * so a change made in WordPress (Appearance → Menus) shows in the app the next time it is opened.
 */
class STA_Menu_Api
{
    /** Menu the app edits: the one shown in the main location (primary / header), else the SeeInside menu */
    public static function main_menu_id(): int
    {
        $locs = get_nav_menu_locations();
        foreach (['primary', 'primary-menu', 'main-menu', 'main', 'header', 'header-menu', 'menu-1'] as $l) {
            if (! empty($locs[$l]) && wp_get_nav_menu_object($locs[$l])) {
                return (int) $locs[$l];
            }
        }
        foreach ($locs as $id) {
            if ($id && wp_get_nav_menu_object($id)) {
                return (int) $id;
            }
        }
        $m = wp_get_nav_menu_object(__('SeeInside – main menu', 'seeinside-travel'));

        return $m ? (int) $m->term_id : 0;
    }

    public static function get(int $menuId = 0): array
    {
        $menuId = $menuId ?: self::main_menu_id();
        $menus = [];
        $locs = get_nav_menu_locations();
        $reg = get_registered_nav_menus();
        foreach (wp_get_nav_menus() as $m) {
            $where = [];
            foreach ($locs as $l => $id) {
                if ((int) $id === (int) $m->term_id) {
                    $where[] = $reg[$l] ?? $l;
                }
            }
            $menus[] = ['id' => (int) $m->term_id, 'name' => $m->name, 'locations' => $where];
        }
        $items = [];
        foreach ($menuId ? (array) wp_get_nav_menu_items($menuId, ['post_status' => 'any']) : [] as $it) {
            $items[] = [
                'id' => (int) $it->ID,
                'parent' => (int) $it->menu_item_parent,
                'order' => (int) $it->menu_order,
                'title' => html_entity_decode((string) $it->title, ENT_QUOTES, 'UTF-8'),
                'type' => (string) $it->type,                 // post_type | taxonomy | post_type_archive | custom
                'object' => (string) $it->object,
                'object_id' => (int) $it->object_id,
                'url' => (string) $it->url,
                'target' => (string) $it->target,
                'classes' => trim(implode(' ', array_filter((array) $it->classes))),
                'kind' => self::kind_label((string) $it->type, (string) $it->object),
                'original' => html_entity_decode(self::original_title($it), ENT_QUOTES, 'UTF-8'),
                'can_auto' => class_exists('STA_Auto_Menu') && STA_Auto_Menu::filter_of($it) !== null,   // "Destinations automatically" possible
            ];
        }
        usort($items, fn ($a, $b) => $a['order'] <=> $b['order']);

        return ['ok' => true, 'menu_id' => $menuId, 'menus' => $menus, 'items' => $items, 'sources' => self::sources(), 'site' => home_url('/')];
    }

    /** Everything that can be put into the menu, grouped */
    public static function sources(): array
    {
        $out = [];
        $pages = get_posts(['post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 500, 'orderby' => 'title', 'order' => 'ASC', 'suppress_filters' => true]);
        $out[] = ['key' => 'page', 'label' => __('Pages', 'seeinside-travel'), 'type' => 'post_type', 'object' => 'page', 'items' => array_map(fn ($p) => ['id' => $p->ID, 'title' => $p->post_title, 'url' => (string) get_permalink($p)], $pages)];
        $archives = [];
        foreach (STA_Schema::post_types() as $pt => $def) {
            if (! post_type_exists($pt)) {
                continue;
            }
            $archives[] = ['id' => 0, 'object' => $pt, 'title' => $def['plural'], 'url' => (string) get_post_type_archive_link($pt)];
            $posts = get_posts(['post_type' => $pt, 'post_status' => 'publish', 'numberposts' => 1000, 'orderby' => 'title', 'order' => 'ASC', 'suppress_filters' => true]);
            if ($posts) {
                $out[] = ['key' => $pt, 'label' => $def['plural'], 'type' => 'post_type', 'object' => $pt, 'items' => array_map(fn ($p) => ['id' => $p->ID, 'title' => $p->post_title], $posts)];
            }
        }
        // apartments: fixed rental (own / contract) and on request – lists of the apartments page
        $acc = (string) get_post_type_archive_link('sta_hotel');
        if ($acc) {
            $archives[] = ['id' => 0, 'object' => 'sta_hotel', 'type' => 'custom', 'title' => __('Fixed rental apartments', 'seeinside-travel'), 'url' => add_query_arg('zakup', 'fiksen', $acc)];
            $archives[] = ['id' => 0, 'object' => 'sta_hotel', 'type' => 'custom', 'title' => __('Apartments on request', 'seeinside-travel'), 'url' => add_query_arg('zakup', 'na-baranje', $acc)];
        }
        array_unshift($out, ['key' => 'archives', 'label' => __('Lists (all tours, all apartments …)', 'seeinside-travel'), 'type' => 'post_type_archive', 'object' => '', 'items' => $archives]);
        foreach (STA_Schema::taxonomies() as $tax => $def) {
            if (! taxonomy_exists($tax) || $tax === 'sta_amenity') {
                continue;
            }
            $terms = get_terms(['taxonomy' => $tax, 'hide_empty' => false, 'orderby' => 'name']);
            if (! is_array($terms) || ! $terms) {
                continue;
            }
            // hierarchical: "Грција › Халкидики"
            $names = [];
            foreach ($terms as $t) {
                $names[$t->term_id] = $t;
            }
            $path = function ($t) use ($names) {
                $n = [$t->name];
                $guard = 0;
                while ($t->parent && isset($names[$t->parent]) && $guard++ < 6) {
                    $t = $names[$t->parent];
                    array_unshift($n, $t->name);
                }

                return implode(' › ', $n);
            };
            $list = array_map(fn ($t) => ['id' => $t->term_id, 'title' => html_entity_decode($t->name, ENT_QUOTES, 'UTF-8'), 'path' => html_entity_decode($path($t), ENT_QUOTES, 'UTF-8'), 'url' => (string) get_term_link($t),
                'menu_dest' => $tax === 'sta_group' ? count(array_filter((array) get_term_meta($t->term_id, 'sta_menu_dest', true))) : 0], $terms);
            usort($list, fn ($a, $b) => strcmp($a['path'], $b['path']));
            $out[] = ['key' => $tax, 'label' => $def['plural'], 'type' => 'taxonomy', 'object' => $tax, 'items' => $list];
        }
        $cats = get_terms(['taxonomy' => 'category', 'hide_empty' => false]);
        if (is_array($cats) && $cats) {
            $out[] = ['key' => 'category', 'label' => __('Blog categories', 'seeinside-travel'), 'type' => 'taxonomy', 'object' => 'category', 'items' => array_map(fn ($t) => ['id' => $t->term_id, 'title' => html_entity_decode($t->name, ENT_QUOTES, 'UTF-8')], $cats)];
        }

        return $out;
    }

    /**
     * Replace the items of a menu with the app's version.
     * items: [{id (existing item or 0), key, parent_key, title, type, object, object_id, url, target, classes}] in display order.
     */
    public static function save(array $p): array
    {
        $menuId = (int) ($p['menu_id'] ?? 0) ?: self::main_menu_id();
        if (! $menuId || ! wp_get_nav_menu_object($menuId)) {
            return ['ok' => false, 'error' => 'menu not found'];
        }
        $in = array_values(array_filter((array) ($p['items'] ?? []), 'is_array'));
        $existing = [];
        foreach ((array) wp_get_nav_menu_items($menuId, ['post_status' => 'any']) as $it) {
            $existing[(int) $it->ID] = $it;
        }
        $idOfKey = [];
        $keep = [];
        $order = 1;
        // parents come before their children in the list (the app sends it in tree order)
        foreach ($in as $row) {
            $type = in_array($row['type'] ?? '', ['post_type', 'taxonomy', 'post_type_archive', 'custom'], true) ? $row['type'] : 'custom';
            $args = [
                'menu-item-title' => sanitize_text_field((string) ($row['title'] ?? '')),
                'menu-item-type' => $type,
                'menu-item-object' => sanitize_key((string) ($row['object'] ?? ($type === 'custom' ? 'custom' : ''))),
                'menu-item-object-id' => (int) ($row['object_id'] ?? 0),
                'menu-item-url' => $type === 'custom' ? esc_url_raw((string) ($row['url'] ?? '')) : '',
                'menu-item-target' => ($row['target'] ?? '') === '_blank' ? '_blank' : '',
                'menu-item-classes' => sanitize_text_field((string) ($row['classes'] ?? '')),
                'menu-item-parent-id' => (int) ($idOfKey[(string) ($row['parent_key'] ?? '')] ?? 0),
                'menu-item-position' => $order++,
                'menu-item-status' => 'publish',
            ];
            if ($type === 'custom' && $args['menu-item-url'] === '') {
                $args['menu-item-url'] = '#';
            }
            $id = (int) ($row['id'] ?? 0);
            $id = isset($existing[$id]) ? $id : 0;
            $saved = wp_update_nav_menu_item($menuId, $id, $args);
            if (is_wp_error($saved) || ! $saved) {
                continue;
            }
            $keep[(int) $saved] = true;
            $idOfKey[(string) ($row['key'] ?? $saved)] = (int) $saved;
        }
        foreach ($existing as $id => $it) {
            if (! isset($keep[$id])) {
                wp_delete_post($id, true);
            }
        }
        // remember the items for "Update menu" in the plugin, so it does not bring back what was removed
        update_option('sta_menu_edited_in_app', gmdate('c'), false);
        do_action('litespeed_purge_all');
        sta_log(sprintf('menu: saved from the app (%d items)', count($keep)));

        return self::get($menuId);
    }

    private static function kind_label(string $type, string $object): string
    {
        if ($type === 'custom') {
            return __('Custom link', 'seeinside-travel');
        }
        if ($type === 'post_type_archive') {
            return __('List', 'seeinside-travel');
        }
        if ($type === 'taxonomy') {
            $t = get_taxonomy($object);

            return $t ? (string) $t->labels->singular_name : $object;
        }
        $pt = get_post_type_object($object);

        return $pt ? (string) $pt->labels->singular_name : $object;
    }

    private static function original_title($it): string
    {
        if ($it->type === 'post_type') {
            return (string) get_the_title((int) $it->object_id);
        }
        if ($it->type === 'taxonomy') {
            $t = get_term((int) $it->object_id, $it->object);

            return $t && ! is_wp_error($t) ? $t->name : '';
        }
        if ($it->type === 'post_type_archive') {
            $pt = get_post_type_object($it->object);

            return $pt ? (string) $pt->labels->name : '';
        }

        return '';
    }
}
