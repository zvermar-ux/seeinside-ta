<?php

namespace App\Filament\Pages;

use App\Models\ApiClient;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The website's main menu (WordPress), edited here.
 * Every time the page opens, the menu is loaded fresh from WordPress (a change made there shows here);
 * "Save" sends this version back and WordPress shows it at once.
 */
class WebsiteMenu extends Page
{
    use \App\Filament\Concerns\CustomizableNavigation;

    protected static ?string $navigationIcon = 'heroicon-o-bars-3';

    protected static ?string $navigationGroup = 'settings';

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'website-menu';

    protected static string $view = 'filament.pages.website-menu';

    /** rows in display order: key, id, depth, title, type, object, object_id, url, target, classes, kind, original */
    public array $items = [];

    public array $menus = [];

    public ?int $menuId = null;

    public ?int $clientId = null;

    public ?string $error = null;

    public ?string $siteUrl = null;

    public bool $dirty = false;

    /* add panel */
    public string $addGroup = '';

    public string $addSearch = '';

    /** destinations / places / groups added "only for": '' all | accommodation | tour | event */
    public string $addOnly = '';

    public array $addPick = [];

    /** where new items go: '' = at the end (top level), or the key of the item they go under */
    public string $addParent = '';

    public string $customTitle = '';

    public string $customUrl = '';

    public static function defaultNavigationLabel(): string
    {
        return __('Website menu');
    }

    public function getTitle(): string
    {
        return __('Website menu');
    }

    public static function canAccess(): bool
    {
        $u = Auth::user();

        return $u && ($u->isSuperAdmin() || ($u->agency_id && $u->can('integrations.manage')));
    }

    public function mount(): void
    {
        $this->clientId = $this->clients()->first()?->id;
        $this->load();
    }

    /** Connected WordPress sites of the agency */
    public function clients()
    {
        $u = Auth::user();

        return ApiClient::query()
            ->when(! $u->isSuperAdmin() || $u->agency_id, fn ($q) => $q->where('agency_id', $u->agency_id))
            ->where('is_active', true)->whereNotNull('webhook_url')->orderBy('id')->get();
    }

    public function updatedClientId(): void
    {
        $this->menuId = null;
        $this->load();
    }

    public function updatedMenuId(): void
    {
        $this->load();
    }

    /** Loads the menu fresh from WordPress */
    public function load(): void
    {
        $this->error = null;
        $r = $this->call('menu.get', ['menu_id' => $this->menuId ?: 0]);
        if (! $r) {
            return;
        }
        $this->apply($r);
        $this->dirty = false;
    }

    protected function apply(array $r): void
    {
        $this->menuId = (int) ($r['menu_id'] ?? 0) ?: null;
        $this->menus = (array) ($r['menus'] ?? []);
        // the lists of tours / apartments / pages … can be long: kept on the server, not sent with every click
        $sources = (array) ($r['sources'] ?? []);
        \Illuminate\Support\Facades\Cache::put($this->sourcesKey(), $sources, now()->addHours(6));
        $this->siteUrl = $r['site'] ?? null;
        if ($this->addGroup === '' || ! collect($sources)->firstWhere('key', $this->addGroup)) {
            $this->addGroup = (string) ($sources[0]['key'] ?? '');
        }
        // WordPress items (with parents) → rows in tree order with a depth
        $all = collect((array) ($r['items'] ?? []))->sortBy('order')->values();
        $children = $all->groupBy(fn ($i) => (int) $i['parent']);
        $ids = $all->pluck('id')->flip();
        $rows = [];
        $walk = function (int $parent, int $depth) use (&$walk, &$rows, $children) {
            foreach ($children->get($parent, []) as $i) {
                $rows[] = $this->row($i, $depth);
                $walk((int) $i['id'], $depth + 1);
            }
        };
        $walk(0, 0);
        // items whose parent is missing: at the top
        foreach ($all as $i) {
            if ((int) $i['parent'] && ! $ids->has((int) $i['parent'])) {
                $rows[] = $this->row($i, 0);
            }
        }
        $this->items = $rows;
    }

    protected function row(array $i, int $depth): array
    {
        return [
            'key' => 'w'.$i['id'], 'id' => (int) $i['id'], 'depth' => $depth,
            'title' => (string) $i['title'], 'type' => (string) $i['type'], 'object' => (string) $i['object'], 'object_id' => (int) $i['object_id'],
            'url' => (string) $i['url'], 'target' => (string) ($i['target'] ?? ''), 'classes' => (string) ($i['classes'] ?? ''),
            'kind' => (string) ($i['kind'] ?? ''), 'original' => (string) ($i['original'] ?? ''),
        ] + (isset($i['can_auto']) ? ['can_auto' => (bool) $i['can_auto']] : []);
    }

    protected function sourcesKey(): string
    {
        return 'website-menu-sources:'.Auth::id().':'.$this->clientId;
    }

    public function sources(): array
    {
        $s = \Illuminate\Support\Facades\Cache::get($this->sourcesKey());
        if (! is_array($s) && ($r = $this->call('menu.get', ['menu_id' => $this->menuId ?: 0]))) {
            $s = (array) ($r['sources'] ?? []);
            \Illuminate\Support\Facades\Cache::put($this->sourcesKey(), $s, now()->addHours(6));
        }

        return is_array($s) ? $s : [];
    }

    /* ---------------- editing ---------------- */

    protected function idx(string $key): ?int
    {
        foreach ($this->items as $i => $r) {
            if ($r['key'] === $key) {
                return $i;
            }
        }

        return null;
    }

    /** New rows: at the end, or as the last sub-items of the chosen item ("Add under") */
    protected function insertRows(array $rows): void
    {
        if (! $rows) {
            return;
        }
        $i = $this->addParent !== '' ? $this->idx($this->addParent) : null;
        $this->dirty = true;
        if ($i === null) {
            array_push($this->items, ...array_map(fn ($r) => ['depth' => 0] + $r, $rows));

            return;
        }
        $d = (int) $this->items[$i]['depth'] + 1;
        $this->dispatch('wm-unfold', key: $this->addParent);   // the parent opens so the new items are seen
        array_splice($this->items, $i + $this->block($i), 0, array_map(fn ($r) => ['depth' => $d] + $r, $rows));
    }

    /** Choices for "Add under": every item, indented like the tree */
    public function parentOptions(): array
    {
        $o = [];
        foreach ($this->items as $r) {
            $o[$r['key']] = str_repeat('— ', (int) $r['depth']).$r['title'];
        }

        return $o;
    }

    /** the row and all its sub-items */
    protected function block(int $i): int
    {
        $d = $this->items[$i]['depth'];
        $n = 1;
        while (isset($this->items[$i + $n]) && $this->items[$i + $n]['depth'] > $d) {
            $n++;
        }

        return $n;
    }

    public function moveUp(string $key): void
    {
        $i = $this->idx($key);
        if ($i === null || $i === 0) {
            return;
        }
        $d = $this->items[$i]['depth'];
        // previous sibling (same depth) before it, not crossing the parent
        $j = $i - 1;
        while ($j >= 0 && $this->items[$j]['depth'] > $d) {
            $j--;
        }
        if ($j < 0 || $this->items[$j]['depth'] < $d) {
            return;
        }
        $block = array_splice($this->items, $i, $this->block($i));
        array_splice($this->items, $j, 0, $block);
        $this->dirty = true;
    }

    public function moveDown(string $key): void
    {
        $i = $this->idx($key);
        if ($i === null) {
            return;
        }
        $d = $this->items[$i]['depth'];
        $n = $this->block($i);
        $next = $i + $n;
        if (! isset($this->items[$next]) || $this->items[$next]['depth'] !== $d) {
            return;
        }
        $nextLen = $this->block($next);
        $block = array_splice($this->items, $i, $n);
        array_splice($this->items, $i + $nextLen, 0, $block);
        $this->dirty = true;
    }

    /** → under the item above */
    public function indent(string $key): void
    {
        $i = $this->idx($key);
        if (! $i || $this->items[$i]['depth'] >= 4 || $this->items[$i - 1]['depth'] < $this->items[$i]['depth']) {
            return;
        }
        $n = $this->block($i);
        for ($k = $i; $k < $i + $n; $k++) {
            $this->items[$k]['depth']++;
        }
        $this->dirty = true;
    }

    /** ← one level out */
    public function outdent(string $key): void
    {
        $i = $this->idx($key);
        if ($i === null || $this->items[$i]['depth'] === 0) {
            return;
        }
        $d = $this->items[$i]['depth'];
        $n = $this->block($i);
        // the following siblings become its children (like WordPress), so the order stays as it looks
        $end = $i + $n;
        while (isset($this->items[$end]) && $this->items[$end]['depth'] >= $d) {
            $end++;
        }
        for ($k = $i; $k < $end; $k++) {
            $this->items[$k]['depth'] = $k < $i + $n ? $this->items[$k]['depth'] - 1 : $this->items[$k]['depth'];
        }
        $this->dirty = true;
    }

    public function remove(string $key): void
    {
        $i = $this->idx($key);
        if ($i === null) {
            return;
        }
        // sub-items move one level up instead of disappearing
        $d = $this->items[$i]['depth'];
        $n = $this->block($i);
        for ($k = $i + 1; $k < $i + $n; $k++) {
            $this->items[$k]['depth'] = max($d, $this->items[$k]['depth'] - 1);
        }
        array_splice($this->items, $i, 1);
        $this->dirty = true;
    }

    public function updatedItems(): void
    {
        $this->dirty = true;
    }

    public function addPicked(): void
    {
        $g = collect($this->sources())->firstWhere('key', $this->addGroup);
        if (! $g) {
            return;
        }
        // keys are "k" + id (a bare number made Livewire build a huge list and never matched)
        $picked = array_map(fn ($k) => preg_replace('/^k/', '', (string) $k), array_keys(array_filter($this->addPick)));
        if (! $picked) {
            \Filament\Notifications\Notification::make()->title(__('Tick at least one item first.'))->warning()->send();

            return;
        }
        $added = 0;
        $new = [];
        $only = self::onlyOptions()[$this->addOnly] ?? null;
        foreach ((array) $g['items'] as $it) {
            if (! in_array(self::pickKey($g, $it), $picked, true)) {
                continue;
            }
            $row = [
                'key' => 'n'.Str::random(8), 'id' => 0, 'depth' => 0, 'title' => (string) $it['title'],
                'type' => $it['type'] ?? $g['type'], 'object' => ($it['type'] ?? '') === 'custom' ? 'custom' : ($g['type'] === 'post_type_archive' ? $it['object'] : $g['object']), 'object_id' => ($it['type'] ?? '') === 'custom' ? 0 : (int) $it['id'],
                'url' => (string) ($it['url'] ?? ''), 'target' => '', 'classes' => '', 'kind' => (string) $g['label'], 'original' => (string) $it['title'],
            ];
            // "Greece" only for apartments: a link to the destination page with only its apartments (same design)
            if ($only && $g['type'] === 'taxonomy' && ! empty($it['url'])) {
                $row = ['type' => 'custom', 'object' => 'custom', 'object_id' => 0, 'url' => $it['url'].(str_contains($it['url'], '?') ? '&' : '?').'tip='.$this->addOnly,
                    'kind' => $g['label'].' · '.$only] + $row;
            }
            $new[] = $row;
            $added++;
        }
        $this->insertRows($new);
        $this->addPick = [];
        if ($added) {
            \Filament\Notifications\Notification::make()->title(trans_choice(':count item added to the menu – click „Save to website“.|:count items added to the menu – click „Save to website“.', $added, ['count' => $added]))->success()->send();
        }
        $this->dirty = true;
    }

    public static function onlyOptions(): array
    {
        return ['accommodation' => __('only apartments'), 'tour' => __('only tours'), 'event' => __('only events')];
    }

    /** Key of an item in the "Add to menu" list */
    public static function pickKey(array $g, array $it): string
    {
        if (($it['type'] ?? '') === 'custom') {
            return 'u:'.substr(md5((string) ($it['url'] ?? '')), 0, 10);
        }

        return $g['type'] === 'post_type_archive' ? 'a:'.$it['object'] : (string) $it['id'];
    }

    /** Drag and drop: $key goes before / after $target, at the depth shown by how far right it was dropped */
    public function dropItem(string $key, string $target, string $where, int $depth): void
    {
        $i = $this->idx($key);
        if ($i === null || $key === $target) {
            return;
        }
        $n = $this->block($i);
        $blockKeys = array_column(array_slice($this->items, $i, $n), 'key');
        if (in_array($target, $blockKeys, true)) {
            return;   // not into itself
        }
        $block = array_splice($this->items, $i, $n);
        $j = $this->idx($target);
        if ($j === null) {
            array_splice($this->items, $i, 0, $block);

            return;
        }
        $td = (int) $this->items[$j]['depth'];
        if ($where === 'before') {
            $at = $j;
        } else {
            $at = $depth > $td ? $j + 1 : $j + $this->block($j);
        }
        $prev = $at > 0 ? (int) $this->items[$at - 1]['depth'] : -1;
        $depth = max(0, min($depth, $prev + 1, 4));
        $delta = $depth - (int) $block[0]['depth'];
        foreach ($block as &$r) {
            $r['depth'] = max(0, (int) $r['depth'] + $delta);
        }
        unset($r);
        array_splice($this->items, $at, 0, $block);
        $this->normalize();
        $this->dirty = true;
    }

    /** A row is at most one level deeper than the row above */
    protected function normalize(): void
    {
        $prev = -1;
        foreach ($this->items as &$r) {
            $r['depth'] = max(0, min((int) $r['depth'], $prev + 1));
            $prev = $r['depth'];
        }
        unset($r);
    }

    /** "Destinations automatically" on a group (Summer 2027) or a list (Apartments): the countries and regions with offers fill in by themselves */
    public function toggleAuto(string $key): void
    {
        $i = $this->idx($key);
        if ($i === null) {
            return;
        }
        $cls = array_values(array_filter(preg_split('/\s+/', (string) ($this->items[$i]['classes'] ?? ''))));
        $cls = in_array('sta-auto-dest', $cls, true) ? array_values(array_diff($cls, ['sta-auto-dest'])) : array_merge($cls, ['sta-auto-dest']);
        $this->items[$i]['classes'] = implode(' ', $cls);
        $this->dirty = true;
    }

    public static function canAuto(array $r): bool
    {
        if (isset($r['can_auto'])) {   // WordPress says (also pages with the tours / apartments finder)
            return (bool) $r['can_auto'];
        }

        return ($r['type'] === 'taxonomy' && $r['object'] === 'sta_group') || $r['type'] === 'post_type_archive'
            || ($r['type'] === 'custom' && preg_match('~[?&](zakup|tip|grupa)=~', (string) $r['url']));
    }

    /**
     * The menu as in the agency's plan: Аранжмани · Апартмани (fixed rental / on request) · Лето 2027 (auto destinations)
     * · Зима 26/27 (auto destinations) · Хотели · Настани · Визи (every visa) · Авиобилети · First Minute.
     * Items that exist are kept (with their sub-items); only built here – "Save to website" puts it on the website.
     */
    public function applyPlan(): void
    {
        $sources = collect($this->sources());
        $src = fn (string $key) => collect($sources->firstWhere('key', $key)['items'] ?? []);
        $norm = fn ($t) => mb_strtolower(trim((string) $t));
        // existing top items with their sub-items
        $blocks = [];
        foreach ($this->items as $i => $r) {
            if ((int) $r['depth'] === 0) {
                $blocks[] = array_slice($this->items, $i, $this->block($i));
            }
        }
        $used = [];
        $take = function (string $re, ?string $not = null) use (&$blocks, &$used, $norm) {
            foreach ($blocks as $bi => $b) {
                $t = $norm($b[0]['title']);
                if (! isset($used[$bi]) && preg_match($re, $t) && (! $not || ! preg_match($not, $t))) {
                    $used[$bi] = true;

                    return $b;
                }
            }

            return null;
        };
        // (the given values win over the defaults: before, the link, id and "automatic" mark were lost)
        $new = fn (array $r) => $r + ['key' => 'n'.Str::random(8), 'id' => 0, 'depth' => 0, 'target' => '', 'classes' => '', 'original' => $r['title'], 'object_id' => 0, 'url' => ''];
        $archive = function (string $pt, string $title) use ($src, $new) {
            $a = $src('archives')->first(fn ($x) => ($x['object'] ?? '') === $pt && ($x['type'] ?? '') !== 'custom');

            return $a ? $new(['title' => $title, 'type' => 'post_type_archive', 'object' => $pt, 'url' => (string) ($a['url'] ?? ''), 'kind' => __('List')]) : null;
        };
        $page = function (string $re) use ($src, $new, $norm) {
            $p = $src('page')->first(fn ($x) => preg_match($re, $norm($x['title'])));

            return $p ? $new(['title' => $p['title'], 'type' => 'post_type', 'object' => 'page', 'object_id' => (int) $p['id'], 'url' => (string) ($p['url'] ?? ''), 'kind' => __('Pages')]) : null;
        };
        $group = function (string $re, string $title) use ($src, $new, $norm) {
            // the group with destinations chosen in the app first (an older term of the same name has none)
            $g = $src('sta_group')->filter(fn ($x) => preg_match($re, $norm($x['path'] ?? $x['title'])) && ! str_contains((string) ($x['path'] ?? ''), '›'))
                ->sortByDesc(fn ($x) => (int) ($x['menu_dest'] ?? 0))->first();

            return $g ? $new(['title' => $title ?: $g['title'], 'type' => 'taxonomy', 'object' => 'sta_group', 'object_id' => (int) $g['id'], 'url' => (string) ($g['url'] ?? ''), 'kind' => __('Group'), 'classes' => 'sta-auto-dest']) : null;
        };
        $child = fn (array $r) => ['depth' => 1] + $r;
        $out = [];
        $missing = [];

        // Аранжмани – as they are (the programs under it stay)
        $b = $take('/аранжман|организиран|тури/u');
        $b ??= array_filter([$archive('sta_tour', 'Аранжмани')]);
        if ($b) {
            $b[0]['title'] = 'Аранжмани';
            // "По дестинација": filled by itself (new destinations / places of tours show up), the old fixed links go
            $b = array_values($b);
            $keep = [];
            for ($k = 0; $k < count($b); $k++) {
                $keep[] = $b[$k];
                if ($k && preg_match('/по\s*дестинац/u', $norm($b[$k]['title']))) {
                    $keep[count($keep) - 1]['classes'] = trim(str_replace('sta-auto-dest', '', $b[$k]['classes'] ?? '').' sta-auto-dest');
                    $d = (int) $b[$k]['depth'];
                    while (isset($b[$k + 1]) && (int) $b[$k + 1]['depth'] > $d) {
                        $k++;
                    }
                }
            }
            array_push($out, ...$keep);
        }
        // Апартмани – fixed rental / on request (the apartments page has the filters on the left)
        $b = $take('/апартман|сместув/u', '/барање/u');
        $top = $b[0] ?? $archive('sta_hotel', 'Апартмани');
        if ($top) {
            $top['title'] = 'Апартмани';
            $top['depth'] = 0;
            $out[] = $top;
            foreach ($src('archives')->filter(fn ($x) => ($x['type'] ?? '') === 'custom' && ($x['object'] ?? '') === 'sta_hotel') as $x) {
                $out[] = $child($new(['title' => $x['title'], 'type' => 'custom', 'object' => 'custom', 'url' => (string) $x['url'], 'kind' => __('Custom link')]));
            }
        }
        // Лето / Зима – the destinations with offers fill in by themselves
        foreach ([['/лето|летување|summer/u', 'Лето 2027'], ['/зима|зимување|winter/u', 'Зима 26/27']] as [$re, $title]) {
            $b = $take($re);   // the old item goes; made again from the group, so it surely points to the right one
            if ($g = $group($re, $title)) {
                $out[] = $g;
            } elseif ($b) {
                $b[0]['classes'] = trim(($b[0]['classes'] ?? '').' sta-auto-dest');
                $out[] = $b[0];
            } else {
                $missing[] = $title;
            }
        }
        // Хотели (from the booking system), Настани
        $b = $take('/хотел/u', '/апартман/u') ?? array_filter([$page('/хотел/u')]);
        $this->pushOr($out, $b, $missing, 'Хотели');
        $b = $take('/настан/u') ?? array_filter([$archive('sta_event', 'Настани')]);
        $this->pushOr($out, $b, $missing, 'Настани');
        // Визи – every visa under it, in the order of the app
        $b = $take('/виз/u');
        $top = $b[0] ?? $archive('sta_visa', 'Визи');
        if ($top) {
            $top['depth'] = 0;
            $out[] = $top;
            $have = collect(array_slice($b ?? [], 1))->pluck('object_id')->map(fn ($v) => (int) $v)->all();
            foreach (array_slice($b ?? [], 1) as $r) {
                $out[] = $r;
            }
            foreach ($src('sta_visa') as $v) {
                if (! in_array((int) $v['id'], $have, true)) {
                    $t = trim(preg_replace('/^визи\s+/iu', '', preg_replace('/\s*[–:-].*$/u', '', (string) $v['title'])));
                    $out[] = $child($new(['title' => $t ?: $v['title'], 'type' => 'post_type', 'object' => 'sta_visa', 'object_id' => (int) $v['id'], 'url' => (string) ($v['url'] ?? ''), 'kind' => __('Visa')]));
                }
            }
        }
        // Авиобилети, First Minute
        $b = $take('/авио|билет|flight|летов/u') ?? array_filter([$page('/авио|билет/u')]);
        $this->pushOr($out, $b, $missing, 'Авиобилети');
        $b = $take('/first/u') ?? array_filter([$page('/first/u')]);
        $this->pushOr($out, $b, $missing, 'First Minute');
        // everything else (old items) is left out – only the plan stays
        $removed = [];
        foreach ($blocks as $bi => $b) {
            if (! isset($used[$bi])) {
                $removed[] = $b[0]['title'];
            }
        }

        $this->items = array_values($out);
        $this->normalize();
        $this->dirty = true;
        Notification::make()
            ->title(__('The menu is arranged – check it and click "Save to website".'))
            ->body(trim(($missing ? __('Not found (make it in the app / WordPress first): :list', ['list' => implode(', ', $missing)]) : '')
                .($removed ? ' '.__('Old items left out: :list', ['list' => implode(', ', $removed)]) : '')) ?: null)
            ->{$missing ? 'warning' : 'success'}()->persistent()->send();
    }

    /** Лето 2027 / Зима 26/27 → countries → resorts made in Groups & destinations (also empty ones), as in the plan */
    public function buildStructure(): void
    {
        $client = $this->clientId ? ApiClient::find($this->clientId) : null;
        $agency = $client?->agency_id ?? Auth::user()->agency_id;
        if (! $agency) {
            return;
        }
        $log = (new \App\Services\Website\MenuStructure((int) $agency))->run();
        Notification::make()->title(__('Destinations and groups are ready – they are sent to the website by themselves.'))
            ->body(new \Illuminate\Support\HtmlString($log ? implode('<br>', array_map('e', array_slice($log, 0, 40))).(count($log) > 40 ? '<br>…' : '') : e(__('Everything already existed.'))))
            ->success()->persistent()->send();
    }

    /** Destinations / places / groups with the same name made more times → one (offers and sub-items move to it) */
    public function mergeDuplicates(): void
    {
        $client = $this->clientId ? ApiClient::find($this->clientId) : null;
        $agency = $client?->agency_id ?? Auth::user()->agency_id;
        if (! $agency) {
            return;
        }
        $log = (new \App\Services\Website\GroupMerger((int) $agency))->run();
        Notification::make()->title($log ? __('Duplicates merged – the website gets them by itself.') : __('No duplicates found.'))
            ->body($log ? new \Illuminate\Support\HtmlString(implode('<br>', array_map('e', array_slice($log, 0, 40))).(count($log) > 40 ? '<br>…' : '')) : null)
            ->success()->persistent()->send();
    }

    protected function pushOr(array &$out, ?array $rows, array &$missing, string $name): void
    {
        if ($rows) {
            array_push($out, ...array_values($rows));
        } else {
            $missing[] = $name;
        }
    }

    public function addCustom(): void
    {
        $title = trim($this->customTitle);
        $url = trim($this->customUrl);
        if ($title === '' || $url === '') {
            Notification::make()->title(__('Enter a name and a link.'))->warning()->send();

            return;
        }
        if (! preg_match('~^(https?://|/|#|mailto:|tel:)~i', $url)) {
            $url = 'https://'.$url;
        }
        $this->insertRows([['key' => 'n'.Str::random(8), 'id' => 0, 'depth' => 0, 'title' => $title, 'type' => 'custom', 'object' => 'custom', 'object_id' => 0,
            'url' => $url, 'target' => '', 'classes' => '', 'kind' => __('Custom link'), 'original' => '']]);
        $this->customTitle = $this->customUrl = '';
        $this->dirty = true;
    }

    public function save(): void
    {
        // depth → parent
        $stack = [];
        $out = [];
        foreach ($this->items as $r) {
            $d = (int) $r['depth'];
            $stack = array_slice($stack, 0, $d);
            $out[] = [
                'id' => (int) $r['id'], 'key' => $r['key'], 'parent_key' => $d > 0 ? ($stack[$d - 1] ?? null) : null,
                'title' => $r['title'], 'type' => $r['type'], 'object' => $r['object'], 'object_id' => (int) $r['object_id'],
                'url' => $r['url'], 'target' => $r['target'] ?? '', 'classes' => $r['classes'] ?? '',
            ];
            $stack[$d] = $r['key'];
        }
        $r = $this->call('menu.save', ['data' => ['menu_id' => $this->menuId, 'items' => $out]], 60);
        if (! $r) {
            return;
        }
        $this->apply($r);
        $this->dirty = false;
        Notification::make()->title(__('The menu is saved on the website.'))->success()->send();
    }

    /** Signed call to the plugin (same webhook as the sync) */
    protected function call(string $event, array $extra = [], int $timeout = 30): ?array
    {
        $client = $this->clientId ? ApiClient::find($this->clientId) : null;
        if (! $client || ! $client->webhook_url) {
            $this->error = __('No connected WordPress site. Connect it in Settings → Websites (WordPress).');

            return null;
        }
        $body = json_encode(['event' => $event] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $res = Http::timeout($timeout)->connectTimeout(5)
                ->withHeaders(['X-TA-Signature' => 'sha256='.hash_hmac('sha256', $body, (string) $client->webhook_secret), 'X-TA-Event' => $event])
                ->withBody($body, 'application/json')->post($client->webhook_url);
        } catch (Throwable $e) {
            $this->error = __('The website did not answer: :e', ['e' => Str::limit($e->getMessage(), 160)]);

            return null;
        }
        $j = $res->json();
        if (! is_array($j) || empty($j['ok'])) {
            $this->error = ($j['ignored'] ?? null)
                ? __('Update the SeeInside Travel plugin on the website (version 2.37 or newer) to edit the menu from here.')
                : __('The website answered with an error: :e', ['e' => Str::limit((string) ($j['error'] ?? $res->status()), 200)]);

            return null;
        }

        return $j;
    }

    protected function getViewData(): array
    {
        $sources = $this->sources();
        $g = collect($sources)->firstWhere('key', $this->addGroup);
        $q = mb_strtolower(trim($this->addSearch));
        $list = collect($g['items'] ?? [])->filter(fn ($i) => $q === '' || str_contains(mb_strtolower(($i['path'] ?? '').' '.$i['title']), $q))->take(300)
            ->map(fn ($i) => $i + ['pk' => self::pickKey($g, $i)])->values()->all();

        // the tree: ancestors of every row (to fold), number of sub-items, the parent's name
        $tree = [];
        $stack = [];
        foreach ($this->items as $r) {
            $d = (int) $r['depth'];
            $stack = array_slice($stack, 0, $d);
            $anc = array_column($stack, 'key');
            $tree[$r['key']] = ['anc' => $anc, 'kids' => 0, 'parent' => $stack ? end($stack)['title'] : null];
            if ($stack) {
                $tree[end($stack)['key']]['kids']++;
            }
            $stack[$d] = $r;
        }

        return ['clients' => $this->clients(), 'group' => $g, 'list' => $list, 'tree' => $tree, 'sources' => collect($sources)->map(fn ($s) => ['key' => $s['key'], 'label' => $s['label'], 'n' => count($s['items'] ?? [])])->all()];
    }
}
