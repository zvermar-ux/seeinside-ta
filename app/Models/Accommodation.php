<?php

namespace App\Models;

use App\Enums\AccommodationType;
use App\Models\Concerns\BelongsToAgency;
use App\Models\Concerns\HasMedia;
use App\Models\Concerns\HasPromotions;
use App\Models\Concerns\HasSlug;
use App\Models\Concerns\Localized;
use App\Models\Concerns\SyncsToWebsite;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Accommodation extends Model
{
    use \App\Models\Concerns\HasCosts, BelongsToAgency, HasMedia, HasPromotions, HasSlug, Localized, SyncsToWebsite;

    protected $guarded = ['id'];

    public const TRANSLATABLE = ['short_description', 'overview', 'house_rules', 'notes', 'cancellation_policy', 'seo_title', 'seo_description'];

    public static function websiteType(): string
    {
        return 'accommodation';
    }

    protected function casts(): array
    {
        return array_fill_keys(self::TRANSLATABLE, 'array') + [
            'payment_policy' => 'array',
            'shared_unit_numbers' => 'array',
            'extra_group_ids' => 'array',
            'manual_prices' => 'boolean',
            'price_list_map' => 'array',
            'type' => AccommodationType::class,
            'stars' => 'integer',
            'board_types' => 'array',
            'video_urls' => 'array',
            'booking_enabled' => 'boolean',
            'use_supplier_availability' => 'boolean',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'price_from' => 'decimal:2',
            'price_regular' => 'decimal:2',
            'distance_airport_km' => 'decimal:1',
            'book_by_terms' => 'boolean',
            'pricing_rules' => 'array',
            'galleries' => 'array',
            'transport' => 'array',
            'lease_from' => 'date',
            'lease_to' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Accommodation $a) {
            // one pool of rooms for all room types: the numbers give the count
            $nums = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), (array) $a->shared_unit_numbers))));
            $a->shared_unit_numbers = $nums ?: null;
            if ($nums) {
                $a->shared_units = count($nums);
            }
            $a->shared_units = (int) $a->shared_units ?: null;
            if ($a->exists) {
                $a->price_from = $a->computePriceFrom();
            }
        });
    }

    /** Departure cities of the transport: [{place, time, price_adult, price_child}] (older: only ids in "places") */
    public function transportPlaces(): array
    {
        $t = (array) $this->transport;
        $rows = array_values(array_filter((array) ($t['departures'] ?? []), fn ($r) => ! empty($r['place'])));
        if (! $rows && ! array_key_exists('departures', $t)) {   // not saved with the new rows yet
            $rows = array_map(fn ($id) => ['place' => (int) $id, 'time' => null, 'price_adult' => null, 'price_child' => null], (array) ($t['places'] ?? []));
        }

        return $rows;
    }

    public function transportPlace(int $placeId): ?array
    {
        foreach ($this->transportPlaces() as $r) {
            if ((int) $r['place'] === $placeId) {
                return $r;
            }
        }

        return null;
    }

    /** Organized transport offered with the stay (bus / plane) */
    public function hasTransport(): bool
    {
        return ! empty($this->transport['enabled']) && (float) ($this->transport['price_adult'] ?? 0) > 0;
    }

    /** Price of the transport for a party; children by age (infants free, children's price, older = adult) */
    public function transportPrice(int $adults, array $childAges = [], int $children = 0, ?int $placeId = null): float
    {
        if (! $this->hasTransport()) {
            return 0.0;
        }
        $t = (array) $this->transport;
        $row = $placeId ? $this->transportPlace($placeId) : null;
        $adult = (float) (filled($row['price_adult'] ?? null) ? $row['price_adult'] : ($t['price_adult'] ?? 0));
        $childDefault = ($t['price_child'] ?? null) !== null && $t['price_child'] !== '' ? $t['price_child'] : ($t['price_adult'] ?? 0);
        $child = (float) (filled($row['price_child'] ?? null) ? $row['price_child'] : (filled($row['price_adult'] ?? null) && ! filled($t['price_child'] ?? null) ? $row['price_adult'] : $childDefault));
        $free = (int) ($t['free_under'] ?? 2);
        $childTo = (int) ($t['child_age_to'] ?? 12);
        $sum = $adults * $adult;
        $ages = array_values(array_filter($childAges, fn ($a) => $a !== null && $a !== ''));
        for ($i = 0; $i < max($children, count($ages)); $i++) {
            $age = isset($ages[$i]) ? (int) $ages[$i] : null;
            $sum += $age === null ? $child : ($age < $free ? 0 : ($age <= $childTo ? $child : $adult));
        }

        return round($sum, 2);
    }

    public function computePriceFrom(): ?float
    {
        if ($this->book_by_terms) {
            $terms = $this->stayTerms()->where('is_active', true)->whereDate('date_from', '>=', today())->pluck('no_discount', 'id');
            $rows = TermPrice::query()->whereIn('stay_term_id', $terms->keys())->where('stop_sale', false)->whereNotNull('price')->get(['stay_term_id', 'price']);
            $min = $rows->min('price');
            $this->price_regular = $min;
            // terms without the global discount count with their own price
            $final = $rows->map(fn ($r) => $terms[$r->stay_term_id] ? (float) $r->price : (float) $this->promoPrice((float) $r->price))->min();

            return $final === null ? null : (float) $final;
        }
        $roomIds = $this->rooms()->where('is_active', true)->pluck('id');
        $rate = RoomRate::whereIn('accommodation_room_id', $roomIds)->whereDate('date_to', '>=', today())->min('price');
        $base = $this->rooms()->where('is_active', true)->min('price');
        $min = collect([$rate, $base])->filter(fn ($v) => $v !== null)->min();
        $this->price_regular = $min;

        return $min === null ? null : $this->promoPrice((float) $min);
    }

    /**
     * Rooms bookable in one fixed term: price from the term price list, free units from the availability.
     *
     * @return array<int, array{room_id:int, room:string, board:?string, nights:int, total:float, currency:string, term_id:int, available:?int, price:?float}>
     */
    public function termOffers(StayTerm $term, int $adults = 2, int $children = 0, bool $includeFull = false): array
    {
        $svc = app(\App\Services\Availability\AvailabilityService::class);
        $availability = $svc->forAccommodation($this, $term->date_from, $term->date_to->copy()->subDay(), false);
        $prices = $term->prices()->get()->keyBy('accommodation_room_id');
        $perPerson = $this->term_price_type === 'per_person';
        $out = [];
        foreach ($this->rooms()->where('is_active', true)->get() as $room) {
            $tp = $prices->get($room->id);
            $unit = $tp?->priceFor(max(1, $adults), $children);   // by the people in the room when the price list has it
            if (! $tp || $unit === null || $tp->stop_sale) {
                continue;
            }
            if (! $includeFull && ($adults > $room->max_adults || $children > $room->max_children)) {
                continue;
            }
            $free = $svc->freeForStay($availability, $room->id, $term->date_from->toDateString(), $term->date_to->toDateString());
            if (! $includeFull && $free !== null && $free < 1) {
                continue;
            }
            $total = $unit * ($perPerson ? max(1, $adults + $children) : 1);
            $out[] = [
                'room_id' => $room->id, 'room' => $room->tr('name'), 'room_type' => $room->room_type?->value, 'board' => $room->board?->value,
                'nights' => $term->nights(), 'available' => $free, 'term_id' => $term->id, 'price' => $unit, 'price_type' => $this->term_price_type,
                'total' => round($term->no_discount ? $total : $this->promoPrice($total), 2), 'regular' => round($total, 2), 'currency' => $this->currency,
            ];
        }
        usort($out, fn ($a, $b) => $a['total'] <=> $b['total']);

        return $out;
    }

    /** Upcoming active terms with every room's price and free units (website table, booking form) */
    public function termTable(?Carbon $from = null): array
    {
        $from ??= today();
        $rooms = $this->rooms()->where('is_active', true)->get();
        $rows = [];
        foreach ($this->stayTerms()->where('is_active', true)->whereDate('date_from', '>=', $from)->with('prices')->limit(60)->get() as $t) {
            $offers = collect($this->termOffers($t, 1, 0, true))->keyBy('room_id');
            $rows[] = [
                'id' => $t->id, 'from' => $t->date_from->toDateString(), 'to' => $t->date_to->toDateString(), 'nights' => $t->nights(), 'label' => $t->label, 'note' => $t->note,
                'no_discount' => (bool) $t->no_discount,
                'rooms' => $rooms->mapWithKeys(fn ($r) => [$r->id => $offers->has($r->id) ? [
                    'price' => $offers[$r->id]['total'], 'regular' => $offers[$r->id]['regular'], 'free' => $offers[$r->id]['available'],
                ] : null])->all(),
            ];
        }

        // columns of the website table: one per room, or – like the price list – one per number of people in the room
        $terms = $this->stayTerms()->where('is_active', true)->whereDate('date_from', '>=', $from)->with('prices')->limit(60)->get();
        $cols = [];
        foreach ($rooms as $r) {
            $occs = $terms->flatMap(fn ($t) => array_keys(array_filter((array) $t->prices->firstWhere('accommodation_room_id', $r->id)?->occupancy_prices)))->unique()->values();
            $base = ['room_id' => $r->id, 'name' => $r->trAll('name'), 'board' => $r->board?->value, 'max_adults' => $r->max_adults, 'max_children' => $r->max_children];
            if ($occs->isEmpty()) {
                $cols[] = ['key' => (string) $r->id, 'occ' => null, 'adults' => null, 'children' => null] + $base;
            }
            foreach ($occs as $o) {
                [$oa, $oc] = TermPrice::occ((string) $o);
                $cols[] = ['key' => $r->id.'|'.$o, 'occ' => (string) $o, 'adults' => $oa, 'children' => $oc] + $base;
            }
        }
        if ($cols && collect($cols)->every(fn ($c) => $c['occ'] !== null)) {
            usort($cols, fn ($x, $y) => [$x['adults'], $x['children']] <=> [$y['adults'], $y['children']]);   // 2, 2+1, 2+2, 3, 3+1
        }
        foreach ($terms as $i => $t) {
            if (! isset($rows[$i]) || $rows[$i]['id'] !== $t->id) {
                continue;
            }
            $cells = [];
            foreach ($cols as $c) {
                $tp = $t->prices->firstWhere('accommodation_room_id', $c['room_id']);
                $base = $rows[$i]['rooms'][$c['room_id']] ?? null;
                if (! $base || ! $tp) {
                    $cells[$c['key']] = null;

                    continue;
                }
                if ($c['occ'] === null) {
                    $cells[$c['key']] = $base;

                    continue;
                }
                $unit = ((array) $tp->occupancy_prices)[$c['occ']] ?? null;
                $total = $unit === null ? null : (float) $unit * ($this->term_price_type === 'per_person' ? max(1, $c['adults'] + $c['children']) : 1);
                $cells[$c['key']] = $total === null ? null : ['price' => round($t->no_discount ? $total : $this->promoPrice($total), 2), 'regular' => round($total, 2), 'free' => $base['free']];
            }
            $rows[$i]['cells'] = $cells;
        }

        return ['price_type' => $this->term_price_type, 'currency' => $this->currency,
            'rooms' => $rooms->map(fn ($r) => ['id' => $r->id, 'name' => $r->trAll('name'), 'board' => $r->board?->value, 'max_adults' => $r->max_adults, 'max_children' => $r->max_children])->values()->all(),
            'cols' => $cols,
            'terms' => $rows];
    }

    public function tourOperator(): BelongsTo
    {
        return $this->belongsTo(TourOperator::class);
    }

    /** The main group and the other groups it is shown in */
    public function allGroups(): \Illuminate\Support\Collection
    {
        $ids = collect([$this->group_id])->merge((array) ($this->extra_group_ids ?? []))->filter()->map(fn ($v) => (int) $v)->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }
        $found = Group::whereIn('id', $ids)->get()->keyBy('id');

        return $ids->map(fn ($id) => $found->get($id))->filter()->values();
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'group_id');
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'destination_id');
    }

    /** Place (Сандански, Лефкада › Никиана) – a group of type "place" */
    public function placeGroup(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'place_id');
    }

    public function supplierConnection(): BelongsTo
    {
        return $this->belongsTo(SupplierConnection::class);
    }

    public function stayTerms(): HasMany
    {
        return $this->hasMany(StayTerm::class)->orderBy('date_from');
    }

    public function amenities(): BelongsToMany
    {
        return $this->belongsToMany(Amenity::class)->orderBy('sort_order');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(AccommodationRoom::class)->orderBy('sort_order');
    }

    /**
     * Price offers for a stay: one line per room that can host the party.
     *
     * @return array<int, array{room_id:int, room:string, board:?string, nights:int, total:float, currency:string, per_night:array}>
     */
    public function quote(string $from, string $to, int $adults = 2, int $children = 0, bool $checkAvailability = true): array
    {
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        $nights = (int) $start->diffInDays($end);
        if ($nights < 1) {
            return [];
        }
        // fixed terms: only a whole term can be booked
        if ($this->book_by_terms) {
            $term = $this->stayTerms()->where('is_active', true)->whereDate('date_from', $start)->whereDate('date_to', $end)->first();

            return $term ? $this->termOffers($term, $adults, $children, ! $checkAvailability) : [];
        }

        $availabilityService = app(\App\Services\Availability\AvailabilityService::class);
        $availability = $availabilityService->forAccommodation($this, $start, $end->copy()->subDay(), false);

        $offers = [];
        foreach ($this->rooms()->where('is_active', true)->with('rates')->get() as $room) {
            if ($adults > $room->max_adults || $children > $room->max_children) {
                continue;
            }
            $free = $availabilityService->freeForStay($availability, $room->id, $start->toDateString(), $end->toDateString());
            if ($checkAvailability && $free !== null && $free < 1) {
                continue;   // fully booked on at least one night
            }

            $total = 0.0;
            $ok = true;
            $minNights = 1;
            foreach (CarbonPeriod::create($start, $end->copy()->subDay()) as $night) {
                $rate = $room->rates->first(fn ($r) => $night->between($r->date_from, $r->date_to));
                $price = $rate?->price ?? $room->price;
                if ($price === null) {
                    $ok = false;
                    break;
                }
                $minNights = max($minNights, (int) ($rate?->min_nights ?? 1));
                $perPerson = ($rate?->price_type ?? $room->price_type) === 'per_person';
                $total += (float) $price * ($perPerson ? max(1, $adults) : 1);
            }
            if (! $ok || $nights < $minNights) {
                continue;
            }

            $total = $this->promoPrice($total);
            $offers[] = [
                'room_id' => $room->id,
                'room' => $room->tr('name'),
                'room_type' => $room->room_type?->value,
                'board' => $room->board?->value,
                'nights' => $nights,
                'available' => $free,
                'total' => round($total, 2),
                'currency' => $this->currency,
            ];
        }

        usort($offers, fn ($a, $b) => $a['total'] <=> $b['total']);

        return $offers;
    }
}
