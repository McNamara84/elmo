import { resolvePendingAffiliations, validateAffiliationEditors } from './services/affiliationActionService.js';
import { fetchAndStoreCsrfToken } from './services/csrfTokenService.js';
import { synchronizeAuthorsPayload } from './services/authorPayloadService.js';
import { synchronizeContributorsPayload } from './services/contributorPayloadService.js';
import { hasCompleteContact } from './contactRequirement.js';
import { synchronizeRelatedWorksPayload } from './services/relatedWorkPayloadService.js';
import { synchronizeResourceInformationPayload } from './services/resourceInformationPayloadService.js';
import { synchronizeTagifyInputs } from './thesauriHelpers.js';
import { validateResourceVersion } from './validation/resourceVersionValidation.js';

/**
 * Validates that the embargo date is not before the creation date.
 * @returns {boolean} True if the dates are valid, false otherwise.
 */

function validateEmbargoDate() {
    const dateCreatedInput = document.getElementById('input-date-created');
    const dateEmbargoInput = document.getElementById('input-date-embargo');
    const embargoInvalidFeedback = document.querySelector('.embargo-invalid');

    if (!dateEmbargoInput || !dateEmbargoInput.value) {
        resetFieldState(dateEmbargoInput, embargoInvalidFeedback);
        return true;
    }

    if (!dateCreatedInput || !dateCreatedInput.value) {
        setValidState(dateEmbargoInput, embargoInvalidFeedback);
        return true;
    }

    const dateCreated = new Date(dateCreatedInput.value);
    const dateEmbargo = new Date(dateEmbargoInput.value);

    if (dateCreated > dateEmbargo) {
        setInvalidState(dateEmbargoInput, embargoInvalidFeedback, translations.dates.embargoDateError);
        return false;
    } else {
        setValidState(dateEmbargoInput, embargoInvalidFeedback);
        return true;
    }
}

/**
 * Converts a time string (HH:MM or HH:MM:SS) to seconds for robust ordering checks.
 * @param {string} timeValue - Time value from an input[type="time"] field.
 * @returns {number|null} Seconds since midnight, or null if value is empty/invalid.
 */
function parseTimeToSeconds(timeValue) {
    if (!timeValue) {
        return null;
    }

    const parts = timeValue.split(':');
    if (parts.length < 2 || parts.length > 3) {
        return null;
    }

    const [hours, minutes, seconds = '0'] = parts;
    const h = Number(hours);
    const m = Number(minutes);
    const s = Number(seconds);

    if ([h, m, s].some(Number.isNaN)) {
        return null;
    }

    return (h * 3600) + (m * 60) + s;
}

/**
 * Validates date and time order in the temporal coverage section.
 * @param {HTMLElement} row - The row containing the start and end dates.
 * @returns {boolean} True if date/time values are valid, false otherwise.
 */
function validateTemporalCoverage(row) {
    if (!row) {
        return true;
    }

    const dateStartInput = row.querySelector('[id*="input-stc-datestart"]');
    const dateEndInput = row.querySelector('[id*="input-stc-dateend"]');
    const timeStartInput = row.querySelector('[id*="input-stc-timestart"]');
    const timeEndInput = row.querySelector('[id*="input-stc-timeend"]');
    const dateTimeInvalidFeedback =
        dateEndInput?.closest('.input-group')?.querySelector('.invalid-feedback') ||
        row.querySelector('.invalid-feedback[data-translate="coverage.dateTimeInvalid"]');

    if (!dateStartInput || !dateEndInput || !dateTimeInvalidFeedback) {
        return true;
    }

    if (!dateStartInput.value || !dateEndInput.value) {
        setValidState(dateEndInput, dateTimeInvalidFeedback);
        return true;
    }

    const dateStart = new Date(dateStartInput.value);
    const dateEnd = new Date(dateEndInput.value);

    if (dateStart > dateEnd) {
        setInvalidState(dateEndInput, dateTimeInvalidFeedback, translations.coverage.endDateError);
        return false;
    }

    if (dateStartInput.value === dateEndInput.value && timeStartInput && timeEndInput) {
        const startSeconds = parseTimeToSeconds(timeStartInput.value);
        const endSeconds = parseTimeToSeconds(timeEndInput.value);

        if (startSeconds !== null && endSeconds !== null && endSeconds < startSeconds) {
            setInvalidState(dateEndInput, dateTimeInvalidFeedback, translations.coverage.endTimeError);
            return false;
        }
    }

    setValidState(dateEndInput, dateTimeInvalidFeedback);
    return true;
}

/**
 * Validates all STC rows to ensure submit is blocked even without prior change events.
 * @returns {boolean} True if all rows are valid.
 */
function validateAllTemporalCoverageRows() {
    const rows = document.querySelectorAll('#group-stc [tsc-row]');
    let isValid = true;

    rows.forEach((row) => {
        if (!validateTemporalCoverage(row)) {
            isValid = false;
        }
    });

    return isValid;
}

function setInvalidState(input, feedback, message) {
    input.classList.remove('is-valid');
    input.classList.add('is-invalid');
    input.setCustomValidity(message);
    feedback.textContent = message;
}

function setValidState(input, feedback) {
    input.classList.remove('is-invalid');
    input.classList.add('is-valid');
    input.setCustomValidity("");
    feedback.textContent = "";
}

function resetFieldState(input, feedback) {
    input.classList.remove('is-valid', 'is-invalid');
    input.setCustomValidity("");
    feedback.textContent = "";
}

// Event listeners for immediate validation
const dateCreatedInput = document.getElementById('input-date-created');
const dateEmbargoInput = document.getElementById('input-date-embargo');
const groupStc = document.getElementById('group-stc');

// Nur Event Listener hinzufügen, wenn die Elemente existieren
if (dateCreatedInput) {
    dateCreatedInput.addEventListener('change', validateEmbargoDate);
}

if (dateEmbargoInput) {
    dateEmbargoInput.addEventListener('change', validateEmbargoDate);
}

// Event listener for temporal coverage validation
if (groupStc) {
    groupStc.addEventListener('change', function(event) {
        if (
            event.target &&
            (
                event.target.id.includes('input-stc-datestart') ||
                event.target.id.includes('input-stc-dateend') ||
                event.target.id.includes('input-stc-timestart') ||
                event.target.id.includes('input-stc-timeend')
            )
        ) {
            const row = event.target.closest('[tsc-row]');
            validateTemporalCoverage(row);
        }
    });
}


/**
 * Checks whether an Authors payload entry is a complete person contact.
 *
 * @param {Record<string, unknown>|null} author - Authors payload entry.
 * @returns {boolean} True for a selected person contact with family name and email.
 */
/**
 * Validates that the synchronized Authors and Contributors payloads contain a complete contact.
 *
 * Direct calls rebuild the payload through the shared Authors synchronization
 * service. The optional payload is used by the `authorsPayload:updated` event,
 * whose detail already contains the freshly synchronized value. Missing or
 * malformed payload infrastructure is a validation failure and never falls
 * back to legacy checkboxes.
 *
 * @param {Array<Record<string, unknown>>|null} [synchronizedPayload=null]
 *        Payload supplied by an Authors update event, or null to synchronize now.
 * @returns {boolean} True when the payload contains a complete person contact.
 */
let validatingContactPerson = false;
function validateContactPerson(synchronizedPayload = null) {
    if (validatingContactPerson) {
        return false;
    }
    validatingContactPerson = true;
    try {
        return validateContactPersonPayload(synchronizedPayload);
    } finally {
        validatingContactPerson = false;
    }
}

function validateContactPersonPayload(synchronizedPayload = null) {
    var authorsPayload = Array.isArray(synchronizedPayload) ? synchronizedPayload : null;

    if (!Array.isArray(authorsPayload)) {
        try {
            authorsPayload = synchronizeAuthorsPayload(document);
        } catch (error) {
            console.error('Could not synchronize Authors payload for contact validation:', error);
        }
    }

    let contributorsPayload = [];
    try {
        const input = document.querySelector('input[name="contributorsPayload"]');
        if (input) {
            contributorsPayload = window.contributorStack?.collectPayload?.() ?? JSON.parse(input.value);
            if (!Array.isArray(contributorsPayload)) throw new Error('Malformed Contributors payload');
        }
    } catch (error) {
        console.error('Could not read Contributors payload for contact validation:', error);
        contributorsPayload = null;
    }
    const isValid = Array.isArray(authorsPayload) && Array.isArray(contributorsPayload) &&
        hasCompleteContact(authorsPayload, contributorsPayload,
            window.ELMO_FEATURES?.showContactInstitution === true);

    $('#contact-person-error').remove();
    $('input[name="contacts[]"]').prop('required', false);
    if (!isValid) {
        const target = $('#formgroup-contributors').length ? $('#formgroup-contributors') : $('#group-author');
        target.append('<div id="contact-person-error" class="text-danger mt-2" role="alert" data-translate="contactPersons.contactPersonError"></div>');
        applyTranslations();
    }
    return isValid;
}

/**
 * @description Handles submission functionality for dataset metadata
 * @requires bootstrap
 * @requires jquery
 */

class SubmitHandler {
    /**
     * Initialize submit handler
     * @param {string} formId - ID of the main form
     * @param {string} submitModalId - ID of the submit modal
     * @param {string} notificationModalId - ID of the notification modal
     * @param {import('./services/autosaveService.js').default|null} [autosaveService=null] - Autosave coordination service.
     */
    constructor(formId, submitModalId, notificationModalId, autosaveService = null) {
        this.$form = $(`#${formId}`);
        this.modals = {
            submit: new bootstrap.Modal($(`#${submitModalId}`)[0]),
            notification: new bootstrap.Modal($(`#${notificationModalId}`)[0]),
            validationFailed: document.getElementById('modal-validation-failed')
                ? new bootstrap.Modal($('#modal-validation-failed')[0])
                : null
        };

        // File input is absent in ELMO-GEM (no data-description template upload).
        this.$fileInput = $('#input-submit-datadescription');
        this.$removeFileBtn = $('#remove-file-btn');
        this.$selectedFileName = $('#selected-file-name');
        this.autosaveService = autosaveService;

        // Security field references
        this.$mainHoneypotField = $('#input-please-fill-in-this-field');
        this.$modalHoneypotField = $('#input-submit-please-fill-in-this-field');

        this.initializeEventListeners();
        if (this.$fileInput.length) {
            this.initializeFileHandlers();
            this.$removeFileBtn.hide();
        }
    }

    /**
     * Initialize event listeners
     */
    initializeEventListeners() {
        $('#input-submit-privacycheck').on('change', () => this.toggleSubmitButton());
        $('#button-submit-submit').on('click', () => this.handleModalSubmit());
        this.$form.on('change', 'input[name="contacts[]"]', () => {
            if ($('#contact-person-error').length || this.$form.hasClass('was-validated')) {
                validateContactPerson();
            }
        });
        this.$form.on('input change', 'input[name="familynames[]"], input[name="cpEmail[]"]', () => {
            if ($('#contact-person-error').length || this.$form.hasClass('was-validated')) {
                validateContactPerson();
            }
        });
        document.addEventListener('authorsPayload:updated', (event) => {
            if ($('#contact-person-error').length || this.$form.hasClass('was-validated')) {
                validateContactPerson(event.detail?.payload);
            }
        });
        document.addEventListener('contributorsPayload:updated', () => {
            if ($('#contact-person-error').length || this.$form.hasClass('was-validated')) {
                validateContactPerson();
            }
        });

        // Reset modal-scoped fields on open
        $('#modal-submit').on('shown.bs.modal', () => {
            this.$modalHoneypotField.val('');
            $('#input-submit-dataurl').select();
        });

        $('#modal-submit').on('hidden.bs.modal', () => {
            this.toggleSubmitButton();
        });

        $('#modal-submit').on('keydown', (e) => {
            // KeyCode 13? (Enter)
            if (e.which === 13 || e.keyCode === 13) {
                // Prevent form submission
                e.preventDefault();

                // If close button is focused, do nothing
                const activeElement = document.activeElement;
                if (activeElement.classList.contains('btn-secondary') ||
                    activeElement.classList.contains('btn-close')) {
                    return;
                }

                this.handleModalSubmit();
            }
        });
    }

    /**
     * Initialize file input handlers
     */
    initializeFileHandlers() {
        // File Input Change Handler
        this.$fileInput.on('change', (e) => {
            const file = e.target.files[0];
            if (file) {
                this.$selectedFileName.text(file.name);
                this.$removeFileBtn.show();
            } else {
                this.clearFileInput();
            }
        });

        // Remove Button Click Handler
        this.$removeFileBtn.on('click', () => {
            this.clearFileInput();
        });
    }

    /**
     * Clear file input and reset related elements
     */
    clearFileInput() {
        if (!this.$fileInput.length) {
            return;
        }

        this.$fileInput.val('');
        this.$selectedFileName.text('');
        this.$removeFileBtn.hide();
    }

    /**
     * Toggle submit button based on privacy checkbox
     */
    toggleSubmitButton() {
        const isChecked = $('#input-submit-privacycheck').is(':checked');
        $('#button-submit-submit').prop('disabled', !isChecked);
    }

    /**
     * Handle submit action
     */
    handleSubmit() {
        window.elmo?.licenses?.render();
        if (!resolvePendingAffiliations(this.$form[0])) return;
        if (this.autosaveService) {
            this.autosaveService.flushPending();
        }
        this.validateVersionForSubmit();
        validateEmbargoDate();
        validateTitleField();
        validateAuthorNameFields();
        const temporalCoverageValid = validateAllTemporalCoverageRows();
        const authorAffiliationsValid = typeof globalThis !== 'undefined'
            && typeof globalThis.validateAuthorAffiliationEditors === 'function'
            ? globalThis.validateAuthorAffiliationEditors()
            : true;
        const affiliationsValid = validateAffiliationEditors(this.$form[0]);
        // Show contact feedback even when another required field is already invalid.
        const contactPersonValid = validateContactPerson();
        const authorsValid = window.validateAuthorsGroup();
        const licensesValid = window.elmo?.licenses?.canSubmit() ?? true;
        if (!this.$form[0].checkValidity() || !licensesValid || !authorsValid || !contactPersonValid || !temporalCoverageValid || !authorAffiliationsValid || !affiliationsValid) {
            this.showFormValidationFailure();
            return;
        }

        const doiValidation = window.resourceInformation?.validateSubmissionDoi?.({ forSubmit: true });
        const showAfterDoiValidation = valid => {
            if (valid) {
                if (!this.validateVersionForSubmit()) {
                    this.showFormValidationFailure();
                    return;
                }
                this.modals.submit.show();
                return;
            }
            this.showNotification('danger', translations.alerts.errorHeading,
                $('#submission-doi-status').text() || translations.alerts.submitError);
            $('#input-resourceinformation-doi').trigger('focus');
        };
        if (doiValidation && typeof doiValidation.then === 'function') {
            doiValidation.then(showAfterDoiValidation).catch(() => showAfterDoiValidation(false));
        } else {
            showAfterDoiValidation(doiValidation !== false);
        }
    }

    /**
     * Normalize the visible version before validation and payload collection.
     * @returns {boolean} Whether the optional version satisfies its HTML constraints.
     */
    validateVersionForSubmit() {
        const input = this.$form[0].querySelector('#input-resourceinformation-version');
        const previousValue = input?.value;
        const valid = validateResourceVersion(input, { trim: true });
        if (input && input.value !== previousValue) window.resourceInformation?.sync?.();
        return valid;
    }

    /**
     * Reveal invalid fields after closing any open submission dialog.
     * @returns {void}
     */
    showFormValidationFailure() {
        const $submitModal = $('#modal-submit');
        if ($submitModal.hasClass('show')) {
            $submitModal.one('hidden.bs.modal', () => {
                $submitModal.off('shown.bs.modal.versionValidation');
                this.showFormValidationFailure();
            });
            // Bootstrap ignores hide() during the opening animation.
            $submitModal.one('shown.bs.modal.versionValidation', () => this.modals.submit.hide());
            this.modals.submit.hide();
            return;
        }
        this.$form.addClass('was-validated');
        const $firstInvalid = this.$form.find(':invalid').first();
        if ($firstInvalid.length && $firstInvalid[0]) {
            $firstInvalid[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
            $firstInvalid.focus();
        }
        this.showValidationFailedModal();
    }

    /**
     * Show the validation-failed modal with dynamic email address.
     * Replaces the {email} placeholder in the save-hint paragraph with
     * the configured xmlSubmitAddress from ELMO_FEATURES.
     */
    showValidationFailedModal() {
        const email = window.ELMO_FEATURES?.xmlSubmitAddress || '';
        const saveHintEl = document.getElementById('modal-validation-failed-save-hint');
        if (saveHintEl && email) {
            const template = translations.modals?.validationFailed?.saveHint || '';
            saveHintEl.innerHTML = template.replace(/\{email\}/g, this.escapeHtml(email));
        }
        if (this.modals.validationFailed) {
            this.modals.validationFailed.show();
        }
    }

    /**
     * Submits the validated form using freshly generated Authors and enabled
     * Related Works payloads from their live stacks.
     *
     * Payload synchronization failures abort submission, display the standard
     * submit error, and prevent stale legacy fields from reaching the backend.
     *
     * @returns {Promise<void>} Promise resolved after handing data to the AJAX submission.
     */
    async handleModalSubmit() {
        if (!resolvePendingAffiliations(this.$form[0]) || !validateAffiliationEditors(this.$form[0])) return;
        if (this.autosaveService) {
            await this.autosaveService.flushPending();
        }

        // Input can change while autosave flushes, so repeat the guard before sending metadata.
        if (!resolvePendingAffiliations(this.$form[0]) || !validateAffiliationEditors(this.$form[0])) return;
        if (!this.validateVersionForSubmit()) {
            this.showFormValidationFailure();
            return;
        }
        let authorsPayload;
        let contributorsPayload = null;
        let relatedWorksPayload = null;
        let csrfToken;
        try {
            authorsPayload = synchronizeAuthorsPayload(this.$form[0]);
            synchronizeResourceInformationPayload(this.$form[0]);
            contributorsPayload = synchronizeContributorsPayload(this.$form[0]);
            const hasRelatedWorks = this.$form[0].querySelector(
                'input[name="relatedWorksPayload"], [data-related-work-stack], #group-relatedwork'
            );
            if (hasRelatedWorks) {
                relatedWorksPayload = synchronizeRelatedWorksPayload(this.$form[0]);
            }
            csrfToken = await fetchAndStoreCsrfToken('form');
            if (!this.validateVersionForSubmit()) {
                this.showFormValidationFailure();
                return;
            }
            // Token loading can outlast an edit; serialize the latest visible version.
            synchronizeResourceInformationPayload(this.$form[0]);
        } catch (error) {
            console.error('Could not synchronize structured form payloads for submission:', error);
            this.showNotification(
                'danger',
                translations.alerts.errorHeading,
                translations.alerts.submitError
            );
            return;
        }

        synchronizeTagifyInputs(this.$form[0]);
        window.elmo?.licenses?.syncPayload();
        const submitData = new FormData(this.$form[0]);
        const authorsPayloadInput = this.$form[0].querySelector('input[name="authorsPayload"]');
        if (authorsPayloadInput) {
            submitData.set('authorsPayload', authorsPayloadInput.value);
        }
        submitData.set('authorsPayload', JSON.stringify(authorsPayload));
        if (Array.isArray(contributorsPayload)) {
            submitData.set('contributorsPayload', JSON.stringify(contributorsPayload));
        }
        if (Array.isArray(relatedWorksPayload)) {
            submitData.set('relatedWorksPayload', JSON.stringify(relatedWorksPayload));
        }

        if (csrfToken) {
            submitData.set('csrf-token', csrfToken.toString());
        }

        // Backend validates one honeypot field — send whichever trap was filled.
        const mainHoneypot = (this.$mainHoneypotField.val() || '').toString().trim();
        let modalHoneypot = '';
        if (this.$modalHoneypotField && this.$modalHoneypotField.length > 0) {
            const element = this.$modalHoneypotField[0];
            if (element && element.value) {
                modalHoneypot = String(element.value).trim();
            }
        }
        const honeypotField = this.$mainHoneypotField[0] || this.$modalHoneypotField[0];
        if (honeypotField?.name) {
            submitData.set(honeypotField.name, mainHoneypot || modalHoneypot);
        }

        submitData.append('urgency', $('#input-submit-urgency').val());
        submitData.append('dataUrl', $('#input-submit-dataurl').val());
        submitData.append('action', 'submit');

        const dataDescriptionInput = $('#input-submit-datadescription')[0];
        const dataDescriptionFile = dataDescriptionInput?.files?.[0];
        if (dataDescriptionFile) {
            submitData.append('dataDescription', dataDescriptionFile);
        }

        this.modals.submit.hide();
        this.submitViaAjax(submitData);
    }

    /**
     * Submit form data via AJAX
     * @param {FormData} formData - Form data to submit
     */
    submitViaAjax(formData) {
        $.ajax({
            url: 'endpoints/send_xml_file.php',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: (response) => {
                let parsedResponse;
                try {
                    parsedResponse = typeof response === 'object' ? response : JSON.parse(response);
                } catch (e) {
                    console.error('Invalid JSON response:', response);
                    this.showNotification('danger',
                        translations.alerts.errorHeading,
                        translations.alerts.submitError);
                    return;
                }

                if (parsedResponse.success) {
                    this.showNotification('success',
                        translations.alerts.successHeading,
                        translations.alerts.successMessage);

                    /* COMMENTED OUT in hotfix/hide-data-upload
                    // Append primary data upload hint if URL is configured
                    const uploadUrl = window.ELMO_FEATURES?.dataUploadUrl;
                    if (uploadUrl) {
                        const mainTitle = $('#input-resourceinformation-title').val() || '';
                        const hint = this.buildDataUploadHint(uploadUrl, mainTitle);
                        $('#modal-notification-body').append(hint);
                        $('#modal-notification .modal-dialog').addClass('modal-lg');
                    }
                    */
                    if (this.autosaveService) {
                        this.autosaveService.clearDraft();
                    }
                    this.clearFileInput(); // Clear file input after successful submission
                } else {
                    const errorMessage = parsedResponse.message || translations.alerts.submitError;
                    const debugInfo = parsedResponse.debug || parsedResponse.error;
                    this.showNotification('danger',
                        translations.alerts.errorHeading,
                        errorMessage);
                    if (debugInfo) {
                        console.error('Error details:', debugInfo);
                    }
                }
            },
            error: (xhr, textStatus, errorThrown) => {
                this.handleAjaxError(xhr, textStatus, errorThrown);
            }
        });
    }

    /**
     * Handle AJAX errors
     * @param {XMLHttpRequest} xhr - XHR object
     * @param {string} error - Error message
     */
    handleAjaxError(xhr, textStatus, errorThrown) {
        let errorMessage = translations.alerts.submitError;
        const contentType = xhr.getResponseHeader('Content-Type') || '';

        if (contentType.includes('application/json')) {
            try {
                const response = JSON.parse(xhr.responseText);
                if (response.field === 'Rights') window.elmo?.licenses?.load();
                errorMessage = response.message || errorMessage;
                if (response.debug) {
                    console.error('Error details:', response.debug);
                }
            } catch (e) {
                console.error('Invalid JSON response:', xhr.responseText);
            }
        } else {
            console.error('Unexpected response:', xhr.responseText);
        }

        this.showNotification('danger',
            translations.alerts.errorHeading,
            errorMessage || translations.alerts.submitError);
    }

    /**
     * Show notification modal
     * @param {string} type - Message type ('success', 'danger', 'info')
     * @param {string} title - Modal title
     * @param {string} message - Notification message
     * @param {Object} options - Additional options
     * @param {boolean} [options.autoClose=true] - Auto-close notification
     * @param {number} [options.autoCloseDelay=3000] - Auto-close delay in milliseconds
     */
    showNotification(type, title, message, options = {}) {
        const {
            autoClose = type !== 'success' && type !== 'danger',
            autoCloseDelay = 3000
        } = options;
        $('#modal-notification-label').text(title);
        
        // Get icon for notification type
        const icon = this.getNotificationIcon(type);
        
        // Format message for display
        const formattedMessage = this.formatMessage(message);
        
        $('#modal-notification-body').html(`
            <div class="alert alert-${type} mb-0 d-flex">
                <div class="notification-icon-container me-3">
                    <span class="notification-icon notification-icon-${type}">
                        ${icon}
                    </span>
                </div>
                <div class="notification-message-container mb-0">
                    ${formattedMessage}
                </div>
            </div>
        `);

        this.modals.notification.show();
        // Auto-close only for non-critical notifications
        if (autoClose) {
            setTimeout(() => this.modals.notification.hide(), autoCloseDelay);
        }
    }

    /**
     * Get icon for notification type
     * @param {string} type - Notification type
     * @returns {string} Icon character
     * @private
     */
    getNotificationIcon(type) {
        const icons = {
            'success': '✓',
            'danger': '✕',
            'info': 'ℹ'
        };
        return icons[type] || icons.info;
    }
    /** 
     * Escape HTML special characters in a string
     * @param {string} text - Raw text
     * @returns {string} Escaped text safe for HTML insertion
     * @private
     */
    escapeHtml(text) {
        return String(text).replace(/[&<>"']/g, function (ch) {
            switch (ch) {
                case '&': return '&amp;';
                case '<': return '&lt;';
                case '>': return '&gt;';
                case '"': return '&quot;';
                case "'": return '&#39;';
                default: return ch;
            }
        });
    }
    /**
     * Build HTML for the primary data upload hint shown after successful submit.
     * @param {string} uploadUrl - The Nextcloud upload URL
     * @param {string} mainTitle - The main title from the form
     * @returns {string} HTML string for the hint block
     */
    buildDataUploadHint(uploadUrl, mainTitle) {
        const escapedTitle = this.escapeHtml(mainTitle);
        const titleHint = escapedTitle
            ? `<p class="mb-1"><strong>${translations.alerts.dataUploadFileNameHint}</strong></p>
               <p class="mb-0 font-monospace bg-body-tertiary rounded px-2 py-1">${escapedTitle}</p>`
            : '';

        return `
            <div class="alert alert-warning mt-3 mb-0">
                <h6 class="alert-heading fw-bold">
                    <i class="bi bi-cloud-arrow-up-fill me-2"></i>${translations.alerts.dataUploadTitle}
                </h6>
                <p>${translations.alerts.dataUploadMessage}</p>
                <p class="mb-2">
                    <a href="${this.escapeHtml(uploadUrl)}" target="_blank" rel="noopener noreferrer"
                       class="btn btn-warning btn-sm fw-bold">
                        <i class="bi bi-box-arrow-up-right me-1"></i>${translations.alerts.dataUploadLinkText}
                    </a>
                </p>
                ${titleHint}
            </div>
        `;
    }
    /**
     * Format message for display (scrubs risky tags, escapes, and converts newlines)
     * @param {string} message - Raw message
     * @returns {string} Formatted HTML message
     * @private
     */
    formatMessage(message) {
        const raw = message == null ? '' : String(message);
        
        // Parse the message as HTML to safely remove dangerous elements
        const parser = new DOMParser();
        const doc = parser.parseFromString(raw, 'text/html');
        
        // Remove dangerous elements
        const dangerousElements = doc.querySelectorAll('script, img');
        dangerousElements.forEach(el => el.remove());
        
        // Get the cleaned HTML content
        const scrubbed = doc.body.innerHTML;
        
        // Escape HTML special characters
        const escaped = this.escapeHtml(scrubbed);
        
        // Convert newlines to paragraphs and line breaks
        const paragraphs = escaped.split(/\n{2,}/).map(part => part.replace(/\n/g, '<br>'));
        return paragraphs.length ? `<p>${paragraphs.join('</p><p>')}</p>` : '';
    }
}
    

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {
    SubmitHandler,
    validateEmbargoDate,
    validateTemporalCoverage,
        validateAllTemporalCoverageRows,
    validateContactPerson,
    default: SubmitHandler
  };
}

export { SubmitHandler, validateEmbargoDate, validateTemporalCoverage, validateAllTemporalCoverageRows, validateContactPerson };
export default SubmitHandler;
