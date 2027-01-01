<?php

declare(strict_types=1);

namespace Jbrada\Semverdict\Tests\Unit;

use Jbrada\Semverdict\Archive\ArchiveCache;
use Jbrada\Semverdict\Archive\ArchiveException;
use Jbrada\Semverdict\Repository\Release;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class ArchiveCacheTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/semverdict-test-' . uniqid();
        mkdir($this->workDir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->workDir));
    }

    public function testExtractsFlatZip(): void
    {
        $zipPath = $this->makeZip(['registration.php' => '<?php // flat']);
        $cache = $this->cacheServing($zipPath);

        $root = $cache->getSourceDir('acme/demo', $this->release('1.0.0'));

        self::assertFileExists($root . '/registration.php');
    }

    public function testStripsSingleWrapperDirectory(): void
    {
        $zipPath = $this->makeZip(['acme-demo-abc123/registration.php' => '<?php // wrapped']);
        $cache = $this->cacheServing($zipPath);

        $root = $cache->getSourceDir('acme/demo', $this->release('1.0.0'));

        self::assertStringEndsWith('/acme-demo-abc123', $root);
        self::assertFileExists($root . '/registration.php');
    }

    public function testCacheHitSkipsDownload(): void
    {
        $zipPath = $this->makeZip(['registration.php' => '<?php']);
        $downloads = 0;
        $cache = new ArchiveCache(
            $this->workDir . '/cache',
            httpDownload: function (string $url, string $dest) use ($zipPath, &$downloads): void {
                ++$downloads;
                copy($zipPath, $dest);
            },
        );

        $first = $cache->getSourceDir('acme/demo', $this->release('1.0.0'));
        $second = $cache->getSourceDir('acme/demo', $this->release('1.0.0'));

        self::assertSame($first, $second);
        self::assertSame(1, $downloads);
    }

    public function testIncompleteCacheEntryIsRefetched(): void
    {
        $zipPath = $this->makeZip(['registration.php' => '<?php']);
        $cache = $this->cacheServing($zipPath);
        $release = $this->release('1.0.0');

        // Simulate an interrupted extract: directory exists but no .complete marker.
        $staleDir = $this->workDir . '/cache/acme/demo/' . $release->normalized;
        mkdir($staleDir . '/src', 0777, true);
        file_put_contents($staleDir . '/src/half-written.php', '<?php');

        $root = $cache->getSourceDir('acme/demo', $release);

        self::assertFileExists($root . '/registration.php');
        self::assertFileDoesNotExist($root . '/half-written.php');
    }

    public function testCorruptMarkerTriggersRefetch(): void
    {
        $zipPath = $this->makeZip(['registration.php' => '<?php']);
        $downloads = 0;
        $cache = new ArchiveCache(
            $this->workDir . '/cache',
            httpDownload: function (string $url, string $dest) use ($zipPath, &$downloads): void {
                ++$downloads;
                copy($zipPath, $dest);
            },
        );
        $release = $this->release('1.0.0');

        $root = $cache->getSourceDir('acme/demo', $release);
        // An empty marker must not be trusted (it would resolve to the release dir itself).
        file_put_contents(dirname($root) . '/.complete', '');

        $again = $cache->getSourceDir('acme/demo', $release);

        self::assertSame(2, $downloads);
        self::assertSame($root, $again);
        self::assertFileExists($again . '/registration.php');
    }

    public function testMarkerPointingOutsideLayoutIsRejected(): void
    {
        $zipPath = $this->makeZip(['registration.php' => '<?php']);
        $cache = $this->cacheServing($zipPath);
        $release = $this->release('1.0.0');

        $root = $cache->getSourceDir('acme/demo', $release);
        file_put_contents(dirname($root) . '/.complete', 'src/..');

        $again = $cache->getSourceDir('acme/demo', $release);

        self::assertSame($root, $again);
    }

    public function testRejectsInvalidPackageName(): void
    {
        $cache = $this->cacheServing('/nonexistent');

        $this->expectException(ArchiveException::class);
        $this->expectExceptionMessage('Invalid package name');
        $cache->getSourceDir('../../etc', $this->release('1.0.0'));
    }

    public function testFlattensUnsafeVersionDirectoryNames(): void
    {
        $zipPath = $this->makeZip(['registration.php' => '<?php']);
        $cache = $this->cacheServing($zipPath);
        $release = new Release('dev-feature/x', 'dev-feature/x', 'https://example.test/dev.zip', 'zip', null);

        $root = $cache->getSourceDir('acme/demo', $release);

        self::assertStringContainsString('/cache/acme/demo/dev-feature_x/', $root);
        self::assertFileExists($root . '/registration.php');
    }

    public function testCredentialsAreResolvedPerDistUrl(): void
    {
        $zipPath = $this->makeZip(['registration.php' => '<?php']);
        $sent = [];
        $cache = new ArchiveCache(
            $this->workDir . '/cache',
            static fn (string $url): ?string => str_starts_with($url, 'https://repo.example/') ? 'user:secret' : null,
            function (string $url, string $dest, ?string $auth) use ($zipPath, &$sent): void {
                $sent[$url] = $auth;
                copy($zipPath, $dest);
            },
        );

        $cache->getSourceDir('acme/demo', new Release('1.0.0', '1.0.0.0', 'https://repo.example/a.zip', 'zip', null));
        $cache->getSourceDir('acme/demo', new Release('1.0.1', '1.0.1.0', 'https://cdn.example/b.zip', 'zip', null));

        self::assertSame(
            ['https://repo.example/a.zip' => 'user:secret', 'https://cdn.example/b.zip' => null],
            $sent,
        );
    }

    public function testRejectsEntryLargerThanDeclared(): void
    {
        $zipPath = $this->makeZip(['bomb.php' => str_repeat("\0", 1_000_000)]);
        // Forge the declared size in both the local and the central header.
        $forged = str_replace(pack('V', 1_000_000), pack('V', 10), (string) file_get_contents($zipPath), $count);
        self::assertSame(2, $count);
        file_put_contents($zipPath, $forged);

        $this->assertExtractionFails($this->cacheServing($zipPath), 'declared size');
    }

    public function testRejectsArchiveExceedingExtractedSizeLimit(): void
    {
        $zipPath = $this->makeZip(['a.php' => str_repeat('a', 600), 'b.php' => str_repeat('b', 600)]);

        $this->assertExtractionFails($this->cacheServing($zipPath, maxExtractedBytes: 1000), 'byte limit');
    }

    public function testRejectsArchiveWithTooManyEntries(): void
    {
        $zipPath = $this->makeZip(['a.php' => 'a', 'b.php' => 'b', 'c.php' => 'c']);

        $this->assertExtractionFails($this->cacheServing($zipPath, maxEntries: 2), 'entries');
    }

    public function testRejectsPathTraversal(): void
    {
        $zipPath = $this->makeZip(['../../escaped.php' => '<?php', 'ok.php' => '<?php']);

        $this->assertExtractionFails($this->cacheServing($zipPath), 'escapes the archive root');
        self::assertSame([], glob($this->workDir . '/cache/acme/demo/*.php'));
    }

    private function assertExtractionFails(ArchiveCache $cache, string $message): void
    {
        $release = $this->release('1.0.0');
        try {
            $cache->getSourceDir('acme/demo', $release);
            self::fail('The archive should have been rejected.');
        } catch (ArchiveException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        $releaseDir = $this->workDir . '/cache/acme/demo/' . $release->normalized;
        self::assertSame(['.', '..'], scandir($releaseDir), 'a rejected archive must leave nothing behind');
    }

    public function testFailsWithoutZipDist(): void
    {
        $cache = $this->cacheServing('/nonexistent');
        $release = new Release('1.0.0', '1.0.0.0', null, null, null);

        $this->expectException(ArchiveException::class);
        $cache->getSourceDir('acme/demo', $release);
    }

    private function cacheServing(string $zipPath, int $maxExtractedBytes = 1_000_000, int $maxEntries = 100): ArchiveCache
    {
        return new ArchiveCache(
            $this->workDir . '/cache',
            httpDownload: function (string $url, string $dest) use ($zipPath): void {
                copy($zipPath, $dest);
            },
            maxExtractedBytes: $maxExtractedBytes,
            maxEntries: $maxEntries,
        );
    }

    /**
     * @param array<string, string> $files path-in-zip => contents
     */
    private function makeZip(array $files): string
    {
        $zipPath = $this->workDir . '/fixture-' . uniqid() . '.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        foreach ($files as $path => $contents) {
            $zip->addFromString($path, $contents);
        }
        $zip->close();

        return $zipPath;
    }

    private function release(string $version): Release
    {
        return new Release($version, $version . '.0', 'https://example.test/' . $version . '.zip', 'zip', null);
    }
}
