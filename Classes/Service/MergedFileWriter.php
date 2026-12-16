<?php

declare(strict_types=1);

namespace GeorgRinger\CssAssetMerge\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;

/**
 * Concatenates a group of local CSS files into a single, content-hashed file
 * below typo3temp/assets and returns the asset entry pointing to it.
 *
 * A member-set keyed cache (source path + size + mtime) maps to the merged file
 * name, so the file contents are only read/hashed again when a member changed.
 *
 * @phpstan-type AssetEntry array{source: string, attributes: array<string, mixed>, options: array<string, mixed>}
 * @phpstan-type MergedAsset array{identifier: string, entry: AssetEntry}
 */
class MergedFileWriter
{
    private const string TARGET_DIR = 'typo3temp/assets/css_asset_merge/';

    public function __construct(
        #[Autowire(service: 'cache.css_asset_merge')]
        private readonly FrontendInterface $cache,
    ) {}

    /**
     * @param list<array{abs: string, web: string}> $members Ordered, de-duplicated members
     * @param array<string, mixed> $attributes Shared attributes of the run
     * @param string|null $name Optional group name, used as a readable file prefix
     * @return MergedAsset|null Null when the file cannot be written
     */
    public function createMergedAsset(array $members, array $attributes, bool $priority, ?string $name = null): ?array
    {
        $cacheIdentifier = $this->cacheIdentifier($members);
        $webPath = $this->cache->get($cacheIdentifier);

        if (!is_string($webPath) || !is_file(Environment::getPublicPath() . $webPath)) {
            $webPath = $this->buildFile($members, $name);
            if ($webPath === null) {
                return null;
            }
            $this->cache->set($cacheIdentifier, $webPath);
        }

        return [
            'identifier' => 'css_asset_merge:' . ($priority ? 'p' : 'n') . ':' . PathUtility::basename($webPath),
            'entry' => [
                'source' => 'URI:' . $webPath,
                'attributes' => $attributes,
                'options' => ['external' => true, 'priority' => $priority],
            ],
        ];
    }

    /**
     * @param list<array{abs: string, web: string}> $members
     * @return string|null Absolute web path of the merged file, or null on failure
     */
    private function buildFile(array $members, ?string $name = null): ?string
    {
        $parts = [];
        foreach ($members as $member) {
            $content = @file_get_contents($member['abs']);
            if ($content === false) {
                return null;
            }
            $parts[] = '/* ' . $member['web'] . ' */' . LF . $this->stripCharset($content);
        }

        $merged = implode(LF, $parts);
        $fileName = $this->sanitizePrefix($name) . sha1($merged) . '.css';
        $relativeDir = self::TARGET_DIR;
        $absoluteDir = Environment::getPublicPath() . '/' . $relativeDir;
        $absoluteFile = $absoluteDir . $fileName;

        if (!is_file($absoluteFile)) {
            GeneralUtility::mkdir_deep($absoluteDir);
            if (!GeneralUtility::writeFile($absoluteFile, $merged)) {
                return null;
            }
        }

        return PathUtility::getAbsoluteWebPath($absoluteFile);
    }

    /**
     * A merged file may only contain a single @charset at its very top; drop any
     * per-file @charset rules and leading BOMs.
     */
    private function stripCharset(string $content): string
    {
        $content = (string)preg_replace('/^\xEF\xBB\xBF/', '', $content);
        return (string)preg_replace('/@charset\s+["\'][^"\']*["\']\s*;/i', '', $content);
    }

    /**
     * @param list<array{abs: string, web: string}> $members
     */
    private function cacheIdentifier(array $members): string
    {
        $signature = [];
        foreach ($members as $member) {
            $signature[] = [
                $member['web'],
                @filesize($member['abs']),
                @filemtime($member['abs']),
            ];
        }

        return md5((string)json_encode($signature));
    }

    /**
     * Turns a group name into a safe, readable file name prefix (e.g. "critical-").
     * Returns an empty string when there is no usable name.
     */
    private function sanitizePrefix(?string $name): string
    {
        $slug = strtolower((string)preg_replace('/[^A-Za-z0-9]+/', '-', (string)$name));
        $slug = trim($slug, '-');

        return $slug === '' ? '' : $slug . '-';
    }
}
