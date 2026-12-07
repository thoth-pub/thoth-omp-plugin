<?php

/**
 * @file plugins/generic/thoth/tests/classes/services/ThothBookRegistrationServiceTest.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothBookRegistrationServiceTest
 *
 * @ingroup plugins_generic_thoth_tests
 *
 * @brief Test class for the ThothBookRegistrationService class
 */

namespace APP\plugins\generic\thoth\tests\classes\services;

require_once __DIR__ . '/../../../autoload.php';

use APP\core\Request;
use APP\monograph\Chapter;
use APP\monograph\ChapterDAO;
use APP\plugins\generic\thoth\classes\exceptions\ThothChapterRegistrationException;
use APP\plugins\generic\thoth\classes\exceptions\ThothRegistrationException;
use APP\plugins\generic\thoth\classes\factories\ThothBookFactory;
use APP\plugins\generic\thoth\classes\factories\ThothChapterFactory;
use APP\plugins\generic\thoth\classes\pkp\OmpMetadataSource;
use APP\plugins\generic\thoth\classes\repositories\ThothBookRepository;
use APP\plugins\generic\thoth\classes\repositories\ThothChapterRepository;
use APP\plugins\generic\thoth\classes\repositories\ThothWorkRelationRepository;
use APP\plugins\generic\thoth\classes\services\ThothAbstractService;
use APP\plugins\generic\thoth\classes\services\ThothBookRegistrationService;
use APP\plugins\generic\thoth\classes\services\ThothChapterService;
use APP\plugins\generic\thoth\classes\services\ThothContributionService;
use APP\plugins\generic\thoth\classes\services\ThothFrontcoverService;
use APP\plugins\generic\thoth\classes\services\ThothLanguageService;
use APP\plugins\generic\thoth\classes\services\ThothPublicationService;
use APP\plugins\generic\thoth\classes\services\ThothReferenceService;
use APP\plugins\generic\thoth\classes\services\ThothSubjectService;
use APP\plugins\generic\thoth\classes\services\ThothTitleService;
use APP\plugins\generic\thoth\classes\services\ThothWorkRelationService;
use APP\publication\Publication;
use APP\submission\Repository as SubmissionRepository;
use APP\submission\Submission;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\db\DAOResultFactory;
use PKP\site\Site;
use PKP\tests\PKPTestCase;
use RuntimeException;
use ThothApi\Exception\QueryException;
use ThothApi\GraphQL\Client;
use ThothApi\GraphQL\Enums\WorkStatus;
use ThothApi\GraphQL\Inputs\PatchWork;

class ThothBookRegistrationServiceTest extends PKPTestCase
{
    private Publication $publication;
    private Submission $submission;
    private array $steps;

    protected function getMockedDAOs(): array
    {
        return ['ChapterDAO'];
    }

    protected function getMockedRegistryKeys(): array
    {
        return ['request'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->publication = new Publication();
        $this->publication->setId(1);
        $this->publication->setData('locale', 'en');
        $this->submission = new Submission();
        $this->submission->setId(1);
        $this->submission->setData('contextId', 5);
        $this->steps = [];
    }

    public function testRegistersMetadataWithoutActivationAndPersistsLink(): void
    {
        $service = $this->createService();

        $result = $service->register($this->publication, 'imprint', $this->submission);

        self::assertSame('work-id', $result->getWorkId());
        self::assertSame(WorkStatus::FORTHCOMING, $result->getWorkStatus());
        self::assertSame(['cover-warning'], $result->getWarnings());
        self::assertSame(['create', 'metadata', 'persist'], $this->steps);
    }

    public function testDoesNotCreateAnotherWorkAfterASubmissionHasBeenLinked(): void
    {
        $this->submission->setData('thothWorkId', 'linked-work');
        $service = $this->createService('create');

        try {
            $service->register($this->publication, 'imprint', $this->submission);
            self::fail('Registration must stop when a link is already present.');
        } catch (RuntimeException $e) {
            self::assertSame('The submission already has a Thoth link or no longer exists.', $e->getMessage());
        }
        self::assertSame([], $this->steps);
    }

    public function testCompensationPreservesAWorkLinkedAfterTheRollback(): void
    {
        $failure = new RuntimeException('Metadata could not be created');
        $service = $this->createService('metadata', $failure, linkedSubmissionIds: [2]);

        try {
            $service->register($this->publication, 'imprint', $this->submission);
            self::fail('Registration must report the original failure.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame(['create', 'metadata'], $this->steps);
    }

    public function testForthcomingBookDoesNotNeedActivation(): void
    {
        $service = $this->createService(status: WorkStatus::FORTHCOMING);

        $service->register($this->publication, 'imprint', $this->submission);

        self::assertSame(['create', 'metadata', 'persist'], $this->steps);
    }

    #[DataProvider('failureStages')]
    public function testCompensatesFailedRegistration(string $stage, array $expectedSteps): void
    {
        $failure = new RuntimeException('Registration failed');
        $service = $this->createService($stage, $failure);

        try {
            $service->register($this->publication, 'imprint', $this->submission);
            self::fail('The failure must be propagated.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
            self::assertSame($expectedSteps, $this->steps);
            self::assertNull($this->publication->getData('thothBookId'));
            self::assertNull($this->submission->getData('thothWorkId'));
        }
    }

    public static function failureStages(): array
    {
        return [
            'creation' => ['create', ['create']],
            'metadata' => ['metadata', ['create', 'metadata', 'delete']],
            'local persistence' => ['persist', ['create', 'metadata', 'persist', 'delete']],
        ];
    }

    public function testKeepsOriginalFailureAndRemoteIdWhenCompensationFails(): void
    {
        $failure = new RuntimeException('Local persistence failed');
        $cleanupFailure = new RuntimeException('Remote deletion failed');
        $service = $this->createService('persist', $failure, $cleanupFailure);

        try {
            $service->register($this->publication, 'imprint', $this->submission);
            self::fail('Incomplete compensation must be reported.');
        } catch (ThothRegistrationException $exception) {
            self::assertSame($failure, $exception->getPrevious());
            self::assertSame($cleanupFailure, $exception->getCompensationFailure());
            self::assertSame('work-id', $exception->getWorkId());
        }
    }

    #[DataProvider('chapterFailureStages')]
    public function testRemovesChaptersFromFailedRegistration(string $stage): void
    {
        $failure = new RuntimeException('Registration failed');
        $client = Mockery::mock(Client::class);
        $relations = $this->createWorkRelationService($client, $stage, $failure);
        $client->shouldReceive('deleteWork')->with('chapter-1')->once()->ordered();
        $client->shouldReceive('deleteWork')->with('chapter-2')->once()->ordered();
        $client->shouldReceive('deleteWork')->with('work-id')->once()->ordered();
        $service = $this->createService($stage, $failure, client: $client, workRelations: $relations);

        try {
            $service->register($this->publication, 'imprint', $this->submission);
            self::fail('The failure must be propagated.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception, $exception->getMessage());
        }
    }

    public static function chapterFailureStages(): array
    {
        return [
            'chapter metadata' => ['chapter metadata'],
            'chapter relation' => ['chapter relation'],
            'cover synchronization' => ['cover'],
        ];
    }

    public function testIdentifiesChapterOnThothRejectionAndStillCompensates(): void
    {
        $site = new Site();
        $site->setPrimaryLocale('es');
        $request = $this->createStub(Request::class);
        $request->method('getSite')->willReturn($site);
        Registry::set('request', $request);

        $failure = new QueryException(['message' => 'Unsupported file format'], statusCode: 200);
        $client = Mockery::mock(Client::class);
        $relations = $this->createWorkRelationService($client, 'chapter metadata', $failure);
        $client->shouldReceive('deleteWork')->with('chapter-1')->once()->ordered();
        $client->shouldReceive('deleteWork')->with('chapter-2')->once()->ordered();
        $client->shouldReceive('deleteWork')->with('work-id')->once()->ordered();
        $service = $this->createService('chapter metadata', $failure, client: $client, workRelations: $relations);

        try {
            $service->register($this->publication, 'imprint', $this->submission);
            self::fail('The chapter failure must be propagated.');
        } catch (ThothChapterRegistrationException $exception) {
            self::assertSame(2, $exception->chapterNumber);
            self::assertSame('Editorial journeys 2', $exception->chapterTitle);
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    public function testReportsFailedDeletionsAndContinuesCompensation(): void
    {
        $failure = new RuntimeException('Registration failed');
        $chapterCleanup = new RuntimeException('Chapter deletion failed');
        $bookCleanup = new RuntimeException('Book deletion failed');
        $client = Mockery::mock(Client::class);
        $relations = $this->createWorkRelationService($client, 'cover', $failure);
        $client->shouldReceive('deleteWork')->with('chapter-1')->once()->ordered()->andThrow($chapterCleanup);
        $client->shouldReceive('deleteWork')->with('chapter-2')->once()->ordered();
        $client->shouldReceive('deleteWork')->with('work-id')->once()->ordered()->andThrow($bookCleanup);
        $service = $this->createService('cover', $failure, client: $client, workRelations: $relations);

        try {
            $service->register($this->publication, 'imprint', $this->submission);
            self::fail('Incomplete compensation must be reported.');
        } catch (ThothRegistrationException $exception) {
            self::assertSame($failure, $exception->getPrevious());
            self::assertSame(
                ['chapter-1' => $chapterCleanup, 'work-id' => $bookCleanup],
                $exception->getCompensationFailures()
            );
            self::assertStringContainsString('chapter-1', $exception->getMessage());
            self::assertStringContainsString('work-id', $exception->getMessage());
        }
    }

    private function createWorkRelationService(
        Client $client,
        string $failedStage,
        RuntimeException $failure
    ): ThothWorkRelationService {
        $chapters = [];
        foreach ([1, 2] as $sequence) {
            $chapter = new Chapter();
            $chapter->setSequence($sequence);
            $chapter->setTitle([
                'es' => "Trayectorias editoriales {$sequence}",
                'en' => "Editorial journeys {$sequence}",
            ]);
            $chapters[] = $chapter;
        }
        $chapterResults = $this->createStub(DAOResultFactory::class);
        $chapterResults->method('toArray')->willReturn($chapters);
        $chapterDao = $this->createStub(ChapterDAO::class);
        $chapterDao->method('getByPublicationId')->willReturn($chapterResults);
        DAORegistry::registerDAO('ChapterDAO', $chapterDao);

        $client->shouldReceive('createWork')->times(3)->andReturn('work-id', 'chapter-1', 'chapter-2');
        $client->shouldReceive('createWorkRelation')->once()->andReturn('relation-1');
        if ($failedStage === 'chapter relation') {
            $client->shouldReceive('createWorkRelation')->once()->andThrow($failure);
        } elseif ($failedStage === 'cover') {
            $client->shouldReceive('createWorkRelation')->once()->andReturn('relation-2');
        }

        $source = $this->createStub(OmpMetadataSource::class);
        $source->method('getPublication')->willReturn($this->publication);
        $factory = $this->createStub(ThothChapterFactory::class);
        $factory->method('createFromChapter')->willReturn(new PatchWork());
        $titles = $this->createStub(ThothTitleService::class);
        if ($failedStage === 'chapter metadata') {
            $titles->method('registerByChapter')->willReturnCallback(
                static function ($chapter, string $chapterId) use ($failure): void {
                    if ($chapterId === 'chapter-2') {
                        throw $failure;
                    }
                }
            );
        }
        $chapterService = new ThothChapterService(
            $factory,
            new ThothChapterRepository($client),
            $this->createStub(ThothContributionService::class),
            $this->createStub(ThothPublicationService::class),
            $titles,
            $this->createStub(ThothAbstractService::class),
            $source
        );
        return new ThothWorkRelationService(new ThothWorkRelationRepository($client), $chapterService);
    }

    public function testEscapesWorkIdsInRollbackMessage(): void
    {
        $failure = new RuntimeException('Registration failed');
        $cleanupFailures = ['<chapter>' => new RuntimeException('Deletion failed')];
        $exception = new ThothRegistrationException('work-id', $failure, $cleanupFailures);

        self::assertStringContainsString('&lt;chapter&gt;', $exception->getMessage());
        self::assertSame($cleanupFailures, $exception->getCompensationFailures());
    }

    public function testRollsBackLocalWritesWhenPersistenceFails(): void
    {
        $connection = DB::connection();
        $table = 'thoth_registration_test_work_links';
        $connection->statement("CREATE TEMPORARY TABLE {$table} (work_id TEXT) ENGINE=InnoDB");
        $failure = new RuntimeException('Persistence failed after writing');
        $this->publication->setData('thothUploadFrontcover', false);
        $this->publication->setData('thothFrontcoverSha256', 'old-hash');
        $this->publication->setData('thothFrontcoverUrl', 'https://example.org/old-cover');
        $service = $this->createService(
            'persist',
            $failure,
            connection: $connection,
            persist: fn ($data) => $connection->table($table)->insert(['work_id' => $data['thothWorkId']]),
            syncCover: static function ($publication) use ($connection, $table): ?string {
                $publication->setData('thothUploadFrontcover', true);
                $publication->setData('thothFrontcoverSha256', 'new-hash');
                $publication->setData('thothFrontcoverUrl', 'https://example.org/new-cover');
                $connection->table($table)->insert(['work_id' => 'cover']);
                return null;
            }
        );

        try {
            $service->register($this->publication, 'imprint', $this->submission);
            self::fail('The persistence failure must be propagated.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
            self::assertSame(0, $connection->table($table)->count());
            self::assertFalse($this->publication->getData('thothUploadFrontcover'));
            self::assertSame('old-hash', $this->publication->getData('thothFrontcoverSha256'));
            self::assertSame('https://example.org/old-cover', $this->publication->getData('thothFrontcoverUrl'));
            self::assertSame(['create', 'metadata', 'persist', 'delete'], $this->steps);
        } finally {
            $connection->statement("DROP TEMPORARY TABLE {$table}");
        }
    }

    private function createService(
        ?string $failedStage = null,
        ?RuntimeException $failure = null,
        ?RuntimeException $cleanupFailure = null,
        string $status = WorkStatus::ACTIVE,
        ?ConnectionInterface $connection = null,
        ?\Closure $persist = null,
        ?Client $client = null,
        ?ThothWorkRelationService $workRelations = null,
        ?\Closure $syncCover = null,
        array $linkedSubmissionIds = []
    ): ThothBookRegistrationService {
        $recordStep = function (string $step) use ($failedStage, $failure): void {
            $this->steps[] = $step;
            if ($step === $failedStage) {
                throw $failure;
            }
        };
        $factory = $this->createMock(ThothBookFactory::class);
        $factory->method('createFromPublication')->willReturn(new PatchWork(['workStatus' => $status]));
        $repository = $this->createMock(ThothBookRepository::class);
        $repository->method('add')->willReturnCallback(function ($work) use ($recordStep) {
            self::assertSame(WorkStatus::FORTHCOMING, $work->getWorkStatus());
            $recordStep('create');
            return 'work-id';
        });
        $repository->expects($this->never())->method('edit');
        $repository->method('delete')->willReturnCallback(function ($id) use ($cleanupFailure) {
            self::assertSame('work-id', $id);
            $this->steps[] = 'delete';
            if ($cleanupFailure) {
                throw $cleanupFailure;
            }
        });
        $abstracts = $this->createMock(ThothAbstractService::class);
        $abstracts->method('registerByPublication')->willReturnCallback(
            function ($publication, $id, $locale) use ($recordStep) {
                self::assertSame($this->publication, $publication);
                self::assertSame('work-id', $id);
                self::assertSame('en', $locale);
                $recordStep('metadata');
            }
        );
        $frontcover = $this->createMock(ThothFrontcoverService::class);
        if ($failedStage === 'cover') {
            $frontcover->method('sync')->willThrowException($failure);
        } else {
            $frontcover->method('sync')->willReturnCallback($syncCover ?? static fn () => 'cover-warning');
        }
        $submissions = $this->createMock(SubmissionRepository::class);
        $submissions->method('get')->with(1, 5)->willReturn($this->submission);
        $submissions->method('getIdsBySetting')->willReturn(collect($linkedSubmissionIds));
        $submissions->method('edit')->willReturnCallback(function ($submission, $data) use ($recordStep, $persist) {
            self::assertSame($this->submission, $submission);
            self::assertSame(['thothWorkId' => 'work-id'], $data);
            if ($persist) {
                $persist($data);
            }
            $recordStep('persist');
        });
        if ($connection === null) {
            $connection = $this->createMock(ConnectionInterface::class);
            $presses = $this->createStub(Builder::class);
            $presses->method('where')->willReturnSelf();
            $presses->method('sharedLock')->willReturnSelf();
            $submissionsQuery = $this->createStub(Builder::class);
            $submissionsQuery->method('where')->willReturnSelf();
            $submissionsQuery->method('lockForUpdate')->willReturnSelf();
            $connection->method('table')->willReturnMap([
                ['presses', null, $presses],
                ['submissions', null, $submissionsQuery],
            ]);
            $connection->method('transaction')->willReturnCallback(fn ($callback) => $callback());
        }

        $metadataServices = [];
        foreach ([
            ThothContributionService::class,
            ThothLanguageService::class,
            ThothPublicationService::class,
            ThothReferenceService::class,
            ThothSubjectService::class,
        ] as $class) {
            $metadataServices[$class] = $this->createMock($class);
            $metadataServices[$class]->expects(
                in_array($failedStage, ['create', 'metadata'], true) ? $this->never() : $this->once()
            )->method('registerByPublication');
        }
        if ($workRelations === null) {
            $workRelations = $this->createMock(ThothWorkRelationService::class);
            $workRelations->expects(
                in_array($failedStage, ['create', 'metadata'], true) ? $this->never() : $this->once()
            )->method('registerByPublication');
        }

        return new ThothBookRegistrationService(
            $factory,
            $client === null ? $repository : new ThothBookRepository($client),
            $abstracts,
            $metadataServices[ThothContributionService::class],
            $metadataServices[ThothLanguageService::class],
            $metadataServices[ThothPublicationService::class],
            $metadataServices[ThothReferenceService::class],
            $metadataServices[ThothSubjectService::class],
            $this->createMock(ThothTitleService::class),
            $workRelations,
            $this->createMock(OmpMetadataSource::class),
            $frontcover,
            $submissions,
            $connection
        );
    }
}
