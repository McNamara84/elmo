<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/mail_helper.php';

final class ExistingGfzDoiMailTest extends TestCase
{
    public function testCurationNoticeIsReadableInHtmlAndPlainText(): void
    {
        $mail = generateEmailText([
            'resourceId' => 42,
            'submissionMetadata' => ['firstCreatorName' => 'Sam Lee', 'mainTitle' => 'Dataset'],
        ], [
            'doi' => '10.5880/example',
            'existingGfzDoi' => true,
            'showGGMsProperties' => false,
            'urgencyWeeks' => 4,
        ], ['name' => 'Sam Lee', 'address' => 'sam@example.org']);

        self::assertSame('42 Sam Lee Dataset', $mail['subject']);
        self::assertStringStartsWith(
            '<p><strong>Erstautor:</strong> Sam Lee<br><strong>Kontaktperson:</strong> Sam Lee</p>'
            . '<p><strong>Manuelle Kuration:',
            $mail['html']
        );
        self::assertStringStartsWith("Erstautor: Sam Lee\nKontaktperson: Sam Lee\n\nManuelle Kuration:", $mail['text']);
        self::assertStringContainsString('Priorität: 4 weeks (normal)', $mail['text']);
        self::assertStringContainsString('10.5880/example und neue Hauptversion prüfen', $mail['html']);
        self::assertStringContainsString('10.5880/example und neue Hauptversion prüfen', $mail['text']);
        self::assertStringNotContainsString('prÃ¼fen', $mail['html']);
    }
}
