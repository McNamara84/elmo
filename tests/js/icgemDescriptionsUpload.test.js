/**
 * @jest-environment jsdom
 *
 * ICGEM XML description import and DOI prefill both decode complete HTML
 * character references first, then turn legacy literal <br> tags, XML <br/>
 * elements, and CRLF line endings into plain LF newlines.
 */

const DOI_GOSG02S = '10.5880/icgem.2023.002';
const GOSG02S_ABSTRACT_DOI =
  'GOSG02S is a static gravity field model.<br> Input data:<br>-- GOCE SGG data<br>' +
  ' - Splitting data into subsections for gaps &gt; 40s<br>' +
  ' - Tikhonov Regularization Technique (TRT) is only applied to near (zonal) terms (m&lt;20, n&lt;=200) and high degree terms (n&gt;200)';
const GOSG02S_ABSTRACT_DECODED =
  'GOSG02S is a static gravity field model.\n Input data:\n-- GOCE SGG data\n' +
  ' - Splitting data into subsections for gaps > 40s\n' +
  ' - Tikhonov Regularization Technique (TRT) is only applied to near (zonal) terms (m<20, n<=200) and high degree terms (n>200)';

describe('ICGEM XML and DOI description import', () => {
  let $;
  let icgemModule;
  let doiPrefillModule;

  beforeEach(() => {
    $ = require('jquery');
    global.$ = global.jQuery = $;
    window.$ = $;
    window.jQuery = $;
    jest.resetModules();
    icgemModule = require('../../js/mappingXmlToInputFieldsIcgem.js');
    doiPrefillModule = require('../../js/doiPrefill.js');
  });

  afterEach(() => {
    document.body.innerHTML = '';
    jest.clearAllMocks();
    delete global.$;
    delete global.jQuery;
    delete window.$;
    delete window.jQuery;
  });

  function mountAbstractField() {
    document.body.innerHTML = `
      <textarea id="input-abstract"></textarea>
      <div id="collapse-abstract" class="collapse"></div>
      <textarea id="input-input-data"></textarea>
      <div id="collapse-input-data" class="collapse"></div>
      <textarea id="input-processing-procedures"></textarea>
      <div id="collapse-processing-procedures" class="collapse"></div>
      <textarea id="input-description-Other"></textarea>
      <div id="collapse-description-Other" class="collapse"></div>
    `;
  }

  test('parseIcgemXml and populateIcgemDescriptions normalize <br> tags and CRLF to LF', () => {
    mountAbstractField();

    const xml = `<?xml version="1.0" encoding="UTF-8"?>
      <icgv:envelope xmlns:icgv="http://icgem.gfz.de/schema" xmlns:dace="http://datacite.org/schema/kernel-4">
        <icgv:globalGravityProduct>
          <icgv:harmonicCoefficientsModel>
            <icgv:modelName>GOSG02S</icgv:modelName>
          </icgv:harmonicCoefficientsModel>
          <icgv:descriptions>
            <icgv:description section="Abstract">Overview line 1.&#13;\nOverview line 2.</icgv:description>
            <icgv:description section="Input data">Input data: &lt;br&gt;-- GOCE SGG &lt;br&gt;-- GOCE SST</icgv:description>
            <icgv:description section="Processing procedures">Data strategies: &lt;br&gt; - gaps &amp;gt; 40s &lt;br/&gt; - m&amp;lt;20</icgv:description>
            <icgv:description section="Other">Shared other from ICGEM XML.</icgv:description>
          </icgv:descriptions>
        </icgv:globalGravityProduct>
      </icgv:envelope>`;

    const xmlDoc = new DOMParser().parseFromString(xml, 'application/xml');
    const parsed = icgemModule.parseIcgemXml(xmlDoc);
    icgemModule.populateIcgemDescriptions(parsed);

    expect($('#input-abstract').val()).toBe('Overview line 1.\nOverview line 2.');
    expect($('#input-input-data').val()).toBe('Input data: \n-- GOCE SGG \n-- GOCE SST');
    expect($('#input-processing-procedures').val()).toBe(
      'Data strategies: \n - gaps > 40s \n - m<20'
    );
    expect($('#input-description-Other').val()).toBe('Shared other from ICGEM XML.');
    expect($('#collapse-description-Other').hasClass('show')).toBe(true);
  });

  test('ELMO-GEM Other uses the same field IDs as the other editions', () => {
    const fs = require('fs');
    const path = require('path');
    const gemHtml = fs.readFileSync(path.resolve(__dirname, '../../formgroups/ggms-descriptions.html'), 'utf8');
    const genericHtml = fs.readFileSync(path.resolve(__dirname, '../../formgroups/descriptions.html'), 'utf8');

    expect(gemHtml).toContain('id="input-abstract"');
    expect(genericHtml).toContain('id="input-abstract"');
    expect(gemHtml).toContain('id="input-description-Other"');
    expect(gemHtml).toContain('id="collapse-description-Other"');
    expect(gemHtml).not.toContain('id="input-other"');
    expect(gemHtml).not.toContain('id="collapse-other"');
  });

  test('normalizeDescriptionText decodes complete character references before converting <br> tags', () => {
    const { normalizeDescriptionText } = require('../../js/descriptionText.js');
    const encoded = 'gaps &gt; 40s<br>m&lt;20 &amp; more n&le;200 &#62; &#x2265; &amp;gt; encoded';
    expect(normalizeDescriptionText(encoded)).toBe('gaps > 40s\nm<20 & more n≤200 > ≥ &gt; encoded');
    expect(normalizeDescriptionText('a<br/>\r\nb<BR />c')).toBe('a\nb\nc');
    expect(normalizeDescriptionText('raw m<20 and <b>bold</b>')).toBe('raw m<20 and <b>bold</b>');
    expect(normalizeDescriptionText(null)).toBe('');
  });

  test('extractDescriptionText treats XML <br/> elements like <br> text and ignores comments', () => {
    const { extractDescriptionText } = require('../../js/descriptionText.js');
    const xmlDoc = new DOMParser().parseFromString(
      '<d><description>Line 1.<br/>\n<!-- note -->Line 2.<ns:br xmlns:ns="urn:x"/>Line &amp;gt; 3 m&lt;20</description></d>',
      'application/xml'
    );
    expect(extractDescriptionText(xmlDoc.querySelector('description'))).toBe('Line 1.\nLine 2.\nLine > 3 m<20');
  });

  test(`DOI ${DOI_GOSG02S} prefill and ICGEM XML import store the same decoded Abstract`, () => {
    mountAbstractField();

    const xml = `<?xml version="1.0" encoding="UTF-8"?>
      <icgv:envelope xmlns:icgv="http://icgem.gfz.de/schema" xmlns:dace="http://datacite.org/schema/kernel-4">
        <icgv:globalGravityProduct>
          <icgv:harmonicCoefficientsModel>
            <icgv:modelName>GOSG02S</icgv:modelName>
          </icgv:harmonicCoefficientsModel>
          <icgv:descriptions>
            <icgv:description section="Abstract">GOSG02S is a static gravity field model.
 Input data:
-- GOCE SGG data
 - Splitting data into subsections for gaps &amp;gt; 40s
 - Tikhonov Regularization Technique (TRT) is only applied to near (zonal) terms (m&amp;lt;20, n&amp;lt;=200) and high degree terms (n&amp;gt;200)</icgv:description>
          </icgv:descriptions>
        </icgv:globalGravityProduct>
      </icgv:envelope>`;

    const xmlDoc = new DOMParser().parseFromString(xml, 'application/xml');
    icgemModule.populateIcgemDescriptions(icgemModule.parseIcgemXml(xmlDoc));
    const icgemAbstract = $('#input-abstract').val();

    $('#input-abstract').val('');
    doiPrefillModule.prefillDescriptions([
      { descriptionType: 'Abstract', description: GOSG02S_ABSTRACT_DOI },
    ]);
    const doiAbstract = $('#input-abstract').val();

    expect(icgemAbstract).toBe(GOSG02S_ABSTRACT_DECODED);
    expect(doiAbstract).toBe(GOSG02S_ABSTRACT_DECODED);
    expect(doiAbstract).toBe(icgemAbstract);
  });
});
