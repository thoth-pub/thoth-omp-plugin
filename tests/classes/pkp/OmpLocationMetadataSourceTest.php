<?php

/**
 * @file plugins/generic/thoth/tests/classes/pkp/OmpLocationMetadataSourceTest.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OmpLocationMetadataSourceTest
 *
 * @ingroup plugins_generic_thoth_tests
 *
 * @brief Tests OMP metadata retrieval for Thoth locations
 */

namespace APP\plugins\generic\thoth\tests\classes\pkp;

require_once(__DIR__ . '/../../../vendor/autoload.php');

use APP\plugins\generic\thoth\classes\factories\ThothLocationFactory;
use APP\publication\Repository as PublicationRepository;
use APP\submission\Repository as SubmissionRepository;
use Mockery;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\tests\PKPTestCase;
use ThothApi\GraphQL\Enums\LocationPlatform;
use ThothApi\GraphQL\Inputs\PatchLocation as ThothLocation;

class OmpLocationMetadataSourceTest extends PKPTestCase
{
    protected array $mocks = [];
    protected function getMockedContainerKeys(): array
    {
        return [...parent::getMockedContainerKeys(), SubmissionRepository::class, PublicationRepository::class];
    }

    protected function getMockedDAOs(): array
    {
        return ['PressDAO'];
    }

    protected function getMockedRegistryKeys(): array
    {
        return ['request'];
    }

    private function setUpMockEnvironment(int $currentPublicationId = 99)
    {
        $publicationRepoMock = Mockery::mock(app(PublicationRepository::class))
            ->makePartial()
            ->shouldReceive('get')
            ->withAnyArgs()
            ->andReturn(
                Mockery::mock(\APP\publication\Publication::class)
                    ->shouldReceive('getData')
                    ->with('submissionId')
                    ->andReturn(12)
                    ->shouldReceive('getId')
                    ->andReturn(99)
                    ->getMock()
            )
            ->getMock();
        app()->instance(PublicationRepository::class, $publicationRepoMock);

        $submissionRepoMock = Mockery::mock(app(SubmissionRepository::class))
            ->makePartial()
            ->shouldReceive('get')
            ->withAnyArgs()
            ->andReturn(
                Mockery::mock(\APP\submission\Submission::class)
                    ->shouldReceive('getData')
                    ->with('contextId')
                    ->andReturn(99)
                    ->shouldReceive('getData')
                    ->with('currentPublicationId')
                    ->andReturn($currentPublicationId)
                    ->shouldReceive('getId')
                    ->andReturn(12)
                    ->shouldReceive('getBestId')
                    ->withAnyArgs()
                    ->andReturn(12)
                    ->getMock()
            )
            ->getMock();
        app()->instance(SubmissionRepository::class, $submissionRepoMock);

        $mockContext = $this->getMockBuilder(\APP\press\Press::class)
            ->onlyMethods(['getData', 'getPath'])
            ->getMock();
        $mockContext->expects($this->any())
            ->method('getData')
            ->willReturnMap([
                ['contextId', null, 99],
            ]);
        $mockContext->expects($this->any())
            ->method('getPath')
            ->willReturn('press');

        $mockContextDao = $this->getMockBuilder(\APP\press\PressDAO::class)
            ->onlyMethods(['getById'])
            ->getMock();
        $mockContextDao->expects($this->any())
            ->method('getById')
            ->willReturn($mockContext);
        DAORegistry::registerDAO('PressDAO', $mockContextDao);

        $mockRequest = $this->getMockBuilder(\APP\core\Request::class)
            ->onlyMethods(['getDispatcher'])
            ->getMock();

        $mockDispatcher = $this->getMockBuilder(\PKP\core\Dispatcher::class)
            ->onlyMethods(['url'])
            ->getMock();
        $versionPath = $currentPublicationId === 99 ? [12] : [12, 'version', 99];
        $urlPath = implode('/', $versionPath);
        $mockDispatcher->expects($this->any())
            ->method('url')
            ->willReturnMap([
                [
                    $mockRequest,
                    ROUTE_PAGE,
                    'press',
                    'catalog',
                    'book',
                    $versionPath,
                    null,
                    null,
                    false,
                    null,
                    "https://omp.publicknowledgeproject.org/press/catalog/book/{$urlPath}"
                ],
                [
                    $mockRequest,
                    ROUTE_PAGE,
                    'press',
                    'catalog',
                    'view',
                    [...$versionPath, 1, 1],
                    null,
                    null,
                    false,
                    null,
                    "https://omp.publicknowledgeproject.org/press/catalog/view/{$urlPath}/1/1"
                ]
            ]);

        $mockRequest->expects($this->any())
            ->method('getDispatcher')
            ->willReturn($mockDispatcher);
        Registry::set('request', $mockRequest);

        $mockPubFormat = $this->getMockBuilder(\APP\publicationFormat\PublicationFormat::class)
            ->onlyMethods(['getData', 'getBestId'])
            ->getMock();
        $mockPubFormat->expects($this->any())
            ->method('getData')
            ->willReturnMap([
                ['publicationId', null, 99],
                ['urlRemote', null, null],
            ]);
        $mockPubFormat->expects($this->any())
            ->method('getBestId')
            ->willReturn(1);

        $this->mocks = [];
        $this->mocks['publicationFormat'] = $mockPubFormat;
    }

    public function testCreateThothLocationFromPublicationFormat()
    {
        $this->setUpMockEnvironment();

        $mockPubFormat = $this->mocks['publicationFormat'];
        $fileId = 1;

        $factory = new ThothLocationFactory();
        $source = new \APP\plugins\generic\thoth\classes\pkp\OmpMetadataSource(
            \APP\facades\Repo::submission(),
            \APP\facades\Repo::publication(),
            \APP\core\Application::getContextDAO(),
            \PKP\db\DAORegistry::getDAO('PublicationFormatDAO'),
            \APP\core\Application::get()->getRequest()
        );
        $thothLocation = $factory->create($source->getLocationContext($mockPubFormat, $fileId));

        $this->assertEquals(new ThothLocation([
            'landingPage' => 'https://omp.publicknowledgeproject.org/press/catalog/book/12',
            'fullTextUrl' => 'https://omp.publicknowledgeproject.org/press/catalog/view/12/1/1',
            'locationPlatform' => LocationPlatform::OTHER
        ]), $thothLocation);
    }

    public function testLocationUrlsPointToTheVersionThatOwnsTheFormat(): void
    {
        $this->setUpMockEnvironment(currentPublicationId: 77);
        $source = new \APP\plugins\generic\thoth\classes\pkp\OmpMetadataSource(
            \APP\facades\Repo::submission(),
            \APP\facades\Repo::publication(),
            \APP\core\Application::getContextDAO(),
            \PKP\db\DAORegistry::getDAO('PublicationFormatDAO'),
            \APP\core\Application::get()->getRequest()
        );

        self::assertSame([
            'landingPage' => 'https://omp.publicknowledgeproject.org/press/catalog/book/12/version/99',
            'fullTextUrl' => 'https://omp.publicknowledgeproject.org/press/catalog/view/12/version/99/1/1',
        ], $source->getLocationContext($this->mocks['publicationFormat'], 1));
    }

    public function testCreateThothLocationOmitsEmptyOptionalMetadata()
    {
        $this->setUpMockEnvironment();

        $factory = new ThothLocationFactory();
        $source = new \APP\plugins\generic\thoth\classes\pkp\OmpMetadataSource(
            \APP\facades\Repo::submission(),
            \APP\facades\Repo::publication(),
            \APP\core\Application::getContextDAO(),
            \PKP\db\DAORegistry::getDAO('PublicationFormatDAO'),
            \APP\core\Application::get()->getRequest()
        );
        $data = $factory->create($source->getLocationContext($this->mocks['publicationFormat']))->getAllData();

        $this->assertArrayNotHasKey('fullTextUrl', $data);
    }
}
