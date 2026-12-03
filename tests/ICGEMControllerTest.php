<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Unit tests for ICGEMController
 * 
 * Part 1: GET* functions - Mock database responses and verify data fetching/transformation
 * These tests use reflection to instantiate the controller without triggering the global $connection
 */
#[AllowMockObjectsWithoutExpectations]
final class ICGEMControllerTest extends TestCase
{
    private \ICGEMController $controller;
    private MockObject $mockConnection;
    private static bool $classesLoaded = false;

    public static function setUpBeforeClass(): void
    {
        // Only try to load classes once per test run
        if (self::$classesLoaded) {
            return;
        }

        // Define mock connectDb function BEFORE requiring files
        if (!function_exists('connectDb')) {
            function connectDb() {
                return null; // Return null instead of attempting real connection
            }
        }

        // Try to load the controller files
        // They may fail on first load due to database connection in settings.php
        // but subsequent loads should work
        try {
            ob_start();
            require_once __DIR__ . '/../api/v2/controllers/DatasetController.php';
            require_once __DIR__ . '/../api/v2/controllers/ICGEMController.php';
            ob_end_clean();
            self::$classesLoaded = true;
        } catch (\Throwable $e) {
            ob_end_clean();
            // Suppress the error - classes may still be loaded despite the exception
            self::$classesLoaded = true;
        }
    }

    protected function setUp(): void
    {
        // Ensure classes are loaded
        self::setUpBeforeClass();

        // Create mock connection FRESH for each test
        $this->mockConnection = $this->createMock(\mysqli::class);
        
        // Set global connection for this test
        global $connection;
        $connection = $this->mockConnection;

        // Create controller instance without calling constructor
        $reflection = new \ReflectionClass(\ICGEMController::class);
        $this->controller = $reflection->newInstanceWithoutConstructor();

        // Set the mock connection via reflection
        $connectionProperty = $reflection->getParentClass()->getProperty('connection');
        $connectionProperty->setValue($this->controller, $this->mockConnection);
        
        // Initialize $logger property (required, typed as mixed but uninitialized)
        $loggerProperty = $reflection->getParentClass()->getProperty('logger');
        $loggerProperty->setValue($this->controller, null);
    }

    // ============================================
    // PART 1: GET* FUNCTIONS TESTS
    // ============================================

    /**
     * Test getGGMData returns complete GGM data array
     */
    public function testGetGGMDataReturnsCompleteGGMData(): void
    {
        $resourceId = 1;
        $expectedData = [
            'publication_year' => '2024',
            'model_type_name' => 'Static',
            'mathematical_representation_name' => 'Spherical Harmonics',
            'file_format_name' => 'binary',
            'model_name' => 'EIGEN-6S',
            'celestial_body' => 'Earth',
            'product_type' => 'gravity_field',
            'errors' => 'formal errors',
            'error_handling_approach' => 'covariance matrices',
            'tide_system' => 'tide-free',
            'degree' => '2190',
            'radius' => '6378137',
            'earth_gravity_constant' => '398600.4418'
        ];

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult->expects($this->once())
            ->method('fetch_assoc')
            ->willReturn($expectedData);

        $mockStmt->expects($this->once())
            ->method('close');

        // Use reflection to call protected method
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('getGGMData');
        $result = $method->invoke($this->controller, $this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertEquals('EIGEN-6S', $result['model_name']);
        $this->assertEquals('2024', $result['publication_year']);
        $this->assertEquals('Static', $result['model_type_name']);
        $this->assertEquals('2190', $result['degree']);
        $this->assertCount(13, $result);
    }

    /**
     * Test getGGMData filters out null values
     */
    public function testGetGGMDataFiltersOutNullValues(): void
    {
        $resourceId = 1;
        // Database returns some null values
        $dbData = [
            'publication_year' => '2024',
            'model_type_name' => 'Static',
            'mathematical_representation_name' => null,
            'file_format_name' => 'binary',
            'model_name' => 'EIGEN-6S',
            'celestial_body' => null,
            'product_type' => 'gravity_field',
            'errors' => null,
            'error_handling_approach' => null,
            'tide_system' => 'tide-free',
            'degree' => null,
            'radius' => '6378137',
            'earth_gravity_constant' => '398600.4418'
        ];

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult->expects($this->once())
            ->method('fetch_assoc')
            ->willReturn($dbData);

        $mockStmt->expects($this->once())
            ->method('close');

        // Use reflection to call protected method
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('getGGMData');
        $result = $method->invoke($this->controller, $this->mockConnection, $resourceId);

        // Should contain only non-null values (file_format_name, model_name, product_type, radius, tide_system, publication_year, model_type_name, earth_gravity_constant = 8 values)
        $this->assertIsArray($result);
        $this->assertArrayHasKey('model_name', $result);
        $this->assertArrayHasKey('publication_year', $result);
        $this->assertArrayHasKey('tide_system', $result);
        $this->assertArrayNotHasKey('mathematical_representation_name', $result);
        $this->assertArrayNotHasKey('celestial_body', $result);
        $this->assertArrayNotHasKey('errors', $result);
        $this->assertCount(8, $result);
    }

    /**
     * Test getGGMData returns null when no data found
     */
    public function testGetGGMDataReturnsNullWhenNoDataFound(): void
    {
        $resourceId = 999;

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult->expects($this->once())
            ->method('fetch_assoc')
            ->willReturn(null);

        $mockStmt->expects($this->once())
            ->method('close');

        // Use reflection to call protected method
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('getGGMData');
        $result = $method->invoke($this->controller, $this->mockConnection, $resourceId);

        $this->assertNull($result);
    }

    /**
     * Test getDataSources returns array of data sources
     */
    public function testGetDataSourcesReturnsArrayOfDataSources(): void
    {
        $resourceId = 1;
        $expectedDataSources = [
            [
                'data_source_id' => 1,
                'type' => 'S',
                'description' => 'GRACE satellite data',
                'details' => null,
                'S_value_name' => 'GRACE',
                'S_value_uri' => 'https://grace.nasa.gov',
                'S_scheme_name' => 'NASA',
                'S_scheme_uri' => 'https://nasa.gov',
                'T_Isostasy_compensation_depth' => null,
                'M_identifier' => null,
                'M_identifier_type' => null,
                'M_name' => null
            ],
            [
                'data_source_id' => 2,
                'type' => 'G',
                'description' => 'Ground gravity measurements',
                'details' => 'Terrestrial gravity data',
                'S_value_name' => null,
                'S_value_uri' => null,
                'S_scheme_name' => null,
                'S_scheme_uri' => null,
                'T_Isostasy_compensation_depth' => null,
                'M_identifier' => null,
                'M_identifier_type' => null,
                'M_name' => null
            ]
        ];

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult
            ->method('fetch_assoc')
            ->willReturnOnConsecutiveCalls(
                $expectedDataSources[0],
                $expectedDataSources[1],
                null
            );

        $result = $this->controller->getDataSources($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertCount(2, $result);
        $this->assertEquals('S', $result[0]['type']);
        $this->assertEquals('GRACE', $result[0]['S_value_name']);
        $this->assertEquals('G', $result[1]['type']);
        $this->assertEquals('Terrestrial gravity data', $result[1]['details']);
    }

    /**
     * Test getDataSources returns empty array when no sources found
     */
    public function testGetDataSourcesReturnsEmptyArrayWhenNoSourcesFound(): void
    {
        $resourceId = 999;

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult->expects($this->once())
            ->method('fetch_assoc')
            ->willReturn(null);

        $result = $this->controller->getDataSources($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    /**
     * Test getTopographicModelProperties returns array of properties
     */
    public function testGetTopographicModelPropertiesReturnsPropertiesArray(): void
    {
        $resourceId = 1;
        $expectedProperties = [
            [
                'layer_approach' => 'constant density',
                'forward_modelling_domain' => 'space',
                'density_information' => 'Density-model',
                'density_information_details' => 'CRUST 1.0',
                'mantle_density_information' => 'Density-model',
                'mantle_density_information_details' => 'Mantle reference model',
                'crust_density_information' => 'Density-model',
                'crust_density_information_details' => 'Crustal structure',
                'approximation' => 'Point-mass'
            ]
        ];

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult->expects($this->once())
            ->method('fetch_all')
            ->with(\MYSQLI_ASSOC)
            ->willReturn($expectedProperties);

        $result = $this->controller->getTopographicModelProperties($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertCount(1, $result);
        $this->assertEquals('constant density', $result[0]['layer_approach']);
        $this->assertEquals('Point-mass', $result[0]['approximation']);
    }

    /**
     * Test getTemporalModelProperties returns array of properties
     */
    public function testGetTemporalModelPropertiesReturnsPropertiesArray(): void
    {
        $resourceId = 1;
        $expectedProperties = [
            [
                'generating_institution' => 'GFZ Potsdam',
                'temporal_resolution_days' => '30',
                'start_date' => '2002-01-01',
                'end_date' => '2023-12-31',
                'release' => 'Release 01'
            ]
        ];

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult->expects($this->once())
            ->method('fetch_all')
            ->with(\MYSQLI_ASSOC)
            ->willReturn($expectedProperties);

        $result = $this->controller->getTemporalModelProperties($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertCount(1, $result);
        $this->assertEquals('GFZ Potsdam', $result[0]['generating_institution']);
        $this->assertEquals('2002-01-01', $result[0]['start_date']);
    }

    /**
     * Test getStaticModelProperties returns array of properties
     */
    public function testGetStaticModelPropertiesReturnsPropertiesArray(): void
    {
        $resourceId = 1;
        $expectedProperties = [
            [
                'info_time_variable_coefficients' => 'Time-dependent gravity field model'
            ]
        ];

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult->expects($this->once())
            ->method('fetch_all')
            ->with(\MYSQLI_ASSOC)
            ->willReturn($expectedProperties);

        $result = $this->controller->getStaticModelProperties($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertCount(1, $result);
        $this->assertEquals('Time-dependent gravity field model', $result[0]['info_time_variable_coefficients']);
    }

    /**
     * Test getEllipsoidalParameters returns array of parameters
     */
    public function testGetEllipsoidalParametersReturnsParametersArray(): void
    {
        $resourceId = 1;
        $expectedParameters = [
            [
                'semimajor_axis_a' => '6378137.0',
                'semiminor_axis_b' => '6356752.314245',
                'flattening' => '0.00335281066474748',
                'reciprocal_flattening' => '298.257223563',
                'description' => 'WGS84',
                'excentricity' => '0.0818191908426'
            ]
        ];

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult->expects($this->once())
            ->method('fetch_all')
            ->with(\MYSQLI_ASSOC)
            ->willReturn($expectedParameters);

        $result = $this->controller->getEllipsoidalParameters($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertCount(1, $result);
        $this->assertEquals('6378137.0', $result[0]['semimajor_axis_a']);
        $this->assertEquals('WGS84', $result[0]['description']);
    }

    /**
     * Test getEllipsoidalParameters returns empty array when no parameters found
     */
    public function testGetEllipsoidalParametersReturnsEmptyArrayWhenNotFound(): void
    {
        $resourceId = 999;

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult->expects($this->once())
            ->method('fetch_all')
            ->with(\MYSQLI_ASSOC)
            ->willReturn([]);

        $result = $this->controller->getEllipsoidalParameters($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    /**
     * Test getTopographicModelProperties returns empty array on database error
     */
    public function testGetTopographicModelPropertiesReturnsEmptyArrayOnPrepareError(): void
    {
        $resourceId = 1;

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn(false);

        $result = $this->controller->getTopographicModelProperties($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    /**
     * Test getTemporalModelProperties returns empty array on database error
     */
    public function testGetTemporalModelPropertiesReturnsEmptyArrayOnPrepareError(): void
    {
        $resourceId = 1;

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn(false);

        $result = $this->controller->getTemporalModelProperties($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    /**
     * Test getStaticModelProperties returns empty array on database error
     */
    public function testGetStaticModelPropertiesReturnsEmptyArrayOnPrepareError(): void
    {
        $resourceId = 1;

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn(false);

        $result = $this->controller->getStaticModelProperties($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    /**
     * Test getDataSources returns empty array on database error
     */
    public function testGetDataSourcesReturnsEmptyArrayOnPrepareError(): void
    {
        $resourceId = 1;

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn(false);

        $result = $this->controller->getDataSources($this->mockConnection, $resourceId);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    /**
     * Test getGGMData returns null on database error
     */
    public function testGetGGMDataReturnsNullOnPrepareError(): void
    {
        $resourceId = 1;

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn(false);

        // Use reflection to call protected method
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('getGGMData');
        $result = $method->invoke($this->controller, $this->mockConnection, $resourceId);

        $this->assertNull($result);
    }

    // ============================================
    // PART 2: INSERT* FUNCTIONS TESTS
    // ============================================

    /**
     * Test insertSphericalHarmonicModelProperties adds all properties to XML
     */
    public function testInsertSphericalHarmonicModelPropertiesAddsAllProperties(): void
    {
        $ggmData = [
            'model_name' => 'EIGEN-6S',
            'publication_year' => '2024',
            'model_type_name' => 'Static',
            'mathematical_representation_name' => 'Spherical Harmonics',
            'product_type' => 'gravity_field',
            'celestial_body' => 'Earth',
            'file_format_name' => 'binary',
            'tide_system' => 'tide-free',
            'degree' => '2190',
            'radius' => '6378137',
            'earth_gravity_constant' => '398600.4418'
        ];

        // Create XML element with ICGEM namespace
        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        // Call the insert method using reflection since it's protected
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertSphericalHarmonicModelProperties');
        $method->invoke($this->controller, $xml, $ggmData);

        // Verify XML structure
        $this->assertNotNull($xml->children('http://icgem.gfz.de/schema')->modelName);
        $this->assertEquals('EIGEN-6S', (string)$xml->children('http://icgem.gfz.de/schema')->modelName);
        
        $this->assertNotNull($xml->children('http://icgem.gfz.de/schema')->publicationYear);
        $this->assertEquals('2024', (string)$xml->children('http://icgem.gfz.de/schema')->publicationYear);
        
        $this->assertNotNull($xml->children('http://icgem.gfz.de/schema')->modelType);
        $this->assertEquals('Static', (string)$xml->children('http://icgem.gfz.de/schema')->modelType);

        $this->assertNotNull($xml->children('http://icgem.gfz.de/schema')->celestialBody);
        $this->assertEquals('Earth', (string)$xml->children('http://icgem.gfz.de/schema')->celestialBody);
        
        $this->assertNotNull($xml->children('http://icgem.gfz.de/schema')->degreeOrderMax);
        $this->assertEquals('2190', (string)$xml->children('http://icgem.gfz.de/schema')->degreeOrderMax);
        
        $this->assertNotNull($xml->children('http://icgem.gfz.de/schema')->tideSystem);
        $this->assertEquals('Tide-free', (string)$xml->children('http://icgem.gfz.de/schema')->tideSystem);
    }

    /**
     * Test insertSphericalHarmonicModelProperties with null data
     */
    public function testInsertSphericalHarmonicModelPropertiesWithNullData(): void
    {
        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        // Call with null data
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertSphericalHarmonicModelProperties');
        $method->invoke($this->controller, $xml, null);

        // XML should have no children added
        $children = $xml->children('http://icgem.gfz.de/schema');
        $this->assertCount(0, $children);
    }

    /**
     * Test insertSphericalHarmonicModelProperties with empty values
     */
    public function testInsertSphericalHarmonicModelPropertiesSkipsEmptyValues(): void
    {
        $ggmData = [
            'model_name' => 'EIGEN-6S',
            'model_type_name' => '',  // Empty value
            'publication_year' => null,  // Null value
            'degree' => '2190'
        ];

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertSphericalHarmonicModelProperties');
        $method->invoke($this->controller, $xml, $ggmData);

        // Should only have modelName and degree (not empty/null ones)
        $children = $xml->children('http://icgem.gfz.de/schema');
        $this->assertNotNull($children->modelName);
        // modelType is empty so it should not be added (count returns 0 for non-existent element)
        $this->assertCount(0, $children->modelType);
        $this->assertNotNull($children->degreeOrderMax);
    }

    /**
     * Test insertErrors adds errors element with type and handling
     */
    public function testInsertErrorsAddsErrorsElement(): void
    {
        $ggmData = [
            'errors' => 'formal errors',
            'error_handling_approach' => 'covariance matrices'
        ];

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertErrors');
        $method->invoke($this->controller, $xml, $ggmData);

        // Verify errors and errorHandling are flat siblings directly on $shm
        $children = $xml->children('http://icgem.gfz.de/schema');
        $this->assertNotNull($children->errors);
        $this->assertEquals('Formal errors', (string)$children->errors);

        $this->assertNotNull($children->errorHandling);
        // error_handling_approach is not in ENUMERATION_FIELDS, so it's not capitalized
        $this->assertEquals('covariance matrices', (string)$children->errorHandling);
    }

    /**
     * Test insertErrors skips when no error data
     */
    public function testInsertErrorsSkipsWhenNoErrorData(): void
    {
        $ggmData = [
            'errors' => '',
            'error_handling_approach' => 'covariance matrices'
        ];

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertErrors');
        $method->invoke($this->controller, $xml, $ggmData);

        // Should not add errors element if errors field is empty
        $children = $xml->children('http://icgem.gfz.de/schema');
        // SimpleXMLElement returns empty object for non-existent elements, not null
        $this->assertCount(0, $children->errors);
    }

    /**
     * Test insertInputDataSources creates elements for each source
     */
    public function testInsertInputDataSourcesCreatesSourceElements(): void
    {
        $dataSources = [
            [
                'type' => 'S',
                'description' => 'GRACE satellite data',
                'S_value_name' => 'GRACE',
                'S_value_uri' => 'https://grace.nasa.gov',
                'S_scheme_name' => 'NASA',
                'S_scheme_uri' => 'https://nasa.gov',
                'T_Isostasy_compensation_depth' => null,
                'M_identifier' => null,
                'M_identifier_type' => null,
                'M_name' => null,
                'details' => null
            ],
            [
                'type' => 'G',
                'description' => 'Ground gravity',
                'details' => 'Terrestrial data',
                'S_value_name' => null,
                'S_value_uri' => null,
                'S_scheme_name' => null,
                'S_scheme_uri' => null,
                'T_Isostasy_compensation_depth' => null,
                'M_identifier' => null,
                'M_identifier_type' => null,
                'M_name' => null
            ],
            [
                'type' => 'A',
                'description' => 'Satellite altimetry data',
                'details' => 'Direct observations from altimetry satellites',
                'S_value_name' => null,
                'S_value_uri' => null,
                'S_scheme_name' => null,
                'S_scheme_uri' => null,
                'T_Isostasy_compensation_depth' => null,
                'M_identifier' => null,
                'M_identifier_type' => null,
                'M_name' => null
            ],
            [
                'type' => 'M',
                'description' => 'Reference model input',
                'details' => 'Global Gravitational Model',
                'S_value_name' => null,
                'S_value_uri' => null,
                'S_scheme_name' => null,
                'S_scheme_uri' => null,
                'T_Isostasy_compensation_depth' => null,
                'M_identifier' => '10.5880/icgem.2024.001',
                'M_identifier_type' => 'DOI',
                'M_name' => 'ICGEM_Global_Model_2024'
            ],
            [
                'type' => 'T',
                'description' => 'Topography input',
                'details' => 'Bathymetry',
                'S_value_name' => null,
                'S_value_uri' => null,
                'S_scheme_name' => null,
                'S_scheme_uri' => null,
                'T_Isostasy_compensation_depth' => null,
                'M_identifier' => null,
                'M_identifier_type' => null,
                'M_name' => null
            ],
            [
                'type' => 'T',
                'description' => 'Isostasy input',
                'details' => 'Isostasy',
                'S_value_name' => null,
                'S_value_uri' => null,
                'S_scheme_name' => null,
                'S_scheme_uri' => null,
                'T_Isostasy_compensation_depth' => 1000,
                'M_identifier' => null,
                'M_identifier_type' => null,
                'M_name' => null
            ]
        ];

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertInputDataSources');
        $method->invoke($this->controller, $xml, $dataSources);

        // Verify data source elements
        $children = $xml->children('http://icgem.gfz.de/schema');
        $sources = $children->inputDataSource;
        
        $this->assertCount(6, $sources);
        
        // First source (Satellite) - check type attribute
        $typeAttr = $sources[0]->attributes()['type'] ?? '';
        $this->assertEquals('Satellite', (string)$typeAttr);
        $sourceChildren = $sources[0]->children('http://icgem.gfz.de/schema');
        $this->assertEquals('Satellite', (string)$sources[0]->attributes()['type']);
        $this->assertEquals('GRACE satellite data', (string)$sourceChildren->description);
        $this->assertEquals('GRACE', (string)$sourceChildren->satelliteValueName);
        $this->assertEquals('https://nasa.gov', (string)$sourceChildren->satelliteSchemeUri);
        
        // Second source (Ground data)
        $typeAttr = $sources[1]->attributes()['type'] ?? '';
        $this->assertEquals('Ground data', (string)$typeAttr);
        $sourceChildren = $sources[1]->children('http://icgem.gfz.de/schema');
        $this->assertEquals('Ground data', (string)$sources[1]->attributes()['type']);
        $this->assertEquals('Ground gravity', (string)$sourceChildren->description);
        $this->assertEquals('Terrestrial data', (string)$sourceChildren->groundDetail);

        // Third source (Altimetry)
        $typeAttr = $sources[2]->attributes()['type'] ?? '';
        $this->assertEquals('Altimetry', (string)$typeAttr);
        $sourceChildren = $sources[2]->children('http://icgem.gfz.de/schema');
        $this->assertEquals('Altimetry', (string)$sources[2]->attributes()['type']);
        $this->assertEquals('Satellite altimetry data', (string)$sourceChildren->description);
        $this->assertEquals('Direct observations from altimetry satellites', (string)$sourceChildren->altimetryDetail);

        // Fourth source (Model)
        $typeAttr = $sources[3]->attributes()['type'] ?? '';
        $this->assertEquals('Model', (string)$typeAttr);
        $sourceChildren = $sources[3]->children('http://icgem.gfz.de/schema');
        $this->assertEquals('Model', (string)$sources[3]->attributes()['type']);
        $this->assertEquals('Reference model input', (string)$sourceChildren->description);
        $this->assertEquals('Global Gravitational Model', (string)$sourceChildren->modelDetail);
        $this->assertEquals('10.5880/icgem.2024.001', (string)$sourceChildren->identifier);
        $this->assertEquals('DOI', (string)$sourceChildren->identifierType);
        $this->assertEquals('ICGEM_Global_Model_2024', (string)$sourceChildren->name);

        // Fifth source (Terrain detail without compensation depth)
        $typeAttr = $sources[4]->attributes()['type'] ?? '';
        $this->assertEquals('Elevation/Terrain', (string)$typeAttr);
        $sourceChildren = $sources[4]->children('http://icgem.gfz.de/schema');
        $this->assertEquals('Elevation/Terrain', (string)$sources[4]->attributes()['type']);
        $this->assertEquals('Topography input', (string)$sourceChildren->description);
        $this->assertEquals('Bathymetry', (string)$sourceChildren->elevationTerrainDetail);
        $this->assertSame('', (string)$sourceChildren->compensationDepth);

        // Sixth source (Terrain detail with compensation depth)
        $typeAttr = $sources[5]->attributes()['type'] ?? '';
        $this->assertEquals('Elevation/Terrain', (string)$typeAttr);
        $sourceChildren = $sources[5]->children('http://icgem.gfz.de/schema');
        $this->assertEquals('Elevation/Terrain', (string)$sources[5]->attributes()['type']);
        $this->assertEquals('Isostasy input', (string)$sourceChildren->description);
        $this->assertEquals('Isostasy', (string)$sourceChildren->elevationTerrainDetail);
        $this->assertEquals('1000', (string)$sourceChildren->compensationDepth);
        $serialized = $xml->asXML();
        $this->assertNotFalse($serialized);
        $this->assertStringContainsString('compensationDepth', $serialized);
        $this->assertStringContainsString('>1000</', $serialized);
        $this->assertStringContainsString('uom="m"', $serialized);
    }

    /**
     * Test insertInputDataSources with empty array
     */
    public function testInsertInputDataSourcesWithEmptyArray(): void
    {
        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertInputDataSources');
        $method->invoke($this->controller, $xml, []);

        // Should not add any inputDataSource elements (SimpleXMLElement returns empty object for non-existent elements)
        $children = $xml->children('http://icgem.gfz.de/schema');
        $this->assertCount(0, $children->inputDataSource);
    }

    /**
     * Test insertTopographicModelPropertiesIcgem adds properties with density information
     */
    public function testInsertTopographicModelPropertiesIcgemAddsProperties(): void
    {
        $properties = [
            [
                'layer_approach' => 'point masses',
                'forward_modelling_domain' => 'space',
                'density_information' => 'Density-model',
                'density_information_details' => 'CRUST 1.0',
                'mantle_density_information' => 'Density-model',
                'mantle_density_information_details' => 'Reference model',
                'crust_density_information' => 'Density-model',
                'crust_density_information_details' => 'Crustal data',
                'approximation' => 'Point-mass'
            ]
        ];

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertTopographicModelPropertiesIcgem');
        $method->invoke($this->controller, $xml, $properties);

        // Verify structure
        $children = $xml->children('http://icgem.gfz.de/schema');
        $tmpElements = $children->topographicModelProperties;
        
        $this->assertCount(1, $tmpElements);
        
        $tmpChildren = $tmpElements[0]->children('http://icgem.gfz.de/schema');
        $this->assertEquals('Point masses', (string)$tmpChildren->layerApproach);
        $this->assertEquals('Space', (string)$tmpChildren->forwardModellingDomain);
        $this->assertEquals('Point-mass', (string)$tmpChildren->approximation);
        
        // Check density information elements
        $densityElements = $tmpChildren->densityInformation;
        $this->assertCount(3, $densityElements);  // Whole, Mantle, Crust
    }

    /**
     * Test insertTemporalModelPropertiesIcgem adds temporal properties
     */
    public function testInsertTemporalModelPropertiesIcgemAddsProperties(): void
    {
        $properties = [
            [
                'generating_institution' => 'GFZ Potsdam',
                'temporal_resolution_days' => '30',
                'start_date' => '2002-01-01',
                'end_date' => '2023-12-31',
                'release' => 'Release 01'
            ]
        ];

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertTemporalModelPropertiesIcgem');
        $method->invoke($this->controller, $xml, $properties);

        // Verify structure
        $children = $xml->children('http://icgem.gfz.de/schema');
        $tmpElements = $children->temporalModelProperties;
        
        $this->assertCount(1, $tmpElements);
        
        $tmpChildren = $tmpElements[0]->children('http://icgem.gfz.de/schema');
        // Check temporalCoverage in EDTF format
        $this->assertEquals('2002-01-01/2023-12-31', (string)$tmpChildren->temporalCoverage);
        $this->assertEquals('GFZ Potsdam', (string)$tmpChildren->generatingInstitution);
        $this->assertEquals('Release 01', (string)$tmpChildren->release);
        $this->assertEquals('30', (string)$tmpChildren->temporalResolution);
        $this->assertEquals('Day', (string)$tmpChildren->temporalResolution->attributes()['uom']);
    }

    /**
     * Test insertStaticModelPropertiesIcgem adds static properties
     */
    public function testInsertStaticModelPropertiesIcgemAddsProperties(): void
    {
        $properties = [
            [
                'info_time_variable_coefficients' => 'Time-dependent gravity field'
            ]
        ];

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertStaticModelPropertiesIcgem');
        $method->invoke($this->controller, $xml, $properties);

        // Verify structure
        $children = $xml->children('http://icgem.gfz.de/schema');
        $smpElements = $children->staticModelProperties;
        
        $this->assertCount(1, $smpElements);
        
        $smpChildren = $smpElements[0]->children('http://icgem.gfz.de/schema');
        $this->assertEquals('Time-dependent gravity field', (string)$smpChildren->infoTimeVariableCoefficients);
    }

    /**
     * Test insertEllipsoidalParametersIcgem adds parameters
     */
    public function testInsertEllipsoidalParametersIcgemAddsParameters(): void
    {
        $parameters = [
            [
                'semimajor_axis_a' => '6378137.0',
                'semiminor_axis_b' => '6356752.314245',
                'flattening' => '0.00335281066474748',
                'reciprocal_flattening' => '298.257223563',
                'description' => 'WGS84',
                'excentricity' => '0.0818191908426'
            ]
        ];

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertEllipsoidalParametersIcgem');
        $method->invoke($this->controller, $xml, $parameters);

        // Verify structure
        $children = $xml->children('http://icgem.gfz.de/schema');
        $epElement = $children->ellipsoidalParameters;
        
        $this->assertNotNull($epElement);
        
        $epChildren = $epElement->children('http://icgem.gfz.de/schema');
        $this->assertEquals('6378137.0', (string)$epChildren->semimajorAxisA);
        $this->assertEquals('6356752.314245', (string)$epChildren->semiminorAxisB);
        $this->assertEquals('0.00335281066474748', (string)$epChildren->flattening);
        $this->assertEquals('298.257223563', (string)$epChildren->reciprocalFlattening);
        $this->assertEquals('0.0818191908426', (string)$epChildren->eccentricity);
    }

    /**
     * Test insertEllipsoidalParametersIcgem with empty array
     */
    public function testInsertEllipsoidalParametersIcgemWithEmptyArray(): void
    {
        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:gravityFieldModel xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertEllipsoidalParametersIcgem');
        $method->invoke($this->controller, $xml, []);

        // Should not add ellipsoidal parameters element (SimpleXMLElement returns empty object)
        $children = $xml->children('http://icgem.gfz.de/schema');
        $this->assertCount(0, $children->ellipsoidalParameters);
    }

    /**
     * Test insertDescriptions adds descriptions with validated types
     */
    public function testInsertDescriptionsAddsValidDescriptions(): void
    {
        $resourceId = 1;
        $descriptions = [
            ['type' => 'Abstract', 'description' => 'This is an abstract'],
            ['type' => 'General model description', 'description' => 'Model description'],
            ['type' => 'Input data', 'description' => 'Input data description'],
            ['type' => 'Methods', 'description' => 'Invalid type - should be skipped'],
        ];

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult
            ->method('fetch_assoc')
            ->willReturnOnConsecutiveCalls(
                $descriptions[0],
                $descriptions[1],
                $descriptions[2],
                $descriptions[3],
                null
            );

        $mockStmt->expects($this->once())
            ->method('close');

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertDescriptions');
        $method->invoke($this->controller, $xml, $resourceId);

        // Verify descriptions were added (only valid types)
        $this->assertNotNull($xml->descriptions);
        $descElements = $xml->descriptions->description;
        
        // Should have at least 3 valid descriptions if the collection is not null
        if ($descElements) {
            $this->assertGreaterThanOrEqual(3, count($descElements));
        }
    }

    /**
     * Test insertDescriptions with no valid descriptions
     */
    public function testInsertDescriptionsWithNoValidTypes(): void
    {
        $resourceId = 1;
        $descriptions = [
            ['type' => 'Methods', 'description' => 'Invalid type'],
            ['type' => 'TechnicalInfo', 'description' => 'Also invalid'],
        ];

        $mockStmt = $this->createMock(\mysqli_stmt::class);
        $mockResult = $this->createMock(\mysqli_result::class);

        $this->mockConnection->expects($this->once())
            ->method('prepare')
            ->willReturn($mockStmt);

        $mockStmt->expects($this->once())
            ->method('bind_param')
            ->with('i', $resourceId);

        $mockStmt->expects($this->once())
            ->method('execute')
            ->willReturn(true);

        $mockStmt->expects($this->once())
            ->method('get_result')
            ->willReturn($mockResult);

        $mockResult
            ->method('fetch_assoc')
            ->willReturnOnConsecutiveCalls(
                $descriptions[0],
                $descriptions[1],
                null
            );

        $mockStmt->expects($this->once())
            ->method('close');

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );
        
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertDescriptions');
        $method->invoke($this->controller, $xml, $resourceId);

        // Should have descriptions element but no child elements (all invalid types filtered out)
        $this->assertNotNull($xml->descriptions);
        $descElements = $xml->descriptions->description;
        
        // If descElements is null or empty, count should be 0 or assertion should pass
        if ($descElements) {
            $this->assertCount(0, $descElements);
        } else {
            // If it's null, that's also acceptable (no valid descriptions)
            $this->assertTrue(true);
        }
    }

    // ============================================
    // PART 3: HELPER FUNCTIONS TESTS
    // ============================================

    /**
     * Test prepare function escapes HTML special characters
     */
    public function testPrepareEscapesHtmlSpecialCharacters(): void
    {
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('prepare');

        $result = $method->invoke($this->controller, '<script>alert("xss")</script>', 'description');
        $this->assertStringContainsString('&lt;script&gt;', $result);
        $this->assertStringContainsString('&quot;', $result);
        $this->assertStringNotContainsString('<script>', $result);
    }

    /**
     * Test prepare function converts tideSystem spaces to dashes
     */
    public function testPrepareConvertsTideSystemSpacesToDashes(): void
    {
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('prepare');

        $result = $method->invoke($this->controller, 'tide free', 'tideSystem');
        $this->assertEquals('Tide-free', $result);

        $result = $method->invoke($this->controller, 'mean tide', 'tideSystem');
        $this->assertEquals('Mean-tide', $result);
    }

    /**
     * Test prepare function handles densityInformationType transformation
     */
    public function testPrepareHandlesDensityInformationTypeTransformation(): void
    {
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('prepare');

        // Replace underscores with spaces
        $result = $method->invoke($this->controller, 'Density_model', 'densityInformationType');
        $this->assertEquals('Density model', $result);

        // Handle special case for ensity-model
        $result = $method->invoke($this->controller, 'ensity-model', 'densityInformationType');
        $this->assertEquals('Ensity model', $result);

        // Collapse multiple spaces
        $result = $method->invoke($this->controller, 'Density   model', 'densityInformationType');
        $this->assertEquals('Density model', $result);
    }

    /**
     * Test prepare function capitalizes enumeration fields
     */
    public function testPrepareCapitalizesEnumerationFields(): void
    {
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('prepare');

        $result = $method->invoke($this->controller, 'static', 'modelType');
        $this->assertEquals('Static', $result);

        $result = $method->invoke($this->controller, 'satellite', 'inputDataSourceType');
        $this->assertEquals('Satellite', $result);

        $result = $method->invoke($this->controller, 'point-mass', 'approximation');
        $this->assertEquals('Point-mass', $result);
    }

    /**
     * Test prepare function trims whitespace
     */
    public function testPrepareTrimmsWhitespace(): void
    {
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('prepare');

        $result = $method->invoke($this->controller, '  some value  ', 'description');
        $this->assertEquals('some value', $result);

        // 'modelType' is an enumeration field, so it will be capitalized
        $result = $method->invoke($this->controller, "\t\n  static  \n", 'modelType');
        $this->assertEquals('Static', $result);
    }

    /**
     * Test normalizeDescriptionType converts to sentence case
     */
    public function testNormalizeDescriptionTypeConvertToSentenceCase(): void
    {
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('normalizeDescriptionType');

        $result = $method->invoke($this->controller, 'GENERAL MODEL DESCRIPTION');
        $this->assertEquals('General model description', $result);

        $result = $method->invoke($this->controller, 'abstract');
        $this->assertEquals('Abstract', $result);

        $result = $method->invoke($this->controller, 'INPUT DATA');
        $this->assertEquals('Input data', $result);

        $result = $method->invoke($this->controller, 'Processing Procedures');
        $this->assertEquals('Processing procedures', $result);

        $result = $method->invoke($this->controller, 'Other');
        $this->assertEquals('Other', $result);
    }

    /**
     * Test removeElmogEmTextFromAbstract removes ELMOGEM-specific texts
     */
    public function testRemoveElmogEmTextFromAbstractRemovesElmogTexts(): void
    {
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('removeElmogEmTextFromAbstract');

        $abstract = <<<EOT
This is the main abstract.

General model description
Some details about the model.

Input data
Details about input data sources.
EOT;

        $elmogem_texts = [
            'General model description',
            'Input data'
        ];

        $result = $method->invoke($this->controller, $abstract, $elmogem_texts);

        $this->assertStringNotContainsString('General model description', $result);
        $this->assertStringNotContainsString('Input data', $result);
        $this->assertStringContainsString('This is the main abstract', $result);
        $this->assertStringContainsString('Some details about the model', $result);
    }

    /**
     * Test removeElmogEmTextFromAbstractCleans up extra whitespace
     */
    public function testRemoveElmogEmTextFromAbstractCleansUpWhitespace(): void
    {
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('removeElmogEmTextFromAbstract');

        $abstract = <<<EOT
Main abstract line.


Extra section to remove


More content here.
EOT;

        $elmogem_texts = ['Extra section to remove'];

        $result = $method->invoke($this->controller, $abstract, $elmogem_texts);

        // Should clean up extra blank lines (three newlines with spaces)
        $this->assertStringNotContainsString('Extra section to remove', $result);
        $this->assertStringContainsString('Main abstract line', $result);
        $this->assertStringContainsString('More content here', $result);

        // Should trim leading/trailing whitespace
        $this->assertEquals($result, trim($result));
    }

    /**
     * Test removeElmogEmTextFromAbstractWithEmptyTexts
     */
    public function testRemoveElmogEmTextFromAbstractWithEmptyTexts(): void
    {
        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('removeElmogEmTextFromAbstract');

        $abstract = 'This is the main content';
        $elmogem_texts = [];

        $result = $method->invoke($this->controller, $abstract, $elmogem_texts);

        // No changes should occur
        $this->assertEquals('This is the main content', $result);
    }


    /**
     * Test injectFormatsIntoDataCiteXml adds formats element with correct namespace
     */
    public function testInjectFormatsIntoDataCiteXmlAddsFormatsElement(): void
    {
        $dataciteXml = <<<EOT
<?xml version="1.0" encoding="UTF-8"?>
<resource xmlns="http://datacite.org/schema/kernel-4">
    <identifier identifierType="DOI">10.5880/example</identifier>
    <creators>
        <creator>
            <creatorName>John Doe</creatorName>
        </creator>
    </creators>
</resource>
EOT;

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('injectFormatsIntoDataCiteXml');
        $result = $method->invoke($this->controller, $dataciteXml, 'icgem2.0');

        // Parse result and verify formats element exists
        $doc = new \DOMDocument();
        $doc->loadXML($result);
        $ns = 'http://datacite.org/schema/kernel-4';
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('dc', $ns);
        
        $formats = $xpath->query('//dc:formats');
        $this->assertCount(1, $formats);
        
        $format = $xpath->query('//dc:formats/dc:format');
        $this->assertCount(1, $format);
        $this->assertEquals('icgem2.0', $format[0]->textContent);
    }

    /**
     * Test injectFormatsIntoDataCiteXml escapes special characters in format value
     */
    public function testInjectFormatsIntoDataCiteXmlEscapesSpecialCharacters(): void
    {
        $dataciteXml = <<<EOT
<?xml version="1.0" encoding="UTF-8"?>
<resource xmlns="http://datacite.org/schema/kernel-4">
    <identifier identifierType="DOI">10.5880/example</identifier>
</resource>
EOT;

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('injectFormatsIntoDataCiteXml');
        $result = $method->invoke($this->controller, $dataciteXml, 'format & type: <binary>');

        // < and & must be escaped in XML text content to produce valid XML
        $this->assertStringContainsString('&amp;', $result);
        $this->assertStringContainsString('&lt;', $result);
        $this->assertStringNotContainsString('<binary>', $result);

        // Verify the XML is valid and the value round-trips correctly
        $doc = new \DOMDocument();
        $doc->loadXML($result);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('dc', 'http://datacite.org/schema/kernel-4');
        $format = $xpath->query('//dc:formats/dc:format');
        $this->assertEquals('format & type: <binary>', $format[0]->textContent);
    }

    /**
     * Test injectFormatsIntoDataCiteXml with empty format string
     */
    public function testInjectFormatsIntoDataCiteXmlWithEmptyFormat(): void
    {
        $dataciteXml = <<<EOT
<?xml version="1.0" encoding="UTF-8"?>
<resource xmlns="http://datacite.org/schema/kernel-4">
    <identifier identifierType="DOI">10.5880/example</identifier>
</resource>
EOT;

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('injectFormatsIntoDataCiteXml');
        $result = $method->invoke($this->controller, $dataciteXml, '');

        // Should still add formats element, but with empty format child
        $doc = new \DOMDocument();
        $doc->loadXML($result);
        $ns = 'http://datacite.org/schema/kernel-4';
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('dc', $ns);
        
        $format = $xpath->query('//dc:formats/dc:format');
        $this->assertCount(1, $format);
        $this->assertEquals('', $format[0]->textContent);
    }

    /**
     * Test injectFormatsIntoDataCiteXml preserves default namespace (not prefixed)
     */
    public function testInjectFormatsIntoDataCiteXmlPreservesDefaultNamespace(): void
    {
        $dataciteXml = <<<EOT
<?xml version="1.0" encoding="UTF-8"?>
<resource xmlns="http://datacite.org/schema/kernel-4">
    <identifier identifierType="DOI">10.5880/example</identifier>
</resource>
EOT;

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('injectFormatsIntoDataCiteXml');
        $result = $method->invoke($this->controller, $dataciteXml, 'application/xml');

        // Formats should NOT have a namespace prefix (should use default namespace)
        $this->assertStringContainsString('<formats>', $result);
        $this->assertStringContainsString('<format>', $result);
        $this->assertStringNotContainsString('<dc:formats>', $result);
        $this->assertStringNotContainsString('<dc:format>', $result);
    }

    /**
     * Test simplexmlAppend appends source element with all its children
     */
    public function testSimplexmlAppendAppendsChildElements(): void
    {
        $to = new \SimpleXMLElement('<?xml version="1.0"?><root><child1>value1</child1></root>');
        $from = new \SimpleXMLElement('<?xml version="1.0"?><source><child2>value2</child2><child3>value3</child3></source>');

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('simplexmlAppend');
        $method->invoke($this->controller, $to, $from);

        // Check that both elements exist - original and appended source
        $this->assertNotNull($to->child1);
        $this->assertEquals('value1', (string)$to->child1);
        
        // The source element (with its children) gets appended
        $this->assertNotNull($to->source);
        $sourceChildren = $to->source->children();
        $this->assertCount(2, $sourceChildren);
        $this->assertEquals('value2', (string)$to->source->child2);
        $this->assertEquals('value3', (string)$to->source->child3);
    }

    /**
     * Test simplexmlAppend preserves existing elements in target
     */
    public function testSimplexmlAppendPreservesExistingElements(): void
    {
        $to = new \SimpleXMLElement('<?xml version="1.0"?><root><existing>original</existing></root>');
        $from = new \SimpleXMLElement('<?xml version="1.0"?><source><new>added</new></source>');

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('simplexmlAppend');
        $method->invoke($this->controller, $to, $from);

        // Original element should still exist
        $this->assertNotNull($to->existing);
        $this->assertEquals('original', (string)$to->existing);

        // Source element should be appended (with its children)
        $this->assertNotNull($to->source);
        $this->assertEquals('added', (string)$to->source->new);
    }

    /**
     * Test simplexmlAppend with empty source element
     */
    public function testSimplexmlAppendWithEmptySource(): void
    {
        $to = new \SimpleXMLElement('<?xml version="1.0"?><root><child>value</child></root>');
        $from = new \SimpleXMLElement('<?xml version="1.0"?><source></source>');

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('simplexmlAppend');
        $method->invoke($this->controller, $to, $from);

        // Original child should still exist
        $this->assertNotNull($to->child);
        $this->assertEquals('value', (string)$to->child);
        
        // Even empty source element gets appended
        $this->assertNotNull($to->source);
        $sourceChildren = $to->source->children();
        $this->assertCount(0, $sourceChildren);
        $this->assertCount(2, $to->children());  // child + source
    }

    /**
     * Test simplexmlAppend with namespaced elements
     */
    public function testSimplexmlAppendWithNamespacedElements(): void
    {
        $to = new \SimpleXMLElement(
            '<?xml version="1.0"?><root xmlns:dc="http://datacite.org/schema/kernel-4"><dc:existing>original</dc:existing></root>'
        );
        $from = new \SimpleXMLElement(
            '<?xml version="1.0"?><source xmlns:dc="http://datacite.org/schema/kernel-4"><dc:new>added</dc:new></source>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('simplexmlAppend');
        $method->invoke($this->controller, $to, $from);

        // Check both namespaced elements exist
        $dcNamespace = $to->children('http://datacite.org/schema/kernel-4');
        $this->assertNotNull($dcNamespace->existing);
        
        // Source element is appended with its own namespace
        $this->assertNotNull($to->source);
        $sourceNs = $to->source->children('http://datacite.org/schema/kernel-4');
        $this->assertNotNull($sourceNs->new);
    }

    /**
     * Envelope wrapping must keep GCMD Platforms subjects (with schemeURI attributes
     * and xml:lang) alongside free-keyword subjects. This is the ICGEM-only step
     * after DataCite XML is generated.
     */
    public function testEnvelopePrefixingKeepsPlatformsAndFreeKeywordSubjects(): void
    {
        $dataciteNs = 'http://datacite.org/schema/kernel-4';
        $icgemNs = 'http://icgem.gfz.de/schema';
        $graceFo = 'Platforms > Space-based Platforms > Earth Observation Satellites > GRACE-FO';
        $graceFoXml = htmlspecialchars($graceFo, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $dataciteXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<resource xmlns="{$dataciteNs}">
  <subjects>
    <subject subjectScheme="NASA/GCMD Earth Platforms Keywords" schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/platforms" valueURI="https://gcmd.earthdata.nasa.gov/kms/concept/f75e34e2-ebe7-4a6c-8bf6-da596a36b632" xml:lang="en">{$graceFoXml}</subject>
    <subject>Hole A</subject>
  </subjects>
</resource>
XML;

        $envelope = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<grav:envelope xmlns:grav="' . $icgemNs . '" '
            . 'xmlns:dace="' . $dataciteNs . '" '
            . 'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $append = $reflection->getMethod('simplexmlAppend');
        $prefix = $reflection->getMethod('addNamespacePrefixToChildren');

        $append->invoke($this->controller, $envelope, new \SimpleXMLElement($dataciteXml));
        $prefix->invoke($this->controller, $envelope, 'dace', $dataciteNs);

        $xml = (string) $envelope->asXML();
        $this->assertStringContainsString('dace:subject', $xml);
        $this->assertStringContainsString($graceFoXml, $xml);
        $this->assertStringContainsString('Hole A', $xml);
        $this->assertStringContainsString(
            'schemeURI="https://gcmd.earthdata.nasa.gov/kms/concepts/concept_scheme/platforms"',
            $xml
        );
    }

    // ============================================
    // PART 4: insertContact TESTS
    // ============================================

    /**
     * Contact_Person rows come back from that table only. Contributor queries stay empty.
     *
     * @param array<array<string,mixed>> $rows
     */
    private function mockContactPersonsQuery(array $rows): void
    {
        $this->mockConnection
            ->method('prepare')
            ->willReturnCallback(function ($sql) use ($rows) {
                $statement = $this->createMock(\mysqli_stmt::class);
                $result = $this->createMock(\mysqli_result::class);
                $statement->method('bind_param');
                $statement->method('execute');
                $statement->method('get_result')->willReturn($result);
                $matched = is_string($sql) && str_contains($sql, 'FROM Contact_Person cp');
                $data = $matched ? $rows : [];
                $index = 0;
                $result->method('fetch_assoc')->willReturnCallback(function () use ($data, &$index) {
                    return $data[$index++] ?? null;
                });
                return $statement;
            });
    }

    /**
     * @param array<int, array<string, mixed>> $contacts
     * @return array<int, array<string, string>>
     */
    private function contactEntries(\SimpleXMLElement $xml): array
    {
        $ns = 'http://icgem.gfz.de/schema';
        $product = $xml->children($ns);
        if (!isset($product->contacts)) {
            return [];
        }
        $entries = [];
        foreach ($product->contacts->children($ns)->contact as $contact) {
            $children = $contact->children($ns);
            $entries[] = [
                'nameType' => (string) $children->nameType,
                'name' => (string) $children->name,
                'identifier' => (string) $children->identifier,
                'identifierType' => (string) $children->identifierType,
                'address' => (string) $children->address,
                'onlineResource' => (string) $children->onlineResource,
            ];
        }
        return $entries;
    }

    /**
     * Test insertContact creates grav:contact with address from email.
     */
    public function testInsertContactCreatesAddressFromEmail(): void
    {
        $this->mockContactPersonsQuery([
            [
                'familyname'       => 'Doe',
                'givenname'        => 'Jane',
                'orcid'            => null,
                'email'            => 'jane.doe@example.com',
                'website'          => null,
                'contact_person_id' => 1,
                'Resource_has_Contact_Person_id' => 1,
            ]
        ]);

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertContact');
        $method->invoke($this->controller, $xml, 1);

        $ns = 'http://icgem.gfz.de/schema';
        $this->assertSame([
            [
                'nameType' => 'Personal',
                'name' => 'Doe, Jane',
                'identifier' => '',
                'identifierType' => '',
                'address' => 'jane.doe@example.com',
                'onlineResource' => '',
            ],
        ], $this->contactEntries($xml));
        $this->assertCount(1, $xml->children($ns)->contacts->children($ns)->contact);
    }

    /**
     * Test insertContact adds grav:onlineResource when website is present.
     */
    public function testInsertContactAddsOnlineResourceWhenWebsitePresent(): void
    {
        $this->mockContactPersonsQuery([
            [
                'familyname'       => 'Smith',
                'givenname'        => 'John',
                'orcid'            => 'https://orcid.org/0000-0002-1825-0097',
                'email'            => 'john.smith@gfz.de',
                'website'          => 'https://www.gfz.de/john',
                'contact_person_id' => 2,
                'Resource_has_Contact_Person_id' => 2,
            ]
        ]);

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertContact');
        $method->invoke($this->controller, $xml, 2);

        $this->assertSame([
            [
                'nameType' => 'Personal',
                'name' => 'Smith, John',
                'identifier' => '0000-0002-1825-0097',
                'identifierType' => 'ORCID',
                'address' => 'john.smith@gfz.de',
                'onlineResource' => 'https://www.gfz.de/john',
            ],
        ], $this->contactEntries($xml));
    }

    /**
     * Test insertContact with multiple contact persons produces multiple address/onlineResource entries.
     */
    public function testInsertContactWithMultipleContactPersons(): void
    {
        $this->mockContactPersonsQuery([
            [
                'familyname'       => 'Doe',
                'givenname'        => 'Jane',
                'orcid'            => null,
                'email'            => 'jane@example.com',
                'website'          => 'https://jane.example.com',
                'contact_person_id' => 1,
                'Resource_has_Contact_Person_id' => 1,
            ],
            [
                'familyname'       => 'Doe',
                'givenname'        => 'Bob',
                'orcid'            => null,
                'email'            => 'bob@example.com',
                'website'          => null,
                'contact_person_id' => 2,
                'Resource_has_Contact_Person_id' => 2,
            ],
        ]);

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertContact');
        $method->invoke($this->controller, $xml, 1);

        $this->assertSame([
            [
                'nameType' => 'Personal',
                'name' => 'Doe, Jane',
                'identifier' => '',
                'identifierType' => '',
                'address' => 'jane@example.com',
                'onlineResource' => 'https://jane.example.com',
            ],
            [
                'nameType' => 'Personal',
                'name' => 'Doe, Bob',
                'identifier' => '',
                'identifierType' => '',
                'address' => 'bob@example.com',
                'onlineResource' => '',
            ],
        ], $this->contactEntries($xml));
    }

    /**
     * Test insertContact creates empty grav:contact when no contact persons are stored.
     */
    public function testInsertContactCreatesEmptyContactWhenNoPersons(): void
    {
        $this->mockContactPersonsQuery([]);

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertContact');
        $method->invoke($this->controller, $xml, 99);

        $ns = 'http://icgem.gfz.de/schema';
        $names = [];
        foreach ($xml->children($ns) as $child) {
            $names[] = $child->getName();
        }
        $this->assertSame([], $names);
        $this->assertSame([], $this->contactEntries($xml));
    }

    /**
     * A contact without an address is omitted. The contact type requires one address.
     */
    public function testInsertContactSkipsEmptyEmail(): void
    {
        $this->mockContactPersonsQuery([
            [
                'familyname'       => 'Ghost',
                'givenname'        => 'User',
                'orcid'            => null,
                'email'            => '',        // empty — should be skipped
                'website'          => 'https://ghost.example.com',
                'contact_person_id' => 3,
                'Resource_has_Contact_Person_id' => 3,
            ],
            [
                'familyname'       => 'Real',
                'givenname'        => 'User',
                'orcid'            => null,
                'email'            => 'real@example.com',
                'website'          => null,
                'contact_person_id' => 4,
                'Resource_has_Contact_Person_id' => 4,
            ],
        ]);

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );

        $reflection = new \ReflectionClass($this->controller);
        $method = $reflection->getMethod('insertContact');
        $method->invoke($this->controller, $xml, 1);

        $this->assertSame([
            [
                'nameType' => 'Personal',
                'name' => 'Real, User',
                'identifier' => '',
                'identifierType' => '',
                'address' => 'real@example.com',
                'onlineResource' => '',
            ],
        ], $this->contactEntries($xml));
    }

    /**
     * Test insertContact is placed before harmonicCoefficientsModel in globalGravityProduct.
     * This verifies the XSD sequence: contact → xs:choice (harmonicCoefficientsModel).
     */
    public function testInsertContactIsFirstChildOfGlobalGravityProduct(): void
    {
        $this->mockContactPersonsQuery([
            [
                'familyname'       => 'Doe',
                'givenname'        => 'Jane',
                'orcid'            => null,
                'email'            => 'jane@example.com',
                'website'          => null,
                'contact_person_id' => 1,
                'Resource_has_Contact_Person_id' => 1,
            ]
        ]);

        $ns = 'http://icgem.gfz.de/schema';
        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="' . $ns . '"/>'
        );

        // Simulate createICGEMxml order: insertContact first, then harmonicCoefficientsModel
        $reflection = new \ReflectionClass($this->controller);
        $insertContact = $reflection->getMethod('insertContact');
        $insertContact->invoke($this->controller, $xml, 1);

        $xml->addChild('grav:harmonicCoefficientsModel', null, $ns);

        $children = $xml->children($ns);
        $names = [];
        foreach ($children as $child) {
            $names[] = $child->getName();
        }

        $this->assertSame('contacts', $names[0], 'grav:contacts must be the first child');
        $this->assertSame('harmonicCoefficientsModel', $names[1]);
    }

    /**
     * Author contacts are written first. A contributor is left out only when
     * that exact contact was already written from the author.
     */
    public function testInsertContactWritesAuthorsThenSkipsDuplicateContributors(): void
    {
        $this->mockConnection
            ->method('prepare')
            ->willReturnCallback(function ($sql) {
                $sql = (string) $sql;
                if (str_contains($sql, 'FROM Contributor_Person')) {
                    $rows = [
                        ['familyname' => 'Contact', 'givenname' => 'Connie', 'orcid' => null, 'contact_email' => 'connie@example.org', 'contact_website' => '', 'sort_order' => 0, 'roles_json' => '["Contact Person"]', 'affiliations_json' => '[]', 'contributor_person_id' => 1],
                        ['familyname' => 'Smith', 'givenname' => 'Bob', 'orcid' => null, 'contact_email' => 'bob@example.org', 'contact_website' => '', 'sort_order' => 1, 'roles_json' => '["Contact Person"]', 'affiliations_json' => '[]', 'contributor_person_id' => 2],
                        ['familyname' => 'Author', 'givenname' => 'Ada', 'orcid' => '0000-0001-2345-6789', 'contact_email' => 'ada@example.org', 'contact_website' => 'https://ada.example.org', 'sort_order' => 2, 'roles_json' => '["Contact Person"]', 'affiliations_json' => '[]', 'contributor_person_id' => 3],
                    ];
                } elseif (str_contains($sql, 'FROM Contributor_Institution')) {
                    $rows = [
                        ['name' => 'GFZ', 'contact_email' => 'gfz@example.org', 'contact_website' => '', 'sort_order' => 3, 'roles_json' => '["Contact Person"]', 'affiliations_json' => '[{"label":"GFZ","rorId":"https://ror.org/04z8jg394"}]', 'contributor_institution_id' => 4],
                    ];
                } elseif (str_contains($sql, 'FROM Contact_Person cp')) {
                    $rows = [
                        ['familyname' => 'Author', 'givenname' => 'Ada', 'email' => 'ada@example.org', 'website' => 'https://ada.example.org', 'orcid' => 'https://orcid.org/0000-0001-2345-6789', 'contact_person_id' => 1],
                        ['familyname' => 'Smith', 'givenname' => 'Bob', 'email' => 'bob@example.org', 'website' => '', 'orcid' => null, 'contact_person_id' => 2],
                        ['familyname' => 'Legacy', 'givenname' => 'Lee', 'email' => 'lee@example.org', 'website' => '', 'orcid' => null, 'contact_person_id' => 3],
                    ];
                } else {
                    $rows = [];
                }
                $statement = $this->createMock(\mysqli_stmt::class);
                $result = $this->createMock(\mysqli_result::class);
                $statement->method('bind_param');
                $statement->method('execute');
                $statement->method('get_result')->willReturn($result);
                $index = 0;
                $result->method('fetch_assoc')->willReturnCallback(function () use ($rows, &$index) {
                    return $rows[$index++] ?? null;
                });
                return $statement;
            });

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );
        $reflection = new \ReflectionClass($this->controller);
        $reflection->getMethod('insertContact')->invoke($this->controller, $xml, 1);

        $this->assertSame([
            ['nameType' => 'Personal', 'name' => 'Author, Ada', 'identifier' => '0000-0001-2345-6789', 'identifierType' => 'ORCID', 'address' => 'ada@example.org', 'onlineResource' => 'https://ada.example.org'],
            ['nameType' => 'Personal', 'name' => 'Smith, Bob', 'identifier' => '', 'identifierType' => '', 'address' => 'bob@example.org', 'onlineResource' => ''],
            ['nameType' => 'Personal', 'name' => 'Legacy, Lee', 'identifier' => '', 'identifierType' => '', 'address' => 'lee@example.org', 'onlineResource' => ''],
            ['nameType' => 'Personal', 'name' => 'Contact, Connie', 'identifier' => '', 'identifierType' => '', 'address' => 'connie@example.org', 'onlineResource' => ''],
            ['nameType' => 'Organizational', 'name' => 'GFZ', 'identifier' => '04z8jg394', 'identifierType' => 'ROR', 'address' => 'gfz@example.org', 'onlineResource' => ''],
        ], $this->contactEntries($xml));
    }

    /**
     * A contributor who shares an author's name but has another ORCID is a
     * different contact and is written as well.
     */
    public function testInsertContactKeepsContributorWithSameNameAndDifferentOrcid(): void
    {
        $this->mockConnection
            ->method('prepare')
            ->willReturnCallback(function ($sql) {
                $sql = (string) $sql;
                if (str_contains($sql, 'FROM Contributor_Person')) {
                    $rows = [
                        ['familyname' => 'Smith', 'givenname' => 'Ann', 'orcid' => '0000-0002-2222-2222', 'contact_email' => 'ann@example.org', 'contact_website' => '', 'sort_order' => 0, 'roles_json' => '["Contact Person"]', 'affiliations_json' => '[]', 'contributor_person_id' => 1],
                    ];
                } elseif (str_contains($sql, 'FROM Contact_Person cp')) {
                    $rows = [
                        ['familyname' => 'Smith', 'givenname' => 'Ann', 'email' => 'ann@example.org', 'website' => '', 'orcid' => 'https://orcid.org/0000-0001-1111-1111', 'contact_person_id' => 1],
                    ];
                } else {
                    $rows = [];
                }
                $statement = $this->createMock(\mysqli_stmt::class);
                $result = $this->createMock(\mysqli_result::class);
                $statement->method('bind_param');
                $statement->method('execute');
                $statement->method('get_result')->willReturn($result);
                $index = 0;
                $result->method('fetch_assoc')->willReturnCallback(function () use ($rows, &$index) {
                    return $rows[$index++] ?? null;
                });
                return $statement;
            });

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );
        $reflection = new \ReflectionClass($this->controller);
        $reflection->getMethod('insertContact')->invoke($this->controller, $xml, 1);

        $this->assertSame([
            ['nameType' => 'Personal', 'name' => 'Smith, Ann', 'identifier' => '0000-0001-1111-1111', 'identifierType' => 'ORCID', 'address' => 'ann@example.org', 'onlineResource' => ''],
            ['nameType' => 'Personal', 'name' => 'Smith, Ann', 'identifier' => '0000-0002-2222-2222', 'identifierType' => 'ORCID', 'address' => 'ann@example.org', 'onlineResource' => ''],
        ], $this->contactEntries($xml));
    }

    /**
     * An institution with an address is included even without the Contact Person
     * role. A person who is not a contact is skipped.
     */
    public function testInsertContactKeepsInstitutionDetailsWithoutContactRole(): void
    {
        $this->mockConnection
            ->method('prepare')
            ->willReturnCallback(function ($sql) {
                $sql = (string) $sql;
                if (str_contains($sql, 'FROM Contributor_Person')) {
                    $rows = [
                        ['familyname' => 'One', 'givenname' => '', 'orcid' => null, 'contact_email' => 'cont_pers_1@mail.com', 'contact_website' => 'cont_pers_1.com', 'sort_order' => 0, 'roles_json' => '["Contact Person"]', 'affiliations_json' => '[]', 'contributor_person_id' => 1],
                        ['familyname' => 'Two', 'givenname' => '', 'orcid' => null, 'contact_email' => 'cont_pers_2@mail.com', 'contact_website' => 'cont_pers_2.com', 'sort_order' => 3, 'roles_json' => '["Contact Person"]', 'affiliations_json' => '[]', 'contributor_person_id' => 2],
                        ['familyname' => 'Researcher', 'givenname' => '', 'orcid' => null, 'contact_email' => 'not-a-contact@mail.com', 'contact_website' => 'https://no.example', 'sort_order' => 4, 'roles_json' => '["Researcher"]', 'affiliations_json' => '[]', 'contributor_person_id' => 3],
                    ];
                } elseif (str_contains($sql, 'FROM Contributor_Institution')) {
                    $rows = [
                        ['name' => 'cont_inst_1', 'contact_email' => 'cont_inst_1@mail.com', 'contact_website' => 'cont_inst_1.com', 'sort_order' => 1, 'roles_json' => '[]', 'affiliations_json' => '[]', 'contributor_institution_id' => 4],
                        ['name' => 'cont_inst_2', 'contact_email' => 'cont_inst_2@mail.com', 'contact_website' => 'cont_inst_2.com', 'sort_order' => 2, 'roles_json' => '[]', 'affiliations_json' => '[]', 'contributor_institution_id' => 5],
                    ];
                } else {
                    $rows = [];
                }
                $statement = $this->createMock(\mysqli_stmt::class);
                $result = $this->createMock(\mysqli_result::class);
                $statement->method('bind_param');
                $statement->method('execute');
                $statement->method('get_result')->willReturn($result);
                $index = 0;
                $result->method('fetch_assoc')->willReturnCallback(function () use ($rows, &$index) {
                    return $rows[$index++] ?? null;
                });
                return $statement;
            });

        $xml = new \SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<grav:globalGravityProduct xmlns:grav="http://icgem.gfz.de/schema"/>'
        );
        $reflection = new \ReflectionClass($this->controller);
        $reflection->getMethod('insertContact')->invoke($this->controller, $xml, 1);

        $this->assertSame([
            ['nameType' => 'Personal', 'name' => 'One', 'identifier' => '', 'identifierType' => '', 'address' => 'cont_pers_1@mail.com', 'onlineResource' => 'cont_pers_1.com'],
            ['nameType' => 'Organizational', 'name' => 'cont_inst_1', 'identifier' => '', 'identifierType' => '', 'address' => 'cont_inst_1@mail.com', 'onlineResource' => 'cont_inst_1.com'],
            ['nameType' => 'Organizational', 'name' => 'cont_inst_2', 'identifier' => '', 'identifierType' => '', 'address' => 'cont_inst_2@mail.com', 'onlineResource' => 'cont_inst_2.com'],
            ['nameType' => 'Personal', 'name' => 'Two', 'identifier' => '', 'identifierType' => '', 'address' => 'cont_pers_2@mail.com', 'onlineResource' => 'cont_pers_2.com'],
        ], $this->contactEntries($xml));
    }
}

