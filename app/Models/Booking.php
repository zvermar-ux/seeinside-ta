<?php

namespace App\Models;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Concerns\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

class Booking extends Model
{
    use BelongsToAgency;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payment_due_now' => 'decimal:2',
            'date_from' => 'date',
            'date_to' => 'date',
            'children_ages' => 'array',
            'passengers' => 'array',
            'extras' => 'array',
            'status' => BookingStatus::class,
            'payment_status' => PaymentStatus::class,
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'price_lines' => 'array',
            'discount_percent' => 'decimal:2',
            'commission_percent' => 'decimal:2',
            'exchange_rate' => 'decimal:4',
            'option_until' => 'date',
            'payment_due' => 'date',
            'cancel_requested_at' => 'datetime',
            'supplier_data' => 'array',
            'legacy_sent_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
        ];
    }

    /** Link to the general terms of travel: the one accepted on the website, else the one of the agency */
    public function termsUrl(): ?string
    {
        return $this->terms_url ?: ($this->agency?->terms_url ?: null);
    }

    protected static function booted(): void
    {
        static::creating(function (Booking $b) {
            $b->reference ??= 'R'.now()->format('ym').'-'.Str::upper(Str::random(5));
            $b->access_token ??= Str::random(40);
            // a booking from the website: the client ticked "I accept the general terms of travel"
            if ($b->terms_accepted_at === null && ! app()->runningInConsole() && request()->boolean('terms_accepted')) {
                $b->terms_accepted_at = now();
                $url = trim((string) request()->input('terms_url'));
                $b->terms_url = preg_match('#^https?://#i', $url) ? mb_substr($url, 0, 500) : null;
            }
        });

        // an amount entered when the booking is created becomes its first payment
        static::created(function (Booking $b) {
            // while the old Aries system is still used: linked tours / apartments are booked there too, at once
            \App\Services\Mcs\McsService::queue($b);
            if ((float) $b->paid_amount > 0) {
                BookingPayment::create([
                    'agency_id' => $b->agency_id, 'booking_id' => $b->id, 'amount' => $b->paid_amount, 'paid_at' => now()->toDateString(),
                    'method' => array_key_exists((string) $b->payment_method, BookingPayment::methods()) ? $b->payment_method : null,
                    'note' => $b->payment_method && ! array_key_exists((string) $b->payment_method, BookingPayment::methods()) ? $b->payment_method : null,
                ]);
            }
        });

        // every passenger ends up in the client list (and the holder is linked)
        static::saved(function (Booking $b) {
            if (! $b->wasChanged('passengers') && ! $b->wasRecentlyCreated) {
                return;
            }
            $rows = (array) $b->passengers;
            $changed = false;
            foreach ($rows as $k => $p) {
                if (! is_array($p)) {
                    continue;
                }
                try {
                    $c = Client::fromPassenger($p, (int) $b->agency_id);
                } catch (\Throwable $e) {
                    report($e);
                    $c = null;
                }
                if ($c && (int) ($p['client_id'] ?? 0) !== $c->id) {
                    $rows[$k]['client_id'] = $c->id;
                    $changed = true;
                }
            }
            $first = collect($rows)->first(fn ($p) => ! empty($p['client_id']));
            $holder = $b->client_id ?: ($first['client_id'] ?? null);
            if ($changed || $holder !== $b->client_id) {
                $b->passengers = $rows;
                $b->client_id = $holder;
                $b->saveQuietly();
            }
        });

        // automatic messages to the client when the agency confirms / cancels
        static::updated(function (Booking $b) {
            if (! $b->wasChanged('status')) {
                return;
            }
            $event = match ($b->status) {
                BookingStatus::Confirmed => 'booking_confirmed',
                BookingStatus::Cancelled => 'booking_cancelled',
                default => null,
            };
            if ($event) {
                $fresh = $b->fresh();
                \App\Services\Messaging\Messenger::later(fn () => \App\Services\Messaging\Messenger::notify($event, $fresh, once: true));
            }
        });

        static::saving(function (Booking $b) {
            if (! $b->exchange_rate && $b->currency && $b->currency !== 'MKD' && ($a = Agency::find($b->agency_id))) {
                $b->exchange_rate = $a->eurRate();
            }
            if ($b->exists && $b->isDirty('total') && $b->payment_status !== PaymentStatus::Refunded && $b->payments()->exists()) {
                $b->payment_status = self::paymentStatusFor((float) $b->paid_amount, $b->total);
            }
            // confirmed stay without a room number: the first free one of the room type
            if ($b->status === BookingStatus::Confirmed && blank($b->room_number) && $b->accommodation_room_id && $b->date_from && $b->date_to
                && ($nums = (array) AccommodationRoom::find($b->accommodation_room_id)?->numbers())) {
                $taken = self::takenUnits($b->accommodation_room_id, $b->date_from, $b->date_to, $b->id);
                $b->room_number = collect($nums)->first(fn ($n) => ! isset($taken[$n]));
            }
            if ($b->status === BookingStatus::Confirmed && ! $b->confirmed_at) {
                $b->confirmed_at = now();
            }
        });
    }

    public function bookable(): MorphTo
    {
        return $this->morphTo();
    }

    /** Booking system the hotel was booked through (Hotelbeds…) */
    public function supplierConnection(): BelongsTo
    {
        return $this->belongsTo(SupplierConnection::class);
    }

    public function isSupplierHotel(): bool
    {
        return $this->supplier_connection_id !== null && ! empty($this->supplier_data['hotel_code']);
    }

    public function departure(): BelongsTo
    {
        return $this->belongsTo(TourDeparture::class, 'tour_departure_id');
    }

    public function departurePlace(): BelongsTo
    {
        return $this->belongsTo(DeparturePlace::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(AccommodationRoom::class, 'accommodation_room_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(EventTicket::class, 'event_ticket_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'company_id');
    }

    public function subagent(): BelongsTo
    {
        return $this->belongsTo(Subagent::class);
    }

    public function stayTerm(): BelongsTo
    {
        return $this->belongsTo(StayTerm::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('created_at');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function supplierInvoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function cashEntries(): HasMany
    {
        return $this->hasMany(CashEntry::class);
    }

    /** Room numbers already given to other active bookings that overlap the dates: [number => booking reference] */
    public static function takenUnits(?int $roomId, $from, $to, ?int $exceptId = null): array
    {
        if (! $roomId || ! $from || ! $to) {
            return [];
        }

        // one pool of rooms for all types: a number is taken by a booking of any type of the property
        $room = AccommodationRoom::find($roomId);
        $ids = $room?->accommodation?->shared_units ? AccommodationRoom::query()->where('accommodation_id', $room->accommodation_id)->pluck('id')->all() : [$roomId];

        return self::withoutGlobalScopes()->whereIn('accommodation_room_id', $ids)->whereNotNull('room_number')
            ->whereIn('status', [BookingStatus::Inquiry->value, BookingStatus::Pending->value, BookingStatus::Confirmed->value])
            ->whereDate('date_from', '<', $to)->whereDate('date_to', '>', $from)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->pluck('reference', 'room_number')->all();
    }

    /** Signature for the public verification link / QR code (cannot be guessed from the reference) */
    public static function verifySig(string $reference): string
    {
        return substr(hash_hmac('sha256', 'verify|'.$reference, (string) config('app.key')), 0, 16);
    }

    /** Link in the QR code of the voucher: the hotel / guide / bus checks the booking */
    public function verifyUrl(): string
    {
        return route('booking.verify', [$this->reference, self::verifySig($this->reference)]);
    }

    public function qrPngUrl(): string
    {
        return route('booking.qr', [$this->reference, self::verifySig($this->reference)]);
    }

    /** Amount in MKD (or the agency's base currency) */
    public function inBase(float $amount): float
    {
        $a = $this->agency ?? Agency::find($this->agency_id);

        return $a ? $a->toBase($amount, $this->currency, $this->exchange_rate ? (float) $this->exchange_rate : null) : $amount;
    }

    /** An amount in another currency (e.g. a supplier invoice in MKD) expressed in the booking currency */
    public function fromCurrency(float $amount, ?string $currency, ?float $rate = null): float
    {
        if (! $currency || $currency === $this->currency) {
            return $amount;
        }
        $a = $this->agency ?? Agency::find($this->agency_id);
        if (! $a) {
            return $amount;
        }
        $base = $a->toBase($amount, $currency, $rate ?: null);
        if ($this->currency === $a->doc('base_currency', 'MKD')) {
            return round($base, 2);
        }
        $r = (float) ($this->exchange_rate ?: $a->eurRate());

        return $r > 0 ? round($base / $r, 2) : $amount;
    }

    /** Passenger rows with names (for documents) */
    public function passengerList(): array
    {
        $rows = array_values(array_filter((array) $this->passengers, fn ($p) => is_array($p) && trim(($p['first_name'] ?? '').($p['last_name'] ?? '')) !== ''));
        if (! $rows && $this->customer_name) {
            $rows[] = ['first_name' => $this->customer_name, 'last_name' => '', 'phone' => $this->customer_phone];
        }

        return $rows;
    }

    /**
     * Calculation lines: [kind (base|supplement|discount), label, qty, price, total].
     * Saved lines win; otherwise they are built from the offer (departure prices, extras, room, ticket).
     */
    public function priceLines(): array
    {
        $lines = array_values(array_filter((array) $this->price_lines, fn ($l) => is_array($l) && filled($l['label'] ?? null)));
        if ($lines) {
            return array_map(fn ($l) => $l + ['kind' => 'base', 'qty' => 1, 'price' => 0, 'total' => round((float) ($l['qty'] ?? 1) * (float) ($l['price'] ?? 0), 2)], $lines);
        }

        return \App\Services\Bookings\BookingPricing::suggest($this);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(BookingPayment::class)->orderBy('paid_at')->orderBy('id');
    }

    /** paid_amount and payment status follow the recorded payments */
    public function syncPaid(): void
    {
        $paid = round((float) $this->payments()->withoutGlobalScopes()->sum('amount'), 2);
        $this->paid_amount = $paid;
        if ($this->payment_status !== PaymentStatus::Refunded || $paid > 0) {
            $this->payment_status = self::paymentStatusFor($paid, $this->total);
        }
        $this->saveQuietly();
    }

    public static function paymentStatusFor(float $paid, $total): PaymentStatus
    {
        $total = (float) $total;
        if ($paid <= 0) {
            return PaymentStatus::Unpaid;
        }

        return $total > 0 && $paid + 0.009 < $total ? PaymentStatus::Deposit : PaymentStatus::Paid;
    }

    /** What the client still owes (never negative) */
    public function balance(): float
    {
        return max(0, round((float) $this->total - (float) $this->paid_amount, 2));
    }

    public function passengerCount(): int
    {
        return max(1, (int) $this->adults + (int) $this->children);
    }

    public function nights(): int
    {
        if ($this->date_from && $this->date_to) {
            return max(0, (int) $this->date_from->diffInDays($this->date_to));
        }

        return 0;
    }

    public function itemTitle(): string
    {
        $item = $this->bookable;
        if (! $item) {
            // hotel from a booking system: "Hotel Name 4* – Double room, half board"
            $s = (array) $this->supplier_data;

            return ! empty($s['hotel_name'])
                ? trim($s['hotel_name'].(! empty($s['stars']) ? ' '.$s['stars'].'*' : '').' – '.($s['room_name'] ?? '').(! empty($s['board']) ? ', '.$s['board'] : ''), ' –,')
                : '—';
        }

        return method_exists($item, 'tr') && is_array($item->getAttribute('title'))
            ? (string) $item->tr('title')
            : (string) ($item->name ?? '');
    }
}
