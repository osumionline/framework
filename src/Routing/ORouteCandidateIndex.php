<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Routing;

/**
 * Filter route candidates without compiling unrelated literal patterns.
 *
 * Only simple ASCII paths made of literal segments are indexed as exact
 * matches. Every other route is conservatively retained as a general
 * candidate, so ORouteCheck remains responsible for matching its syntax.
 *
 * Entries preserve the iteration order of the route-table snapshot, including
 * when its public keys are sparse or non-sequential.
 *
 * @internal
 */
final class ORouteCandidateIndex {
    private const string SIMPLE_LITERAL_PATTERN =
        '~^/(?:[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*)?$~D';

    /** @var array<string, list<array{position: int, key: int|string}>> */
    private array $exact = [];

    /** @var list<array{position: int, key: int|string}> */
    private array $general = [];

    /**
     * Index a snapshot of registered routes by their literal URL patterns.
     *
     * @param array<int|string, array{url: string}> $routes Route table snapshot.
     */
    public function __construct(array $routes) {
        $position = 0;

        foreach ($routes as $key => $route) {
            $pattern = $route['url'] ?? null;
            $entry = [
                'position' => $position,
                'key' => $key
            ];

            if (
                is_string($pattern) &&
                preg_match(self::SIMPLE_LITERAL_PATTERN, $pattern) === 1
            ) {
                $this->exact[$pattern][] = $entry;
            } else {
                $this->general[] = $entry;
            }

            $position++;
        }
    }

    /**
     * Return route-table keys that could match the supplied URL.
     *
     * The two already ordered sets are merged by original declaration order.
     * Unmatched simple literal routes are omitted; dynamic and unusual patterns
     * are always examined by the original matcher.
     *
     * @param string $url Requested URL, without query-string processing.
     *
     * @return list<int|string> Candidate route-table keys in declaration order.
     */
    public function getCandidateKeys(string $url): array {
        $exact = $this->exact[$url] ?? [];
        $general = $this->general;

        if ($exact === []) {
            return array_column($general, 'key');
        }

        if ($general === []) {
            return array_column($exact, 'key');
        }

        $keys = [];
        $exact_index = 0;
        $general_index = 0;
        $exact_count = count($exact);
        $general_count = count($general);

        while (
            $exact_index < $exact_count ||
            $general_index < $general_count
        ) {
            if (
                $general_index >= $general_count ||
                (
                    $exact_index < $exact_count &&
                    $exact[$exact_index]['position'] <
                    $general[$general_index]['position']
                )
            ) {
                $keys[] = $exact[$exact_index]['key'];
                $exact_index++;
            } else {
                $keys[] = $general[$general_index]['key'];
                $general_index++;
            }
        }

        return $keys;
    }
}