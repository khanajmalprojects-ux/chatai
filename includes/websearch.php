<?php
declare(strict_types=1);

/**
 * chataiopensource - web-search grounding for the Search Arena (LMArena parity).
 *
 * Provider registry with a free default: DuckDuckGo Instant Answers needs no
 * key and works today (verified live). Tavily / Serper / Brave plug in when
 * their env keys exist and are preferred in that order. Every adapter returns
 * the same {url,title,snippet} shape so battles, citations and tests only
 * speak one dialect.
 *
 * HTTP is injectable ($fetch) so the suite never touches the network:
 *   fn(string $url, array $headers, ?array $post): array{status:int,body:string}
 */

if (!function_exists('websearch_providers')) {
    /**
     * @return list<array{slug:string,label:string,key_env:?string,free:bool}>
     */
    function websearch_providers(): array
    {
        return [
            ['slug' => 'tavily', 'label' => 'Tavily', 'key_env' => 'CHATAIOPS_TAVILY_API_KEY', 'free' => false],
            ['slug' => 'serper', 'label' => 'Serper', 'key_env' => 'CHATAIOPS_SERPER_API_KEY', 'free' => false],
            ['slug' => 'brave', 'label' => 'Brave Search', 'key_env' => 'CHATAIOPS_BRAVE_API_KEY', 'free' => false],
            ['slug' => 'duckduckgo', 'label' => 'DuckDuckGo', 'key_env' => null, 'free' => true],
        ];
    }
}

if (!function_exists('websearch_active_provider')) {
    /**
     * First configured provider, best quality first. DuckDuckGo needs no key,
     * so search is always available unless explicitly disabled.
     */
    function websearch_active_provider(): ?string
    {
        if (env('CHATAIOPS_SEARCH_DISABLED', '') !== '') {
            return null;
        }
        foreach (websearch_providers() as $provider) {
            $envVar = $provider['key_env'];
            if ($envVar === null) {
                return $provider['slug'];
            }
            $key = env($envVar, '');
            // Legacy alias: SERP key fills the Serper slot.
            if ((!is_string($key) || trim($key) === '') && $provider['slug'] === 'serper') {
                $key = env('CHATAIOPS_SERP_API_KEY', '');
            }
            if (is_string($key) && trim($key) !== '') {
                return $provider['slug'];
            }
        }
        return 'duckduckgo';
    }
}

if (!function_exists('websearch_paid_cost')) {
    /**
     * The estimated cost in USD of a search against the ACTIVE provider.
     * 0 when the active provider is free (DuckDuckGo) or no paid provider is
     * configured - charging for a free search would inflate the operator's
     * recorded spend and trip the global cap on searches that cost nothing.
     */
    function websearch_paid_cost(): float
    {
        $slug = websearch_active_provider();
        if ($slug === null) {
            return 0.0;
        }
        foreach (websearch_providers() as $p) {
            if ($p['slug'] === $slug) {
                if ($p['free']) {
                    return 0.0;
                }
                $raw = trim((string) env('CHATAIOPS_WEBSEARCH_COST_USD', '0.005'));
                return is_numeric($raw) && (float) $raw > 0 ? (float) $raw : 0.0;
            }
        }
        return 0.0;
    }
}

if (!function_exists('websearch_default_fetch')) {
    /** @return array{status:int,body:string} */
    function websearch_default_fetch(string $url, array $headers = [], ?array $post = null): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => ''];
        }
        $ch = curl_init();
        $curlHeaders = ['Accept: application/json'];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . $value;
        }
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_ENCODING => '',
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post));
            $curlHeaders[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => is_string($body) ? $body : ''];
    }
}

if (!function_exists('websearch_clean_result')) {
    /** @return array{url:string,title:string,snippet:string}|null */
    function websearch_clean_result(mixed $url, mixed $title, mixed $snippet): ?array
    {
        $clean = validate_url((string) $url);
        if ($clean === null) {
            return null;
        }
        $host = strtolower((string) parse_url($clean, PHP_URL_HOST));
        if ($host === 'duckduckgo.com' || str_ends_with($host, '.duckduckgo.com')) {
            return null;
        }
        $title = trim(clean_text((string) $title, 200));
        $snippet = trim(clean_text((string) $snippet, 500));
        if ($title === '' && $snippet === '') {
            return null;
        }
        return ['url' => $clean, 'title' => $title !== '' ? $title : $clean, 'snippet' => $snippet];
    }
}

if (!function_exists('websearch_parse_duckduckgo')) {
    /** @return list<array{url:string,title:string,snippet:string}> */
    function websearch_parse_duckduckgo(string $body, int $count): array
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        $seen = [];
        $push = static function (?array $row) use (&$out, &$seen, $count): void {
            if ($row === null || count($out) >= $count) {
                return;
            }
            if (isset($seen[$row['url']])) {
                return;
            }
            $seen[$row['url']] = true;
            $out[] = $row;
        };
        if (!empty($decoded['AbstractURL'])) {
            $push(websearch_clean_result(
                $decoded['AbstractURL'],
                $decoded['AbstractSource'] ?? $decoded['Heading'] ?? '',
                $decoded['Abstract'] ?? ''
            ));
        }
        foreach ((array) ($decoded['RelatedTopics'] ?? []) as $topic) {
            if (!is_array($topic)) {
                continue;
            }
            if (isset($topic['Topics']) && is_array($topic['Topics'])) {
                foreach ($topic['Topics'] as $sub) {
                    if (!is_array($sub)) {
                        continue;
                    }
                    $push(websearch_clean_result($sub['FirstURL'] ?? '', '', $sub['Text'] ?? ''));
                }
                continue;
            }
            $push(websearch_clean_result($topic['FirstURL'] ?? '', '', $topic['Text'] ?? ''));
        }
        return $out;
    }
}

if (!function_exists('websearch_query')) {
    /**
     * Run one grounded search. Never throws: failures yield an empty result
     * list so the battle degrades to ungrounded rather than 500ing.
     *
     * @return array{provider:string,results:list<array{url:string,title:string,snippet:string}>}
     */
    function websearch_query(string $query, int $count = 5, ?callable $fetch = null, ?string $provider = null): array
    {
        $query = trim(mb_substr($query, 0, 400, 'UTF-8'));
        $count = max(1, min(10, $count));
        $fetch ??= 'websearch_default_fetch';
        $slug = $provider ?? websearch_active_provider() ?? 'duckduckgo';

        try {
            $parsed = match ($slug) {
                'tavily' => (static function () use ($fetch, $query, $count): array {
                    $key = (string) env('CHATAIOPS_TAVILY_API_KEY', '');
                    $res = $fetch('https://api.tavily.com/search', [], [
                        'api_key' => $key, 'query' => $query,
                        'max_results' => $count, 'include_answer' => false,
                    ]);
                    $decoded = json_decode($res['body'], true);
                    $out = [];
                    foreach ((array) ($decoded['results'] ?? []) as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $clean = websearch_clean_result($row['url'] ?? '', $row['title'] ?? '', $row['content'] ?? '');
                        if ($clean !== null) {
                            $out[] = $clean;
                        }
                        if (count($out) >= $count) {
                            break;
                        }
                    }
                    return $out;
                })(),
                'serper' => (static function () use ($fetch, $query, $count): array {
                    $key = (string) env('CHATAIOPS_SERPER_API_KEY', '');
                    $res = $fetch('https://google.serper.dev/search', ['X-API-KEY' => $key, 'Content-Type' => 'application/json'], ['q' => $query]);
                    $decoded = json_decode($res['body'], true);
                    $out = [];
                    foreach ((array) ($decoded['organic'] ?? []) as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $clean = websearch_clean_result($row['link'] ?? '', $row['title'] ?? '', $row['snippet'] ?? '');
                        if ($clean !== null) {
                            $out[] = $clean;
                        }
                        if (count($out) >= $count) {
                            break;
                        }
                    }
                    return $out;
                })(),
                'brave' => (static function () use ($fetch, $query, $count): array {
                    $key = (string) env('CHATAIOPS_BRAVE_API_KEY', '');
                    $res = $fetch(
                        'https://api.search.brave.com/res/v1/web/search?q=' . urlencode($query) . '&count=' . $count,
                        ['X-Subscription-Token' => $key]
                    );
                    $decoded = json_decode($res['body'], true);
                    $out = [];
                    foreach ((array) ($decoded['web']['results'] ?? []) as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $clean = websearch_clean_result($row['url'] ?? '', $row['title'] ?? '', $row['description'] ?? '');
                        if ($clean !== null) {
                            $out[] = $clean;
                        }
                        if (count($out) >= $count) {
                            break;
                        }
                    }
                    return $out;
                })(),
                default => (static function () use ($fetch, $query, $count): array {
                    $res = $fetch(
                        'https://api.duckduckgo.com/?q=' . urlencode($query) . '&format=json&no_html=1&skip_disambig=1'
                    );
                    return websearch_parse_duckduckgo($res['body'], $count);
                })(),
            };
        } catch (Throwable) {
            return ['provider' => $slug, 'results' => []];
        }
        return ['provider' => $slug, 'results' => array_slice($parsed, 0, $count)];
    }
}

if (!function_exists('websearch_grounding_block')) {
    /**
     * Numbered source list appended to the system prompt. Both models get the
     * identical block, so grounding never advantages one side. Models cite as
     * [1], [2] matching the rendered citation list.
     */
    function websearch_grounding_block(array $results): string
    {
        if ($results === []) {
            return '';
        }
        $lines = ['Use these web sources to ground factual claims. Cite them inline as [1], [2], etc.'];
        foreach (array_values($results) as $i => $row) {
            $n = $i + 1;
            $lines[] = "[{$n}] " . $row['title'] . ' — ' . $row['url'];
            if ($row['snippet'] !== '') {
                $lines[] = '    ' . $row['snippet'];
            }
        }
        return implode("\n", $lines);
    }
}
