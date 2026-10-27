/**
 * @description Main entry point for initializing modular form group logic.
 * Loads all independent modules and sets up global UI interactions such as the Easter egg.
 * 
 * @module buttons
 */

// ─── Import form group modules ────────────────────────────────────────────────
import '../contactRequirement.js';
import './formgroups/feedback.js';
import './formgroups/authorStack.js';
import './formgroups/contributorStack.js';
import './formgroups/resourceInformationTitle.js';
import './formgroups/stc.js';
import './formgroups/relatedwork.js';
import './formgroups/fundingreference.js';
import './formgroups/ggmsModelTypes.js';
import './formgroups/ggmsDefinition.js';
import './formgroups/ggmsDatasources.js';
import './formgroups/ggmsStc.js';
import './formgroups/ggmsAltimetryModels.js';
import './formgroups/ggmsMascons.js';
import './formgroups/ggmsProperties.js';
import './keywordsAutoAddition.js';
import './confirmationModal.js';
import clearInputFields from '../clear.js';

import { replaceHelpButtonInClonedRows, createRemoveButton, updateOverlayLabels } from './functions.js';

/**
 * Initializes global event handlers when the DOM is fully loaded.
 */
$(document).ready(function () {
  /**
   * Easter Egg Hover Tracker
   * Tracks hover events on certain elements and triggers an Easter egg
   * if hovered 30 times within 1-second intervals.
   */
  let hoverCount = 0;
  let timer = null;

  /**
   * Resets the internal hover counter.
   */
  function resetHoverCount() {
    hoverCount = 0;
  }

  /**
   * Hover handler for help icon / theme switch to trigger hidden surprise.
   */
  $("#buttonHelp, #bd-theme").hover(function () {
    hoverCount++;

    if (hoverCount === 30) {
      window.open(
        "doc/egg.html",
        "Egg",
        "width=650,height=450,scrollbars=no,resizable=no,location=no"
      );
      resetHoverCount();
    }

    clearTimeout(timer);
    timer = setTimeout(resetHoverCount, 1000);
  });

  // ─── Additional Global UI Handlers ─────────────────────────────────────────

  /**
   * Show confirmation modal before clearing all input fields.
   * Requires translations object and clearInputFields() function to be loaded.
   */
  $('#button-form-reset').on('click', function () {
    // Keep this notification in the user-facing flow: XML and DOI imports also call
    // clearInputFields(), but must not restore MSL defaults before loading their data.
    const clearFormAfterConfirmation = function () {
      clearInputFields();
      document.dispatchEvent(new Event('elmo:formClearedByUser'));
    };

    window.showConfirmationModal(
      'confirmations.clear.title',
      'confirmations.clear.message',
      'confirmations.clear.cancel',
      'confirmations.clear.confirm',
      clearFormAfterConfirmation
    );
  });

  /**
   * Show XML upload modal when clicking the load button.
   */
  $('#button-form-load').on('click', function () {
    $('#modal-uploadxml').modal('show');
  });

  /**
   * A tooltip transition can finish after dispose has cleared the instance.
   * Skip that callback once the tooltip element is gone.
   * Later Bootstrap releases can drop this guard when dispose cancels the transition.
   */
  const tooltipPrototype = window.bootstrap?.Tooltip?.prototype;
  if (tooltipPrototype && typeof tooltipPrototype._queueCallback === 'function' && !tooltipPrototype._elmoTransitionGuard) {
    const queueCallback = tooltipPrototype._queueCallback;
    tooltipPrototype._queueCallback = function (callback, element, isAnimated) {
      const instance = this;
      return queueCallback.call(this, () => {
        if (!instance._element) {
          return;
        }
        callback();
      }, element, isAnimated);
    };
    tooltipPrototype._elmoTransitionGuard = true;
  }

  /**
   * Initialize all tooltips on the page.
   */
  const tooltipContainer = window.getTooltipContainer ? window.getTooltipContainer() : document.body;
  if (typeof $.fn.tooltip === 'function') {
    $('[data-bs-toggle="tooltip"]').tooltip({ container: tooltipContainer });
  }

  /**
   * Treat fields with "js-required-on-submit" as required only
   * when the Submit button (data-action="submit") is used.
   * When Save is clicked, those fields behave like optional fields.
   */
  const form = document.getElementById('form-mde');
  if (form) {
    const $form = $(form);

    // Only real form controls — Tagify copies js-required-on-submit onto <tags>, which must not get required.
    const submitOnlyFieldSelector = 'input.js-required-on-submit, select.js-required-on-submit, textarea.js-required-on-submit';

    // Reset submit-only required fields
    function resetSubmitOnlyFields() {
      form.querySelectorAll(submitOnlyFieldSelector).forEach(el => {
        el.removeAttribute('required');
        el.classList.remove('is-invalid');
      });
    }

    /** Applies required only to enabled js-required-on-submit fields (skips hidden/disabled rows). */
    function applySubmitRequiredFields() {
      form.querySelectorAll(submitOnlyFieldSelector).forEach(el => {
        if (el.disabled) {
          el.removeAttribute('required');
          return;
        }
        el.setAttribute('required', 'required');
      });
    }

    // For Save: no validation
    $('#button-form-save, #button-form-save-jsonld').on('click', function () {
      resetSubmitOnlyFields();
    });

    // For Submit: enforce required and run HTML5 validation
    $('#button-form-submit').on('click', function (e) {
      resetSubmitOnlyFields();

      // Apply specific rules
      validateFundingReferenceRequirements();
      validateRelatedWorkRequirements({ revealIncomplete: true });
      validateSpatialTemporalCoverageRequirements();
      validateContributorOrganisationRequirements();
      validateContributorPersonRequirements();
  

      applySubmitRequiredFields();

      // Validation is handled by submitHandler.handleSubmit() in validation.js.
      // The form has novalidate, so no native browser validation occurs.
      // Do NOT call e.preventDefault() here – the submit event must fire
      // so that validation.js can route it to handleSubmit(), which shows
      // the validation-failed modal when fields are invalid.
    });
  }
});
