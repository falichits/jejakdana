<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Search\Services\MeilisearchIndexService;
use App\Domain\Shared\Support\ApiResponse;
use App\Domain\Shared\Support\DomainValueFormatter;
use App\Domain\Wilayah\Models\Wilayah;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class DomainValueFormatterTest extends TestCase
{
    public function test_is_valid_uuid_validates_canonical_uuids_and_rejects_null_or_trailing_newlines(): void
    {
        $this->assertTrue(DomainValueFormatter::isValidUuid('550e8400-e29b-41d4-a716-446655440000'));
        $this->assertTrue(DomainValueFormatter::isValidUuid('550E8400-E29B-41D4-A716-446655440000'));

        $this->assertFalse(DomainValueFormatter::isValidUuid(null));
        $this->assertFalse(DomainValueFormatter::isValidUuid(''));
        $this->assertFalse(DomainValueFormatter::isValidUuid('not-a-uuid'));
        $this->assertFalse(DomainValueFormatter::isValidUuid("550e8400-e29b-41d4-a716-446655440000\n"));
        $this->assertFalse(DomainValueFormatter::isValidUuid('550e8400e29b41d4a716446655440000'));
    }

    public function test_format_decimal_formats_valid_numbers_and_returns_null_on_empty_or_malformed_values(): void
    {
        $this->assertNull(DomainValueFormatter::formatDecimal(null));
        $this->assertNull(DomainValueFormatter::formatDecimal(''));
        $this->assertNull(DomainValueFormatter::formatDecimal('   '));
        $this->assertNull(DomainValueFormatter::formatDecimal('abc'));
        $this->assertNull(DomainValueFormatter::formatDecimal('12.34.56'));
        $this->assertNull(DomainValueFormatter::formatDecimal("100\n200"));
        $this->assertNull(DomainValueFormatter::formatDecimal('Rp 100.000'));
        $this->assertNull(DomainValueFormatter::formatDecimal('1e5'));
        $this->assertNull(DomainValueFormatter::formatDecimal(INF));
        $this->assertNull(DomainValueFormatter::formatDecimal(NAN));

        $this->assertSame('0.00', DomainValueFormatter::formatDecimal(0));
        $this->assertSame('1500000000.00', DomainValueFormatter::formatDecimal('1500000000'));
        $this->assertSame('1500000000.50', DomainValueFormatter::formatDecimal(' 1500000000.5 '));
        $this->assertSame('-123.40', DomainValueFormatter::formatDecimal('-123.4'));
        $this->assertSame('45.67', DomainValueFormatter::formatDecimal('+45.67'));
        $this->assertSame('1234.00', DomainValueFormatter::formatDecimal(1234));
        $this->assertSame('1234.50', DomainValueFormatter::formatDecimal(1234.5));
    }

    public function test_format_wilayah_formats_model_or_returns_null(): void
    {
        $this->assertNull(DomainValueFormatter::formatWilayah(null));

        $wilayah = new Wilayah([
            'kode_bps' => '3578',
            'nama' => 'Kota Surabaya',
            'tipe' => 'kabkota',
        ]);

        $this->assertSame([
            'kode_bps' => '3578',
            'nama' => 'Kota Surabaya',
            'tipe' => 'kabkota',
        ], DomainValueFormatter::formatWilayah($wilayah));
    }

    public function test_api_response_success_applies_encoding_options_and_preserves_empty_meta_object(): void
    {
        $response = ApiResponse::success(
            ['progres_fisik_pct' => 68.0],
            [],
            [],
            200,
            [],
            JSON_PRESERVE_ZERO_FRACTION,
        );

        $content = (string) $response->getContent();
        $this->assertStringContainsString('"progres_fisik_pct":68.0', $content);
        $this->assertStringContainsString('"meta":{}', $content);
    }

    public function test_meilisearch_index_name_falls_back_to_default_prefix_when_blank(): void
    {
        $service = new MeilisearchIndexService;

        Config::set('jejakdana.meilisearch_prefix', '');
        $this->assertSame('jejakdana_paket', $service->indexName(MeilisearchIndexService::INDEX_PAKET));

        Config::set('jejakdana.meilisearch_prefix', '   ');
        $this->assertSame('jejakdana_penyedia', $service->indexName(MeilisearchIndexService::INDEX_PENYEDIA));

        Config::set('jejakdana.meilisearch_prefix', null);
        $this->assertSame('jejakdana_wilayah', $service->indexName(MeilisearchIndexService::INDEX_WILAYAH));

        Config::set('jejakdana.meilisearch_prefix', 'custom_');
        $this->assertSame('custom_paket', $service->indexName(MeilisearchIndexService::INDEX_PAKET));
    }

    public function test_jejakdana_config_falls_back_when_env_values_are_blank(): void
    {
        $keys = ['MEILISEARCH_PREFIX', 'API_READ_RATE_LIMIT'];
        $backup = [];

        foreach ($keys as $key) {
            $backup[$key] = [
                'env' => array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
                'has_env' => array_key_exists($key, $_ENV),
                'server' => array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
                'has_server' => array_key_exists($key, $_SERVER),
                'getenv' => getenv($key),
            ];
            $_ENV[$key] = '';
            $_SERVER[$key] = '';
            putenv("{$key}=");
        }

        try {
            /** @var array<string, mixed> $loaded */
            $loaded = require config_path('jejakdana.php');

            $this->assertSame('jejakdana_', $loaded['meilisearch_prefix']);
            $this->assertSame(120, $loaded['api_read_rate_limit']);
        } finally {
            foreach ($keys as $key) {
                $state = $backup[$key];
                if ($state['has_env']) {
                    $_ENV[$key] = $state['env'];
                } else {
                    unset($_ENV[$key]);
                }

                if ($state['has_server']) {
                    $_SERVER[$key] = $state['server'];
                } else {
                    unset($_SERVER[$key]);
                }

                if ($state['getenv'] !== false) {
                    putenv("{$key}={$state['getenv']}");
                } else {
                    putenv($key);
                }
            }
        }
    }
}
