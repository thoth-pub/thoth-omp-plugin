<?php

namespace APP\plugins\generic\thoth\tests\classes\handlers\pages;

require_once(__DIR__ . '/../../../../autoload.php');

use APP\core\Request;
use APP\monograph\Chapter;
use APP\monograph\ChapterDAO;
use APP\plugins\generic\thoth\classes\container\ThothContainer;
use APP\plugins\generic\thoth\classes\handlers\pages\ThothCatalogFilesHandler;
use APP\plugins\generic\thoth\classes\repositories\ThothChapterRepository;
use APP\plugins\generic\thoth\classes\repositories\ThothPublicationRepository;
use APP\plugins\generic\thoth\classes\services\ThothCatalogFilesCacheService;
use APP\press\Press;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\db\DAOResultFactory;
use PKP\doi\Doi;
use PKP\tests\PKPTestCase;
use ThothApi\GraphQL\Schemas\File as ThothFile;

class ThothCatalogFilesHandlerTest extends PKPTestCase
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
        return [\APP\submission\Repository::class, \APP\publication\Repository::class];
    }

    #[DataProvider('downloadScenarios')]
    public function testCatalogRetriesIncompleteDownloadsAndCachesCompleteResults(string $failure): void
    {
        $press = new Press();
        $press->setId(98);
        $request = $this->createStub(Request::class);
        $request->method('getContext')->willReturn($press);
        $request->method('getUserVar')->willReturnMap([['submissionId', 10], ['publicationId', 20]]);
        Registry::set('request', $request);

        $submission = new Submission();
        $submission->setId(10);
        $submission->setData('contextId', 98);
        $submission->setData('thothWorkId', 'book');
        $submissions = $this->createStub(\APP\submission\Repository::class);
        $submissions->method('get')->willReturn($submission);
        app()->instance(\APP\submission\Repository::class, $submissions);

        $publication = new Publication();
        $publication->setId(20);
        $publication->setData('submissionId', 10);
        $publication->setData('status', STATUS_PUBLISHED);
        $publications = $this->createStub(\APP\publication\Repository::class);
        $publications->method('get')->willReturn($publication);
        app()->instance(\APP\publication\Repository::class, $publications);

        $chapter = new Chapter();
        $chapter->setId(30);
        $doi = new Doi();
        $doi->setData('doi', '10.1234/chapter');
        $chapter->setData('doiObject', $doi);
        $chapterRows = $this->createStub(DAOResultFactory::class);
        $chapterRows->method('toAssociativeArray')->willReturn($failure === 'none' ? [] : [30 => $chapter]);
        $chapters = $this->createStub(ChapterDAO::class);
        $chapters->method('getByPublicationId')->willReturn($chapterRows);
        DAORegistry::registerDAO('ChapterDAO', $chapters);

        $chapterRepository = $this->createStub(ThothChapterRepository::class);
        $chapterRepository->method('getByDoi')->willReturn('chapter');
        $failed = false;
        $fileRepository = $this->createMock(ThothPublicationRepository::class);
        $fileRepository->expects($this->exactly($failure === 'none' ? 1 : 4))->method('getFilesByWorkId')
            ->willReturnCallback(function ($workId) use ($failure, &$failed) {
                if ($workId === $failure && !$failed) {
                    $failed = true;
                    throw new \RuntimeException('Thoth temporarily unavailable');
                }

                if ($failure === 'none') {
                    return [];
                }

                return [new ThothFile([
                    'objectKey' => $workId . '.pdf',
                    'cdnUrl' => 'https://thoth.example/' . $workId . '.pdf',
                ])];
            });
        $container = ThothContainer::getInstance(98);
        $originalChapterBinding = $container->backup('chapterRepository');
        $originalFileBinding = $container->backup('publicationRepository');
        $container->singleton('chapterRepository', fn () => $chapterRepository);
        $container->singleton('publicationRepository', fn () => $fileRepository);
        $originalCache = Cache::getFacadeRoot();
        Cache::swap(new CacheRepository(new ArrayStore()));

        try {
            $handler = new ThothCatalogFilesHandler();
            $first = $handler->catalogFiles([], $request)->getContent();
            $cache = new ThothCatalogFilesCacheService();
            if ($failure === 'none') {
                self::assertSame(['monograph' => [], 'chapters' => []], $first);
                self::assertSame($first, $cache->get(20));
            } else {
                self::assertFalse($first['cacheable']);
                self::assertCount($failure === 'book' ? 0 : 1, $first['monograph']);
                self::assertCount($failure === 'chapter' ? 0 : 1, $first['chapters']);
                self::assertNull($cache->get(20));
            }

            $second = $handler->catalogFiles([], $request)->getContent();
            if ($failure !== 'none') {
                self::assertSame('book.pdf', $second['monograph'][0]['label']);
                self::assertSame('chapter.pdf', $second['chapters'][30][0]['label']);
            }
            self::assertSame($second, $cache->get(20));
        } finally {
            Cache::swap($originalCache);
            $container->singleton('chapterRepository', $originalChapterBinding);
            $container->singleton('publicationRepository', $originalFileBinding);
        }
    }

    public static function downloadScenarios(): array
    {
        return [
            'book read fails' => ['book'],
            'chapter read fails' => ['chapter'],
            'book legitimately has no downloads' => ['none'],
        ];
    }
}
