import fs from 'fs';
import path from 'path';
import {
    parseGfcFiles,
    extractSections,
    parseRecords,
    extractRelatedWorkIdentifiers,
    relatedWorkIdentifierKey,
    Parser,
} from '../../js/fileUpload.js';

const HEADER = [
    'begin_of_head',
    'modelname Plain',
    'max_degree 7',
    'errors no',
    'end_of_head',
].join('\n');

describe('fileUpload.js accepts any file name', () => {
    test('parseGfcFiles reads a file with no extension', async () => {
        const file = new File([HEADER], 'PlainModel', { type: 'application/octet-stream' });
        const { header } = await parseGfcFiles(file);

        expect(header.modelname.trim()).toBe('Plain');
        expect(header.max_degree.trim()).toBe('7');
    });

    test('parseGfcFiles reads a file with a non-gfc extension', async () => {
        const file = new File([HEADER], 'model.txt', { type: 'text/plain' });
        const { header } = await parseGfcFiles(file);

        expect(header.modelname.trim()).toBe('Plain');
        expect(header.max_degree.trim()).toBe('7');
    });
});

describe('fileUpload.js readFile size limit', () => {
    const ONE_MB = 1024 * 1024;

    test('strict=true rejects files larger than maxSizeInMB', async () => {
        const parser = new Parser();
        const content = 'a'.repeat(ONE_MB + 10);
        const file = new File([content], 'big.gfc', { type: 'text/plain' });

        await expect(parser.readFile(file, 1, true)).rejects.toThrow(
            'File size exceeds the limit of 1 MB.'
        );
    });

    test('strict=false reads only the first maxSizeInMB bytes', async () => {
        const parser = new Parser();
        const content = `${'a'.repeat(ONE_MB)}SHOULD_NOT_APPEAR`;
        const file = new File([content], 'big.gfc', { type: 'text/plain' });

        const text = await parser.readFile(file, 1, false);

        expect(text.length).toBe(ONE_MB);
        expect(text).not.toContain('SHOULD_NOT_APPEAR');
    });

    test('parseGfcFiles truncates oversized .gfc files and still parses the header', async () => {
        const header = [
            'begin_of_head',
            'modelname BigModel',
            'max_degree 42',
            'errors no',
            'radius 6.3E+06',
            'earth_gravity_constant 3.9E+14',
            'end_of_head',
        ].join('\n');
        const padding = 'x'.repeat(ONE_MB);
        const file = new File([`${header}\n${padding}`], 'big.gfc', { type: 'text/plain' });

        const { header: parsed } = await parseGfcFiles(file);

        expect(parsed.modelname.trim()).toBe('BigModel');
        expect(parsed.max_degree.trim()).toBe('42');
        expect(parsed.errors.trim()).toBe('no');
    });
});

describe('fileUpload.js GFC header parsing without section markers', () => {
    const unmarkedHeader = [
        'Author citation line',
        'Another comment line',
        'product_type                gravity_field',
        'earth_gravity_constant      3.986004418E+14',
        'radius                      6.378137000E+06',
        'max_degree                  7200',
        'errors                      no',
        'format                      icgem2.0',
        'tide_system                 tide-free',
        'gfc    0    0     1.0000e+00     0.0000e+00',
    ];

    test('extractSections falls back to header key matching when markers are absent', () => {
        const { headerLines, commentLines } = extractSections(unmarkedHeader);

        expect(headerLines).toHaveLength(7);
        expect(commentLines.join('')).toContain('Author citation line');
        expect(commentLines.join('')).toContain('Another comment line');
        expect(headerLines.some((line) => line.includes('max_degree'))).toBe(true);
        expect(headerLines.some((line) => line.includes('gfc'))).toBe(false);
    });

    test('parseRecords extracts values from fallback header lines', () => {
        const { headerLines } = extractSections(unmarkedHeader);
        const records = parseRecords(headerLines);

        expect(records.product_type).toBe('gravity_field');
        expect(records.max_degree).toBe('7200');
        expect(records.tide_system).toBe('tide-free');
    });
});

describe('fileUpload.js citation identifiers', () => {
    const examplesDir = path.resolve(
        __dirname,
        '../playwright/flows/elmogem-specific/gfc-files-examples'
    );

    function identifiersIn(text) {
        return extractRelatedWorkIdentifiers(text).map((entry) => (
            `${entry.identifierType}:${entry.identifier}`
        ));
    }

    test('reads DOIs and URLs from an ASCII header and ignores coefficient numbers', () => {
        const text = [
            'Cite https://doi.org/10.5880/icgem.2024.002.',
            'doi: 10.1016/j.jag.2015.03.001.',
            'DOI:10.1007/s10712-016-9382-2.',
            'also https://dx.doi.org/10.1002/2013JB010457',
            'http://ddfe.curtin.edu.au/gravitymodels/Earth2014/potential_model/',
            'http://mediatum.ub.tum.de?id=1349781.',
            'http://creativecommons.org/licenses/by/4.0/',
            'earth_gravity_constant           0.39860050000D+15',
            'C 2,0 =  -4.84166854896119e-04',
            'up to 10km-scale',
        ].join('\n');

        expect(identifiersIn(text)).toEqual([
            'DOI:10.5880/icgem.2024.002',
            'DOI:10.1016/j.jag.2015.03.001',
            'DOI:10.1007/s10712-016-9382-2',
            'DOI:10.1002/2013JB010457',
            'URL:http://ddfe.curtin.edu.au/gravitymodels/Earth2014/potential_model/',
            'URL:http://mediatum.ub.tum.de?id=1349781',
            'URL:http://creativecommons.org/licenses/by/4.0/',
        ]);
    });

    test('treats a resolver link and its bare DOI as the same related work', () => {
        const extracted = extractRelatedWorkIdentifiers(
            'https://doi.org/10.5880/ICGEM.2024.002 and 10.5880/icgem.2024.002'
        );

        expect(extracted).toEqual([
            { identifier: '10.5880/ICGEM.2024.002', identifierType: 'DOI' },
        ]);
        expect(relatedWorkIdentifierKey('https://doi.org/10.5880/icgem.2024.002', 'URL'))
            .toBe(relatedWorkIdentifierKey('10.5880/ICGEM.2024.002', 'DOI'));
        expect(relatedWorkIdentifierKey('http://Example.com/models/a/', 'URL'))
            .toBe(relatedWorkIdentifierKey('http://example.com/models/a', 'URL'));
    });

    test('reads the EHFM header citations in file order', async () => {
        const content = fs.readFileSync(path.join(examplesDir, 'EHFM_Earth_7200.gfc'), 'utf8');
        const { header, commentSection } = await parseGfcFiles(
            new File([content], 'EHFM_Earth_7200.gfc', { type: 'text/plain' })
        );
        const source = `${commentSection}\n${Object.entries(header).map(([key, value]) => `${key} ${value}`).join('\n')}`;

        expect(identifiersIn(source)).toEqual([
            'DOI:10.5880/icgem.2024.002',
            'URL:http://creativecommons.org/licenses/by/4.0/',
            'DOI:10.1016/j.jag.2015.03.001',
            'DOI:10.1007/s10712-016-9382-2',
            'DOI:10.1007/s00190-013-0654-z',
        ]);
    });

    test('reads the Earth2014 header citations in file order', async () => {
        const content = fs.readFileSync(
            path.join(examplesDir, 'dV_ELL_Earth2014_5480_plusGRS80.gfc'),
            'utf8'
        );
        const { header, commentSection } = await parseGfcFiles(
            new File([content], 'dV_ELL_Earth2014_5480_plusGRS80.gfc', { type: 'text/plain' })
        );
        const source = `${commentSection}\n${Object.entries(header).map(([key, value]) => `${key} ${value}`).join('\n')}`;

        expect(identifiersIn(source)).toEqual([
            'URL:http://ddfe.curtin.edu.au/gravitymodels/Earth2014/potential_model/',
            'URL:http://mediatum.ub.tum.de?id=1349781',
            'DOI:10.1007/s10712-016-9382-2',
            'DOI:10.1016/j.jag.2015.03.001',
            'DOI:10.1002/2013JB010457',
        ]);
    });
});
