<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/GGMsRegistrationEmail.php';

/**
 * Prints the ELMO / ELMO GEM submit-mail decisions and composed bodies.
 *
 * Run alone to review the four branches without SMTP:
 *
 *   docker exec elmo-web-1 sh -c \
 *     'cd /var/www/html && vendor/bin/phpunit --no-coverage tests/GGMsEmailWorkflowScenarioTest.php'
 *
 * Branching mirrors endpoints/send_xml_file.php:
 *
 *   sendDataServices = !showGGMsProperties || doiEmpty
 *   sendIcgem        = showGGMsProperties
 */
final class GGMsEmailWorkflowScenarioTest extends TestCase
{
    private const XML_SUBMIT_ADDRESS = 'xmlsubmit@example.com';
    private const ICGEM_SUBMIT_ADDRESS = 'icgem@gfz.de';
    private const RESOURCE_ID = 42;
    private const TITLE = 'EIGEN-6C4';
    private const DATA_URL = 'https://example.com/primary-data';
    private const CONTACT_EMAIL = 'author@example.com';
    private const CONTACT_NAME = 'Josiah Carberry';

    /**
     * @return array<string, array{0: bool, 1: string}>
     */
    public static function workflowScenarios(): array
    {
        return [
            'generic, no DOI' => [false, ''],
            'generic, with DOI' => [false, '10.5880/icgem.2015.1'],
            'ELMO GEM, no DOI' => [true, ''],
            'ELMO GEM, with DOI' => [true, '10.5880/icgem.2015.1'],
        ];
    }

    #[DataProvider('workflowScenarios')]
    #[TestDox('Workflow: showGGMsProperties=$showGGMsProperties, doi="$doi"')]
    public function testWorkflowDecisionsAndMailBodies(bool $showGGMsProperties, string $doi): void
    {
        $doiEmpty = trim($doi) === '';
        $settings = resolveFileGenerationSettings(['doi' => $doi], [
            'showGGMsProperties' => $showGGMsProperties,
            'urgencyWeeks' => 4,
            'dataUrl' => self::DATA_URL,
            'icgemSubmitAddress' => self::ICGEM_SUBMIT_ADDRESS,
            'icgemDatabaseUrl' => FALLBACK_ICGEM_UPLOAD_URL,
        ]);
        $contact = ['fullName' => self::CONTACT_NAME, 'email' => self::CONTACT_EMAIL];
        $generated = [
            'resourceId' => self::RESOURCE_ID,
            'researcherConfirmationData' => ['title' => self::TITLE, 'contacts' => [$contact]],
            'submissionMetadata' => ['firstCreatorName' => 'First Author', 'mainTitle' => self::TITLE],
        ];
        $replyTo = ['address' => self::CONTACT_EMAIL, 'name' => self::CONTACT_NAME];
        $dataServices = generateEmailText($generated, $settings, $replyTo);
        $sendDataServicesMail = $dataServices['html'] !== '';
        $sendIcgemMail = $settings['showGGMsProperties'];
        $dataServicesEmailSent = $sendDataServicesMail;

        $variant = $showGGMsProperties ? 'ELMO GEM' : 'generic ELMO';
        $doiLabel = $doiEmpty ? '(empty)' : $doi;

        $this->logBanner("{$variant} | DOI {$doiLabel}");
        $this->logLine('Decision inputs');
        $this->logLine("  showGGMsProperties = " . ($showGGMsProperties ? 'true' : 'false'));
        $this->logLine("  doi field          = {$doiLabel}");
        $this->logLine('Decision outputs (same formulas as send_xml_file.php)');
        $this->logLine('  sendDataServicesMail = !showGGMsProperties || doiEmpty  => '
            . ($sendDataServicesMail ? 'YES' : 'NO'));
        $this->logLine('  sendIcgemMail        = showGGMsProperties              => '
            . ($sendIcgemMail ? 'YES' : 'NO'));
        if ($sendIcgemMail) {
            $this->logLine('  dataServicesEmailSent (flag inside ICGEM mail body)    => '
                . ($dataServicesEmailSent ? 'true' : 'false'));
        } else {
            $this->logLine('  dataServicesEmailSent                                   => n/a (no ICGEM mail)');
        }

        if ($showGGMsProperties) {
            $this->logLine('Payloads');
            $this->logLine('  ICGEM mail attachment      = IcgmController / icgem-xml (always for GEM)');
            $this->logLine('  Data Services attachment   = '
                . ($sendDataServicesMail
                    ? 'DatasetController / dataset-xml (generated because DOI is empty)'
                    : 'not generated (DOI already present)'));
            $this->logLine('  Researcher confirmation from = ICGEM grav:contact/grav:address');
        } else {
            $this->logLine('Payloads');
            $this->logLine('  Data Services attachment   = DatasetController / dataset-xml');
            $this->logLine('  ICGEM mail                 = not sent');
            $this->logLine('  Researcher confirmation from = ISO pointOfContact in dataset-xml');
        }

        if ($sendDataServicesMail) {
            self::assertSame('42 Josiah Carberry EIGEN-6C4', $dataServices['subject']);
            self::assertSame(self::CONTACT_EMAIL, $dataServices['replyTo']['address']);
            self::assertSame(self::CONTACT_NAME, $dataServices['replyTo']['name']);
            self::assertSame($showGGMsProperties, str_contains($dataServices['text'], 'ELMO-GEM'));
            self::assertSame($showGGMsProperties, str_contains($dataServices['html'], 'ELMO-GEM'));
            $this->logMail(
                'EMAIL 1 — GFZ Data Services (usual curator mail)',
                self::XML_SUBMIT_ADDRESS,
                $dataServices['subject'],
                $dataServices['text'],
                'dataset-xml (DatasetController)'
            );
        } else {
            self::assertSame('', $dataServices['subject']);
            self::assertSame('', $dataServices['text']);
            self::assertArrayNotHasKey('replyTo', $dataServices);
            $this->logLine('');
            $this->logLine('EMAIL 1 — GFZ Data Services: SKIPPED');
        }

        if ($sendIcgemMail) {
            $icgem = generateICGEMText($generated, $settings);
            self::assertSame('ELMO-GEM model registration (Resource ID: 42)', $icgem['subject']);
            self::assertArrayNotHasKey('replyTo', $icgem);

            $this->logMail(
                'EMAIL 2 — ICGEM (GEM registration mail)',
                self::ICGEM_SUBMIT_ADDRESS,
                (string) $icgem['subject'],
                (string) $icgem['text'],
                'icgem-xml (IcgmController)'
            );
        } else {
            $this->logLine('');
            $this->logLine('EMAIL 2 — ICGEM: SKIPPED (generic ELMO)');
        }

        $sendResearcherMail = shouldSendResearcherConfirmationEmails([
            'showGGMsProperties' => $showGGMsProperties,
            'sendResearcherConfirmationEmail' => true,
        ]);
        $this->assertTrue($sendResearcherMail);
        $this->assertSame(
            !$showGGMsProperties,
            shouldSendResearcherConfirmationEmails([
                'showGGMsProperties' => $showGGMsProperties,
                'sendResearcherConfirmationEmail' => false,
            ])
        );

        $confirmation = generateResearcherConfirmationText($contact, self::TITLE);
        self::assertArrayNotHasKey('replyTo', $confirmation);
        $this->logMail(
            'EMAIL 3 — Researcher confirmation (skipped for ELMO-GEM only when SEND_RESEARCHER_CONFIRMATION_EMAIL is false)',
            self::CONTACT_EMAIL . ' (' . self::CONTACT_NAME . ')',
            $confirmation['subject'],
            $confirmation['text'],
            $showGGMsProperties
                ? 'contacts from ICGEM grav:contact (not from DatasetController)'
                : 'contacts from ISO pointOfContact in dataset-xml'
        );

        // Hard contracts for the four branches.
        if (!$showGGMsProperties) {
            $this->assertTrue($sendDataServicesMail, 'Generic ELMO always notifies Data Services.');
            $this->assertFalse($sendIcgemMail, 'Generic ELMO never sends the ICGEM mail.');
        } elseif ($doiEmpty) {
            $this->assertTrue($sendDataServicesMail, 'GEM without DOI notifies Data Services.');
            $this->assertTrue($sendIcgemMail, 'GEM without DOI notifies ICGEM.');
            $this->assertTrue($dataServicesEmailSent);
        } else {
            $this->assertFalse($sendDataServicesMail, 'GEM with DOI skips Data Services.');
            $this->assertTrue($sendIcgemMail, 'GEM with DOI still notifies ICGEM.');
            $this->assertFalse($dataServicesEmailSent);
        }
    }

    private function logBanner(string $title): void
    {
        $line = str_repeat('=', 72);
        $this->logLine('');
        $this->logLine($line);
        $this->logLine($title);
        $this->logLine($line);
    }

    private function logMail(string $title, string $to, string $subject, string $text, string $attachmentNote): void
    {
        $this->logLine('');
        $this->logLine("--- {$title} ---");
        $this->logLine("To:          {$to}");
        $this->logLine("Subject:     {$subject}");
        $this->logLine("Attachment:  {$attachmentNote}");
        $this->logLine('Body (plain text):');
        $this->logLine($text);
    }

    private function logLine(string $line): void
    {
        fwrite(STDERR, $line . PHP_EOL);
    }
}
