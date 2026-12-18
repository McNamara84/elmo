const GFC_HEADER_KEYS = [
    'product_type',
    'modelname',
    'earth_gravity_constant',
    'radius',
    'max_degree',
    'errors',
    'format',
    'tide_system',
];

class Parser {

    checkFile(file) {
        // Instead of mutating instance state (this.fileName), 
        // it's safer to just return the data you need.
        const fileName = file.name;
        const fileExtension = fileName.split('.').pop().toLowerCase();
        return { name: fileName, extension: fileExtension };
    }


    /**
     * Reads a file as text, optionally capping size.
     * @param {File|Blob} file
     * @param {number} [maxSizeInMB=1]
     * @param {boolean} [strict=true] If true, reject when over limit;
     *   if false, read only the first maxSizeInMB bytes.
     * @returns {Promise<string>}
     */
    readFile(file, maxSizeInMB = 1, strict = true) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            
            reader.onload = (event) => resolve(event.target.result);
            reader.onerror = (event) => reject(new Error(`Error reading file: ${event.target.error}`));
            
            let blobToRead = file;

            if (maxSizeInMB) {
                const maxBytes = maxSizeInMB * 1024 * 1024;
                
                if (file.size > maxBytes) {
                    if (strict) {
                        return reject(new Error(`File size exceeds the limit of ${maxSizeInMB} MB.`));
                    }
                    // Non-strict: keep only the leading bytes (enough for GFC headers)
                    blobToRead = file.slice(0, maxBytes);
                }
            }
            
            reader.readAsText(blobToRead);
        });
    }
}

class CSVParser extends Parser {
    
    /**
     * Because readFile returns a Promise, we can make this function async
     * and actually return the final array!
     */
    async parseCsvFileIntoKeywords(file) {

        // CHECK
        if (this.checkFile(file)["extension"] !== "csv") {
            throw new Error("Invalid file type. Only CSV files are allowed.");
        }

        // READ
        const text = await this.readFile(file); 
        
        // PARSE
        return text
            .split(/\r?\n|,|;/)
            // Arrow functions make map/filter much cleaner
            .map(value => value.trim())
            .filter(value => value.length > 0);
    }
}

class GFCParser extends Parser {
    constructor() {
        super();
    }

    /**
     * Reads and parses a model file of any name, including names with no
     * extension. Oversized files are truncated at 1 MB (strict=false) so the
     * header can still be extracted. Scanning stops at end_of_head.
     * @param {File} file
     * @returns {Promise<{header: Object, commentSection: string}>}
     */
    async parseGfcFiles(file) {
        try {
            // 1. Read the file contents as text (truncate after 1 MB)
            const text = await this.readFile(file, 1, false);
            // 2. Split the text into an array of lines (handling both \r\n and \n)
            const lines = text.split(/\r?\n/);
            
            // 3. Extract the sections
            let { headerLines, commentLines } = this.extractSections(lines);

            // 3.1 Handle the case when the comment is not separated from header
            if (headerLines.length === 0) {
                // parse all lines
                // for each line starting with a known header key, treat as header; otherwise comment
                ({ headerLines, commentLines } = this.extractSectionsByHeaderKeys(lines));
            }

            const commentSection = commentLines.join("");
            const header = this.parseRecords(headerLines);

            return {
                header,
                commentSection
            };

        } catch (error) {
            console.error("Error parsing GFC file:", error);
            throw error;
        }
    }

    extractSections(lines) {
        let commentLines = [];
        let headerLines = [];
        let inHeader = false;

        for (let i = 0; i < lines.length; i++) {
            let line = lines[i];
            const strippedLine = line.trim();
            line = line.replace(/={4,}|-{4,}/g, ""); // Remove lines with 4 or more '=' or '-'

            if (strippedLine.startsWith("modelname")) {
                inHeader = true;
                headerLines.push(line);
                continue;
            }
            if (strippedLine.startsWith("begin_of_head")) {
                inHeader = true;
                continue;
            }
            if (strippedLine.startsWith("end_of_head")) {
                break;
            }
            if (strippedLine.startsWith("key")) {
                if (!inHeader) {
                    return this.handleMissingHead(lines);
                }
                continue;
            }

            if (inHeader) {
                headerLines.push(line);
            } else {
                commentLines.push(this.cleanComment(line));
            }
        }

        return { headerLines, commentLines };
    }

    /**
     * Fallback when begin_of_head / end_of_head markers are absent:
     * classify each line by whether it starts with a known GFC header keyword.
     */
    extractSectionsByHeaderKeys(lines) {
        const headerLines = [];
        const commentLines = [];

        for (const line of lines) {
            const strippedLine = line.trim();
            const isHeaderLine = GFC_HEADER_KEYS.some((key) => strippedLine.startsWith(key));

            if (isHeaderLine) {
                headerLines.push(line);
            } else {
                commentLines.push(this.cleanComment(line));
            }
        }

        return { headerLines, commentLines };
    }

    handleMissingHead(lines) {
        let headerLines = [];
        let commentLines = [];
        let inHeader = false;

        for (let i = 0; i < lines.length; i++) {
            let line = lines[i];
            const strippedLine = line.trim();
            line = line.replace(/={4,}|-{4,}/g, ""); // Remove lines with 4 or more '=' or '-'

            if (strippedLine.startsWith("key")) {
                break;
            }

            if (
                strippedLine.startsWith("begin_of_head") ||
                strippedLine.startsWith("modelname") ||
                strippedLine.startsWith("product_type")
            ) {
                inHeader = true;
            }

            if (strippedLine.startsWith("begin_of_head")) {
                continue;
            }

            if (inHeader && strippedLine) {
                headerLines.push(line);
            } else if (!inHeader) {
                commentLines.push(this.cleanComment(line));
            }
        }

        return { headerLines, commentLines };
    }

    cleanComment(line) {
        const trimmed = line.trim();
        if (!trimmed) {
            return '';
        }
        return `${trimmed}\n`;
    }

    parseRecords(lines) {
        const records = {};

        for (const line of lines) {
            const stripped = line.trim();

            if (stripped.startsWith("#") || !stripped) {
                continue;
            }
            // Match group 1 (\S+): The keyword
            // Match group 2 (.*): The parameters
            const match = stripped.match(/^(\S+)\s*(.*)$/);

            if (match) {
                const keyword = match[1];
                const parameters = match[2] || "";
                records[keyword] = parameters;
            }
        }

        return records;
    }
}

const gfcParser = new GFCParser();

export async function parseGfcFiles(file) {
    return gfcParser.parseGfcFiles(file);
}

export function extractSections(lines) {
    let sections = gfcParser.extractSections(lines);

    // 3.1 Handle the case when the comment is not separated from header
    if (sections.headerLines.length === 0) {
        // parse all lines
        // for each line starting with a known header key, treat as header; otherwise comment
        sections = gfcParser.extractSectionsByHeaderKeys(lines);
    }

    return sections;
}

export function parseRecords(lines) {
    return gfcParser.parseRecords(lines);
}

const DOI_PATTERN = /^10\.\d{4,}(?:\.\d+)*\/\S+$/i;
const LICENSE_HOSTS = ['creativecommons.org', 'spdx.org'];

/**
 * Drops the period or comma a citation leaves on the end of a token.
 * @param {string} value
 * @returns {string}
 */
function cleanToken(value) {
    return String(value || '').trim().replace(/[.,;:)]+$/g, '');
}

/**
 * @param {URL} url
 * @returns {boolean}
 */
function isLicenseUrl(url) {
    const host = url.hostname.toLowerCase().replace(/\.$/, '');
    return LICENSE_HOSTS.some((suffix) => host === suffix || host.endsWith(`.${suffix}`));
}

/**
 * @param {string} raw
 * @returns {string}
 */
function normalizeDoi(raw) {
    return cleanToken(raw)
        .replace(/^(?:https?:\/\/)?(?:dx\.)?doi\.org\//i, '')
        .replace(/^doi\s*[:=]\s*/i, '');
}

/**
 * Stable comparison key for a related-work identifier.
 * A DOI resolver link and the same bare DOI share one key.
 * @param {string} identifier
 * @param {string} [identifierType]
 * @returns {string}
 */
export function relatedWorkIdentifierKey(identifier, identifierType) {
    const value = String(identifier || '').trim();
    if (!value) {
        return '';
    }

    const doi = normalizeDoi(value);
    const writtenAsDoi = String(identifierType || '').toUpperCase() === 'DOI'
        || /doi\.org/i.test(value)
        || /^doi\s*[:=]/i.test(value)
        || DOI_PATTERN.test(value);
    if (writtenAsDoi && DOI_PATTERN.test(doi)) {
        return `doi:${doi.toLowerCase()}`;
    }

    try {
        return `url:${new URL(value).href.replace(/\/$/, '').toLowerCase()}`;
    } catch (error) {
        return `raw:${value.toLowerCase()}`;
    }
}

/**
 * DOIs and http(s) links in an ASCII model-file header, in the order they appear.
 * A `doi.org` link is kept as a DOI. License links are skipped. The same DOI is kept once.
 * @param {string} text Header or comment text.
 * @returns {{identifier: string, identifierType: 'DOI'|'URL'}[]}
 */
export function extractRelatedWorkIdentifiers(text) {
    const source = String(text || '');
    const tokenPattern = /https?:\/\/(?:dx\.)?doi\.org\/(10\.\d{4,}(?:\.\d+)*\/[^\s]+)|doi\s*[:=]\s*(10\.\d{4,}(?:\.\d+)*\/[^\s]+)|(?:^|[^A-Za-z0-9./])(10\.\d{4,}(?:\.\d+)*\/[^\s]+)|\b(https?:\/\/[^\s]+)/gi;
    const identifiers = [];
    const seen = new Set();
    let match = tokenPattern.exec(source);

    while (match) {
        const doi = cleanToken(match[1] || match[2] || match[3] || '');
        const url = cleanToken(match[4] || '');
        const entry = DOI_PATTERN.test(doi)
            ? { identifier: doi, identifierType: 'DOI' }
            : null;

        let resolved = entry;
        if (!resolved && url) {
            try {
                const parsed = new URL(url);
                if (/^https?:$/i.test(parsed.protocol) && !isLicenseUrl(parsed)) {
                    resolved = { identifier: url, identifierType: 'URL' };
                }
            } catch (error) {
                resolved = null;
            }
        }

        if (resolved) {
            const key = relatedWorkIdentifierKey(resolved.identifier, resolved.identifierType);
            if (key && !seen.has(key)) {
                seen.add(key);
                identifiers.push(resolved);
            }
        }

        match = tokenPattern.exec(source);
    }

    return identifiers;
}

export { GFCParser, CSVParser, Parser };
