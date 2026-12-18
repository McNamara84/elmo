/**
 * @jest-environment jsdom
 *
 * ICGEM XML description import normalizes legacy literal <br> tags, XML <br/>
 * elements, and CRLF line endings to plain LF newlines without decoding entities.
 */

describe('ICGEM XML description line-break normalization', () => {
  let $;
  let icgemModule;

  beforeEach(() => {
    $ = require('jquery');
    global.$ = global.jQuery = $;
    window.$ = $;
    window.jQuery = $;
    jest.resetModules();
    icgemModule = require('../../js/mappingXmlToInputFieldsIcgem.js');
  });

  afterEach(() => {
    document.body.innerHTML = '';
    jest.clearAllMocks();
    delete global.$;
    delete global.jQuery;
    delete window.$;
    delete window.jQuery;
  });

  test('parseIcgemXml and populateIcgemDescriptions normalize <br> tags and CRLF to LF', () => {
    document.body.innerHTML = `
      <textarea id="input-abstract"></textarea>
      <div id="collapse-abstract" class="collapse"></div>
      <textarea id="input-input-data"></textarea>
      <div id="collapse-input-data" class="collapse"></div>
      <textarea id="input-processing-procedures"></textarea>
      <div id="collapse-processing-procedures" class="collapse"></div>
    `;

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
          </icgv:descriptions>
        </icgv:globalGravityProduct>
      </icgv:envelope>`;

    const xmlDoc = new DOMParser().parseFromString(xml, 'application/xml');
    const parsed = icgemModule.parseIcgemXml(xmlDoc);
    icgemModule.populateIcgemDescriptions(parsed);

    expect($('#input-abstract').val()).toBe('Overview line 1.\nOverview line 2.');
    expect($('#input-input-data').val()).toBe('Input data: \n-- GOCE SGG \n-- GOCE SST');
    expect($('#input-processing-procedures').val()).toBe(
      'Data strategies: \n - gaps &gt; 40s \n - m&lt;20'
    );
  });
});
