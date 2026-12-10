<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

#[CoversFunction('resolveFeatureToggle')]
#[CoversFunction('JSVariables')]
#[CoversFunction('applyELMOGEMFeatureOverrides')]
final class FeatureToggleDefaultsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once dirname(__DIR__) . '/includes/feature_toggles.php';
    }

    public function testNullValuesFallBackToDefault(): void
    {
        $this->assertTrue(resolveFeatureToggle(null, true));
        $this->assertFalse(resolveFeatureToggle(null, false));
    }

    public function testExplicitBooleanValuesAreRespected(): void
    {
        $this->assertTrue(resolveFeatureToggle(true, false));
        $this->assertFalse(resolveFeatureToggle(false, true));
    }

    public function testClientFeatureFlagsExposeOnlyBrowserValues(): void
    {
        $flags = JSVariables([
            'showThesauri' => 'false',
            'showMslMode' => true,
            'showContactInstitution' => false,
            'showGGMsProperties' => false,
            'showUsedInstruments' => true,
            'hiddenThesauri' => ['gemet', 'gemet', ''],
            'funderPidMode' => 'ROR',
            'dataUploadUrl' => 'https://upload.example/a',
            'xmlSubmitAddress' => 'curator@example.org',
            'mapApiKey' => 'maps-key',
            'mapId' => 'map-id',
            'contactAddressRepository' => 'repo@example.org',
            'SIMULATE_EMAIL' => true,
            'smtpPassword' => 'hunter2',
            'ELMO_API_KEY' => 'secret-elmo',
            'ERNIE_API_KEY' => 'secret-ernie',
            'TIMEZONE_API_KEY' => 'secret-timezone',
            'ernieApiKey' => 'secret-ernie',
            'apiKeyTimezone' => 'secret-timezone',
            'showFreeKeywords' => false,
            'showAuthorInstitution' => false,
            'showSpatialTemporalCoverage' => false,
            'showRelatedWork' => false,
            'showFundingReference' => false,
        ]);

        $this->assertSame([
            'showThesauri' => false,
            'showMslMode' => true,
            'showContactInstitution' => false,
            'showGGMsProperties' => false,
            'showUsedInstruments' => true,
            'hiddenThesauri' => ['gemet'],
            'funderPidMode' => 'ROR',
            'dataUploadUrl' => 'https://upload.example/a',
            'xmlSubmitAddress' => 'curator@example.org',
            'mapApiKey' => 'maps-key',
            'mapId' => 'map-id',
        ], $flags);
        $this->assertArrayNotHasKey('ELMO_API_KEY', $flags);
        $this->assertArrayNotHasKey('ERNIE_API_KEY', $flags);
        $this->assertArrayNotHasKey('TIMEZONE_API_KEY', $flags);
        $this->assertArrayNotHasKey('smtpPassword', $flags);
    }

    public function testClientFeatureFlagsUseDefaultsWhenValuesAreMissing(): void
    {
        $this->assertSame([
            'showThesauri' => true,
            'showMslMode' => false,
            'showContactInstitution' => false,
            'showGGMsProperties' => false,
            'showUsedInstruments' => true,
            'hiddenThesauri' => [],
            'funderPidMode' => 'CFID',
            'dataUploadUrl' => '',
            'xmlSubmitAddress' => 'datapub@gfz.de',
            'mapApiKey' => '',
            'mapId' => '',
        ], JSVariables([]));
    }

    public function testGemPropertiesTurnUsedInstrumentsOff(): void
    {
        $overridden = applyELMOGEMFeatureOverrides([
            'showGGMsProperties' => true,
            'showUsedInstruments' => true,
            'thesauriHiddenKeys' => [],
        ]);

        $this->assertFalse($overridden['showUsedInstruments']);
        $this->assertSame(['chronostratigraphy', 'gemet'], $overridden['thesauriHiddenKeys']);
    }

    public function testOtherEditionsKeepUsedInstruments(): void
    {
        $overridden = applyELMOGEMFeatureOverrides([
            'showGGMsProperties' => false,
            'showUsedInstruments' => true,
            'thesauriHiddenKeys' => [],
        ]);

        $this->assertTrue($overridden['showUsedInstruments']);
        $this->assertSame([], $overridden['thesauriHiddenKeys']);
    }
}