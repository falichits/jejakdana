<?php

return [
    'npwp_pepper' => env('APP_NPWP_PEPPER'),
    'allowed_crawl_domains' => ['.go.id', '.inaproc.id'],
    'rate_limit_min_ms' => 2000,
    'rate_limit_max_ms' => 3000,
    'rate_limit_jitter_pct' => 40,
    'circuit_failure_threshold' => 3,
    'circuit_cooldown_seconds' => 3600,
    'findings_version' => 'v1.0',
    'user_agent' => 'JejakDana/1.0 (+https://jejakdana.id/bot; kontak@jejakdana.id)',
    'meilisearch_host' => env('MEILISEARCH_HOST', 'http://meilisearch:7700'),
    'meilisearch_key' => env('MEILISEARCH_KEY', ''),
    'meilisearch_prefix' => env('MEILISEARCH_PREFIX') ?: 'jejakdana_',
    'api_read_rate_limit' => (int) (env('API_READ_RATE_LIMIT') ?: 120),
    'trusted_proxies' => array_values(array_filter(array_map(
        static fn (string $entry): string => trim($entry),
        explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16')),
    ))),
];
