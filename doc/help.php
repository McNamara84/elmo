<?php
/**
 *
 * This script includes the settings and displays the help documentation.
 *
 */

// Committed flags first. settings.php is an optional developer override.
include_once __DIR__ . '/../feature_flags.php';
include_once __DIR__ . '/../includes/env_variables_reader.php';
if (is_readable(__DIR__ . '/../settings.php')) {
    include_once __DIR__ . '/../settings.php';
}
if (is_readable(__DIR__ . '/../playwright_variant_lock.php')) {
    require __DIR__ . '/../playwright_variant_lock.php';
}
include_once __DIR__ . '/../includes/feature_toggles.php';

$variantOverrides = applyELMOGEMFeatureOverrides([
	'showGGMsProperties' => (bool) ($showGGMsProperties ?? false),
	'showUsedInstruments' => (bool) ($showUsedInstruments ?? true),
	'thesauriHiddenKeys' => [],
]);

$showUsedInstruments = $variantOverrides['showUsedInstruments'];
$thesauriHiddenKeys = $variantOverrides['thesauriHiddenKeys'];

// Include the help.html file to display the help content
include __DIR__ . '/help.html';
