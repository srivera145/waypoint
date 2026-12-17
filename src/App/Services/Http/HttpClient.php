<?php

namespace Keel\App\Services\Http;

/**
 * GETs URLs over one shared curl_multi handle and gives back what came back for each, failures
 * included. Look Ahead's providers use it so a slow answer costs one timeout, not one per
 * request, and so that weather and traffic run at the same time: start() puts a batch on the
 * wire and returns at once; whoever waits on any batch (wait(), getMany()) moves every batch
 * forward, so traffic requests started before the weather keep going while the weather is
 * being waited on. Each request has its own curl timeout, so no batch outlives its budget.
 *
 * Every response says whether it was sent at all: a batch started with no time left is
 * answered 'sent' => false without touching the network, so callers can log "not sent"
 * instead of a timeout that never happened.
 *
 * Tests pass a transport closure instead of reaching the network; it answers synchronously.
 */
class HttpClient
{
    public const NOT_SENT = 'not sent: no time left in the budget';

    /**
     * @var ?\Closure(list<array{url: string, headers: list<string>}>, float $connectTimeoutS, float $timeoutS): list<array{status: int, body: ?string, error: string, headers: array<string, string>}>
     */
    private ?\Closure $transport;

    private ?\CurlMultiHandle $multi = null;

    /** @var array<int, \CurlHandle> transfer id => handle, while in flight */
    private array $handles = [];

    /** @var array<int, array<string, string>> transfer id => response headers so far */
    private array $headers = [];

    /** @var array<int, array> transfer id => finished response, until its batch collects it */
    private array $finished = [];

    private int $nextId = 0;

    public function __construct(?\Closure $transport = null)
    {
        $this->transport = $transport;
    }

    public function __destruct()
    {
        foreach ($this->handles as $handle) {
            curl_multi_remove_handle($this->multi, $handle);
            curl_close($handle);
        }

        if ($this->multi !== null) {
            curl_multi_close($this->multi);
        }
    }

    /**
     * Starts and waits: the requests' answers, keyed like $requests.
     *
     * @param array<string|int, array{url: string, headers?: list<string>}> $requests
     * @return array<string|int, array{status: int, body: ?string, error: string, headers: array<string, string>, sent: bool}>
     */
    public function getMany(array $requests, float $connectTimeoutS, float $timeoutS): array
    {
        return $this->wait($this->start($requests, $connectTimeoutS, $timeoutS));
    }

    /**
     * Puts the requests on the wire and returns without waiting. $timeoutS is each request's
     * whole budget, counted from now.
     *
     * @param array<string|int, array{url: string, headers?: list<string>}> $requests
     */
    public function start(array $requests, float $connectTimeoutS, float $timeoutS): HttpBatch
    {
        $keys = array_keys($requests);

        if ($requests === [] || $timeoutS <= 0) {
            return new HttpBatch($keys, [], array_fill_keys($keys, self::notSent()));
        }

        $list = array_map(static fn (array $request): array => ['url' => $request['url'], 'headers' => $request['headers'] ?? []], array_values($requests));
        $connectTimeoutS = max(0.1, min($connectTimeoutS, $timeoutS));

        if ($this->transport !== null) {
            $responses = ($this->transport)($list, $connectTimeoutS, $timeoutS);

            return new HttpBatch($keys, [], array_combine($keys, array_map(
                static fn (?array $response): array => ($response ?? []) + ['status' => 0, 'body' => null, 'error' => 'no response', 'headers' => [], 'sent' => true],
                array_pad(array_values($responses), count($keys), null),
            )));
        }

        $this->multi ??= curl_multi_init();
        $ids = [];

        foreach ($list as $index => $request) {
            $id = $this->nextId++;
            $this->headers[$id] = [];
            $handle = curl_init($request['url']);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $request['headers'],
                CURLOPT_CONNECTTIMEOUT_MS => (int) round($connectTimeoutS * 1000),
                CURLOPT_TIMEOUT_MS => (int) round($timeoutS * 1000),
                CURLOPT_ENCODING => '',
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_PRIVATE => (string) $id,
                CURLOPT_HEADERFUNCTION => function ($handle, string $line) use ($id): int {
                    $parts = explode(':', $line, 2);

                    if (count($parts) === 2) {
                        $this->headers[$id][strtolower(trim($parts[0]))] = trim($parts[1]);
                    }

                    return strlen($line);
                },
            ]);
            curl_multi_add_handle($this->multi, $handle);
            $this->handles[$id] = $handle;
            $ids[$keys[$index]] = $id;
        }

        // Get the connections going before handing back.
        curl_multi_exec($this->multi, $running);
        $this->harvest();

        return new HttpBatch($keys, $ids, []);
    }

    /**
     * Waits until every request in $batch has an answer (each ends by its own timeout), moving
     * every other batch in flight forward meanwhile. Waiting on a finished batch is free.
     *
     * @return array<string|int, array{status: int, body: ?string, error: string, headers: array<string, string>, sent: bool}> keyed like the batch's requests
     */
    public function wait(HttpBatch $batch): array
    {
        while (!$this->collect($batch)) {
            $status = curl_multi_exec($this->multi, $running);
            $this->harvest();

            if ($this->collect($batch)) {
                break;
            }

            if ($status !== CURLM_OK || $running === 0) {
                // The multi handle broke, or curl has nothing left yet these never reported back.
                foreach ($batch->ids as $id) {
                    $this->finish($id, ['status' => 0, 'body' => null, 'error' => 'transfer failed', 'headers' => [], 'sent' => true]);
                }
                continue;
            }

            if ($running > 0 && curl_multi_select($this->multi, 0.2) === -1) {
                usleep(10000);
            }
        }

        return $batch->responses;
    }

    /** Moves finished transfers' answers into $batch; true once it has them all. */
    private function collect(HttpBatch $batch): bool
    {
        foreach ($batch->ids as $key => $id) {
            if (isset($this->finished[$id])) {
                $batch->responses[$key] = $this->finished[$id];
                unset($this->finished[$id], $batch->ids[$key]);
            }
        }

        if ($batch->ids === []) {
            // Keyed in the order the requests were given.
            $batch->responses = array_replace(array_fill_keys($batch->keys, null), $batch->responses);

            return true;
        }

        return false;
    }

    /** Reads every transfer curl has finished, whichever batch it belongs to. */
    private function harvest(): void
    {
        // With curl_multi, each transfer's outcome comes from here, not curl_error().
        while (($info = curl_multi_info_read($this->multi)) !== false) {
            $handle = $info['handle'];
            $id = (int) curl_getinfo($handle, CURLINFO_PRIVATE);
            $code = (int) $info['result'];
            $body = curl_multi_getcontent($handle);
            $error = $code !== CURLE_OK ? (curl_strerror($code) ?? 'transfer failed') : curl_error($handle);

            $this->finish($id, [
                'status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
                'body' => $error === '' && is_string($body) ? $body : null,
                'error' => $error,
                'headers' => $this->headers[$id] ?? [],
                'sent' => true,
            ]);
        }
    }

    private function finish(int $id, array $response): void
    {
        if (isset($this->handles[$id])) {
            curl_multi_remove_handle($this->multi, $this->handles[$id]);
            curl_close($this->handles[$id]);
            unset($this->handles[$id], $this->headers[$id]);
        }

        $this->finished[$id] = $response;
    }

    private static function notSent(): array
    {
        return ['status' => 0, 'body' => null, 'error' => self::NOT_SENT, 'headers' => [], 'sent' => false];
    }
}
