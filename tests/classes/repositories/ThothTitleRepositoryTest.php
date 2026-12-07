<?php

/**
 * @file plugins/generic/thoth/tests/classes/repositories/ThothTitleRepositoryTest.php
 *
 * Copyright (c) 2024-2025 Lepidus Tecnologia
 * Copyright (c) 2024-2025 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothTitleRepositoryTest
 * @ingroup plugins_generic_thoth_tests
 * @see ThothTitleRepository
 *
 * @brief Test class for the ThothTitleRepository class
 */

require_once(__DIR__ . '/../../../autoload.php');

use ThothOmp\Vendor\GuzzleHttp\Handler\MockHandler;
use ThothOmp\Vendor\GuzzleHttp\HandlerStack;
use ThothOmp\Vendor\GuzzleHttp\Middleware;
use ThothOmp\Vendor\GuzzleHttp\Psr7\Response;
use ThothApi\GraphQL\Client as ThothClient;
use ThothApi\GraphQL\Enums\MarkupFormat;
use ThothApi\GraphQL\Inputs\NewTitle;
use ThothApi\GraphQL\Inputs\PatchTitle as ThothTitle;

import('lib.pkp.tests.PKPTestCase');
import('plugins.generic.thoth.classes.repositories.ThothTitleRepository');

class ThothTitleRepositoryTest extends PKPTestCase
{
    public function testNewThothTitle()
    {
        $data = [
            'workId' => 'e4b7d5af-1b5c-47cc-9382-c5b3f67972a8',
            'localeCode' => 'EN',
            'fullTitle' => 'My book title: My subtitle',
            'title' => 'My book title',
            'subtitle' => 'My subtitle',
            'canonical' => true,
        ];

        $mockThothClient = $this->getMockBuilder(ThothClient::class)->getMock();
        $repository = new ThothTitleRepository($mockThothClient);

        $thothTitle = $repository->new($data);

        $this->assertInstanceOf(ThothTitle::class, $thothTitle);
        $this->assertSame($data, $thothTitle->getAllData());
    }

    public function testAddTitle()
    {
        $thothTitle = new ThothTitle([
            'workId' => 'e4b7d5af-1b5c-47cc-9382-c5b3f67972a8',
            'localeCode' => 'EN',
            'fullTitle' => 'My book title: My subtitle',
            'title' => 'My book title',
            'subtitle' => 'My subtitle',
            'canonical' => true,
        ]);

        $mockThothClient = $this->getMockBuilder(ThothClient::class)
            ->setMethods(['createTitle'])
            ->getMock();
        $mockThothClient->expects($this->any())
            ->method('createTitle')
            ->will($this->returnValue('0ee25017-980c-44ab-a18b-164b1bd31b8d'));

        $repository = new ThothTitleRepository($mockThothClient);

        $thothTitleId = $repository->add($thothTitle);

        $this->assertEquals('0ee25017-980c-44ab-a18b-164b1bd31b8d', $thothTitleId);
    }

    public function testAddPlainTextTitleUsesPlainTextMarkupFormat()
    {
        $thothTitle = new ThothTitle([
            'workId' => 'e4b7d5af-1b5c-47cc-9382-c5b3f67972a8',
            'localeCode' => 'EN',
            'fullTitle' => 'My book title: My subtitle',
            'title' => 'My book title',
            'subtitle' => 'My subtitle',
            'canonical' => true,
        ]);

        $mockThothClient = $this->getMockBuilder(ThothClient::class)
            ->setMethods(['createTitle'])
            ->getMock();
        $mockThothClient->expects($this->once())
            ->method('createTitle')
            ->with(MarkupFormat::PLAIN_TEXT, $thothTitle)
            ->will($this->returnValue('0ee25017-980c-44ab-a18b-164b1bd31b8d'));
        $repository = new ThothTitleRepository($mockThothClient);

        $this->assertSame('0ee25017-980c-44ab-a18b-164b1bd31b8d', $repository->add($thothTitle));
    }

    public function testEditTitle()
    {
        $thothPatchTitle = new ThothTitle([
            'titleId' => '0ee25017-980c-44ab-a18b-164b1bd31b8d',
            'workId' => 'e4b7d5af-1b5c-47cc-9382-c5b3f67972a8',
            'localeCode' => 'EN',
            'fullTitle' => 'My updated title: My updated subtitle',
            'title' => 'My updated title',
            'subtitle' => 'My updated subtitle',
            'canonical' => true,
        ]);

        $mockThothClient = $this->getMockBuilder(ThothClient::class)
            ->setMethods(['updateTitle'])
            ->getMock();
        $mockThothClient->expects($this->any())
            ->method('updateTitle')
            ->will($this->returnValue('0ee25017-980c-44ab-a18b-164b1bd31b8d'));

        $repository = new ThothTitleRepository($mockThothClient);

        $thothTitleId = $repository->edit($thothPatchTitle);

        $this->assertEquals('0ee25017-980c-44ab-a18b-164b1bd31b8d', $thothTitleId);
    }

    public function testEditPlainTextTitleUsesPlainTextMarkupFormat()
    {
        $thothPatchTitle = new ThothTitle([
            'titleId' => '0ee25017-980c-44ab-a18b-164b1bd31b8d',
            'workId' => 'e4b7d5af-1b5c-47cc-9382-c5b3f67972a8',
            'localeCode' => 'EN',
            'fullTitle' => 'My updated title: My updated subtitle',
            'title' => 'My updated title',
            'subtitle' => 'My updated subtitle',
            'canonical' => true,
        ]);

        $mockThothClient = $this->getMockBuilder(ThothClient::class)
            ->setMethods(['updateTitle'])
            ->getMock();
        $mockThothClient->expects($this->once())
            ->method('updateTitle')
            ->with(MarkupFormat::PLAIN_TEXT, $thothPatchTitle)
            ->will($this->returnValue('0ee25017-980c-44ab-a18b-164b1bd31b8d'));
        $repository = new ThothTitleRepository($mockThothClient);

        $this->assertSame('0ee25017-980c-44ab-a18b-164b1bd31b8d', $repository->edit($thothPatchTitle));
    }

    /**
     * @dataProvider htmlTitlePayloads
     */
    public function testHtmlTitlePayload(
        string $operation,
        string $title,
        ?string $subtitle,
        string $expectedTitle,
        ?string $expectedSubtitle,
        ?string $customFullTitle = null
    ): void {
        $data = [
            'workId' => 'e4b7d5af-1b5c-47cc-9382-c5b3f67972a8',
            'localeCode' => 'EN',
            'fullTitle' => $customFullTitle ?? ($subtitle ? "{$title}: {$subtitle}" : $title),
            'title' => $title,
            'subtitle' => $subtitle,
            'canonical' => true,
        ];
        $titleId = '0ee25017-980c-44ab-a18b-164b1bd31b8d';
        if ($operation === 'edit') {
            $data['titleId'] = $titleId;
        }
        $thothTitle = $operation === 'add' ? new NewTitle($data) : new ThothTitle($data);
        $expectedFullTitle = $expectedSubtitle ? "{$expectedTitle}: {$expectedSubtitle}" : $expectedTitle;
        $expectedData = array_replace($data, [
            'fullTitle' => $customFullTitle ?? $expectedFullTitle,
            'title' => $expectedTitle,
            'subtitle' => $expectedSubtitle,
        ]);

        $mutation = $operation === 'add' ? 'createTitle' : 'updateTitle';
        $response = json_encode(['data' => [$mutation => ['titleId' => $titleId]]], JSON_THROW_ON_ERROR);
        $history = [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], $response)]));
        $handler->push(Middleware::history($history));
        $repository = new ThothTitleRepository(new ThothClient(['handler' => $handler]));

        $repository->$operation($thothTitle);

        $request = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($mutation, $request['query']);
        $this->assertSame(MarkupFormat::HTML, $request['variables']['markupFormat']);
        $this->assertSame($expectedData, $request['variables']['data']);
        $this->assertSame($data, $thothTitle->getAllData());
    }

    public static function htmlTitlePayloads(): iterable
    {
        $cases = [
            'markup only in the title' => [
                '<em>Book</em>',
                'Research & practice &amp; 1 < 2',
                '<em>Book</em>',
                '<span>Research &amp; practice &amp; 1 &lt; 2</span>',
            ],
            'markup only in the subtitle' => [
                'Study of X <Y',
                '<strong>Subtitle</strong>',
                '<span>Study of X &lt;Y</span>',
                '<strong>Subtitle</strong>',
            ],
            'markup in both fields' => [
                '<em>Book</em>',
                '<strong>Subtitle</strong>',
                '<em>Book</em>',
                '<strong>Subtitle</strong>',
            ],
            'custom full title' => [
                '<em>Book</em>',
                'Subtitle',
                '<em>Book</em>',
                '<span>Subtitle</span>',
                '<em>A different full title</em>',
            ],
            'absent subtitle' => ['<em>Book</em>', null, '<em>Book</em>', null],
            'empty subtitle' => ['<em>Book</em>', '', '<em>Book</em>', null],
        ];
        foreach (['add', 'edit'] as $operation) {
            foreach ($cases as $name => $fields) {
                yield "{$operation} with {$name}" => [$operation, ...$fields];
            }
        }
    }

    public function testDeleteTitle()
    {
        $mockThothClient = $this->getMockBuilder(ThothClient::class)
            ->setMethods(['deleteTitle'])
            ->getMock();
        $mockThothClient->expects($this->any())
            ->method('deleteTitle')
            ->will($this->returnValue('0ee25017-980c-44ab-a18b-164b1bd31b8d'));

        $repository = new ThothTitleRepository($mockThothClient);

        $thothTitleId = $repository->delete('0ee25017-980c-44ab-a18b-164b1bd31b8d');

        $this->assertEquals('0ee25017-980c-44ab-a18b-164b1bd31b8d', $thothTitleId);
    }
}
