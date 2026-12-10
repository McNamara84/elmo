<?php
require_once __DIR__ . '/../validation.php';

/**
 * Saves the descriptions of a resource in the database.
 *
 * @param mysqli $connection  The database connection.
 * @param array  $postData    The POST data from the form.
 * @param int    $resource_id The ID of the associated resource.
 *
 * @return bool Returns true if descriptions are saved successfully; false if the abstract is missing.
 */
function saveDescriptions($connection, $postData, $resource_id)
{
    global $showGGMsProperties;
    
    // Validate that abstract is present
    $action = $postData['action'] ?? 'save_and_download';

    if ($action === 'submit') {
        $requiredFields = ['descriptionAbstract'];

        if (!validateRequiredFields($postData, $requiredFields)) {
            return false;
        }
    }

    // ELMOGEM-specific handling (if enabled)
    $abstract_text = isset($postData['descriptionAbstract'])
        ? normalizeDescriptionLineEndings((string) $postData['descriptionAbstract'])
        : '';
    
    if ($showGGMsProperties) {
        // ELMOGEM-specific description types
        $elmogem_description_types = [
            'General model description' => 'descriptionGeneralModelDescription',
            'Input data' => 'descriptionInputData',
            'Processing procedures' => 'descriptionProcessingProcedures',
            'Specific features of resulting gravity field' => 'descriptionSpecificFeaturesOfResultingGravityField'
        ];
        
        $elmogem_texts = [];

        // Save ELMOGEM-specific descriptions and collect them for appending to abstract
        foreach ($elmogem_description_types as $type => $postKey) {
            if (isset($postData[$postKey]) && !empty($postData[$postKey])) {
                $text = normalizeDescriptionLineEndings((string) $postData[$postKey]);
                if ($text !== '') {
                    insertDescription($connection, $type, $text, $resource_id);
                    $elmogem_texts[] = $text;
                }
            }
        }

        // Insert combined Abstract with ELMOGEM texts appended for DataCite indexing
        if (!empty($elmogem_texts)) {
            $combined_abstract = $abstract_text . "\n\n" . implode("\n\n", $elmogem_texts);
            insertDescription($connection, 'Abstract', $combined_abstract, $resource_id);
        } elseif (!empty($abstract_text)) {
            insertDescription($connection, 'Abstract', $abstract_text, $resource_id);
        }

        // "Other" is part of the ICGEM description enumeration but is not appended
        // to the Abstract, so it is stored on its own after the combined Abstract.
        if (isset($postData['descriptionOther'])) {
            $other_text = normalizeDescriptionLineEndings((string) $postData['descriptionOther']);
            if ($other_text !== '') {
                insertDescription($connection, 'Other', $other_text, $resource_id);
            }
        }
    } else {
        // Non-ELMOGEM mode: save abstract and dynamic description types

        // Save Abstract
        if (!empty($abstract_text)) {
            insertDescription($connection, 'Abstract', $abstract_text, $resource_id);
        }

        // Save dynamic description types from description[] array (new format)
        if (isset($postData['description']) && is_array($postData['description'])) {
            // Whitelist of valid DataCite description type slugs (excluding Abstract)
            $validSlugs = ['Methods', 'TechnicalInfo', 'SeriesInformation', 'TableOfContents', 'Other'];
            foreach ($postData['description'] as $slug => $text) {
                $text = normalizeDescriptionLineEndings((string) $text);
                if (!empty($text) && in_array($slug, $validSlugs, true)) {
                    insertDescription($connection, $slug, $text, $resource_id);
                }
            }
        }

        // Backwards compatibility: support old field names from existing drafts
        $legacyFields = [
            'Methods' => 'descriptionMethods',
            'TechnicalInfo' => 'descriptionTechnical',
            'Other' => 'descriptionOther'
        ];
        foreach ($legacyFields as $type => $postKey) {
            if (isset($postData[$postKey]) && !empty($postData[$postKey])) {
                // Only save if not already saved via new format
                $alreadySaved = isset($postData['description'][$type]) && !empty(trim($postData['description'][$type]));
                if (!$alreadySaved) {
                    $text = normalizeDescriptionLineEndings((string) $postData[$postKey]);
                    if ($text !== '') {
                        insertDescription($connection, $type, $text, $resource_id);
                    }
                }
            }
        }
    }

    return true;
}

/**
 * Normalizes line endings in description text to LF-only and trims surrounding whitespace.
 * Prevents CRLF sequences submitted by HTML textareas from being serialized as `&#13;` in XML.
 *
 * @param string $text Raw description text from POST data.
 * @return string Trimmed text with LF line endings.
 */
function normalizeDescriptionLineEndings(string $text): string
{
    return trim(str_replace(["\r\n", "\r"], "\n", $text));
}

/**
 * Inserts a single description into the database.
 *
 * @param mysqli $connection  The database connection.
 * @param string $type        The type of the description.
 * @param string $description The content of the description.
 * @param int    $resource_id The ID of the associated resource.
 *
 * @return void
 */
function insertDescription($connection, $type, $description, $resource_id)
{
    $stmt = $connection->prepare("INSERT INTO Description (`type`, `description`, `resource_id`) VALUES (?, ?, ?)");
    $stmt->bind_param("ssi", $type, $description, $resource_id);
    $stmt->execute();
    $stmt->close();
}