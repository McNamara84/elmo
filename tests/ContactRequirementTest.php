<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/contact_requirement.php';

final class ContactRequirementTest extends TestCase
{
    public function testFirstCompleteSelectedCreatorWinsInFormOrder(): void
    {
        $person = ['type' => 'person', 'familyname' => 'Doe', 'email' => 'doe@example.org'];
        $selected = $person + ['isContact' => true];
        $post = [
            'authorsPayload' => json_encode([
                $person,
                ['isContact' => 'true'] + $person,
                ['type' => 'institution', 'institutionname' => 'Institute'] + $selected,
                ['familyname' => ' '] + $selected,
                ['email' => 'invalid'] + $selected,
                ['givenname' => ' Anna ', 'familyname' => ' Müller ', 'email' => ' anna@example.org '] + $selected,
                $selected,
            ]),
            'contributorsPayload' => json_encode([$person + ['roles' => ['Contact Person']]]),
        ];

        self::assertSame(['name' => 'Anna Müller', 'address' => 'anna@example.org'], resolveSubmittedContact($post, true));
        self::assertTrue(validateSubmittedContact($post, true));
    }

    public function testContributorOrderIncludesInstitutionsOnlyWhenEnabled(): void
    {
        $person = ['type' => 'person', 'familyname' => 'Doe', 'email' => 'doe@example.org'];
        $post = [
            'authorsPayload' => json_encode([['isContact' => true, 'email' => 'invalid'] + $person]),
            'contributorsPayload' => json_encode([
                $person + ['roles' => ['DataCurator']],
                $person + ['roles' => 'Contact Person'],
                ['roles' => ['Contact Person'], 'email' => ''] + $person,
                [
                    'type' => 'institution', 'institutionname' => ' Institute, Berlin ',
                    'roles' => [['value' => 'Contact Person']], 'email' => 'team@example.org',
                ],
                $person + ['roles' => ['DataCollector', ['value' => 'Contact Person']]],
                ['roles' => ['Contact Person'], 'email' => 'later@example.org'] + $person,
            ]),
        ];

        self::assertSame(['name' => 'Institute, Berlin', 'address' => 'team@example.org'], resolveSubmittedContact($post, true));
        self::assertSame(['name' => 'Doe', 'address' => 'doe@example.org'], resolveSubmittedContact($post, false));
    }

    public function testLegacyContactKeepsMatchingIndexesOnlyWhenAuthorsPayloadIsAbsent(): void
    {
        $post = [
            'familynames' => [0 => 'Skip', 3 => 'Ng'],
            'givennames' => [0 => 'Wrong', 3 => 'Lin'],
            'cpEmail' => [3 => 'lin@example.org'],
        ];

        self::assertSame(['name' => 'Lin Ng', 'address' => 'lin@example.org'], resolveSubmittedContact($post, false));
        self::assertNull(resolveSubmittedContact($post + ['authorsPayload' => '[]'], false));
        self::assertNull(resolveSubmittedContact($post + ['authorsPayload' => '{'], false));
        self::assertNull(resolveSubmittedContact($post + ['contributorsPayload' => []], false));
    }

    public function testInvalidContactFieldsCannotBecomeAReplyAddress(): void
    {
        $person = ['type' => 'person', 'isContact' => true, 'familyname' => 'Doe', 'email' => 'doe@example.org'];
        $post = ['authorsPayload' => json_encode([
            null,
            ['familyname' => ['Doe']] + $person,
            ['email' => ['doe@example.org']] + $person,
            ['email' => "doe@example.org\r\nBcc: other@example.org"] + $person,
        ])];

        self::assertNull(resolveSubmittedContact($post, false));
        self::assertFalse(validateSubmittedContact($post, false));
        self::assertNull(resolveSubmittedContact([], true));
    }

    public function testContributorPersonCanSatisfyContactRequirement(): void
    {
        $post = ['authorsPayload' => '[]', 'contributorsPayload' => json_encode([[
            'type' => 'person', 'familyname' => 'Doe', 'email' => 'doe@example.org',
            'roles' => ['DataCollector', 'Contact Person'],
        ]])];
        self::assertTrue(validateSubmittedContact($post, false));
    }

    public function testInstitutionRequiresFeatureFlag(): void
    {
        $post = ['authorsPayload' => '[]', 'contributorsPayload' => json_encode([[
            'type' => 'institution', 'institutionname' => 'Institute', 'email' => 'info@example.org',
            'roles' => ['Contact Person'],
        ]])];
        self::assertFalse(validateSubmittedContact($post, false));
        self::assertTrue(validateSubmittedContact($post, true));
    }

    public function testInvalidEmailAndMalformedPayloadFail(): void
    {
        $entry = ['type' => 'person', 'familyname' => 'Doe', 'email' => 'bad', 'roles' => ['Contact Person']];
        self::assertFalse(validateSubmittedContact(['authorsPayload' => '[]', 'contributorsPayload' => json_encode([$entry])], false));
        self::assertFalse(validateSubmittedContact(['authorsPayload' => '[]', 'contributorsPayload' => '{'], false));
    }

    public function testLegacyAuthorPostStillSatisfiesContactRequirement(): void
    {
        self::assertTrue(validateSubmittedContact([
            'familynames' => ['Doe'], 'cpEmail' => ['doe@example.org'],
        ], false));
    }
}
