<?php

defined('ABSPATH') || exit;

/**
 * Old links → new pages (301).
 *  1. manual rules (SeeInside Travel → Redirects): "/old-link/ /new-link/"
 *  2. automatic: the old site's addresses (/st_tour/…, /st_hotel/…, pages, destinations) are matched by the
 *     words in the link to the most similar tour / apartment / page / destination
 *  3. what still can't be found is written to a 404 list in the admin, to be linked by hand
 */
class STA_Redirects
{
    /** old site URL prefix → post types to look in first */
    private const PREFIXES = [
        'st_tour' => ['sta_tour', 'sta_event'], 'st_activity' => ['sta_event', 'sta_tour'], 'tour' => ['sta_tour'], 'tours' => ['sta_tour'],
        'st_hotel' => ['sta_hotel'], 'st_rental' => ['sta_hotel'], 'hotel' => ['sta_hotel'], 'hotels' => ['sta_hotel'], 'rental' => ['sta_hotel'],
        'st_cars' => ['sta_offer'],
    ];

    private const TAXES = ['sta_destination', 'sta_place', 'sta_country', 'sta_tour_type', 'sta_group', 'sta_event_category'];

    public static function init(): void
    {
        add_action('template_redirect', [self::class, 'handle'], 1);
        foreach (['save_post', 'deleted_post', 'created_term', 'edited_term'] as $h) {
            add_action($h, fn () => delete_transient('sta_redirect_index'));
        }
    }

    public static function handle(): void
    {
        if (! is_404() || is_admin() || ! in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            return;
        }
        $path = self::path((string) ($_SERVER['REQUEST_URI'] ?? '/'));
        if ($path === '/' || preg_match('~\.(php|js|css|png|jpe?g|gif|webp|svg|ico|xml|txt|map|woff2?)/?$~i', $path) || str_starts_with($path, '/wp-')) {
            return;
        }
        $target = self::resolve($path);
        if ($target && self::path((string) wp_parse_url($target, PHP_URL_PATH)) !== $path) {
            $q = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
            $q = preg_replace('~(^|&)(fbclid|gclid|_ga|mc_cid|mc_eid)=[^&]*~i', '', $q);
            $q = trim((string) $q, '&');
            wp_redirect($target.($q !== '' && ! str_contains($target, '?') ? '?'.$q : ''), 301, 'SeeInside Travel');
            exit;
        }
        self::log($path);
    }

    /** Where an old link goes (null = nowhere) */
    public static function resolve(string $path): ?string
    {
        $path = self::path($path);
        $rules = self::rules();
        if (isset($rules[$path])) {
            return self::abs($rules[$path]);
        }
        $parts = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));
        if (! $parts) {
            return null;
        }
        $prefixes = self::PREFIXES;
        foreach (array_keys(STA_Schema::post_types()) as $pt) {       // the new site's own addresses (/smestuvanje/…, /aranzmani/…) of removed items
            $prefixes[STA_Post_Types::slug($pt)] ??= [$pt];
        }
        $types = $prefixes[$parts[0]] ?? [];
        $slug = end($parts);
        if (count($parts) > 1 && preg_match('~^(page|\d+)$~', $slug)) {   // /something/page/2/
            $slug = $parts[count($parts) - 2] ?? $slug;
        }
        $hit = self::best($slug, $types);
        if (! $hit && count($parts) > 1 && ! $types) {        // /leto-2027/early-booking/ → try the parent too
            $hit = self::best($parts[count($parts) - 2], []);
        }
        if ($hit) {
            return $hit;
        }
        if ($types && ($dest = self::destination($slug))) {   // removed villa "vila-spiros-agios-nikitas-lefkada" → the Lefkada destination
            return $dest;
        }
        if ($types) {                                          // old tour / hotel that no longer exists → the list of tours / apartments
            return get_post_type_archive_link($types[0]) ?: null;
        }

        return null;
    }

    /** Most similar page by the words in the link */
    private static function best(string $slug, array $types): ?string
    {
        $want = self::tokens($slug);
        $wWant = self::weight($want);
        if ($wWant <= 0) {
            return null;
        }
        $best = null;
        $bestScore = 0.0;
        foreach (self::index() as $c) {
            if ($c['s'] === sanitize_title($slug) && (! $types || in_array($c['t'], $types, true))) {
                return $c['u'];      // the very same slug
            }
            $common = 0.0;
            foreach ($want as $w) {
                foreach ($c['k'] as $k) {
                    if ($w === $k || (strlen($w) >= 5 && strlen($k) >= 5 && (str_starts_with($w, $k) || str_starts_with($k, $w)))) {
                        $common += self::weight([$w]);
                        continue 2;
                    }
                }
            }
            $recall = $common / $wWant;
            if ($recall < 0.6) {
                continue;
            }
            $precision = $common / max(0.01, self::weight($c['k']));
            $score = 0.7 * $recall + 0.3 * min(1, $precision) + ($types && in_array($c['t'], $types, true) ? 0.08 : 0) - ($types && ! in_array($c['t'], $types, true) ? 0.1 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $c['u'];
            }
        }

        return $bestScore >= 0.6 ? $best : null;
    }

    /** Destination / place whose whole name is in the link (longest name wins: "agios nikitas" before "lefkada") */
    private static function destination(string $slug): ?string
    {
        $words = self::tokens($slug);
        $generic = ['ostrov', 'grad', 'oblast', 'regija', 'island', 'town', 'city'];
        $best = null;
        $bestLen = 0;
        foreach (self::index() as $c) {
            if (! in_array($c['t'], ['sta_destination', 'sta_place'], true)) {
                continue;
            }
            $name = array_values(array_diff(self::tokens(str_replace('-', ' ', $c['s'])), $generic));
            if (! $name || array_diff($name, $words)) {
                continue;
            }
            $len = array_sum(array_map('strlen', $name));
            if ($len > $bestLen) {
                $bestLen = $len;
                $best = $c['u'];
            }
        }

        return $best;
    }

    /** Everything a link can lead to: synced content, pages, destinations (cached) */
    private static function index(): array
    {
        $idx = get_transient('sta_redirect_index');
        if (is_array($idx)) {
            return $idx;
        }
        $idx = [];
        $ids = get_posts(['post_type' => array_merge(array_keys(STA_Schema::post_types()), ['page', 'post']), 'post_status' => 'publish', 'numberposts' => 3000, 'fields' => 'ids', 'suppress_filters' => true]);
        foreach ($ids as $id) {
            $p = get_post($id);
            $idx[] = ['u' => get_permalink($p), 't' => $p->post_type, 's' => $p->post_name, 'k' => self::tokens($p->post_name.' '.$p->post_title)];
        }
        $terms = get_terms(['taxonomy' => array_values(array_filter(self::TAXES, 'taxonomy_exists')), 'hide_empty' => false]);
        foreach (is_array($terms) ? $terms : [] as $t) {
            $link = get_term_link($t);
            if (! is_wp_error($link)) {
                $idx[] = ['u' => $link, 't' => $t->taxonomy, 's' => $t->slug, 'k' => self::tokens($t->slug.' '.$t->name)];
            }
        }
        set_transient('sta_redirect_index', $idx, 6 * HOUR_IN_SECONDS);

        return $idx;
    }

    /** Words of a link / title, Cyrillic → Latin, spelling variants folded (ch/č/c, zh/ž/z, cz/c …) */
    public static function tokens(string $s): array
    {
        $s = mb_strtolower(rawurldecode($s));
        $s = strtr($s, ['ш' => 'sh', 'ч' => 'ch', 'ж' => 'zh', 'џ' => 'dz', 'љ' => 'lj', 'њ' => 'nj', 'ќ' => 'k', 'ѓ' => 'g', 'ѕ' => 'dz', 'ј' => 'j', 'х' => 'h', 'ц' => 'c',
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'з' => 'z', 'и' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o',
            'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'ъ' => '', 'ь' => '', 'щ' => 'sht', 'ю' => 'ju', 'я' => 'ja', 'ы' => 'i', 'й' => 'j', 'э' => 'e']);
        $s = remove_accents($s);
        $s = str_replace(['cz', 'dzh', 'kj', 'gj', 'zh', 'ch', 'sh', 'dj', 'tz', 'ks', 'w', 'y'], ['c', 'dz', 'k', 'g', 'z', 'c', 's', 'd', 'c', 'x', 'v', 'i'], $s);
        $words = preg_split('~[^a-z0-9]+~', $s, -1, PREG_SPLIT_NO_EMPTY);
        $stop = ['i', 'vo', 'na', 'so', 'od', 'za', 'do', 'the', 'and', 'of', 'in', 'hotel', 'vila', 'villa', 'apartmani', 'apartments', 'aranzman', 'tura', 'tour'];

        return array_values(array_unique(array_filter($words, fn ($w) => ! in_array($w, $stop, true))));
    }

    private static function weight(array $words): float
    {
        $w = 0.0;
        foreach ($words as $x) {
            $w += ctype_digit($x) ? 0.3 : 1.0;      // years / dates count less (2026 → 2027)
        }

        return $w;
    }

    /** "/Some/Path" → "/some/path/" (decoded, lower case, without the site's subfolder) */
    public static function path(string $uri): string
    {
        $p = (string) wp_parse_url($uri, PHP_URL_PATH);
        $p = mb_strtolower(rawurldecode($p));
        $home = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($home !== '' && str_starts_with($p, $home.'/')) {
            $p = substr($p, strlen($home));
        }

        return '/'.trim($p, '/').($p === '' || $p === '/' ? '' : '/');
    }

    private static function abs(string $target): string
    {
        return preg_match('~^https?://~i', $target) ? $target : home_url('/'.ltrim($target, '/'));
    }

    /** Manual rules: [old path => target] */
    public static function rules(): array
    {
        $out = [];
        foreach (preg_split('~\R~', (string) get_option('sta_redirect_rules', '')) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $bits = preg_split('~\s*(?:→|->|=>|\s)\s*~u', $line, 2);
            if (count($bits) === 2 && $bits[0] !== '' && trim($bits[1]) !== '') {
                $from = preg_match('~^https?://~i', $bits[0]) ? (string) wp_parse_url($bits[0], PHP_URL_PATH) : $bits[0];
                $out[self::path($from)] = trim($bits[1]);
            }
        }

        return $out;
    }

    private static function log(string $path): void
    {
        if (preg_match('~(wp-|xmlrpc|\.env|admin|login|cgi-bin|\.git)~i', $path) || strlen($path) > 300) {
            return;
        }
        $log = get_option('sta_404_log', []);
        $log = is_array($log) ? $log : [];
        $ref = wp_get_raw_referer() ?: '';
        $row = $log[$path] ?? ['n' => 0, 'last' => 0, 'ref' => ''];
        $row['n']++;
        $row['last'] = time();
        if ($ref && ! str_contains($ref, (string) wp_parse_url(home_url(), PHP_URL_HOST))) {
            $row['ref'] = substr($ref, 0, 200);
        }
        $log[$path] = $row;
        if (count($log) > 400) {
            uasort($log, fn ($a, $b) => $b['n'] <=> $a['n']);
            $log = array_slice($log, 0, 300, true);
        }
        update_option('sta_404_log', $log, false);
    }

    /** Admin tab */
    public static function admin_tab(): void
    {
        $test = isset($_GET['sta_test']) ? (string) wp_unslash($_GET['sta_test']) : '';
        echo '<div class="sta-card"><h2>'.esc_html__('Old links → new pages', 'seeinside-travel').'</h2>';
        echo '<p>'.esc_html__('Links of the old site shared on social networks open the matching new page automatically (301 redirect). Tours and apartments of the old site (/st_tour/…, /st_hotel/…), pages and destinations are matched by the words in the link. When nothing similar exists, an old tour / apartment opens the list of tours / apartments.', 'seeinside-travel').'</p>';
        echo '<form method="get"><input type="hidden" name="page" value="seeinside-travel"><input type="hidden" name="tab" value="redirects">';
        echo '<p><label><b>'.esc_html__('Test a link', 'seeinside-travel').'</b><br><input type="text" class="regular-text" name="sta_test" value="'.esc_attr($test).'" placeholder="/st_tour/atina-egina-peloponez/"></label> <button class="button">'.esc_html__('Where does it go?', 'seeinside-travel').'</button></p></form>';
        if ($test !== '') {
            $to = self::resolve($test);
            echo '<p style="font-size:14px">'.esc_html(self::path($test)).' → '.($to ? '<a href="'.esc_url($to).'" target="_blank">'.esc_html(urldecode($to)).'</a>' : '<b style="color:#b32d2e">'.esc_html__('not found – add a rule below', 'seeinside-travel').'</b>').'</p>';
        }
        echo '</div>';

        self::form_start();
        echo '<div class="sta-card"><h2>'.esc_html__('Manual rules', 'seeinside-travel').'</h2>';
        echo '<p>'.esc_html__('One per line: old link, a space, new link. They come before the automatic matching. Example:', 'seeinside-travel').'<br><code>/leto-2027/ /aranzmani/</code><br><code>/novagodina/ https://aries.mk/nova-godina/</code></p>';
        echo '<textarea name="sta_redirect_rules" rows="12" class="large-text code">'.esc_textarea((string) get_option('sta_redirect_rules', '')).'</textarea>';
        echo '<p><button class="button button-primary">'.esc_html__('Save', 'seeinside-travel').'</button></p></div></form>';

        $log = get_option('sta_404_log', []);
        $log = is_array($log) ? $log : [];
        uasort($log, fn ($a, $b) => $b['n'] <=> $a['n']);
        echo '<div class="sta-card"><h2>'.esc_html__('Links still not found (404)', 'seeinside-travel').' ('.count($log).')</h2>';
        if (! $log) {
            echo '<p>'.esc_html__('None so far.', 'seeinside-travel').'</p>';
        } else {
            echo '<p>'.esc_html__('Copy a link into the rules above with its new address. A link that gets a rule disappears from this list.', 'seeinside-travel').'</p>';
            echo '<table class="widefat striped"><thead><tr><th>'.esc_html__('Link', 'seeinside-travel').'</th><th>'.esc_html__('Visits', 'seeinside-travel').'</th><th>'.esc_html__('Last', 'seeinside-travel').'</th><th>'.esc_html__('Came from', 'seeinside-travel').'</th></tr></thead><tbody>';
            $rules = self::rules();
            foreach (array_slice($log, 0, 150, true) as $p => $r) {
                if (isset($rules[$p])) {
                    continue;
                }
                echo '<tr><td><code style="user-select:all">'.esc_html($p).'</code></td><td>'.(int) $r['n'].'</td><td>'.esc_html(wp_date('d.m. H:i', (int) $r['last'])).'</td><td style="max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'.esc_html((string) $r['ref']).'</td></tr>';
            }
            echo '</tbody></table>';
            $url = wp_nonce_url(admin_url('admin-post.php?action=sta_404_clear'), 'sta_404_clear');
            echo '<p><a class="button" href="'.esc_url($url).'">'.esc_html__('Clear the list', 'seeinside-travel').'</a></p>';
        }
        echo '</div>';
    }

    private static function form_start(): void
    {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('sta_save');
        echo '<input type="hidden" name="action" value="sta_save"><input type="hidden" name="tab" value="redirects">';
    }

    public static function save(array $post): void
    {
        update_option('sta_redirect_rules', sanitize_textarea_field(wp_unslash($post['sta_redirect_rules'] ?? '')), false);
    }

    public static function clear(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('403');
        }
        check_admin_referer('sta_404_clear');
        delete_option('sta_404_log');
        wp_safe_redirect(admin_url('admin.php?page=seeinside-travel&tab=redirects'));
        exit;
    }
}
