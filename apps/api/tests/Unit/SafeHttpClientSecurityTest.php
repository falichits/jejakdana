<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Pipeline\Contracts\DnsResolverInterface;
use App\Domain\Pipeline\Exceptions\CircuitOpenException;
use App\Domain\Pipeline\Exceptions\RobotsDisallowedException;
use App\Domain\Pipeline\Exceptions\UnsafeUrlException;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Services\ArchiveStorageService;
use App\Domain\Pipeline\Services\CircuitBreaker;
use App\Domain\Pipeline\Services\HostRateLimiter;
use App\Domain\Pipeline\Services\NativeDnsResolver;
use App\Domain\Pipeline\Services\RobotsChecker;
use App\Domain\Pipeline\Services\SafeHttpClient;
use App\Domain\Shared\Enums\StatusSumberPipeline;
use Database\Seeders\PipelineSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SafeHttpClientSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_blocks_private_loopback_metadata_and_non_goid_urls(): void
    {
        $client = app(SafeHttpClient::class);

        $blockedWithPublicDns = [
            'http://127.0.0.1/admin',
            'http://169.254.169.254/latest/meta-data/',
            'http://10.0.0.5/internal',
            'http://[::1]/admin',
            'https://evil.example.com/lpse',
            'https://evilgo.id/lpse',
            'https://lpse.surabaya.go.id@127.0.0.1/admin',
            'https://127.0.0.1\\@lpse.surabaya.go.id/admin',
            'file:///etc/passwd',
            'gopher://lpse.surabaya.go.id:6379/_INFO',
        ];

        foreach ($blockedWithPublicDns as $url) {
            try {
                $client->validateUrl($url, static fn (): array => ['103.24.56.10']);
                $this->fail("Expected UnsafeUrlException for blocked URL: {$url}");
            } catch (UnsafeUrlException) {
                $this->addToAssertionCount(1);
            }
        }

        // Valid .go.id domain resolving to private / loopback / metadata / IPv6 ULA or empty DNS must be blocked
        $unsafeDnsResults = [
            ['192.168.1.10'],
            ['10.0.0.1'],
            ['172.16.5.4'],
            ['127.0.0.1'],
            ['169.254.169.254'],
            ['::1'],
            ['fe80::1'],
            ['fc00::1'],
            ['103.24.56.10', '192.168.1.10'],
            [],
        ];

        foreach ($unsafeDnsResults as $ips) {
            try {
                $client->validateUrl('https://lpse.surabaya.go.id/eproc4/lelang', static fn (): array => $ips);
                $this->fail('Expected UnsafeUrlException for unsafe DNS result: '.implode(',', $ips));
            } catch (UnsafeUrlException) {
                $this->addToAssertionCount(1);
            }
        }

        // Valid .go.id domain resolving to a public IP must succeed
        $client->validateUrl('https://lpse.surabaya.go.id/eproc4/lelang', static fn (): array => ['103.24.56.10']);
        $this->addToAssertionCount(1);
    }

    public function test_blocks_redirect_from_goid_to_metadata_ip(): void
    {
        Http::fake([
            'https://lpse.surabaya.go.id/eproc4/lelang' => Http::response('', 302, [
                'Location' => 'http://169.254.169.254/latest/meta-data/',
            ]),
        ]);

        $client = app(SafeHttpClient::class);

        try {
            $client->get(
                'https://lpse.surabaya.go.id/eproc4/lelang',
                'lpse_surabaya',
                bypassRateLimit: true,
                dnsResolver: static fn (): array => ['103.24.56.10']
            );
            $this->fail('Expected UnsafeUrlException on redirect to metadata IP.');
        } catch (UnsafeUrlException) {
            Http::assertSentCount(1);
        }
    }

    public function test_follows_relative_redirects_and_stops_after_max_three_hops(): void
    {
        Http::fake([
            'https://lpse.surabaya.go.id/eproc4' => Http::response('', 302, [
                'Location' => '/eproc4/lelang',
            ]),
            'https://lpse.surabaya.go.id/eproc4/lelang' => Http::response('<html>LPSE</html>', 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
            ]),
        ]);

        $client = app(SafeHttpClient::class);
        $result = $client->get(
            'https://lpse.surabaya.go.id/eproc4',
            'lpse_surabaya',
            bypassRateLimit: true,
            dnsResolver: static fn (): array => ['103.24.56.10']
        );

        $this->assertSame(200, $result['status']);
        $this->assertSame('<html>LPSE</html>', $result['body']);
        $this->assertSame('text/html; charset=UTF-8', $result['content_type']);
        $this->assertSame('https://lpse.surabaya.go.id/eproc4/lelang', $result['final_url']);

        Http::assertSent(static fn ($request): bool => $request->hasHeader('User-Agent', (string) config('jejakdana.user_agent')));

        // 4 redirects exceed max 3 hops
        Http::fake([
            'https://lpse.surabaya.go.id/hop0' => Http::response('', 302, ['Location' => '/hop1']),
            'https://lpse.surabaya.go.id/hop1' => Http::response('', 302, ['Location' => '/hop2']),
            'https://lpse.surabaya.go.id/hop2' => Http::response('', 302, ['Location' => '/hop3']),
            'https://lpse.surabaya.go.id/hop3' => Http::response('', 302, ['Location' => '/hop4']),
            'https://lpse.surabaya.go.id/hop4' => Http::response('ok', 200),
        ]);

        $this->expectException(UnsafeUrlException::class);
        $client->get(
            'https://lpse.surabaya.go.id/hop0',
            'lpse_surabaya',
            bypassRateLimit: true,
            dnsResolver: static fn (): array => ['103.24.56.10']
        );
    }

    public function test_robots_checker_respects_disallow_and_allow_rules(): void
    {
        $robots = implode("\n", [
            'User-agent: *',
            'Disallow: /eproc4/private',
            'Allow: /eproc4/lelang',
            'Disallow: /eproc4',
        ]);

        $checker = app(RobotsChecker::class);

        $this->assertFalse($checker->isAllowed('https://lpse.surabaya.go.id/eproc4/private/123', $robots));
        $this->assertTrue($checker->isAllowed('https://lpse.surabaya.go.id/eproc4/lelang/123', $robots));
        $this->assertFalse($checker->isAllowed('https://lpse.surabaya.go.id/eproc4/admin', $robots));

        // JejakDana user-agent section overrides wildcard section
        $specificRobots = implode("\n", [
            'User-agent: *',
            'Allow: /',
            '',
            'User-agent: JejakDana',
            'Disallow: /eproc4/lelang',
        ]);

        $this->assertFalse($checker->isAllowed('https://lpse.surabaya.go.id/eproc4/lelang/123', $specificRobots));

        // Verify RobotsDisallowedException class exists and is throwable
        $this->assertInstanceOf(\RuntimeException::class, new RobotsDisallowedException('Disallowed by robots.txt'));

        // Verify fetching & caching robots.txt from HTTP when no override is supplied
        Cache::flush();
        $this->app->instance(DnsResolverInterface::class, new class implements DnsResolverInterface
        {
            public function resolve(string $host): array
            {
                return ['103.24.56.10'];
            }
        });

        Http::fake([
            'https://lpse.malangkota.go.id/robots.txt' => Http::response("User-agent: *\nDisallow: /eproc4/private\n", 200),
        ]);

        $freshChecker = app(RobotsChecker::class);
        $this->assertFalse($freshChecker->isAllowed('https://lpse.malangkota.go.id/eproc4/private/1'));
        $this->assertTrue($freshChecker->isAllowed('https://lpse.malangkota.go.id/eproc4/lelang/1'));
        Http::assertSentCount(1);
    }

    public function test_circuit_breaker_opens_after_three_failures_and_resets_on_success(): void
    {
        $this->seed(PipelineSourceSeeder::class);
        $source = PipelineSource::where('kode', 'lpse_surabaya')->firstOrFail();
        $cb = app(CircuitBreaker::class);

        $cb->assertClosed($source);

        $cb->recordFailure($source);
        $this->assertSame(1, $source->fresh()->consecutive_failures);
        $this->assertNull($source->fresh()->circuit_open_until);
        $cb->assertClosed($source->fresh());

        $cb->recordFailure($source);
        $this->assertSame(2, $source->fresh()->consecutive_failures);
        $this->assertNull($source->fresh()->circuit_open_until);
        $cb->assertClosed($source->fresh());

        $cb->recordFailure($source);
        $opened = $source->fresh();
        $this->assertSame(3, $opened->consecutive_failures);
        $this->assertNotNull($opened->circuit_open_until);
        $this->assertSame(StatusSumberPipeline::ErrorSementara, $opened->status);

        $thrown = false;
        try {
            $cb->assertClosed($opened);
        } catch (CircuitOpenException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'Expected CircuitOpenException after 3rd failure.');

        $cb->recordSuccess($opened);
        $reset = $source->fresh();
        $this->assertSame(0, $reset->consecutive_failures);
        $this->assertNull($reset->circuit_open_until);
        $this->assertSame(StatusSumberPipeline::Aktif, $reset->status);
        $this->assertNotNull($reset->last_success_at);
        $cb->assertClosed($reset);
    }

    public function test_archive_storage_service_stores_raw_payload_with_sha256_in_minio(): void
    {
        Storage::fake('minio_archives');

        $rawHtml = "<html><body><h1>Pengumuman Lelang Surabaya</h1></body></html>\n";
        $expectedHash = hash('sha256', $rawHtml);
        $expectedSize = strlen($rawHtml);

        $service = app(ArchiveStorageService::class);
        $result = $service->store('lpse_surabaya', 'html', $rawHtml);

        $this->assertSame($expectedHash, $result['hash_sha256']);
        $this->assertSame($expectedSize, $result['size_bytes']);
        $this->assertStringStartsWith('lpse_surabaya/'.now()->format('Y/m/d').'/', $result['object_key']);
        $this->assertStringEndsWith("/{$expectedHash}.html", $result['object_key']);

        Storage::disk('minio_archives')->assertExists($result['object_key']);
        $this->assertSame($rawHtml, Storage::disk('minio_archives')->get($result['object_key']));
    }

    public function test_host_rate_limiter_and_native_dns_resolver_behave_safely(): void
    {
        Cache::flush();
        config([
            'jejakdana.rate_limit_min_ms' => 100,
            'jejakdana.rate_limit_max_ms' => 100,
            'jejakdana.rate_limit_jitter_pct' => 0,
        ]);

        $limiter = app(HostRateLimiter::class);

        $start = microtime(true);
        $limiter->throttle('lpse.surabaya.go.id');
        $limiter->throttle('lpse.surabaya.go.id');
        $elapsedMs = (microtime(true) - $start) * 1000.0;

        $this->assertGreaterThanOrEqual(85.0, $elapsedMs);

        $resolver = app(DnsResolverInterface::class);
        $this->assertInstanceOf(NativeDnsResolver::class, $resolver);
        $this->assertSame([], $resolver->resolve(''));
        $this->assertSame(['127.0.0.1'], $resolver->resolve('127.0.0.1'));
        $this->assertSame([], $resolver->resolve('nonexistent-invalid-domain-jejakdana.invalid'));
    }

    public function test_probe_lpse_command_updates_pipeline_sources_and_writes_report(): void
    {
        $this->seed(PipelineSourceSeeder::class);
        Cache::flush();

        config([
            'jejakdana.rate_limit_min_ms' => 0,
            'jejakdana.rate_limit_max_ms' => 0,
            'jejakdana.rate_limit_jitter_pct' => 0,
        ]);

        $this->app->instance(DnsResolverInterface::class, new class implements DnsResolverInterface
        {
            public function resolve(string $host): array
            {
                return ['103.24.56.10'];
            }
        });

        Http::fake([
            'https://lpse.surabaya.go.id/robots.txt' => Http::response("User-agent: *\nAllow: /eproc4/lelang\n", 200),
            'https://lpse.surabaya.go.id/eproc4/lelang' => Http::response('<html><body>SPSE Pengumuman Lelang</body></html>', 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
            ]),
            'https://lpse.sidoarjokab.go.id/robots.txt' => Http::response("User-agent: *\nDisallow: /eproc4/lelang\n", 200),
            'https://lpse.malangkota.go.id/robots.txt' => Http::response('<html><title>Attention Required! | Cloudflare</title></html>', 403),
        ]);

        $outputPath = storage_path('app/test-data-sources.md');
        File::delete($outputPath);

        try {
            $this->artisan('jejakdana:probe-lpse', ['--output' => $outputPath])
                ->assertExitCode(0);

            $this->assertFileExists($outputPath);
            $markdown = File::get($outputPath);
            $this->assertStringContainsString('lpse_surabaya', $markdown);
            $this->assertStringContainsString('lpse_sidoarjo', $markdown);
            $this->assertStringContainsString('lpse_malang', $markdown);
            $this->assertStringContainsString('103.24.56.10', $markdown);

            $surabaya = PipelineSource::where('kode', 'lpse_surabaya')->firstOrFail();
            $this->assertTrue($surabaya->robots_allowed);
            $this->assertNotNull($surabaya->robots_checked_at);
            $this->assertSame(StatusSumberPipeline::Aktif, $surabaya->status);
            $this->assertNotNull($surabaya->last_success_at);

            $sidoarjo = PipelineSource::where('kode', 'lpse_sidoarjo')->firstOrFail();
            $this->assertFalse($sidoarjo->robots_allowed);
            $this->assertSame(StatusSumberPipeline::RobotsDisallow, $sidoarjo->status);

            $malang = PipelineSource::where('kode', 'lpse_malang')->firstOrFail();
            $this->assertFalse($malang->robots_allowed);
            $this->assertSame(StatusSumberPipeline::DiblokirBot, $malang->status);
        } finally {
            File::delete($outputPath);
        }
    }
}
