<?php

/**
 * @file plugins/generic/thoth/tests/classes/api/ThothEndpointTest.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothEndpointTest
 *
 * @ingroup plugins_generic_thoth_tests
 *
 * @brief Test class for the ThothEndpoint class
 */

namespace APP\plugins\generic\thoth\tests\classes\api;

require_once(__DIR__ . '/../../../vendor/autoload.php');

use APP\plugins\generic\thoth\classes\api\ThothEndpoint;
use APP\plugins\generic\thoth\classes\api\ThothRegistrationAuthorization;
use APP\plugins\generic\thoth\classes\api\ThothWriteAuthorization;
use APP\plugins\generic\thoth\classes\exceptions\ThothChapterRegistrationException;
use APP\plugins\generic\thoth\classes\exceptions\ThothRegistrationException;
use APP\plugins\generic\thoth\classes\notification\ThothNotification;
use APP\plugins\generic\thoth\classes\services\ThothMetadataSynchronizationService;
use APP\plugins\generic\thoth\classes\services\ThothWorkLinkService;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Mockery;
use PKP\core\PKPBaseController;
use PKP\core\PKPRequest;
use PKP\facades\Locale;
use PKP\handler\APIHandler;
use PKP\plugins\interfaces\HasAuthorizationPolicy;
use PKP\security\authorization\SubmissionAccessPolicy;
use PKP\security\Role;
use PKP\tests\PKPTestCase;
use ThothApi\Exception\QueryException;

class ThothEndpointTest extends PKPTestCase
{
    protected function getMockedRegistryKeys(): array
    {
        return ['request'];
    }

    protected function getMockedContainerKeys(): array
    {
        return [...parent::getMockedContainerKeys(), \APP\submission\Repository::class, \APP\publication\Repository::class];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('registrationFailures')]
    public function testRegistrationReportsRemoteCauseAndProtectsInternalDiagnostics(
        \Throwable $failure,
        int $expectedStatus,
        string $expectedMessage,
        bool $disableNotification = false,
        string $bookTitle = '',
        ?int $publicationId = null
    ): void {
        $publication = new \APP\publication\Publication();
        $publication->setData('title', $bookTitle);
        $submission = $this->createMock(\APP\submission\Submission::class);
        $submission->method('getCurrentPublication')->willReturn($publicationId === null
            ? $publication : new Publication());
        if ($publicationId !== null) {
            $publications = $this->createMock(\APP\publication\Repository::class);
            $publications->expects($this->once())->method('get')->with($publicationId, 123)->willReturn($publication);
            app()->instance(\APP\publication\Repository::class, $publications);
        }
        $submission->method('getId')->willReturn(123);
        $repository = $this->createMock(\APP\submission\Repository::class);
        $repository->method('get')->with(123)->willReturn($submission);
        app()->instance(\APP\submission\Repository::class, $repository);
        $request = $this->createMock(\APP\core\Request::class);
        $request->method('getContext')->willReturn(new \APP\press\Press());
        \PKP\core\Registry::set('request', $request);
        $input = \Illuminate\Http\Request::create('/123/register', 'PUT', [
            'thothImprintId' => 'imprint',
            'thothWorkType' => 'TEXTBOOK',
            'disableNotification' => $disableNotification,
            ...($publicationId === null ? [] : ['publicationId' => $publicationId]),
        ]);
        $route = new \Illuminate\Routing\Route('PUT', '{submissionId}/register', fn () => null);
        $route->bind($input);
        $input->setRouteResolver(fn () => $route);
        $bookService = $this->createMock(\APP\plugins\generic\thoth\classes\services\ThothBookService::class);
        $bookService->method('validate')->willReturn([]);
        $registrationService = $this->createMock(
            \APP\plugins\generic\thoth\classes\services\ThothBookRegistrationService::class
        );
        $registrationService->expects($this->once())->method('register')
            ->with($publication, 'imprint', $submission, 'TEXTBOOK')->willThrowException($failure);
        $notification = $this->createMock(\APP\plugins\generic\thoth\classes\notification\ThothNotification::class);
        $notification->expects($this->once())->method('notifyRegistrationError')
            ->with($request, $submission, $failure, $expectedMessage, $disableNotification);
        $unused = function () {
            self::fail('Unrelated services must not be resolved on registration failure.');
        };
        $endpoint = new ThothEndpoint(
            fn () => $bookService,
            fn () => $registrationService,
            $unused,
            $unused,
            $unused,
            $unused,
            $unused,
            $notification
        );

        $originalLocale = Locale::getFacadeRoot();
        $locale = clone $originalLocale;
        $locale->registerPath(__DIR__ . '/../../../locale');
        $locale->setLocale('en');
        Locale::swap($locale);
        try {
            $response = $endpoint->register($input);
        } finally {
            Locale::swap($originalLocale);
        }

        $expected = ['id' => 123, 'errors' => [$expectedMessage]];
        if ($expectedStatus === 500) {
            $expected['errorMessage'] = $expectedMessage;
        }
        self::assertSame($expectedStatus, $response->getStatusCode());
        self::assertSame($expected, $response->getData(true));
    }

    public function testRegistrationRejectsAVersionOutsideTheSubmission(): void
    {
        $submission = new Submission();
        $submission->setId(123);
        $submissions = $this->createMock(\APP\submission\Repository::class);
        $submissions->method('get')->with(123)->willReturn($submission);
        app()->instance(\APP\submission\Repository::class, $submissions);
        $publications = $this->createMock(\APP\publication\Repository::class);
        $publications->expects($this->once())->method('get')->with(456, 123)->willReturn(null);
        app()->instance(\APP\publication\Repository::class, $publications);
        $request = $this->createMock(\APP\core\Request::class);
        $request->method('getContext')->willReturn(new \APP\press\Press());
        \PKP\core\Registry::set('request', $request);
        $input = \Illuminate\Http\Request::create('/123/register', 'PUT', [
            'thothImprintId' => 'imprint',
            'publicationId' => 456,
        ]);
        $route = new \Illuminate\Routing\Route('PUT', '{submissionId}/register', fn () => null);
        $route->bind($input);
        $input->setRouteResolver(fn () => $route);
        $unused = fn () => self::fail('The request must be rejected before accessing Thoth.');
        $endpoint = new ThothEndpoint(
            $unused,
            $unused,
            $unused,
            $unused,
            $unused,
            $unused,
            $unused,
            $this->createMock(ThothNotification::class)
        );

        self::assertSame(404, $endpoint->register($input)->getStatusCode());
    }

    public static function registrationFailures(): array
    {
        $duplicate = new QueryException(
            ['message' => 'A work with this DOI already exists.'],
            'mutation { createWork { workId } }',
            null,
            null,
            200
        );
        $duplicateMessage = 'This DOI is already registered in Thoth.';
        $connectionMessage = 'There was a problem connecting to Thoth. Please try again later.';
        return [
            'duplicate DOI in the selected version' => [
                $duplicate, 400, 'Error registering the book Revised edition: ' . $duplicateMessage, true,
                'Revised edition', 456,
            ],
            'duplicate book DOI' => [
                $duplicate, 400, 'Error registering the book Research Methods: ' . $duplicateMessage, true,
                'Research Methods',
            ],
            'duplicate DOI in a book without a title' => [
                $duplicate, 400, 'Error registering the book: ' . $duplicateMessage,
            ],
            'duplicate chapter DOI' => [
                new ThothChapterRegistrationException(2, $duplicate, 'Editorial journeys'),
                400,
                'Error registering chapter Editorial journeys: ' . $duplicateMessage,
            ],
            'duplicate DOI in a chapter without a title' => [
                new ThothChapterRegistrationException(2, $duplicate),
                400,
                'Error registering chapter 2: ' . $duplicateMessage,
            ],
            'unsupported title format' => [new QueryException(
                ['message' => 'Unsupported file format'],
                'mutation { createTitle { titleId } }',
                null,
                null,
                200
            ), 400, 'Title: Thoth rejected the format of the submitted content.'],
            'unrecognized HTTP 200 error' => [new QueryException(
                ['message' => 'Private upstream diagnostic'],
                statusCode: 200
            ), 400, 'Thoth returned an error during registration.'],
            'timeout' => [
                new QueryException(['message' => 'Private network diagnostic']),
                400,
                $connectionMessage,
            ],
            'Thoth unavailable' => [
                new QueryException(['message' => 'Private upstream diagnostic'], statusCode: 503),
                400,
                $connectionMessage,
            ],
            'Thoth permission denied' => [
                new QueryException(['message' => 'Private upstream diagnostic'], statusCode: 403),
                400,
                'Thoth denied the registration request. Check the plugin credentials and permissions in Thoth.',
            ],
            'internal persistence failure' => [
                new \RuntimeException('Private database diagnostic'),
                500,
                'Registration in Thoth failed.',
            ],
            'cleanup failure after rejection' => [
                new ThothRegistrationException('private-work-id', $duplicate, [
                    'private-work-id' => new \RuntimeException('Private cleanup diagnostic'),
                ]),
                500,
                'Registration failed, and some records may remain in Thoth. Contact Thoth support before trying again.',
            ],
        ];
    }

    public function testEndpointProvidesSubmissionAccessPolicy(): void
    {
        $endpoint = $this->getMockBuilder(ThothEndpoint::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $args = [];

        $policies = $endpoint->getPolicies($this->createMock(PKPRequest::class), $args, []);

        self::assertInstanceOf(HasAuthorizationPolicy::class, $endpoint);
        self::assertCount(1, $policies);
        self::assertInstanceOf(SubmissionAccessPolicy::class, $policies[0]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('linkSynchronizationOutcomes')]
    public function testSynchronizesMetadataAfterLinking(
        bool $newLink,
        bool $syncFails,
        bool $publicationChanged = false
    ): void {
        $workId = '4538470c-d887-47a4-b288-dbc21690a338';
        $imprintId = '448fe919-9e84-4709-bf37-b9874e2bb4df';
        $submission = new Submission();
        $submission->setId(123);
        $submission->setData('contextId', 5);
        $publication = new Publication();
        $publication->setId($publicationChanged ? 457 : 456);
        $submission->setData('currentPublicationId', $publication->getId());
        $submission->setData('publications', [$publication]);
        $repository = $this->createMock(\APP\submission\Repository::class);
        $repository->expects(self::exactly($newLink ? 2 : 1))->method('get')->with(123, 5)->willReturn($submission);
        app()->instance(\APP\submission\Repository::class, $repository);
        $press = new \APP\press\Press();
        $press->setId(5);
        $request = $this->createMock(\APP\core\Request::class);
        $request->method('getContext')->willReturn($press);
        \PKP\core\Registry::set('request', $request);

        $input = \Illuminate\Http\Request::create('/123/publications/456/linkThothWork', 'PUT', [
            'workId' => $workId,
            'imprintId' => $imprintId,
        ]);
        $route = new \Illuminate\Routing\Route('PUT', '{submissionId}/publications/{publicationId}/linkThothWork', fn () => null);
        $route->bind($input);
        $input->setRouteResolver(fn () => $route);
        $linkService = $this->createMock(ThothWorkLinkService::class);
        $linkService->expects(self::once())->method('link')->with($submission, 456, $workId, $imprintId)
            ->willReturnCallback(static function () use ($newLink, $submission, $workId): bool {
                if ($newLink) {
                    $submission->setData('thothWorkId', $workId);
                }
                return $newLink;
            });
        $syncService = $this->createMock(ThothMetadataSynchronizationService::class);
        $sync = $syncService->expects($newLink && !$publicationChanged ? self::once() : self::never())->method('synchronize')
            ->with($publication, $workId);
        if ($syncFails) {
            $sync->willThrowException(new \RuntimeException('Remote synchronization failed'));
        } else {
            $sync->willReturn([]);
        }
        $notification = $this->createMock(ThothNotification::class);
        $notification->expects($newLink && !$syncFails && !$publicationChanged ? self::once() : self::never())
            ->method('notifySuccess');
        $unused = fn () => self::fail('An unrelated service was resolved.');
        $endpoint = new ThothEndpoint(
            $unused,
            $unused,
            fn () => $syncService,
            fn () => $linkService,
            $unused,
            $unused,
            $unused,
            $notification
        );

        $database = Mockery::mock(DatabaseManager::class);
        if ($newLink) {
            $query = $this->createStub(Builder::class);
            $query->method('where')->willReturnSelf();
            $query->method('lockForUpdate')->willReturnSelf();
            $database->shouldReceive('table')->once()->with('submissions')->andReturn($query);
            $database->shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        }
        $originalDatabase = DB::getFacadeRoot();
        $originalLocale = Locale::getFacadeRoot();
        $locale = clone $originalLocale;
        $locale->registerPath(__DIR__ . '/../../../locale');
        $locale->setLocale('en');
        Locale::swap($locale);
        DB::swap($database);
        try {
            $response = $endpoint->linkWork($input);
            $expected = ['status' => true];
            if ($syncFails || $publicationChanged) {
                $expected['warning'] = __('plugins.generic.thoth.link.synchronizationFailed');
            }
        } finally {
            DB::swap($originalDatabase);
            Locale::swap($originalLocale);
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($expected, $response->getData(true));
    }

    public static function linkSynchronizationOutcomes(): array
    {
        return [
            'initial link' => [true, false],
            'linked but synchronization fails' => [true, true],
            'linked but a new publication becomes current' => [true, false, true],
            'already linked' => [false, false],
        ];
    }

    public function testReadRoutesRequireSubmissionAccessAndWriteRoutesRequirePublicationEditPermission(): void
    {
        $endpoint = $this->getMockBuilder(ThothEndpoint::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $routes = [];
        $registrationRoles = [];
        $handler = $this->getMockBuilder(APIHandler::class)
            ->disableOriginalConstructor()->onlyMethods(['addRoute'])->getMock();
        $handler->method('addRoute')->willReturnCallback(
            function (...$arguments) use (&$routes, &$registrationRoles) {
                $routes[$arguments[3]] = $arguments[5] ?? null;
                if ($arguments[3] === 'thoth.register') {
                    $registrationRoles = $arguments[4];
                }
            }
        );

        $endpoint->addEndpoints(
            'APIHandler::endpoints::_submissions',
            $this->createMock(PKPBaseController::class),
            $handler
        );

        self::assertSame([
            'thoth.register',
            'thoth.linkWork',
            'thoth.workStatus',
            'thoth.unlinkWork',
            'thoth.synchronize',
            'thoth.featureVideo.form',
            'thoth.featureVideo.upload',
        ], array_keys($routes));
        foreach (['thoth.workStatus', 'thoth.featureVideo.form'] as $name) {
            self::assertSame($endpoint, $routes[$name], "Route {$name} must apply the submission access policy.");
        }
        self::assertSame([
            Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT,
        ], $registrationRoles);
        self::assertInstanceOf(ThothRegistrationAuthorization::class, $routes['thoth.register']);
        foreach (['thoth.unlinkWork', 'thoth.featureVideo.upload'] as $name) {
            self::assertEquals(
                new ThothWriteAuthorization(false),
                $routes[$name],
                "Route {$name} must require the core permission to edit the publication."
            );
        }
        self::assertEquals(new ThothWriteAuthorization(true), $routes['thoth.linkWork']);
        self::assertEquals(new ThothWriteAuthorization(true), $routes['thoth.synchronize']);
    }
}
