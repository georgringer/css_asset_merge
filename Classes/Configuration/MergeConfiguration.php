<?php

declare(strict_types=1);

namespace GeorgRinger\CssAssetMerge\Configuration;

/**
 * Immutable, resolved configuration for a single request.
 *
 * @phpstan-type MergeGroup array{name: string, patterns: list<string>}
 */
final readonly class MergeConfiguration
{
    /**
     * @param list<MergeGroup> $groups Explicit groups; each pattern is matched by glob against the asset web path
     * @param list<string> $exclude Glob patterns for assets that must never be merged
     */
    public function __construct(
        public bool $enabled = false,
        public int $minFiles = 2,
        public bool $directoryFallback = true,
        public array $groups = [],
        public array $exclude = [],
    ) {}
}
