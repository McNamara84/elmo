<?php

// Guard for PHPUnit
if (defined('PHPUNIT_RUNNING')) {
    return;
}

/**
 * Save metadata and email the resulting XML.
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);

$projectRoot = dirname(__DIR__);
require_once $projectRoot . '/includes/session_manager.php';
ensureAppSession();
ob_start();

require_once $projectRoot . '/api/security.php';
require_once $projectRoot . '/feature_flags.php';
require_once $projectRoot . '/includes/env_variables_reader.php';
if (is_readable($projectRoot . '/settings.php')) {
    require_once $projectRoot . '/settings.php';
}
if (is_readable($projectRoot . '/playwright_variant_lock.php')) {
    require $projectRoot . '/playwright_variant_lock.php';
}
require_once $projectRoot . '/includes/save_to_db_helper.php';
require_once $projectRoot . '/includes/send_file_helper.php';
require_once $projectRoot . '/includes/mail_helper.php';
require_once $projectRoot . '/includes/GGMsRegistrationEmail.php';
require_once $projectRoot . '/includes/feature_toggles.php';
require_once $projectRoot . '/includes/contact_requirement.php';
require_once $projectRoot . '/includes/doi_submission_policy.php';
require_once $projectRoot . '/api/v2/controllers/DoiController.php';

global $showGGMsProperties;
global $xmlSubmitAddress, $icgemSubmitAddress;
global $SIMULATE_EMAIL;
global $sendResearcherConfirmationEmail, $icgemDatabaseUrl;

$resource_id = null;

try {
    // step 0: security
    validateRequestSecurity('submit', $_POST);
    try {
        $doiController = new DoiController();
        $_POST = validateSubmissionResourceInformation(
            $_POST,
            (bool) $showGGMsProperties,
            static fn (string $doi): array => $doiController->lookupPublicDoi($doi),
            (string) $xmlSubmitAddress
        );
    } catch (DomainException | InvalidArgumentException $error) {
        ob_clean();
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $error->getMessage()]);
        return;
    }
    $contactInstitutionEnv = getenv('SHOW_CONTACT_INSTITUTION');
    $allowContactInstitution = $contactInstitutionEnv === false
        ? resolveFeatureToggle($showContactInstitution ?? null, false)
        : filter_var($contactInstitutionEnv, FILTER_VALIDATE_BOOLEAN);
    $submissionContact = resolveSubmittedContact($_POST, $allowContactInstitution);
    if ($submissionContact === null) {
        ob_clean();
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'At least one complete contact person is required.']);
        return;
    }
    // validate the data URL if provided
    $dataUrl = isset($_POST['dataUrl']) ? trim((string) filter_var($_POST['dataUrl'], FILTER_SANITIZE_URL)) : '';
    if ($dataUrl !== '') {
        if (!preg_match('~^(?:f|ht)tps?://~i', $dataUrl)) {
            $dataUrl = 'https://' . $dataUrl;
        }
        if (!filter_var($dataUrl, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Invalid data URL provided');
        }
    }
    // generate settings object that will be re-used by the functions below
    $settings = resolveFileGenerationSettings($_POST, [
        'showGGMsProperties' => (bool) $showGGMsProperties,
        'existingGfzDoi' => !empty($_POST['existingGfzDoi']),
        'simulateEmail' => resolveFeatureToggle($SIMULATE_EMAIL ?? null, false),
        'xmlSubmitAddress' => $xmlSubmitAddress,
        'icgemSubmitAddress' => $icgemSubmitAddress,
        'sendResearcherConfirmationEmail' => $sendResearcherConfirmationEmail ?? true,
        'icgemDatabaseUrl' => (string) ($icgemDatabaseUrl ?? ''),
        'urgencyWeeks' => isset($_POST['urgency']) ? intval($_POST['urgency']) : null,
        'dataUrl' => $dataUrl,
        'hasDataDescription' => isset($_FILES['dataDescription']) && $_FILES['dataDescription']['error'] === UPLOAD_ERR_OK,
    ]);
    // step 1: save to the database
    try {
        $resource_id = saveALL($_POST, submission: true);
    } catch (LicenseValidationException $error) {
        ob_clean();
        http_response_code($error->httpStatus);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $error->getMessage(), 'field' => 'Rights']);
        return;
    } catch (Throwable $e) {
        error_log('send_xml_file.php: Save operation failed: ' . $e->getMessage());
        ob_clean();
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'message' => 'Save operation failed: ' . $e->getMessage(),
        ]);
        return;
    }
    // step 2: generate an XML file for the saved resource
    $generated = generateFile((int) $resource_id, $_POST, $settings);
    // step 3: send the generated XML file to the designated submission address
    $submissionMail = generateEmailText($generated, $settings, $submissionContact);
    sendElmoMail($generated, $submissionMail, $settings['xmlSubmitAddress'], $settings);

    // ICGEM-only track: generate and save the file in ICGEM schema to the ICGEM email
    if ($settings['showGGMsProperties']) {
        $generatedICGEM = generateICGEMFile((int) $resource_id, $_POST, $settings);
        sendElmoMail($generatedICGEM, generateICGEMText($generatedICGEM, $settings), $settings['icgemSubmitAddress'], $settings);
        $generated['researcherConfirmationData'] = $generatedICGEM['researcherConfirmationData'];
    }
    
    // step 4: researcher confirmations
    // SEND_RESEARCHER_CONFIRMATION_EMAIL is applied inside sendResearcherConfirmationEmails()
    // and only when showGGMsProperties is true.
    $researcherWarnings = [];
    $researcherSendResult = ['sent' => 0, 'failed' => [], 'skipped' => false];
    try {
        $researcherSendResult = sendResearcherConfirmationEmails(
            $generated['researcherConfirmationData'] ?? [],
            $settings
        );
        if (empty($researcherSendResult['skipped'])) {
            foreach ($researcherSendResult['failed'] as $failedContact) {
                $warningMessage = 'WARNING: The data is sent to curators, but confirmation email to '
                    . $failedContact['fullName'] . ' <' . $failedContact['email'] . '> failed: '
                    . $failedContact['error'];
                error_log($warningMessage);
                $researcherWarnings[] = $warningMessage;
            }
        }
    } catch (Throwable $e) {
        $warningMessage = 'WARNING: The data is sent to curators, but researcher confirmation emails failed: '
            . $e->getMessage();
        error_log($warningMessage);
        $researcherWarnings[] = $warningMessage;
    }

    // step 5: prepare the success message for the frontend
    if (!empty($researcherSendResult['skipped'])) {
        $successMessage = 'Backend reports: XML submission sent to curators successfully. '
            . 'Researcher confirmation emails were not sent.';
    } elseif (empty($researcherWarnings)) {
        $successMessage = 'Backend reports: XML submission and confirmation emails sent successfully.';
    } else {
        $successMessage = 'Backend reports: XML submission sent to curators successfully. '
            . 'Some researcher confirmation emails could not be sent.';
    }

    ob_clean();
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'message' => $successMessage,
        'resource_id' => $resource_id,
        'simulated' => (bool) $settings['simulateEmail'],
        'researcher_warnings' => $researcherWarnings,
    ]);
// catching error for the whole process
} catch (Throwable $e) {
    error_log('send_xml_file.php: ' . $e->getMessage());

    ob_clean();
    http_response_code(500);
    header('Content-Type: application/json');

    if ($resource_id !== null) {
        error_log(
            "FAILED XML SUBMISSION - ACTION REQUIRED\n"
            . "Resource ID: {$resource_id}\n"
            . 'Error: ' . $e->getMessage()
        );
        $curatorAddress = !empty($settings['showGGMsProperties']) ? $icgemSubmitAddress : $xmlSubmitAddress;
        echo json_encode([
            'success' => false,
            'message' => "Sorry, we encountered an error when sending the email:\n\n"
                . $e->getMessage()
                . "\n\nYour data has been saved in our system with Resource ID: {$resource_id}\n\n"
                . 'Please contact the data curation team at '
                . $curatorAddress
                . '. In your Email, make sure to reference this Resource ID.\n\n'
                . "Thank you for your understanding.\nELMO team",
            'resource_id' => $resource_id,
        ]);
        return;
    }

    echo json_encode([
        'success' => false,
        'message' => 'Unexpected submission error: ' . $e->getMessage(),
        'resource_id' => $resource_id,
    ]);
}

ob_end_flush();
