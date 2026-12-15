<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/contact_requirement.php';
require_once __DIR__ . '/../includes/mail_helper.php';

final class SubmissionMailTest extends TestCase
{
    public static function creatorNames(): iterable
    {
        yield 'personal' => [
            '<dc:creatorName>Müller, Anna</dc:creatorName><dc:givenName>Anna</dc:givenName><dc:familyName>Müller</dc:familyName>',
            'Anna Müller',
        ];
        yield 'mononym' => ['<dc:familyName>Ng</dc:familyName>', 'Ng'];
        yield 'given name only' => ['<dc:givenName>Lee</dc:givenName>', 'Lee'];
        yield 'display name only' => ['<dc:creatorName>Alex Chen</dc:creatorName>', 'Alex Chen'];
        yield 'institution with punctuation' => [
            '<dc:creatorName nameType="Organizational">Science &amp; Data, Berlin</dc:creatorName>',
            'Science & Data, Berlin',
        ];
    }

    #[DataProvider('creatorNames')]
    public function testFirstCreatorAndMainTitleComeFromTheDataCiteResource(string $creator, string $expected): void
    {
        $xml = <<<XML
            <envelope xmlns:dc="http://datacite.org/schema/kernel-4">
                <iso><title>ISO citation</title></iso>
                <dc:resource>
                    <dc:creators>
                        <dc:creator>{$creator}</dc:creator>
                        <dc:creator><dc:creatorName>Second creator</dc:creatorName></dc:creator>
                    </dc:creators>
                    <dc:titles>
                        <dc:title>  </dc:title>
                        <dc:title titleType="AlternativeTitle">Alternate</dc:title>
                        <dc:title> Mountains &amp; rivers </dc:title>
                        <dc:title>Later title</dc:title>
                    </dc:titles>
                </dc:resource>
            </envelope>
            XML;

        $data = collectDataServicesMailDataFromXml($xml);
        self::assertSame(['firstCreatorName' => $expected, 'mainTitle' => 'Mountains & rivers'], $data['submissionMetadata']);
        self::assertSame('ISO citation', $data['researcherConfirmationData']['title']);
    }

    public function testTitleFallbackIgnoresNestedWorksAndSkipsEmptyTitles(): void
    {
        $resource = new SimpleXMLElement('<resource xmlns="http://datacite.org/schema/kernel-4">
            <relatedItems><relatedItem><titles><title>Another work</title></titles></relatedItem></relatedItems>
            <titles>
                <title titleType="Subtitle"> </title>
                <title titleType="AlternativeTitle">First available title</title>
                <title titleType="TranslatedTitle">Translation</title>
            </titles>
        </resource>');

        self::assertSame(['firstCreatorName' => '', 'mainTitle' => 'First available title'], readSubmissionMetadata($resource));
    }

    public function testMissingResourceDoesNotUseUnrelatedNamesOrTitles(): void
    {
        $xml = new SimpleXMLElement('<envelope><creatorName>Other</creatorName><title>Other title</title></envelope>');
        self::assertSame(['firstCreatorName' => '', 'mainTitle' => ''], readSubmissionMetadata($xml));
    }

    public function testEmptyXmlKeepsCuratorAndConfirmationDefaultsSeparate(): void
    {
        $data = collectDataServicesMailDataFromXml('');
        self::assertSame(['firstCreatorName' => '', 'mainTitle' => ''], $data['submissionMetadata']);
        self::assertSame(['title' => '', 'contacts' => [], 'invalidContacts' => []], $data['researcherConfirmationData']);
    }

    private function compose(array $text, array $generated = []): PHPMailer
    {
        // PHPMailer::send() still builds the full MIME message. Stop at network delivery.
        $mail = new class (true) extends PHPMailer {
            public bool $prepared = false;

            public function postSend(): bool
            {
                $this->prepared = true;
                return true;
            }
        };
        $mail->isSMTP();
        $mail->CharSet = 'UTF-8';
        $previousSender = $GLOBALS['smtpSender'] ?? null;
        $GLOBALS['smtpSender'] = 'elmo@example.org';
        try {
            sendElmoMail($generated, $text, ['address' => 'curation@example.org'], [], $mail);
        } finally {
            if ($previousSender === null) {
                unset($GLOBALS['smtpSender']);
            } else {
                $GLOBALS['smtpSender'] = $previousSender;
            }
        }
        self::assertTrue($mail->prepared);
        return $mail;
    }

    public function testCuratorMailUsesCreatorContactEvenWhenIsoListsContributorFirst(): void
    {
        $contact = resolveSubmittedContact([
            'authorsPayload' => json_encode([
                ['type' => 'institution', 'institutionname' => 'Institut für Geodäsie'],
                [
                    'type' => 'person', 'givenname' => 'Anna', 'familyname' => 'Müller',
                    'email' => 'anna.mueller@example.org', 'isContact' => true,
                ],
            ]),
            'contributorsPayload' => json_encode([[
                'type' => 'person', 'familyname' => 'Doe', 'email' => 'doe@example.org',
                'roles' => ['Contact Person'],
            ]]),
        ], false);
        self::assertNotNull($contact);
        $xml = '<envelope>
            <resource xmlns="http://datacite.org/schema/kernel-4">
                <creators><creator><creatorName nameType="Organizational">Institut für Geodäsie</creatorName></creator></creators>
                <titles><title>Alpendaten 2026</title></titles>
            </resource>
            <iso>
                <pointOfContact>
                    <individualName><CharacterString>Doe</CharacterString></individualName>
                    <electronicMailAddress><CharacterString>doe@example.org</CharacterString></electronicMailAddress>
                </pointOfContact>
                <pointOfContact>
                    <individualName><CharacterString>Müller, Anna</CharacterString></individualName>
                    <electronicMailAddress><CharacterString>anna.mueller@example.org</CharacterString></electronicMailAddress>
                </pointOfContact>
            </iso>
        </envelope>';
        $generated = ['resourceId' => 42] + collectDataServicesMailDataFromXml($xml);
        $generated['filename'] = 'metadata42.xml';
        $generated['payload'] = $xml;
        $mail = $this->compose(generateEmailText($generated, ['urgencyWeeks' => 2], $contact), $generated);

        self::assertSame('42 Anna Müller Alpendaten 2026', $mail->Subject);
        self::assertStringStartsWith(
            '<p><strong>Erstautor:</strong> Institut für Geodäsie<br><strong>Kontaktperson:</strong> Anna Müller</p>',
            $mail->Body
        );
        self::assertStringStartsWith("Erstautor: Institut für Geodäsie\nKontaktperson: Anna Müller\n\n", $mail->AltBody);
        foreach ([$mail->Body, $mail->AltBody] as $body) {
            self::assertStringContainsString('doe@example.org, anna.mueller@example.org', $body);
            self::assertStringContainsString('2 weeks (high)', $body);
        }
        self::assertSame('elmo@example.org', $mail->From);
        self::assertSame('ELMO XML Submission System', $mail->FromName);
        self::assertSame([['curation@example.org', '']], $mail->getToAddresses());
        self::assertSame([['anna.mueller@example.org', 'Anna Müller']], $mail->getReplyToAddresses());
        self::assertCount(1, $mail->getAttachments());
        self::assertStringNotContainsString('und die Datenbeschreibung', $mail->AltBody);
        $mime = $mail->getSentMIMEMessage();
        self::assertStringContainsString('metadata42.xml', $mime);
        self::assertSame(1, preg_match_all('/^Reply-To:/mi', $mime));
        self::assertMatchesRegularExpression('/^Reply-To: .*<anna\.mueller@example\.org>/mi', $mime);
    }

    public function testInstitutionReplyToAndHeaderTextAreSafeAndReadable(): void
    {
        $contact = resolveSubmittedContact(['contributorsPayload' => json_encode([[
            'type' => 'institution', 'roles' => [['value' => 'Contact Person']],
            'institutionname' => "Science & Data,\r\n  Berlin", 'email' => 'team@example.org',
        ]])], true);
        self::assertNotNull($contact);
        $generated = [
            'resourceId' => 7,
            'submissionMetadata' => [
                'firstCreatorName' => "Dr. <Lee>\n&\tO'Neil",
                'mainTitle' => "  Küstenforschung\r\nBcc:  Test\x00 2026 & spätere Jahre  ",
            ],
        ];
        $mail = $this->compose(generateEmailText($generated, [], $contact));

        self::assertSame('7 Science & Data, Berlin Küstenforschung Bcc: Test 2026 & spätere Jahre', $mail->Subject);
        self::assertSame([['team@example.org', 'Science & Data, Berlin']], $mail->getReplyToAddresses());
        self::assertStringContainsString('Dr. &lt;Lee&gt; &amp; O&#039;Neil', $mail->Body);
        self::assertStringContainsString('Science &amp; Data, Berlin', $mail->Body);
        self::assertStringStartsWith("Erstautor: Dr. <Lee> & O'Neil\nKontaktperson: Science & Data, Berlin\n", $mail->AltBody);
        self::assertDoesNotMatchRegularExpression('/^Bcc:/mi', $mail->getSentMIMEMessage());
    }

    public function testOnlyTheCuratorMailOverridesTheSystemReplyAddress(): void
    {
        $contact = ['name' => 'Ng', 'address' => 'ng@example.org'];
        $generated = [
            'resourceId' => 5,
            'submissionMetadata' => ['firstCreatorName' => 'Ng', 'mainTitle' => 'Dataset'],
        ];
        $curator = $this->compose(generateEmailText($generated, [], $contact));
        self::assertSame('5 Ng Dataset', $curator->Subject);
        self::assertSame([['ng@example.org', 'Ng']], $curator->getReplyToAddresses());

        $icgem = generateICGEMText($generated, ['showGGMsProperties' => true, 'doi' => '10.5880/example']);
        $confirmation = generateResearcherConfirmationText(['fullName' => 'Ng'], 'Dataset');
        foreach ([$icgem, $confirmation] as $text) {
            $mail = $this->compose($text);
            self::assertSame([['elmo@example.org', 'ELMO System']], $mail->getReplyToAddresses());
            self::assertStringNotContainsString('Kontaktperson:', $mail->AltBody);
        }
    }

    public function testSimulationLogsResourceIdInPlaceOfPersonalizedSubject(): void
    {
        $generated = [
            'resourceId' => 42,
            'submissionMetadata' => ['firstCreatorName' => 'Ng', 'mainTitle' => 'Unpublished title'],
        ];
        $text = generateEmailText($generated, [], ['name' => 'Sam Lee', 'address' => 'lee@example.org']);
        $log = tempnam(sys_get_temp_dir(), 'elmo_submission_');
        self::assertNotFalse($log);
        $previousLog = ini_set('error_log', $log);
        try {
            sendElmoMail($generated, $text, 'curation@example.org', ['simulateEmail' => true]);
            $output = file_get_contents($log);
            self::assertStringContainsString('ELMO submission (ID: 42)', $output);
            self::assertStringNotContainsString('Sam Lee', $output);
            self::assertStringNotContainsString('Unpublished title', $output);
        } finally {
            ini_set('error_log', (string) $previousLog);
            unlink($log);
        }
    }

    public static function dataDescriptionFormats(): iterable
    {
        yield 'PDF' => ['application/pdf', 'data-description.pdf'];
        yield 'Word' => ['application/msword', 'data-description.doc'];
        yield 'Open XML' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'data-description.docx'];
    }

    #[DataProvider('dataDescriptionFormats')]
    public function testDataDescriptionFilenameUsesOnlyTheDetectedFormat(string $mimeType, string $expected): void
    {
        self::assertSame($expected, buildDataDescriptionFilename($mimeType));
    }

    public function testUploadedDescriptionAndXmlReachTheMimeMessageWithTheirContentsIntact(): void
    {
        $original = $_FILES;
        $path = tempnam(sys_get_temp_dir(), 'elmo_pdf_');
        self::assertNotFalse($path);
        $pdf = "%PDF-1.7\n%ELMO\n%%EOF\n";
        $xml = '<resource>Alpendaten</resource>';
        try {
            file_put_contents($path, $pdf);
            $_FILES['dataDescription'] = [
                'name' => 'Private Name.DOCX', 'tmp_name' => $path,
                'size' => strlen($pdf), 'error' => UPLOAD_ERR_OK,
            ];
            $attachments = collectDataDescriptionAttachments();
            self::assertSame([['filename' => 'data-description.pdf', 'path' => $path]], $attachments);
            $generated = [
                'resourceId' => 42, 'attachments' => $attachments,
                'filename' => 'metadata42-Ng-Alpendaten.xml', 'payload' => $xml,
                'submissionMetadata' => ['firstCreatorName' => 'Ng', 'mainTitle' => 'Alpendaten'],
            ];
            $text = generateEmailText($generated, [], ['name' => 'Ng', 'address' => 'ng@example.org']);
            $mail = $this->compose($text, $generated);
            $mime = $mail->getSentMIMEMessage();

            self::assertStringContainsString('und die Datenbeschreibung', $mail->AltBody);
            self::assertStringContainsString('und die Datenbeschreibung', $mail->Body);
            self::assertCount(2, $mail->getAttachments());
            self::assertMatchesRegularExpression('/filename="?data-description\.pdf"?\r?$/m', $mime);
            self::assertMatchesRegularExpression('/filename="?metadata42-Ng-Alpendaten\.xml"?\r?$/m', $mime);
            self::assertStringNotContainsString('Private Name', $mime);
            self::assertStringContainsString(base64_encode($pdf), $mime);
            self::assertStringContainsString(base64_encode($xml), $mime);
        } finally {
            $_FILES = $original;
            unlink($path);
        }
    }

    public function testMissingOrFailedUploadAddsNoDescription(): void
    {
        $original = $_FILES;
        try {
            unset($_FILES['dataDescription']);
            self::assertSame([], collectDataDescriptionAttachments());
            $_FILES['dataDescription'] = ['error' => UPLOAD_ERR_NO_FILE];
            self::assertSame([], collectDataDescriptionAttachments());
        } finally {
            $_FILES = $original;
        }
    }

    public static function invalidMailInputs(): iterable
    {
        yield 'unnamed attachment' => [['attachments' => [['content' => 'data']]], 'requires a filename'];
        yield 'missing content' => [['attachments' => [['filename' => 'data.pdf']]], 'neither content nor path'];
        yield 'missing XML' => [['filename' => 'metadata.xml', 'payload' => '  '], 'XML payload is empty'];
    }

    #[DataProvider('invalidMailInputs')]
    public function testIncompleteAttachmentsPreventDelivery(array $generated, string $reason): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($reason);
        $this->compose(['subject' => 'Test', 'html' => '<p>Test</p>'], $generated);
    }

    public function testSkippedMailDoesNotAttemptDeliveryOrRequireARecipient(): void
    {
        $text = generateEmailText([], ['showGGMsProperties' => true, 'doi' => '10.5880/example'], [
            'name' => 'Anna Müller', 'address' => 'anna@example.org',
        ]);
        self::assertSame('', $text['html']);
        sendElmoMail([], $text, [], []);
    }

    public function testEmptySubjectIsRejectedBeforeSimulation(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('requires a subject');
        sendElmoMail([], ['subject' => ' ', 'html' => '<p>Test</p>'], 'curation@example.org', ['simulateEmail' => true]);
    }

    public static function rejectedUploads(): iterable
    {
        yield 'unapproved type despite PDF name' => ['plain text', 10, 'Invalid file type'];
        yield 'over 10 MiB' => ["%PDF-1.7\n%%EOF\n", 10 * 1024 * 1024 + 1, 'File size exceeds'];
    }

    #[DataProvider('rejectedUploads')]
    public function testInvalidUploadIsRejected(string $contents, int $size, string $reason): void
    {
        $original = $_FILES;
        $path = tempnam(sys_get_temp_dir(), 'elmo_upload_');
        self::assertNotFalse($path);
        try {
            file_put_contents($path, $contents);
            $_FILES['dataDescription'] = [
                'name' => 'description.pdf', 'tmp_name' => $path, 'size' => $size, 'error' => UPLOAD_ERR_OK,
            ];
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($reason);
            collectDataDescriptionAttachments();
        } finally {
            $_FILES = $original;
            unlink($path);
        }
    }
}
