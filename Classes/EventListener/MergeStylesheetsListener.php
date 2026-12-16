<?php

declare(strict_types=1);

namespace GeorgRinger\CssAssetMerge\EventListener;

use GeorgRinger\CssAssetMerge\Configuration\MergeConfigurationFactory;
use GeorgRinger\CssAssetMerge\Service\CssMergeService;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Page\Event\BeforeStylesheetsRenderingEvent;

/**
 * Merges external stylesheets right before they are rendered.
 *
 * The event is dispatched once per priority (true/false). Merging is scoped to the
 * dispatched priority, so no cross-call guard is required: entries of the other
 * priority are transparent and never touched.
 */
final readonly class MergeStylesheetsListener
{
    public function __construct(
        private CssMergeService $mergeService,
        private MergeConfigurationFactory $configurationFactory,
    ) {}

    #[AsEventListener('css-asset-merge/merge-stylesheets')]
    public function __invoke(BeforeStylesheetsRenderingEvent $event): void
    {
        // Inline <style> blocks are handled by a different event/collection.
        if ($event->isInline()) {
            return;
        }

        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $configuration = $this->configurationFactory->fromRequest(
            $request instanceof ServerRequestInterface ? $request : null
        );
        if (!$configuration->enabled) {
            return;
        }

        $collector = $event->getAssetCollector();
        $state = $collector->getState();
        /** @var array<string, array{source: string, attributes: array<string, mixed>, options: array<string, mixed>}> $styleSheets */
        $styleSheets = $state['styleSheets'] ?? [];
        if ($styleSheets === []) {
            return;
        }
        $merged = $this->mergeService->merge($styleSheets, $event->isPriority(), $configuration);
        if ($merged !== $styleSheets) {
            $collector->updateState(['styleSheets' => $merged]);
        }
    }
}
