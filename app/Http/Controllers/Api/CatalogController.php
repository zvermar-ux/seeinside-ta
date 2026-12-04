<?php

namespace App\Http\Controllers\Api;

use App\Enums\GroupType;
use App\Models\Accommodation;
use App\Models\Agency;
use App\Models\Airline;
use App\Models\Amenity;
use App\Models\DeletedRecord;
use App\Models\DeparturePlace;
use App\Models\Event;
use App\Models\Group;
use App\Models\Tour;
use App\Models\VisaType;
use App\Services\Website\CatalogPresenter as P;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;

class CatalogController extends Controller
{
    protected function agencyId(Request $request): int
    {
        return (int) $request->attributes->get('agency_id');
    }

    /** Base query for an agency's published records */
    /** JSON that never breaks on a broken character in a text (copied from Word / a cut emoji): it becomes "�" */
    protected function json(array $data): JsonResponse
    {
        return response()->json($data, 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    protected function published(string $class, Request $request): Builder
    {
        return $class::query()->where('agency_id', $this->agencyId($request))->where('is_active', true);
    }

    protected function paginate(Builder $query, Request $request, callable $map): JsonResponse
    {
        $page = $query->paginate(min(100, max(1, (int) $request->query('per_page', 24))));

        return $this->json([
            'data' => collect($page->items())->map($map)->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    protected function search(Builder $q, ?string $term, array $columns): Builder
    {
        if (filled($term)) {
            $q->where(function ($w) use ($term, $columns) {
                foreach ($columns as $c) {
                    $w->orWhere($c, 'like', '%'.$term.'%');
                }
            });
        }

        return $q;
    }

    /** Lists and settings the website needs for filters and forms */
    public function meta(Request $request): JsonResponse
    {
        $agency = Agency::find($this->agencyId($request));
        $groups = Group::withoutGlobalScopes()->where('agency_id', $agency->id)->where('is_active', true)->orderBy('sort_order')->get();

        return $this->json([
            'agency' => [
                'name' => $agency->name, 'email' => $agency->email, 'phone' => $agency->phone, 'website' => $agency->website,
                'address' => $agency->address, 'city' => $agency->city, 'logo' => P::url($agency->logo), 'currency' => $agency->default_currency,
                'contacts' => $agency->contactsForWebsite(),
            ],
            'slider' => $this->sliderItems($agency->id),
            'flights' => ['search_url' => $agency->flight_search_url, 'widget_code' => $agency->flight_widget_code],
            // online card payment: the default rule per kind of offer (each offer can have its own – payment_policy)
            'payment' => \App\Services\Payments\PaymentPolicy::meta($agency),
            // hotels from booking systems (live prices) – the website shows a hotel search when this is on
            'hotels' => ['enabled' => \App\Services\Hotels\HotelService::enabled($agency->id), 'destinations' => \App\Services\Hotels\HotelService::destinations($agency->id), 'cover' => \App\Services\Hotels\HotelService::cover($agency->id)],
            'destinations' => $groups->where('type', GroupType::Destination)->map(fn ($g) => P::group($g) + ['parent_id' => $g->parent_id, 'image' => P::url($g->image), 'sort_order' => (int) $g->sort_order])->values(),
            'places' => $groups->where('type', GroupType::Place)->map(function ($g) use ($groups) {
                $parent = $g->parent_id ? $groups->firstWhere('id', $g->parent_id) : null;

                return P::group($g) + [
                    'parent_id' => $parent && $parent->type === GroupType::Place ? $parent->id : null,
                    'destination_id' => $g->destinationOfPlace()?->id,
                    'image' => P::url($g->image),
                    'sort_order' => (int) $g->sort_order,
                ];
            })->values(),
            'groups' => $groups->where('type', GroupType::Group)->map(fn ($g) => P::group($g) + ['parent_id' => $g->parent_id, 'image' => P::url($g->image), 'sort_order' => (int) $g->sort_order,
                'menu_destinations' => array_values(array_map('intval', (array) ($g->menu_destination_ids ?? [])))])->values(),
            'departure_places' => DeparturePlace::withoutGlobalScopes()->where('agency_id', $agency->id)->where('is_active', true)->orderBy('sort_order')->get()
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->trAll('name'), 'meeting_point' => $p->meeting_point])->values(),
            'airlines' => Airline::where('is_active', true)->orderBy('name')->get(['id', 'name', 'iata_code', 'is_low_cost']),
            'amenities' => Amenity::where('is_active', true)->orderBy('sort_order')->get()->map(fn ($a) => ['key' => $a->key, 'name' => $a->trAll('name'), 'icon' => $a->icon, 'category' => $a->category])->values(),
            'enums' => [
                'tour_types' => collect(\App\Enums\TourType::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->labels()]),
                'event_categories' => collect(\App\Enums\EventCategory::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->labels()]),
                'accommodation_types' => collect(\App\Enums\AccommodationType::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->labels()]),
                'boards' => collect(\App\Enums\Board::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->labels()]),
                'visa_categories' => collect(\App\Enums\VisaCategory::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->labels()]),
            ],
            'record_types' => \App\Models\RecordType::query()->where('is_active', true)->orderBy('sort_order')->get()
                ->filter(fn ($t) => $agency->hasModule('custom:'.$t->slug))->map(fn ($t) => P::recordType($t))->values(),
            'modules' => collect(['tours', 'events', 'accommodations', 'visas', 'charters', 'reviews', 'live_chat'])->filter(fn ($m) => $agency->hasModule($m))->values(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /** Homepage slider: image, supertitle, title, subtitle and button (MK / EN) */
    public function slider(Request $request): JsonResponse
    {
        return $this->json(['data' => $this->sliderItems($this->agencyId($request))]);
    }

    protected function sliderItems(int $agencyId): array
    {
        $both = fn (\App\Models\SliderImage $s, string $f) => ['mk' => $s->getTranslation($f, 'mk', false) ?: null, 'en' => $s->getTranslation($f, 'en', false) ?: null];

        return \App\Models\SliderImage::withoutGlobalScopes()->where('agency_id', $agencyId)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn ($s) => [
                'id' => $s->id,
                'image' => P::url($s->path),
                'supertitle' => $both($s, 'supertitle'),
                'title' => $both($s, 'title'),
                'subtitle' => $both($s, 'subtitle'),
                'button' => ['label' => $both($s, 'button_label'), 'url' => $s->link, 'new_tab' => (bool) $s->open_in_new_tab],
                'button2' => ['label' => $both($s, 'button2_label'), 'url' => $s->link2],
                'updated_at' => $s->updated_at?->toIso8601String(),
            ])->values()->all();
    }

    /** Approved reviews (same list as /reviews; used by push mode) */
    public function reviews(Request $request): JsonResponse
    {
        return $this->json(['data' => \App\Http\Controllers\Api\ReviewController::items($this->agencyId($request))]);
    }

    /** Live chat widget settings for the website (no secrets) */
    public function chat(Request $request): JsonResponse
    {
        return $this->json(['data' => \App\Services\Ai\ChatConfig::forWebsite($this->agencyId($request))]);
    }

    /** A place and all places under it (Lefkada → Nikiana, Porto Katsiki…) */
    protected function placeWithChildren(int $id): array
    {
        $ids = [$id];
        for ($level = [$id], $i = 0; $level && $i < 5; $i++) {
            $level = Group::withoutGlobalScopes()->whereIn('parent_id', $level)->where('type', GroupType::Place->value)->pluck('id')->all();
            $ids = array_merge($ids, $level);
        }

        return $ids;
    }

    /* ---------------- tours ---------------- */

    public function tours(Request $request): JsonResponse
    {
        $q = $this->published(Tour::class, $request)->with(['destination', 'group', 'placeGroup', 'departures']);
        $this->search($q, $request->query('q'), ['title', 'location', 'country']);
        $q->when($request->query('type'), fn ($q, $v) => $q->where('tour_type', $v))
            ->when($request->query('destination'), fn ($q, $v) => $q->where('destination_id', $v))
            ->when($request->query('place'), fn ($q, $v) => $q->whereIn('place_id', $this->placeWithChildren((int) $v)))
            ->when($request->query('group'), fn ($q, $v) => $q->where('group_id', $v))
            ->when($request->boolean('featured'), fn ($q) => $q->where('is_featured', true))
            ->when($request->boolean('flight'), fn ($q) => $q->where('is_flight', true))
            ->when($request->boolean('last_minute'), fn ($q) => $q->where(fn ($w) => $w->lastMinute()->orWhereHas('departures', fn ($d) => $d->where('is_last_minute', true)->whereDate('start_date', '>=', today()))))
            ->when($request->query('date_from'), fn ($q, $v) => $q->whereHas('departures', fn ($d) => $d->whereDate('start_date', '>=', $v)))
            ->when($request->query('date_to'), fn ($q, $v) => $q->whereHas('departures', fn ($d) => $d->whereDate('start_date', '<=', $v)))
            ->when($request->query('departure_place'), fn ($q, $v) => $q->whereHas('departurePlaceLinks', fn ($d) => $d->where('departure_place_id', $v)))
            ->when($request->query('price_max'), fn ($q, $v) => $q->where('price_from', '<=', $v));

        match ($request->query('sort')) {
            'price' => $q->orderBy('price_from'),
            'newest' => $q->latest(),
            default => $q->orderByDesc('is_featured')->orderBy('sort_order')->latest(),
        };

        return $this->paginate($q, $request, fn (Tour $t) => P::tourSummary($t));
    }

    public function tour(Request $request, string $slug): JsonResponse
    {
        $t = $this->published(Tour::class, $request)->where('slug', $slug)
            ->with(['destination', 'group', 'placeGroup', 'airline', 'days', 'departures', 'extras', 'departurePlaceLinks.departurePlace', 'media'])
            ->firstOrFail();

        return $this->json(['data' => P::tour($t)]);
    }

    /* ---------------- events ---------------- */

    public function events(Request $request): JsonResponse
    {
        $q = $this->published(Event::class, $request);
        $this->search($q, $request->query('q'), ['title', 'performer', 'venue', 'city']);
        $q->when($request->query('category'), fn ($q, $v) => $q->where('category', $v))
            ->when($request->query('city'), fn ($q, $v) => $q->where('city', $v))
            ->when($request->boolean('last_minute'), fn ($q) => $q->lastMinute())
            ->when($request->boolean('featured'), fn ($q) => $q->where('is_featured', true))
            ->when(! $request->boolean('past'), fn ($q) => $q->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '>=', now()->startOfDay())))
            ->orderBy('starts_at');

        return $this->paginate($q, $request, fn (Event $e) => P::eventSummary($e));
    }

    public function event(Request $request, string $slug): JsonResponse
    {
        $e = $this->published(Event::class, $request)->where('slug', $slug)->with(['tickets', 'media', 'tour'])->firstOrFail();

        return $this->json(['data' => P::event($e)]);
    }

    /* ---------------- accommodations ---------------- */

    public function accommodations(Request $request): JsonResponse
    {
        $q = $this->published(Accommodation::class, $request)->with(['destination', 'group', 'placeGroup', 'amenities']);
        $this->search($q, $request->query('q'), ['name', 'place', 'region', 'country']);
        $q->when($request->query('type'), fn ($q, $v) => $q->where('type', $v))
            ->when($request->query('destination'), fn ($q, $v) => $q->where('destination_id', $v))
            ->when($request->query('place'), fn ($q, $v) => $q->whereIn('place_id', $this->placeWithChildren((int) $v)))
            ->when($request->query('group'), fn ($q, $v) => $q->where(fn ($w) => $w->where('group_id', $v)->orWhereJsonContains('extra_group_ids', (int) $v)->orWhereJsonContains('extra_group_ids', (string) $v)))
            ->when($request->query('stars'), fn ($q, $v) => $q->where('stars', '>=', $v))
            ->when($request->query('board'), fn ($q, $v) => $q->whereHas('rooms', fn ($r) => $r->where('board', $v)))
            ->when($request->query('amenities'), fn ($q, $v) => collect(explode(',', $v))->each(fn ($k) => $q->whereHas('amenities', fn ($a) => $a->where('key', trim($k)))))
            ->when($request->boolean('last_minute'), fn ($q) => $q->lastMinute())
            ->when($request->boolean('featured'), fn ($q) => $q->where('is_featured', true))
            ->when($request->query('price_max'), fn ($q, $v) => $q->where('price_from', '<=', $v));

        match ($request->query('sort')) {
            'price' => $q->orderBy('price_from'),
            'stars' => $q->orderByDesc('stars'),
            default => $q->orderByDesc('is_featured')->orderBy('sort_order')->orderBy('name'),
        };

        return $this->paginate($q, $request, fn (Accommodation $a) => P::accommodationSummary($a));
    }

    public function accommodation(Request $request, string $slug): JsonResponse
    {
        $a = $this->published(Accommodation::class, $request)->where('slug', $slug)
            ->with(['destination', 'group', 'placeGroup', 'amenities', 'rooms.rates', 'rooms.media', 'media'])->firstOrFail();

        return $this->json(['data' => P::accommodation($a)]);
    }

    /** Price for a stay: ?from=2026-07-01&to=2026-07-08&adults=2&children=1 */
    public function quote(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'from' => 'required|date|after_or_equal:today',
            'to' => 'required|date|after:from',
            'adults' => 'integer|min:1|max:12',
            'children' => 'integer|min:0|max:8',
        ]);

        $a = $this->published(Accommodation::class, $request)->where('slug', $slug)->firstOrFail();

        return $this->json(['data' => $a->quote($data['from'], $data['to'], (int) ($data['adults'] ?? 2), (int) ($data['children'] ?? 0))]);
    }

    /** Fixed terms of an accommodation with price and free units per room (website term table) */
    /** Which hotels / apartments have a free room for the dates (website filter "free for my dates") */
    public function available(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => 'required|date|after_or_equal:today', 'to' => 'required|date|after:from',
            'adults' => 'nullable|integer|min:1|max:20', 'children' => 'nullable|integer|min:0|max:10',
        ]);
        abort_if(Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) > 60, 422, 'Max. 60 nights.');
        $key = 'avail:'.$this->agencyId($request).':'.md5(json_encode($data));
        $out = \Illuminate\Support\Facades\Cache::remember($key, 300, function () use ($request, $data) {
        $out = [];
        $q = $this->published(Accommodation::class, $request)->where('booking_enabled', true)->with('rooms.rates');
        foreach ($q->limit(300)->get() as $a) {
            $ad = (int) ($data['adults'] ?? 2);
            $ch = (int) ($data['children'] ?? 0);
            $offers = $a->quote($data['from'], $data['to'], $ad, $ch);
            if ($offers) {
                $out[] = ['id' => $a->id, 'slug' => $a->slug, 'total' => $offers[0]['total'], 'currency' => $offers[0]['currency'], 'nights' => $offers[0]['nights'], 'rooms' => count($offers)];
            } elseif ($a->book_by_terms && ($near = $this->nearTerms($a, $data['from'], $ad, $ch))) {
                // fixed terms: the dates do not match a term – the closest free terms instead
                $out[] = ['id' => $a->id, 'slug' => $a->slug, 'near' => $near];
            }
        }

        return $out;
        });

        return $this->json(['data' => $out]);
    }

    /** Up to 3 free fixed terms closest to the wanted arrival (within 30 days) */
    protected function nearTerms(Accommodation $a, string $from, int $adults, int $children): array
    {
        $want = Carbon::parse($from)->startOfDay();
        $lo = $want->copy()->subDays(30)->max(today());
        $terms = $a->stayTerms()->where('is_active', true)->whereDate('date_from', '>=', $lo)->whereDate('date_from', '<=', $want->copy()->addDays(30))->limit(12)->get()
            ->sortBy(fn ($t) => abs($t->date_from->diffInDays($want, false)))->values();
        $near = [];
        foreach ($terms as $t) {
            $offers = $a->termOffers($t, $adults, $children);
            if ($offers) {
                $near[] = ['from' => $t->date_from->toDateString(), 'to' => $t->date_to->toDateString(), 'nights' => $t->nights(), 'total' => $offers[0]['total'], 'currency' => $offers[0]['currency']];
            }
            if (count($near) >= 3) {
                break;
            }
        }
        usort($near, fn ($x, $y) => strcmp($x['from'], $y['from']));

        return $near;
    }

    public function terms(Request $request, string $slug): JsonResponse
    {
        $a = $this->published(Accommodation::class, $request)->where('slug', $slug)->firstOrFail();

        return $this->json(['data' => $a->book_by_terms ? $a->termTable() : ['terms' => [], 'rooms' => []]]);
    }

    /** Free units per room and night (for the calendar on the website); bookings are not exposed */
    public function availability(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
        ]);
        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->startOfDay();
        if ($from->diffInDays($to) > 92) {
            $to = $from->copy()->addDays(92);
        }

        $a = $this->published(Accommodation::class, $request)->where('slug', $slug)->firstOrFail();
        $result = app(\App\Services\Availability\AvailabilityService::class)->forAccommodation($a, $from, $to, false);
        $rooms = $a->rooms()->where('is_active', true)->get()->keyBy('id');

        return $this->json(['data' => [
            'from' => $result['from'],
            'to' => $result['to'],
            'source' => $result['source'],
            'rooms' => collect($result['rooms'])->filter(fn ($r) => $rooms->has($r['id']))->map(fn ($r) => [
                'room_id' => $r['id'],
                'name' => $rooms[$r['id']]->trAll('name'),
                'days' => collect($r['days'])->map(fn ($d) => [
                    'free' => $d['free'],
                    'price' => $d['price'],
                ])->all(),
            ])->values()->all(),
        ]]);
    }

    /* ---------------- charters ---------------- */

    /** Upcoming charter flights / seats (active only) */
    public function charters(Request $request): JsonResponse
    {
        $rows = \App\Models\Charter::query()->where('agency_id', $this->agencyId($request))->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('departure_date')->orWhereDate('departure_date', '>=', today()))
            ->orderBy('departure_date')->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'region' => $c->region,
                'destination' => $c->destination,
                'departure_place' => $c->departure_place,
                'departure_date' => $c->departure_date?->toDateString(),
                'return_date' => $c->return_date?->toDateString(),
                'price' => (float) $c->price,
                'transport_only_price' => $c->transport_only_price !== null ? (float) $c->transport_only_price : null,
                'currency' => $c->currency,
                'seats_left' => $c->seatsLeft(),
                'note' => $c->note,
                'updated_at' => $c->updated_at?->toIso8601String(),
            ]);

        return $this->json(['data' => $rows->values()]);
    }

    /* ---------------- visas ---------------- */

    public function visas(Request $request): JsonResponse
    {
        $q = $this->published(VisaType::class, $request);
        $this->search($q, $request->query('q'), ['country', 'name']);
        $q->when($request->query('country'), fn ($q, $v) => $q->where(fn ($w) => $w->where('country_code', $v)->orWhere('country', $v)))
            ->when($request->query('category'), fn ($q, $v) => $q->where('category', $v))
            ->orderBy('sort_order')->orderBy('country');

        return $this->paginate($q, $request, fn (VisaType $v) => P::visaSummary($v));
    }

    public function visa(Request $request, string $slug): JsonResponse
    {
        $v = $this->published(VisaType::class, $request)->where('slug', $slug)->firstOrFail();

        return $this->json(['data' => P::visa($v)]);
    }

    /* ---------------- last minute (all types) ---------------- */

    public function lastMinute(Request $request): JsonResponse
    {
        $tours = $this->published(Tour::class, $request)->with(['destination', 'group', 'placeGroup', 'departures'])
            ->where(fn ($w) => $w->lastMinute()->orWhereHas('departures', fn ($d) => $d->where('is_last_minute', true)->whereDate('start_date', '>=', today())))
            ->get()->map(fn ($t) => P::tourSummary($t));
        $acc = $this->published(Accommodation::class, $request)->with(['destination', 'group', 'placeGroup', 'amenities'])->lastMinute()->get()->map(fn ($a) => P::accommodationSummary($a));
        $events = $this->published(Event::class, $request)->lastMinute()->get()->map(fn ($e) => P::eventSummary($e));
        $visas = $this->published(VisaType::class, $request)->lastMinute()->get()->map(fn ($v) => P::visaSummary($v));

        return $this->json(['data' => $tours->concat($acc)->concat($events)->concat($visas)->values()]);
    }

    /**
     * Sync cursor for the website: everything changed (or deleted) since ?since=ISO-8601.
     * The website stores "server_time" and sends it as "since" next time.
     */
    /** Records of the types defined by the super admin (?type=transport) */
    public function customRecords(Request $request): JsonResponse
    {
        $agency = Agency::find($this->agencyId($request));
        $types = \App\Models\RecordType::query()->where('is_active', true)->get()->filter(fn ($t) => $agency->hasModule('custom:'.$t->slug));
        $q = \App\Models\CustomRecord::query()->where('agency_id', $agency->id)->where('is_active', true)->with('recordType')
            ->whereIn('record_type_id', $types->pluck('id'))
            ->when($request->query('type'), fn ($q, $t) => $q->whereIn('record_type_id', $types->where('slug', $t)->pluck('id')))
            ->orderBy('sort_order')->orderByDesc('id');

        return $this->paginate($q, $request, fn ($r) => P::customSummary($r));
    }

    public function customRecord(Request $request, string $slug): JsonResponse
    {
        $agency = Agency::find($this->agencyId($request));
        $r = \App\Models\CustomRecord::query()->where('agency_id', $agency->id)->where('is_active', true)->where('slug', $slug)->with('recordType')->firstOrFail();
        abort_unless($r->recordType?->is_active && $agency->hasModule('custom:'.$r->recordType->slug), 404);

        return $this->json(['data' => P::custom($r)]);
    }

    public function changes(Request $request): JsonResponse
    {
        $since = $request->filled('since') ? Carbon::parse($request->query('since')) : Carbon::createFromTimestamp(0);
        $agency = $this->agencyId($request);

        $changed = collect();
        foreach (['tour' => Tour::class, 'event' => Event::class, 'accommodation' => Accommodation::class, 'visa' => VisaType::class, 'custom' => \App\Models\CustomRecord::class] as $type => $class) {
            $class::query()->where('agency_id', $agency)->where('updated_at', '>', $since)->get(['id', 'slug', 'is_active', 'updated_at'])
                ->each(fn ($m) => $changed->push(['type' => $type, 'id' => $m->id, 'slug' => $m->slug, 'active' => (bool) $m->is_active, 'updated_at' => $m->updated_at->toIso8601String()]));
        }

        $deleted = DeletedRecord::where('agency_id', $agency)->where('deleted_at', '>', $since)->get()
            ->map(fn ($d) => ['type' => $d->type, 'id' => $d->record_id, 'slug' => $d->slug, 'deleted_at' => $d->deleted_at->toIso8601String()]);

        return $this->json(['changed' => $changed->values(), 'deleted' => $deleted->values(), 'server_time' => now()->toIso8601String()]);
    }
}
