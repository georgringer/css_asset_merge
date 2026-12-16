<?php

declare(strict_types=1);

namespace GeorgRinger\CssAssetMerge\Configuration;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Builds a {@see MergeConfiguration} from the current site's settings. Merging is
 * opt-in: when there is no site (e.g. CLI) or the feature is disabled, a disabled
 * configuration is returned and the listener does nothing.
 */
final class MergeConfigurationFactory
{
    public function fromRequest(?ServerRequestInterface $request): MergeConfiguration
    {
        $site = $request?->getAttribute('site');
        if (!$site instanceof Site) {
            return new MergeConfiguration();
        }

        // Settings without a settings.definitions entry (here: "groups" and
        // "exclude") cannot be read via SiteSettings::get(). In the reassembled
        // getAll() tree TYPO3 also keeps them apart from the defined scalar leaves:
        // the scalars live under "cssAssetMerge", while the undefined nested lists
        // land under an escaped sibling key "cssAssetMerge\". Merge both back
        // together so groups/exclude are actually picked up.
        $all = $site->getSettings()->getAll();
        $scalars = is_array($all['cssAssetMerge'] ?? null) ? $all['cssAssetMerge'] : [];
        $nested = is_array($all['cssAssetMerge\\'] ?? null) ? $all['cssAssetMerge\\'] : [];
        $config = [...$scalars, ...$nested];

        return new MergeConfiguration(
            enabled: (bool)($config['enabled'] ?? false),
            minFiles: max(2, (int)($config['minFiles'] ?? 2)),
            directoryFallback: (bool)($config['directoryFallback'] ?? true),
            groups: $this->normalizeGroups($config['groups'] ?? null),
            exclude: $this->normalizeStringList($config['exclude'] ?? null),
        );
    }

    /**
     * @return list<array{name: string, patterns: list<string>}>
     */
    private function normalizeGroups(mixed $groups): array
    {
        if (!is_array($groups)) {
            return [];
        }

        // Reassembling the flattened site settings does not preserve the YAML
        // list order (numeric keys come back out of order), so ksort restores it
        // as a stable baseline for equal priorities.
        ksort($groups);

        $normalized = [];
        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            // "patterns" (a list) is the canonical key; "pattern" stays supported
            // as a convenience alias and may be a single string or a list.
            $patterns = $this->normalizeStringList($group['patterns'] ?? $group['pattern'] ?? null);
            if ($patterns === []) {
                continue;
            }
            $name = $group['name'] ?? $patterns[0];
            $normalized[] = [
                'name' => is_string($name) ? $name : $patterns[0],
                'patterns' => $patterns,
                'priority' => (int)($group['priority'] ?? 0),
            ];
        }

        // Groups are matched first-wins, so evaluation order matters. Higher
        // priority is checked first; equal priorities keep the (ksorted) YAML
        // order thanks to PHP's stable sort.
        usort($normalized, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);

        return array_map(
            static fn(array $group): array => ['name' => $group['name'], 'patterns' => $group['patterns']],
            $normalized,
        );
    }

    /**
     * Accepts a single string or a list of strings and returns a clean string list.
     *
     * @return list<string>
     */
    private function normalizeStringList(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }
        if (!is_array($value)) {
            return [];
        }

        // Same reason as in normalizeGroups: restore the original list order.
        ksort($value);

        $list = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $list[] = $item;
            }
        }

        return $list;
    }
}
