const { requireFresh } = require('./utils');

function parseXml(xml) {
  return new DOMParser().parseFromString(xml, 'application/xml');
}

const RESOURCE_BODY = '<identifier identifierType="DOI">10.5880/example</identifier>'
  + '<publicationYear>2026</publicationYear>'
  + '<resourceType resourceTypeGeneral="Dataset">Dataset</resourceType>'
  + '<version>3.0</version><language>en</language><titles><title>Main</title>'
  + '<title titleType="AlternativeTitle">Later</title>'
  + '<title titleType="TranslatedTitle">Earlier</title></titles>';

const READ_FIELDS = {
  doi: '10.5880/example',
  year: '2026',
  resourceType: 'Dataset',
  version: '3.0',
  language: 'en',
  titles: [
    { type: '', text: 'Main' },
    { type: 'AlternativeTitle', text: 'Later' },
    { type: 'TranslatedTitle', text: 'Earlier' }
  ]
};

describe('Resource Information DOM import', () => {
  const { readResourceInformation, parseResourceInformationMap } = requireFresh(
    '../../js/mappingXmlToInputFields.js'
  );

  beforeEach(() => {
    document.body.innerHTML = `
      <select id="input-resourceinformation-resourcetype"><option value="5">Dataset</option></select>
      <select id="input-resourceinformation-language"><option value="1">English</option></select>`;
  });

  test.each([
    ['DataCite namespace', `<resource xmlns="http://datacite.org/schema/kernel-4">${RESOURCE_BODY}</resource>`],
    ['no namespace', `<resource>${RESOURCE_BODY}</resource>`],
    ['envelope', `<metadata xmlns:dc="http://datacite.org/schema/kernel-4"><dc:resource>${RESOURCE_BODY}</dc:resource></metadata>`]
  ])('reads resource fields and ordered titles from %s', (_label, xml) => {
    expect(readResourceInformation(parseXml(xml))).toEqual(READ_FIELDS);
  });

  test('reads resourceTypeGeneral from types/resourceType', () => {
    const xml = `<resource xmlns="http://datacite.org/schema/kernel-4">
      <types><resourceType resourceTypeGeneral="Software">Software</resourceType></types>
    </resource>`;

    expect(readResourceInformation(parseXml(xml)).resourceType).toBe('Software');
  });

  test('ignores a resource in another namespace', () => {
    const xml = `<metadata xmlns:o="http://example.org/other">
      <o:resource><o:identifier>nope</o:identifier></o:resource>
    </metadata>`;

    expect(readResourceInformation(parseXml(xml))).toEqual({
      doi: '', year: '', resourceType: '', version: '', language: '', titles: []
    });
  });

  test('resolves vocabulary IDs and preserves title order and version', () => {
    expect(parseResourceInformationMap({
      doi: '10.5880/example',
      year: '2026',
      resourceType: 'Dataset',
      version: '3.0',
      language: 'en',
      titles: [
        { type: '', text: 'Main' },
        { type: 'AlternativeTitle', text: 'Second' },
        { type: 'TranslatedTitle', text: 'First' }
      ]
    }, { en: '1' }, {
      '': '1', AlternativeTitle: '2', TranslatedTitle: '3'
    })).toEqual({
      doi: '10.5880/example', year: '2026', resourceTypeId: '5', version: '3.0', languageId: '1',
      titles: [
        { key: 'main', text: 'Main', typeId: '1', position: 0 },
        { key: 'import-1', text: 'Second', typeId: '2', position: 1 },
        { key: 'import-2', text: 'First', typeId: '3', position: 2 }
      ]
    });
  });
});
