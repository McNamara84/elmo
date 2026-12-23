/**
 * @jest-environment jsdom
 * 
 * Tests for mappingXmlToInputFields.js using require() for proper coverage tracking
 */

const fs = require('fs');
const path = require('path');
const {
    getDataCite47ResourceTypes,
    toSpacedResourceTypeLabel
} = require('./utils/dataciteResourceTypes');

const DATACITE_47_RESOURCE_TYPES = getDataCite47ResourceTypes();
const DATACITE_47_SPACED_RESOURCE_TYPES = DATACITE_47_RESOURCE_TYPES
    .map(resourceType => [resourceType, toSpacedResourceTypeLabel(resourceType)])
    .filter(([resourceType, label]) => resourceType !== label);

describe('mappingXmlToInputFields module coverage', () => {
    let mappingModule;
    let $;

    beforeEach(() => {
        // Set up jQuery
        $ = require('jquery');
        global.$ = $;
        global.jQuery = $;
        window.$ = $;
        window.jQuery = $;
        window.loadClearInputFields = () => Promise.resolve(() => {});

        // Set up DOM with necessary form elements
        document.body.innerHTML = `
            <form id="form-mde">
                <select id="input-resourceinformation-resourcetype">
                    <option value="1">Dataset</option>
                    <option value="2">Software</option>
                </select>
                <select id="input-rights-license">
                    <option value="">Select license</option>
                    <option value="CC-BY-4.0">CC BY 4.0</option>
                </select>
                <input id="input-resourceinformation-title" type="text" name="title[]">
                <select id="input-resourceinformation-titletype" name="titleType[]">
                    <option value="1">Main Title</option>
                    <option value="2">Alternative Title</option>
                </select>
                <div id="group-author">
                    <div class="row">
                        <input name="familynames[]" id="input-author-familyname">
                        <input name="givennames[]" id="input-author-givenname">
                        <input name="orcids[]" id="input-author-orcid">
                    </div>
                </div>
                <div id="group-stc">
                    <div class="row" tsc-row tsc-row-id="0">
                        <textarea name="tscDescription[]"></textarea>
                        <input name="tscLatitudeMin[]" id="input-stc-latmin">
                        <input name="tscLatitudeMax[]" id="input-stc-latmax">
                        <input name="tscLongitudeMin[]" id="input-stc-longmin">
                        <input name="tscLongitudeMax[]" id="input-stc-longmax">
                    </div>
                </div>
                <button id="button-resourceinformation-addtitle" type="button"></button>
            </form>
        `;

        // Mock Tagify
        global.Tagify = jest.fn().mockImplementation(() => ({
            addTags: jest.fn(),
            settings: { whitelist: [] }
        }));

        // Mock translations
        global.translations = {
            titleTypes: {
                main: 'Main Title',
                alternative: 'Alternative Title'
            }
        };

        // Mock window.updateMapOverlay
        window.updateMapOverlay = jest.fn();

        // Clear module cache
        jest.resetModules();

        // Require the module
        mappingModule = require('../../js/mappingXmlToInputFields.js');
    });

    afterEach(() => {
        document.body.innerHTML = '';
        jest.clearAllMocks();
        delete global.$;
        delete global.jQuery;
        delete window.$;
        delete window.jQuery;
        delete global.Tagify;
        delete global.translations;
        delete window.updateMapOverlay;
        delete window.waitForThesaurusVocabulary;
        delete window.thesauriReady;
        delete window.THESAURUS_CONFIG;
        delete window.resolveTagAgainstWhitelist;
        delete window.ELMO_FEATURES;
        delete window.icgemModule;
    });

    describe('module exports', () => {
        test('exports processResourceType function', () => {
            expect(typeof mappingModule.processResourceType).toBe('function');
        });

        test('exports resource type normalizer and option matcher', () => {
            expect(typeof mappingModule.normalizeResourceTypeGeneral).toBe('function');
            expect(typeof mappingModule.findResourceTypeOption).toBe('function');
        });

        test('exports extractLicenseIdentifier function', () => {
            expect(typeof mappingModule.extractLicenseIdentifier).toBe('function');
        });

        test('exports mapTitleType function', () => {
            expect(typeof mappingModule.mapTitleType).toBe('function');
        });

        test('exports getNodeText function', () => {
            expect(typeof mappingModule.getNodeText).toBe('function');
        });

        test('exports normalizeRole function', () => {
            expect(typeof mappingModule.normalizeRole).toBe('function');
        });



        test('exports parseTemporalData function', () => {
            expect(typeof mappingModule.parseTemporalData).toBe('function');
        });

        test('exports getGeoLocationData function', () => {
            expect(typeof mappingModule.getGeoLocationData).toBe('function');
        });

        test('exports fillSpatialFields function', () => {
            expect(typeof mappingModule.fillSpatialFields).toBe('function');
        });


    });

    describe('extractLicenseIdentifier', () => {
        test('extracts identifier from rightsIdentifier attribute', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<rights rightsIdentifier="CC-BY-4.0">Creative Commons</rights>',
                'text/xml'
            );
            const rightsNode = xmlDoc.querySelector('rights');
            
            expect(mappingModule.extractLicenseIdentifier(rightsNode)).toBe('CC-BY-4.0');
        });

        test('does not manufacture an identifier from the URI', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<rights rightsURI="https://spdx.org/licenses/CC0-1.0.html">Creative Commons</rights>',
                'text/xml'
            );
            const rightsNode = xmlDoc.querySelector('rights');
            
            const result = mappingModule.extractLicenseIdentifier(rightsNode);
            // URI-only licenses retain their URI in the portable metadata.
            expect(result).toBe('');
        });

        test('does not use free text as an identifier', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<rights>Some License Text</rights>',
                'text/xml'
            );
            const rightsNode = xmlDoc.querySelector('rights');
            
            const result = mappingModule.extractLicenseIdentifier(rightsNode);
            expect(result).toBe('');
        });
    });

    describe('mapTitleType', () => {
        test('returns value from mapping when key exists', () => {
            const mapping = { 'MainTitle': '1', 'AlternativeTitle': '2' };
            expect(mappingModule.mapTitleType('MainTitle', mapping)).toBe('1');
        });

        test('uses default mapping when empty mapping provided', () => {
            const result = mappingModule.mapTitleType('MainTitle', {});
            expect(result).toBe('');
        });

        test('handles empty string input', () => {
            const result = mappingModule.mapTitleType('', {});
            expect(result).toBe('');
        });

        test('handles undefined input', () => {
            const result = mappingModule.mapTitleType(undefined, {});
            expect(result).toBe('');
        });

        test('normalizes spaces in title type', () => {
            const mapping = { 'AlternativeTitle': '2' };
            const result = mappingModule.mapTitleType('Alternative Title', mapping);
            expect(result).toBe('2');
        });
    });

    describe('normalizeRole', () => {
        test('adds spaces before capital letters', () => {
            const result = mappingModule.normalizeRole('DataCurator');
            expect(result).toBe('Data Curator');
        });

        test('handles single word', () => {
            const result = mappingModule.normalizeRole('Editor');
            expect(result).toBe('Editor');
        });

        test('handles multiple capitals', () => {
            const result = mappingModule.normalizeRole('ProjectLeaderManager');
            expect(result).toBe('Project Leader Manager');
        });
    });

    describe('creator affiliations', () => {
        test('preserves imported affiliation labels and ROR pairs in the author payload', () => {
            const setAuthors = jest.fn();
            window.authorStack = { setAuthors };
            const xmlDoc = new DOMParser().parseFromString(`
              <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4"><ns:creators><ns:creator>
                <ns:creatorName nameType="Personal">Carberry, Josiah</ns:creatorName>
                <ns:givenName>Josiah</ns:givenName><ns:familyName>Carberry</ns:familyName>
                <ns:affiliation affiliationIdentifier="https://ror.org/01bj3aw27">Technical University of Berlin</ns:affiliation>
                <ns:affiliation>Free Text Institute</ns:affiliation>
              </ns:creator></ns:creators></ns:resource>`, 'text/xml');
            mappingModule.processCreators(xmlDoc, prefix => prefix === 'ns' ? 'http://datacite.org/schema/kernel-4' : null);
            expect(setAuthors.mock.calls[0][0][0].affiliations).toEqual([
              { label: 'Technical University of Berlin', rorId: '01bj3aw27' },
              { label: 'Free Text Institute', rorId: '' }
            ]);
            delete window.authorStack;
        });
    });

    describe('parseTemporalData', () => {
        test('returns empty result for null input', () => {
            const result = mappingModule.parseTemporalData(null);
            expect(result.startDate).toBe('');
            expect(result.endDate).toBe('');
        });

        test('returns empty result for empty node', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<date></date>', 'text/xml');
            const dateNode = xmlDoc.querySelector('date');
            
            const result = mappingModule.parseTemporalData(dateNode);
            expect(result.startDate).toBe('');
        });

        test('parses simple date', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<date>2020-06-15</date>', 'text/xml');
            const dateNode = xmlDoc.querySelector('date');
            
            const result = mappingModule.parseTemporalData(dateNode);
            expect(result.startDate).toBe('2020-06-15');
        });

        test('parses date range with slash separator', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<date>2020-01-01/2020-12-31</date>', 'text/xml');
            const dateNode = xmlDoc.querySelector('date');
            
            const result = mappingModule.parseTemporalData(dateNode);
            expect(result.startDate).toBe('2020-01-01');
            expect(result.endDate).toBe('2020-12-31');
        });

        test('parses date with time', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<date>2020-06-15T14:30:00</date>', 'text/xml');
            const dateNode = xmlDoc.querySelector('date');
            
            const result = mappingModule.parseTemporalData(dateNode);
            expect(result.startDate).toBe('2020-06-15');
            expect(result.startTime).toBe('14:30:00');
        });

        test('parses date with timezone offset', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<date>2020-06-15T14:30:00+02:00</date>', 'text/xml');
            const dateNode = xmlDoc.querySelector('date');
            
            const result = mappingModule.parseTemporalData(dateNode);
            expect(result.startDate).toBe('2020-06-15');
            expect(result.startTime).toBe('14:30:00');
            expect(result.timezoneOffset).toBe('+02:00');
        });

        test('parses date with only timezone offset (no time)', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<date>2020-06-15+02:00</date>', 'text/xml');
            const dateNode = xmlDoc.querySelector('date');
            
            const result = mappingModule.parseTemporalData(dateNode);
            expect(result.startDate).toBe('2020-06-15');
            expect(result.startTime).toBe('');
            expect(result.timezoneOffset).toBe('+02:00');
        });

        test('parses full date range with times and timezones', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<date>2020-01-01T10:00:00+01:00/2020-12-31T22:00:00+01:00</date>', 
                'text/xml'
            );
            const dateNode = xmlDoc.querySelector('date');
            
            const result = mappingModule.parseTemporalData(dateNode);
            expect(result.startDate).toBe('2020-01-01');
            expect(result.startTime).toBe('10:00:00');
            expect(result.endDate).toBe('2020-12-31');
            expect(result.endTime).toBe('22:00:00');
        });
    });

    describe('getGeoLocationData', () => {
        const nsResolver = (prefix) => prefix === 'ns' ? 'http://datacite.org/schema/kernel-4' : null;

        test('returns empty data for node without location info', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<ns:geoLocation xmlns:ns="http://datacite.org/schema/kernel-4"></ns:geoLocation>',
                'text/xml'
            );
            const geoNode = xmlDoc.documentElement;
            
            const result = mappingModule.getGeoLocationData(geoNode, xmlDoc, nsResolver);
            expect(result.latitudeMin).toBe('');
            expect(result.longitudeMin).toBe('');
        });

        test('extracts place name', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<ns:geoLocation xmlns:ns="http://datacite.org/schema/kernel-4"><ns:geoLocationPlace>Berlin</ns:geoLocationPlace></ns:geoLocation>',
                'text/xml'
            );
            const geoNode = xmlDoc.documentElement;
            
            const result = mappingModule.getGeoLocationData(geoNode, xmlDoc, nsResolver);
            expect(result.place).toBe('Berlin');
        });

        test('extracts point coordinates', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                `<ns:geoLocation xmlns:ns="http://datacite.org/schema/kernel-4">
                    <ns:geoLocationPoint>
                        <ns:pointLatitude>52.5</ns:pointLatitude>
                        <ns:pointLongitude>13.4</ns:pointLongitude>
                    </ns:geoLocationPoint>
                </ns:geoLocation>`,
                'text/xml'
            );
            const geoNode = xmlDoc.documentElement;
            
            const result = mappingModule.getGeoLocationData(geoNode, xmlDoc, nsResolver);
            // A point fills only the min fields. Max stays empty.
            expect(result.latitudeMin).toBe('52.5');
            expect(result.latitudeMax).toBe('');
            expect(result.longitudeMin).toBe('13.4');
            expect(result.longitudeMax).toBe('');
        });

        test('extracts bounding box coordinates', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                `<ns:geoLocation xmlns:ns="http://datacite.org/schema/kernel-4">
                    <ns:geoLocationBox>
                        <ns:northBoundLatitude>53</ns:northBoundLatitude>
                        <ns:southBoundLatitude>52</ns:southBoundLatitude>
                        <ns:eastBoundLongitude>14</ns:eastBoundLongitude>
                        <ns:westBoundLongitude>13</ns:westBoundLongitude>
                    </ns:geoLocationBox>
                </ns:geoLocation>`,
                'text/xml'
            );
            const geoNode = xmlDoc.documentElement;
            
            const result = mappingModule.getGeoLocationData(geoNode, xmlDoc, nsResolver);
            expect(result.latitudeMin).toBe('52');
            expect(result.latitudeMax).toBe('53');
            expect(result.longitudeMin).toBe('13');
            expect(result.longitudeMax).toBe('14');
        });
    });

    describe('fillSpatialFields', () => {
        test('fills form fields with location data', () => {
            const $row = $('[tsc-row-id="0"]');
            const data = {
                place: 'Test Location',
                latitudeMin: '52',
                latitudeMax: '53',
                longitudeMin: '13',
                longitudeMax: '14'
            };
            
            mappingModule.fillSpatialFields($row, data);
            
            expect($row.find('textarea[name="tscDescription[]"]').val()).toBe('Test Location');
            expect($row.find('input[name="tscLatitudeMin[]"]').val()).toBe('52');
            expect($row.find('input[name="tscLatitudeMax[]"]').val()).toBe('53');
            expect($row.find('input[name="tscLongitudeMin[]"]').val()).toBe('13');
            expect($row.find('input[name="tscLongitudeMax[]"]').val()).toBe('14');
        });

        test('leaves max empty when filling a point', () => {
            const $row = $('[tsc-row-id="0"]');
            $row.find('input[name="tscLatitudeMax[]"]').val('99');
            $row.find('input[name="tscLongitudeMax[]"]').val('99');

            mappingModule.fillSpatialFields($row, {
                place: 'Point',
                latitudeMin: '12',
                latitudeMax: '',
                longitudeMin: '12',
                longitudeMax: ''
            });

            expect($row.find('input[name="tscLatitudeMin[]"]').val()).toBe('12');
            expect($row.find('input[name="tscLatitudeMax[]"]').val()).toBe('');
            expect($row.find('input[name="tscLongitudeMin[]"]').val()).toBe('12');
            expect($row.find('input[name="tscLongitudeMax[]"]').val()).toBe('');
            expect(window.updateMapOverlay).toHaveBeenCalledWith('0', '', '', '12', '12');
        });

        test('calls updateMapOverlay when available', () => {
            const $row = $('[tsc-row-id="0"]');
            const data = {
                place: 'Test',
                latitudeMin: '52',
                latitudeMax: '53',
                longitudeMin: '13',
                longitudeMax: '14'
            };
            
            mappingModule.fillSpatialFields($row, data);
            
            expect(window.updateMapOverlay).toHaveBeenCalledWith('0', '53', '14', '52', '13');
        });
    });

    describe('processResourceType', () => {
        const nsResolver = (prefix) => prefix === 'ns' ? 'http://datacite.org/schema/kernel-4' : null;

        test('handles missing resourceType node', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<root></root>', 'text/xml');
            
            // Should not throw
            expect(() => {
                mappingModule.processResourceType(xmlDoc, nsResolver);
            }).not.toThrow();
        });

        test('handles missing resourceTypeGeneral attribute', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<ns:resource xmlns:ns="http://datacite.org/schema/kernel-4"><ns:resourceType>Research Data</ns:resourceType></ns:resource>',
                'text/xml'
            );
            
            expect(() => {
                mappingModule.processResourceType(xmlDoc, nsResolver);
            }).not.toThrow();
        });

        test('selects matching option in dropdown', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<ns:resource xmlns:ns="http://datacite.org/schema/kernel-4"><ns:resourceType resourceTypeGeneral="Dataset">Research Data</ns:resourceType></ns:resource>',
                'text/xml'
            );
            
            mappingModule.processResourceType(xmlDoc, nsResolver);
            
            const select = document.querySelector('#input-resourceinformation-resourcetype');
            expect(select.options[0].selected).toBe(true);
        });

        test.each(DATACITE_47_SPACED_RESOURCE_TYPES)(
            'maps DataCite 4.7 value %s to spaced ERNIE label %s',
            (resourceTypeGeneral, optionLabel) => {
                const select = document.querySelector('#input-resourceinformation-resourcetype');
                select.innerHTML = '<option value="resource-type">' + optionLabel + '</option>';
                select.selectedIndex = -1;

                const parser = new DOMParser();
                const xmlDoc = parser.parseFromString(
                    '<ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">'
                        + '<ns:resourceType resourceTypeGeneral="' + resourceTypeGeneral + '">'
                        + optionLabel
                        + '</ns:resourceType></ns:resource>',
                    'text/xml'
                );

                mappingModule.processResourceType(xmlDoc, nsResolver);

                expect(select.value).toBe('resource-type');
            }
        );

        test.each(DATACITE_47_RESOURCE_TYPES)(
            'keeps canonical DataCite 4.7 value %s unchanged during matching',
            resourceTypeGeneral => {
                expect(mappingModule.normalizeResourceTypeGeneral(resourceTypeGeneral))
                    .toBe(resourceTypeGeneral);
            }
        );

        test('prefers an exact canonical label over a whitespace-normalized label', () => {
            const select = document.querySelector('#input-resourceinformation-resourcetype');
            select.innerHTML = [
                '<option value="spaced">Computational Notebook</option>',
                '<option value="canonical">ComputationalNotebook</option>'
            ].join('');
            select.selectedIndex = -1;

            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">'
                    + '<ns:resourceType resourceTypeGeneral="ComputationalNotebook">'
                    + 'Computational Notebook</ns:resourceType></ns:resource>',
                'text/xml'
            );

            mappingModule.processResourceType(xmlDoc, nsResolver);

            expect(select.value).toBe('canonical');
        });

        test('keeps the current option when an official DataCite type is unavailable', () => {
            const select = document.querySelector('#input-resourceinformation-resourcetype');
            select.innerHTML = '<option value="software">Software</option>';
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString(
                '<ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">'
                    + '<ns:resourceType resourceTypeGeneral="Dataset">Dataset</ns:resourceType>'
                    + '</ns:resource>',
                'text/xml'
            );

            mappingModule.processResourceType(xmlDoc, nsResolver);

            expect(select.value).toBe('software');
            expect(warn).toHaveBeenCalledWith('No matching option found for text: Dataset');
        });
    });

    describe('getNodeText', () => {
        test('returns empty string for non-existent path', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<root></root>', 'text/xml');
            const resolver = () => null;
            
            const result = mappingModule.getNodeText(xmlDoc, '//nonexistent', xmlDoc, resolver);
            expect(result).toBe('');
        });

        test('returns text content for existing node', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<root><child>Test Text</child></root>', 'text/xml');
            const resolver = () => null;
            
            const result = mappingModule.getNodeText(xmlDoc, '//child', xmlDoc, resolver);
            expect(result).toBe('Test Text');
        });

        test('trims whitespace from result', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<root><child>  Test Text  </child></root>', 'text/xml');
            const resolver = () => null;
            
            const result = mappingModule.getNodeText(xmlDoc, '//child', xmlDoc, resolver);
            expect(result).toBe('Test Text');
        });

        test('handles xpath without leading dot or slash', () => {
            const parser = new DOMParser();
            const xmlDoc = parser.parseFromString('<root><child>Content</child></root>', 'text/xml');
            const resolver = () => null;
            
            // The function prepends ./ but XPath evaluation may still fail in jsdom
            // Testing that the function handles this gracefully
            const result = mappingModule.getNodeText(xmlDoc, 'child', xmlDoc, resolver);
            expect(typeof result).toBe('string');
        });
    });

    describe('processKeywords', () => {
        const resolver = (prefix) => prefix === 'ns' ? 'http://datacite.org/schema/kernel-4' : null;
        const lithogeochemistryXml = fs.readFileSync(
            path.resolve(__dirname, '../fixtures/xml-import/lithogeochemistry-of-the-volcanic-sedimentary-datacite.xml'),
            'utf8'
        );

        test('lithogeochemistry DataCite XML lists free keywords before thesaurus subjects', () => {
            const subjects = [...lithogeochemistryXml.matchAll(/<subject[\s\S]*?<\/subject>/g)].map((match) => match[0]);
            const firstThesaurus = subjects.findIndex((subject) => /gcmd\.earthdata\.nasa\.gov/.test(subject));
            const firstFree = subjects.findIndex((subject) => !/gcmd\.earthdata\.nasa\.gov/.test(subject));
            expect(firstFree).toBe(0);
            expect(firstThesaurus).toBeGreaterThan(firstFree);
        });

        test('routes free keywords to the free keyword field', async () => {
            document.body.innerHTML = `
            <input id="input-freekeyword">
        `;

            const freeTagify = {
                removeAllTags: jest.fn(),
                addTags: jest.fn()
            };

            document.querySelector('#input-freekeyword')._tagify = freeTagify;

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject>Test Keyword</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            await mappingModule.processKeywords(xmlDoc, resolver);

            expect(freeTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({ value: 'Test Keyword' })
            ]);
        });

        test('routes MSL keywords to the MSL keyword field', async () => {
            document.body.innerHTML = `
            <input id="input-mslkeyword">
        `;

            const mslTagify = {
                removeAllTags: jest.fn(),
                addTags: jest.fn()
            };

            document.querySelector('#input-mslkeyword')._tagify = mslTagify;

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject schemeURI="https://epos-msl.uu.nl/voc/laboratories/123">msl Keyword</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            await mappingModule.processKeywords(xmlDoc, resolver);

            expect(mslTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({ value: 'msl Keyword' })
            ]);
        });

        test('routes GCMD science keywords to the science keyword field', async () => {
            document.body.innerHTML = `
            <input id="input-sciencekeyword">
        `;

            const scienceTagify = {
                removeAllTags: jest.fn(),
                addTags: jest.fn()
            };

            document.querySelector('#input-sciencekeyword')._tagify = scienceTagify;

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/sciencekeywords">Earth Science</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            await mappingModule.processKeywords(xmlDoc, resolver);

            expect(scienceTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({ value: 'Earth Science' })
            ]);
        });

        test('routes chronostrat keywords to the chronostratigraphy field', async () => {
            document.body.innerHTML = `
            <input id="input-chronostratigraphy">
        `;

            const chronostratTagify = {
                removeAllTags: jest.fn(),
                addTags: jest.fn()
            };

            document.querySelector('#input-chronostratigraphy')._tagify = chronostratTagify;

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject schemeURI="http://resource.geosciml.org/vocabulary/timescale/gts2020">one > two > chronostratigraphy</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            await mappingModule.processKeywords(xmlDoc, resolver);

            expect(chronostratTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({ value: 'one > two > chronostratigraphy' })
            ]);
        });

        test('skips thesaurus keywords when the target field is not available', async () => {
            document.body.innerHTML = `
            <input id="input-freekeyword">
        `;

            const freeTagify = {
                removeAllTags: jest.fn(),
                addTags: jest.fn(),
                update: jest.fn()
            };

            document.querySelector('#input-freekeyword')._tagify = freeTagify;
            window.waitForThesaurusVocabulary = jest.fn(() => Promise.resolve('loaded'));

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/sciencekeywords">Earth Science</ns:subject>
                    <ns:subject>Custom Keyword</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            await mappingModule.processKeywords(xmlDoc, resolver);

            expect(freeTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({ value: 'Custom Keyword' })
            ]);
        });

        test('waits for thesaurus vocabulary before adding GCMD tags', async () => {
            document.body.innerHTML = `
            <input id="input-sciencekeyword">
        `;

            const scienceTagify = {
                removeAllTags: jest.fn(),
                addTags: jest.fn(),
                update: jest.fn()
            };
            document.querySelector('#input-sciencekeyword')._tagify = scienceTagify;

            let resolveWait;
            window.waitForThesaurusVocabulary = jest.fn(() => new Promise((resolve) => {
                resolveWait = resolve;
            }));

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/sciencekeywords">Earth Science</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            const done = mappingModule.processKeywords(xmlDoc, resolver);
            expect(scienceTagify.addTags).not.toHaveBeenCalled();
            expect(window.waitForThesaurusVocabulary).toHaveBeenCalledWith('science_keywords');

            resolveWait('loaded');
            await done;

            expect(scienceTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({ value: 'Earth Science' })
            ]);
            expect(scienceTagify.update).toHaveBeenCalled();
        });

        test('rejects GCMD tag import when thesaurus vocabulary wait times out', async () => {
            document.body.innerHTML = `
            <input id="input-sciencekeyword">
            <input id="input-freekeyword">
        `;

            const scienceTagify = {
                removeAllTags: jest.fn(),
                addTags: jest.fn(),
                update: jest.fn()
            };
            const freeTagify = {
                removeAllTags: jest.fn(),
                addTags: jest.fn(),
                update: jest.fn()
            };
            document.querySelector('#input-sciencekeyword')._tagify = scienceTagify;
            document.querySelector('#input-freekeyword')._tagify = freeTagify;

            window.waitForThesaurusVocabulary = jest.fn(() => Promise.resolve('timeout'));

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/sciencekeywords">Earth Science</ns:subject>
                    <ns:subject>Custom Keyword</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            await expect(mappingModule.processKeywords(xmlDoc, resolver)).rejects.toThrow(
                'Thesaurus vocabularies not ready for import: science_keywords'
            );

            expect(window.waitForThesaurusVocabulary).toHaveBeenCalledWith('science_keywords');
            expect(scienceTagify.addTags).not.toHaveBeenCalled();
            expect(freeTagify.addTags).not.toHaveBeenCalled();
        });

        test('rejects GCMD tag import when thesaurus vocabulary fetch errors', async () => {
            document.body.innerHTML = `
            <input id="input-sciencekeyword">
        `;

            const scienceTagify = {
                removeAllTags: jest.fn(),
                addTags: jest.fn(),
                update: jest.fn()
            };
            document.querySelector('#input-sciencekeyword')._tagify = scienceTagify;

            window.waitForThesaurusVocabulary = jest.fn(() => Promise.resolve('error'));

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/sciencekeywords">Earth Science</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            await expect(mappingModule.processKeywords(xmlDoc, resolver)).rejects.toThrow(
                'Thesaurus vocabularies not ready for import: science_keywords'
            );

            expect(scienceTagify.addTags).not.toHaveBeenCalled();
        });

        test('waits for vocabularies before adding free keywords that precede thesaurus subjects', async () => {
            document.body.innerHTML = `
            <input id="input-freekeyword">
            <input id="input-instruments">
            <input id="input-sciencekeyword">
        `;

            const freeTagify = {
                addTags: jest.fn(),
                update: jest.fn(),
                settings: { whitelist: [], enforceWhitelist: false }
            };
            const instrumentsScheme = 'NASA/GCMD Instruments';
            const instrumentsSchemeURI = 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments';
            const icpMs = {
                value: 'Instruments > In Situ/Laboratory Instruments > Spectrometers/Radiometers > ICP-MS',
                id: 'https://gcmd.earthdata.nasa.gov/kms/concept/616bdf0f-8797-496b-af3d-50974baa470c',
                scheme: instrumentsScheme,
                schemeURI: instrumentsSchemeURI,
                language: 'en',
            };
            const instrumentsTagify = {
                addTags: jest.fn(),
                update: jest.fn(),
                settings: { whitelist: [icpMs], enforceWhitelist: true }
            };
            const scienceTagify = {
                addTags: jest.fn(),
                update: jest.fn(),
                settings: { whitelist: [], enforceWhitelist: true }
            };
            document.querySelector('#input-freekeyword')._tagify = freeTagify;
            document.querySelector('#input-instruments')._tagify = instrumentsTagify;
            document.querySelector('#input-sciencekeyword')._tagify = scienceTagify;

            let resolveWait;
            window.waitForThesaurusVocabulary = jest.fn(() => new Promise((resolve) => {
                resolveWait = resolve;
            }));

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject xml:lang="en">Geochemistry</ns:subject>
                    <ns:subject xml:lang="en" subjectScheme="GCMD Instruments"
                        schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments"
                        valueURI="https://gcmd.earthdata.nasa.gov/kms/concept/616bdf0f-8797-496b-af3d-50974baa470c">In Situ/Laboratory Instruments &gt; Spectrometers/Radiometers &gt; ICP-MS</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            const done = mappingModule.processKeywords(xmlDoc, resolver);
            expect(freeTagify.addTags).not.toHaveBeenCalled();
            expect(instrumentsTagify.addTags).not.toHaveBeenCalled();
            expect(window.waitForThesaurusVocabulary).toHaveBeenCalledWith('instruments');
            expect(window.waitForThesaurusVocabulary).not.toHaveBeenCalledWith('msl');
            expect(window.waitForThesaurusVocabulary).not.toHaveBeenCalledWith('free');

            resolveWait('loaded');
            await done;

            expect(freeTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({ value: 'Geochemistry' })
            ]);
            expect(instrumentsTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({
                    value: icpMs.value,
                    id: icpMs.id,
                    scheme: instrumentsScheme,
                    schemeURI: instrumentsSchemeURI,
                    language: 'en',
                })
            ]);
            expect(instrumentsTagify.settings.enforceWhitelist).toBe(true);
            expect(scienceTagify.addTags).not.toHaveBeenCalled();
        });

        test('does not copy DataCite GCMD Instruments scheme onto the tag or into free keywords', async () => {
            document.body.innerHTML = `
            <input id="input-freekeyword">
            <input id="input-instruments">
        `;

            const freeTagify = { addTags: jest.fn(), update: jest.fn() };
            const canonical = {
                value: 'Instruments > In Situ/Laboratory Instruments > Spectrometers/Radiometers > ICP-MS',
                id: 'https://gcmd.earthdata.nasa.gov/kms/concept/616bdf0f-8797-496b-af3d-50974baa470c',
                scheme: 'NASA/GCMD Instruments',
                schemeURI: 'https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments',
                language: 'en',
            };
            const instrumentsTagify = {
                addTags: jest.fn(),
                update: jest.fn(),
                settings: { whitelist: [canonical], enforceWhitelist: true }
            };
            document.querySelector('#input-freekeyword')._tagify = freeTagify;
            document.querySelector('#input-instruments')._tagify = instrumentsTagify;
            window.waitForThesaurusVocabulary = jest.fn(() => Promise.resolve('loaded'));

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject xml:lang="en">apatite</ns:subject>
                    <ns:subject xml:lang="en" subjectScheme="GCMD Instruments"
                        schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments"
                        valueURI="https://gcmd.earthdata.nasa.gov/kms/concept/616bdf0f-8797-496b-af3d-50974baa470c">In Situ/Laboratory Instruments &gt; Spectrometers/Radiometers &gt; ICP-MS</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            await mappingModule.processKeywords(xmlDoc, resolver);

            const added = instrumentsTagify.addTags.mock.calls[0][0][0];
            expect(added.scheme).toBe('NASA/GCMD Instruments');
            expect(added.scheme).not.toBe('GCMD Instruments');
            expect(freeTagify.addTags).toHaveBeenCalledTimes(1);
            expect(freeTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({ value: 'apatite' })
            ]);
        });

        test('warns when a thesaurus keyword is absent from the loaded vocabulary', async () => {
            const warnSpy = jest.spyOn(console, 'warn').mockImplementation(() => {});
            document.body.innerHTML = `
            <input id="input-freekeyword">
            <input id="input-instruments">
        `;

            const freeTagify = { addTags: jest.fn(), update: jest.fn() };
            const instrumentsTagify = {
                addTags: jest.fn(),
                update: jest.fn(),
                settings: {
                    whitelist: [{
                        value: 'Instruments > In Situ/Laboratory Instruments > Spectrometers/Radiometers > ICP-MS',
                        id: 'https://gcmd.earthdata.nasa.gov/kms/concept/616bdf0f-8797-496b-af3d-50974baa470c',
                        scheme: 'NASA/GCMD Instruments',
                    }],
                    enforceWhitelist: true
                }
            };
            document.querySelector('#input-freekeyword')._tagify = freeTagify;
            document.querySelector('#input-instruments')._tagify = instrumentsTagify;
            window.waitForThesaurusVocabulary = jest.fn(() => Promise.resolve('loaded'));

            const xmlDoc = new DOMParser().parseFromString(`
            <ns:resource xmlns:ns="http://datacite.org/schema/kernel-4">
                <ns:subjects>
                    <ns:subject xml:lang="en">Geochemistry</ns:subject>
                    <ns:subject xml:lang="en" subjectScheme="GCMD Instruments"
                        schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/instruments"
                        valueURI="https://gcmd.earthdata.nasa.gov/kms/concept/00000000-0000-0000-0000-000000000000">Instruments &gt; Retired Instrument</ns:subject>
                </ns:subjects>
            </ns:resource>
        `, 'text/xml');

            await mappingModule.processKeywords(xmlDoc, resolver);

            expect(instrumentsTagify.addTags).not.toHaveBeenCalled();
            expect(freeTagify.addTags).toHaveBeenCalledWith([
                expect.objectContaining({ value: 'Geochemistry' })
            ]);
            expect(freeTagify.addTags).not.toHaveBeenCalledWith([
                expect.objectContaining({ value: 'Instruments > Retired Instrument' })
            ]);
            expect(warnSpy).toHaveBeenCalledWith(
                'XML import: Thesaurus keyword could not be imported into Tagify, because it is not in whitelist:',
                expect.objectContaining({
                    thesaurus: 'instruments',
                    keyword: 'Instruments > Retired Instrument',
                })
            );
            warnSpy.mockRestore();
        });
    });

    describe('classic GFZ Data Services XML', () => {
        const classicXml = `<?xml version="1.0" encoding="UTF-8"?>
<envelope>
  <resource xmlns="http://datacite.org/schema/kernel-4"></resource>
  <MD_Metadata xmlns="http://www.isotc211.org/2005/gmd"></MD_Metadata>
</envelope>`;
        const icgemXml = `<grav:envelope xmlns:grav="http://icgem.gfz.de/schema"></grav:envelope>`;

        test('detects un-namespaced envelope with ISO MD_Metadata', () => {
            const xmlDoc = new DOMParser().parseFromString(classicXml, 'application/xml');
            expect(mappingModule.isClassicGfzDataServicesXml(xmlDoc)).toBe(true);
        });

        test('does not treat ICGEM envelope XML as classic GFZ Data Services XML', () => {
            const xmlDoc = new DOMParser().parseFromString(icgemXml, 'application/xml');
            expect(mappingModule.isClassicGfzDataServicesXml(xmlDoc)).toBe(false);
        });

        test('ELMOGEM classic upload preserves GGMs fields', async () => {
            window.ELMO_FEATURES = { showGGMsProperties: true };
            const clearSpy = jest.fn();
            window.loadClearInputFields = () => Promise.resolve(clearSpy);
            const xmlDoc = new DOMParser().parseFromString(
                '<envelope><MD_Metadata xmlns="http://www.isotc211.org/2005/gmd"></MD_Metadata></envelope>',
                'application/xml'
            );

            await mappingModule.loadXmlToForm(xmlDoc);

            expect(clearSpy).toHaveBeenCalledWith({ preserveGgms: true });
        });

        test('ICGEM upload still clears GGMs fields', async () => {
            window.ELMO_FEATURES = { showGGMsProperties: true };
            const clearSpy = jest.fn();
            window.loadClearInputFields = () => Promise.resolve(clearSpy);
            const xmlDoc = new DOMParser().parseFromString(icgemXml, 'application/xml');

            await mappingModule.loadXmlToForm(xmlDoc);

            expect(clearSpy).toHaveBeenCalledWith(undefined);
        });
    });
});

describe('contributor import merging', () => {
    afterEach(() => {
        delete window.authorStack;
        delete window.contributorStack;
    });

    test.each(['Personal', 'Organizational'])('merges roles and affiliations for %s contributors', nameType => {
        const setContributors = jest.fn();
        window.authorStack = { collectPayload: () => [] };
        window.contributorStack = { setContributors };
        const name = nameType === 'Personal'
            ? '<contributorName nameType="Personal">Doe, Jane</contributorName><familyName>Doe</familyName><givenName>Jane</givenName>'
            : '<contributorName nameType="Organizational">Institute</contributorName>';
        const contributor = (role, affiliations) => `<contributor contributorType="${role}">${name}${affiliations}</contributor>`;
        const xml = new DOMParser().parseFromString(`<resource xmlns="http://datacite.org/schema/kernel-4"><contributors>${
            contributor('Researcher', '<affiliation>University</affiliation>') +
            contributor('DataCollector', '<affiliation affiliationIdentifier="https://ror.org/123">University</affiliation><affiliation>Lab</affiliation>') +
            contributor('Researcher', '<affiliation affiliationIdentifier="https://ror.org/456">University</affiliation>')
        }</contributors></resource>`, 'application/xml');
        require('../../js/mappingXmlToInputFields.js').processContributors(xml, () => 'http://datacite.org/schema/kernel-4');
        expect(setContributors).toHaveBeenCalledWith([expect.objectContaining({
            roles: ['Researcher', 'Data Collector'],
            affiliations: [{ label: 'University', rorId: '123' }, { label: 'Lab', rorId: '' }]
        })]);
    });
});
