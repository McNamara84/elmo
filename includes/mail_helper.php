<?php

/**
 * Shared SMTP delivery helper for ELMO.
 *
 * All outgoing mails go through sendElmoMail($generated, $text, $to, $settings),
 * which validates recipients and either sends or logs (SIMULATE_EMAIL).
 * Data Services text is generateEmailText(); ICGEM text is generateICGEMText();
 * researcher confirmations use generateResearcherConfirmationText().
 * ELMO-GEM may skip those confirmations when SEND_RESEARCHER_CONFIRMATION_EMAIL
 * is false. Other variants always send them.
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

require_once dirname(__DIR__) . '/vendor/phpmailer/phpmailer/src/Exception.php';
require_once dirname(__DIR__) . '/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require_once dirname(__DIR__) . '/vendor/phpmailer/phpmailer/src/SMTP.php';

if (!function_exists('resolveFileGenerationSettings')) {
    require_once __DIR__ . '/send_file_helper.php';
}

/**
 * Convert weeks to priority text.
 */
function getPriorityText(?int $weeks): string
{
    switch ($weeks) {
        case 2:
            return 'high';
        case 4:
            return 'normal';
        case 6:
            return 'low';
        default:
            return 'undefined';
    }
}

/**
 * Test GFZ SMTP connectivity.
 */
function testGfzSmtpConnectivity(): bool
{
    global $smtpHost, $smtpPort;

    error_log('=== GFZ SMTP Connectivity Test (XML Submit) ===');

    $ip = gethostbyname($smtpHost);
    error_log("DNS Resolution: {$smtpHost} -> {$ip}");

    $connection = @fsockopen($smtpHost, $smtpPort, $errno, $errstr, 10);
    if ($connection) {
        error_log("Port {$smtpPort} on {$smtpHost} is OPEN");
        fclose($connection);
        return true;
    }

    error_log("Port {$smtpPort} on {$smtpHost} is CLOSED or FILTERED. Error: {$errno} - {$errstr}");
    return false;
}

/**
 * Normalize a recipient definition into a list of address/name pairs.
 *
 * @param mixed $recipients Must be a single address, address/name pair, or a list of either.
 * @return array<int, array{address: string, name: string}>
 *
 * @throws InvalidArgumentException When no usable address is present.
 */
function normalizeElmoMailRecipients($recipients): array
{
    if (is_string($recipients)) {
        $recipients = [['address' => $recipients]];
    } elseif (is_array($recipients) && isset($recipients['address'])) {
        $recipients = [$recipients];
    }

    if (!is_array($recipients) || $recipients === []) {
        throw new InvalidArgumentException('Mail message requires at least one recipient.');
    }

    $normalized = [];
    foreach ($recipients as $recipient) {
        $entry = is_string($recipient) ? ['address' => $recipient] : $recipient;
        $address = trim((string) ($entry['address'] ?? ''));

        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid recipient address: ' . ($address === '' ? '(empty)' : $address));
        }

        $normalized[] = [
            'address' => $address,
            'name' => trim((string) ($entry['name'] ?? '')),
        ];
    }

    return $normalized;
}

/**
 * Create a PHPMailer instance configured with the ELMO SMTP settings.
 *
 * @throws PHPMailerException When PHPMailer rejects the sender address.
 */
function createElmoMailer(): PHPMailer
{
    global $smtpHost, $smtpPort, $smtpUser, $smtpPassword, $smtpAuth, $smtpSecure;

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $smtpHost;
    $mail->Port = $smtpPort;
    $mail->Timeout = 30;
    $mail->SMTPKeepAlive = false;

    $mail->SMTPAuth = filter_var($smtpAuth, FILTER_VALIDATE_BOOLEAN);
    if ($mail->SMTPAuth) {
        $mail->Username = $smtpUser;
        $mail->Password = $smtpPassword;
    }

    if (strtolower((string) $smtpSecure) === 'tls') {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->SMTPAutoTLS = true;
    } else {
        $mail->SMTPAutoTLS = false;
    }

    $mail->CharSet = 'UTF-8';

    return $mail;
}

/**
 * Send one ELMO mail: optional XML payload plus extra attachments.
 *
 * Skips when there is no HTML body (this track is unused). Recipients are
 * validated before simulation or SMTP. XML payload is required only when a
 * filename is set.
 *
 * @param array<string, mixed> $generated
 * @param array{subject?: string, html?: string, text?: string, fromName?: string, replyTo?: array{name: string, address: string}, logLabel?: string} $text
 * @param string|array<mixed> $to
 * @param array<string, mixed> $settings
 * @param PHPMailer|null $mail A fresh, preconfigured transport, or null to use the configured GFZ SMTP server.
 *
 * @throws RuntimeException When the payload is missing for an XML attachment, or delivery fails.
 */
function sendElmoMail(
    array $generated,
    array $text,
    string|array $to,
    array $settings,
    ?PHPMailer $mail = null
): void {
    global $smtpSender;

    $text['html'] = trim((string) ($text['html'] ?? ''));
    if ($text['html'] === '') {
        return;
    }

    $payload = $generated['payload'] ?? null;
    $filename = trim((string) ($generated['filename'] ?? ''));
    $simulate = (bool) ($settings['simulateEmail'] ?? false);

    try {
        $text['subject'] = trim((string) ($text['subject'] ?? ''));
        if ($text['subject'] === '') {
            throw new InvalidArgumentException('Mail message requires a subject.');
        }

        $logLabel = $text['logLabel'] ?? $text['subject'];
        $recipients = normalizeElmoMailRecipients($to);
        $addressList = implode(', ', array_column($recipients, 'address'));

        $attachments = $generated['attachments'] ?? [];
        if ($filename !== '') {
            if ($payload === null || trim((string) $payload) === '') {
                throw new RuntimeException('Generated XML payload is empty.');
            }
            $attachments[] = [
                'filename' => $filename,
                'content' => (string) $payload,
            ];
        }

        if ($simulate) {
            error_log("Mail SIMULATED: '{$logLabel}' to {$addressList} if you see this in production, check the SIMULATE_EMAIL setting variable.");
            if ($payload !== null && trim((string) $payload) !== '') {
                error_log("sendElmoMail: Payload (SIMULATION):\n" . $payload);
            }
            return;
        }

        if ($mail === null) {
            if (!testGfzSmtpConnectivity()) {
                throw new RuntimeException('GFZ SMTP Server nicht erreichbar. Siehe Logs für Details.');
            }
            $mail = createElmoMailer();
        }

        populateElmoMail($mail, $smtpSender, $text, $recipients, $attachments);

        error_log("Mail: sending '{$logLabel}' to {$addressList}");
        $mail->send();
        error_log("Mail: '{$logLabel}' sent to {$addressList}");
    } catch (Throwable $e) {
        throw new RuntimeException('sendElmoMail: ' . $e->getMessage(), 0, $e);
    }
}

/**
 * Assemble a message without connecting to SMTP.
 *
 * @param array{subject: string, html: string, text?: string, fromName?: string, replyTo?: array{name: string, address: string}} $text
 * @param array<int, array{address: string, name: string}> $recipients
 * @param array<int, array{filename?: string, content?: string, path?: string}> $attachments
 */
function populateElmoMail(PHPMailer $mail, string $sender, array $text, array $recipients, array $attachments): void
{
    $mail->setFrom($sender, $text['fromName'] ?? 'ELMO System');

    foreach ($recipients as $recipient) {
        $mail->addAddress($recipient['address'], $recipient['name']);
    }

    $replyTo = $text['replyTo'] ?? ['address' => $sender, 'name' => 'ELMO System'];
    $mail->addReplyTo($replyTo['address'], $replyTo['name']);

    foreach ($attachments as $attachment) {
        $attachmentName = trim((string) ($attachment['filename'] ?? ''));
        if ($attachmentName === '') {
            throw new InvalidArgumentException('Mail attachment requires a filename.');
        }

        if (isset($attachment['content'])) {
            $mail->addStringAttachment((string) $attachment['content'], $attachmentName);
        } elseif (isset($attachment['path'])) {
            $mail->addAttachment((string) $attachment['path'], $attachmentName);
        } else {
            throw new InvalidArgumentException("Mail attachment '{$attachmentName}' has neither content nor path.");
        }

        error_log("Mail attachment added: {$attachmentName}");
    }

    $mail->isHTML(true);
    $mail->Subject = $text['subject'];
    $mail->Body = $text['html'];
    $mail->AltBody = $text['text'] ?? strip_tags($text['html']);
}

/** Keep user-supplied names and titles on one line in both headers and bodies. */
function submissionMailLine(string $value): string
{
    return trim(preg_replace('/[\s\p{Cc}]+/u', ' ', $value) ?? '');
}

/**
 * Build the Data Services submission mail text.
 *
 * @param array<string, mixed> $generated
 * @param array<string, mixed> $settings
 * @param array{name: string, address: string} $contact Validated contact in form order.
 * @return array{subject: string, html: string, text: string, fromName: string, replyTo?: array{name: string, address: string}, logLabel?: string}
 */
function generateEmailText(array $generated, array $settings, array $contact): array
{
    $settings = resolveFileGenerationSettings(['doi' => $settings['doi'] ?? ''], $settings);

    $empty = [
        'subject' => '',
        'html' => '',
        'text' => '',
        'fromName' => 'ELMO XML Submission System',
    ];

    if (!$settings['elmogemSendsDataServicesMail']) {
        return $empty;
    }

    $resourceId = $generated['resourceId'] ?? '';
    $metadata = $generated['submissionMetadata'] ?? [];
    $firstCreator = submissionMailLine($metadata['firstCreatorName'] ?? '');
    $mainTitle = submissionMailLine($metadata['mainTitle'] ?? '');
    $contactName = submissionMailLine($contact['name']);
    $urgencyWeeks = $settings['urgencyWeeks'] ?? null;
    $dataUrl = (string) ($settings['dataUrl'] ?? '');
    $contactEmails = array_column($generated['researcherConfirmationData']['contacts'] ?? [], 'email');
    $icgemSubmitAddress = (string) ($settings['icgemSubmitAddress'] ?? '');
    $hasDataDescription = ($generated['attachments'] ?? []) !== []
        || (bool) ($settings['hasDataDescription'] ?? false);

    $urgencyText = $urgencyWeeks ? "{$urgencyWeeks} weeks" : 'not specified';
    $priorityText = getPriorityText($urgencyWeeks !== null ? (int) $urgencyWeeks : null);

    $dataUrlText = $dataUrl !== '' ? $dataUrl : 'not provided';
    $contactEmailsText = !empty($contactEmails) ? implode(', ', $contactEmails) : 'not provided';
    $contactEmailsHtml = !empty($contactEmails)
        ? implode(', ', array_map(
            static fn(string $email): string => htmlspecialchars($email, ENT_QUOTES, 'UTF-8'),
            $contactEmails
        ))
        : 'not provided';

    $htmlBody = "
        <h2>Neue Metadaten-Einreichung von ELMO</h2>
        <p>Hallo! Ich bin ELMO und eine neue Metadaten-Einreichung wurde mit folgenden Details übermittelt:</p>
        <ul>
            <li><strong>Ressource ID in ELMO Datenbank:</strong> {$resourceId}</li>
            <li><strong>Priorität:</strong> {$urgencyText} ({$priorityText})</li>
            <li><strong>URL zu den Daten:</strong> " . ($dataUrl !== '' ? "<a href='{$dataUrl}'>{$dataUrl}</a>" : 'nicht angegeben') . "</li>
            <li><strong>Contact email addresses provided by the author(s):</strong> {$contactEmailsHtml}</li>
            <li><strong>Eingereicht am:</strong> " . date('d.m.Y H:i:s') . "</li>
        </ul>
        <p>Ich habe die Metadaten" . ($hasDataDescription ? ' und die Datenbeschreibung' : '') . " an diese E-Mail angehängt.</p>
        <p>Und jetzt an die Arbeit! Die Dringlichkeit dieses Datensatzes ist <strong>{$priorityText}</strong>! Aber ich habe bereits den größten Teil der Arbeit für Sie erledigt ;-)</p>
        <hr>
        <p><small>Diese E-Mail wurde automatisch von ELMO generiert.</small></p>
    ";

    $plainBody = "Neue Metadaten-Einreichung von ELMO\n\nHallo! Ich bin ELMO und eine neue Metadaten-Einreichung wurde mit folgenden Details übermittelt:\n\nRessource ID in ELMO Datenbank: {$resourceId}\nPriorität: {$urgencyText} ({$priorityText})\nURL zu den Daten: {$dataUrlText}\nContact email addresses provided by the author(s): {$contactEmailsText}\nEingereicht am: " . date('d.m.Y H:i:s') . "\n\nIch habe die Metadaten" . ($hasDataDescription ? ' und die Datenbeschreibung' : '') . " an diese E-Mail angehängt.\n\nUnd jetzt an die Arbeit! Die Dringlichkeit dieses Datensatzes ist {$priorityText}! Aber ich habe bereits den größten Teil der Arbeit für Sie erledigt ;-)\n\nDiese E-Mail wurde automatisch von ELMO generiert.";

    if (!empty($settings['existingGfzDoi'])) {
        $doi = htmlspecialchars((string) $settings['doi'], ENT_QUOTES, 'UTF-8');
        $htmlBody = '<p><strong>Manuelle Kuration: bestehende GFZ-DOI ' . $doi
            . ' und neue Hauptversion prüfen. ELMO hat den DataCite-Eintrag nicht aktualisiert.</strong></p>' . $htmlBody;
        $plainBody = "Manuelle Kuration: bestehende GFZ-DOI {$settings['doi']} und neue Hauptversion prüfen. "
            . "ELMO hat den DataCite-Eintrag nicht aktualisiert.\n\n" . $plainBody;
    }

    if ($settings['showGGMsProperties']) {
        if (!function_exists('buildGGMsDataServicesNote')) {
            require_once __DIR__ . '/GGMsRegistrationEmail.php';
        }
        $gemNote = buildGGMsDataServicesNote($icgemSubmitAddress);
        $htmlBody .= $gemNote['html'];
        $plainBody .= $gemNote['text'];
    }

    $firstCreatorHtml = htmlspecialchars($firstCreator, ENT_QUOTES, 'UTF-8');
    $contactNameHtml = htmlspecialchars($contactName, ENT_QUOTES, 'UTF-8');
    $htmlBody = "<p><strong>Erstautor:</strong> {$firstCreatorHtml}<br>"
        . "<strong>Kontaktperson:</strong> {$contactNameHtml}</p>" . $htmlBody;
    $plainBody = "Erstautor: {$firstCreator}\nKontaktperson: {$contactName}\n\n" . $plainBody;

    return [
        'subject' => trim("{$resourceId} {$contactName} {$mainTitle}"),
        'logLabel' => "ELMO submission (ID: {$resourceId})",
        'replyTo' => ['name' => $contactName, 'address' => $contact['address']],
        'html' => $htmlBody,
        'text' => $plainBody,
        'fromName' => 'ELMO XML Submission System',
    ];
}

/**
 * Build the ICGEM registration mail text.
 *
 * @param array<string, mixed> $generated
 * @param array<string, mixed> $settings
 * @return array{subject: string, html: string, text: string, fromName: string}
 */
function generateICGEMText(array $generated, array $settings = []): array
{
    if (!function_exists('buildGGMsIcgemMessage')) {
        require_once __DIR__ . '/GGMsRegistrationEmail.php';
    }

    $settings = resolveFileGenerationSettings(['doi' => $settings['doi'] ?? ''], $settings);
    $contacts = $generated['researcherConfirmationData']['contacts'] ?? [];

    $message = buildGGMsIcgemMessage([
        'resourceId' => $generated['resourceId'] ?? '',
        'title' => $generated['researcherConfirmationData']['title'] ?? '',
        'doi' => $settings['doi'] ?? '',
        'priorityText' => getPriorityText(isset($settings['urgencyWeeks']) ? (int) $settings['urgencyWeeks'] : null),
        'dataUrl' => (string) ($settings['dataUrl'] ?? ''),
        'contactEmails' => array_column($contacts, 'email'),
        'submittedAt' => date('d.m.Y H:i:s'),
        'icgemAddress' => $settings['icgemSubmitAddress'] ?? '',
        'elmogemSendsDataServicesMail' => (bool) $settings['elmogemSendsDataServicesMail'],
        'icgemDatabaseUrl' => (string) ($settings['icgemDatabaseUrl'] ?? ''),
    ], []);

    return [
        'subject' => (string) $message['subject'],
        'html' => (string) $message['html'],
        'text' => (string) $message['text'],
        'fromName' => (string) ($message['fromName'] ?? 'ELMO-GEM Submission System'),
    ];
}

/**
 * Build the researcher confirmation mail text.
 *
 * @param array{fullName?: string, email?: string} $contact
 * @return array{subject: string, html: string, text: string, fromName: string}
 */
function generateResearcherConfirmationText(array $contact, string $title = ''): array
{
    $fullName = trim((string) ($contact['fullName'] ?? 'researcher'));
    if ($fullName === '') {
        $fullName = 'researcher';
    }

    $title = trim($title);
    $titleHtml = $title !== ''
        ? ' titled "<strong>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</strong>"'
        : '';
    $titleText = $title !== '' ? " titled \"{$title}\"" : '';

    return [
        'subject' => 'Confirmation of your data submission to ELMO',
        'html' => '
                <p>Dear ' . htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') . ',</p>
                <p>Thank you for your data submission to ELMO.</p>
                <p>Your data entry' . $titleHtml . ' has been received successfully.</p>
                <p>The data curators will now review your submission. If further information is needed, they will contact you.</p>
                <p>Best regards<br>ELMO</p>
            ',
        'text' => "Dear {$fullName},\n\nThank you for your data submission to ELMO.\nYour data entry{$titleText} has been received successfully.\nThe data curators will now review your submission.\n\nBest regards\nELMO",
        'fromName' => 'ELMO System',
    ];
}

/**
 * Whether contact persons should receive a confirmation email.
 *
 * SEND_RESEARCHER_CONFIRMATION_EMAIL is an ELMO-GEM switch. It is consulted
 * only when showGGMsProperties is true. Every other variant always sends.
 *
 * @param array<string, mixed> $settings
 */
function shouldSendResearcherConfirmationEmails(array $settings): bool
{
    if (empty($settings['showGGMsProperties'])) {
        return true;
    }

    if (!array_key_exists('sendResearcherConfirmationEmail', $settings)
        || $settings['sendResearcherConfirmationEmail'] === null
    ) {
        return true;
    }

    $value = $settings['sendResearcherConfirmationEmail'];
    if (is_bool($value)) {
        return $value;
    }

    return (bool) filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

/**
 * Send confirmation emails to all researcher contacts via sendElmoMail().
 *
 * Per-address validation and simulation/SMTP logging live in sendElmoMail().
 * Failures are collected; they do not fail the submit.
 * On ELMO-GEM, SEND_RESEARCHER_CONFIRMATION_EMAIL=false returns without sending.
 *
 * @param array{
 *     title?: string,
 *     contacts?: array<int, array{fullName?: string, email?: string}>,
 *     invalidContacts?: array<int, array{fullName?: string, email?: string}>
 * } $researcherConfirmationData
 * @param array<string, mixed> $settings
 * @return array{
 *     sent: int,
 *     failed: array<int, array{fullName: string, email: string, error: string}>,
 *     skipped: bool
 * }
 */
function sendResearcherConfirmationEmails(array $researcherConfirmationData, array $settings = []): array
{
    if (!shouldSendResearcherConfirmationEmails($settings)) {
        error_log('Researcher confirmation: skipped because SEND_RESEARCHER_CONFIRMATION_EMAIL is false.');
        return ['sent' => 0, 'failed' => [], 'skipped' => true];
    }

    $title = trim((string) ($researcherConfirmationData['title'] ?? ''));
    $contacts = $researcherConfirmationData['contacts'] ?? null;
    $invalidContacts = $researcherConfirmationData['invalidContacts'] ?? null;

    $queue = [];
    foreach (array_merge(
        is_array($contacts) ? $contacts : [],
        is_array($invalidContacts) ? $invalidContacts : []
    ) as $contact) {
        $fullName = trim((string) ($contact['fullName'] ?? 'researcher'));
        $queue[] = [
            'fullName' => $fullName === '' ? 'researcher' : $fullName,
            'email' => trim((string) ($contact['email'] ?? '')),
        ];
    }

    if ($queue === []) {
        error_log('Researcher confirmation: No contacts found.');
        return ['sent' => 0, 'failed' => [], 'skipped' => false];
    }

    $generated = [
        'payload' => null,
        'filename' => null,
        'attachments' => [],
    ];

    $sent = 0;
    $failed = [];

    foreach ($queue as $contact) {
        try {
            sendElmoMail(
                $generated,
                generateResearcherConfirmationText($contact, $title),
                ['address' => $contact['email'], 'name' => $contact['fullName']],
                $settings
            );
            $sent++;
        } catch (Throwable $e) {
            $failed[] = [
                'fullName' => $contact['fullName'],
                'email' => $contact['email'] === '' ? '(empty)' : $contact['email'],
                'error' => $e->getMessage(),
            ];
        }
    }

    return ['sent' => $sent, 'failed' => $failed, 'skipped' => false];
}
