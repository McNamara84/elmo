const { requireFresh } = require("./utils");

function loadMappingModule(contextOverrides = {}) {
  window.loadClearInputFields = window.loadClearInputFields
    || (() => Promise.resolve(() => {}));
  if (contextOverrides.$) {
    global.$ = contextOverrides.$;
    window.$ = contextOverrides.$;
  }
  return requireFresh("../../js/mappingXmlToInputFields.js");
}

function createJQuery() {
  const map = new WeakMap();
  const $ = (sel) => {
    const el = typeof sel === "string" ? document.querySelector(sel) : sel;
    if (!el) return { length: 0, find: () => $(null), val: () => {}, trigger: jest.fn(), click: jest.fn() };
    if (map.has(el)) return map.get(el);
    const obj = {
      length: 1,
      element: el,
      find: (s) => $(el.querySelector(s)),
      closest: (s) => $(el.closest(s)),
      last() { return this; },
      val(v) {
        if (v === undefined) return this.element.value;
        this.element.value = v;
        return this;
      },
      trigger: jest.fn(),
      click: jest.fn(),
    };
    map.set(el, obj);
    return obj;
  };
  return $;
}

describe("mappingXmlToInputFields helpers", () => {
  test('loads mixed DataCite contributors in document order and merges roles', () => {
    const setContributors = jest.fn();
    window.contributorStack = { setContributors };
    window.authorStack = { setAuthors: jest.fn(), collectPayload: () => [{ type: 'person', familyname: 'Creator', givenname: 'Alice' }] };
    const ctx = loadMappingModule();
    const resolver = prefix => prefix === 'ns' ? 'http://datacite.org/schema/kernel-4' : null;
    const xml = new DOMParser().parseFromString(`<resource xmlns="http://datacite.org/schema/kernel-4"><contributors>
      <contributor contributorType="HostingInstitution"><contributorName nameType="Organizational">Institute</contributorName></contributor>
      <contributor contributorType="ContactPerson"><contributorName nameType="Personal">Doe, Jane</contributorName><givenName>Jane</givenName><familyName>Doe</familyName></contributor>
      <contributor contributorType="DataCollector"><contributorName nameType="Personal">Doe, Jane</contributorName><givenName>Jane</givenName><familyName>Doe</familyName></contributor>
      <contributor contributorType="ContactPerson"><contributorName nameType="Personal">Creator, Alice</contributorName><givenName>Alice</givenName><familyName>Creator</familyName></contributor>
    </contributors></resource>`, 'application/xml');
    ctx.processContributors(xml, resolver);
    const entries = setContributors.mock.calls[0][0];
    expect(entries.map(entry => entry.type)).toEqual(['institution', 'person']);
    expect(entries[1].roles).toEqual(['Contact Person', 'Data Collector']);
    delete window.contributorStack;
    delete window.authorStack;
  });

  test('loads unmatched ISO institution contact with email and website', () => {
    const setContributors = jest.fn();
    window.contributorStack = { setContributors };
    window.ELMO_FEATURES = { showContactInstitution: true };
    const ctx = loadMappingModule();
    const xml = new DOMParser().parseFromString(`<root xmlns:gmd="http://www.isotc211.org/2005/gmd" xmlns:gco="http://www.isotc211.org/2005/gco"><gmd:pointOfContact><gmd:CI_ResponsibleParty>
      <gmd:organisationName><gco:CharacterString>Institute</gco:CharacterString></gmd:organisationName>
      <gmd:contactInfo><gmd:CI_Contact><gmd:address><gmd:CI_Address><gmd:electronicMailAddress><gco:CharacterString>info@example.org</gco:CharacterString></gmd:electronicMailAddress></gmd:CI_Address></gmd:address>
      <gmd:onlineResource><gmd:CI_OnlineResource><gmd:linkage><gmd:URL>https://example.org</gmd:URL></gmd:linkage></gmd:CI_OnlineResource></gmd:onlineResource></gmd:CI_Contact></gmd:contactInfo>
    </gmd:CI_ResponsibleParty></gmd:pointOfContact></root>`, 'application/xml');
    ctx.processContributors(xml, () => null);
    expect(setContributors.mock.calls[0][0]).toEqual([expect.objectContaining({
      type: 'institution', institutionname: 'Institute', roles: ['Contact Person'],
      email: 'info@example.org', website: 'https://example.org'
    })]);
    delete window.contributorStack;
    delete window.ELMO_FEATURES;
  });

  test("processResourceType selects option matching resourceTypeGeneral", () => {
    document.body.innerHTML = `
      <select id="input-resourceinformation-resourcetype">
        <option value="Dataset">Dataset</option>
        <option value="Software">Software</option>
      </select>`;

    const ctx = loadMappingModule();
    const nsResolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;

    const xml = `<ns:resource xmlns:ns=\"http://datacite.org/schema/kernel-4\">
      <ns:resourceType resourceTypeGeneral=\"Dataset\">Genome Sequencing Data</ns:resourceType>
    </ns:resource>`;
    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");

    ctx.processResourceType(xmlDoc, nsResolver);
    const select = document.getElementById("input-resourceinformation-resourcetype");
    expect(select.value).toBe("Dataset");
  });

  test("URI-only rights do not invent an identifier", () => {
    const ctx = loadMappingModule();
    const xml = `<rights rightsURI=\"https://spdx.org/licenses/CC0-1.0.html\">CC0 1.0</rights>`;
    const node = new DOMParser().parseFromString(xml, "application/xml").documentElement;
    expect(ctx.extractLicenseIdentifier(node)).toBe("");
    expect(ctx.extractLicenseMetadata(node).uri).toBe("https://spdx.org/licenses/CC0-1.0.html");
  });

  test("mapTitleType maps known types to option values", () => {
    const ctx = loadMappingModule();
    const mapping = {
      MainTitle: "6",
      AlternativeTitle: "1",
      TranslatedTitle: "16",
      "": "6",
    };
    expect(ctx.mapTitleType("AlternativeTitle", mapping)).toBe("1");
    expect(ctx.mapTitleType("TranslatedTitle", mapping)).toBe("16");
    expect(ctx.mapTitleType("UnknownType", mapping)).toBe("6");
  });

  test("normalizeRole inserts whitespace in contributor roles", () => {
    const ctx = loadMappingModule();
    expect(ctx.normalizeRole("DataCurator")).toBe("Data Curator");
  });

  test("findLabNameById returns lab info from labData", () => {
    const ctx = loadMappingModule();
    ctx.setLabData([{identifier: 'MSL-001', name: 'Max Planck Institute for Astronomy', display_name: 'Max Planck Institute for Astronomy - Max Planck Society', affiliation_name: 'Max Planck Society', affiliation_ror: 'https://ror.org/05y42nb95', scientific_domain: 'Astronomy', country: 'Germany'}]);
    const lab = ctx.findLabNameById("MSL-001");

    expect(lab).toEqual({ identifier: "MSL-001", name: "Max Planck Institute for Astronomy",
      display_name: "Max Planck Institute for Astronomy - Max Planck Society", affiliation_name: "Max Planck Society", affiliation_ror: "https://ror.org/05y42nb95", scientific_domain: "Astronomy", country: "Germany" });
  });

  test("getNodeText returns trimmed text for relative paths", () => {
    const ctx = loadMappingModule();
    const xml = `<root><parent id="p1"><child>  Value </child></parent></root>`;
    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    const parent = xmlDoc.getElementById("p1");
    const text = ctx.getNodeText(parent, "child", xmlDoc, null);
    expect(text).toBe("Value");
  });

  test("processCreators sends mixed creators to authorStack when available", () => {
    const setAuthors = jest.fn();
    window.authorStack = { setAuthors };
    const ctx = loadMappingModule();
    const xml = `<ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
      <ns:creators>
        <ns:creator>
          <ns:creatorName nameType="Personal">Doe, Jane</ns:creatorName>
          <ns:givenName>Jane</ns:givenName>
          <ns:familyName>Doe</ns:familyName>
          <ns:nameIdentifier nameIdentifierScheme="ORCID">https://orcid.org/0000-0002-1825-0097</ns:nameIdentifier>
          <ns:affiliation affiliationIdentifier="https://ror.org/04z8jg394">GFZ</ns:affiliation>
          <ns:affiliation>Additional University</ns:affiliation>
        </ns:creator>
        <ns:creator>
          <ns:creatorName nameType="Organizational">Payload Institute</ns:creatorName>
          <ns:affiliation affiliationIdentifier="https://ror.org/03qjp1d79">Helmholtz</ns:affiliation>
        </ns:creator>
        <ns:creator>
          <ns:creatorName nameType="Personal">Sukarno</ns:creatorName>
          <ns:familyName>Sukarno</ns:familyName>
        </ns:creator>
      </ns:creators>
    </ns:resource>`;
    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    const resolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;

    try {
      ctx.processCreators(xmlDoc, resolver);

      expect(setAuthors).toHaveBeenCalledWith([
        expect.objectContaining({
          type: "person",
          familyname: "Doe",
          givenname: "Jane",
          orcid: "0000-0002-1825-0097",
          affiliations: [
            { label: "GFZ", rorId: "04z8jg394" },
            { label: "Additional University", rorId: "" }
          ]
        }),
        expect.objectContaining({
          type: "institution",
          institutionname: "Payload Institute",
          affiliations: [{ label: "Helmholtz", rorId: "03qjp1d79" }]
        }),
        expect.objectContaining({
          type: "person",
          familyname: "Sukarno",
          givenname: ""
        })
      ]);
    } finally {
      delete window.authorStack;
    }
  });

  test("processContactPersons restores contact state for a mononymous authorStack entry", () => {
    const setAuthors = jest.fn();
    window.authorStack = {
      collectPayload: jest.fn(() => [{
        type: "person",
        familyname: "Sukarno",
        givenname: "",
        orcid: "",
        isContact: false,
        email: "",
        website: "",
        affiliations: []
      }]),
      setAuthors
    };
    const ctx = loadMappingModule();
    const xml = `<ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
      <ns:contributors>
        <ns:contributor contributorType="ContactPerson">
          <ns:contributorName nameType="Personal">Sukarno</ns:contributorName>
          <ns:familyName>Sukarno</ns:familyName>
        </ns:contributor>
      </ns:contributors>
    </ns:resource>`;
    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");

    try {
      ctx.processContactPersons(xmlDoc);

      expect(setAuthors).toHaveBeenCalledWith([
        expect.objectContaining({
          type: "person",
          familyname: "Sukarno",
          givenname: "",
          isContact: true,
          email: "",
          website: ""
        })
      ]);
    } finally {
      delete window.authorStack;
    }
  });

  test("license metadata preserves identifier versions and custom schema attributes", () => {
    const ctx = loadMappingModule();
    const node = new DOMParser().parseFromString('<rights rightsIdentifier="Custom-4.0" rightsURI="urn:example:terms" schemeURI="urn:example:scheme" rightsIdentifierScheme="Local">Original terms</rights>', 'application/xml').documentElement;
    expect(ctx.extractLicenseMetadata(node)).toEqual({ identifier: 'Custom-4.0', name: 'Original terms', uri: 'urn:example:terms', scheme_uri: 'urn:example:scheme', scheme_name: 'Local' });
  });

  test("processFunders populates fields including award URI", () => {
    document.body.innerHTML = `
      <div id="group-fundingreference">
        <div class="row">
          <input name="funder[]" />
          <input name="funderId[]" />
          <input name="funderidtyp[]" />
          <input name="grantNummer[]" />
          <input name="grantName[]" />
          <input name="awardURI[]" />
        </div>
      </div>
      <button id="button-fundingreference-add"></button>`;

    const $ = createJQuery();
    const ctx = loadMappingModule({ $ });

    const xml = `
      <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
        <ns:fundingReferences>
          <ns:fundingReference>
            <ns:funderName>Test Fund</ns:funderName>
            <funderIdentifier funderIdentifierType="Crossref Funder ID">12345</funderIdentifier>
            <ns:awardNumber awardURI="https://example.com/award">AB123</ns:awardNumber>
            <ns:awardTitle>Award Title</ns:awardTitle>
          </ns:fundingReference>
        </ns:fundingReferences>
      </ns:resource>`;
    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    const resolver = (prefix) => prefix === 'ns' ? 'http://datacite.org/schema/kernel-4' : null;

    ctx.processFunders(xmlDoc, resolver);

    const row = $(document.querySelector("#group-fundingreference .row"));
    expect(row.find('input[name="funder[]"]').val()).toBe("Test Fund");
    expect(row.find('input[name="grantNummer[]"]').val()).toBe("AB123");
    expect(row.find('input[name="grantName[]"]').val()).toBe("Award Title");
    expect(row.find('input[name="awardURI[]"]').val()).toBe("https://example.com/award");
  });

  test("createLanguageMapping resolves API data and handles errors", async () => {
    const getJSON = jest.fn(() => Promise.resolve([
      { id: 1, code: "en", name: "English" },
      { id: 2, code: "de", name: "German" },
    ]));
    const ctx = loadMappingModule({ $: { getJSON } });
    const result = await ctx.createLanguageMapping();
    expect(getJSON).toHaveBeenCalled();
    expect(result).toEqual({ en: "1", de: "2" });

    const failingGetJSON = jest.fn(() => Promise.reject(new Error("fail")));
    const ctxFail = loadMappingModule({ $: { getJSON: failingGetJSON }, console: { ...console, error: jest.fn() } });
    const fallback = await ctxFail.createLanguageMapping();
    expect(failingGetJSON).toHaveBeenCalled();
    expect(fallback.en).toBe("1");
    expect(fallback.de).toBe("2");
  });

  test("createTitleTypeMapping resolves API data and handles errors", async () => {
    const getJSON = jest.fn(() => Promise.resolve([
      { id: 1, name: "Main Title" },
      { id: 2, name: "Alternative Title" },
    ]));
    const ctx = loadMappingModule({ $: { getJSON } });
    const result = await ctx.createTitleTypeMapping();
    expect(getJSON).toHaveBeenCalled();
    expect(result.MainTitle).toBe("1");
    expect(result.AlternativeTitle).toBe("2");

    const failingGetJSON = jest.fn(() => Promise.reject(new Error("fail")));
    const ctxFail = loadMappingModule({ $: { getJSON: failingGetJSON }, console: { ...console, error: jest.fn() } });
    const fallback = await ctxFail.createTitleTypeMapping();
    expect(failingGetJSON).toHaveBeenCalled();
    expect(fallback[""]).toBe("");
    expect(fallback.AlternativeTitle).toBe("");
    expect(fallback.MainTitle).toBe("");
    expect(fallback.TranslatedTitle).toBe("");
  });

  test("setLabDataInRow populates fields and triggers change", () => {
    document.body.innerHTML = `
      <div id="row">
        <select name="laboratoryName[]"><option></option><option value="Lab1 - Aff1">Lab1 - Aff1</option></select>
        <input name="laboratoryAffiliation[]" />
        <input name="laboratoryRorIds[]" />
        <input name="LabId[]" />
      </div>`;
    const $ = createJQuery();
    const ctx = loadMappingModule({ $ });

    ctx.setLabData([{
      identifier: 'LAB1', name: 'Lab1', display_name: 'Lab1 - Aff1', affiliation_name: 'Aff1', affiliation_ror: 'R1', scientific_domain: 'Test domain', country: 'Test country' }]);

    const row = $(document.getElementById("row"));
    ctx.setLabDataInRow(row, "LAB1");

    expect(row.find('select[name="laboratoryName[]"]').val()).toBe("Lab1 - Aff1");
    expect(row.find('input[name="laboratoryAffiliation[]"]').val()).toBe("Aff1");
    expect(row.find('input[name="laboratoryRorIds[]"]').val()).toBe("R1");
    expect(row.find('input[name="LabId[]"]').val()).toBe("LAB1");
    expect(row.find('select[name="laboratoryName[]"]').trigger).toHaveBeenCalledWith("change");
  });

  test("getGeoLocationData extracts boxes and points correctly", () => {
    const ctx = loadMappingModule();
    const nsResolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;
    const xml =
      `<ns:resource xmlns:ns=\"http://datacite.org/schema/kernel-4\">\n` +
      `  <ns:geoLocations>\n` +
      `    <ns:geoLocation>\n` +
      `      <ns:geoLocationBox>\n` +
      `        <ns:westBoundLongitude>-123.27</ns:westBoundLongitude>\n` +
      `        <ns:eastBoundLongitude>-123.02</ns:eastBoundLongitude>\n` +
      `        <ns:southBoundLatitude>49.195</ns:southBoundLatitude>\n` +
      `        <ns:northBoundLatitude>49.315</ns:northBoundLatitude>\n` +
      `      </ns:geoLocationBox>\n` +
      `    </ns:geoLocation>\n` +
      `    <ns:geoLocation>\n` +
      `      <ns:geoLocationPoint>\n` +
      `        <ns:pointLatitude>41.2827</ns:pointLatitude>\n` +
      `        <ns:pointLongitude>-101.1207</ns:pointLongitude>\n` +
      `      </ns:geoLocationPoint>\n` +
      `    </ns:geoLocation>\n` +
      `  </ns:geoLocations>\n` +
      `</ns:resource>`;

    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    const nodes = xmlDoc.evaluate(".//ns:geoLocations/ns:geoLocation", xmlDoc, nsResolver, XPathResult.ORDERED_NODE_SNAPSHOT_TYPE, null);
    const first = ctx.getGeoLocationData(nodes.snapshotItem(0), xmlDoc, nsResolver);
    const second = ctx.getGeoLocationData(nodes.snapshotItem(1), xmlDoc, nsResolver);

    expect(first).toEqual({
      place: "",
      latitudeMin: "49.195",
      latitudeMax: "49.315",
      longitudeMin: "-123.27",
      longitudeMax: "-123.02",
    });

    expect(second).toEqual({
      place: "",
      latitudeMin: "41.2827",
      latitudeMax: "",
      longitudeMin: "-101.1207",
      longitudeMax: "",
    });
  });

  test("getGeoLocationData handles a single point", () => {
    const ctx = loadMappingModule();
    const nsResolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;
    const xml =
      `<ns:resource xmlns:ns=\"http://datacite.org/schema/kernel-4\">\n` +
      `  <ns:geoLocations>\n` +
      `    <ns:geoLocation>\n` +
      `      <ns:geoLocationPoint>\n` +
      `        <ns:pointLatitude>12.34</ns:pointLatitude>\n` +
      `        <ns:pointLongitude>56.78</ns:pointLongitude>\n` +
      `      </ns:geoLocationPoint>\n` +
      `    </ns:geoLocation>\n` +
      `  </ns:geoLocations>\n` +
      `</ns:resource>`;

    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    const node = xmlDoc.evaluate(".//ns:geoLocations/ns:geoLocation", xmlDoc, nsResolver, XPathResult.FIRST_ORDERED_NODE_TYPE, null).singleNodeValue;
    const data = ctx.getGeoLocationData(node, xmlDoc, nsResolver);

    expect(data).toEqual({
      place: "",
      latitudeMin: "12.34",
      latitudeMax: "",
      longitudeMin: "56.78",
      longitudeMax: "",
    });
  });

  test("getGeoLocationData keeps max empty when a point has no longitude", () => {
    const ctx = loadMappingModule();
    const nsResolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;
    const xml =
      `<ns:resource xmlns:ns=\"http://datacite.org/schema/kernel-4\">\n` +
      `  <ns:geoLocations>\n` +
      `    <ns:geoLocation>\n` +
      `      <ns:geoLocationPoint>\n` +
      `        <ns:pointLatitude>12</ns:pointLatitude>\n` +
      `      </ns:geoLocationPoint>\n` +
      `    </ns:geoLocation>\n` +
      `  </ns:geoLocations>\n` +
      `</ns:resource>`;

    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    const node = xmlDoc.evaluate(".//ns:geoLocations/ns:geoLocation", xmlDoc, nsResolver, XPathResult.FIRST_ORDERED_NODE_TYPE, null).singleNodeValue;
    const data = ctx.getGeoLocationData(node, xmlDoc, nsResolver);

    expect(data).toEqual({
      place: "",
      latitudeMin: "12",
      latitudeMax: "",
      longitudeMin: "",
      longitudeMax: "",
    });
  });

  test("getGeoLocationData handles a single box", () => {
    const ctx = loadMappingModule();
    const nsResolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;
    const xml =
      `<ns:resource xmlns:ns=\"http://datacite.org/schema/kernel-4\">\n` +
      `  <ns:geoLocations>\n` +
      `    <ns:geoLocation>\n` +
      `      <ns:geoLocationBox>\n` +
      `        <ns:westBoundLongitude>-10</ns:westBoundLongitude>\n` +
      `        <ns:eastBoundLongitude>10</ns:eastBoundLongitude>\n` +
      `        <ns:southBoundLatitude>-20</ns:southBoundLatitude>\n` +
      `        <ns:northBoundLatitude>20</ns:northBoundLatitude>\n` +
      `      </ns:geoLocationBox>\n` +
      `    </ns:geoLocation>\n` +
      `  </ns:geoLocations>\n` +
      `</ns:resource>`;

    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    const node = xmlDoc.evaluate(".//ns:geoLocations/ns:geoLocation", xmlDoc, nsResolver, XPathResult.FIRST_ORDERED_NODE_TYPE, null).singleNodeValue;
    const data = ctx.getGeoLocationData(node, xmlDoc, nsResolver);

    expect(data).toEqual({
      place: "",
      latitudeMin: "-20",
      latitudeMax: "20",
      longitudeMin: "-10",
      longitudeMax: "10",
    });
  });

  test("getGeoLocationData handles point then box order", () => {
    const ctx = loadMappingModule();
    const nsResolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;
    const xml =
      `<ns:resource xmlns:ns=\"http://datacite.org/schema/kernel-4\">\n` +
      `  <ns:geoLocations>\n` +
      `    <ns:geoLocation>\n` +
      `      <ns:geoLocationPoint>\n` +
      `        <ns:pointLatitude>1</ns:pointLatitude>\n` +
      `        <ns:pointLongitude>2</ns:pointLongitude>\n` +
      `      </ns:geoLocationPoint>\n` +
      `    </ns:geoLocation>\n` +
      `    <ns:geoLocation>\n` +
      `      <ns:geoLocationBox>\n` +
      `        <ns:westBoundLongitude>-5</ns:westBoundLongitude>\n` +
      `        <ns:eastBoundLongitude>5</ns:eastBoundLongitude>\n` +
      `        <ns:southBoundLatitude>-6</ns:southBoundLatitude>\n` +
      `        <ns:northBoundLatitude>6</ns:northBoundLatitude>\n` +
      `      </ns:geoLocationBox>\n` +
      `    </ns:geoLocation>\n` +
      `  </ns:geoLocations>\n` +
      `</ns:resource>`;

    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    const nodes = xmlDoc.evaluate(".//ns:geoLocations/ns:geoLocation", xmlDoc, nsResolver, XPathResult.ORDERED_NODE_SNAPSHOT_TYPE, null);
    const first = ctx.getGeoLocationData(nodes.snapshotItem(0), xmlDoc, nsResolver);
    const second = ctx.getGeoLocationData(nodes.snapshotItem(1), xmlDoc, nsResolver);

    expect(first).toEqual({
      place: "",
      latitudeMin: "1",
      latitudeMax: "",
      longitudeMin: "2",
      longitudeMax: "",
    });

    expect(second).toEqual({
      place: "",
      latitudeMin: "-6",
      latitudeMax: "6",
      longitudeMin: "-5",
      longitudeMax: "5",
    });
  });

  test("getGeoLocationData includes geoLocationPlace values", () => {
    const ctx = loadMappingModule();
    const nsResolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;
    const xml =
      `<ns:resource xmlns:ns=\"http://datacite.org/schema/kernel-4\">\n` +
      `  <ns:geoLocations>\n` +
      `    <ns:geoLocation>\n` +
      `      <ns:geoLocationPlace>Pacific Ocean</ns:geoLocationPlace>\n` +
      `      <ns:geoLocationPoint>\n` +
      `        <ns:pointLatitude>-33</ns:pointLatitude>\n` +
      `        <ns:pointLongitude>151</ns:pointLongitude>\n` +
      `      </ns:geoLocationPoint>\n` +
      `    </ns:geoLocation>\n` +
      `    <ns:geoLocation>\n` +
      `      <ns:geoLocationPlace>Area 51</ns:geoLocationPlace>\n` +
      `      <ns:geoLocationBox>\n` +
      `        <ns:westBoundLongitude>-115.9</ns:westBoundLongitude>\n` +
      `        <ns:eastBoundLongitude>-115.7</ns:eastBoundLongitude>\n` +
      `        <ns:southBoundLatitude>37.2</ns:southBoundLatitude>\n` +
      `        <ns:northBoundLatitude>37.3</ns:northBoundLatitude>\n` +
      `      </ns:geoLocationBox>\n` +
      `    </ns:geoLocation>\n` +
      `  </ns:geoLocations>\n` +
      `</ns:resource>`;

    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    const nodes = xmlDoc.evaluate(".//ns:geoLocations/ns:geoLocation", xmlDoc, nsResolver, XPathResult.ORDERED_NODE_SNAPSHOT_TYPE, null);
    const first = ctx.getGeoLocationData(nodes.snapshotItem(0), xmlDoc, nsResolver);
    const second = ctx.getGeoLocationData(nodes.snapshotItem(1), xmlDoc, nsResolver);

    expect(first).toEqual({
      place: "Pacific Ocean",
      latitudeMin: "-33",
      latitudeMax: "",
      longitudeMin: "151",
      longitudeMax: "",
    });

    expect(second).toEqual({
      place: "Area 51",
      latitudeMin: "37.2",
      latitudeMax: "37.3",
      longitudeMin: "-115.9",
      longitudeMax: "-115.7",
    });
  });

  test("processDescriptions converts DataCite XML <br/> elements and legacy literal <br> tags to LF and decodes HTML entities", () => {
    document.body.innerHTML = `
      <textarea id="input-abstract"></textarea>
      <div id="collapse-abstract" class="collapse"></div>
      <textarea id="input-description-Methods"></textarea>
      <div id="collapse-description-Methods" class="collapse"></div>
      <textarea id="input-description-Other"></textarea>
      <div id="collapse-description-Other" class="collapse"></div>
    `;
    const $ = createJQuery();
    $.fn = {};
    const origAddClass = (el) => ({ addClass: (cls) => el?.classList?.add(cls) });
    const $withClass = (sel) => {
      const base = $(sel);
      return Object.assign(base, origAddClass(base.element));
    };
    const ctx = loadMappingModule({ $: $withClass });
    const nsResolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;

    const xml =
      `<ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">` +
      `  <ns:descriptions>` +
      `    <ns:description descriptionType="Abstract">First paragraph.<br/><br/>Second line.<br/>\nThird line.<!-- ignored comment -->&lt;br&gt; - gaps &amp;gt; 40s (m &lt; 20)</ns:description>` +
      `    <ns:description descriptionType="Methods">Line A&#13;\nLine B</ns:description>` +
      `    <ns:description descriptionType="Other">Legacy &lt;BR /&gt;break.</ns:description>` +
      `  </ns:descriptions>` +
      `</ns:resource>`;

    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    ctx.processDescriptions(xmlDoc, nsResolver);

    expect(document.getElementById("input-abstract").value).toBe(
      "First paragraph.\n\nSecond line.\nThird line.\n - gaps > 40s (m < 20)"
    );
    expect(document.getElementById("input-description-Methods").value).toBe("Line A\nLine B");
    expect(document.getElementById("input-description-Other").value).toBe("Legacy \nbreak.");
  });

  test("processDescriptions fills the shared Other field from DataCite XML", () => {
    document.body.innerHTML = `
      <textarea id="input-abstract"></textarea>
      <div id="collapse-abstract" class="collapse"></div>
      <textarea id="input-description-Other"></textarea>
      <div id="collapse-description-Other" class="collapse"></div>
    `;
    const $ = createJQuery();
    $.fn = {};
    const origAddClass = (el) => ({ addClass: (cls) => el?.classList?.add(cls) });
    const $withClass = (sel) => {
      const base = $(sel);
      return Object.assign(base, origAddClass(base.element));
    };
    const ctx = loadMappingModule({ $: $withClass });
    const nsResolver = (prefix) => prefix === "ns" ? "http://datacite.org/schema/kernel-4" : null;

    const xml =
      `<ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">` +
      `  <ns:descriptions>` +
      `    <ns:description descriptionType="Abstract">Shared abstract.</ns:description>` +
      `    <ns:description descriptionType="Other">Shared other text.</ns:description>` +
      `  </ns:descriptions>` +
      `</ns:resource>`;

    const xmlDoc = new DOMParser().parseFromString(xml, "application/xml");
    ctx.processDescriptions(xmlDoc, nsResolver);

    expect(document.getElementById("input-abstract").value).toBe("Shared abstract.");
    expect(document.getElementById("input-description-Other").value).toBe("Shared other text.");
    expect(document.getElementById("collapse-description-Other").classList.contains("show")).toBe(true);
  });
});
