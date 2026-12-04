<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Support;

use Aansh\NchlNpi\Contracts\ReferenceStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;

final class CacheReferenceStore implements ReferenceStore
{
    public function __construct(
        private readonly CacheFactory $cache,
        private readonly ?string $store = null,
    ) {}

    public function get(string $key): ?array
    {
        $value = $this->repository()->get($key);

        return is_array($value) ? Cast::asStringMap($value) : null;
    }

    public function put(string $key, array $value, int $ttl): void
    {
        $this->repository()->put($key, $value, $ttl);
    }

    public function forget(string $key): void
    {
        $this->repository()->forget($key);
    }

    private function repository(): Repository
    {
        return $this->cache->store($this->store);
    }
}
