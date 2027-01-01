<?php

declare(strict_types=1);

namespace Jbrada\Semverdict\Archive;

use Jbrada\Semverdict\Repository\Release;
use Jbrada\Semverdict\Support\Dir;
use Jbrada\Semverdict\Support\Http;
use Jbrada\Semverdict\Support\PackageName;
use ZipArchive;

class ArchiveCache
{
    private const MARKER_FILE = '.complete';

    /** Far above any real module, low enough that a hostile package cannot fill the disk. */
    private const MAX_ARCHIVE_BYTES = 536_870_912; // 512 MiB
    private const MAX_EXTRACTED_BYTES = 2_147_483_648; // 2 GiB
    private const MAX_ENTRIES = 200_000;

    /** @var callable(string, string, ?string, ?int): void */
    private $httpDownload;

    /**
     * @param (\Closure(string): ?string)|null $authFor resolves the "user:pass" credentials for a
     *                                                  dist URL. Dist URLs come from repository
     *                                                  metadata and may name any host, so the
     *                                                  repository's own credentials must not be
     *                                                  attached to them unconditionally.
     */
    public function __construct(
        private readonly string $cacheDir,
        private readonly ?\Closure $authFor = null,
        ?callable $httpDownload = null,
        private readonly int $maxExtractedBytes = self::MAX_EXTRACTED_BYTES,
        private readonly int $maxEntries = self::MAX_ENTRIES,
    ) {
        $this->httpDownload = $httpDownload ?? Http::download(...);
    }

    /**
     * Downloads and extracts a release (cached), returning the module root directory.
     *
     * @throws ArchiveException
     */
    public function getSourceDir(string $packageName, Release $release): string
    {
        if (!$release->hasZipDist()) {
            throw new ArchiveException("Release {$release->version} has no zip dist.");
        }
        if (!PackageName::isValid($packageName)) {
            throw new ArchiveException("Invalid package name: {$packageName}");
        }

        $releaseDir = $this->cacheDir . '/' . $packageName . '/' . $this->versionDirName($release->normalized);
        $markerPath = $releaseDir . '/' . self::MARKER_FILE;

        if (is_file($markerPath)) {
            $relativeRoot = trim((string) file_get_contents($markerPath));
            $root = $releaseDir . '/' . $relativeRoot;
            // Only trust a marker that points at the extraction layout this class
            // writes; anything else (empty, corrupted) means refetch.
            if (preg_match('#^src(/[^/]+)?$#', $relativeRoot) === 1
                && !in_array(basename($relativeRoot), ['.', '..'], true)
                && is_dir($root)
            ) {
                return $root;
            }
        }

        // Missing or incomplete: wipe and fetch fresh. An interrupted earlier
        // run can leave a partial extraction behind, so a failed removal is an
        // error worth reporting rather than something to extract on top of.
        if (!Dir::remove($releaseDir)) {
            throw new ArchiveException("Cannot clear stale cache directory {$releaseDir}.");
        }
        if (!$this->makeDir($releaseDir)) {
            throw new ArchiveException("Cannot create cache directory {$releaseDir}.");
        }

        $zipPath = $releaseDir . '/dist.zip';
        $extractDir = $releaseDir . '/src';
        // Extract to a scratch directory and move it into place only once it is
        // complete, so an interruption never leaves a half-extracted "src".
        $stagingDir = $releaseDir . '/.staging';

        try {
            $auth = $this->authFor !== null ? ($this->authFor)($release->distUrl) : null;
            ($this->httpDownload)($release->distUrl, $zipPath, $auth, self::MAX_ARCHIVE_BYTES);
        } catch (\RuntimeException $e) {
            throw new ArchiveException("Download failed for {$release->version}: {$e->getMessage()}", previous: $e);
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new ArchiveException("Cannot open zip archive for {$release->version}.");
        }
        if (!$this->makeDir($stagingDir)) {
            $zip->close();
            throw new ArchiveException("Cannot create extraction directory {$stagingDir}.");
        }
        try {
            $this->extract($zip, $stagingDir);
        } catch (ArchiveException $e) {
            Dir::remove($stagingDir);
            throw new ArchiveException("Cannot extract zip archive for {$release->version}: {$e->getMessage()}", previous: $e);
        } finally {
            $zip->close();
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
        }
        if (!@rename($stagingDir, $extractDir)) {
            Dir::remove($stagingDir);
            throw new ArchiveException("Cannot finalize extraction directory {$extractDir}.");
        }

        $relativeRoot = 'src' . $this->detectSingleRootSuffix($extractDir);
        $root = $releaseDir . '/' . $relativeRoot;
        if ($this->isEmptyDir($root)) {
            throw new ArchiveException("Archive for {$release->version} extracted to an empty directory.");
        }

        if (file_put_contents($markerPath, $relativeRoot) === false) {
            throw new ArchiveException("Cannot write cache marker {$markerPath}.");
        }

        return $root;
    }

    /**
     * Extracts entry by entry instead of using ZipArchive::extractTo(), which
     * trusts the sizes declared in the archive: a forged entry declaring a few
     * bytes can inflate to gigabytes. Here no entry may exceed its declared
     * size, and the declared sizes together may not exceed the limit.
     *
     * Symlink entries are written as regular files, never as links.
     *
     * @throws ArchiveException
     */
    private function extract(ZipArchive $zip, string $destDir): void
    {
        if ($zip->numFiles > $this->maxEntries) {
            throw new ArchiveException("more than {$this->maxEntries} entries.");
        }

        $total = 0;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                throw new ArchiveException("unreadable entry #{$i}.");
            }
            $name = $stat['name'];
            $size = $stat['size'];
            $total += $size;
            if ($size < 0 || $total > $this->maxExtractedBytes) {
                throw new ArchiveException("extracted size exceeds the {$this->maxExtractedBytes} byte limit.");
            }

            $segments = array_filter(explode('/', $name), static fn (string $s): bool => $s !== '' && $s !== '.');
            if (in_array('..', $segments, true)) {
                throw new ArchiveException("entry escapes the archive root: {$name}");
            }
            if ($segments === []) {
                continue;
            }

            $target = $destDir . '/' . implode('/', $segments);
            $isDir = str_ends_with($name, '/');
            if (!$this->makeDir($isDir ? $target : dirname($target))) {
                throw new ArchiveException("cannot create a directory for {$name}.");
            }
            if (!$isDir) {
                $this->extractEntry($zip, $i, $name, $size, $target);
            }
        }
    }

    /**
     * @throws ArchiveException
     */
    private function extractEntry(ZipArchive $zip, int $index, string $name, int $size, string $target): void
    {
        $source = @$zip->getStreamIndex($index);
        if ($source === false) {
            throw new ArchiveException("cannot read {$name}.");
        }
        $dest = @fopen($target, 'wb');
        if ($dest === false) {
            fclose($source);
            throw new ArchiveException("cannot write {$name}.");
        }

        $copied = @stream_copy_to_stream($source, $dest, $size + 1);
        fclose($source);
        if (!fclose($dest) || $copied !== $size) {
            throw new ArchiveException("{$name} is corrupt or does not match its declared size.");
        }
    }

    private function makeDir(string $dir): bool
    {
        return is_dir($dir) || @mkdir($dir, 0777, true) || is_dir($dir);
    }

    /**
     * Normalized versions are already filesystem-friendly ("1.2.3.0"), but branch
     * versions may contain slashes ("dev-feature/x") — flatten anything unsafe.
     */
    private function versionDirName(string $normalized): string
    {
        $name = preg_replace('#[^A-Za-z0-9._+~-]#', '_', $normalized) ?? '';
        if ($name === '' || $name === '.' || $name === '..') {
            return 'v_' . sha1($normalized);
        }

        return $name;
    }

    /**
     * GitHub codeload zips wrap the module in a single "vendor-package-<sha>/" directory;
     * repo.magento.com zips are flat. Returns "/<dir>" when a single wrapper dir is found.
     */
    private function detectSingleRootSuffix(string $extractDir): string
    {
        $entries = array_values(array_diff(scandir($extractDir), ['.', '..']));
        if (count($entries) === 1 && is_dir($extractDir . '/' . $entries[0])) {
            return '/' . $entries[0];
        }

        return '';
    }

    private function isEmptyDir(string $dir): bool
    {
        if (!is_dir($dir)) {
            return true;
        }

        return array_diff(scandir($dir), ['.', '..']) === [];
    }
}
