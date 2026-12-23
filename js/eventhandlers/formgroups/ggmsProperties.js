import { parseGfcFiles, extractSections, parseRecords, extractRelatedWorkIdentifiers, relatedWorkIdentifierKey } from '../../fileUpload.js';

const GFC_UPLOAD_ERROR = 'Please upload a file or paste the header text into the free text field.';

function translateWithFallback(key, fallback) {
    const translate = (window.elmo && typeof window.elmo.translate === 'function')
        ? window.elmo.translate
        : null;
    return (translate && translate(key)) || fallback;
}
/**
 * @fileOverview This script handles the conditional visibility of reference system fields
 * in the GGMs Technical form group based on mathematical representation selection.
 */

/**
 * @description Calculate and update the radius value from mantissa and exponent
 * 
 * @module ggmstechnical
 */

/**
 * @description Update the label of the second variable value field based on selection
 * 
 * @module ggmstechnical
 */
function updateSecondVariableLabel() {
    const selectedVariable = $('#input-second-variable').val();
    const valueLabel = $('label[for="input-second-variable-value"] span:first-child');
    
    if (!valueLabel.length) return; // Exit if label not found
    
    let labelText = 'Value';
    
    switch (selectedVariable) {
        case 'axis_b':
            labelText = 'Axis b value';
            break;
        case 'flattening':
            labelText = 'Flattening value';
            break;
        case 'reciprocal_flattening':
            labelText = 'Reciprocal flattening value';
            break;
    }
    
    valueLabel.text(labelText);
}

/**
 * @description Handle visibility of error handling approach field based on errors selection
 * 
 * @module ggmstechnical
 */
function updateErrorHandlingVisibility() {
    const errorsValue = $('#input-errors').val();
    const errorHandlingField = $('#input-error-handling-approach').closest('.col-12');
    const errorsField = $('#input-errors').closest('.col-12');
    const errorHandlingInput = $('#input-error-handling-approach');
    
    if (errorsValue === 'calibrated') {
        // Show error handling field and adjust widths
        errorHandlingField.show().attr('aria-hidden', 'false');
        errorHandlingInput.attr("required", "");
        errorHandlingInput.attr("pattern", ".*\\S.*"); // disallow only spaces input
        // Adjust errors field to take less space when error handling is visible
        errorsField.removeClass('col-lg-6').addClass('col-lg-2');
    } else {
        // Hide error handling field and adjust widths
        errorHandlingField.hide().attr('aria-hidden', 'true');
        errorHandlingInput.removeAttr('required');
        errorHandlingInput.removeAttr('pattern');
        // Expand errors field to take more space when error handling is hidden
        errorsField.removeClass('col-lg-2').addClass('col-lg-6');
        // Clear the error handling field value when hidden
        errorHandlingInput.val('').removeClass('is-valid is-invalid');
    }
}

/**
 * @description Handle visibility of spherical vs ellipsoidal reference system fields
 * based on mathematical representation selection
 * 
 * @module ggmstechnical
 */
function updateReferenceSystemVisibility() {
    const mathRepresentation = $('#input-mathematical-representation').val();
    const sphericalFields = $('.visibility-spherical');
    const ellipsoidalFields = $('.visibility-ellipsoidal');
    
    // Hide all fields initially
    sphericalFields.hide().attr('aria-hidden', 'true');
    ellipsoidalFields.hide().attr('aria-hidden', 'true');
    
    // Remove required attributes from conditional fields
    $('#input-radius').removeAttr('required');
    $('#input-semimajor-axis').removeAttr('required');
    $('#input-second-variable').removeAttr('required');
    $('#input-second-variable-value').removeAttr('required');
    
    // Clear validation states
    sphericalFields.find('input, select').removeClass('is-invalid is-valid');
    ellipsoidalFields.find('input, select').removeClass('is-invalid is-valid');
    
    // Determine which fields to show
    let showSpherical = false;
    let showEllipsoidal = false;
    
    if (!mathRepresentation || mathRepresentation.trim() === '') {
        // Default: show spherical (radius) when no math representation is selected
        showSpherical = true;
    } else if (mathRepresentation.toLowerCase() === 'spherical harmonics') {
        showSpherical = true;
    } else if (mathRepresentation.toLowerCase() === 'ellipsoidal harmonics') {
        showEllipsoidal = true;
    } else {
        // For any other mathematical representation, default to spherical
        showSpherical = true;
    }
    
    // Show appropriate fields and set requirements
    if (showSpherical) {
        sphericalFields.show().attr('aria-hidden', 'false');
        $('#input-radius').attr('required', 'required');
    } else if (showEllipsoidal) {
        ellipsoidalFields.show().attr('aria-hidden', 'false');
        $('#input-semimajor-axis').attr('required', 'required');
        $('#input-second-variable').attr('required', 'required');
        $('#input-second-variable-value').attr('required', 'required');
    }
}


// FUNCTIONALITY FOR AUTO POPULATING this form group from a file or text

/** @param {File} file @returns {Promise<Object>} Parsed GFC header key/value map */
async function getHeaderFromFile(file) {
    try {
        const parsedData = await parseGfcFiles(file);
        return parsedData.header;
    } catch (error) {
        console.error("Error parsing GFC file:", error);
        throw error;
    }
}

/** @param {string} text @returns {Promise<Object>} Parsed GFC header key/value map */
async function getHeaderFromText(text) {
    try {
        const lines = text.split(/\r?\n/);
        const { headerLines } = extractSections(lines);
        return parseRecords(headerLines);
    } catch (error) {
        console.error("Error parsing GFC text:", error);
        throw error;
    }
}

/**
 * @param {Object} header
 * @returns {string}
 */
function headerAsText(header) {
    return Object.entries(header || {})
        .map(([key, value]) => `${key} ${value ?? ''}`)
        .join('\n');
}

/**
 * Merges a model file with pasted header text.
 * Text keys overwrite file keys. The returned source text is the comment
 * block plus the header, which is where citation DOIs and URLs are written.
 * @param {File|null|undefined} file
 * @param {string} text
 * @returns {Promise<{header: Object, sourceText: string}>}
 */
async function collectModelFileSource(file, text) {
    let header = {};
    const parts = [];

    if (file) {
        const parsed = await parseGfcFiles(file);
        header = parsed.header || {};
        if (parsed.commentSection) {
            parts.push(parsed.commentSection);
        }
    }

    if (text) {
        const lines = text.split(/\r?\n/);
        const { headerLines, commentLines } = extractSections(lines);
        header = { ...header, ...parseRecords(headerLines) };
        parts.push(commentLines.join(''));
        parts.push(headerLines.join('\n'));
    }

    parts.push(headerAsText(header));
    return {
        header,
        sourceText: parts.filter(Boolean).join('\n'),
    };
}

/**
 * Merges headers from file and pasted text. Text keys overwrite file keys.
 * @param {File|null|undefined} file
 * @param {string} text
 * @returns {Promise<Object>}
 */
async function mergeGfcHeaders(file, text) {
    const { header } = await collectModelFileSource(file, text);
    return header;
}

/**
 * @param {Object} dict
 * @param {...string} keys
 * @returns {string}
 */
function headerValue(dict, ...keys) {
    const wanted = new Set(keys.map((key) => key.toLowerCase()));
    const match = Object.entries(dict || {}).find(([key]) => wanted.has(String(key).toLowerCase()));
    return match ? String(match[1] ?? '').trim() : '';
}

/**
 * Resolves once related-work cards and their dropdowns can accept new rows.
 * @returns {Promise<void>}
 */
async function awaitRelatedWorksReady() {
    const pending = [];
    if (window.relatedWorksReady && typeof window.relatedWorksReady.then === 'function') {
        pending.push(window.relatedWorksReady);
    }
    const dropdownsReady = window.elmo && window.elmo.dropdownsReady;
    if (dropdownsReady && typeof dropdownsReady.then === 'function') {
        pending.push(dropdownsReady);
    }
    if (pending.length) {
        await Promise.all(pending);
    }
}

/**
 * DOI keys already shown in the resource DOI fields.
 * A header DOI that matches either field is the resource's own DOI, not a related work.
 * @returns {Set<string>}
 */
function formDoiKeys() {
    const keys = new Set();
    ['#input-resourceinformation-source-doi', '#input-resourceinformation-doi'].forEach((selector) => {
        const value = String($(selector).val() || '').trim();
        const key = relatedWorkIdentifierKey(value, 'DOI');
        if (key.startsWith('doi:')) {
            keys.add(key);
        }
    });
    return keys;
}

/**
 * Adds citation DOIs and URLs that are not already listed.
 * New rows keep the relation blank so the provider can choose it.
 * A DOI already entered in the source DOI or submission DOI field is skipped.
 * @param {string} sourceText
 * @returns {Promise<void>}
 */
async function appendExtractedRelatedWorks(sourceText) {
    const extracted = extractRelatedWorkIdentifiers(sourceText);
    if (!extracted.length) {
        return;
    }

    try {
        await awaitRelatedWorksReady();
    } catch (error) {
        console.error('Related works were not ready:', error);
    }

    const stack = window.relatedWorkStack;
    if (!stack || typeof stack.addRelatedWork !== 'function') {
        return;
    }

    const existing = typeof stack.collectPayload === 'function' ? stack.collectPayload() : [];
    const seen = new Set(
        existing
            .map((entry) => relatedWorkIdentifierKey(entry && entry.identifier, entry && entry.identifierType))
            .filter(Boolean)
    );

    const ownDois = formDoiKeys();
    extracted.forEach((entry) => {
        const key = relatedWorkIdentifierKey(entry.identifier, entry.identifierType);
        if (!key || seen.has(key) || (entry.identifierType === 'DOI' && ownDois.has(key))) {
            return;
        }
        seen.add(key);
        stack.addRelatedWork({
            identifier: entry.identifier,
            identifierType: entry.identifierType,
            relation: '',
            relationId: '',
        }, { focus: false });
    });
}

function showGfcUploadStatusError() {
    const message = translateWithFallback('modals.gfcUpload.errorNoInput', GFC_UPLOAD_ERROR);
    $('#ggms-gfc-upload-status').removeClass('d-none').addClass('alert alert-danger').text(message);
}

function clearGfcUploadStatus() {
    $('#ggms-gfc-upload-status').addClass('d-none').removeClass('alert alert-danger').text('');
}

function setSelectedGfcFilename(file) {
    $('#ggms-gfc-selected-filename').text(file ? file.name : '');
}

function hideGfcUploadModal() {
    const modalElement = document.getElementById('modal-ggms-gfc-upload');
    if (modalElement && window.bootstrap?.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalElement).hide();
    }
}

function handleSelectedGfcFile(file) {
    if (!file) {
        setSelectedGfcFilename(null);
        return;
    }

    clearGfcUploadStatus();
    setSelectedGfcFilename(file);
}

function initGfcUploadHandlers() {
    $(document).on('click', '#button-ggms-gfc-fill-metadata', async function () {
        const gfcFileInput = $('#input-ggms-gfc-file');
        const file = gfcFileInput[0]?.files?.[0];
        const text = $('#textarea-ggms-gfc-header-text').val().trim();

        if (!file && !text) {
            showGfcUploadStatusError();
            return;
        }

        clearGfcUploadStatus();

        try {
            const { header, sourceText } = await collectModelFileSource(file, text);
            await populateParsedFields(header, sourceText);
            hideGfcUploadModal();
        } catch (error) {
            console.error('Error filling metadata from model file:', error);
            showGfcUploadStatusError();
        }
    });

    $(document).on('dragover', '#panel-ggms-gfc-dropfile', function (event) {
        event.preventDefault();
        event.stopPropagation();
        $('#panel-ggms-gfc-dropfile').addClass('border-primary');
    });

    $(document).on('dragleave', '#panel-ggms-gfc-dropfile', function (event) {
        event.preventDefault();
        event.stopPropagation();
        $('#panel-ggms-gfc-dropfile').removeClass('border-primary');
    });

    $(document).on('drop', '#panel-ggms-gfc-dropfile', function (event) {
        event.preventDefault();
        event.stopPropagation();
        $('#panel-ggms-gfc-dropfile').removeClass('border-primary');

        const dataTransfer = event.originalEvent?.dataTransfer;
        const file = dataTransfer?.files?.[0];
        if (!file) {
            return;
        }

        const gfcFileInput = $('#input-ggms-gfc-file')[0];
        if (gfcFileInput) {
            const dataTransferForInput = new DataTransfer();
            dataTransferForInput.items.add(file);
            gfcFileInput.files = dataTransferForInput.files;
        }
        handleSelectedGfcFile(file);
    });

    $(document).on('change', '#input-ggms-gfc-file', function () {
        const file = this.files?.[0] || null;
        handleSelectedGfcFile(file);
    });

    $(document).on('hidden.bs.modal', '#modal-ggms-gfc-upload', function () {
        $('#input-ggms-gfc-file').val('');
        setSelectedGfcFilename(null);
        $('#textarea-ggms-gfc-header-text').val('');
        clearGfcUploadStatus();
        $('#panel-ggms-gfc-dropfile').removeClass('border-primary');
    });
}

/**
 * Fills GGMs Properties inputs from a parsed GFC header map.
 *
 * Header keyword             → Form field
 * --------------------------   --------------------------------
 * modelname | model_name     → #input-model-name
 * tide_system                → #input-tide-system
 *                              (zero_tide|tide_free|mean_tide,
 *                               hyphens or underscores)
 * max_degree | degree        → #input-degree
 * errors                     → #input-errors
 *                              (n/a ignored;
 *                               calibrated_and_formal → calibrated)
 * radius                     → #input-radius
 * earth_gravity_constant     → #input-earth-gravity-constant
 * citation DOIs and URLs     → Related Works, without a relation
 *                              (DOIs already in the source or submission DOI field are skipped)
 *
 * Not mapped here: product_type, format, norm,
 * begin_of_head / end_of_head (section markers only).
 *
 * @param {Object} dict Parsed GFC header key/value map
 * @param {string} [sourceText] Header and comment text scanned for citations
 */
async function populateParsedFields(dict, sourceText = '') {
    const modelName = headerValue(dict, 'modelname', 'model_name');
    if (modelName) {
        $('#input-model-name').val(modelName).trigger('change');
    }
    if (dict.tide_system) {
        const tideMap = { zero_tide: 'Zero-tide', tide_free: 'Tide-free', mean_tide: 'Mean-tide' };
        const tideKey = dict.tide_system.trim().toLowerCase().replace(/-/g, '_');
        $('#input-tide-system').val(tideMap[tideKey] || '');
    }
    $('#input-degree').val(dict.max_degree || dict.degree || '');
    const errors = (dict.errors || '').trim().toLowerCase();
    if (errors && errors !== 'n/a') {
        $('#input-errors').val(errors === 'calibrated_and_formal' ? 'calibrated' : errors).trigger('change');
    }
    $('#input-radius').val(dict.radius || '');
    $('#input-earth-gravity-constant').val(dict.earth_gravity_constant || '');
    await appendExtractedRelatedWorks(sourceText || headerAsText(dict));
}


// Initialize when document is ready
$(document).ready(function() {
    // validate scientific notation inputs    
    $('.needs-validation').on('submit', function(event) {
        const form = $(this)[0];

        // Check form validity using the native DOM method.
        if (form.checkValidity() === false) {
            event.preventDefault();
            event.stopPropagation();
        }

        // Add the validation class.
        $(this).addClass('was-validated');
    });
    // Set up event handlers
    $(document).on('change', '#input-mathematical-representation', function() {
        updateReferenceSystemVisibility();
    });
    
    $(document).on('change', '#input-errors', function() {
        updateErrorHandlingVisibility();
    });
    
    $(document).on('change', '#input-second-variable', function() {
        updateSecondVariableLabel();
    });
    
    // Watch for changes on technical fields
    const technicalFieldsToWatch = [
        '#input-radius',
        '#input-radius-exponent',
        '#input-semimajor-axis',
        '#input-second-variable',
        '#input-second-variable-value'
    ];
    
    $(document).on('change blur', technicalFieldsToWatch.join(', '), function() {
        updateReferenceSystemVisibility();
    });
    
    // Initialize on page load - wait a bit for API data to load
    setTimeout(function() {
        updateReferenceSystemVisibility();
        updateSecondVariableLabel();
        updateErrorHandlingVisibility();
    }, 1000);
    
    // Also listen for when the math representation dropdown is populated
    $(document).on('change', '#input-mathematical-representation', function() {
        updateReferenceSystemVisibility();
    });

    initGfcUploadHandlers();
});

/**
 * @description Initialize technical fields when math representation data is loaded
 * 
 * @module ggmstechnical
 */
function initializeTechnicalFields() {
    updateReferenceSystemVisibility();
    updateSecondVariableLabel();
    updateErrorHandlingVisibility();
}

// Export function for potential use by other modules
window.initializeTechnicalFields = initializeTechnicalFields;
window.getHeaderFromFile = getHeaderFromFile;
window.getHeaderFromText = getHeaderFromText;
window.mergeGfcHeaders = mergeGfcHeaders;
window.collectModelFileSource = collectModelFileSource;
window.populateParsedFields = populateParsedFields;