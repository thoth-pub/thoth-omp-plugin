<?php

require_once(__DIR__ . '/../../../vendor/autoload.php');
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
 * @see ThothBookRegistrationService
 *
 * @brief Test class for the ThothBookRegistrationService class
 */

use APP\core\Request;
use APP\monograph\Chapter;
use APP\monograph\ChapterDAO;
use APP\publication\Repository as PublicationRepository;
use Illuminate\Support\Facades\DB;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\db\DAOResultFactory;
use PKP\site\Site;
use ThothApi\Exception\QueryException;
use ThothApi\GraphQL\Client as ThothClient;
use ThothApi\GraphQL\Enums\WorkStatus;
use ThothApi\GraphQL\Inputs\PatchWork as ThothWork;

import('classes.publication.Publication');
import('plugins.generic.thoth.classes.factories.ThothChapterFactory');
import('plugins.generic.thoth.classes.repositories.ThothChapterRepository');
import('plugins.generic.thoth.classes.repositories.ThothWorkRelationRepository');
import('plugins.generic.thoth.classes.repositories.ThothWorkRepository');
import('plugins.generic.thoth.classes.services.ThothChapterService');
import('lib.pkp.tests.PKPTestCase');
import('plugins.generic.thoth.classes.factories.ThothBookFactory');
import('plugins.generic.thoth.classes.repositories.ThothBookRepository');
import('plugins.generic.thoth.classes.services.ThothAbstractService');
import('plugins.generic.thoth.classes.services.ThothBookRegistrationResult');
import('plugins.generic.thoth.classes.services.ThothBookRegistrationService');
import('plugins.generic.thoth.classes.services.ThothContributionService');
import('plugins.generic.thoth.classes.services.ThothFrontcoverService');
import('plugins.generic.thoth.classes.services.ThothLanguageService');
import('plugins.generic.thoth.classes.services.ThothPublicationService');
import('plugins.generic.thoth.classes.services.ThothReferenceService');
import('plugins.generic.thoth.classes.services.ThothSubjectService');
import('plugins.generic.thoth.classes.services.ThothTitleService');
import('plugins.generic.thoth.classes.services.ThothWorkRelationService');

class ThothBookRegistrationServiceTest extends PKPTestCase
{
    protected function getMockedRegistryKeys(): array
    {
        return ['request'];
    }

    protected function getMockedDAOs(): array
    {
        return ['ChapterDAO'];
    }

    protected function getMockedContainerKeys(): array
    {
        return [PublicationRepository::class];
    }

    public function testRegisterBookMetadataAndRelations()
    {
        $mockPublication = $this->makePublication();

        $mockFactory = $this->getMockBuilder(ThothBookFactory::class)
            ->setMethods(['createFromPublication'])
            ->getMock();
        $mockFactory->expects($this->once())
            ->method('createFromPublication')
            ->with($mockPublication)
            ->willReturn(new ThothWork());

        $mockRepository = $this->getMockBuilder(ThothBookRepository::class)
            ->setConstructorArgs([$this->getMockBuilder(ThothClient::class)->getMock()])
            ->setMethods(['add'])
            ->getMock();
        $mockRepository->expects($this->once())
            ->method('add')
            ->with($this->callback(function (ThothWork $work) {
                return $work->getWorkStatus() === WorkStatus::FORTHCOMING;
            }))
            ->willReturn('d8fa2e63-5513-45e5-84c1-e9c2d89f99d3');

        $mockAbstractService = $this->createMock(ThothAbstractService::class);
        $mockAbstractService->expects($this->once())->method('registerByPublication');

        $mockContributionService = $this->createMock(ThothContributionService::class);
        $mockContributionService->expects($this->once())->method('registerByPublication');

        $mockPublicationService = $this->createMock(ThothPublicationService::class);
        $mockPublicationService->expects($this->once())->method('registerByPublication');

        $mockLanguageService = $this->createMock(ThothLanguageService::class);
        $mockLanguageService->expects($this->once())->method('registerByPublication');

        $mockSubjectService = $this->createMock(ThothSubjectService::class);
        $mockSubjectService->expects($this->once())->method('registerByPublication');

        $mockReferenceService = $this->createMock(ThothReferenceService::class);
        $mockReferenceService->expects($this->once())->method('registerByPublication');

        $mockTitleService = $this->createMock(ThothTitleService::class);
        $mockTitleService->expects($this->once())->method('registerByPublication');

        $mockWorkRelationService = $this->createMock(ThothWorkRelationService::class);
        $mockWorkRelationService->expects($this->once())->method('registerByPublication');

        $mockFrontcoverService = $this->createMock(ThothFrontcoverService::class);
        $mockFrontcoverService->expects($this->once())
            ->method('sync')
            ->with($mockPublication, 'd8fa2e63-5513-45e5-84c1-e9c2d89f99d3')
            ->willReturn('plugins.generic.thoth.frontcover.unsupportedFormat');

        $service = new ThothBookRegistrationService(
            $mockFactory,
            $mockRepository,
            $mockAbstractService,
            $mockContributionService,
            $mockLanguageService,
            $mockPublicationService,
            $mockReferenceService,
            $mockSubjectService,
            $mockTitleService,
            $mockWorkRelationService,
            $mockFrontcoverService
        );

        $registrationResult = $service->register($mockPublication, 'f740cf4e-16d1-487c-9a92-615882a591e9');

        $this->assertInstanceOf(ThothBookRegistrationResult::class, $registrationResult);
        $this->assertSame('d8fa2e63-5513-45e5-84c1-e9c2d89f99d3', $registrationResult->getWorkId());
        $this->assertSame(
            'plugins.generic.thoth.frontcover.unsupportedFormat',
            $registrationResult->getWarning()
        );
    }

    public function testRegistersEveryBookAsForthcoming()
    {
        $firstBook = new ThothWork();
        $firstBook->setWorkStatus(WorkStatus::ACTIVE);

        $secondBook = new ThothWork();

        $mockPublication = $this->makePublication();

        $mockFactory = $this->getMockBuilder(ThothBookFactory::class)
            ->setMethods(['createFromPublication'])
            ->getMock();
        $mockFactory->expects($this->exactly(2))
            ->method('createFromPublication')
            ->with($mockPublication)
            ->willReturnOnConsecutiveCalls($firstBook, $secondBook);

        $mockRepository = $this->getMockBuilder(ThothBookRepository::class)
            ->setConstructorArgs([$this->getMockBuilder(ThothClient::class)->getMock()])
            ->setMethods(['add', 'edit'])
            ->getMock();
        $mockRepository->expects($this->exactly(2))
            ->method('add')
            ->with($this->callback(function (ThothWork $work) {
                return $work->getWorkStatus() === WorkStatus::FORTHCOMING;
            }))
            ->willReturnOnConsecutiveCalls(
                'first-work-id',
                'second-work-id'
            );
        $mockRepository->expects($this->never())
            ->method('edit');

        $service = new ThothBookRegistrationService(
            $mockFactory,
            $mockRepository,
            $this->createMock(ThothAbstractService::class),
            $this->createMock(ThothContributionService::class),
            $this->createMock(ThothLanguageService::class),
            $this->createMock(ThothPublicationService::class),
            $this->createMock(ThothReferenceService::class),
            $this->createMock(ThothSubjectService::class),
            $this->createMock(ThothTitleService::class),
            $this->createMock(ThothWorkRelationService::class)
        );

        $firstRegistrationResult = $service->register($mockPublication, 'f740cf4e-16d1-487c-9a92-615882a591e9');
        $secondRegistrationResult = $service->register($mockPublication, 'f740cf4e-16d1-487c-9a92-615882a591e9');

        $this->assertSame('first-work-id', $firstRegistrationResult->getWorkId());
        $this->assertSame('second-work-id', $secondRegistrationResult->getWorkId());
    }

    /** @dataProvider chapterFailureStages */
    public function testRollsBackTrackedWorks(string $stage, bool $chapterFailure): void
    {
        $site = new Site();
        $site->setPrimaryLocale('es');
        $request = $this->createStub(Request::class);
        $request->method('getSite')->willReturn($site);
        Registry::set('request', $request);

        $failure = new QueryException(['message' => 'Registration failed']);
        $publication = $this->makePublication();
        $deleted = [];
        $service = $this->makeServiceWithChapters($publication, $stage, $failure, $deleted);

        try {
            $service->register($publication, 'imprint');
            self::fail('The registration error must be propagated.');
        } catch (QueryException | ThothChapterRegistrationException $exception) {
            if ($chapterFailure) {
                self::assertInstanceOf(ThothChapterRegistrationException::class, $exception);
                self::assertSame(2, $exception->chapterNumber);
                self::assertSame('Research methods 2', $exception->chapterTitle);
                self::assertSame($failure, $exception->getPrevious());
            } else {
                self::assertSame($failure, $exception);
            }
            self::assertSame(['chapter-1', 'chapter-2', 'book'], $deleted);
            self::assertSame('previous-book', $publication->getData('thothBookId'));
        }
    }

    public static function chapterFailureStages(): array
    {
        return [
            'chapter metadata' => ['metadata', true],
            'chapter relation' => ['relation', true],
            'cover synchronization' => ['cover', false],
        ];
    }

    public function testEscapesWorkIdsInRollbackMessage(): void
    {
        $failure = new RuntimeException('Registration failed');
        $cleanupFailures = ['<chapter>' => new RuntimeException('Deletion failed')];
        $exception = new ThothRegistrationException($failure, $cleanupFailures);

        self::assertStringContainsString('&lt;chapter&gt;', $exception->getMessage());
        self::assertSame($cleanupFailures, $exception->getCompensationFailures());
    }

    public function testRollsBackLocalWriteAndRemoteWorksWhenSavingTheLinkFails(): void
    {
        $failure = new RuntimeException('Local write failed');
        $publication = $this->makePublication();
        $deleted = [];
        $db = DB::connection();
        $table = 'thoth_registration_test_work_links';
        $db->statement("CREATE TEMPORARY TABLE {$table} (work_id VARCHAR(36))");
        $cover = $this->createStub(ThothFrontcoverService::class);
        $cover->method('sync')->willReturnCallback(static function ($publication) use ($db, $table): ?string {
            $publication->setData('thothUploadFrontcover', true);
            $publication->setData('thothFrontcoverSha256', 'new-hash');
            $publication->setData('thothFrontcoverUrl', 'https://example.org/new-cover');
            $db->table($table)->insert(['work_id' => 'cover']);
            return null;
        });
        $service = $this->makeServiceWithChapters($publication, 'persistence', $failure, $deleted, [], $cover);

        try {
            $service->register($publication, 'imprint', static function ($workId) use ($db, $table, $failure): void {
                $db->table($table)->insert(['work_id' => $workId]);
                throw $failure;
            });
            self::fail('The local write error must be propagated.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
            self::assertSame(0, $db->table($table)->count());
            self::assertSame(['chapter-1', 'chapter-2', 'book'], $deleted);
            self::assertSame('previous-book', $publication->getData('thothBookId'));
            self::assertFalse($publication->getData('thothUploadFrontcover'));
            self::assertSame('old-hash', $publication->getData('thothFrontcoverSha256'));
            self::assertSame('https://example.org/old-cover', $publication->getData('thothFrontcoverUrl'));
        } finally {
            $db->statement("DROP TABLE {$table}");
        }
    }

    public function testReportsFailedDeletesAndContinuesRollback(): void
    {
        $failure = new QueryException(['message' => 'Registration failed']);
        $chapterCleanup = new RuntimeException('Chapter deletion failed');
        $bookCleanup = new RuntimeException('Book deletion failed');
        $publication = $this->makePublication();
        $deleted = [];
        $deletionFailures = ['chapter-1' => $chapterCleanup, 'book' => $bookCleanup];
        $service = $this->makeServiceWithChapters($publication, 'cover', $failure, $deleted, $deletionFailures);

        try {
            $service->register($publication, 'imprint');
            self::fail('Incomplete rollback must be reported.');
        } catch (ThothRegistrationException $exception) {
            self::assertSame($failure, $exception->getPrevious());
            self::assertSame($deletionFailures, $exception->getCompensationFailures());
            self::assertSame(['chapter-1', 'chapter-2', 'book'], $deleted);
            self::assertStringContainsString('chapter-1, book', $exception->getMessage());
        }
    }

    private function makePublication(): Publication
    {
        $publication = new Publication();
        $publication->setId(1);
        $publication->setData('locale', 'en_US');
        $publication->setData('thothBookId', 'previous-book');
        $publication->setData('thothUploadFrontcover', false);
        $publication->setData('thothFrontcoverSha256', 'old-hash');
        $publication->setData('thothFrontcoverUrl', 'https://example.org/old-cover');
        return $publication;
    }

    private function makeServiceWithChapters(
        Publication $publication,
        string $stage,
        Throwable $failure,
        array &$deleted,
        array $deletionFailures = [],
        ?ThothFrontcoverService $cover = null
    ): ThothBookRegistrationService {
        $chapters = [];
        foreach ([1, 2] as $sequence) {
            $chapter = new Chapter();
            $chapter->setSequence($sequence);
            $chapter->setData('title', [
                'es' => "Métodos de investigación {$sequence}",
                'en' => "Research methods {$sequence}",
            ]);
            $chapter->setData('publicationId', $publication->getId());
            $chapters[] = $chapter;
        }
        $chapterResults = $this->createStub(DAOResultFactory::class);
        $chapterResults->method('toArray')->willReturn($chapters);
        $chapterDao = $this->createStub(ChapterDAO::class);
        $chapterDao->method('getByPublicationId')->willReturn($chapterResults);
        DAORegistry::registerDAO('ChapterDAO', $chapterDao);

        $publicationRepository = $this->createStub(PublicationRepository::class);
        $publicationRepository->method('get')->willReturn($publication);
        app()->instance(PublicationRepository::class, $publicationRepository);

        $client = $this->createStub(ThothClient::class);
        $workIds = ['book', 'chapter-1', 'chapter-2'];
        $relations = 0;
        $client->method('__call')->willReturnCallback(
            static function ($operation, $args) use (
                $stage,
                $failure,
                $deletionFailures,
                &$workIds,
                &$relations,
                &$deleted
            ) {
                if ($operation === 'createWork') {
                    return array_shift($workIds);
                }
                if ($operation === 'deleteWork') {
                    $workId = $args[0];
                    $deleted[] = $workId;
                    if (isset($deletionFailures[$workId])) {
                        throw $deletionFailures[$workId];
                    }
                    return $workId;
                }

                self::assertSame('createWorkRelation', $operation);
                if (++$relations === 2 && $stage === 'relation') {
                    throw $failure;
                }
                return 'relation-' . $relations;
            }
        );

        $titles = $this->createStub(ThothTitleService::class);
        if ($stage === 'metadata') {
            $titles->method('registerByChapter')->willReturnCallback(
                static function ($chapter, $chapterId) use ($failure): void {
                    if ($chapterId === 'chapter-2') {
                        throw $failure;
                    }
                }
            );
        }
        $abstracts = $this->createStub(ThothAbstractService::class);
        $contributions = $this->createStub(ThothContributionService::class);
        $formats = $this->createStub(ThothPublicationService::class);
        $chapterFactory = $this->createStub(ThothChapterFactory::class);
        $chapterFactory->method('createFromChapter')->willReturn(new ThothWork());
        $chapterService = new ThothChapterService(
            $chapterFactory,
            new ThothChapterRepository($client),
            $contributions,
            $formats,
            $titles,
            $abstracts
        );
        $bookFactory = $this->createStub(ThothBookFactory::class);
        $bookFactory->method('createFromPublication')->willReturn(new ThothWork());
        $cover = $cover ?? $this->createStub(ThothFrontcoverService::class);
        if ($stage === 'cover') {
            $cover->method('sync')->willThrowException($failure);
        }
        return new ThothBookRegistrationService(
            $bookFactory,
            new ThothWorkRepository($client),
            $abstracts,
            $contributions,
            $this->createStub(ThothLanguageService::class),
            $formats,
            $this->createStub(ThothReferenceService::class),
            $this->createStub(ThothSubjectService::class),
            $titles,
            new ThothWorkRelationService(new ThothWorkRelationRepository($client), $chapterService),
            $cover
        );
    }
}
