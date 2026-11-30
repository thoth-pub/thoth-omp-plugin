<?php

/**
 * @file plugins/generic/thoth/tests/classes/repositories/ThothTitleRepository.inc.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThothTitleRepository
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief A repository to manage Thoth titles
 */

namespace APP\plugins\generic\thoth\classes\repositories;

use APP\plugins\generic\thoth\classes\formatters\ThothMarkupFormat;
use ThothApi\GraphQL\Enums\MarkupFormat;
use ThothApi\GraphQL\Inputs\PatchTitle as ThothTitle;

class ThothTitleRepository
{
    protected $thothClient;

    public function __construct($thothClient)
    {
        $this->thothClient = $thothClient;
    }

    public function new(array $data = [])
    {
        return new ThothTitle($data);
    }

    public function add($thothTitle)
    {
        $format = ThothMarkupFormat::fromContent($thothTitle->getFullTitle());
        return $this->thothClient->createTitle($format, $this->prepareTitle($thothTitle, $format));
    }

    public function edit($thothPatchTitle)
    {
        $format = ThothMarkupFormat::fromContent($thothPatchTitle->getFullTitle());
        return $this->thothClient->updateTitle($format, $this->prepareTitle($thothPatchTitle, $format));
    }

    public function delete($thothTitleId)
    {
        return $this->thothClient->deleteTitle($thothTitleId);
    }

    private function prepareTitle($title, string $format)
    {
        if ($format !== MarkupFormat::HTML) {
            return $title;
        }

        // Thoth requires markup in each non-null field when the shared format is HTML.
        $title = clone $title;
        $mainTitle = $title->getTitle();
        $subtitle = $title->getSubtitle();
        $htmlTitle = $this->wrapPlainText($mainTitle);
        $htmlSubtitle = $subtitle === '' ? null : $this->wrapPlainText($subtitle);
        $title->setTitle($htmlTitle);
        $title->setSubtitle($htmlSubtitle);

        // Keep a composed title in sync without rewriting a separately supplied full title.
        if ($htmlSubtitle !== null && $title->getFullTitle() === "{$mainTitle}: {$subtitle}") {
            $title->setFullTitle("{$htmlTitle}: {$htmlSubtitle}");
        }

        return $title;
    }

    private function wrapPlainText(?string $content): ?string
    {
        if ($content === null || ThothMarkupFormat::fromContent($content) === MarkupFormat::HTML) {
            return $content;
        }

        $escaped = htmlspecialchars($content, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', false);
        return '<span>' . $escaped . '</span>';
    }
}
