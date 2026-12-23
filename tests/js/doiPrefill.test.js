const { mountAuthorStack, mountContributorStack } = require('./utils/peopleStacks');
const { requireFresh } = require('./utils');
const fs = require('fs');
const path = require('path');
// Reduced public DataCite response retrieved 2026-10-16 with affiliation=true:
// https://api.datacite.org/dois/10.5880%2Fha-arbodat_ak25?affiliation=true
const issue1282 = require('../fixtures/doi-prefill/issue-1282-datacite.json');
const {
  getDataCite47ResourceTypes,
  toSpacedResourceTypeLabel,
} = require('./utils/dataciteResourceTypes');

const DATACITE_47_RESOURCE_TYPES = getDataCite47ResourceTypes();
const DATACITE_47_SPACED_RESOURCE_TYPES = DATACITE_47_RESOURCE_TYPES
  .map(resourceType => [resourceType, toSpacedResourceTypeLabel(resourceType)])
  .filter(([resourceType, label]) => resourceType !== label);

let mod;

/** Minimal Tagify mock that tracks add/remove calls */
class MockTagify {
  constructor() {
    this.tags = [];
    this.removeAllTags = jest.fn(() => { this.tags = []; });
    this.addTags = jest.fn((tags) => { this.tags.push(...tags); });
  }
}

/** Attach a MockTagify to a DOM element */
function attachTagify(selector) {
  const el = document.querySelector(selector);
  if (el) el._tagify = new MockTagify();
  return el?._tagify;
}

function loadModule() {
  mod = requireFresh('../../js/doiPrefill');
}

describe('doiPrefill.js', () => {
  test('prefills mixed contributor cards in DOI order', () => {
    const setContributors = jest.fn();
    window.contributorStack = { setContributors };
    window.authorStack = { setAuthors: jest.fn(), collectPayload: () => [] };
    mod.prefillContributors([
      { contributorType: 'HostingInstitution', nameType: 'Organizational', name: 'Institute' },
      { contributorType: 'ContactPerson', nameType: 'Personal', givenName: 'Jane', familyName: 'Doe' },
      { contributorType: 'DataCollector', nameType: 'Personal', givenName: 'Jane', familyName: 'Doe' },
    ]);
    expect(setContributors.mock.calls[0][0].map(entry => entry.type)).toEqual(['institution', 'person']);
    expect(setContributors.mock.calls[0][0][1].roles).toEqual(['Contact Person', 'Data Collector']);
    delete window.contributorStack;
    delete window.authorStack;
  });

  beforeEach(() => {
    // Minimal jQuery / DOM setup
    const $ = require('jquery');
    global.$ = $;
    global.jQuery = $;
    global.window = window;
    global.window.elmo = {};

    // Mock $.getJSON to return empty arrays (vocab lookups)
    $.getJSON = jest.fn(() => Promise.resolve([]));

    mod?._resetCaches?.();
    loadModule();
  });

  afterEach(() => {
    document.body.innerHTML = '';
    delete window.authorStack;
    delete window.relatedWorkStack;
    delete window.usedInstrumentsModule;
    delete window.ELMO_FEATURES;
    delete window.thesauriReady;
    delete window.waitForThesaurusVocabulary;
  });

  /* ── escapeHtml ─────────────────────────────────────────────── */

  describe('escapeHtml', () => {
    test('escapes angle brackets and ampersands', () => {
      expect(mod.escapeHtml('<script>alert("xss")</script>')).toBe(
        '&lt;script&gt;alert("xss")&lt;/script&gt;'
      );
    });

    test('passes through plain text unchanged', () => {
      expect(mod.escapeHtml('Hello World')).toBe('Hello World');
    });
  });

  /* ── decodeHtmlEntities ─────────────────────────────────────── */

  describe('decodeHtmlEntities', () => {
    test('decodes &gt; and &lt; entities', () => {
      expect(mod.decodeHtmlEntities('EARTH SCIENCE &gt; SOLID EARTH &gt; GEODETICS')).toBe(
        'EARTH SCIENCE > SOLID EARTH > GEODETICS'
      );
    });

    test('decodes &amp; entity', () => {
      expect(mod.decodeHtmlEntities('A &amp; B')).toBe('A & B');
    });

    test('passes through plain text unchanged', () => {
      expect(mod.decodeHtmlEntities('Geophysics')).toBe('Geophysics');
    });
  });

  /* ── normalizeRole ──────────────────────────────────────────── */

  describe('normalizeRole', () => {
    test('inserts spaces between camelCase words', () => {
      expect(mod.normalizeRole('DataCollector')).toBe('Data Collector');
      expect(mod.normalizeRole('ProjectLeader')).toBe('Project Leader');
    });

    test('handles already-spaced input', () => {
      expect(mod.normalizeRole('Data Collector')).toBe('Data Collector');
    });

    test('handles empty/null input', () => {
      expect(mod.normalizeRole('')).toBe('');
      expect(mod.normalizeRole(null)).toBe('');
    });
  });

  /* ── normalizeRelationType ──────────────────────────────────── */

  describe('normalizeRelationType', () => {
    test('converts CamelCase relation types to spaced form', () => {
      expect(mod.normalizeRelationType('IsDocumentedBy')).toBe('Is Documented By');
      expect(mod.normalizeRelationType('HasPart')).toBe('Has Part');
      expect(mod.normalizeRelationType('IsPartOf')).toBe('Is Part Of');
      expect(mod.normalizeRelationType('Continues')).toBe('Continues');
      expect(mod.normalizeRelationType('IsVersionOf')).toBe('Is Version Of');
    });

    test('handles already-spaced input', () => {
      expect(mod.normalizeRelationType('Is Documented By')).toBe('Is Documented By');
    });

    test('handles empty/null input', () => {
      expect(mod.normalizeRelationType('')).toBe('');
      expect(mod.normalizeRelationType(null)).toBe('');
    });
  });

  /* ── mapTitleTypeFromJson ───────────────────────────────────── */

  describe('mapTitleTypeFromJson', () => {
    const mapping = { '': '1', MainTitle: '1', AlternativeTitle: '2', TranslatedTitle: '3' };

    test('maps known types', () => {
      expect(mod.mapTitleTypeFromJson('AlternativeTitle', mapping)).toBe('2');
    });

    test('maps empty to default', () => {
      expect(mod.mapTitleTypeFromJson('', mapping)).toBe('1');
      expect(mod.mapTitleTypeFromJson(null, mapping)).toBe('1');
    });

    test('falls back to default for unknown type', () => {
      expect(mod.mapTitleTypeFromJson('UnknownType', mapping)).toBe('1');
    });

    test('falls back to empty string when mapping has no default', () => {
      expect(mod.mapTitleTypeFromJson('UnknownType', {})).toBe('');
      expect(mod.mapTitleTypeFromJson('', {})).toBe('');
    });
  });

  /* ── prefillResourceInfo ────────────────────────────────────── */

  describe('prefillResourceInfo', () => {
    beforeEach(() => {
      document.body.innerHTML = `
        <input id="input-resourceinformation-doi" />
        <input id="input-resourceinformation-publicationyear" />
        <input id="input-resourceinformation-version" />
        <select id="input-resourceinformation-resourcetype">
          <option value="1">Dataset</option>
          <option value="2">Software</option>
        </select>
      `;
    });

    test('fills year and version without copying the source DOI', () => {
      mod.prefillResourceInfo({
        doi: '10.14454/qdd3-ps68',
        publicationYear: 2024,
        version: '2.0',
      });

      expect($('#input-resourceinformation-doi').val()).toBe('');
      expect($('#input-resourceinformation-publicationyear').val()).toBe('2024');
      expect($('#input-resourceinformation-version').val()).toBe('2.0');
    });

    test('adds prefill-highlight class to version', () => {
      mod.prefillResourceInfo({ version: '1.0' });
      expect($('#input-resourceinformation-version').hasClass('prefill-highlight')).toBe(true);
    });

    test('selects matching resource type', () => {
      mod.prefillResourceInfo({ types: { resourceTypeGeneral: 'Software' } });
      expect($('#input-resourceinformation-resourcetype').val()).toBe('2');
    });

    test.each(DATACITE_47_SPACED_RESOURCE_TYPES)(
      'maps DataCite 4.7 value %s to spaced ERNIE label %s',
      (resourceTypeGeneral, optionLabel) => {
        const select = document.querySelector('#input-resourceinformation-resourcetype');
        select.innerHTML = '<option value="resource-type">' + optionLabel + '</option>';
        select.selectedIndex = -1;

        mod.prefillResourceInfo({ types: { resourceTypeGeneral } });

        expect(select.value).toBe('resource-type');
      }
    );

    test.each(DATACITE_47_RESOURCE_TYPES)(
      'keeps canonical DataCite 4.7 value %s unchanged during matching',
      resourceTypeGeneral => {
        expect(mod.normalizeResourceTypeGeneral(resourceTypeGeneral)).toBe(resourceTypeGeneral);
      }
    );

    test('prefers an exact canonical label over a whitespace-normalized label', () => {
      const select = document.querySelector('#input-resourceinformation-resourcetype');
      select.innerHTML = [
        '<option value="spaced">Data Paper</option>',
        '<option value="canonical">DataPaper</option>'
      ].join('');
      select.selectedIndex = -1;

      mod.prefillResourceInfo({ types: { resourceTypeGeneral: 'DataPaper' } });

      expect(select.value).toBe('canonical');
    });

    test('keeps the current option when an official DataCite type is unavailable', () => {
      const select = document.querySelector('#input-resourceinformation-resourcetype');
      select.innerHTML = '<option value="software">Software</option>';

      mod.prefillResourceInfo({ types: { resourceTypeGeneral: 'Dataset' } });

      expect(select.value).toBe('software');
    });

    test('handles empty attributes gracefully', () => {
      mod.prefillResourceInfo({});
      expect($('#input-resourceinformation-doi').val()).toBe('');
    });
  });

  /* ── prefillTitles ──────────────────────────────────────────── */

  describe('prefillTitles', () => {
    beforeEach(() => {
      document.body.innerHTML = `
        <div class="row">
          <input name="title[]" value="" />
          <select id="input-resourceinformation-titletype">
            <option value="1">Main Title</option>
            <option value="2">Alternative Title</option>
          </select>
        </div>
        <button id="button-resourceinformation-addtitle"></button>
      `;
    });

    test('fills first title into existing row', async () => {
      await mod.prefillTitles([{ title: 'My Dataset', titleType: '' }]);
      expect($('input[name="title[]"]').first().val()).toBe('My Dataset');
    });

    test('handles null/undefined gracefully', async () => {
      await mod.prefillTitles(null);
      await mod.prefillTitles(undefined);
      await mod.prefillTitles([]);
      // No error thrown
    });
  });

  /* ── prefillCreators ────────────────────────────────────────── */

  describe('issue #1282: DataCite metadata through the real form controllers', () => {
    const titleTypes = [
      { id: 41, name: 'Main Title' },
      { id: 17, name: 'Alternative Title' },
      { id: 83, name: 'Other' },
      { id: 9, name: 'Translated Title' },
    ];
    let attributes;

    beforeEach(() => {
      attributes = JSON.parse(JSON.stringify(issue1282.data.attributes));
      document.body.innerHTML = fs.readFileSync(path.resolve(__dirname, '../../formgroups/resource-information.html'), 'utf8')
        .replace(/<\?php[\s\S]*?\?>/g, '');
      window.maxTitles = 5;
      window.mainTitleTypeId = '41';
      window.alternativeTitleTypeId = '17';
      window.titleTypeOptionsHtml = titleTypes.map(type => `<option value="${type.id}">${type.name}</option>`).join('');
      $('#input-resourceinformation-titletype').html(window.titleTypeOptionsHtml);
      window.replaceHelpButtonInClonedRows = jest.fn();
      window.validateResourceVersion = require('../../js/validation/resourceVersionValidation.js').validateResourceVersion;
      const source = fs.readFileSync(path.resolve(__dirname, '../../js/eventhandlers/formgroups/resourceInformationTitle.js'), 'utf8')
        .replace(/^import .*;\s*$/gm, '')
        .replace('$(document).ready(function () {', '(function () {')
        .replace(/\n\}\);\s*$/, '\n})();');
      window.eval(source);
      mountAuthorStack([]);
      mountContributorStack();
      $.getJSON.mockImplementation(url => Promise.resolve(url.endsWith('/titletypes') ? titleTypes : []));
      window.loadClearInputFields = jest.fn().mockResolvedValue(() => {
        window.resourceInformation.clear();
        window.authorStack.setAuthors([]);
        window.contributorStack.setContributors([]);
      });
    });

    afterEach(() => {
      $(document).off('elmo:clearTitles');
      delete window.validateResourceVersion;
      ['resourceInformation', 'maxTitles', 'mainTitleTypeId', 'alternativeTitleTypeId', 'titleTypeOptionsHtml',
        'replaceHelpButtonInClonedRows', 'loadClearInputFields'].forEach(key => delete window[key]);
    });

    function expectAffiliations(expected) {
      expect(window.authorStack.collectPayload()[0].affiliations).toEqual(expected);
      expect(JSON.parse(document.querySelector('[name="authorsPayload"]').value)[0].affiliations).toEqual(expected);
      expect($('[data-author-affiliation-label]').map((_, input) => input.value).get()).toEqual(expected.map(item => item.label));
    }

    test('preserves an imported version and exposes its ELMO format error', async () => {
      attributes.version = '1.2.3';
      await mod.applyDoiPrefill(attributes);
      const version = document.getElementById('input-resourceinformation-version');
      expect(version.value).toBe('1.2.3');
      expect(version.classList.contains('is-invalid')).toBe(true);
      expect(version.getAttribute('aria-invalid')).toBe('true');
      expect(window.resourceInformation.collectPayload().version).toBe('1.2.3');
      attributes.version = '1.10';
      await mod.applyDoiPrefill(attributes);
      expect(version.value).toBe('1.10');
      expect(version.classList.contains('is-invalid')).toBe(false);
    });

    test.each([
      ['Other', '83', 'Other'],
      ['TranslatedTitle', '9', 'Translated Title'],
    ])('keeps the published %s type in visible fields and payload', async (type, id, label) => {
      attributes.titles[1].titleType = type;
      await mod.applyDoiPrefill(attributes);

      const titles = window.resourceInformation.collectPayload().titles;
      expect(titles.map(title => [title.text, title.typeId, title.position])).toEqual([
        [attributes.titles[0].title, '41', 0], [attributes.titles[1].title, id, 1],
      ]);
      expect($('select[name="titleType[]"]').eq(1).find(':selected').text()).toBe(label);
      expect(JSON.parse(document.querySelector('[name="resourceInformationPayload"]').value).titles).toEqual(titles);
      expectAffiliations([{ label: attributes.creators[0].affiliation[0].name, rorId: '' }]);
    });

    test.each(['objects', 'strings', 'mixed'])('preserves %s affiliations while importing the contact role', async representation => {
      const label = attributes.creators[0].affiliation[0].name;
      const expected = [{ label, rorId: '' }];
      if (representation === 'strings') attributes.creators[0].affiliation = [label];
      if (representation === 'mixed') {
        attributes.creators[0].affiliation.push({ name: 'GFZ', affiliationIdentifier: 'https://ror.org/04z8jg394' });
        expected.push({ label: 'GFZ', rorId: '04z8jg394' });
      }
      await mod.applyDoiPrefill(attributes);

      expectAffiliations(expected);
      expect(window.authorStack.collectPayload()[0]).toMatchObject({
        familyname: 'Kreuz', givenname: 'Angela', orcid: '0000-0003-2450-824X',
        isContact: true, email: '', website: '',
      });
    });

    test('retains the imported source DOI after clearing without assigning a submission DOI', async () => {
      $('#input-resourceinformation-source-doi').val(attributes.doi);
      await mod.applyDoiPrefill(attributes);
      expect($('#input-resourceinformation-source-doi').val()).toBe(attributes.doi);
      expect(window.resourceInformation.collectPayload().doi).toBe('');
      expect($('#input-resourceinformation-doi').prop('readOnly')).toBe(true);
    });
  });

  describe('prefillCreators', () => {
    beforeEach(() => {
      document.body.innerHTML = '';
      mountAuthorStack();
    });

    test('fills person creator fields', () => {
      mod.prefillCreators([
        {
          givenName: 'Jane',
          familyName: 'Doe',
          nameType: 'Personal',
          nameIdentifiers: [
            { nameIdentifier: 'https://orcid.org/0000-0001-2345-6789', nameIdentifierScheme: 'ORCID' },
          ],
          affiliation: [{ name: 'GFZ', affiliationIdentifier: 'https://ror.org/04z8jg394' }],
        },
      ]);

      expect($('input[name="familynames[]"]').val()).toBe('Doe');
      expect($('input[name="givennames[]"]').val()).toBe('Jane');
      expect($('input[name="orcids[]"]').val()).toBe('0000-0001-2345-6789');
      expect($('input[name="authorPersonRorIds[]"]').val()).toBe('04z8jg394');
    });

    test('fills organizational creator', () => {
      mod.prefillCreators([
        {
          name: 'World Research Institute',
          nameType: 'Organizational',
          nameIdentifiers: [],
          affiliation: [],
        },
      ]);

      expect($('input[name="authorinstitutionName[]"]').val()).toBe('World Research Institute');
    });

    test('sends mixed creators to authorStack when available', () => {
      const setAuthors = jest.fn();
      window.authorStack = { setAuthors };

      mod.prefillCreators([
        {
          givenName: 'Jane',
          familyName: 'Doe',
          nameType: 'Personal',
          nameIdentifiers: [
            { nameIdentifier: 'https://orcid.org/0000-0001-2345-6789', nameIdentifierScheme: 'ORCID' },
          ],
          affiliation: [{ name: 'GFZ', affiliationIdentifier: 'https://ror.org/04z8jg394' }],
        },
        {
          name: 'World Research Institute',
          nameType: 'Organizational',
          affiliation: [{ name: 'Helmholtz', affiliationIdentifier: 'https://ror.org/03qjp1d79' }],
        },
      ]);

      expect(setAuthors).toHaveBeenCalledWith([
        expect.objectContaining({
          type: 'person',
          familyname: 'Doe',
          givenname: 'Jane',
          orcid: '0000-0001-2345-6789',
          affiliations: [{ label: 'GFZ', rorId: '04z8jg394' }],
        }),
        expect.objectContaining({
          type: 'institution',
          institutionname: 'World Research Institute',
          affiliations: [{ label: 'Helmholtz', rorId: '03qjp1d79' }],
        }),
      ]);
    });

    test('handles empty/null input gracefully', () => {
      mod.prefillCreators(null);
      mod.prefillCreators([]);
      expect(window.authorStack.collectPayload()).toEqual([]);
    });
  });

  /* ── prefillDescriptions ────────────────────────────────────── */

  describe('prefillDescriptions', () => {
    beforeEach(() => {
      document.body.innerHTML = `
        <textarea id="input-abstract"></textarea>
        <div id="collapse-abstract" class="collapse"></div>
        <textarea id="input-description-Methods"></textarea>
        <div id="collapse-description-Methods" class="collapse"></div>
      `;
    });

    test('fills abstract field', () => {
      mod.prefillDescriptions([{ descriptionType: 'Abstract', description: 'A test abstract.' }]);
      expect($('#input-abstract').val()).toBe('A test abstract.');
      expect($('#collapse-abstract').hasClass('show')).toBe(true);
    });

    test('fills Methods description', () => {
      mod.prefillDescriptions([{ descriptionType: 'Methods', description: 'Used method X.' }]);
      expect($('#input-description-Methods').val()).toBe('Used method X.');
    });

    test('fills the shared Other field', () => {
      document.body.innerHTML = `
        <textarea id="input-abstract"></textarea>
        <div id="collapse-abstract" class="collapse"></div>
        <textarea id="input-description-Other"></textarea>
        <div id="collapse-description-Other" class="collapse"></div>
      `;

      mod.prefillDescriptions([{ descriptionType: 'Other', description: 'Shared other text.' }]);

      expect($('#input-description-Other').val()).toBe('Shared other text.');
      expect($('#collapse-description-Other').hasClass('show')).toBe(true);
    });

    test('decodes DOI br text before splitting the abstract into lines', () => {
      mod.prefillDescriptions([
        {
          descriptionType: 'Abstract',
          description: 'A&lt;br&gt;B and ?x=1&region=DE&copy=2',
        },
      ]);

      expect($('#input-abstract').val()).toBe('A\nB and ?x=1&region=DE&copy=2');
    });

    test('normalizeDescriptionText leaves incomplete references unchanged and turns decoded br text into lines', () => {
      const { normalizeDescriptionText } = require('../../js/descriptionText.js');
      expect(normalizeDescriptionText('?x=1&region=DE&copy=2')).toBe('?x=1&region=DE&copy=2');
      expect(normalizeDescriptionText('&copy;')).toBe('©');
      expect(normalizeDescriptionText('&#169;')).toBe('©');
      expect(normalizeDescriptionText('&lt')).toBe('&lt');
      expect(normalizeDescriptionText('A&lt;br&gt;B')).toBe('A\nB');
      expect(normalizeDescriptionText('A<br>B')).toBe('A\nB');
    });
    test('converts HTML br tags and CRLF line endings to LF and decodes entities', () => {
      mod.prefillDescriptions([
        {
          descriptionType: 'Abstract',
          description: 'First paragraph.<br><br>Second line.<br/>Third.<BR />Fourth.<br>\nFifth.\r\n - gaps &gt; 40s (m&lt;20) n&le;200 &#8805;0',
        },
        {
          descriptionType: 'Methods',
          description: 'Step 1.<br><br>Step 2.',
        },
      ]);

      expect($('#input-abstract').val()).toBe(
        'First paragraph.\n\nSecond line.\nThird.\nFourth.\nFifth.\n - gaps > 40s (m<20) n≤200 ≥0'
      );
      expect($('#input-description-Methods').val()).toBe('Step 1.\n\nStep 2.');
    });

    test('handles empty array', () => {
      mod.prefillDescriptions([]);
      expect($('#input-abstract').val()).toBe('');
    });
  });

  /* ── prefillDates ───────────────────────────────────────────── */

  describe('prefillDates', () => {
    beforeEach(() => {
      document.body.innerHTML = `
        <input name="dateCreated" />
        <input name="dateEmbargo" />
      `;
    });

    test('fills Created and Available dates', () => {
      mod.prefillDates([
        { dateType: 'Created', date: '2024-06-15T00:00:00Z' },
        { dateType: 'Available', date: '2025-01-01' },
      ]);

      expect($('input[name="dateCreated"]').val()).toBe('2024-06-15');
      expect($('input[name="dateEmbargo"]').val()).toBe('2025-01-01');
    });

    test('ignores unknown date types', () => {
      mod.prefillDates([{ dateType: 'Submitted', date: '2024-01-01' }]);
      expect($('input[name="dateCreated"]').val()).toBe('');
    });
  });

  /* ── prefillGeoLocations ────────────────────────────────────── */

  describe('prefillGeoLocations', () => {
    beforeEach(() => {
      document.body.innerHTML = `
        <div tsc-row tsc-row-id="0">
          <textarea name="tscDescription[]"></textarea>
          <input name="tscLatitudeMin[]" />
          <input name="tscLatitudeMax[]" />
          <input name="tscLongitudeMin[]" />
          <input name="tscLongitudeMax[]" />
        </div>
        <button id="button-stc-add"></button>
      `;
    });

    test('fills bounding box', () => {
      mod.prefillGeoLocations([
        {
          geoLocationPlace: 'Berlin',
          geoLocationBox: {
            southBoundLatitude: 52.3,
            northBoundLatitude: 52.7,
            westBoundLongitude: 13.1,
            eastBoundLongitude: 13.6,
          },
        },
      ]);

      expect($('textarea[name="tscDescription[]"]').val()).toBe('Berlin');
      expect($('input[name="tscLatitudeMin[]"]').val()).toBe('52.3');
      expect($('input[name="tscLatitudeMax[]"]').val()).toBe('52.7');
    });

    test('fills a point in the min fields and leaves max empty', () => {
      mod.prefillGeoLocations([
        {
          geoLocationPoint: { pointLatitude: 48.8566, pointLongitude: 2.3522 },
        },
      ]);

      expect($('input[name="tscLatitudeMin[]"]').val()).toBe('48.8566');
      expect($('input[name="tscLatitudeMax[]"]').val()).toBe('');
      expect($('input[name="tscLongitudeMin[]"]').val()).toBe('2.3522');
      expect($('input[name="tscLongitudeMax[]"]').val()).toBe('');
    });
  });

  /* ── prefillKeywords ────────────────────────────────────────── */

  describe('prefillKeywords', () => {
    beforeEach(() => {
      document.body.innerHTML = `
        <input id="input-freekeyword" />
        <input id="input-sciencekeyword" />
        <input id="input-platforms" />
        <input id="input-instruments" />
      `;
      attachTagify('#input-freekeyword');
      attachTagify('#input-sciencekeyword');
      attachTagify('#input-platforms');
      attachTagify('#input-instruments');
    });

    test('routes subjects to free keywords by default', async () => {
      await mod.prefillKeywords([{ subject: 'Geophysics' }]);

      const tagify = document.querySelector('#input-freekeyword')._tagify;
      expect(tagify.addTags).toHaveBeenCalled();
      expect(tagify.tags).toEqual(
        expect.arrayContaining([expect.objectContaining({ value: 'Geophysics' })])
      );
    });

    test('routes GCMD keywords to sciencekeyword tagify', async () => {
      await mod.prefillKeywords([
        {
          subject: 'Earth Science',
          schemeURI: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/sciencekeywords',
          subjectScheme: 'GCMD',
          valueURI: 'https://gcmd.nasa.gov/earth',
        },
      ]);

      const tagify = document.querySelector('#input-sciencekeyword')._tagify;
      expect(tagify.addTags).toHaveBeenCalledWith([
        expect.objectContaining({ value: 'Earth Science' }),
      ]);
    });

    test('routes GCMD keywords by subjectScheme when no schemeURI (DataCite JSON)', async () => {
      await mod.prefillKeywords([
        {
          subject: 'EARTH SCIENCE > SOLID EARTH > GRAVITY/GRAVITATIONAL FIELD',
          subjectScheme: 'NASA/GCMD Earth Science Keywords',
        },
      ]);

      const tagify = document.querySelector('#input-sciencekeyword')._tagify;
      expect(tagify.addTags).toHaveBeenCalledWith([
        expect.objectContaining({ value: 'EARTH SCIENCE > SOLID EARTH > GRAVITY/GRAVITATIONAL FIELD' }),
      ]);
      // Must NOT go to free keywords
      const tagifyFree = document.querySelector('#input-freekeyword')._tagify;
      expect(tagifyFree.addTags).not.toHaveBeenCalled();
    });

    test('routes GCMD Platforms by subjectScheme', async () => {
      await mod.prefillKeywords([
        {
          subject: 'GRACE-FO',
          subjectScheme: 'NASA/GCMD Platforms',
        },
      ]);

      const tagify = document.querySelector('#input-platforms')._tagify;
      expect(tagify.addTags).toHaveBeenCalledWith([
        expect.objectContaining({ value: 'GRACE-FO' }),
      ]);
    });

    test('routes GCMD Instruments by subjectScheme', async () => {
      await mod.prefillKeywords([
        {
          subject: 'GRACE-FO ACC',
          subjectScheme: 'NASA/GCMD Instruments',
        },
      ]);

      const tagify = document.querySelector('#input-instruments')._tagify;
      expect(tagify.addTags).toHaveBeenCalledWith([
        expect.objectContaining({ value: 'GRACE-FO ACC' }),
      ]);
    });

    test('classifyDoiSubject thesaurus groups are THESAURUS_CONFIG keys', () => {
      const source = fs.readFileSync(path.resolve(__dirname, '../../js/thesaurusConfig.js'), 'utf8');
      const start = source.indexOf('export const THESAURUS_CONFIG = {');
      const end = source.indexOf('\n};', start);
      const configKeys = [...source.slice(start, end).matchAll(/\n {4}(\w+): \{/g)].map(match => match[1]);

      const cases = [
        [{ schemeURI: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/sciencekeywords' }, 'science_keywords'],
        [{ subjectScheme: 'NASA/GCMD Earth Science Keywords' }, 'science_keywords'],
        [{ schemeURI: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/platforms' }, 'platforms'],
        [{ subjectScheme: 'NASA/GCMD Platforms' }, 'platforms'],
        [{ subjectScheme: 'GCMD Platforms' }, 'platforms'],
        [{ schemeURI: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments' }, 'instruments'],
        [{ subjectScheme: 'NASA/GCMD Instruments' }, 'instruments'],
        [{ subjectScheme: 'GCMD Instruments' }, 'instruments'],
        [{ schemeURI: 'http://resource.geosciml.org/vocabulary/timescale/gts2020' }, 'chronostratigraphy'],
        [{ subjectScheme: 'International Chronostratigraphic Chart' }, 'chronostratigraphy'],
        [{ subjectScheme: 'Chronostratigraphic Chart' }, 'chronostratigraphy'],
        [{ schemeURI: 'http://www.eionet.europa.eu/gemet/gemetThesaurus' }, 'gemet'],
        [{ schemeURI: 'http://www.eionet.europa.eu/gemet/concept/' }, 'gemet'],
        [{ subjectScheme: 'GEMET - Concepts' }, 'gemet'],
        [{ schemeURI: 'https://epos-msl.uu.nl/voc/materials/1.3/example' }, 'msl'],
        [{ subject: 'Geochemistry' }, 'free'],
      ];

      const groups = cases.map(([subject, expected]) => {
        expect(mod.classifyDoiSubject(subject)).toBe(expected);
        return expected;
      });
      // free is uncontrolled text. msl uses its own input, outside THESAURUS_CONFIG.
      const thesaurusGroups = [...new Set(groups.filter(group => group !== 'free' && group !== 'msl'))];
      expect(configKeys).toEqual(expect.arrayContaining(thesaurusGroups));
    });

    test('loads the thesaurus vocabulary before importing DataCite keywords into Tagify', async () => {
      const tagify = document.querySelector('#input-instruments')._tagify;
      const canonical = 'Instruments > In Situ/Laboratory Instruments > Spectrometers/Radiometers > ICP-MS';
      const valueURI = 'https://gcmd.earthdata.nasa.gov/kms/concept/616bdf0f-8797-496b-af3d-50974baa470c';
      tagify.settings = {
        whitelist: [{
          value: canonical,
          id: valueURI,
          scheme: 'NASA/GCMD Instruments',
          schemeURI: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments',
          language: 'en',
        }],
        enforceWhitelist: true,
      };
      let releaseVocabulary;
      window.waitForThesaurusVocabulary = jest.fn(() => new Promise(resolve => {
        releaseVocabulary = resolve;
      }));

      const pending = mod.prefillKeywords([{
        subject: 'In Situ/Laboratory Instruments &gt; Spectrometers/Radiometers &gt; ICP-MS',
        subjectScheme: 'GCMD Instruments',
        schemeUri: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments',
        valueUri: valueURI,
      }]);

      expect(tagify.addTags).not.toHaveBeenCalled();
      releaseVocabulary('loaded');
      await pending;

      expect(window.waitForThesaurusVocabulary).toHaveBeenCalledWith('instruments');
      expect(tagify.addTags).toHaveBeenCalledWith([
        expect.objectContaining({
          value: canonical,
          id: valueURI,
          scheme: 'NASA/GCMD Instruments',
          schemeURI: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments',
          language: 'en',
        }),
      ]);
      expect(document.querySelector('#input-freekeyword')._tagify.addTags).not.toHaveBeenCalled();
      expect(tagify.settings.enforceWhitelist).toBe(true);
    });

    test('warns when a thesaurus keyword is absent from the loaded Tagify vocabulary', async () => {
      const warnSpy = jest.spyOn(console, 'warn').mockImplementation(() => {});
      const tagify = document.querySelector('#input-instruments')._tagify;
      tagify.settings = {
        whitelist: [{
          value: 'Instruments > In Situ/Laboratory Instruments > Spectrometers/Radiometers > ICP-MS',
          id: 'https://gcmd.earthdata.nasa.gov/kms/concept/616bdf0f-8797-496b-af3d-50974baa470c',
          scheme: 'NASA/GCMD Instruments',
          schemeURI: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments',
          language: 'en',
        }],
        enforceWhitelist: true,
      };
      window.waitForThesaurusVocabulary = jest.fn().mockResolvedValue('loaded');

      await mod.prefillKeywords([{
        subject: 'Instruments > Retired Instrument',
        subjectScheme: 'GCMD Instruments',
        schemeUri: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments',
        valueUri: 'https://gcmd.earthdata.nasa.gov/kms/concept/00000000-0000-0000-0000-000000000000',
      }]);

      expect(tagify.addTags).not.toHaveBeenCalled();
      expect(document.querySelector('#input-freekeyword')._tagify.addTags).not.toHaveBeenCalled();
      expect(warnSpy).toHaveBeenCalledWith(
        'Metadata export by DOI: Thesaurus keyword could not be imported into Tagify, because it is not in whitelist:',
        expect.objectContaining({
          thesaurus: 'instruments',
          keyword: 'Instruments > Retired Instrument',
          valueURI: 'https://gcmd.earthdata.nasa.gov/kms/concept/00000000-0000-0000-0000-000000000000',
        })
      );
      warnSpy.mockRestore();
    });

    test('handles empty subjects', async () => {
      await mod.prefillKeywords([]);
      const tagify = document.querySelector('#input-freekeyword')._tagify;
      expect(tagify.addTags).not.toHaveBeenCalled();
    });

    test('decodes HTML entities in keyword values', async () => {
      await mod.prefillKeywords([
        { subject: 'EARTH SCIENCE &gt; SOLID EARTH &gt; GEODETICS' },
      ]);

      const tagify = document.querySelector('#input-freekeyword')._tagify;
      expect(tagify.addTags).toHaveBeenCalledWith([
        expect.objectContaining({ value: 'EARTH SCIENCE > SOLID EARTH > GEODETICS' }),
      ]);
    });
  });

  /* ── prefillFunding ─────────────────────────────────────────── */

  describe('prefillFunding', () => {
    beforeEach(() => {
      document.body.innerHTML = `
        <div class="row">
          <input name="funder[]" />
          <input name="funderId[]" />
          <input name="funderidtyp[]" />
          <input name="grantNummer[]" />
          <input name="grantName[]" />
          <input name="awardURI[]" />
        </div>
        <button id="button-fundingreference-add"></button>
      `;
    });

    test('fills funding reference fields', () => {
      mod.prefillFunding([
        {
          funderName: 'DFG',
          funderIdentifier: 'https://doi.org/10.13039/501100001659',
          funderIdentifierType: 'Crossref Funder ID',
          awardNumber: 'ABC-123',
          awardTitle: 'Test Project',
          awardURI: 'https://example.org/award',
        },
      ]);

      expect($('input[name="funder[]"]').val()).toBe('DFG');
      expect($('input[name="grantNummer[]"]').val()).toBe('ABC-123');
      expect($('input[name="grantName[]"]').val()).toBe('Test Project');
    });
  });

  /* ── prefillRelatedWorks ────────────────────────────────────── */

  describe('prefillRelatedWorks', () => {
    beforeEach(() => {
      document.body.innerHTML = `
        <div class="row">
          <input name="rIdentifier[]" />
          <select name="rIdentifierType[]">
            <option value="DOI">DOI</option>
            <option value="URL">URL</option>
          </select>
          <select name="relation[]">
            <option value="">--</option>
            <option value="1">Is Cited By</option>
            <option value="2">Cites</option>
            <option value="3">Is Documented By</option>
            <option value="4">Has Part</option>
          </select>
        </div>
        <button id="button-relatedwork-add"></button>
      `;
      window.ELMO_FEATURES = {};
    });

    test('fills related identifier fields', () => {
      mod.prefillRelatedWorks([
        {
          relatedIdentifier: '10.1234/related',
          relatedIdentifierType: 'DOI',
          relationType: 'IsCitedBy',
        },
      ]);

      expect($('input[name="rIdentifier[]"]').val()).toBe('10.1234/related');
      expect($('select[name="rIdentifierType[]"]').val()).toBe('DOI');
    });

    test('matches CamelCase relation type to spaced option text', () => {
      mod.prefillRelatedWorks([
        {
          relatedIdentifier: '10.1234/doc',
          relatedIdentifierType: 'DOI',
          relationType: 'IsDocumentedBy',
        },
      ]);

      expect($('select[name="relation[]"]').val()).toBe('3');
    });

    test('matches multi-word CamelCase relation (HasPart)', () => {
      mod.prefillRelatedWorks([
        {
          relatedIdentifier: '10.1234/part',
          relatedIdentifierType: 'DOI',
          relationType: 'HasPart',
        },
      ]);

      expect($('select[name="relation[]"]').val()).toBe('4');
    });

    test('handles empty array gracefully', () => {
      mod.prefillRelatedWorks([]);
      expect($('input[name="rIdentifier[]"]').val()).toBe('');
    });

    test('passes all Related Works to the stack in one call', () => {
      window.relatedWorkStack = { setRelatedWorks: jest.fn() };

      mod.prefillRelatedWorks([
        {
          relatedIdentifier: '10.1234/related',
          relatedIdentifierType: 'DOI',
          relationType: 'IsReferencedBy',
        },
        {
          relatedIdentifier: 'https://example.org/documentation',
          relatedIdentifierType: 'URL',
          relationType: 'IsDocumentedBy',
        },
      ]);

      expect(window.relatedWorkStack.setRelatedWorks).toHaveBeenCalledTimes(1);
      expect(window.relatedWorkStack.setRelatedWorks).toHaveBeenCalledWith([
        {
          identifier: '10.1234/related',
          identifierType: 'DOI',
          relation: 'IsReferencedBy',
          relationId: '',
        },
        {
          identifier: 'https://example.org/documentation',
          identifierType: 'URL',
          relation: 'IsDocumentedBy',
          relationId: '',
        },
      ]);
    });

    test('keeps IsCollectedBy out of the Related Work stack when Used Instruments are enabled', () => {
      jest.useFakeTimers();
      window.ELMO_FEATURES = { showUsedInstruments: true };
      window.relatedWorkStack = { setRelatedWorks: jest.fn() };
      window.usedInstrumentsModule = {
        loadInstrumentsFromAPI: jest.fn(),
        addInstrumentsByData: jest.fn(),
      };

      mod.prefillRelatedWorks([
        {
          relatedIdentifier: '10.1234/related',
          relatedIdentifierType: 'DOI',
          relationType: 'IsReferencedBy',
        },
        {
          relatedIdentifier: 'https://hdl.handle.net/1234/instrument',
          relatedIdentifierType: 'Handle',
          relationType: 'IsCollectedBy',
        },
      ]);

      expect(window.relatedWorkStack.setRelatedWorks).toHaveBeenCalledWith([
        {
          identifier: '10.1234/related',
          identifierType: 'DOI',
          relation: 'IsReferencedBy',
          relationId: '',
        },
      ]);
      expect(window.usedInstrumentsModule.loadInstrumentsFromAPI).toHaveBeenCalledTimes(1);

      jest.runAllTimers();
      expect(window.usedInstrumentsModule.addInstrumentsByData).toHaveBeenCalledWith([
        {
          pid: 'https://hdl.handle.net/1234/instrument',
          pidType: 'Handle',
          name: 'https://hdl.handle.net/1234/instrument',
          instrumentTypes: [],
        },
      ]);
      jest.useRealTimers();
    });
  });

  /* ── prefillRights ──────────────────────────────────────────── */

  describe('prefillRights', () => {
    beforeEach(() => { window.elmo = { licenses: { setMetadata: jest.fn().mockResolvedValue() } }; });
    afterEach(() => { delete window.elmo; });

    test.each(['cc-by-4.0', 'CC0-1.0', 'custom-2.1'])('preserves identifier %s, text and scheme for the shared selection', async identifier => {
      await mod.prefillRights([{ rightsIdentifier: identifier, rights: 'Original terms', rightsUri: 'urn:example:terms', schemeUri: 'urn:example:scheme', rightsIdentifierScheme: 'Custom' }]);
      expect(window.elmo.licenses.setMetadata).toHaveBeenCalledWith({ identifier, name: 'Original terms', uri: 'urn:example:terms', scheme_uri: 'urn:example:scheme', scheme_name: 'Custom' });
    });

    test('retains URI-only rights without guessing or truncating an identifier', async () => {
      await mod.prefillRights([{ rights: 'CC0', rightsUri: 'https://spdx.org/licenses/CC0-1.0.html' }]);
      expect(window.elmo.licenses.setMetadata).toHaveBeenCalledWith({ identifier: null, name: 'CC0', uri: 'https://spdx.org/licenses/CC0-1.0.html', scheme_uri: null, scheme_name: null });
    });

    test('clears rights when the imported document has none', async () => {
      await mod.prefillRights([]);
      expect(window.elmo.licenses.setMetadata).toHaveBeenCalledWith(null);
    });
  });

  /* ── buildPrefillPreview ────────────────────────────────────── */

  describe('buildPrefillPreview', () => {
    test('renders title and authors in preview table', () => {
      const html = mod.buildPrefillPreview({
        titles: [{ title: 'Test Dataset' }],
        creators: [
          { familyName: 'Doe', givenName: 'Jane' },
          { familyName: 'Smith', givenName: 'John' },
        ],
        publicationYear: 2024,
        types: { resourceTypeGeneral: 'Dataset' },
        rightsList: [{ rights: 'CC BY 4.0', rightsIdentifier: 'CC-BY-4.0' }],
      });

      expect(html).toContain('Test Dataset');
      expect(html).toContain('Doe, Jane');
      expect(html).toContain('Smith, John');
      expect(html).toContain('2024');
      expect(html).toContain('Dataset');
      expect(html).toContain('CC BY 4.0');
    });

    test('truncates long author lists', () => {
      const html = mod.buildPrefillPreview({
        titles: [],
        creators: [
          { familyName: 'A', givenName: 'A' },
          { familyName: 'B', givenName: 'B' },
          { familyName: 'C', givenName: 'C' },
          { familyName: 'D', givenName: 'D' },
          { familyName: 'E', givenName: 'E' },
        ],
      });

      expect(html).toContain('(+2)');
    });

    test('escapes HTML in preview', () => {
      const html = mod.buildPrefillPreview({
        titles: [{ title: '<script>alert(1)</script>' }],
      });

      expect(html).not.toContain('<script>');
      expect(html).toContain('&lt;script&gt;');
    });
  });

  /* ── applyDoiPrefill (integration) ──────────────────────────── */

  describe('applyDoiPrefill', () => {
    beforeEach(() => {
      document.body.innerHTML = `
        <input id="input-resourceinformation-doi" />
        <input id="input-resourceinformation-publicationyear" />
        <input id="input-resourceinformation-version" />
        <input id="input-resourceinformation-language" />
        <select id="input-resourceinformation-resourcetype">
          <option value="1">Dataset</option>
        </select>
        <div class="row">
          <input name="title[]" />
          <select id="input-resourceinformation-titletype">
            <option value="1">Main Title</option>
          </select>
        </div>
        <div data-creator-row>
          <input name="orcids[]" />
          <input name="familynames[]" />
          <input name="givennames[]" />
          <input name="personAffiliation[]" />
          <input name="authorPersonRorIds[]" />
          <input name="contacts[]" type="checkbox" />
          <div class="contact-person-input"><input name="cpEmail[]" /><input name="cpOnlineResource[]" /></div>
        </div>
        <textarea id="input-abstract"></textarea>
        <div id="collapse-abstract" class="collapse"></div>
        <input name="dateCreated" />
        <input id="input-freekeyword" />
        <input id="input-rights-license" />
      `;

      mountAuthorStack();
      attachTagify('#input-freekeyword');

      window.__clearInputFieldsSpy = jest.fn();
      window.loadClearInputFields = jest.fn().mockResolvedValue(window.__clearInputFieldsSpy);
    });

    test('applies all attributes to form fields', async () => {
      await mod.applyDoiPrefill({
        doi: '10.14454/qdd3-ps68',
        publicationYear: 2024,
        version: '1.0',
        titles: [{ title: 'Test' }],
        creators: [{ familyName: 'Doe', givenName: 'Jane', nameType: 'Personal', nameIdentifiers: [], affiliation: [] }],
        contributors: [],
        descriptions: [{ descriptionType: 'Abstract', description: 'Test abstract' }],
        dates: [{ dateType: 'Created', date: '2024-01-15' }],
        geoLocations: [],
        subjects: [{ subject: 'Test Keyword' }],
        relatedIdentifiers: [],
        fundingReferences: [],
        rightsList: [],
      });

      expect(window.loadClearInputFields).toHaveBeenCalled();
      expect(window.__clearInputFieldsSpy).toHaveBeenCalled();
      expect($('#input-resourceinformation-doi').val()).toBe('');
      expect($('input[name="familynames[]"]').val()).toBe('Doe');
      expect($('#input-abstract').val()).toBe('Test abstract');
      expect($('input[name="dateCreated"]').val()).toBe('2024-01-15');
    });

    test('waits for Related Work dropdowns before populating the stack', async () => {
      let resolveDropdowns;
      window.elmo.dropdownsReady = new Promise((resolve) => {
        resolveDropdowns = resolve;
      });
      window.relatedWorkStack = { setRelatedWorks: jest.fn() };

      const applying = mod.applyDoiPrefill({
        creators: [],
        contributors: [],
        descriptions: [],
        dates: [],
        geoLocations: [],
        subjects: [],
        relatedIdentifiers: [{
          relatedIdentifier: '10.1234/related',
          relatedIdentifierType: 'DOI',
          relationType: 'IsReferencedBy',
        }],
        fundingReferences: [],
        titles: [],
        rightsList: [],
      });

      await Promise.resolve();
      expect(window.relatedWorkStack.setRelatedWorks).not.toHaveBeenCalled();

      resolveDropdowns();
      await applying;

      expect(window.relatedWorkStack.setRelatedWorks).toHaveBeenCalledTimes(1);
    });

    test('ELMOGEM DOI prefill preserves GGMs fields', async () => {
      window.ELMO_FEATURES = { showGGMsProperties: true };

      await mod.applyDoiPrefill({
        doi: '10.5880/icgem.example',
        titles: [],
        creators: [],
        contributors: [],
        descriptions: [],
        dates: [],
        geoLocations: [],
        subjects: [],
        relatedIdentifiers: [],
        fundingReferences: [],
        rightsList: [],
      });

      expect(window.__clearInputFieldsSpy).toHaveBeenCalledWith({ preserveGgms: true });
    });
  });
});
