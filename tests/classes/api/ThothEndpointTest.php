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
use APP\plugins\generic\thoth\classes\api\ThothWriteAuthorization;
use APP\plugins\generic\thoth\classes\exceptions\ThothChapterRegistrationException;
use APP\plugins\generic\thoth\classes\exceptions\ThothRegistrationException;
use PKP\core\PKPBaseController;
use PKP\core\PKPRequest;
use PKP\facades\Locale;
use PKP\handler\APIHandler;
use PKP\plugins\interfaces\HasAuthorizationPolicy;
use PKP\security\authorization\SubmissionAccessPolicy;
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
        return [...parent::getMockedContainerKeys(), \APP\submission\Repository::class];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('registrationFailures')]
    public function testRegistrationReportsRemoteCauseAndProtectsInternalDiagnostics(
        \Throwable $failure,
        int $expectedStatus,
        string $expectedMessage,
        bool $disableNotification = false,
        string $bookTitle = ''
    ): void {
        $publication = new \APP\publication\Publication();
        $publication->setData('title', $bookTitle);
        $submission = $this->createMock(\APP\submission\Submission::class);
        $submission->method('getCurrentPublication')->willReturn($publication);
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

    public function testReadRoutesRequireSubmissionAccessAndWriteRoutesRequirePublicationEditPermission(): void
    {
        $endpoint = $this->getMockBuilder(ThothEndpoint::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $routes = [];
        $handler = $this->getMockBuilder(APIHandler::class)
            ->disableOriginalConstructor()->onlyMethods(['addRoute'])->getMock();
        $handler->method('addRoute')->willReturnCallback(
            function (...$arguments) use (&$routes) {
                $routes[$arguments[3]] = $arguments[5] ?? null;
            }
        );

        $endpoint->addEndpoints(
            'APIHandler::endpoints::_submissions',
            $this->createMock(PKPBaseController::class),
            $handler
        );

        self::assertSame([
            'thoth.register',
            'thoth.workStatus',
            'thoth.unlinkWork',
            'thoth.synchronize',
            'thoth.featureVideo.form',
            'thoth.featureVideo.upload',
        ], array_keys($routes));
        foreach (['thoth.workStatus', 'thoth.featureVideo.form'] as $name) {
            self::assertSame($endpoint, $routes[$name], "Route {$name} must apply the submission access policy.");
        }
        foreach (['thoth.register', 'thoth.unlinkWork', 'thoth.featureVideo.upload'] as $name) {
            self::assertEquals(
                new ThothWriteAuthorization(false),
                $routes[$name],
                "Route {$name} must require the core permission to edit the publication."
            );
        }
        self::assertEquals(new ThothWriteAuthorization(true), $routes['thoth.synchronize']);
    }
}
