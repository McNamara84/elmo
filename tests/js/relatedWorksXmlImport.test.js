const { requireFresh } = require('./utils');

function parseXml(xml) {
  return new DOMParser().parseFromString(xml, 'application/xml');
}

function identifierTuples(entries) {
  return entries.map((entry) => [entry.identifier, entry.relation, entry.identifierType]);
}

describe('Related Works XML import', () => {
  let mapping;

  beforeEach(() => {
    document.body.innerHTML = `
      <form id="form-mde">
        <div data-related-work-formgroup>
          <input type="hidden" name="relatedWorksPayload" value="[]">
          <div data-related-work-stack></div>
        </div>
      </form>
    `;
    window.elmo = {};
    window.ELMO_FEATURES = {};
    window.loadClearInputFields = () => Promise.resolve(() => {});
    mapping = requireFresh('../../js/mappingXmlToInputFields.js');
  });

  afterEach(() => {
    delete window.relatedWorkStack;
    delete window.usedInstrumentsModule;
    delete window.ELMO_FEATURES;
    delete window.elmo;
  });

  test('reads default-namespace identifiers in document order', () => {
    const entries = mapping.readRelatedWorks(parseXml(`
      <resource xmlns="http://datacite.org/schema/kernel-4">
        <relatedIdentifiers>
          <relatedIdentifier relatedIdentifierType="DOI" relationType="IsReferencedBy"> 10.1234/one </relatedIdentifier>
          <relatedIdentifier relatedIdentifierType="URL" relationType="IsDocumentedBy">https://example.org/a?x=1&amp;y=2</relatedIdentifier>
        </relatedIdentifiers>
      </resource>
    `));

    expect(identifierTuples(entries)).toEqual([
      ['10.1234/one', 'IsReferencedBy', 'DOI'],
      ['https://example.org/a?x=1&y=2', 'IsDocumentedBy', 'URL']
    ]);
    expect(entries.every((entry) => entry.relationId === '')).toBe(true);
  });

  test('reads a prefixed DataCite resource inside an envelope', () => {
    expect(identifierTuples(mapping.readRelatedWorks(parseXml(`
      <envelope xmlns:dc="http://datacite.org/schema/kernel-4">
        <header>ELMO</header>
        <dc:resource>
          <dc:relatedIdentifiers>
            <dc:relatedIdentifier relatedIdentifierType="Handle" relationType="IsSupplementTo">21.11157/example</dc:relatedIdentifier>
          </dc:relatedIdentifiers>
        </dc:resource>
      </envelope>
    `)))).toEqual([
      ['21.11157/example', 'IsSupplementTo', 'Handle']
    ]);
  });

  test('reads a namespace-free legacy document', () => {
    expect(identifierTuples(mapping.readRelatedWorks(parseXml(`
      <resource>
        <relatedIdentifiers>
          <relatedIdentifier relatedIdentifierType="DOI" relationType="Cites">10.1234/legacy</relatedIdentifier>
        </relatedIdentifiers>
      </resource>
    `)))).toEqual([
      ['10.1234/legacy', 'Cites', 'DOI']
    ]);
  });

  test('reads the DataCite section inside an ICGEM document', () => {
    expect(identifierTuples(mapping.readRelatedWorks(parseXml(`
      <icgemMetadata xmlns:dc="http://datacite.org/schema/kernel-4">
        <gravityFieldModel/>
        <dc:resource>
          <dc:relatedIdentifiers>
            <dc:relatedIdentifier relatedIdentifierType="DOI" relationType="IsSourceOf">10.1234/icgem</dc:relatedIdentifier>
          </dc:relatedIdentifiers>
        </dc:resource>
      </icgemMetadata>
    `)))).toEqual([
      ['10.1234/icgem', 'IsSourceOf', 'DOI']
    ]);
  });

  test('optionally excludes Used Instruments', () => {
    const xml = `
      <resource xmlns="http://datacite.org/schema/kernel-4">
        <relatedIdentifiers>
          <relatedIdentifier relatedIdentifierType="Handle" relationType="IsCollectedBy">21.11157/instrument</relatedIdentifier>
          <relatedIdentifier relatedIdentifierType="DOI" relationType="IsReferencedBy">10.1234/work</relatedIdentifier>
        </relatedIdentifiers>
      </resource>
    `;
    const document = parseXml(xml);

    expect(identifierTuples(mapping.readRelatedWorks(document))).toEqual([
      ['21.11157/instrument', 'IsCollectedBy', 'Handle'],
      ['10.1234/work', 'IsReferencedBy', 'DOI']
    ]);
    expect(identifierTuples(mapping.readRelatedWorks(document, { excludeIsCollectedBy: true }))).toEqual([
      ['10.1234/work', 'IsReferencedBy', 'DOI']
    ]);
  });

  test('ignores related identifiers in another namespace', () => {
    expect(mapping.readRelatedWorks(parseXml(`
      <metadata xmlns:o="http://example.org/other">
        <o:relatedIdentifiers>
          <o:relatedIdentifier relatedIdentifierType="DOI" relationType="Cites">10.1234/other</o:relatedIdentifier>
        </o:relatedIdentifiers>
      </metadata>
    `))).toEqual([]);
  });

  test('sends one ordered bulk update and leaves IsCollectedBy to Used Instruments', async () => {
    const sourceDocument = parseXml(`
      <resource xmlns="http://datacite.org/schema/kernel-4">
        <relatedIdentifiers>
          <relatedIdentifier relatedIdentifierType="DOI" relationType="IsReferencedBy">10.1234/one</relatedIdentifier>
          <relatedIdentifier relatedIdentifierType="Handle" relationType="IsCollectedBy">21.11157/instrument</relatedIdentifier>
          <relatedIdentifier relatedIdentifierType="DOI" relationType="IsDocumentedBy">10.1234/two</relatedIdentifier>
        </relatedIdentifiers>
      </resource>
    `);
    const onProgress = jest.fn();
    window.ELMO_FEATURES.showUsedInstruments = true;
    window.relatedWorkStack = {
      setRelatedWorks: jest.fn().mockResolvedValue([])
    };

    const entries = await mapping.processRelatedWorks(sourceDocument, jest.fn(), {
      onProgress,
      batchSize: 25
    });

    expect(entries.map((entry) => entry.identifier)).toEqual(['10.1234/one', '10.1234/two']);
    expect(window.relatedWorkStack.setRelatedWorks).toHaveBeenCalledTimes(1);
    expect(window.relatedWorkStack.setRelatedWorks).toHaveBeenCalledWith(
      entries,
      expect.objectContaining({ bulk: true, batchSize: 25, onProgress })
    );
  });

  test('clears the Related Works stack if batched card rendering fails', async () => {
    const sourceDocument = parseXml(`
      <resource>
        <relatedIdentifiers>
          <relatedIdentifier relatedIdentifierType="DOI" relationType="Cites">10.1234/fails</relatedIdentifier>
        </relatedIdentifiers>
      </resource>
    `);
    window.relatedWorkStack = {
      setRelatedWorks: jest.fn()
        .mockRejectedValueOnce(new Error('Card rendering failed'))
        .mockReturnValueOnce([])
    };

    await expect(mapping.processRelatedWorks(sourceDocument, jest.fn()))
      .rejects.toThrow('Could not render Related Works');

    expect(window.relatedWorkStack.setRelatedWorks).toHaveBeenLastCalledWith([]);
  });

  test('keeps namespace-free IsCollectedBy identifiers in the Used Instruments path', async () => {
    window.ELMO_FEATURES.showUsedInstruments = true;
    window.usedInstrumentsModule = {
      addInstrumentsByPid: jest.fn(),
      loadInstrumentsFromAPI: jest.fn().mockResolvedValue({ dataLoaded: false }),
      upgradeInstrumentTags: jest.fn()
    };
    const sourceDocument = parseXml(`
      <resource>
        <relatedIdentifiers>
          <relatedIdentifier relatedIdentifierType="Handle" relationType="IsCollectedBy">
            21.11157/instrument
          </relatedIdentifier>
        </relatedIdentifiers>
      </resource>
    `);
    const resolver = (prefix) => prefix === 'ns'
      ? 'http://datacite.org/schema/kernel-4'
      : null;

    mapping.processUsedInstruments(sourceDocument, resolver);
    await Promise.resolve();

    expect(window.usedInstrumentsModule.addInstrumentsByPid).toHaveBeenCalledWith([
      { pid: '21.11157/instrument', pidType: 'Handle' }
    ]);
    expect(window.usedInstrumentsModule.upgradeInstrumentTags).not.toHaveBeenCalled();

    delete window.usedInstrumentsModule;
  });

  test('skips reading when the Related Works feature is disabled', async () => {
    document.body.innerHTML = '<form id="form-mde"></form>';

    await expect(mapping.processRelatedWorks(
      parseXml('<resource/>'),
      jest.fn()
    )).resolves.toEqual([]);

    expect(window.relatedWorkStack).toBeUndefined();
  });
});
