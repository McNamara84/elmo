<?php
/**
 *
 * This controller handles validation-related API requests, such as retrieving patterns for identifier types.
 *
 */

// Feature flags and the process environment supply configuration.
// settings.php is an optional developer override.
require_once __DIR__ . '/../../../feature_flags.php';
require_once __DIR__ . '/../../../includes/env_variables_reader.php';
if (is_readable(__DIR__ . '/../../../settings.php')) {
    require_once __DIR__ . '/../../../settings.php';
}
if (is_readable(__DIR__ . '/../../../playwright_variant_lock.php')) {
    require __DIR__ . '/../../../playwright_variant_lock.php';
}
require_once __DIR__ . '/../../../includes/connect_db.php';
require_once __DIR__ . '/../services/IdentifierTypePatterns.php';

/**
 * Class ValidationController
 *
 * Handles validation-related requests for the API.
 */
class ValidationController
{
    /**
     * @var mysqli The database connection object.
     */
    private $connection;

    /**
     * ValidationController constructor.
     *
     * Initializes the database connection.
     */
    public function __construct()
    {
        $this->connection = getConnection();
    }

    /**
     * Retrieves the regex pattern for a specified identifier type.
     *
     * @param array<mixed> $vars An associative array containing request parameters.
     *
     * @return void
     */
    public function getPattern(array $vars)
    {
        $type = $vars['type'] ?? null;
        if (!$type) {
            http_response_code(400);
            echo json_encode(['error' => 'No identifier type specified']);
            return;
        }

        $stmt = $this->connection->prepare('SELECT pattern FROM Identifier_Type WHERE name = ?');
        if (!$stmt) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to prepare statement: ' . $this->connection->error]);
            return;
        }

        $stmt->bind_param('s', $type);
        if (!$stmt->execute()) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to execute statement: ' . $stmt->error]);
            return;
        }
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            echo json_encode(['pattern' => IdentifierTypePatterns::validationPattern(['name' => $type, 'pattern' => $row['pattern']])]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'No pattern found for the specified identifier type']);
        }
        $stmt->close();
        exit();
    }

    /**
     * Retrieves all identifier types along with their patterns and descriptions.
     *
     * @return void
     */
    public function getIdentifierTypes()
    {
        $stmt = $this->connection->prepare('SELECT name, pattern, description FROM Identifier_Type');

        if (!$stmt) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to prepare statement: ' . $this->connection->error]);
            return;
        }

        if (!$stmt->execute()) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to execute statement: ' . $stmt->error]);
            return;
        }

        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $identifierTypes = [];
            while ($row = $result->fetch_assoc()) {
                $identifierTypes[] = [
                    'name' => $row['name'],
                    'pattern' => IdentifierTypePatterns::validationPattern($row),
                    'description' => $row['description']
                ];
            }
            echo json_encode(['identifierTypes' => $identifierTypes]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'No identifier types found']);
        }

        $stmt->close();
        exit();
    }

    /**
     * Retrieves all active identifier types, preferring ERNIE data with local DB fallback.
     *
     * When ERNIE is configured, returns identifier types from cache (or fresh ERNIE data).
     * DB sync only occurs when fresh data is fetched from ERNIE (cache miss),
     * not on every read request. Falls back to local database if ERNIE is unavailable.
     *
     * Each result contains:
     * - name        → the name of the identifier type
     * - pattern     → the associated validation pattern (regex)
     * - description → a description of the type
     * 
     * @return void
     */
    public function getActiveIdentifierTypes(): void
    {
        // A past Expires keeps mod_expires from appending max-age=86400.
        header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
        header('Cache-Control: no-store');
        try {
            require_once __DIR__ . '/../services/ErnieService.php';
            $ernieService = new \ErnieService();

            if ($ernieService->isConfigured(logResult: true)) {
                $ernieTypes = $ernieService->getIdentifierTypesWithCache(function (array $freshData): void {
                    require_once __DIR__ . '/VocabController.php';
                    $vocabController = new \VocabController();
                    $vocabController->syncIdentifierTypesToDb($freshData);
                });

                if (!empty($ernieTypes)) {
                    $identifierTypes = array_map(fn($t) => [
                        'name' => $t['name'],
                        'pattern' => IdentifierTypePatterns::validationPattern($t),
                        'description' => $t['description'] ?? '',
                    ], $ernieTypes);

                    http_response_code(200);
                    header('Content-Type: application/json');
                    echo json_encode(['identifierTypes' => $identifierTypes]);
                    return;
                }
            }

            // Fallback: Load from local database
            error_log("Identifier Types: Falling back to local database");
            $this->getActiveIdentifierTypesFromDb();

        } catch (Exception $e) {
            error_log("API Error in getActiveIdentifierTypes: " . $e->getMessage());
            // Fallback to local DB on any error
            error_log("Identifier Types: Falling back to local database due to error");
            $this->getActiveIdentifierTypesFromDb();
        }
    }

    /**
     * Fetches active identifier types directly from local database
     *
     * @return void Outputs JSON response directly
     */
    private function getActiveIdentifierTypesFromDb(): void
    {
        try {
            $connection = $this->connection;
            $sql = 'SELECT name, pattern, description FROM Identifier_Type WHERE isShown = 1 ORDER BY name ASC';
            $result = $connection->query($sql);
            if ($result === false) {
                throw new Exception("Database query failed: " . $connection->error);
            }
            $identifierTypes = [];
            while ($row = $result->fetch_assoc()) {
                $identifierTypes[] = [
                    'name' => $row['name'],
                    'pattern' => IdentifierTypePatterns::validationPattern($row),
                    'description' => $row['description'],
                ];
            }
            http_response_code(200);
            header('Content-Type: application/json');
            echo json_encode(['identifierTypes' => $identifierTypes]);
        } catch (Exception $e) {
            error_log("API Error in getActiveIdentifierTypesFromDb: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'An error occurred while retrieving identifier types']);
        }
    }

    /**
     * Retrieves all inactive identifier types (isShown = 0) 
     * from the Identifier_Type table and returns them as JSON.
     *
     * Each result contains:
     * - name        → the name of the identifier type
     * - pattern     → the associated validation pattern (regex)
     * - description → a description of the type
     * 
     * @return void
     */
    public function getInactiveIdentifierTypes(): void
    {
        try {
            $connection = $this->connection;
            $sql = 'SELECT name, pattern, description FROM Identifier_Type WHERE isShown = 0 ORDER BY name ASC';
            $result = $connection->query($sql);
            if ($result === false) {
                throw new Exception("Database query failed: " . $connection->error);
            }
            $identifierTypes = [];
            while ($row = $result->fetch_assoc()) {
                $identifierTypes[] = [
                    'name' => $row['name'],
                    'pattern' => IdentifierTypePatterns::validationPattern($row),
                    'description' => $row['description'],
                ];
            }
            http_response_code(200);
            header('Content-Type: application/json');
            echo json_encode(['identifierTypes' => $identifierTypes]);
        } catch (Exception $e) {
            error_log("API Error in getInactiveIdentifierTypes: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'An error occurred while retrieving identifier types']);
        }
    }
}
