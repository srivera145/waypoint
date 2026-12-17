<?php

namespace Keel\App\Services\Http;

/**
 * Requests HttpClient::start() put on the wire, until HttpClient::wait() hands back their
 * answers. Opaque to callers: keep it, then wait on it.
 */
final class HttpBatch
{
    /**
     * @param list<string|int> $keys the request keys, in order
     * @param array<string|int, int> $ids key => transfer id, for those still in flight
     * @param array<string|int, array> $responses key => answer, for those already in
     */
    public function __construct(
        public readonly array $keys,
        public array $ids,
        public array $responses,
    ) {
    }
}
