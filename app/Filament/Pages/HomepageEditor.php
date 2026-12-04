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
 * The homepage of the website edited here: the lists on it (sliders, grids, cards) in their order on the page –
 * their texts (MK / EN) and which offers / hotels they show, in which order. Saved straight to WordPress.
 */
class HomepageEditor extends Page
{
    use \App\Filament\Concerns\CustomizableNavigation;

    protected static ?string $navigationIcon = 'heroicon-o-home-modern';

    protected static ?string $navigationGroup = 'settings';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'website-homepage';

    protected static string $view = 'filament.pages.homepage-editor';

    public ?int $clientId = null;

    public array $lists = [];

    public array $sources = [];

    public ?int $open = null;

    public bool $showOthers = false;

    public array $search = [];

    public array $results = [];

    public array $dirty = [];

    public ?string $error = null;

    public ?string $siteUrl = null;

    public ?string $frontEdit = null;

    public static function defaultNavigationLabel(): string
    {
        return __('Website homepage');
    }

    public function getTitle(): string
    {
        return __('Website homepage');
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

    public function clients()
    {
        $u = Auth::user();

        return ApiClient::query()
            ->when(! $u->isSuperAdmin() || $u->agency_id, fn ($q) => $q->where('agency_id', $u->agency_id))
            ->where('is_active', true)->whereNotNull('webhook_url')->orderBy('id')->get();
    }

    public function updatedClientId(): void
    {
        $this->load();
    }

    public function load(): void
    {
        $this->error = null;
        $r = $this->call('lists.get');
        if (! $r) {
            return;
        }
        $this->lists = (array) ($r['lists'] ?? []);
        $this->sources = (array) ($r['sources'] ?? []);
        $this->siteUrl = $r['site'] ?? null;
        $this->frontEdit = $r['front_edit'] ?? null;
        $this->dirty = [];
        $this->open ??= $this->lists[0]['id'] ?? null;
    }

    protected function idx(int $id): ?int
    {
        foreach ($this->lists as $i => $l) {
            if ((int) $l['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    public function toggle(int $id): void
    {
        $this->open = $this->open === $id ? null : $id;
    }

    public function updatedLists($value, $key): void
    {
        $i = (int) explode('.', (string) $key)[0];
        if (isset($this->lists[$i])) {
            $this->dirty[(int) $this->lists[$i]['id']] = true;
        }
        // another source: the search is for the new kind of offers
        if (str_ends_with((string) $key, '.source')) {
            $this->findFor((int) $this->lists[$i]['id']);
        }
    }

    /** Offers / hotels that can be put into a list */
    public function findFor(int $id): void
    {
        $i = $this->idx($id);
        if ($i === null) {
            return;
        }
        $r = $this->call('lists.search', ['source' => $this->lists[$i]['source'], 'q' => trim((string) ($this->search[$id] ?? ''))], 40);
        $this->error = null;
        $have = array_column((array) $this->lists[$i]['pick'], 'key');
        $this->results[$id] = array_values(array_filter((array) ($r['items'] ?? []), fn ($it) => ! in_array($it['key'], $have, true)));
    }

    public function updatedSearch($value, $key): void
    {
        $this->findFor((int) $key);
    }

    public function addItem(int $id, string $key): void
    {
        $i = $this->idx($id);
        $it = collect($this->results[$id] ?? [])->firstWhere('key', $key);
        if ($i === null || ! $it) {
            return;
        }
        $this->lists[$i]['pick'][] = $it;
        $this->results[$id] = array_values(array_filter($this->results[$id], fn ($x) => $x['key'] !== $key));
        $this->dirty[$id] = true;
    }

    public function removeItem(int $id, string $key): void
    {
        $i = $this->idx($id);
        if ($i === null) {
            return;
        }
        $this->lists[$i]['pick'] = array_values(array_filter($this->lists[$i]['pick'], fn ($x) => $x['key'] !== $key));
        $this->dirty[$id] = true;
    }

    /** Drag and drop of the picked offers: the new order of keys */
    public function reorder(int $id, array $keys): void
    {
        $i = $this->idx($id);
        if ($i === null) {
            return;
        }
        $by = collect($this->lists[$i]['pick'])->keyBy('key');
        $this->lists[$i]['pick'] = collect($keys)->map(fn ($k) => $by->get($k))->filter()->values()->all();
        $this->dirty[$id] = true;
    }

    public function save(int $id): void
    {
        $i = $this->idx($id);
        if ($i === null) {
            return;
        }
        $l = $this->lists[$i];
        $data = ['source' => $l['source'], 'limit' => (int) $l['limit'], 'link_url' => (string) $l['link_url'],
            'pick' => array_map(fn ($p) => ['key' => $p['key'], 'title' => $p['title']], (array) $l['pick'])];
        foreach (['eyebrow', 'title', 'highlight', 'subtitle', 'link_text'] as $k) {
            $data[$k] = (array) $l[$k];
        }
        $r = $this->call('lists.save', ['id' => $id, 'data' => $data], 60);
        if (! $r) {
            Notification::make()->title($this->error ?: __('Not saved.'))->danger()->send();

            return;
        }
        $this->lists[$i] = $r['list'];
        unset($this->dirty[$id]);
        Notification::make()->title(__('Saved – the website shows it now.'))->success()->send();
    }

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
            $this->error = (! is_array($j) || ($j['ignored'] ?? null) || ! array_key_exists('ok', $j))
                ? __('Update the SeeInside Travel plugin on the website (version 2.38 or newer) to edit the homepage from here.')
                : __('The website answered with an error: :e', ['e' => Str::limit((string) ($j['error'] ?? $res->status()), 200)]);

            return null;
        }

        return $j;
    }

    protected function getViewData(): array
    {
        return ['clients' => $this->clients()];
    }
}
