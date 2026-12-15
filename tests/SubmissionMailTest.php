<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/send_file_helper.php';

final class SubmissionMailTest extends TestCase
{
    public static function creatorNames(): iterable
    {
        yield 'personal' => [
            '<dc:creatorName>Müller, Anna</dc:creatorName><dc:givenName>Anna</dc:givenName><dc:familyName>Müller</dc:familyName>',
            'Anna Müller',
        ];
        yield 'mononym' => ['<dc:familyName>Ng</dc:familyName>', 'Ng'];
        yield 'given name only' => ['<dc:givenName>Lee</dc:givenName>', 'Lee'];
        yield 'display name only' => ['<dc:creatorName>Alex Chen</dc:creatorName>', 'Alex Chen'];
        yield 'institution with punctuation' => [
            '<dc:creatorName nameType="Organizational">Science &amp; Data, Berlin</dc:creatorName>',
            'Science & Data, Berlin',
        ];
    }

    #[DataProvider('creatorNames')]
    public function testFirstCreatorAndMainTitleComeFromTheDataCiteResource(string $creator, string $expected): void
    {
        $xml = <<<XML
            <envelope xmlns:dc="http://datacite.org/schema/kernel-4">
                <iso><title>ISO citation</title></iso>
                <dc:resource>
                    <dc:creators>
                        <dc:creator>{$creator}</dc:creator>
                        <dc:creator><dc:creatorName>Second creator</dc:creatorName></dc:creator>
                    </dc:creators>
                    <dc:titles>
                        <dc:title>  </dc:title>
                        <dc:title titleType="AlternativeTitle">Alternate</dc:title>
                        <dc:title> Mountains &amp; rivers </dc:title>
                        <dc:title>Later title</dc:title>
                    </dc:titles>
                </dc:resource>
            </envelope>
            XML;

        $data = collectDataServicesMailDataFromXml($xml);
        self::assertSame(['firstCreatorName' => $expected, 'mainTitle' => 'Mountains & rivers'], $data['submissionMetadata']);
        self::assertSame('ISO citation', $data['researcherConfirmationData']['title']);
    }

    public function testTitleFallbackIgnoresNestedWorksAndSkipsEmptyTitles(): void
    {
        $resource = new SimpleXMLElement('<resource xmlns="http://datacite.org/schema/kernel-4">
            <relatedItems><relatedItem><titles><title>Another work</title></titles></relatedItem></relatedItems>
            <titles>
                <title titleType="Subtitle"> </title>
                <title titleType="AlternativeTitle">First available title</title>
                <title titleType="TranslatedTitle">Translation</title>
            </titles>
        </resource>');

        self::assertSame(['firstCreatorName' => '', 'mainTitle' => 'First available title'], readSubmissionMetadata($resource));
    }

    public function testMissingResourceDoesNotUseUnrelatedNamesOrTitles(): void
    {
        $xml = new SimpleXMLElement('<envelope><creatorName>Other</creatorName><title>Other title</title></envelope>');
        self::assertSame(['firstCreatorName' => '', 'mainTitle' => ''], readSubmissionMetadata($xml));
    }
}
