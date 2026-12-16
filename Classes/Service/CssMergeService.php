<?php

declare(strict_types=1);

namespace GeorgRinger\CssAssetMerge\Service;

use GeorgRinger\CssAssetMerge\Configuration\MergeConfiguration;
use TYPO3\CMS\Core\Utility\PathUtility;

/**
 * Rebuilds the AssetCollector's stylesheet map, replacing runs of mergeable,
 * same-priority stylesheets with a single concatenated file.
 *
 * Two grouping modes:
 * - Explicit groups (from configuration) are gathered across the whole document
 *   and merged into a single file per group + attribute set, regardless of
 *   position. The merged file is inserted at the group's first member. This
 *   trades strict cascade order for maximal, stable merging and is opt-in via
 *   configured groups — only use it for self-contained components.
 * - The directory fallback stays positional: only a contiguous run (in the
 *   same-priority render order) of the same directory and identical attributes
 *   is merged, preserving cascade order.
 *
 * Correctness rules:
 * - Only stylesheets of the dispatched priority are candidates; entries of the
 *   other priority are transparent (kept in place, never break a run).
 * - Non-local, excluded, ungrouped, or content-unsafe (@import / relative url())
 *   stylesheets are passed through untouched (and break a directory run).
 *
 * @phpstan-type AssetEntry array{source: string, attributes: array<string, mixed>, options: array<string, mixed>}
 * @phpstan-type Member array{key: string, entry: AssetEntry, abs: string, web: string}
 * @phpstan-type Token array{type: 'transparent'|'break', key: string, entry: AssetEntry}|array{type: 'dir', key: string, entry: AssetEntry, runKey: string, abs: string, web: string}|array{type: 'bucket', bucketKey: string}
 */
final readonly class CssMergeService
{
    public function __construct(
        private StylesheetResolver $resolver,
        private MergedFileWriter $writer,
    ) {}

    /**
     * @param array<string, AssetEntry> $styleSheets
     * @return array<string, AssetEntry>
     */
    public function merge(array $styleSheets, bool $priority, MergeConfiguration $configuration): array
    {
        // Pass 1: turn the stylesheet map into a token sequence. Explicit-group
        // members are pulled out of the stream into global buckets (a placeholder
        // token marks where the merged file will be inserted); everything else
        // keeps its position as a transparent, breaking or directory-run token.
        /** @var list<Token> $sequence */
        $sequence = [];
        /** @var array<string, list<Member>> $buckets */
        $buckets = [];
        /** @var array<string, string> $bucketNames */
        $bucketNames = [];

        foreach ($styleSheets as $key => $entry) {
            $entryPriority = (bool)($entry['options']['priority'] ?? false);
            // Other-priority entries render in a different block: transparent.
            if ($entryPriority !== $priority) {
                $sequence[] = ['type' => 'transparent', 'key' => $key, 'entry' => $entry];
                continue;
            }

            $candidate = $this->describeCandidate($entry, $configuration);
            if ($candidate === null) {
                // Same-priority but not mergeable: breaks a directory run.
                $sequence[] = ['type' => 'break', 'key' => $key, 'entry' => $entry];
                continue;
            }

            if ($candidate['explicit']) {
                $bucketKey = $candidate['runKey'];
                if (!isset($buckets[$bucketKey])) {
                    $buckets[$bucketKey] = [];
                    $bucketNames[$bucketKey] = $candidate['name'];
                    $sequence[] = ['type' => 'bucket', 'bucketKey' => $bucketKey];
                }
                $buckets[$bucketKey][] = [
                    'key' => $key,
                    'entry' => $entry,
                    'abs' => $candidate['abs'],
                    'web' => $candidate['web'],
                ];
                continue;
            }

            $sequence[] = [
                'type' => 'dir',
                'key' => $key,
                'entry' => $entry,
                'runKey' => $candidate['runKey'],
                'abs' => $candidate['abs'],
                'web' => $candidate['web'],
            ];
        }

        // Pass 2: emit output, collapsing contiguous directory runs and expanding
        // explicit buckets at their placeholder position.
        /** @var list<array{key: string, entry: AssetEntry}> $output */
        $output = [];
        /** @var list<Member> $run */
        $run = [];
        $runKey = null;

        foreach ($sequence as $token) {
            if ($token['type'] === 'dir') {
                if ($runKey !== null && $token['runKey'] !== $runKey) {
                    $this->flushRun($run, null, $priority, $configuration, $output);
                    $run = [];
                }
                $runKey = $token['runKey'];
                $run[] = [
                    'key' => $token['key'],
                    'entry' => $token['entry'],
                    'abs' => $token['abs'],
                    'web' => $token['web'],
                ];
                continue;
            }

            // A transparent entry keeps its position but neither joins nor breaks
            // the current directory run.
            if ($token['type'] === 'transparent') {
                $output[] = ['key' => $token['key'], 'entry' => $token['entry']];
                continue;
            }

            // "break" and "bucket" both terminate an open directory run.
            $this->flushRun($run, null, $priority, $configuration, $output);
            $run = [];
            $runKey = null;

            if ($token['type'] === 'bucket') {
                $this->flushRun($buckets[$token['bucketKey']], $bucketNames[$token['bucketKey']], $priority, $configuration, $output);
                continue;
            }

            $output[] = ['key' => $token['key'], 'entry' => $token['entry']];
        }

        $this->flushRun($run, null, $priority, $configuration, $output);

        $result = [];
        foreach ($output as $item) {
            $result[$item['key']] = $item['entry'];
        }

        return $result;
    }

    /**
     * @param list<Member> $run
     * @param list<array{key: string, entry: AssetEntry}> $output
     * @param-out list<array{key: string, entry: AssetEntry}> $output
     */
    private function flushRun(array $run, ?string $name, bool $priority, MergeConfiguration $configuration, array &$output): void
    {
        if ($run === []) {
            return;
        }

        // De-duplicate identical sources, keeping the first occurrence.
        $seen = [];
        $members = [];
        foreach ($run as $member) {
            $source = $member['entry']['source'];
            if (isset($seen[$source])) {
                continue;
            }
            $seen[$source] = true;
            $members[] = $member;
        }

        if (count($members) >= $configuration->minFiles) {
            $merged = $this->writer->createMergedAsset(
                array_map(static fn(array $m): array => ['abs' => $m['abs'], 'web' => $m['web']], $members),
                $members[0]['entry']['attributes'],
                $priority,
                $name,
            );
            if ($merged !== null) {
                $output[] = ['key' => $merged['identifier'], 'entry' => $merged['entry']];
                return;
            }
        }

        foreach ($run as $member) {
            $output[] = ['key' => $member['key'], 'entry' => $member['entry']];
        }
    }

    /**
     * @param AssetEntry $entry
     * @return array{runKey: string, explicit: bool, name: string|null, abs: string, web: string}|null
     */
    private function describeCandidate(array $entry, MergeConfiguration $configuration): ?array
    {
        $resolved = $this->resolver->resolve($entry['source']);
        if ($resolved === null) {
            return null;
        }
        if ($this->matchesAny($resolved['web'], $configuration->exclude)) {
            return null;
        }

        $group = $this->determineGroup($resolved['web'], $configuration);
        if ($group === null) {
            return null;
        }
        if (!$this->resolver->isMergeable($resolved['abs'])) {
            return null;
        }

        $explicit = str_starts_with($group, 'group:');

        return [
            'runKey' => $group . '|' . $this->attributesKey($entry['attributes']),
            'explicit' => $explicit,
            // Only explicit groups carry a configured name usable as a file prefix.
            'name' => $explicit ? substr($group, strlen('group:')) : null,
            'abs' => $resolved['abs'],
            'web' => $resolved['web'],
        ];
    }

    private function determineGroup(string $webPath, MergeConfiguration $configuration): ?string
    {
        foreach ($configuration->groups as $group) {
            foreach ($group['patterns'] as $pattern) {
                if (fnmatch($pattern, $webPath)) {
                    return 'group:' . $group['name'];
                }
            }
        }
        if ($configuration->directoryFallback) {
            return 'dir:' . PathUtility::dirname($webPath);
        }

        return null;
    }

    /**
     * @param list<string> $patterns
     */
    private function matchesAny(string $webPath, array $patterns): bool
    {
        return array_any($patterns, fn($pattern) => fnmatch($pattern, $webPath));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function attributesKey(array $attributes): string
    {
        ksort($attributes);

        return (string)json_encode($attributes);
    }
}
