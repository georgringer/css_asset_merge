<?php

declare(strict_types=1);

namespace GeorgRinger\CssAssetMerge\Service;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;

/**
 * Resolves an AssetCollector stylesheet source to a local file and decides
 * whether its content is safe to relocate into a merged file.
 *
 * Kept separate from {@see CssMergeService} so the grouping algorithm can be
 * unit tested without touching the filesystem.
 */
class StylesheetResolver
{
    /** @var array<string, bool> */
    private array $mergeableCache = [];

    /**
     * Resolve a source to its absolute file path and public web path, or null
     * when it is not a readable local .css file.
     *
     * @return array{abs: string, web: string}|null
     */
    public function resolve(string $source): ?array
    {
        $source = str_starts_with($source, 'URI:') ? substr($source, 4) : $source;
        $source = explode('?', $source)[0];
        if ($source === '' || PathUtility::hasProtocolAndScheme($source)) {
            return null;
        }

        if (str_starts_with($source, 'EXT:')) {
            $abs = GeneralUtility::getFileAbsFileName($source);
            $web = $abs !== '' ? PathUtility::getAbsoluteWebPath($abs) : '';
        } elseif (str_starts_with($source, '/')) {
            $web = $source;
            $abs = (string)realpath(Environment::getPublicPath() . $source);
        } else {
            $abs = GeneralUtility::getFileAbsFileName($source);
            $web = $abs !== '' ? PathUtility::getAbsoluteWebPath($abs) : '';
        }

        if ($abs === '' || $web === '' || !is_file($abs) || !is_readable($abs)) {
            return null;
        }
        if (!str_ends_with(strtolower($web), '.css')) {
            return null;
        }

        return ['abs' => $abs, 'web' => $web];
    }

    /**
     * A file may only be merged when relocating it does not change its meaning:
     * no @import(position sensitive) and no relative url() (path sensitive).
     */
    public function isMergeable(string $absolutePath): bool
    {
        $signature = $absolutePath . '|' . (string)@filemtime($absolutePath);
        if (isset($this->mergeableCache[$signature])) {
            return $this->mergeableCache[$signature];
        }

        $content = @file_get_contents($absolutePath);
        $mergeable = $content !== false
            && preg_match('/@import\b/i', $content) === 0
            // relative url() that is not data:, absolute, protocol or fragment
            && preg_match('/url\(\s*[\'"]?(?!data:|https?:|\/|#|[\'"]?\))/i', $content) === 0;

        return $this->mergeableCache[$signature] = $mergeable;
    }
}
