<?php

namespace APP\plugins\generic\thoth\tests\classes\services;

use APP\plugins\generic\thoth\classes\repositories\ThothPublicationFileUploadRepository;
use APP\plugins\generic\thoth\classes\services\ThothFileUploadService;
use GuzzleHttp\Client as OmpHttpClient;
use GuzzleHttp\Psr7\Utils as OmpPsr7Utils;
use PHPUnit\Framework\TestCase;
use ThothApi\GraphQL\Client as ThothClient;
use ThothApi\GraphQL\Schemas\File as ThothFile;
use ThothApi\GraphQL\Schemas\FileUploadResponse;
use ThothApi\GraphQL\Schemas\UploadRequestHeader;
use ThothOmp\Vendor\GuzzleHttp\Client;
use ThothOmp\Vendor\GuzzleHttp\Handler\MockHandler;
use ThothOmp\Vendor\GuzzleHttp\HandlerStack;
use ThothOmp\Vendor\GuzzleHttp\Middleware;
use ThothOmp\Vendor\GuzzleHttp\Psr7\Response;

require_once __DIR__ . '/../../../autoload.php';

class ThothHttpIsolationTest extends TestCase
{
    public function testGraphqlUsesTheThothTransportAfterTheOmpTransportHasLoaded(): void
    {
        $this->loadOmpTransport();

        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"data":{"__typename":"Query"}}'),
        ]));
        $handler->push(Middleware::history($history));
        $client = (new ThothClient(['handler' => $handler]))->setToken('fixture-token');

        self::assertSame(['__typename' => 'Query'], $client->rawQuery('{ __typename }'));
        self::assertSame('Bearer fixture-token', $history[0]['request']->getHeaderLine('Authorization'));
    }

    public function testPresignedUploadUsesTheThothTransportAfterTheOmpTransportHasLoaded(): void
    {
        $this->loadOmpTransport();

        $url = 'https://uploads.example.test/fixture?signature=fixture-signature';
        $handler = HandlerStack::create(new MockHandler([
            static function ($request, $options) use ($url): Response {
                self::assertSame('PUT', $request->getMethod());
                self::assertSame($url, (string) $request->getUri());
                self::assertSame('application/pdf', $request->getHeaderLine('Content-Type'));
                self::assertSame('', $request->getHeaderLine('Authorization'));
                self::assertSame('fixture contents', (string) $request->getBody());
                self::assertFalse($options['allow_redirects']);
                return new Response(200);
            },
        ]));
        $service = new class (new Client(['handler' => $handler])) extends ThothFileUploadService {
            protected function isSafeUploadUrl($url): bool
            {
                return true;
            }
        };

        $response = new FileUploadResponse([
            'fileUploadId' => 'upload-id',
            'uploadUrl' => $url,
            'uploadHeaders' => [new UploadRequestHeader(['name' => 'Content-Type', 'value' => 'application/pdf'])],
        ]);
        $file = new ThothFile(['fileId' => 'file-id']);
        $repository = $this->createMock(ThothPublicationFileUploadRepository::class);
        $repository->expects($this->once())->method('complete')->with('upload-id')->willReturn($file);

        $filePath = tempnam(sys_get_temp_dir(), 'thoth-http-test-');
        try {
            file_put_contents($filePath, 'fixture contents');
            self::assertSame($file, $service->upload($response, $filePath, $repository));
        } finally {
            unlink($filePath);
        }
    }

    public function testDefaultUploadClientUsesTheThothTransport(): void
    {
        $this->loadOmpTransport();

        $service = new class () extends ThothFileUploadService {
            public function httpClient(): Client
            {
                return $this->getHttpClient();
            }
        };

        self::assertInstanceOf(Client::class, $service->httpClient());
    }

    public function testComposerLoadsTheScopedHttpFunctionsAlongsideTheCoreFunctions(): void
    {
        $this->loadOmpTransport();

        self::assertTrue(function_exists('GuzzleHttp\\describe_type'));
        self::assertTrue(function_exists('ThothOmp\\Vendor\\GuzzleHttp\\describe_type'));
        self::assertTrue(function_exists('ThothOmp\\Vendor\\trigger_deprecation'));
    }

    private function loadOmpTransport(): void
    {
        $ompClient = new \ReflectionClass(OmpHttpClient::class);
        $ompUtils = new \ReflectionClass(OmpPsr7Utils::class);
        self::assertStringContainsString('/lib/pkp/lib/vendor/', $ompClient->getFileName());
        self::assertStringContainsString('/lib/pkp/lib/vendor/', $ompUtils->getFileName());
    }
}
