<?php
require_once __DIR__ . '/../../../includes/connect_db.php';
if (!defined('UNIT_TESTING') && !defined('INCLUDED_FROM_TEST')) {
    require_once __DIR__ . '/../../../feature_flags.php';
    require_once __DIR__ . '/../../../includes/env_variables_reader.php';
    if (is_readable(__DIR__ . '/../../../settings.php')) {
        require_once __DIR__ . '/../../../settings.php';
    }
    if (is_readable(__DIR__ . '/../../../playwright_variant_lock.php')) {
        require __DIR__ . '/../../../playwright_variant_lock.php';
    }
}
require_once __DIR__ . '/../services/DataCiteJsonLdService.php';

// Skip class definition if already defined (e.g., mock in tests)
if (class_exists('DatasetController', false)) {
    return;
}

class DatasetController
{
    protected mysqli $connection;
    protected mixed $logger;

    public function __construct()
    {
        $this->connection = getConnection();
        $this->logger = null; // Optional logger
    }

    /**
     * Loads and parses the lastUpdated information from thesauri cache files.
     * 
     * This method reads the lastUpdated timestamps from ERNIE cache files
     * in storage/cache/ and from the local MSL vocabularies JSON file.
     *
     * @return array<mixed> An associative array where keys are thesaurus identifiers
     *               and values are their corresponding lastUpdated timestamps.
     * @return array<mixed>
     */
    private function loadThesauriData(): array
    {
        $baseDir = realpath(dirname(dirname(dirname(__DIR__))));
        $keywordData = [];

        // ERNIE cache files for thesauri
        $cacheFiles = [
            'gcmdScienceKeywords' => $baseDir . '/storage/cache/ernie_gcmd_science_keywords.json',
            'gcmdPlatformsKeywords' => $baseDir . '/storage/cache/ernie_gcmd_platforms.json',
            'gcmdInstrumentsKeywords' => $baseDir . '/storage/cache/ernie_gcmd_instruments.json',
            'chronostratTimescale' => $baseDir . '/storage/cache/ernie_chronostrat_timescale.json',
            'gemet' => $baseDir . '/storage/cache/ernie_gemet.json',
        ];

        foreach ($cacheFiles as $key => $file) {
            if (file_exists($file)) {
                $data = json_decode(file_get_contents($file), true);
                if ($data && isset($data['lastUpdated'])) {
                    $keywordData[$key] = $data['lastUpdated'];
                }
            }
        }

        // MSL vocabularies remain in local JSON
        $mslFile = $baseDir . '/json/thesauri/msl-vocabularies.json';
        if (file_exists($mslFile)) {
            $data = json_decode(file_get_contents($mslFile), true);
            if ($data && isset($data['lastUpdated'])) {
                $keywordData['msl-vocabularies'] = $data['lastUpdated'];
            }
        }

        return $keywordData;
    }

    /**
     * Retrieves thesaurus keywords for a given resource.
     * 
     * This method fetches thesaurus keywords from the database based on the resource ID.
     *
     * @param mysqli $connection The database connection
     * @param int    $resource_id The ID of the resource
     * 
     * @return array<mixed> An array of thesaurus keywords, each containing:
     *               - All original database fields from the Thesaurus_Keywords table
     *               
     * Example return structure:
     * [
     *     [
     *         'thesaurus_keywords_id' => 1,
     *         'keyword' => 'Example Keyword',
     *         'scheme' => 'NASA/GCMD Earth Platforms Keywords',
     *         'schemeURI' => 'https://example.com/scheme',
     *         'valueURI' => 'https://example.com/value',
     *         'language' => 'en'
     *     ],
     *     // ... more keywords
     * ]
     * @return array<mixed>
     */
    function getThesaurusKeywords($connection, $resource_id): array
    {
        $stmt = $connection->prepare("
        SELECT tk.*
        FROM Resource_has_Thesaurus_Keywords rhtk
        JOIN Thesaurus_Keywords tk ON rhtk.Thesaurus_Keywords_thesaurus_keywords_id = tk.thesaurus_keywords_id
        WHERE rhtk.Resource_resource_id = ?
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $keywords = $stmt->get_result();

        return $keywords->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Retrieves related data for a single record from a specified table.
     *
     * @param mysqli $connection The database connection.
     * @param string $table The name of the table.
     * @param string $idColumn The name of the ID column.
     * @param int $id The ID value to search for.
     * @return array<mixed> An associative array of the related data, or empty array if not found.
     */
    function getRelatedData($connection, $table, $idColumn, $id): array
    {
        $stmt = $connection->prepare("SELECT * FROM $table WHERE $idColumn = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_assoc() ?: [];
    }

    /**
     * Retrieves multiple related data records from a specified table.
     *
     * @param mysqli $connection The database connection.
     * @param string $table The name of the table.
     * @param string $foreignKeyColumn The name of the foreign key column.
     * @param int $id The ID value to search for.
     * @return array<mixed> An array of associative arrays containing the related data.
     */
    function getRelatedDataMultiple($connection, $table, $foreignKeyColumn, $id): array
    {
        $stmt = $connection->prepare("SELECT * FROM $table WHERE $foreignKeyColumn = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Retrieves affiliations for a given author.
     *
     * @param mysqli $connection The database connection.
     * @param int $author_id The ID of the author.
     * @return array<mixed> An array of affiliations for the author.
     */
    function getAuthorAffiliations($connection, $author_id): array
    {
        $affiliations = [];
        $stmt = $connection->prepare("
        SELECT a.*
        FROM Affiliation a
        JOIN Author_has_Affiliation aha ON a.affiliation_id = aha.Affiliation_affiliation_id
        WHERE aha.Author_author_id = ?
    ");
        $stmt->bind_param('i', $author_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $affiliations[] = $row;
        }
        return $affiliations;
    }

    /**
     * Retrieves authors for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array of authors with their details and affiliations.
     */
    function getAuthors($connection, $resource_id): array
    {
        $authors = [];
        $stmt = $connection->prepare("
        SELECT 
            a.author_id,
            ap.familyname,
            ap.givenname,
            ap.orcid,
            ai.institutionname
        FROM Author a
        LEFT JOIN Author_person ap ON a.Author_Person_author_person_id = ap.author_person_id
        LEFT JOIN Author_institution ai ON a.Author_Institution_author_institution_id = ai.author_institution_id
        JOIN Resource_has_Author rha ON a.author_id = rha.Author_author_id
        WHERE rha.Resource_resource_id = ?
        ORDER BY rha.sort_order ASC, rha.Resource_has_Author_id ASC
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            // Prüfen: Ist es ein Person-Author?
            if (!empty($row['familyname']) || !empty($row['givenname']) || !empty($row['orcid'])) {
                $authors[] = [
                    'type' => 'person',
                    'familyname' => $row['familyname'],
                    'givenname' => $row['givenname'],
                    'orcid' => $row['orcid'] ?? null,
                    'Affiliations' => $this->getAuthorAffiliations($connection, $row['author_id'])
                ];
            } elseif (!empty($row['institutionname'])) {
                $authors[] = [
                    'type' => 'institution',
                    'institutionname' => $row['institutionname'],
                    'Affiliations' => $this->getAuthorAffiliations($connection, $row['author_id'])
                ];
            }
        }

        return $authors;
    }

    /**
     * Retrieves titles for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array of titles with their types.
     */
    function getTitles($connection, $resource_id): array
    {
        $stmt = $connection->prepare("
        SELECT t.*, tt.name as title_type_name
        FROM Title t
        JOIN Title_Type tt ON t.Title_Type_fk = tt.title_type_id
        WHERE t.Resource_resource_id = ?
        ORDER BY t.sort_order ASC, t.title_id ASC
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Retrieves descriptions for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array of descriptions.
     */
    function getDescriptions($connection, $resource_id): array
    {
        $stmt = $connection->prepare("
        SELECT * FROM Description
        WHERE resource_id = ?
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Retrieves affiliations for a given contributor person.
     *
     * @param mysqli $connection The database connection.
     * @param int $contributor_person_id The ID of the contributor person.
     * @return array<mixed> An array of affiliations for the contributor person.
     */
    function getContributorPersonAffiliations($connection, $contributor_person_id): array
    {
        $affiliations = [];
        $stmt = $connection->prepare("
        SELECT a.affiliation_id, a.name, a.rorId
        FROM Affiliation a
        JOIN Contributor_Person_has_Affiliation cpha ON a.affiliation_id = cpha.Affiliation_affiliation_id
        WHERE cpha.Contributor_Person_contributor_person_id = ?
    ");
        $stmt->bind_param('i', $contributor_person_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $affiliations[] = [
                'affiliation_id' => $row['affiliation_id'] ?? null,
                'name' => $row['name'] ?? null,
                'rorId' => $row['rorId'] ?? null
            ];
        }
        return $affiliations;
    }

    /**
     * Retrieves roles for a given contributor person.
     *
     * @param mysqli $connection The database connection.
     * @param int $contributor_person_id The ID of the contributor person.
     * @return array<mixed> An array of roles for the contributor person.
     */
    function getContributorPersonRoles($connection, $contributor_person_id): array
    {
        $roles = [];
        $stmt = $connection->prepare("
        SELECT r.*
        FROM Role r
        JOIN Contributor_Person_has_Role cphr ON r.role_id = cphr.Role_role_id
        WHERE cphr.Contributor_Person_contributor_person_id = ?
    ");
        $stmt->bind_param('i', $contributor_person_id);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $roles[] = [
                'name' => $row['name'] ?? null
            ];
        }
        return $roles;
    }

    /**
     * Retrieves affiliations for a given contributor institution.
     *
     * @param mysqli $connection The database connection.
     * @param int $contributor_institution_id The ID of the contributor institution.
     * @return array<mixed> An array of affiliations for the contributor institution.
     */
    function getContributorInstitutionAffiliations($connection, $contributor_institution_id): array
    {
        $affiliations = [];
        $stmt = $connection->prepare("
        SELECT a.affiliation_id, a.name, a.rorId
        FROM Affiliation a
        JOIN Contributor_Institution_has_Affiliation ciha ON a.affiliation_id = ciha.Affiliation_affiliation_id
        WHERE ciha.Contributor_Institution_contributor_institution_id = ?
    ");
        $stmt->bind_param('i', $contributor_institution_id);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $affiliations[] = [
                'affiliation_id' => $row['affiliation_id'] ?? null,
                'name' => $row['name'] ?? null,
                'rorId' => $row['rorId'] ?? null
            ];
        }
        return $affiliations;
    }

    /**
     * Retrieves roles for a given contributor institution.
     *
     * @param mysqli $connection The database connection.
     * @param int $contributor_institution_id The ID of the contributor institution.
     * @return array<mixed> An array of roles for the contributor institution.
     */
    function getContributorInstitutionRoles($connection, $contributor_institution_id): array
    {
        $roles = [];
        $stmt = $connection->prepare("
        SELECT r.*
        FROM Role r
        JOIN Contributor_Institution_has_Role cihr ON r.role_id = cihr.Role_role_id
        WHERE cihr.Contributor_Institution_contributor_institution_id = ?
    ");
        $stmt->bind_param('i', $contributor_institution_id);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $roles[] = [
                'name' => $row['name'] ?? null
            ];
        }
        return $roles;
    }

    /**
     * Retrieves contributors (persons and institutions) for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array containing two sub-arrays: 'persons' and 'institutions'.
     */
    function getContributors($connection, $resource_id): array
    {
        $contributors = ['persons' => [], 'institutions' => [], 'entries' => []];
        $stmt = $connection->prepare("
        SELECT cp.*, rhcp.*
        FROM Contributor_Person cp
        JOIN Resource_has_Contributor_Person rhcp ON cp.contributor_person_id = rhcp.Contributor_Person_contributor_person_id
        WHERE rhcp.Resource_resource_id = ?
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $person = [
                'familyname' => $row['familyname'] ?? null,
                'givenname' => $row['givenname'] ?? null,
                'orcid' => $row['orcid'] ?? null,
                'Affiliations' => isset($row['affiliations_json']) && is_array(json_decode($row['affiliations_json'], true))
                    ? array_map(static fn($a) => ['name' => $a['label'] ?? '', 'rorId' => $a['rorId'] ?? ''], json_decode($row['affiliations_json'], true))
                    : $this->getContributorPersonAffiliations($connection, $row['contributor_person_id']),
                'Roles' => isset($row['roles_json']) && is_array(json_decode($row['roles_json'], true))
                    ? array_map(static fn($r) => ['name' => $r], json_decode($row['roles_json'], true))
                    : $this->getContributorPersonRoles($connection, $row['contributor_person_id']),
                'email' => $row['contact_email'] ?? '',
                'website' => $row['contact_website'] ?? '',
                'sort_order' => $row['sort_order'] ?? null,
                'type' => 'person',
            ];
            $contributors['persons'][] = $person;
            $contributors['entries'][] = $person;
        }
        $stmt = $connection->prepare("
        SELECT ci.*, rhci.*
        FROM Contributor_Institution ci
        JOIN Resource_has_Contributor_Institution rhci ON ci.contributor_institution_id = rhci.Contributor_Institution_contributor_institution_id
        WHERE rhci.Resource_resource_id = ?
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $institution = [
                'name' => $row['name'] ?? null,
                'Affiliations' => isset($row['affiliations_json']) && is_array(json_decode($row['affiliations_json'], true))
                    ? array_map(static fn($a) => ['name' => $a['label'] ?? '', 'rorId' => $a['rorId'] ?? ''], json_decode($row['affiliations_json'], true))
                    : $this->getContributorInstitutionAffiliations($connection, $row['contributor_institution_id']),
                'Roles' => isset($row['roles_json']) && is_array(json_decode($row['roles_json'], true))
                    ? array_map(static fn($r) => ['name' => $r], json_decode($row['roles_json'], true))
                    : $this->getContributorInstitutionRoles($connection, $row['contributor_institution_id']),
                'email' => $row['contact_email'] ?? '',
                'website' => $row['contact_website'] ?? '',
                'sort_order' => $row['sort_order'] ?? null,
                'type' => 'institution',
            ];
            $contributors['institutions'][] = $institution;
            $contributors['entries'][] = $institution;
        }
        usort($contributors['entries'], static function ($a, $b) {
            $left = $a['sort_order'] === null ? PHP_INT_MAX : (int) $a['sort_order'];
            $right = $b['sort_order'] === null ? PHP_INT_MAX : (int) $b['sort_order'];
            return $left <=> $right;
        });
        return $contributors;
    }

    /**
     * Retrieves contact persons for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array of contact persons with their details and affiliations.
     */
    function getContactPersons($connection, $resource_id): array
    {
        $contactPersons = [];
        $stmt = $connection->prepare("
        SELECT cp.*, rhcp.Resource_has_Contact_Person_id
        FROM Contact_Person cp
        JOIN Resource_has_Contact_Person rhcp ON cp.contact_person_id = rhcp.Contact_Person_contact_person_id
        WHERE rhcp.Resource_resource_id = ?
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $contactPerson = [
                'familyname' => $row['familyname'] ?? null,
                'givenname' => $row['givenname'] ?? null,
                'orcid' => $row['orcid'] ?? null,
                'email' => $row['email'] ?? null,
                'website' => $row['website'] ?? null,
                'Affiliations' => $this->getContactPersonAffiliations($connection, $row['contact_person_id'])
            ];
            $contactPersons[] = $contactPerson;
        }
        return $contactPersons;
    }

    /**
     * Retrieves affiliations for a given contact person.
     *
     * @param mysqli $connection The database connection.
     * @param int $contact_person_id The ID of the contact person.
     * @return array<mixed> An array of affiliations for the contact person.
     */
    function getContactPersonAffiliations($connection, $contact_person_id): array
    {
        $affiliations = [];
        $stmt = $connection->prepare("
        SELECT a.affiliation_id, a.name, a.rorId
        FROM Affiliation a
        JOIN Contact_Person_has_Affiliation cpha ON a.affiliation_id = cpha.Affiliation_affiliation_id
        WHERE cpha.Contact_Person_contact_person_id = ?
    ");
        $stmt->bind_param('i', $contact_person_id);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $affiliations[] = [
                'affiliation_id' => $row['affiliation_id'] ?? null,
                'name' => $row['name'] ?? null,
                'rorId' => $row['rorId'] ?? null
            ];
        }
        return $affiliations;
    }

    /**
     * Retrieves funding references for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array of funding references.
     */
    function getFundingReferences($connection, $resource_id): array
    {
        $funding_references = $this->getRelatedDataMultiple($connection, 'Resource_has_Funding_Reference', 'Resource_resource_id', $resource_id);
        foreach ($funding_references as &$reference) {
            $reference_data = $this->getRelatedData($connection, 'Funding_Reference', 'funding_reference_id', $reference['Funding_Reference_funding_reference_id']);
            if ($reference_data) {
                $reference = array_merge($reference, $reference_data);
            }
        }
        return $funding_references;
    }

    /**
     * Retrieves related works for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array of related works with their identifiers, relations, and identifier types.
     */
    function getRelatedWorks($connection, $resource_id): array
    {
        $stmt = $connection->prepare("
        SELECT rw.*, r.name as relation_name, it.name as identifier_type_name
        FROM Resource_has_Related_Work rhrw
        JOIN Related_Work rw ON rhrw.Related_Work_related_work_id = rw.related_work_id
        LEFT JOIN Relation r ON rw.relation_fk = r.relation_id
        LEFT JOIN Identifier_Type it ON rw.identifier_type_fk = it.identifier_type_id
        WHERE rhrw.Resource_resource_id = ?
        ORDER BY rhrw.sort_order ASC, rhrw.Resource_has_Related_Work_id ASC
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $relatedWorks = [];
        while ($row = $result->fetch_assoc()) {
            $relatedWorks[] = [
                'Identifier' => $row['Identifier'],
                'Relation' => ['name' => $row['relation_name']],
                'IdentifierType' => ['name' => $row['identifier_type_name']]
            ];
        }
        return $relatedWorks;
    }

    /**
     * Retrieves spatial temporal coverage for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array of spatial temporal coverage data.
     */
    function getSpatialTemporalCoverage($connection, $resource_id): array
    {
        $stmt = $connection->prepare("
        SELECT stc.*
        FROM Resource_has_Spatial_Temporal_Coverage rhstc
        JOIN Spatial_Temporal_Coverage stc ON rhstc.Spatial_Temporal_Coverage_spatial_temporal_coverage_id = stc.spatial_temporal_coverage_id
        WHERE rhstc.Resource_resource_id = ?
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Retrieves free keywords for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array of free keywords.
     */
    function getFreeKeywords($connection, $resource_id): array
    {
        $stmt = $connection->prepare("
        SELECT fk.free_keywords_id, fk.free_keyword, fk.isCurated
        FROM Free_Keywords fk
        JOIN Resource_has_Free_Keywords rhfk ON fk.free_keywords_id = rhfk.Free_Keywords_free_keywords_id
        WHERE rhfk.Resource_resource_id = ?
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Retrieves originating laboratories for a given resource.
     *
     * @param mysqli $connection The database connection.
     * @param int $resource_id The ID of the resource.
     * @return array<mixed> An array of originating laboratories with their details and affiliations.
     */
    function getOriginatingLaboratories($connection, $resource_id): array
    {
        $laboratories = [];
        $stmt = $connection->prepare("
        SELECT ol.*
        FROM Originating_Laboratory ol
        JOIN Resource_has_Originating_Laboratory rhol ON ol.Originating_Laboratory_id = rhol.Originating_Laboratory_originating_laboratory_id
        WHERE rhol.Resource_resource_id = ?
    ");
        $stmt->bind_param('i', $resource_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $laboratory = [
                'laboratoryname' => $row['laboratoryname'],
                'labId' => $row['labId'],
                'Affiliations' => $this->getOriginatingLaboratoryAffiliations($connection, $row['originating_laboratory_id'])
            ];
            $laboratories[] = $laboratory;
        }
        return $laboratories;
    }

    /**
     * Retrieves affiliations for a given originating laboratory.
     *
     * @param mysqli $connection The database connection.
     * @param int $originating_laboratory_id The ID of the originating laboratory.
     * @return array<mixed> An array of affiliations for the originating laboratory.
     */
    function getOriginatingLaboratoryAffiliations($connection, $originating_laboratory_id): array
    {
        $affiliations = [];
        $stmt = $connection->prepare("
        SELECT a.*
        FROM Affiliation a
        JOIN Originating_Laboratory_has_Affiliation olha ON a.affiliation_id = olha.Affiliation_affiliation_id
        WHERE olha.Originating_Laboratory_originating_laboratory_id = ?
    ");
        $stmt->bind_param('i', $originating_laboratory_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $affiliations[] = $row;
        }
        return $affiliations;
    }

    /**
     * Generates a uniform path for the base XML file of a resource.
     *
     * @param int $id The identifier of the resource.
     * @return string The absolute path to the XML file.
     * @throws Exception If the XML directory cannot be created.
     */
    private function generate_xml_path($id, ?string $prefix = null)
    {
        $baseDir = realpath(dirname(dirname(dirname(__DIR__))));
        $outputDir = $baseDir . '/xml';

        // Generate folder if it doesn't exist
        if (!file_exists($outputDir)) {
            if (!mkdir($outputDir, 0777, true)) {
                throw new Exception("Could not create XML directory.");
            }
            chmod($outputDir, 0777);
        }
        // Especially for saving xml transformed in different schemas
        $filename = $prefix
            ? $prefix . "_resource_$id.xml"
            : "resource_$id.xml";

        return $outputDir . "/" . $filename;
    }

    /**
     * Generates an XML representation of a resource and saves it to a xml file without any scheme.
     *
     * @param mysqli $connection The database connection.
     * @param int $id The ID of the resource.
     * @return string The XML representation of the resource as a string.
     * @throws Exception If the resource is not found.
     */
    function getResourceAsXml($connection, $id)
    {
        $stmt = $connection->prepare('SELECT * FROM Resource WHERE resource_id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $result = $stmt->get_result();
        $resource = $result->fetch_assoc();

        if (!$resource) {
            throw new Exception("Resource nicht gefunden!");
        }

        $xml = new SimpleXMLElement('<Resource/>');
        $xml->addChild('currentDate', date('Y-m-d'));

        // Resource Information
        if ($resource['doi']) {
            $xml->addChild('doi', htmlspecialchars($resource['doi']));
        }
        if ($resource['version']) {
            $xml->addChild('version', htmlspecialchars($resource['version']));
        }
        if ($resource['year']) {
            $xml->addChild('year', htmlspecialchars($resource['year']));
        }
        if ($resource['dateCreated']) {
            $xml->addChild('dateCreated', htmlspecialchars($resource['dateCreated']));
        }
        if ($resource['dateEmbargoUntil']) {
            $xml->addChild('dateEmbargoUntil', htmlspecialchars($resource['dateEmbargoUntil']));
        }

        // Rights
        $rights = $this->getRelatedData($connection, 'Rights', 'rights_id', $resource['Rights_rights_id']);
        if ($rights) {
            $rightsXml = $xml->addChild('Rights');
            foreach (['text', 'rightsIdentifier', 'rightsURI', 'schemeURI', 'schemeName'] as $key) {
                if ($rights[$key] !== null && $rights[$key] !== '') {
                    $rightsXml->addChild($key, htmlspecialchars($rights[$key], ENT_XML1, 'UTF-8'));
                }
            }
        }

        // Resource Type
        $resourceType = $this->getRelatedData($connection, 'Resource_Type', 'resource_name_id', $resource['Resource_Type_resource_name_id']);
        $resourceTypeXml = $xml->addChild('ResourceType');
        foreach ($resourceType as $key => $value) {
            $resourceTypeXml->addChild($key, htmlspecialchars($value ?? ''));
        }

        // Language
        $language = $this->getRelatedData($connection, 'Language', 'language_id', $resource['Language_language_id']);
        $languageXml = $xml->addChild('Language');
        foreach ($language as $key => $value) {
            $languageXml->addChild($key, htmlspecialchars($value ?? ''));
        }

        // Titles
        $titles = $this->getTitles($connection, $id);
        $titlesXml = $xml->addChild('Titles');
        foreach ($titles as $title) {
            $titleXml = $titlesXml->addChild('Title');
            $titleXml->addChild('text', htmlspecialchars($title['text'] ?? ''));
            $titleXml->addChild('type', htmlspecialchars($title['title_type_name'] ?? ''));
        }

        // Authors
        $authors = $this->getAuthors($connection, $id);
        $authorsXml = $xml->addChild('Authors');

        foreach ($authors as $author) {
            $authorXml = null;
            $unifiedXml = null;

            if (($author['type'] ?? '') === 'person' || !empty($author['familyname']) || !empty($author['givenname']) || !empty($author['orcid'])) {
                $unifiedXml = $authorsXml->addChild('Author');
                $unifiedXml->addChild('familyname', htmlspecialchars($author['familyname'] ?? ''));
                $unifiedXml->addChild('givenname', htmlspecialchars($author['givenname'] ?? ''));
                if (!empty($author['orcid'])) {
                    $unifiedXml->addChild('orcid', htmlspecialchars($author['orcid']));
                }

                $authorXml = $authorsXml->addChild('AuthorPerson');
                $authorXml->addChild('familyname', htmlspecialchars($author['familyname'] ?? ''));
                $authorXml->addChild('givenname', htmlspecialchars($author['givenname'] ?? ''));
                if (!empty($author['orcid'])) {
                    $authorXml->addChild('orcid', htmlspecialchars($author['orcid']));
                }
            } elseif (($author['type'] ?? '') === 'institution' || !empty($author['institutionname'])) {
                $unifiedXml = $authorsXml->addChild('Author');
                $unifiedXml->addChild('institutionname', htmlspecialchars($author['institutionname'] ?? ''));

                $authorXml = $authorsXml->addChild('AuthorInstitution');
                $authorXml->addChild('institutionname', htmlspecialchars($author['institutionname'] ?? ''));
            }

            if (!empty($author['Affiliations']) && $unifiedXml !== null && $authorXml !== null) {
                foreach ([$unifiedXml, $authorXml] as $targetXml) {
                    $affiliationsXml = $targetXml->addChild('Affiliations');
                    foreach ($author['Affiliations'] as $affiliation) {
                        $affiliationXml = $affiliationsXml->addChild('Affiliation');
                        foreach ($affiliation as $key => $value) {
                            if ($key === 'rorId' && empty($value)) {
                                continue;
                            }
                            $affiliationXml->addChild($key, htmlspecialchars($value ?? ''));
                        }
                    }
                }
            }
        }

        // Contact Persons
        // Get contact persons
        $contactPersons = $this->getContactPersons($connection, $id);
        $contributors = $this->getContributors($connection, $id);
        $contactInstitutions = [];
        foreach ($contributors['entries'] as $contributor) {
            $roleNames = array_column($contributor['Roles'], 'name');
            if (!in_array('Contact Person', $roleNames, true)) continue;
            if ($contributor['type'] === 'institution') {
                $contactInstitutions[] = $contributor;
                continue;
            }
            $duplicate = false;
            foreach ($contactPersons as $existing) {
                if (strcasecmp((string) ($existing['familyname'] ?? ''), (string) ($contributor['familyname'] ?? '')) === 0 &&
                    strcasecmp((string) ($existing['email'] ?? ''), (string) ($contributor['email'] ?? '')) === 0) {
                    $duplicate = true;
                    break;
                }
            }
            if (!$duplicate) $contactPersons[] = $contributor;
        }

        // Check if there is any valid contact person data
        $validContactPersons = false;
        foreach ($contactPersons as $contactPerson) {
            if (
                !empty($contactPerson['familyname']) ||
                !empty($contactPerson['givenname']) ||
                !empty($contactPerson['orcid']) ||
                !empty($contactPerson['email']) ||
                !empty($contactPerson['website']) ||
                !empty($contactPerson['Affiliations'])
            ) {
                $validContactPersons = true;
                break;  // Exit the loop once we find a valid contact person
            }
        }

        if ($validContactPersons) {
            $contactPersonsXml = $xml->addChild('ContactPersons');

            // Iterate over contact persons and add them to XML
            foreach ($contactPersons as $contactPerson) {
                if (
                    !empty($contactPerson['familyname']) ||
                    !empty($contactPerson['givenname']) ||
                    !empty($contactPerson['orcid']) ||
                    !empty($contactPerson['email']) ||
                    !empty($contactPerson['website']) ||
                    !empty($contactPerson['Affiliations'])
                ) {
                    // Add ContactPerson element if there's data
                    $contactPersonXml = $contactPersonsXml->addChild('ContactPerson');

                    if ($contactPerson['familyname']) {
                        $contactPersonXml->addChild('familyname', htmlspecialchars($contactPerson['familyname']));
                    }
                    if ($contactPerson['givenname']) {
                        $contactPersonXml->addChild('givenname', htmlspecialchars($contactPerson['givenname']));
                    }
                    if ($contactPerson['orcid']) {
                        $contactPersonXml->addChild('orcid', htmlspecialchars($contactPerson['orcid']));
                    }
                    if ($contactPerson['email']) {
                        $contactPersonXml->addChild('email', htmlspecialchars($contactPerson['email']));
                    }
                    if ($contactPerson['website']) {
                        $contactPersonXml->addChild('website', htmlspecialchars($contactPerson['website']));
                    }

                    if ($contactPerson['Affiliations']) {
                        $affiliationsXml = $contactPersonXml->addChild('Affiliations');
                        foreach ($contactPerson['Affiliations'] as $affiliation) {
                            $affiliationXml = $affiliationsXml->addChild('Affiliation');
                            foreach ($affiliation as $key => $value) {
                                // Skip adding <rorId> if it's empty or not set
                                if ($key === 'rorId' && empty($value)) {
                                    continue;
                                }
                                $affiliationXml->addChild($key, htmlspecialchars($value ?? ''));
                            }
                        }
                    }
                }
            }
        }
        if ($contactInstitutions) {
            $contactsXml = $xml->addChild('ContactInstitutions');
            foreach ($contactInstitutions as $institution) {
                $contactXml = $contactsXml->addChild('ContactInstitution');
                $contactXml->addChild('name', htmlspecialchars($institution['name'] ?? ''));
                if ($institution['email']) $contactXml->addChild('email', htmlspecialchars($institution['email']));
                if ($institution['website']) $contactXml->addChild('website', htmlspecialchars($institution['website']));
            }
        }
        // Originating Laboratory
        $originatingLaboratories = $this->getOriginatingLaboratories($connection, $id);
        if ($originatingLaboratories) {
            $originatingLaboratoriesXml = $xml->addChild('OriginatingLaboratories');
            foreach ($originatingLaboratories as $laboratory) {
                $laboratoryXml = $originatingLaboratoriesXml->addChild('OriginatingLaboratory');
                $laboratoryXml->addChild('laboratoryname', htmlspecialchars($laboratory['laboratoryname']));
                $laboratoryXml->addChild('labId', htmlspecialchars($laboratory['labId'] ?? ''));
                if (isset($laboratory['Affiliations'])) {
                    $affiliationsXml = $laboratoryXml->addChild('Affiliations');
                    foreach ($laboratory['Affiliations'] as $affiliation) {
                        $affiliationXml = $affiliationsXml->addChild('Affiliation');
                        foreach ($affiliation as $key => $value) {
                            // Skip adding <rorId> if it's empty or not set
                            if ($key === 'rorId' && empty($value)) {
                                continue;
                            }
                            $affiliationXml->addChild($key, htmlspecialchars($value ?? ''));
                        }
                    }
                }
            }
        }
        // Contributors
        $contributorsXml = null;
        if (!empty($contributors['persons']) || !empty($contributors['institutions'])) {
            $contributorsXml = $xml->addChild('Contributors');
        }
        if ($contributorsXml !== null) {
            // Preserve the mixed card order for round trips; the separate Persons and
            // Institutions blocks below remain for readers of the legacy XML layout.
            foreach ($contributors['entries'] as $position => $entry) {
                $itemXml = $contributorsXml->addChild('Contributor');
                $itemXml->addAttribute('type', $entry['type']);
                $itemXml->addAttribute('order', (string) $position);
                if ($entry['type'] === 'person') {
                    $itemXml->addChild('familyname', htmlspecialchars($entry['familyname'] ?? ''));
                    $itemXml->addChild('givenname', htmlspecialchars($entry['givenname'] ?? ''));
                    if ($entry['orcid']) $itemXml->addChild('orcid', htmlspecialchars($entry['orcid']));
                } else {
                    $itemXml->addChild('institutionname', htmlspecialchars($entry['name'] ?? ''));
                }
                $affiliationsXml = $itemXml->addChild('Affiliations');
                foreach ($entry['Affiliations'] as $affiliation) {
                    $affiliationXml = $affiliationsXml->addChild('Affiliation');
                    $affiliationXml->addChild('name', htmlspecialchars($affiliation['name'] ?? ''));
                    if ($affiliation['rorId'] ?? '') $affiliationXml->addChild('rorId', htmlspecialchars($affiliation['rorId']));
                }
                $rolesXml = $itemXml->addChild('Roles');
                foreach ($this->getContributorRolesForExport($entry['Roles']) as $role) {
                    $roleXml = $rolesXml->addChild('Role');
                    $roleXml->addChild('name', htmlspecialchars($role['name'] ?? ''));
                }
                if (in_array('Contact Person', array_column($entry['Roles'], 'name'), true)) {
                    if ($entry['email']) $itemXml->addChild('email', htmlspecialchars($entry['email']));
                    if ($entry['website']) $itemXml->addChild('website', htmlspecialchars($entry['website']));
                }
            }
        }
        // Contributor Persons
        if (!empty($contributors['persons']) && $contributorsXml !== null) {
            $personsXml = $contributorsXml->addChild('Persons');
            foreach ($contributors['persons'] as $person) {

                $personXml = $personsXml->addChild('Person');
                if (!empty($person['familyname'])) {
                    $personXml->addChild('familyname', htmlspecialchars($person['familyname']));
                }
                if (!empty($person['givenname'])) {
                    $personXml->addChild('givenname', htmlspecialchars($person['givenname']));
                }

                if (!empty($person['orcid'])) {
                    $personXml->addChild('orcid', htmlspecialchars($person['orcid']));
                }
                if (isset($person['Affiliations'])) {
                    $affiliationsXml = $personXml->addChild('Affiliations');
                    foreach ($person['Affiliations'] as $affiliation) {
                        $affiliationXml = $affiliationsXml->addChild('Affiliation');
                        foreach ($affiliation as $key => $value) {
                            // Skip adding <rorId> if it's empty or not set
                            if ($key === 'rorId' && empty($value)) {
                                continue;
                            }
                            $affiliationXml->addChild($key, htmlspecialchars($value ?? ''));
                        }
                    }
                }
                $rolesXml = $personXml->addChild('Roles');
                foreach ($this->getContributorRolesForExport($person['Roles'] ?? []) as $role) {
                    $roleXml = $rolesXml->addChild('Role');
                    $roleXml->addChild('name', htmlspecialchars($role['name'] ?? ''));
                }
            }
        }

        // Contributor Institutions
        if (!empty($contributors['institutions']) && $contributorsXml !== null) {
            $institutionsXml = $contributorsXml->addChild('Institutions');
            foreach ($contributors['institutions'] as $institution) {
                $institutionXml = $institutionsXml->addChild('Institution');
                $institutionXml->addChild('name', htmlspecialchars($institution['name'] ?? ''));
                if (isset($institution['Affiliations'])) {
                    $affiliationsXml = $institutionXml->addChild('Affiliations');
                    foreach ($institution['Affiliations'] as $affiliation) {
                        $affiliationXml = $affiliationsXml->addChild('Affiliation');
                        foreach ($affiliation as $key => $value) {
                            // Skip adding <rorId> if it's empty or not set
                            if ($key === 'rorId' && empty($value)) {
                                continue;
                            }
                            $affiliationXml->addChild($key, htmlspecialchars($value ?? ''));
                        }
                    }
                }
                $rolesXml = $institutionXml->addChild('Roles');
                foreach ($this->getContributorRolesForExport($institution['Roles'] ?? []) as $role) {
                    $roleXml = $rolesXml->addChild('Role');
                    $roleXml->addChild('name', htmlspecialchars($role['name'] ?? ''));
                }
            }
        }

        // Descriptions (only valid DataCite types)
        $descriptions = $this->getDescriptions($connection, $id);
        $validDescriptionTypes = ['Abstract', 'Methods', 'SeriesInformation', 'TableOfContents', 'TechnicalInfo', 'Other'];
        $descriptionsXml = $xml->addChild('Descriptions');
        foreach ($descriptions as $description) {
            // Only include descriptions with valid DataCite types
            if (in_array($description['type'], $validDescriptionTypes)) {
                $descriptionText = str_replace(["\r\n", "\r"], "\n", (string) $description['description']);
                $descriptionXml = $descriptionsXml->addChild('Description');
                $descriptionXml->addChild('type', htmlspecialchars($description['type']));
                $descriptionXml->addChild('description', htmlspecialchars($descriptionText));
            }
        }

        // Thesaurus Keywords
        $thesaurusKeywords = $this->getThesaurusKeywords($connection, $id);
        if ($thesaurusKeywords) {
            $keywordsXml = $xml->addChild('ThesaurusKeywords');

            // Add individual keywords
            foreach ($thesaurusKeywords as $keyword) {
                $keywordXml = $keywordsXml->addChild('Keyword');
                foreach ($keyword as $key => $value) {
                    if ($value !== null) {
                        $keywordXml->addChild($key, htmlspecialchars($value));
                    }
                }
            }

            // Load lastUpdated data from JSON files
            $keywordData = $this->loadThesauriData();

            // Map cache file keys to XSD element names
            $lastUpdatedMapping = [
                'gcmdPlatformsKeywords' => 'lastUpdatedGcmdPlatformsKeywords',
                'gcmdInstrumentsKeywords' => 'lastUpdatedGcmdInstrumentsKeywords',
                'gcmdScienceKeywords' => 'lastUpdatedGcmdScienceKeywords',
                'chronostratTimescale' => 'lastUpdatedChronostratTimescale',
                'gemet' => 'lastUpdatedGemet',
                'msl-vocabularies' => 'lastUpdatedMslVocabularies'
            ];

            // Add lastUpdated elements if data is available
            foreach ($lastUpdatedMapping as $jsonKey => $xmlElement) {
                if (!empty($keywordData[$jsonKey])) {
                    $keywordsXml->addChild($xmlElement, date('Y-m-d', strtotime($keywordData[$jsonKey])));
                }
            }
        }


        // Free Keywords
        $freeKeywords = $this->getFreeKeywords($connection, $id);
        if ($freeKeywords) {
            $freeKeywordsXml = $xml->addChild('FreeKeywords');
            foreach ($freeKeywords as $keyword) {
                $keywordXml = $freeKeywordsXml->addChild('Keyword');
                $keywordXml->addChild('free_keywords_id', htmlspecialchars($keyword['free_keywords_id']));
                $keywordXml->addChild('free_keyword', htmlspecialchars($keyword['free_keyword']));
                $keywordXml->addChild('isCurated', htmlspecialchars($keyword['isCurated']));
            }
        }

        // Spatial Temporal Coverages
        $spatialTemporalCoverages = $this->getSpatialTemporalCoverage($connection, $id);
        $coveragesXml = $xml->addChild('SpatialTemporalCoverages');
        foreach ($spatialTemporalCoverages as $coverage) {
            $coverageXml = $coveragesXml->addChild('SpatialTemporalCoverage');
            foreach ($coverage as $key => $value) {
                // Check if max value and not empty
                if (in_array($key, ['latitudeMax', 'longitudeMax'])) {
                    if (!empty($value)) {
                        $coverageXml->addChild($key, htmlspecialchars($value));
                    }
                } else if (in_array($key, ['dateStart', 'dateEnd', 'timeStart', 'timeEnd'])) {
                    if (!empty($value)) {
                        $coverageXml->addChild($key, htmlspecialchars($value));
                    }
                } else {
                    if ($value !== null) {
                        $coverageXml->addChild($key, htmlspecialchars($value));
                    }
                }
            }
        }

        // Related Works
        $relatedWorks = $this->getRelatedWorks($connection, $id);
        if ($relatedWorks) {
            $relatedWorksXml = $xml->addChild('RelatedWorks');
            foreach ($relatedWorks as $work) {
                $workXml = $relatedWorksXml->addChild('RelatedWork');
                $identifier = $work['Identifier'] ?? '';
                $workXml->addChild(
                    'Identifier',
                    htmlspecialchars((string) $identifier, ENT_XML1, 'UTF-8')
                );
                $relationName = '';
                if (isset($work['Relation'])) {
                    if (is_array($work['Relation'])) {
                        $relationName = $work['Relation']['name'] ?? '';
                    } else {
                        $relationName = $work['Relation'];
                    }
                }
                $relationXml = $workXml->addChild('Relation');
                $relationXml->addChild(
                    'name',
                    htmlspecialchars((string) $relationName, ENT_XML1, 'UTF-8')
                );
                $identifierTypeName = '';
                if (isset($work['IdentifierType'])) {
                    if (is_array($work['IdentifierType'])) {
                        $identifierTypeName = $work['IdentifierType']['name'] ?? '';
                    } else {
                        $identifierTypeName = $work['IdentifierType'];
                    }
                }

                $identifierTypeXml = $workXml->addChild('IdentifierType');
                $identifierTypeXml->addChild(
                    'name',
                    htmlspecialchars((string) $identifierTypeName, ENT_XML1, 'UTF-8')
                );
            }
        }

        // Funding References
        $fundingReferences = $this->getFundingReferences($connection, $id);
        if ($fundingReferences) {
            $fundingReferencesXml = $xml->addChild('FundingReferences');
            foreach ($fundingReferences as $reference) {
                $referenceXml = $fundingReferencesXml->addChild('FundingReference');
                foreach ($reference as $key => $value) {
                    if ($key === 'funderid' && empty($value)) {
                        continue;
                    }
                    if ($key === 'funderidtyp' && empty($value)) {
                        continue;
                    }
                    if ($key === 'grantnumber' && empty($value)) {
                        continue;
                    }
                    if ($key === 'grantname' && empty($value)) {
                        continue;
                    }
                    if ($key === 'awarduri' && empty($value)) {
                        continue;
                    }
                    $referenceXml->addChild($key, htmlspecialchars($value ?? ''));
                }
            }
        }

        // XML formating
        $dom = dom_import_simplexml($xml)->ownerDocument;
        $dom->formatOutput = true;


        $outputFile = $this->generate_xml_path($id);
        // It saves the in-memory XML to a file on the disk.
        if (!@$dom->save($outputFile)) {
            throw new Exception("Konnte XML-Datei nicht speichern: " . error_get_last()['message']);
        }
        $savedXml = file_get_contents($outputFile);
        if ($savedXml === false) {
            throw new Exception("Konnte XML-Datei nicht lesen: " . $outputFile);
        }
        if (file_put_contents($outputFile, $this->encodeLiteralNewlineEscapes($savedXml)) === false) {
            throw new Exception("Konnte XML-Datei nicht speichern: " . $outputFile);
        }

        // DB-Verbindung schließen
        $stmt->close();
        // Return the XML as a string (additionally to saving it)
        return $this->encodeLiteralNewlineEscapes($xml->asXML() ?: '');
    }

    /**
     * Turns the two-character sequence \n inside description text into a line-feed character reference.
     *
     * XML has no backslash escapes, so a stored "\n" would otherwise stay the characters
     * backslash and n. The replacement runs on already escaped XML so "&#10;" is not
     * escaped again into "&amp;#10;". Real newline characters are left unchanged.
     */
    private function encodeLiteralNewlineEscapes(string $xml): string
    {
        $encoded = preg_replace_callback(
            '#<description>(.*?)</description>#s',
            static fn (array $match): string => '<description>' . str_replace('\\n', '&#10;', $match[1]) . '</description>',
            $xml
        );

        return $encoded ?? $xml;
    }

    /**
     * Return explicit contributor roles or the DataCite-compatible draft fallback.
     *
     * The fallback is intentionally applied only while building export XML. It
     * must not be written to contributor role relations because the user did not
     * explicitly select it.
     *
     * @param array<int, array{name?: mixed}> $roles
     * @return array<int, array{name: mixed}>
     */
    private function getContributorRolesForExport(array $roles): array
    {
        return $roles !== [] ? $roles : [['name' => 'Other']];
    }

    /**
     * Transforms an XML resource using an XSLT stylesheet and either saves or downloads the result.
     *
     * @param int    $id       The identifier of the resource.
     * @param string $format   The format to which the XML should be transformed ('iso' and 'datacite').
     * @param bool   $download Optional. If true, the transformed XML will be downloaded; if false, it will be returned as a string. Default is false.
     *
     * @throws Exception If the format is invalid, required files are missing, or the XSLT transformation fails.
     *
     * @return string|null The transformed XML as a string if $download is false; null if the XML is downloaded.
     */
    function transformAndSaveOrDownloadXml($id, $format, $download = false, ?string $sourceXmlString = null)
    {
        $formatInfo = $this->getTransformFormatInfo($format);
        
        if ($sourceXmlString === null) {
            // Temporarily create FreestyleXML
            $this->getResourceAsXml($this->connection, $id);
            $inputXmlPath = $this->generate_xml_path($id);

            if (!file_exists($inputXmlPath)) {
                throw new Exception("Required resource XML file is missing. xmlpath is {$inputXmlPath}");
            }

            $sourceXmlString = file_get_contents($inputXmlPath);
            if ($sourceXmlString === false) {
                throw new Exception("Could not read resource XML file: {$inputXmlPath}");
            }
        }

        $outputXmlPath = $this->generate_xml_path($id, $formatInfo['outputPrefix']);
        //REPLACES $baseDir . "/xml/" . $formatInfo[$format]['outputPrefix'] . "_resource_$id.xml";

        $newXml = $this->transformResourceXmlString($sourceXmlString, $format);

        if ($download) {
            // Set headers for download and output the file
            header('Content-Type: application/xml');
            header('Content-Disposition: attachment; filename="' . basename($outputXmlPath) . '"');
            header('Content-Length: ' . strlen($newXml));
            echo $newXml;
            exit();
        } else {
            // Return the XML string
            return $newXml;
        }
    }

    /**
     * Transforms a resource XML string with the configured XSLT for the requested format.
     *
     * @param string $sourceXmlString The source Resource XML string.
     * @param string $format The target format, either datacite or iso.
     * @return string The transformed XML string.
     * @throws Exception If the format is invalid, files are missing, or transformation fails.
     */
    public function transformResourceXmlString(string $sourceXmlString, string $format): string
    {
        $formatInfo = $this->getTransformFormatInfo($format);
        $baseDir = realpath(dirname(dirname(dirname(__DIR__))));
        $xsltPath = $baseDir . "/schemas/XSLT/" . $formatInfo['xsltFile'];

        if (!file_exists($xsltPath)) {
            throw new Exception("Required XSLT file is missing. xsltpath is {$xsltPath}");
        }

        $xml = new DOMDocument;
        if (!$xml->loadXML($sourceXmlString)) {
            throw new Exception("Could not parse source resource XML string.");
        }

        $xsl = new DOMDocument;
        $xsl->load($xsltPath);

        $proc = new XSLTProcessor;
        $proc->importStyleSheet($xsl);
        $contactAddressRepository = $GLOBALS['contactAddressRepository'] ?? 'datapub@gfz.de';
        $proc->setParameter('', 'contactAddressRepository', $contactAddressRepository);
        $newXml = $proc->transformToXML($xml);

        if ($newXml === false) {
            throw new Exception("Error during XSLT transformation.");
        }

        if ($format === 'iso') {
            $newXml = $this->stripEmptyIsoCreationDates($newXml);
        }

        if ($format === 'datacite') {
            $newXml = $this->stripEmptyDataciteElements($newXml);
            $newXml = $this->restoreDataCiteAwardUrisWithoutNumbers($newXml, $sourceXmlString);
            $newXml = $this->restoreDataCiteDateOnlyCoverageDates($newXml, $sourceXmlString);
        }

        return $newXml;
    }

    /**
     * @return array{xsltFile: string, outputPrefix: string}
     */
    private function getTransformFormatInfo(string $format): array
    {
        $formatInfo = [
            'iso' => [
                'xsltFile' => 'MappingMapToIso.xslt',
                'outputPrefix' => 'iso'
            ],
            'datacite' => [
                'xsltFile' => 'MappingMapToDataCiteSchema47.xslt',
                'outputPrefix' => 'datacite'
            ]
        ];

        if (!isset($formatInfo[$format])) {
            throw new Exception("Invalid format.");
        }

        return $formatInfo[$format];
    }

    /**
     * Transforms the DataCite XML export into compact JSON-LD.
     *
     * When a source XML string is supplied, the transformation uses that
     * document directly instead of rebuilding it from the database. This is
     * used by local save workflows to preserve current structured form payloads.
     *
     * @param int $id The database identifier of the resource.
     * @param string|null $sourceXmlString Optional internal Resource XML to transform.
     * @return string JSON-LD representation of the DataCite export.
     *
     * @throws Exception When the DataCite transformation cannot be completed.
     * @throws InvalidArgumentException When the generated DataCite XML is invalid.
     * @throws JsonException When the JSON-LD payload cannot be encoded.
     */
    public function transformResourceToJsonLd(int $id, ?string $sourceXmlString = null): string
    {
        $dataciteXml = $this->transformAndSaveOrDownloadXml($id, 'datacite', false, $sourceXmlString);
        $service = new DataCiteJsonLdService();

        return $service->convertXmlStringToJsonLd($dataciteXml);
    }

    /**
     * Finds the first DataCite child that must follow <dates> in schema order.
     *
     * @param DOMXPath $xpath XPath configured with the DataCite namespace.
     * @param DOMElement $resource DataCite resource element.
     * @return DOMNode|null Node before which <dates> should be inserted.
     */
    private function findDataCiteDatesInsertBefore(DOMXPath $xpath, DOMElement $resource): ?DOMNode
    {
        $followingDateElements = [
            'language',
            'alternateIdentifiers',
            'relatedIdentifiers',
            'sizes',
            'formats',
            'version',
            'rightsList',
            'descriptions',
            'geoLocations',
            'fundingReferences',
            'relatedItems'
        ];

        foreach ($followingDateElements as $elementName) {
            $node = $xpath->query("dc:{$elementName}", $resource)->item(0);
            if ($node instanceof DOMNode) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Restores Award URIs that the generated XSLT omits when no grant number exists.
     *
     * DataCite represents awardURI as an attribute of awardNumber. The schema permits
     * awardNumber to have empty string content, but the generated XSLT only creates the
     * element when the source contains a non-empty grantnumber.
     *
     * @param string $dataciteXml Transformed DataCite XML.
     * @param string $sourceXml Source resource XML used for the transformation.
     * @return string DataCite XML with URI-only award numbers preserved.
     */
    private function restoreDataCiteAwardUrisWithoutNumbers(string $dataciteXml, string $sourceXml): string
    {
        $sourceDom = new DOMDocument();
        if (!$sourceDom->loadXML($sourceXml)) {
            return $dataciteXml;
        }

        $sourceXPath = new DOMXPath($sourceDom);
        $sourceReferences = $sourceXPath->query(
            '/*[local-name()=\'Resource\']/*[local-name()=\'FundingReferences\']/*[local-name()=\'FundingReference\']'
        );
        if ($sourceReferences === false || $sourceReferences->length === 0) {
            return $dataciteXml;
        }

        $dom = new DOMDocument();
        $dom->formatOutput = true;
        if (!$dom->loadXML($dataciteXml)) {
            return $dataciteXml;
        }

        $ns = 'http://datacite.org/schema/kernel-4';
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('dc', $ns);
        $targetReferences = $xpath->query('//dc:fundingReferences/dc:fundingReference');
        if ($targetReferences === false) {
            return $dataciteXml;
        }

        foreach ($sourceReferences as $index => $sourceReference) {
            $awardUri = trim((string) $sourceXPath->evaluate(
                'string(*[local-name()=\'awarduri\'][1])',
                $sourceReference
            ));
            $grantNumber = trim((string) $sourceXPath->evaluate(
                'string(*[local-name()=\'grantnumber\'][1])',
                $sourceReference
            ));

            if ($awardUri === '' || $grantNumber !== '') {
                continue;
            }

            $targetReference = $targetReferences->item($index);
            if (!$targetReference instanceof DOMElement) {
                continue;
            }

            $existingAwardNumber = $xpath->query('dc:awardNumber', $targetReference)->item(0);
            if ($existingAwardNumber instanceof DOMElement) {
                continue;
            }

            $awardNumber = $dom->createElementNS($ns, 'awardNumber');
            $awardNumber->setAttribute('awardURI', $awardUri);

            $awardTitle = $xpath->query('dc:awardTitle', $targetReference)->item(0);
            if ($awardTitle instanceof DOMNode) {
                $targetReference->insertBefore($awardNumber, $awardTitle);
            } else {
                $targetReference->appendChild($awardNumber);
            }
        }

        return $dom->saveXML();
    }

    /**
     * Restores date-only STC coverage intervals that the generated XSLT omits.
     *
     * @param string $dataciteXml Transformed DataCite XML.
     * @param string $sourceXml Source resource XML used for the transformation.
     * @return string DataCite XML with date-only Coverage dates preserved.
     */
    private function restoreDataCiteDateOnlyCoverageDates(string $dataciteXml, string $sourceXml): string
    {
        $coverageIntervals = $this->extractDateOnlyCoverageIntervals($sourceXml);
        if ($coverageIntervals === []) {
            return $dataciteXml;
        }

        $dom = new DOMDocument();
        $dom->formatOutput = true;
        if (!$dom->loadXML($dataciteXml)) {
            return $dataciteXml;
        }

        $ns = 'http://datacite.org/schema/kernel-4';
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('dc', $ns);

        $resources = $xpath->query('//dc:resource');
        foreach ($resources as $resource) {
            if (!$resource instanceof DOMElement) {
                continue;
            }

            $dates = $xpath->query('dc:dates', $resource)->item(0);
            if (!$dates instanceof DOMElement) {
                $dates = $dom->createElementNS($ns, 'dates');
                $insertBefore = $this->findDataCiteDatesInsertBefore($xpath, $resource);
                if ($insertBefore !== null) {
                    $resource->insertBefore($dates, $insertBefore);
                } else {
                    $resource->appendChild($dates);
                }
            }

            $existingCoverageDates = [];
            foreach ($xpath->query('dc:date[@dateType="Coverage"]', $dates) as $dateNode) {
                $existingCoverageDates[] = trim($dateNode->textContent);
            }

            foreach ($coverageIntervals as $coverageInterval) {
                if (in_array($coverageInterval, $existingCoverageDates, true)) {
                    continue;
                }

                $date = $dom->createElementNS($ns, 'date', $coverageInterval);
                $date->setAttribute('dateType', 'Coverage');
                $dates->appendChild($date);
                $existingCoverageDates[] = $coverageInterval;
            }
        }

        return $dom->saveXML();
    }

    /**
     * @return array<int, string>
     */
    private function extractDateOnlyCoverageIntervals(string $sourceXml): array
    {
        $dom = new DOMDocument();
        if (!$dom->loadXML($sourceXml)) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $coverageNodes = $xpath->query('//*[local-name()="SpatialTemporalCoverage"]');
        $coverageIntervals = [];

        foreach ($coverageNodes as $coverageNode) {
            $dateStart = $this->childTextByLocalName($xpath, $coverageNode, 'dateStart');
            if ($dateStart === '') {
                continue;
            }

            $timeStart = $this->childTextByLocalName($xpath, $coverageNode, 'timeStart');
            $timeEnd = $this->childTextByLocalName($xpath, $coverageNode, 'timeEnd');
            if ($timeStart !== '' || $timeEnd !== '') {
                continue;
            }

            $dateEnd = $this->childTextByLocalName($xpath, $coverageNode, 'dateEnd');
            $coverageIntervals[] = $dateStart . '/' . $dateEnd;
        }

        return $coverageIntervals;
    }

    /**
     * Reads the trimmed text of a direct child selected by local-name.
     *
     * @param DOMXPath $xpath XPath helper.
     * @param DOMNode $contextNode Parent node to search below.
     * @param string $localName Local element name to read.
     * @return string Trimmed child text, or an empty string when absent.
     */
    private function childTextByLocalName(DOMXPath $xpath, DOMNode $contextNode, string $localName): string
    {
        $node = $xpath->query('./*[local-name()="' . $localName . '"]', $contextNode)->item(0);

        return $node instanceof DOMNode ? trim($node->textContent) : '';
    }

    /**
     * Removes empty elements from a DataCite XML string that would violate the
     * nonemptycontentStringType constraint (minLength=1).
     *
     * The XSLT transformation outputs optional elements like <givenName>, <familyName>,
     * <affiliation>, <nameIdentifier>, and <date> unconditionally, even when the source value
     * is null or an empty string. DataCite schema requires all of these to have
     * non-empty text content. This method strips them after the fact so the XSLT
     * (which carries a "do not modify" comment as it was MapForce-generated) does not
     * need to be changed.
     *
     * Also removes empty <geoLocationPoint> elements (no pointLongitude/pointLatitude
     * children) which arise when a SpatialTemporalCoverage row has only a description
     * but no coordinates.
     *
     * @param string $xml Raw DataCite XML string.
     * @return string Cleaned DataCite XML string.
     */
    private function stripEmptyDataciteElements(string $xml): string
    {
        $dom = new DOMDocument();
        $dom->formatOutput = true;
        if (!$dom->loadXML($xml)) {
            return $xml; // Return unchanged if unparseable
        }

        $ns = 'http://datacite.org/schema/kernel-4';
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('dc', $ns);
        
        // Elements whose text content must be non-empty per DataCite schema constraints.
        // Remove the element entirely when content is blank/whitespace-only.
        $leafElements = ['givenName', 'familyName', 'nameIdentifier', 'affiliation', 'date'];
        foreach ($leafElements as $tag) {
            $nodes = $xpath->query("//dc:{$tag}"); 
            foreach ($nodes as $node) {
                if (trim($node->textContent) === '') {
                    $node->parentNode->removeChild($node);
                }
            }
        }

        // Remove <geoLocationPoint> that has no coordinate children — happens when
        // a coverage row carries only a description (no lat/lon values).
        $emptyPoints = $xpath->query('//dc:geoLocationPoint[not(dc:pointLongitude) or not(dc:pointLatitude)]');
        foreach ($emptyPoints as $node) {
            $node->parentNode->removeChild($node);
        }

        return $dom->saveXML();
    }

    /**
     * Removes empty ISO creation date nodes generated from an optional Date Created.
     *
     * @param string $xml Raw ISO XML string.
     * @return string Cleaned ISO XML string.
     */
    private function stripEmptyIsoCreationDates(string $xml): string
    {
        $dom = new DOMDocument();
        $dom->formatOutput = true;
        if (!$dom->loadXML($xml)) {
            return $xml;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('gmd', 'http://www.isotc211.org/2005/gmd');
        $xpath->registerNamespace('gco', 'http://www.isotc211.org/2005/gco');

        $emptyCreationDates = $xpath->query(
            '//gmd:date[gmd:CI_Date[gmd:date/gco:Date[normalize-space(.) = ""] and gmd:dateType/gmd:CI_DateTypeCode[@codeListValue="creation"]]]'
        );
        foreach ($emptyCreationDates as $node) {
            $node->parentNode->removeChild($node);
        }

        return $dom->saveXML();
    }
    /**
     * Exports a resource in the specified metadata scheme and initiates a file download.
     *
     * @param array<mixed> $vars An associative array containing 'id' and 'scheme'.
     * @return string|null
     */
    public function exportResourceDownload(array $vars): ?string
    {
        $this->handleExport($vars, true);
        return null; // This line will never be reached due to exit() in handleExport
    }

    /**
     * Exports a resource in the specified metadata scheme and outputs it directly.
     *
     * @param array<mixed> $vars An associative array containing 'id' and 'scheme'.
     * @return string|null
     */
    public function exportResource(array $vars): ?string
    {
        $this->handleExport($vars, false);
        return null; // This line will never be reached due to exit() in handleExport
    }

    /**
     * Handles the export of a resource, either by downloading it or outputting it directly.
     *
     * @param array<mixed> $vars     An associative array containing 'id' and 'scheme'.
     * @param bool  $download If true, the resource will be downloaded; if false, it will be output directly.
     * @return void
     */
    private function handleExport(array $vars, $download)
    {
        $id = intval($vars['id']);
        $scheme = strtolower($vars['scheme']);

        // Check for valid schema formats
        $validSchemes = ['datacite', 'iso', 'jsonld'];
        if (!in_array($scheme, $validSchemes)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid metadata scheme. Supported schemes are: ' . implode(', ', $validSchemes)]);
            return;
        }

        try {
            if ($scheme === 'jsonld') {
                $result = $this->transformResourceToJsonLd($id);
                $filename = "dataset_{$id}_jsonld.jsonld";
                $contentType = 'application/ld+json; charset=utf-8';
            } else {
                $result = $this->transformAndSaveOrDownloadXml($id, $scheme, false);
                $filename = "dataset_{$id}_{$scheme}.xml";
                $contentType = 'application/xml; charset=utf-8';
            }

            if ($download) {
                // Ensure no output has been sent before headers
                if (ob_get_level()) {
                    ob_end_clean();
                }

                header('Content-Type: ' . $contentType);
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                header('Content-Length: ' . strlen($result));

                echo $result;
                flush();
                exit();
            } else {
                header('Content-Type: ' . $contentType);
                echo $result;
            }
        } catch (Exception $e) {
            http_response_code(400);
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit();
    }

    /**
     * Exports all metadata schemes for a resource and initiates a file download.
     *
     * @param array<mixed> $vars An associative array containing 'id'.
     * @return string|null
     */
    public function exportAllDownload(array $vars): ?string
    {
        return $this->handleExportAll($vars, true, false);
    }

    /**
     * Exports all metadata schemes for a resource and outputs them directly.
     *
     * @param array<mixed> $vars An associative array containing 'id'.
     * @return string|null
     */
    public function exportAll(array $vars): ?string
    {
        return $this->handleExportAll($vars, false, false);
    }

    /**
     * Handles the export of all metadata schemes for a resource, either by downloading or outputting directly.
     *
     * @param array<mixed> $vars     An associative array containing 'id'.
     * @param bool  $download If true, the combined XML will be downloaded; if false, it will be output directly.
     * @param bool  $returnAsString If true, the combined XML string is returned instead of being output.
     * @return string|null
     */
    private function handleExportAll(array $vars, $download, $returnAsString = false, ?string $sourceXmlString = null): ?string
    {
        $id = intval($vars['id']);

        try {
            // Retrieve all three XML formats
            $dataciteXml = $this->transformAndSaveOrDownloadXml($id, 'datacite', false, $sourceXmlString);
            $isoXml = $this->transformAndSaveOrDownloadXml($id, 'iso', false, $sourceXmlString);
            // Remove XML declarations from individual XMLs
            $dataciteXml = preg_replace('/<\?xml[^>]+\?>/', '', $dataciteXml);
            $isoXml = preg_replace('/<\?xml[^>]+\?>/', '', $isoXml);
            // Create the combined XML
            $combinedXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<envelope>
    $dataciteXml

    $isoXml

</envelope>
XML;

            if ($returnAsString) {
                return $combinedXml;
            }

            if ($download) {
                // Ensure no output has been sent before headers
                if (ob_get_level()) {
                    ob_end_clean();
                }

                $filename = "dataset_{$id}_all.xml";

                // Binary Transfer
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                header('Content-Length: ' . strlen($combinedXml));
                header('Content-Transfer-Encoding: binary');
                header('Connection: close');

                echo $combinedXml;
                flush();
            } else {
                header('Content-Type: application/xml; charset=utf-8');
                echo $combinedXml;
            }
        } catch (\Throwable $e) {
            if ($returnAsString) {
                throw $e;
            }
            http_response_code(400);
            echo json_encode(['error' => $e->getMessage()]);
            exit();
        }
        return null;
    }
    /**
     * this public function is used as an endpoint to get the XML in all formats. So called envelope.
     * Generates a transformed XML string for a given format without downloading it.
     *
     * @param mysqli $connection The database connection.
     * @param int $id The ID of the resource.
     */
    public function envelopeXmlAsString($connection, $id, ?string $sourceXmlString = null): string
    {
        // Use the existing private function, returning the combined XML as a string.
        $vars = ['id' => $id];
        return $this->handleExportAll($vars, false, true, $sourceXmlString);
    }
}
