<?php

/**
 * @file plugins/generic/thoth/tests/classes/services/ThothWorkLinkServiceTest.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothWorkLinkServiceTest
 *
 * @ingroup plugins_generic_thoth_tests
 *
 * @brief Test class for the ThothWorkLinkService class
 */

namespace APP\plugins\generic\thoth\tests\classes\services;

require_once __DIR__ . '/../../../vendor/autoload.php';

use APP\plugins\generic\thoth\classes\factories\ThothBookFactory;
use APP\plugins\generic\thoth\classes\pkp\OmpMetadataSource;
use APP\plugins\generic\thoth\classes\repositories\ThothBookRepository;
use APP\plugins\generic\thoth\classes\services\ThothWorkLinkService;
use APP\publication\Publication;
use APP\submission\Repository as SubmissionRepository;
use APP\submission\Submission;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\doi\Doi;
use PKP\tests\PKPTestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use ThothApi\Exception\QueryException;
use ThothApi\GraphQL\Client;
use ThothApi\GraphQL\Schemas\Work;

class ThothWorkLinkServiceTest extends PKPTestCase
{
    public function testReturnsStatusWhenWorkExists(): void
    {
        $client = Mockery::mock(Client::class);
        $client
            ->shouldReceive('work')->once()
            ->andReturn(new Work(['workStatus' => 'ACTIVE']));

        $service = $this->makeService($client);

        self::assertSame('ACTIVE', $service->getStatus('work-id'));
    }

    #[DataProvider('missingWorkMessages')]
    public function testReturnsNullWhenWorkDoesNotExistInThoth(string $message): void
    {
        $client = Mockery::mock(Client::class);
        $client
            ->shouldReceive('work')->once()
            ->andThrow(new QueryException(['message' => $message], null, null, null, 200));

        $service = $this->makeService($client);

        self::assertNull($service->getStatus('work-id'));
    }

    #[DataProvider('otherQueryExceptions')]
    public function testRethrowsOtherQueryExceptions(string $message, int $statusCode): void
    {
        $exception = new QueryException(
            ['message' => $message],
            null,
            null,
            null,
            $statusCode
        );
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('work')->once()->andThrow($exception);

        $service = $this->makeService($client);

        $this->expectExceptionObject($exception);
        $service->getStatus('work-id');
    }

    public function testPreviewIncludesTheMatchingWorksStatusAndDoi(): void
    {
        $submission = $this->makeSubmission();
        $client = $this->mockBookLookup();
        $candidate = $this->makeService($client)->getCandidate($submission->getCurrentPublication());

        self::assertSame([
            'workId' => 'existing-work',
            'title' => 'Existing book',
            'workStatus' => 'FORTHCOMING',
            'doi' => 'https://doi.org/10.12345/metadata<book>',
            'imprintId' => 'imprint',
            'imprintName' => 'Existing imprint',
            'isbns' => ['978-1-84356-028-9'],
        ], $candidate);
    }

    public function testLinksTheExistingWorkWithoutCreatingItAgain(): void
    {
        $submission = $this->makeSubmission();
        $repository = $this->createMock(SubmissionRepository::class);
        $repository->method('get')->with(42, 5)->willReturn($submission);
        $repository->method('getIdsBySetting')->with('thothWorkId', 'existing-work', 5)->willReturn(collect());
        $repository->expects(self::once())->method('edit')->with($submission, ['thothWorkId' => 'existing-work']);
        $client = $this->mockBookLookup();
        $client->shouldNotReceive('createWork');

        self::assertTrue($this->makeService($client, $repository)->link($submission, 18, 'existing-work', 'imprint'));
    }

    #[DataProvider('rejectedLinks')]
    public function testRejectsConfirmationWithoutChangingTheSubmission(
        int $publicationId,
        string $imprintId,
        bool $canEdit,
        array $otherSubmissions,
        int $status
    ): void {
        $submission = $this->makeSubmission();
        $repository = $this->createMock(SubmissionRepository::class);
        $repository->method('get')->with(42, 5)->willReturn($submission);
        $repository->method('getIdsBySetting')->willReturn(collect($otherSubmissions));
        $repository->expects(self::never())->method('edit');
        $client = $publicationId === 18 ? $this->mockBookLookup($canEdit) : Mockery::mock(Client::class);
        $service = $this->makeService($client, $repository);

        try {
            $service->link($submission, $publicationId, 'existing-work', $imprintId);
            self::fail('Unexpected link');
        } catch (HttpException $e) {
            self::assertSame($status, $e->getStatusCode());
        }
    }

    public static function rejectedLinks(): array
    {
        return [
            'publication is no longer current' => [17, 'imprint', true, [], 409],
            'imprint changed' => [18, 'different-imprint', true, [], 409],
            'permission revoked by Thoth' => [18, 'imprint', false, [], 403],
            'another submission already claimed the work' => [18, 'imprint', true, [43], 409],
        ];
    }

    public function testResubmittingTheSameLinkDoesNotWriteAgain(): void
    {
        $submission = $this->makeSubmission();
        $submission->setData('thothWorkId', 'existing-work');
        $repository = $this->createMock(SubmissionRepository::class);
        $repository->method('get')->with(42, 5)->willReturn($submission);
        $repository->expects(self::never())->method('edit');
        $service = $this->makeService(Mockery::mock(Client::class), $repository);

        self::assertFalse($service->link($submission, 18, 'existing-work', 'imprint'));
    }

    private function makeService(Client $client, ?SubmissionRepository $submissions = null): ThothWorkLinkService
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $query = $this->createStub(Builder::class);
        $query->method('where')->willReturnSelf();
        $query->method('lockForUpdate')->willReturnSelf();
        $connection->method('table')->willReturn($query);
        $connection->method('transaction')->willReturnCallback(fn ($callback) => $callback());

        return new ThothWorkLinkService(
            new ThothBookRepository($client),
            new ThothBookFactory(),
            $this->createStub(OmpMetadataSource::class),
            $submissions ?? $this->createStub(SubmissionRepository::class),
            $connection
        );
    }

    private function makeSubmission(): Submission
    {
        $doi = new Doi();
        $doi->setDoi('10.12345/metadata<book>');
        $publication = new Publication();
        $publication->setId(18);
        $publication->setData('doiObject', $doi);
        $submission = new Submission();
        $submission->setId(42);
        $submission->setData('contextId', 5);
        $submission->setData('currentPublicationId', 18);
        $submission->setData('publications', [$publication]);
        return $submission;
    }

    private function mockBookLookup(bool $canEdit = true): Client
    {
        $doi = 'https://doi.org/10.12345/metadata<book>';
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('bookByDoi')->once()->with($doi, Mockery::on(
            fn (array $selection) => in_array('workStatus', $selection, true)
        ))->andReturn(new Work([
            'workId' => 'existing-work',
            'doi' => $doi,
            'workType' => 'MONOGRAPH',
            'workStatus' => 'FORTHCOMING',
            'title' => 'Existing book',
            'imprint' => ['imprintId' => 'imprint', 'imprintName' => 'Existing imprint', 'publisherId' => 'publisher'],
            'publications' => [['isbn' => '978-1-84356-028-9'], ['isbn' => '978-1-84356-028-9'], ['isbn' => null]],
        ]));
        $permission = $client->shouldReceive('rawQuery')->once()
            ->with(Mockery::pattern('/publisherServiceConfiguration/'), ['publisherId' => 'publisher']);
        if ($canEdit) {
            $permission->andReturn(['publisherServiceConfiguration' => ['__typename' => 'PublisherServiceConfiguration']]);
        } else {
            $permission->andThrow(new QueryException([
                'message' => 'No access',
                'extensions' => ['type' => 'NO_ACCESS'],
            ], statusCode: 200));
        }

        return $client;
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
