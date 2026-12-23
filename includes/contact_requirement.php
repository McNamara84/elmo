<?php

/**
 * Decode an optional structured payload without accepting malformed input.
 *
 * @param array<string, mixed> $post
 * @return list<mixed>|null
 */
function decodeContactPayload(array $post, string $name): ?array
{
    if (!array_key_exists($name, $post)) {
        return [];
    }
    if (!is_string($post[$name])) {
        return null;
    }
    $decoded = json_decode($post[$name], true);
    return json_last_error() === JSON_ERROR_NONE && is_array($decoded) && array_is_list($decoded)
        ? $decoded : null;
}

/** @param array<string, mixed> $entry */
function hasContributorContactRole(array $entry, bool $allowInstitution): bool
{
    $type = $entry['type'] ?? null;
    if ($type !== 'person' && !($type === 'institution' && $allowInstitution)) {
        return false;
    }
    $roles = $entry['roles'] ?? [];
    if (!is_array($roles)) {
        return false;
    }
    foreach ($roles as $role) {
        $value = is_array($role) ? ($role['value'] ?? null) : $role;
        if ($value === 'Contact Person') {
            return true;
        }
    }
    return false;
}

/**
 * @param array<string, mixed> $entry A selected person or institution.
 * @return array{name: string, address: string}|null
 */
function submittedContactDetails(array $entry): ?array
{
    $institution = $entry['type'] === 'institution';
    $name = $entry[$institution ? 'institutionname' : 'familyname'] ?? '';
    $address = $entry['email'] ?? '';
    if (!is_string($name) || trim($name) === '' ||
        !is_string($address) || !filter_var(trim($address), FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    $givenName = $entry['givenname'] ?? '';
    if (!$institution && is_string($givenName)) {
        $name = trim($givenName) . ' ' . trim($name);
    }

    return ['name' => trim($name), 'address' => trim($address)];
}

/**
 * Choose the first complete creator contact, then the first eligible contributor.
 * Form order matters because the ISO export groups contacts by affiliation.
 *
 * @param array<string, mixed> $post
 * @return array{name: string, address: string}|null
 */
function resolveSubmittedContact(array $post, bool $allowInstitution): ?array
{
    $authors = decodeContactPayload($post, 'authorsPayload');
    $contributors = decodeContactPayload($post, 'contributorsPayload');
    if ($authors === null || $contributors === null) {
        return null;
    }

    if (!array_key_exists('authorsPayload', $post) && is_array($post['familynames'] ?? null)) {
        foreach ($post['familynames'] as $index => $familyname) {
            $authors[] = [
                'type' => 'person',
                'isContact' => true,
                'familyname' => $familyname,
                'givenname' => $post['givennames'][$index] ?? '',
                'email' => $post['cpEmail'][$index] ?? '',
            ];
        }
    }

    foreach ($authors as $entry) {
        if (!is_array($entry) || ($entry['type'] ?? null) !== 'person' || ($entry['isContact'] ?? false) !== true) {
            continue;
        }
        $contact = submittedContactDetails($entry);
        if ($contact !== null) {
            return $contact;
        }
    }
    foreach ($contributors as $entry) {
        if (!is_array($entry) || !hasContributorContactRole($entry, $allowInstitution)) {
            continue;
        }
        $contact = submittedContactDetails($entry);
        if ($contact !== null) {
            return $contact;
        }
    }
    return null;
}

/**
 * Submit-only contact requirement. Draft saves may remain incomplete.
 *
 * @param array<string, mixed> $post
 */
function validateSubmittedContact(array $post, bool $allowInstitution): bool
{
    return resolveSubmittedContact($post, $allowInstitution) !== null;
}
