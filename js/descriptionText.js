/**
 * Decodes only complete HTML character references, including the closing
 * semicolon. Incomplete text such as `&region` or `&copy` stays unchanged.
 *
 * @param {string} text
 * @returns {string}
 */
function decodeCompleteCharacterReferences(text) {
  const textarea = document.createElement('textarea');
  return text.replace(/&(?:#(?:x[0-9A-Fa-f]+|[0-9]+)|[A-Za-z][A-Za-z0-9]*);/g, (reference) => {
    textarea.innerHTML = reference;
    return textarea.value;
  });
}

/**
 * Turns imported description text (DataCite / ICGEM XML or DOI API) into the
 * plain text stored in the form. Complete character references are decoded
 * first, then CRLF/CR and `<br>` become LF. Other markup is left untouched.
 *
 * Decoding first lets DOI text such as `A&lt;br&gt;B` become two lines.
 * A textarea only decodes the matched reference, so raw `<` as in "m<20"
 * survives without extra escaping.
 *
 * @param {string|null|undefined} text
 * @returns {string}
 */
export function normalizeDescriptionText(text) {
  return decodeCompleteCharacterReferences(String(text ?? ''))
    .replace(/\r\n?/g, '\n')
    .replace(/<br\s*\/?>\n?/gi, '\n')
    .trim();
}

/**
 * Reads an XML <description> element. XML `<br/>` child elements are replaced
 * by literal `<br>` text so they are treated exactly like `<br>` written as
 * text; comments and processing instructions are ignored by textContent.
 *
 * @param {Element} node
 * @returns {string}
 */
export function extractDescriptionText(node) {
  const clone = node.cloneNode(true);
  Array.from(clone.getElementsByTagName('*'))
    .filter(el => (el.localName || '').toLowerCase() === 'br')
    .forEach(br => br.replaceWith(clone.ownerDocument.createTextNode('<br>')));
  return normalizeDescriptionText(clone.textContent);
}
