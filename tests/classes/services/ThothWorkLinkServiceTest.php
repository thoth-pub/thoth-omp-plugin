<?php

require_once(__DIR__ . '/../../../vendor/autoload.php');

use APP\publication\Publication;
use PKP\doi\Doi;
use PKP\tests\PKPTestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use ThothApi\Exception\QueryException;
use ThothApi\GraphQL\Client;
use ThothApi\GraphQL\Schemas\Work;

import('plugins.generic.thoth.classes.repositories.ThothBookRepository');
import('plugins.generic.thoth.classes.services.ThothWorkLinkService');

class ThothWorkLinkServiceTest extends PKPTestCase
{
    public function testReturnsStatusWhenWorkExists(): void
    {
        $repository = $this->createMock(ThothBookRepository::class);
        $repository
            ->method('get')
            ->willReturn(new Work(['workStatus' => 'ACTIVE']));

        $service = new ThothWorkLinkService($repository, new ThothBookFactory());

        self::assertSame('ACTIVE', $service->getStatus('work-id'));
    }

    /**
     * @dataProvider missingWorkMessages
     */
    public function testReturnsNullWhenWorkDoesNotExistInThoth(string $message): void
    {
        $repository = $this->createMock(ThothBookRepository::class);
        $repository
            ->method('get')
            ->willThrowException(new QueryException(['message' => $message], null, null, null, 200));

        $service = new ThothWorkLinkService($repository, new ThothBookFactory());

        self::assertNull($service->getStatus('work-id'));
    }

    /**
     * @dataProvider otherQueryExceptions
     */
    public function testRethrowsOtherQueryExceptions(string $message, int $statusCode): void
    {
        $exception = new QueryException(
            ['message' => $message],
            null,
            null,
            null,
            $statusCode
        );
        $repository = $this->createMock(ThothBookRepository::class);
        $repository->method('get')->willThrowException($exception);

        $service = new ThothWorkLinkService($repository, new ThothBookFactory());

        $this->expectExceptionObject($exception);
        $service->getStatus('work-id');
    }

    public function testPreviewShowsMatchingBookWithStatusAndUniqueIsbns(): void
    {
        $client = $this->makeBookLookup();
        $client->expects(self::once())->method('rawQuery')
            ->with(self::stringContains('publisherServiceConfiguration'), ['publisherId' => 'publisher'])
            ->willReturn(['publisherServiceConfiguration' => ['__typename' => 'PublisherServiceConfiguration']]);
        $service = new ThothWorkLinkService(new ThothBookRepository($client), new ThothBookFactory());

        self::assertSame([
            'workId' => 'existing-work',
            'title' => 'Existing book',
            'workStatus' => 'FORTHCOMING',
            'doi' => 'https://doi.org/10.12345/metadata<book>',
            'imprintId' => 'imprint',
            'imprintName' => 'Existing imprint',
            'isbns' => ['978-1-84356-028-9'],
        ], $service->getCandidate($this->publicationWithDoi()));
    }

    public function testPreviewRefusesAWorkInAnImprintTheTokenCannotEdit(): void
    {
        $client = $this->makeBookLookup();
        $client->expects(self::once())->method('rawQuery')->willThrowException(new QueryException([
            'message' => 'No access',
            'extensions' => ['type' => 'NO_ACCESS'],
        ], null, null, null, 200));
        $service = new ThothWorkLinkService(new ThothBookRepository($client), new ThothBookFactory());

        $this->expectExceptionObject(new HttpException(403, 'plugins.generic.thoth.link.denied'));
        $service->getCandidate($this->publicationWithDoi());
    }

    public function testPreviewRefusesAWorkWithADifferentDoi(): void
    {
        $client = $this->makeBookLookup('https://doi.org/10.12345/different');
        $client->expects(self::never())->method('rawQuery');
        $service = new ThothWorkLinkService(new ThothBookRepository($client), new ThothBookFactory());

        self::assertNull($service->getCandidate($this->publicationWithDoi()));
    }

    private function makeBookLookup(string $workDoi = 'https://doi.org/10.12345/metadata<book>'): Client
    {
        $client = $this->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['rawQuery'])
            ->addMethods(['bookByDoi'])
            ->getMock();
        $client->expects(self::once())->method('bookByDoi')->with(
            'https://doi.org/10.12345/metadata<book>',
            self::callback(static fn (array $selection): bool => in_array('workStatus', $selection, true))
        )->willReturn(new Work([
            'workId' => 'existing-work',
            'doi' => $workDoi,
            'workType' => 'MONOGRAPH',
            'workStatus' => 'FORTHCOMING',
            'title' => 'Existing book',
            'imprint' => ['imprintId' => 'imprint', 'imprintName' => 'Existing imprint', 'publisherId' => 'publisher'],
            'publications' => [['isbn' => '978-1-84356-028-9'], ['isbn' => '978-1-84356-028-9'], ['isbn' => null]],
        ]));
        return $client;
    }

    private function publicationWithDoi(): Publication
    {
        $publication = new Publication();
        $doi = new Doi();
        $doi->setDoi('10.12345/metadata<book>');
        $publication->setData('doiObject', $doi);
        return $publication;
    }

    public static function missingWorkMessages(): array
    {
        return [
            'message without punctuation' => ['No record was found for the given ID'],
            'message returned by Thoth API' => ['No record was found for the given ID.'],
        ];
    }

    public static function otherQueryExceptions(): array
    {
        return [
            'different status code' => ['No record was found for the given ID.', 500],
            'different message' => ['Thoth API unavailable', 200],
        ];
    }
}
