<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/send_file_helper.php';

/**
 * Unit tests for generateFile and generateICGEMFile routing logic and file generation behavior.
 *
 * Isolated from other test classes so the generateDatasetPayloadByResourceId()
 * mock is not shadowed by save_to_db_helper.php (loaded by download tests).
 *
 * Tests the three core scenarios:
 * 1. Non-GEM: normal file generation, no ELMO-GEM additions, no ICGEM generation
 * 2. GEM + DOI: ICGEM file only, no Data Services mail or file
 * 3. GEM + no DOI: both Data Services file (with ELMO-GEM additions) and ICGEM file
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversFunction('generateFile')]
#[CoversFunction('generateICGEMFile')]
#[CoversFunction('resolveFileGenerationSettings')]
#[CoversFunction('markDataCiteEnvelopeAsSubmitted')]
#[CoversFunction('collectDataServicesMailDataFromXml')]
#[CoversFunction('readSubmissionMetadata')]
final class SendFileHelperFileGenerationTest extends TestCase
{
    private string $originalErrorLog;
    private ?string $errorLogFile = null;

    /**
     * Mock payload data returned by generateDatasetPayloadByResourceId.
     */
    private const MOCK_DATASET_PAYLOAD = [
        'payload' => '<envelope>
            <resource xmlns="http://datacite.org/schema/kernel-4">
                <creators>
                    <creator><creatorName nameType="Organizational">Institut für Geodäsie</creatorName></creator>
                    <creator><creatorName nameType="Personal">Müller, Anna</creatorName></creator>
                </creators>
                <titles>
                    <title titleType="AlternativeTitle">Test Dataset</title>
                    <title xml:lang="en">EIGEN-6C4: Global gravity field</title>
                </titles>
                <resourceType>Dataset</resourceType>
            </resource>
            <iso><title>Unrelated ISO title</title></iso>
        </envelope>',
        'contentType' => 'application/xml',
        'extension' => 'xml',
        'generator' => 'dataset-xml',
    ];

    private const MOCK_ICGEM_PAYLOAD = [
        'payload' => '<?xml version="1.0"?><grav:envelope xmlns:grav="http://icgem.gfz.de/schema"><dace:resource xmlns:dace="http://datacite.org/schema/kernel-4"><title>Test Model</title><resourceType>Model</resourceType></dace:resource></grav:envelope>',
        'contentType' => 'application/xml',
        'extension' => 'xml',
        'generator' => 'icgem-xml',
    ];

    private const MOCK_GEM_RESEARCHER_CONFIRMATION = [
        'title' => 'Test Model',
        'contacts' => [
            ['fullName' => 'Jane Smith', 'email' => 'jane@example.com'],
        ],
        'invalidContacts' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // PHPUnit treats STDERR from isolated processes as a test error.
        // Capture helper diagnostics per test, preserving PHP error reporting.
        $this->originalErrorLog = (string) ini_get('error_log');
        $errorLogFile = tempnam(sys_get_temp_dir(), 'elmo_file_generation_');
        $this->assertNotFalse($errorLogFile);
        $this->errorLogFile = $errorLogFile;
        $this->assertNotFalse(ini_set('error_log', $this->errorLogFile));

        // Mock generateDatasetPayloadByResourceId to return test payloads
        if (!function_exists('generateDatasetPayloadByResourceId')) {
            $this->mockGenerateDatasetPayloadByResourceId();
        }

        // Mock applyElmoGemAdditionsToDataciteXml to return modified XML
        if (!function_exists('applyElmoGemAdditionsToDataciteXml')) {
            $this->mockApplyElmoGemAdditionsToDataciteXml();
        }

        // Mock collectGGMsResearcherConfirmationDataFromXml
        if (!function_exists('collectGGMsResearcherConfirmationDataFromXml')) {
            $this->mockCollectGGMsResearcherConfirmationDataFromXml();
        }

        // Mock getPriorityText
        if (!function_exists('getPriorityText')) {
            $this->mockGetPriorityText();
        }

        // Mock buildGGMsDataServicesNote
        if (!function_exists('buildGGMsDataServicesNote')) {
            $this->mockBuildGGMsDataServicesNote();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->originalErrorLog)) {
            ini_set('error_log', $this->originalErrorLog);
        }
        if ($this->errorLogFile !== null && is_file($this->errorLogFile)) {
            unlink($this->errorLogFile);
        }

        parent::tearDown();
    }

    private function mockGenerateDatasetPayloadByResourceId(): void
    {
        if (function_exists('generateDatasetPayloadByResourceId')) {
            return;
        }

        eval('
            function generateDatasetPayloadByResourceId(int $resourceId, array $options = []): array {
                $variant = $options["variant"] ?? null;
                if ($variant === "icgem") {
                    return ' . var_export(self::MOCK_ICGEM_PAYLOAD, true) . ';
                }
                return ' . var_export(self::MOCK_DATASET_PAYLOAD, true) . ';
            }
        ');
    }

    private function mockApplyElmoGemAdditionsToDataciteXml(): void
    {
        if (function_exists('applyElmoGemAdditionsToDataciteXml')) {
            return;
        }

        eval('
            function applyElmoGemAdditionsToDataciteXml(
                string $xmlContent,
                bool $showGGMsProperties,
                bool $elmogemSendsDataServicesMail,
                array $postData = []
            ): string {
                if (!$showGGMsProperties) {
                    return $xmlContent;
                }
                return str_replace("</dataset>", "<gemAdditions>Applied</gemAdditions></dataset>", $xmlContent);
            }
        ');
    }

    private function mockCollectGGMsResearcherConfirmationDataFromXml(): void
    {
        if (function_exists('collectGGMsResearcherConfirmationDataFromXml')) {
            return;
        }

        eval('
            function collectGGMsResearcherConfirmationDataFromXml(string $xmlContent): array {
                return ' . var_export(self::MOCK_GEM_RESEARCHER_CONFIRMATION, true) . ';
            }
        ');
    }

    private function mockGetPriorityText(): void
    {
        if (function_exists('getPriorityText')) {
            return;
        }

        eval('
            function getPriorityText(?int $weeks): string {
                return "normal";
            }
        ');
    }

    private function mockBuildGGMsDataServicesNote(): void
    {
        if (function_exists('buildGGMsDataServicesNote')) {
            return;
        }

        eval('
            function buildGGMsDataServicesNote(string $icgemAddress): array {
                return ["html" => "<p>GEM Note</p>", "text" => "GEM Note"];
            }
        ');
    }

    /**
     * Scenario 1: Non-GEM mode
     * - No ELMO-GEM additions applied
     * - ICGEM file not generated
     * - Data Services file generated and should be sent
     */
    #[TestDox('Scenario 1: Non-GEM mode generates Data Services file without ELMO-GEM additions')]
    public function testNonGemModeGeneratesDataServicesFileOnly(): void
    {
        $result = generateFile(123, ['title' => ['Test']], [
            'showGGMsProperties' => false,
        ]);

        $this->assertNotNull($result['payload']);
        $this->assertStringContainsString('Test Dataset', $result['payload']);
        $this->assertStringNotContainsString('gemAdditions', $result['payload']);
        $this->assertStringContainsString('dateType="Submitted"', $result['payload']);
        $this->assertStringContainsString(date('Y-m-d'), $result['payload']);
        $this->assertSame('Test Dataset', $result['researcherConfirmationData']['title']);
        $this->assertSame([
            'firstCreatorName' => 'Institut für Geodäsie',
            'mainTitle' => 'EIGEN-6C4: Global gravity field',
        ], $result['submissionMetadata']);
    }

    /**
     * Scenario 2: GEM + DOI provided
     * - Data Services file NOT generated (early return)
     * - Data Services mail NOT sent
     * - ICGEM file generation should be called separately
     */
    #[TestDox('Scenario 2: GEM with DOI skips Data Services file generation')]
    public function testGemWithDoiSkipsDataServicesFile(): void
    {
        $result = generateFile(456, [
            'title' => ['Model'],
            'doi' => '10.5880/icgem.2024.001',
        ], [
            'showGGMsProperties' => true,
        ]);

        $this->assertNull($result['payload']);
        $this->assertEmpty($result['researcherConfirmationData']['contacts']);
        $this->assertArrayNotHasKey('submissionMetadata', $result);
    }

    /**
     * Scenario 3: GEM + no DOI
     * - Data Services file generated with ELMO-GEM additions
     * - Data Services mail should be sent
     * - ICGEM file generation happens separately
     */
    #[TestDox('Scenario 3: GEM without DOI generates Data Services file with ELMO-GEM additions')]
    public function testGemWithoutDoiGeneratesDataServicesFileWithAdditions(): void
    {
        $result = generateFile(789, [
            'title' => ['Model'],
            'doi' => '',
        ], [
            'showGGMsProperties' => true,
        ]);

        $this->assertNotNull($result['payload']);
        $this->assertStringContainsString('contributor', $result['payload']);
        $this->assertStringContainsString('contributors', $result['payload']);
        $this->assertStringContainsString('DataCurator', $result['payload']);
        $this->assertStringContainsString('dateType="Submitted"', $result['payload']);
        $this->assertSame('EIGEN-6C4: Global gravity field', $result['submissionMetadata']['mainTitle']);
    }

    /**
     * Test generateICGEMFile respects showGGMsProperties flag.
     *
     * When GEM is enabled:
     * - ICGEM payload is populated
     * - GEM researcher confirmation data extracted
     */
    #[TestDox('generateICGEMFile with GEM enabled produces ICGEM payload')]
    public function testGenerateIcgemFileWithGemEnabled(): void
    {
        $result = generateICGEMFile(123, ['title' => ['Model']], [
            'showGGMsProperties' => true,
        ]);

        $this->assertNotNull($result['payload']);
        $this->assertStringContainsString('Test Model', $result['payload']);
        $this->assertArrayNotHasKey('submissionMetadata', $result);
    }

    /**
     * Test generateICGEMFile respects GEM disabled flag.
     *
     * When GEM is not enabled:
     * - ICGEM payload is not generated
     */
    #[TestDox('generateICGEMFile with GEM disabled skips ICGEM payload')]
    public function testGenerateIcgemFileWithGemDisabled(): void
    {
        $result = generateICGEMFile(123, ['title' => ['Dataset']], [
            'showGGMsProperties' => false,
        ]);

        $this->assertNull($result['payload']);
        $this->assertEmpty($result['researcherConfirmationData']['contacts']);
    }

    /**
     * Test resolveFileGenerationSettings applies the DOI check correctly.
     */
    #[DataProvider('doiSettingsProvider')]
    #[TestDox('resolveFileGenerationSettings: showGGMsProperties=$showGGMsProperties, doi=$doi')]
    public function testResolveFileGenerationSettings(
        bool $showGGMsProperties,
        string $doi,
        bool $expectedDataServicesMail
    ): void {
        $settings = resolveFileGenerationSettings(
            ['doi' => $doi],
            ['showGGMsProperties' => $showGGMsProperties]
        );

        $this->assertSame($showGGMsProperties, $settings['showGGMsProperties']);
        $this->assertSame($expectedDataServicesMail, $settings['elmogemSendsDataServicesMail']);
    }

    /**
     * Provider for DOI settings test.
     *
     * @return array<string, array{showGGMsProperties: bool, doi: string, expectedDataServicesMail: bool}>
     */
    public static function doiSettingsProvider(): array
    {
        return [
            'non-GEM, no DOI' => [false, '', true],
            'non-GEM, with DOI' => [false, '10.5880/icgem.2024.001', true],
            'GEM, no DOI' => [true, '', true],
            'GEM, with DOI' => [true, '10.5880/icgem.2024.001', false],
        ];
    }

    /**
     * Integration test: Verify the complete routing matrix.
     *
     * @return array<string, array{
     *   showGGMsProperties: bool,
     *   doi: string,
     *   expectDataServicesFile: bool,
     *   expectIcgemGeneration: bool,
     *   expectDataServicesPayload: bool
     * }>
     */
    public static function routingMatrixProvider(): array
    {
        return [
            'Scenario 1: Non-GEM' => [
                'showGGMsProperties' => false,
                'doi' => '',
                'expectDataServicesFile' => true,
                'expectIcgemGeneration' => false,
                'expectDataServicesPayload' => true,
            ],
            'Scenario 2: GEM + DOI' => [
                'showGGMsProperties' => true,
                'doi' => '10.5880/icgem.2024.001',
                'expectDataServicesFile' => false,
                'expectIcgemGeneration' => true,
                'expectDataServicesPayload' => false,
            ],
            'Scenario 3: GEM + no DOI' => [
                'showGGMsProperties' => true,
                'doi' => '',
                'expectDataServicesFile' => true,
                'expectIcgemGeneration' => true,
                'expectDataServicesPayload' => true,
            ],
        ];
    }

    #[DataProvider('routingMatrixProvider')]
    #[TestDox('Routing matrix: showGGMsProperties=$showGGMsProperties, doi=$doi')]
    public function testCompletedRoutingMatrix(
        bool $showGGMsProperties,
        string $doi,
        bool $expectDataServicesFile,
        bool $expectIcgemGeneration,
        bool $expectDataServicesPayload
    ): void {
        $generatedFile = generateFile(123, [
            'title' => ['Test'],
            'doi' => $doi,
        ], [
            'showGGMsProperties' => $showGGMsProperties,
        ]);

        $generatedIcgem = generateICGEMFile(123, [
            'title' => ['Test'],
            'doi' => $doi,
        ], [
            'showGGMsProperties' => $showGGMsProperties,
        ]);

        $this->assertSame($expectDataServicesFile, $generatedFile['payload'] !== null);
        $this->assertSame($expectIcgemGeneration, $generatedIcgem['payload'] !== null);

        if ($expectDataServicesPayload) {
            $this->assertNotNull($generatedFile['payload']);
        } else {
            $this->assertNull($generatedFile['payload']);
        }
    }
}
