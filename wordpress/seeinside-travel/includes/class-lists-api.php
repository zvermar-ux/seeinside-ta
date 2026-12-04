<?php

defined('ABSPATH') || exit;

/**
 * The lists of the website (SeeInside Travel → Lists & cards) edited from the SeeInside app ("Homepage"):
 *  lists.get    → the lists on the homepage (in their order on the page) and all the other lists
 *  lists.search → offers / hotels to pick for a list
 *  lists.save   → texts (MK / EN), the picked offers in their order, how many, the source
 */
class STA_Lists_Api
{
    public static function handle(string $event, array $p): array
    {
        return match ($event) {
            'lists.get' => self::get(),
            'lists.search' => self::search((string) ($p['source'] ?? ''), (string) ($p['q'] ?? '')),
            'lists.save' => self::save((int) ($p['id'] ?? 0), (array) ($p['data'] ?? [])),
            default => ['ok' => false, 'error' => 'unknown'],
        };
    }

    /** Lists used on the homepage, in the order they appear (shortcodes and Elementor widgets) */
    public static function home_ids(): array
    {
        $front = (int) get_option('page_on_front');
        if (! $front) {
            return [];
        }
        $ids = [];
        $scan = function (string $text) use (&$ids) {
            if (preg_match_all('/\[sta_listing[^\]]*?\bid\s*=\s*\\\\?["\']?(\d+)/', $text, $m)) {
                foreach ($m[1] as $id) {
                    $ids[] = (int) $id;
                }
            }
        };
        $el = get_post_meta($front, '_elementor_data', true);
        $data = is_string($el) ? json_decode($el, true) : $el;
        if (is_array($data)) {
            $walk = function (array $nodes) use (&$walk, &$ids, $scan) {
                foreach ($nodes as $n) {
                    if (! is_array($n)) {
                        continue;
                    }
                    if (($n['widgetType'] ?? '') === 'sta-listing' && ! empty($n['settings']['list'])) {
                        $ids[] = (int) $n['settings']['list'];
                    } elseif (! empty($n['settings']) && is_array($n['settings'])) {
                        foreach ($n['settings'] as $v) {
                            if (is_string($v) && str_contains($v, 'sta_listing')) {
                                $scan($v);
                            }
                        }
                    }
                    if (! empty($n['elements'])) {
                        $walk((array) $n['elements']);
                    }
                }
            };
            $walk($data);
        }
        $scan((string) get_post_field('post_content', $front));

        return array_values(array_unique(array_filter($ids)));
    }

    public static function get(): array
    {
        $home = self::home_ids();
        $lists = [];
        foreach (STA_Listings::all() as $id => $raw) {
            $c = STA_Listings::get((int) $id);
            if ($c) {
                $lists[] = self::present($c, in_array((int) $id, $home, true));
            }
        }
        usort($lists, fn ($a, $b) => [$a['home'] ? array_search($a['id'], $home, true) : 999, $a['id']] <=> [$b['home'] ? array_search($b['id'], $home, true) : 999, $b['id']]);
        $sources = [];
        foreach (STA_Items::sources() as $k => [$label, $kind]) {
            if (in_array($kind, ['post', 'api', 'mixed'], true)) {
                $sources[] = ['key' => $k, 'label' => $label];
            }
        }

        return ['ok' => true, 'home' => $home, 'lists' => $lists, 'sources' => $sources, 'site' => home_url('/'), 'front_edit' => (int) get_option('page_on_front') ? admin_url('post.php?post='.(int) get_option('page_on_front').'&action=elementor') : ''];
    }

    protected static function present(array $c, bool $home): array
    {
        $out = [
            'id' => (int) $c['id'], 'name' => (string) $c['name'], 'home' => $home,
            'source' => $c['source'], 'source_label' => STA_Items::label($c['source']), 'kind' => STA_Items::kind($c['source']),
            'layout' => $c['layout'], 'layout_label' => STA_Listings::layouts()[$c['layout']] ?? $c['layout'],
            'limit' => (int) $c['limit'], 'orderby' => (string) $c['orderby'],
            'link_url' => (string) $c['link_url'],
            'pick' => self::items_of($c),
        ];
        foreach (['eyebrow', 'title', 'highlight', 'subtitle', 'link_text'] as $k) {
            $out[$k] = ['mk' => (string) ($c[$k]['mk'] ?? ''), 'en' => (string) ($c[$k]['en'] ?? '')];
        }

        return $out;
    }

    /** The picked offers of a list with name and photo (for the app) */
    protected static function items_of(array $c): array
    {
        $pick = (array) ($c['pick'] ?? []);
        if (! $pick) {
            return [];
        }
        $kind = STA_Items::kind($c['source']);
        $out = [];
        if ($kind === 'post' || $kind === 'mixed') {
            foreach ($pick as $v) {
                $v = (string) $v;
                if ($kind === 'post' || str_starts_with($v, 'p:')) {
                    $id = (int) ($kind === 'post' ? $v : substr($v, 2));
                    if ($id && get_post_status($id)) {
                        $out[] = ['key' => $v, 'title' => get_the_title($id), 'image' => self::thumb($id), 'kind' => self::type_label(get_post_type($id))];
                    }
                } else {
                    $hid = substr($v, 2);
                    $out[] = ['key' => $v, 'title' => (string) ($c['pick_names'][$v] ?? $hid), 'image' => '', 'kind' => __('Hotels (API)', 'seeinside-travel')];
                }
            }
        } elseif ($kind === 'api') {
            foreach ($pick as $v) {
                $out[] = ['key' => (string) $v, 'title' => (string) ($c['pick_names'][$v] ?? $v), 'image' => '', 'kind' => __('Hotels (API)', 'seeinside-travel')];
            }
        }
        // hotels of the booking systems: name and photo from SeeInside
        $api = array_values(array_filter($out, fn ($o) => $o['image'] === '' && ($kind === 'api' || str_starts_with($o['key'], 'h:'))));
        if ($api) {
            $ids = array_map(fn ($o) => $kind === 'api' ? $o['key'] : substr($o['key'], 2), $api);
            $found = [];
            foreach (STA_Items::load('api_hotel', ['ids' => $ids, 'limit' => 100])['items'] as $it) {
                $found[substr((string) $it['key'], 4)] = $it;
            }
            foreach ($out as &$o) {
                $hid = $kind === 'api' ? $o['key'] : (str_starts_with($o['key'], 'h:') ? substr($o['key'], 2) : null);
                if ($hid !== null && isset($found[$hid])) {
                    $o['title'] = $found[$hid]['title'];
                    $o['image'] = (string) $found[$hid]['image'];
                }
            }
            unset($o);
        }

        return $out;
    }

    protected static function thumb(int $id): string
    {
        $u = (string) get_the_post_thumbnail_url($id, 'medium');
        if ($u === '') {
            $it = STA_Items::from_post($id);
            $u = (string) ($it['image'] ?? '');
        }

        return $u;
    }

    protected static function type_label(string $pt): string
    {
        $o = get_post_type_object($pt);

        return $o ? (string) $o->labels->singular_name : $pt;
    }

    /** Offers / hotels to pick, for a list of this source */
    public static function search(string $source, string $q): array
    {
        $kind = STA_Items::kind($source);
        $out = [];
        if ($kind === 'post' || $kind === 'mixed') {
            $types = $kind === 'mixed' ? ['sta_hotel'] : (STA_Items::post_types($source) ?: ['sta_tour']);
            foreach (get_posts(['post_type' => $types, 'post_status' => 'publish', 's' => $q, 'numberposts' => 40, 'orderby' => $q === '' ? 'menu_order' : 'relevance', 'order' => 'ASC', 'suppress_filters' => true]) as $p) {
                $out[] = ['key' => ($kind === 'mixed' ? 'p:' : '').$p->ID, 'title' => $p->post_title, 'image' => self::thumb($p->ID), 'kind' => self::type_label($p->post_type)];
            }
        }
        if ($kind === 'api' || ($kind === 'mixed' && $q !== '')) {
            foreach (STA_Items::load('api_hotel', ['search' => $q, 'limit' => 30, 'api' => []])['items'] as $it) {
                $hid = substr((string) $it['key'], 4);
                $out[] = ['key' => ($kind === 'mixed' ? 'h:' : '').$hid, 'title' => $it['title'].($it['place'] ? ' · '.$it['place'] : ''), 'image' => (string) $it['image'], 'kind' => __('Hotels (API)', 'seeinside-travel')];
            }
        }

        return ['ok' => true, 'items' => $out];
    }

    public static function save(int $id, array $data): array
    {
        $c = STA_Listings::get($id);
        if (! $c) {
            return ['ok' => false, 'error' => 'list not found'];
        }
        $in = $c;
        foreach (['eyebrow', 'title', 'highlight', 'subtitle', 'link_text'] as $k) {
            if (isset($data[$k]) && is_array($data[$k])) {
                $in[$k] = ['mk' => (string) ($data[$k]['mk'] ?? ''), 'en' => (string) ($data[$k]['en'] ?? '')];
            }
        }
        foreach (['link_url', 'limit', 'source', 'name', 'orderby'] as $k) {
            if (array_key_exists($k, $data)) {
                $in[$k] = $data[$k];
            }
        }
        if (array_key_exists('pick', $data)) {
            $in['pick'] = array_values(array_map(fn ($p) => is_array($p) ? (string) ($p['key'] ?? '') : (string) $p, (array) $data['pick']));
            $names = (array) ($c['pick_names'] ?? []);
            foreach ((array) $data['pick'] as $p) {
                if (is_array($p) && ! empty($p['key']) && ! empty($p['title'])) {
                    $names[(string) $p['key']] = (string) $p['title'];
                }
            }
            $in['pick_names'] = $names;
        }
        $clean = STA_Listings::sanitize($in, $c);
        STA_Listings::save($clean);
        do_action('litespeed_purge_all');
        sta_log(sprintf('list #%d "%s" saved from the app', $id, $clean['name']));

        return ['ok' => true, 'list' => self::present(STA_Listings::get($id), in_array($id, self::home_ids(), true))];
    }
}
