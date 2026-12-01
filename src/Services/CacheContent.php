<?php

namespace IN10\ApiGatewayDrupal\Services;

use Cache;
use Closure;

/**
 * Cache wrapper that supports tag-based invalidation even on cache stores
 * that don't natively support tags (like the file driver).
 *
 * On Redis/Memcached: delegates to Laravel's native Cache::tags(...) API.
 * On file/database/etc: keeps a manual "index" per tag — a list of cache
 * keys that belong to that tag — so flushing a tag only clears the tracked
 * keys instead of nuking the entire cache.
 */
class CacheContent
{
    /**
     * Prefix for the per-tag index entries we store in the cache.
     * Each tag gets its own index entry under: {prefix}{sha1(tag)}
     * The sha1 keeps the key safe for any cache driver (incl. file paths).
     */
    protected const TAG_INDEX_PREFIX = 'api_gateway_drupal_cache_tags:';

    /**
     * One entry per remember() callback that is running, innermost last.
     *
     * A callback can do lookups of its own (a rendered page fetches related
     * lists). Each entry collects what the value being built depends on: the
     * tags of those lookups, and whether one of them failed.
     *
     * @var array<int, array{tags: string[], failed: bool}>
     */
    protected static $running = [];

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * Caching is tiered by HTTP status (resolved from an array 'statusCode' key
     * or an object's getStatusCode()):
     *   - < 400 or no resolvable status → cached with the normal (long) TTL, tagged.
     *   - 404 / 410 "not found"         → cached briefly via config('cms.cache.negative_ttl'),
     *                                      untracked (negative caching against scans).
     *   - any other error (5xx, …)      → not cached (transient).
     *
     * A value is also not cached when a lookup inside the callback failed (see
     * failed()). Tags of lookups inside the callback are added to the entry, so
     * flushing one of those tags flushes this entry too.
     *
     * @param string       $name     Cache key for the value itself.
     * @param Closure      $callback Produces the value on a cache miss.
     * @param array|null   $tags     Optional tags this entry belongs to.
     * @param int|null     $ttl      TTL in seconds; falls back to config('cms.cache.ttl').
     * @return mixed
     */
    public static function remember(string $name, Closure $callback, ?array $tags = null, ?int $ttl = null)
    {
        $self = new static();

        // Default TTL comes from cms.cache.ttl (default 86400s = 24h).
        $ttl = $ttl ?? (int) config('cms.cache.ttl');

        // Clean up tags: drop nulls/empties/duplicates, coerce strings.
        $tags = $self->normalizeTags($tags);

        $useTags = $self->supportTags() && !empty($tags);

        // Whatever is being built around this call depends on these tags,
        // whether the value below comes from the cache or not.
        $self->reportTags($tags);

        // Check if we already have a cached value.
        $cached = $useTags ? Cache::tags($tags)->get($name) : Cache::get($name);
        if (!is_null($cached)) {
            return $cached;
        }

        // Execute the callback to get the value, and collect what it depends on.
        self::$running[] = ['tags' => [], 'failed' => false];

        try {
            $value = $callback();
        } finally {
            $collected = array_pop(self::$running);
        }

        // A lookup inside the callback failed, so the value is incomplete.
        // Caching it would keep the gap until the entry expires.
        if ($collected['failed']) {
            self::failed();

            return $value;
        }

        $nestedTags = array_values(array_diff($collected['tags'], $tags));

        $code = $self->resolveResponseStatusCode($value);

        // Successful (or status-less) responses: cache normally — the long TTL,
        // and tagged so content invalidation from Drupal can clear them.
        if ($code === null || $code < 400) {
            // Happy path: the cache store supports tags natively (Redis/Memcached).
            if ($useTags) {
                Cache::tags($tags)->put($name, $value, $ttl);

                // A tagged entry is only found again under its own tags, so
                // the nested tags cannot be added to it. They go in the index.
                $self->trackTags($nestedTags, $name, $tags);
            } else {
                Cache::put($name, $value, $ttl);

                // Record this key in each tag's index so we can find it
                // again when someone calls flush($tag).
                $self->trackTags(array_merge($tags, $nestedTags), $name);
            }

            return $value;
        }

        // Negative caching: a 404/410 "not found" is a definitive, cacheable
        // answer. Cache it only BRIEFLY (a page may be published moments later)
        // and WITHOUT tag-index tracking — a scan hits thousands of unique junk
        // paths, and recording each in the manual file-store index would balloon
        // it. The short TTL is what bounds the entry; no invalidation is needed.
        // We still mirror the read path's keyspace (tagged on Redis/Memcached,
        // plain on file) so the entry is actually found on the next request.
        if (in_array($code, [404, 410], true)) {
            $negativeTtl = (int) config('cms.cache.negative_ttl', 60);

            if ($negativeTtl > 0) {
                if ($useTags) {
                    Cache::tags($tags)->put($name, $value, $negativeTtl);
                } else {
                    Cache::put($name, $value, $negativeTtl);
                }
            }

            return $value;
        }

        // Any other error (5xx, 403, 429, …) is transient — never cache it, or
        // we'd keep serving a stale error after the upstream recovers.
        self::failed();

        return $value;
    }

    /**
     * Report that a lookup failed, for example because Drupal gave an error.
     *
     * The value that is being built inside a remember() callback is then
     * incomplete and will not be cached.
     */
    public static function failed(): void
    {
        foreach (self::$running as $index => $collected) {
            self::$running[$index]['failed'] = true;
        }
    }

    /**
     * Flush tagged cache entries.
     *
     * - flush(['redirects'])         → only entries tagged 'redirects'
     * - flush()  (null)              → full cache flush (intentional reset)
     * - flush('') / flush([])        → no-op, returns false (safety guard)
     *
     * On non-taggable stores we use the per-tag index built by trackTags()
     * so we never have to flush the whole cache to invalidate one tag.
     *
     * @param array|string|null $tags
     * @return bool
     */
    public static function flush($tags = null)
    {
        $self = new static();

        // Distinguish "flush everything" (null) from "flush these tags".
        // An empty/whitespace tag list is treated as a no-op, NOT a full flush.
        $flushAll = is_null($tags);
        $tags = $self->normalizeTags($tags);

        // Happy path: native tag flush on Redis/Memcached. The index holds the
        // entries that depend on these tags through a nested lookup.
        if ($self->supportTags() && $tags) {
            $flushed = Cache::tags($tags)->flush();

            return $self->flushTrackedTags($tags) || $flushed;
        }

        // Fallback path: walk our manual index and forget each tracked key.
        if ($tags) {
            return $self->flushTrackedTags($tags);
        }

        // Only an explicit flush() with no arguments wipes everything.
        // An empty/invalid tag input returns false instead of nuking the cache.
        return $flushAll ? Cache::flush() : false;
    }

    /**
     * Forget specific cache keys.
     *
     * @param array $keys
     */
    public static function forget(array $keys)
    {
        foreach ($keys as $key) {
            if (Cache::has($key)) {
                Cache::forget($key);
            }
        }
    }

    /**
     * @param mixed $value
     * @return int|null
     */
    protected function resolveResponseStatusCode($value)
    {
        if (is_array($value) && array_key_exists('statusCode', $value)) {
            return (int) $value['statusCode'];
        }
        if (is_object($value) && method_exists($value, 'getStatusCode')) {
            return (int) $value->getStatusCode();
        }

        return null;
    }

    /**
     * Add tags to every remember() callback that is running.
     */
    protected function reportTags(array $tags): void
    {
        foreach (self::$running as $index => $collected) {
            self::$running[$index]['tags'] = array_values(array_unique(array_merge($collected['tags'], $tags)));
        }
    }

    /**
     * Whether the active cache store supports Laravel's native tag API.
     * True for Redis/Memcached/Array; false for file/database.
     */
    protected function supportTags()
    {
        return Cache::getStore() instanceof \Illuminate\Cache\TaggableStore;
    }

    /**
     * Turn whatever was passed (null/string/array, possibly with junk)
     * into a clean string[] of unique, non-empty tag names.
     *
     * @param array|string|null $tags
     */
    protected function normalizeTags($tags): array
    {
        if (is_null($tags)) {
            return [];
        }

        // Allow callers to pass a single tag as a plain string.
        if (!is_array($tags)) {
            $tags = [$tags];
        }

        $normalized = [];

        foreach ($tags as $tag) {
            // Defensive: skip nested arrays — only scalar tag names allowed.
            if (is_array($tag)) {
                continue;
            }

            $tag = trim((string) $tag);

            // Drop empty strings so they can never trigger a "flush all".
            if ($tag !== '') {
                $normalized[] = $tag;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Record that cache key $name belongs to each of the given tags.
     *
     * For each tag we keep an "index" entry in the cache: a list of cache
     * keys filed under that tag. Stored with Cache::forever() — the index
     * must outlive the data entries it points to so flush() can find them.
     *
     * Trade-offs to be aware of:
     *  - Read-modify-write isn't atomic; a concurrent write may lose a key
     *    from the index (entry still expires via its own TTL, so worst case
     *    is one entry not flushed by the next tag flush).
     *  - The index grows over time and is only reset on flush() of that tag.
     *
     * @param string[] $entryTags The entry's own tags when it is stored with
     *                            Laravel's native tags, needed to forget it.
     */
    protected function trackTags(array $tags, string $name, array $entryTags = []): void
    {
        $entry = $entryTags ? ['key' => $name, 'tags' => $entryTags] : $name;

        foreach ($tags as $tag) {
            $indexKey = $this->tagIndexKey($tag);

            // Read current list of keys filed under this tag (empty if none).
            $keys = Cache::get($indexKey, []);

            // Avoid duplicates if the same key gets re-cached.
            if (!in_array($entry, $keys, true)) {
                $keys[] = $entry;

                // forever() — no TTL. The index has to outlive its entries.
                Cache::forever($indexKey, $keys);
            }
        }
    }

    /**
     * Manual replacement for Cache::tags($tags)->flush() on non-taggable stores.
     *
     * For each tag: read its index, forget every cache key in the list,
     * then forget the index entry itself.
     *
     * Returns true if at least one key (data or index) was actually deleted.
     */
    protected function flushTrackedTags(array $tags): bool
    {
        $flushed = false;

        foreach ($tags as $tag) {
            $indexKey = $this->tagIndexKey($tag);

            // List of cache keys we previously filed under this tag.
            $keys = Cache::get($indexKey, []);

            // Forget the actual cached values one by one.
            // Cache::forget() returns false for already-expired/missing keys,
            // which is harmless — we just don't flip $flushed in that case.
            foreach ($keys as $key) {
                $forgotten = is_array($key) ? Cache::tags($key['tags'])->forget($key['key']) : Cache::forget($key);
                $flushed = $forgotten || $flushed;
            }

            // Throw the index card away too, so the next remember() rebuilds
            // it from scratch instead of carrying stale entries forward.
            $flushed = Cache::forget($indexKey) || $flushed;
        }

        return $flushed;
    }

    /**
     * Cache key under which a tag's index is stored.
     * sha1() keeps the key safe across all drivers (avoids odd characters
     * in tag names ending up in cache filenames or Redis keys).
     */
    protected function tagIndexKey(string $tag): string
    {
        return self::TAG_INDEX_PREFIX . sha1($tag);
    }
}
