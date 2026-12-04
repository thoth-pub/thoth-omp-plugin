<?php

namespace APP\plugins\generic\thoth\tests\classes\handlers\fileUpload;

use APP\monograph\Chapter;
use APP\monograph\ChapterDAO;
use APP\plugins\generic\thoth\classes\handlers\fileUpload\form\UploadThothPublicationFileForm;
use APP\publication\Publication;
use APP\publication\Repository;
use PKP\db\DAORegistry;
use PKP\db\DAOResultFactory;
use PKP\tests\PKPTestCase;

class UploadThothPublicationFileFormTest extends PKPTestCase
{
    public function testBookAndChapterWithTheSameIdHaveDistinctUploadOptions(): void
    {
        $publication = $this->createStub(Publication::class);
        $publication->method('getId')->willReturn(42);
        $publication->method('getStoredPubId')->with('doi')->willReturn('10.1234/book');
        $chapter = $this->createStub(Chapter::class);
        $chapter->method('getId')->willReturn(42);
        $chapter->method('getStoredPubId')->with('doi')->willReturn('10.1234/chapter');

        $publications = $this->createStub(Repository::class);
        $publications->method('get')->with(42)->willReturn($publication);
        $previousPublications = app(Repository::class);
        app()->instance(Repository::class, $publications);
        $chapters = $this->createStub(DAOResultFactory::class);
        $chapters->method('toAssociativeArray')->willReturn([42 => $chapter]);
        $chapterDao = $this->createStub(ChapterDAO::class);
        $chapterDao->method('getByPublicationId')->with(42)->willReturn($chapters);
        $previousChapterDao = DAORegistry::registerDAO('ChapterDAO', $chapterDao);

        try {
            $form = new UploadThothPublicationFileForm(null, 1, 42, 5, 'book-work-id');
            $form->initData();

            $options = $form->getData('submissionComponents');
            self::assertSame(['book', 'chapter-42'], array_column($options, 'id'));
            self::assertSame([true, false], array_column($options, 'selected'));
        } finally {
            app()->instance(Repository::class, $previousPublications);
            DAORegistry::registerDAO('ChapterDAO', $previousChapterDao);
        }
    }
}
