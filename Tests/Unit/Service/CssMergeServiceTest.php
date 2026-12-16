<?php

declare(strict_types=1);

namespace GeorgRinger\CssAssetMerge\Tests\Unit\Service;

use GeorgRinger\CssAssetMerge\Configuration\MergeConfiguration;
use GeorgRinger\CssAssetMerge\Service\CssMergeService;
use GeorgRinger\CssAssetMerge\Service\MergedFileWriter;
use GeorgRinger\CssAssetMerge\Service\StylesheetResolver;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\BaseTestCase;

class CssMergeServiceTest extends BaseTestCase
{
    #[Test]
    public function mergesConsecutiveStylesheetsOfTheSameDirectory(): void
    {
        $result = $this->createService()->merge(
            [
                'a' => $this->sheet('/assets/a.css'),
                'b' => $this->sheet('/assets/b.css'),
            ],
            false,
            $this->configuration(),
        );

        self::assertSame(['merged:/assets/a.css,/assets/b.css'], array_keys($result));
        self::assertStringStartsWith('URI:/merged/', $result['merged:/assets/a.css,/assets/b.css']['source']);
    }

    #[Test]
    public function keepsRunSmallerThanMinFilesUntouched(): void
    {
        $input = ['a' => $this->sheet('/assets/a.css')];

        self::assertSame($input, $this->createService()->merge($input, false, $this->configuration()));
    }

    #[Test]
    public function doesNotMergeAcrossDifferentDirectories(): void
    {
        $input = [
            'a' => $this->sheet('/assets/a.css'),
            'b' => $this->sheet('/other/b.css'),
        ];

        self::assertSame($input, $this->createService()->merge($input, false, $this->configuration()));
    }

    #[Test]
    public function explicitGroupMergesAcrossDirectories(): void
    {
        $result = $this->createService()->merge(
            [
                'a' => $this->sheet('/assets/x/a.css'),
                'b' => $this->sheet('/assets/y/b.css'),
            ],
            false,
            $this->configuration(groups: [['name' => 'theme', 'patterns' => ['/assets/*']]]),
        );

        self::assertSame(['merged:/assets/x/a.css,/assets/y/b.css'], array_keys($result));
    }

    #[Test]
    public function explicitGroupMergesNonContiguouslyAcrossOtherGroups(): void
    {
        $result = $this->createService()->merge(
            [
                'c1' => $this->sheet('/assets/crit-a.css'),
                't1' => $this->sheet('/assets/theme-a.css'),
                'c2' => $this->sheet('/assets/crit-b.css'),
                't2' => $this->sheet('/assets/theme-b.css'),
            ],
            false,
            $this->configuration(groups: [
                ['name' => 'critical', 'patterns' => ['/assets/crit-*.css']],
                ['name' => 'theme', 'patterns' => ['/assets/*.css']],
            ]),
        );

        // The critical group (crit-a + crit-b) is gathered globally and merged
        // despite the theme file in between, positioned at its first member; the
        // theme group merges likewise.
        self::assertSame(
            [
                'merged:/assets/crit-a.css,/assets/crit-b.css',
                'merged:/assets/theme-a.css,/assets/theme-b.css',
            ],
            array_keys($result),
        );
    }

    #[Test]
    public function excludedStylesheetIsKeptAndBreaksTheRun(): void
    {
        $input = [
            'a' => $this->sheet('/assets/a.css'),
            'x' => $this->sheet('/assets/critical.css'),
            'b' => $this->sheet('/assets/b.css'),
        ];

        $result = $this->createService()->merge(
            $input,
            false,
            $this->configuration(exclude: ['*/critical.css']),
        );

        self::assertSame($input, $result);
    }

    #[Test]
    public function contentUnsafeStylesheetIsKeptAndBreaksTheRun(): void
    {
        $input = [
            'a' => $this->sheet('/assets/a.css'),
            'x' => $this->sheet('/assets/with-import.css'),
            'b' => $this->sheet('/assets/b.css'),
        ];

        $result = $this->createService(nonMergeableWebPaths: ['/assets/with-import.css'])
            ->merge($input, false, $this->configuration());

        self::assertSame($input, $result);
    }

    #[Test]
    public function otherPriorityStylesheetsAreTransparentAndDoNotBreakTheRun(): void
    {
        $result = $this->createService()->merge(
            [
                'a' => $this->sheet('/assets/a.css', priority: true),
                'x' => $this->sheet('/assets/skip.css', priority: false),
                'b' => $this->sheet('/assets/b.css', priority: true),
            ],
            true,
            $this->configuration(),
        );

        self::assertSame(['x', 'merged:/assets/a.css,/assets/b.css'], array_keys($result));
    }

    #[Test]
    public function duplicateSourcesAreDeduplicatedInsideARun(): void
    {
        $result = $this->createService()->merge(
            [
                'a1' => $this->sheet('/assets/a.css'),
                'a2' => $this->sheet('/assets/a.css'),
                'b' => $this->sheet('/assets/b.css'),
            ],
            false,
            $this->configuration(),
        );

        self::assertSame(['merged:/assets/a.css,/assets/b.css'], array_keys($result));
    }

    #[Test]
    public function stylesheetsWithDifferentAttributesAreNotMergedTogether(): void
    {
        $result = $this->createService()->merge(
            [
                'p1' => $this->sheet('/assets/p1.css', ['media' => 'print']),
                'p2' => $this->sheet('/assets/p2.css', ['media' => 'print']),
                'c' => $this->sheet('/assets/c.css'),
            ],
            false,
            $this->configuration(),
        );

        self::assertSame(['merged:/assets/p1.css,/assets/p2.css', 'c'], array_keys($result));
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array{source: string, attributes: array<string, mixed>, options: array<string, mixed>}
     */
    private function sheet(string $source, array $attributes = [], bool $priority = false): array
    {
        return [
            'source' => $source,
            'attributes' => $attributes,
            'options' => ['priority' => $priority],
        ];
    }

    /**
     * @param list<array{name: string, patterns: list<string>}> $groups
     * @param list<string> $exclude
     */
    private function configuration(array $groups = [], array $exclude = [], int $minFiles = 2, bool $directoryFallback = true): MergeConfiguration
    {
        return new MergeConfiguration(
            enabled: true,
            minFiles: $minFiles,
            directoryFallback: $directoryFallback,
            groups: $groups,
            exclude: $exclude,
        );
    }

    /**
     * @param list<string> $nonMergeableWebPaths Web paths whose file content is treated as unsafe to merge
     */
    private function createService(array $nonMergeableWebPaths = []): CssMergeService
    {
        $resolver = self::createStub(StylesheetResolver::class);
        $resolver->method('resolve')->willReturnCallback(
            static fn(string $source): array => ['abs' => '/abs' . $source, 'web' => $source]
        );
        $resolver->method('isMergeable')->willReturnCallback(
            static fn(string $abs): bool => !in_array($abs, array_map(static fn(string $w): string => '/abs' . $w, $nonMergeableWebPaths), true)
        );

        $writer = self::createStub(MergedFileWriter::class);
        $writer->method('createMergedAsset')->willReturnCallback(
            /**
             * @param list<array{abs: string, web: string}> $members
             * @param array<string, mixed> $attributes
             * @return array{identifier: string, entry: array{source: string, attributes: array<string, mixed>, options: array<string, mixed>}}
             */
            static function (array $members, array $attributes, bool $priority): array {
                $webPaths = array_map(static fn(array $member): string => $member['web'], $members);
                return [
                    'identifier' => 'merged:' . implode(',', $webPaths),
                    'entry' => [
                        'source' => 'URI:/merged/' . md5(implode(',', $webPaths)) . '.css',
                        'attributes' => $attributes,
                        'options' => ['external' => true, 'priority' => $priority],
                    ],
                ];
            }
        );

        return new CssMergeService($resolver, $writer);
    }
}
