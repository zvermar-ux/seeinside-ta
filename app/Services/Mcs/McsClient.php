<?php

namespace App\Services\Mcs;

use App\Models\SupplierConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * MCS eTours Outbound (B2B) API of the old Aries system: POST <base>/<Operation> with username + password
 * and form parameters, JSON answers. Docs: "MCS eTours Outbound API" (15.06.2021).
 */
class McsClient
{
    /** The last answer (for the booking report): HTTP status, type and the beginning of the body */
    public static array $last = [];

    public function __construct(protected SupplierConnection $c) {}

    protected function base(): string
    {
        $url = rtrim((string) ($this->c->base_url ?: 'https://aries.travel/api/apib2b'), '/');
        if (! str_starts_with($url, 'https://') && ! str_starts_with($url, 'http://')) {
            $url = 'https://'.$url;
        }
        // the old Apache maps /api/apib2b to apib2b.php only by content negotiation (406 otherwise): call the file itself
        if (preg_match('#/apib2b$#', $url)) {
            $url .= '.php';
        }

        return $url;
    }

    protected function creds(): array
    {
        $user = (string) ($this->c->username ?: ($this->c->credentials['username'] ?? ''));
        $pass = (string) ($this->c->credentials['password'] ?? '');
        if ($user === '' || $pass === '') {
            throw new RuntimeException(__('Enter the username and password of the API (Booking systems → edit the connection).'));
        }

        return ['username' => $user, 'password' => $pass];
    }

    /** The same request settings for single and parallel calls */
    protected function prepare($request, int $timeout)
    {
        // the old server does not send its full certificate chain: optionally encrypted without checking it
        return $request->asForm()->accept('*/*')->timeout($timeout)->connectTimeout(10)
            ->withOptions(['verify' => ($this->c->settings['verify_ssl'] ?? true) !== false]);
    }

    /** @return mixed decoded JSON (or the plain text answer, e.g. a booking number) */
    public function call(string $operation, array $params = [], int $timeout = 60)
    {
        $creds = $this->creds();
        $started = microtime(true);
        try {
            $res = $this->prepare(Http::withHeaders([]), $timeout)->post($this->base().'/'.$operation, $creds + $params);
        } catch (\Throwable $e) {
            throw new RuntimeException(__('The old system does not answer: :e', ['e' => $e->getMessage()]));
        }
        Log::info('MCS '.$operation, ['status' => $res->status(), 'ms' => (int) ((microtime(true) - $started) * 1000), 'bytes' => strlen((string) $res->body())]);
        self::$last = ['status' => $res->status(), 'type' => (string) $res->header('Content-Type'), 'body' => mb_substr((string) $res->body(), 0, 300)];

        return $this->parse($res);
    }

    /**
     * Several calls at the same time (8 by default): each item is the answer or the exception.
     *
     * @param  array<int|string, array>  $paramSets
     */
    public function many(string $operation, array $paramSets, int $concurrency = 8, int $timeout = 60): array
    {
        $creds = $this->creds();
        $url = $this->base().'/'.$operation;
        $out = [];
        $pause = max(0, (int) ($this->c->settings['pause_ms'] ?? 500));   // be gentle with the old server
        foreach (array_chunk($paramSets, max(1, $concurrency), true) as $n => $chunk) {
            if ($n > 0 && $pause) {
                usleep($pause * 1000);
            }
            $responses = Http::pool(function (\Illuminate\Http\Client\Pool $pool) use ($chunk, $creds, $url, $timeout) {
                foreach ($chunk as $key => $params) {
                    $this->prepare($pool->as((string) $key), $timeout)->post($url, $creds + $params);
                }
            });
            foreach ($chunk as $key => $params) {
                $res = $responses[(string) $key] ?? null;
                try {
                    if (! $res instanceof \Illuminate\Http\Client\Response) {
                        throw new RuntimeException(__('The old system does not answer: :e', ['e' => $res instanceof \Throwable ? $res->getMessage() : '—']));
                    }
                    $out[$key] = $this->parse($res);
                } catch (\Throwable $e) {
                    $out[$key] = $e;
                }
            }
        }

        return $out;
    }

    protected function parse(\Illuminate\Http\Client\Response $res)
    {
        $body = trim((string) $res->body());
        if (in_array($res->status(), [401, 403], true)) {
            throw new RuntimeException(__('The old system refused the username or password (HTTP :s).', ['s' => $res->status()]));
        }
        if ($res->failed()) {
            throw new RuntimeException(__('The old system answered with an error (HTTP :s): :b', ['s' => $res->status(), 'b' => mb_substr(strip_tags($body), 0, 300)]));
        }
        $json = json_decode($body, true);
        $value = json_last_error() === JSON_ERROR_NONE ? $json : $body;
        // {"status":"Error", "message": …} or plain "Error"
        $status = is_array($value) ? (string) ($value['status'] ?? $value['Status'] ?? '') : (string) $value;
        if (strcasecmp($status, 'Error') === 0 || (is_string($value) && stripos($value, 'error') === 0)) {
            $msg = is_array($value) ? ($value['message'] ?? $value['Message'] ?? $value['error'] ?? json_encode($value, JSON_UNESCAPED_UNICODE)) : $value;
            throw new RuntimeException(__('The old system: :m', ['m' => mb_substr((string) $msg, 0, 300)]));
        }

        return $value;
    }

    /** The list inside an answer: [..] or {"Hotels": [..]} or {"123": {..}, …} */
    public static function rows($value, array $keys = []): array
    {
        if (! is_array($value)) {
            return [];
        }
        foreach ($keys as $k) {
            foreach ([$k, strtolower($k), ucfirst(strtolower($k))] as $kk) {
                if (isset($value[$kk]) && is_array($value[$kk])) {
                    return self::rows($value[$kk]);
                }
            }
        }
        if (array_is_list($value)) {
            return array_values(array_filter($value, 'is_array'));
        }
        // keyed by id
        $out = [];
        foreach ($value as $id => $row) {
            if (is_array($row)) {
                $out[] = $row + ['id' => $id];
            }
        }

        return $out;
    }

    public function geography(): array
    {
        try {
            return (array) $this->call('GetGeography');
        } catch (RuntimeException $e) {
            // the documentation writes it "GetGegraphy"
            try {
                return (array) $this->call('GetGegraphy');
            } catch (RuntimeException) {
                throw $e;
            }
        }
    }

    public function hotels(): array
    {
        return self::rows($this->call('GetHotels', [], 180), ['Hotels', 'hotel']);
    }

    public function packages(): array
    {
        return self::rows($this->call('GetPackages', [], 180), ['Packages', 'package']);
    }

    /** checkin Y-m-d, nights 1–30, one of country/region/city, hotel (optional), adults, children ages */
    public function hotelSearch(array $q): array
    {
        return self::rows($this->call('HotelSearch', self::params($q) + ['nights' => (int) $q['nights']] + array_filter(['hotel' => $q['hotel'] ?? null, 'category' => $q['category'] ?? null])), ['HotelResult', 'Hotels', 'result']);
    }

    /** Package searches for many check-in days at once: key => rows (or the exception) */
    public function packageSearchMany(array $queries, int $concurrency = 2, int $timeout = 90): array
    {
        $sets = array_map(fn ($q) => self::params($q) + array_filter(['package' => $q['package'] ?? null]), $queries);
        $out = [];
        foreach ($this->many('PackageSearch', $sets, $concurrency, $timeout) as $k => $v) {
            $out[$k] = $v instanceof \Throwable ? $v : self::rows($v, ['PackagesResult', 'PackageResult', 'Packages', 'result']);
        }

        return $out;
    }

    public function packageSearch(array $q, int $timeout = 60): array
    {
        return self::rows($this->call('PackageSearch', self::params($q) + array_filter(['package' => $q['package'] ?? null]), $timeout), ['PackagesResult', 'PackageResult', 'Packages', 'result']);
    }

    /**
     * Diagnosis: one raw request exactly as sent, with the whole answer (status, headers, body).
     * $how: post-form | get | post-json · $base: null = the usual address, or another one (e.g. without ".php").
     */
    public function raw(string $operation, array $params, string $how = 'post-form', ?string $base = null): array
    {
        $url = rtrim($base ?? $this->base(), '/').'/'.$operation;
        $data = $this->creds() + $params;
        $req = Http::accept('*/*')->timeout(90)->connectTimeout(10)->withOptions(['verify' => ($this->c->settings['verify_ssl'] ?? true) !== false]);
        $t = microtime(true);
        try {
            $res = match ($how) {
                'get' => $req->get($url, $data),
                'post-json' => $req->asJson()->post($url, $data),
                default => $req->asForm()->post($url, $data),
            };
        } catch (\Throwable $e) {
            return ['url' => $url, 'how' => $how, 'error' => $e->getMessage()];
        }

        return ['url' => $url, 'how' => $how, 'status' => $res->status(), 'ms' => (int) ((microtime(true) - $t) * 1000),
            'headers' => array_map(fn ($v) => implode(', ', $v), $res->headers()), 'body' => (string) $res->body()];
    }

    public function baseUrl(): string
    {
        return $this->base();
    }

    /** @return string the booking number in the old system, or "NotAvailable" */
    public function book(array $p): string
    {
        // the documentation names the operation "BookRequest" (path) and "Book" (table of contents):
        // an empty page means the server did not know the path – then the other name
        $r = $this->call('BookRequest', $p, 90);
        if (is_string($r) && trim($r, " \t\n\r\0\x0B\"") === '') {
            $first = self::$last;
            $r = $this->call('Book', $p, 90);
            self::$last['tried'] = ['BookRequest' => $first, 'Book' => ['status' => self::$last['status'] ?? null, 'body' => self::$last['body'] ?? null]];
        }
        if (is_array($r)) {
            // the answer is {"status":true,"bookingref":"37378"} – the number of the contract in the old system
            // (before, "status" was taken: the contract number was stored as "1")
            foreach (['bookingref', 'BookingRef', 'bookingRef', 'reference', 'Reference', 'referent', 'booking', 'BookingReference', 'id', 'result'] as $k) {
                if (! empty($r[$k]) && is_scalar($r[$k])) {
                    return (string) $r[$k];
                }
            }

            return json_encode($r, JSON_UNESCAPED_UNICODE);
        }

        return trim((string) $r, " \t\n\r\0\x0B\"");
    }

    /** A real offer: with a price and a check-in date (the old system answers "no offer" with empty rows dated 1970-01-01) */
    public static function offer(array $r): bool
    {
        $in = (string) ($r['checkin'] ?? '');

        return is_numeric($r['price'] ?? null) && (float) $r['price'] > 0 && $in !== '' && ! str_starts_with($in, '1970') && ! str_starts_with($in, '0000');
    }

    public static function params(array $q): array
    {
        $ages = array_values(array_map('intval', (array) ($q['children_ages'] ?? [])));
        $p = ['checkin' => $q['checkin'], 'adults' => max(1, (int) ($q['adults'] ?? 2))] + array_filter([
            'country' => $q['country'] ?? null, 'region' => $q['region'] ?? null, 'city' => $q['city'] ?? null,
            // one room of a package (the answer has no room otherwise): sent under the names the API may know
            'accommodationid' => $q['room'] ?? null, 'accommodation' => $q['room'] ?? null, 'roomid' => $q['room'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
        if ($ages) {
            $p['childs'] = count($ages);
            foreach ($ages as $i => $a) {
                $p['child'.($i + 1)] = $a;
            }
        }

        return $p;
    }
}
