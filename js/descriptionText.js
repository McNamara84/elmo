(function (root, factory) {
  const descriptionText = factory();

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = descriptionText;
  }

  if (root) {
    root.descriptionText = descriptionText;
  }
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  /**
   * Turns imported description text (DataCite / ICGEM XML or DOI API) into the
   * plain text stored in the form: CRLF/CR and `<br>` become LF, then HTML
   * character references are decoded once. Other markup is left untouched.
   *
   * A textarea only decodes entities (its content is RCDATA), so raw `<` as in
   * "m<20" survives without extra escaping.
   *
   * @param {string|null|undefined} text
   * @returns {string}
   */
  function normalizeDescriptionText(text) {
    const textarea = document.createElement('textarea');
    textarea.innerHTML = String(text ?? '')
      .replace(/\r\n?/g, '\n')
      .replace(/<br\s*\/?>\n?/gi, '\n')
      .trim();
    return textarea.value;
  }

  /**
   * Reads an XML <description> element. XML `<br/>` child elements are replaced
   * by literal `<br>` text so they are treated exactly like `<br>` written as
   * text; comments and processing instructions are ignored by textContent.
   *
   * @param {Element} node
   * @returns {string}
   */
  function extractDescriptionText(node) {
    const clone = node.cloneNode(true);
    Array.from(clone.getElementsByTagName('*'))
      .filter(el => (el.localName || '').toLowerCase() === 'br')
      .forEach(br => br.replaceWith(clone.ownerDocument.createTextNode('<br>')));
    return normalizeDescriptionText(clone.textContent);
  }

  return { normalizeDescriptionText, extractDescriptionText };
});
