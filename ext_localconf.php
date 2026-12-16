<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Cache\Backend\SimpleFileBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;

// Runtime map "member set (source + size + mtime)" => merged file name, so the
// content hash of the merged file is only computed when a member actually changed.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['css_asset_merge'] ??= [
    'frontend' => VariableFrontend::class,
    'backend' => SimpleFileBackend::class,
    'options' => [],
    'groups' => ['pages'],
];
