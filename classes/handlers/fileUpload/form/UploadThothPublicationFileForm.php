<?php

/**
 * @file plugins/generic/thoth/classes/handlers/fileUpload/form/UploadThothPublicationFileForm.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UploadThothPublicationFileForm
 *
 * @ingroup plugins_generic_thoth
 *
 * @brief Form for uploading publication files to Thoth.
 */

namespace APP\plugins\generic\thoth\classes\handlers\fileUpload\form;

use APP\core\Application;
use APP\facades\Repo;
use APP\i18n\AppLocale;
use APP\notification\NotificationManager;
use APP\plugins\generic\thoth\classes\facades\ThothRepository;
use APP\plugins\generic\thoth\classes\factories\ThothPublicationFactory;
use APP\plugins\generic\thoth\classes\formatters\DoiFormatter;
use APP\plugins\generic\thoth\classes\notification\ThothErrorFormatter;
use APP\plugins\generic\thoth\classes\services\ThothCatalogFilesCacheService;
use APP\plugins\generic\thoth\classes\services\ThothFileUploadService;
use APP\template\TemplateManager;
use Exception;
use PKP\db\DAORegistry;
use PKP\file\TemporaryFileManager;
use PKP\form\Form;
use PKP\form\validation\FormValidator;
use PKP\notification\Notification;

class UploadThothPublicationFileForm extends Form
{
    private const BOOK_TARGET = 'book';

    public int $contextId;

    public int $publicationId;

    public int $representationId;

    public string $thothWorkId;

    public function __construct(
        $template,
        int $contextId,
        int $publicationId,
        int $representationId,
        string $thothWorkId
    ) {
        parent::__construct($template);

        $this->contextId = $contextId;
        $this->publicationId = $publicationId;
        $this->representationId = $representationId;
        $this->thothWorkId = $thothWorkId;

        $this->addCheck(new FormValidator($this, 'temporaryFileId', 'required', 'form.fileRequired'));
    }

    public function initData()
    {
        AppLocale::requireComponents(
            LOCALE_COMPONENT_APP_COMMON,
            LOCALE_COMPONENT_PKP_SUBMISSION,
            LOCALE_COMPONENT_APP_SUBMISSION
        );

        $publication = Repo::publication()->get($this->publicationId);
        if (!$publication) {
            return;
        }

        $chapters = DAORegistry::getDAO('ChapterDAO')->getByPublicationId($this->publicationId)->toAssociativeArray();
        $chaptersWithDoi = $this->filterComponentsWithDoi($chapters);

        if (!empty($chapters)) {
            $componentOptions = array_map([$this, 'getChapterOption'], $chaptersWithDoi);
            if ($this->hasDoi($publication)) {
                array_unshift($componentOptions, $this->getPublicationOption($publication));
            }

            $this->_data = [
                'submissionComponents' => $componentOptions,
                'missingDoiAlert' => empty($componentOptions),
            ];

            return;
        }

        $this->_data = [
            'submissionComponentId' => self::BOOK_TARGET,
            'missingDoiAlert' => !$this->hasDoi($publication),
        ];
    }

    public function fetch($request, $template = null, $display = false)
    {
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign('submissionId', (int) $request->getUserVar('submissionId'));
        $templateMgr->assign('publicationId', $this->publicationId);
        $templateMgr->assign('representationId', $this->representationId);
        $templateMgr->assign('thothWorkId', $this->thothWorkId);

        return parent::fetch($request, $template, $display);
    }

    public function readInputData()
    {
        parent::readInputData();
        $this->readUserVars(['temporaryFileId', 'submissionComponentId']);
    }

    public function execute(...$functionParams)
    {
        parent::execute(...$functionParams);

        $request = Application::get()->getRequest();
        $user = $request->getUser();
        $notificationMgr = new NotificationManager();
        $temporaryFileManager = new TemporaryFileManager();
        $temporaryFileDao = DAORegistry::getDAO('TemporaryFileDAO');
        $temporaryFile = $temporaryFileDao->getTemporaryFile($this->getData('temporaryFileId'), $user->getId());

        $temporaryFilePath = $temporaryFile->getFilePath();
        $extension = pathinfo($temporaryFile->getOriginalFileName(), PATHINFO_EXTENSION);
        $mimeType = mime_content_type($temporaryFilePath);
        $sha256 = hash_file('sha256', $temporaryFilePath);

        $thothWorkId = $this->thothWorkId;

        try {
            $chapter = $this->getSelectedChapter();
            if ($chapter !== null) {
                $chapterDoi = DoiFormatter::resolveUrl($chapter->getStoredPubId('doi'));
                $thothChapter = ThothRepository::chapter()->getByDoi($chapterDoi);
                $thothWorkId = is_object($thothChapter) ? $thothChapter->getWorkId() : $thothChapter;
                if (!$thothWorkId) {
                    throw new Exception(
                        __('plugins.generic.thoth.fileUpload.error.chapterNotFoundInThoth', ['doi' => $chapterDoi])
                    );
                }
            }

            $publicationFormat = DAORegistry::getDAO('PublicationFormatDAO')->getById(
                $this->representationId,
                $this->publicationId
            );
            if (!$publicationFormat) {
                throw new Exception(__('plugins.generic.thoth.fileUpload.error.invalidPublicationFormat'));
            }

            $thothPublicationFactory = new ThothPublicationFactory();
            $newThothPublication = $thothPublicationFactory->createFromPublicationFormat($publicationFormat);

            $thothPublicationId = ThothRepository::publication()->getIdByType(
                $thothWorkId,
                $newThothPublication->getPublicationType()
            );

            if (is_null($thothPublicationId)) {
                $newThothPublication->setWorkId($thothWorkId);
                if ($chapter !== null) {
                    $newThothPublication->unsetIsbn();
                }
                $thothPublicationId = ThothRepository::publication()->add($newThothPublication);
            }

            $newPublicationFileUpload = ThothRepository::publicationFileUpload()->new();
            $newPublicationFileUpload->setPublicationId($thothPublicationId)
                ->setDeclaredExtension($extension)
                ->setDeclaredMimeType($mimeType)
                ->setDeclaredSha256($sha256);

            $fileUploadResponse = ThothRepository::publicationFileUpload()->init($newPublicationFileUpload);
            (new ThothFileUploadService())->upload(
                $fileUploadResponse,
                $temporaryFilePath,
                ThothRepository::publicationFileUpload()
            );
            $this->flushCatalogFilesCache();

            $notificationMgr->createTrivialNotification(
                $user->getId(),
                Notification::NOTIFICATION_TYPE_SUCCESS,
                ['contents' => __('plugins.generic.thoth.fileUpload.success')]
            );
        } catch (Exception $e) {
            ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            $notificationMgr->createTrivialNotification(
                $user->getId(),
                Notification::NOTIFICATION_TYPE_ERROR,
                ['contents' => ThothErrorFormatter::message('', $e)]
            );
        } finally {
            $temporaryFileManager->deleteById($temporaryFile->getId(), $user->getId());
        }

        return true;
    }

    public function validate($callHooks = true)
    {
        $publication = Repo::publication()->get($this->publicationId);
        if (!$publication) {
            $this->addError('publicationId', __('plugins.generic.thoth.fileUpload.error.invalidPublication'));
            return parent::validate($callHooks);
        }

        $submission = Repo::submission()->get($publication->getData('submissionId'));
        if (!$submission || (int) $submission->getData('contextId') !== (int) $this->contextId) {
            $this->addError('publicationId', __('plugins.generic.thoth.fileUpload.error.publicationContextMismatch'));
        }

        if ($submission && $submission->getData('thothWorkId') !== $this->thothWorkId) {
            $this->addError('thothWorkId', __('plugins.generic.thoth.fileUpload.error.thothWorkMismatch'));
        }

        $publicationFormat = DAORegistry::getDAO('PublicationFormatDAO')->getById(
            $this->representationId,
            $this->publicationId
        );
        if (!$publicationFormat) {
            $this->addError('representationId', __('plugins.generic.thoth.fileUpload.error.invalidPublicationFormat'));
        }

        $this->validateSubmissionComponent();

        return parent::validate($callHooks);
    }

    private function validateSubmissionComponent(): void
    {
        try {
            $chapter = $this->getSelectedChapter();
        } catch (Exception $exception) {
            $this->addError('submissionComponentId', $exception->getMessage());
            return;
        }
        if ($chapter === null) {
            return;
        }

        $chapterDoi = DoiFormatter::resolveUrl($chapter->getStoredPubId('doi'));
        try {
            $thothChapter = ThothRepository::chapter()->getByDoi($chapterDoi);
            if (is_null($thothChapter)) {
                $this->addError(
                    'submissionComponentId',
                    __('plugins.generic.thoth.fileUpload.error.chapterNotFoundInThoth', ['doi' => $chapterDoi])
                );
            }
        } catch (Exception $e) {
            ThothErrorFormatter::log($e, ['action' => __METHOD__]);
            $this->addError(
                'submissionComponentId',
                ThothErrorFormatter::message(__('plugins.generic.thoth.fileUpload.error.chapterLookupFailed'), $e, true)
            );
        }
    }

    private function flushCatalogFilesCache(): void
    {
        $cacheService = new ThothCatalogFilesCacheService();
        $cacheService->flush($this->publicationId);
    }

    private function filterComponentsWithDoi($components): array
    {
        return array_filter($components, [$this, 'hasDoi']);
    }

    private function hasDoi($submissionComponent): bool
    {
        return !empty($submissionComponent->getStoredPubId('doi'));
    }

    private function getPublicationOption($publication): array
    {
        return [
            'id' => self::BOOK_TARGET,
            'selected' => true,
            'label' => __('plugins.generic.thoth.publicationFormat.thothFiles.component.publication', [
                'title' => $publication->getLocalizedTitle(),
            ]),
        ];
    }

    private function getChapterOption($chapter): array
    {
        return [
            'id' => 'chapter-' . $chapter->getId(),
            'selected' => false,
            'label' => __('plugins.generic.thoth.publicationFormat.thothFiles.component.chapter', [
                'title' => $chapter->getLocalizedTitle(),
            ]),
        ];
    }

    private function getSelectedChapter()
    {
        $target = $this->getData('submissionComponentId');
        if ($target === self::BOOK_TARGET) {
            return null;
        }

        if (!is_string($target) || !preg_match('/\Achapter-([1-9][0-9]*)\z/', $target, $matches)) {
            throw new Exception(__('plugins.generic.thoth.fileUpload.error.invalidSubmissionComponent'));
        }

        $chapterId = filter_var($matches[1], FILTER_VALIDATE_INT);
        $chapter = $chapterId === false
            ? null
            : DAORegistry::getDAO('ChapterDAO')->getChapter($chapterId, $this->publicationId);
        if (!$chapter || !$this->hasDoi($chapter)) {
            throw new Exception(__('plugins.generic.thoth.fileUpload.error.invalidSubmissionComponent'));
        }

        return $chapter;
    }
}
