<?php

/**
 * Service for handling file operations in OpenCatalogi.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Provides functionalities for managing files and folders in NextCloud, handling
 * uploaded files, generating PDF and ZIP files, managing temporary files, and
 * requesting public share links via the OpenRegister shares leaf (ADR-022).
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/specs/file-management/spec.md
 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-2
 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-3
 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-4
 */

namespace OCA\OpenCatalogi\Service;

ini_set('memory_limit', '2048M');

use Exception;
use Mpdf\Mpdf;
use Mpdf\MpdfException;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\File;
use OCP\Files\GenericFileException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Loader\FilesystemLoader;

/**
 * Service for handling file operations in OpenCatalogi.
 *
 * Provides functionalities for managing files and folders in NextCloud, creating and managing
 * share links, handling uploaded files, generating PDF and ZIP files, and managing temporary files.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-2
 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-3
 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-4
 */

class FileService {
	/**
	 * Constructor for FileService
	 *
	 * @param IUserSession $userSession The user session
	 * @param LoggerInterface $logger The logger interface
	 * @param IRootFolder $rootFolder The root folder interface
	 * @param IAppManager $appManager The app manager interface
	 * @param ContainerInterface $container The DI container
	 */
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
		private readonly IRootFolder $rootFolder,
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
	) {

	}//end __construct()

	/**
	 * Get the name for the folder used for storing files of the given publication.
	 *
	 * @param string $publicationId The id of the Publication.
	 * @param string $publicationTitle The title of the Publication.
	 *
	 * @return string The name the folder for this publication should have.
	 *
	 * @spec openspec/specs/file-management/spec.md
	 */
	public function getPublicationFolderName(string $publicationId, string $publicationTitle): string {
		return "($publicationId) $publicationTitle";
	}//end getPublicationFolderName()

	/**
	 * Retrieves the OpenRegister FileService from the DI container.
	 *
	 * @return \OCA\OpenRegister\Service\FileService The OR FileService.
	 * @throws RuntimeException When OpenRegister is not installed.
	 *
	 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-2
	 */
	private function getOrFileService(): \OCA\OpenRegister\Service\FileService {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			return $this->container->get('OCA\OpenRegister\Service\FileService');
		}

		throw new RuntimeException('Sharing integration required: OpenRegister is not available.');
	}//end getOrFileService()

	/**
	 * The uid of the signed-in user, 'Guest' for an anonymous caller.
	 *
	 * @return string The user id
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function currentUserId(): string {
		$currentUser = $this->userSession->getUser();
		if ($currentUser === null) {
			return 'Guest';
		}

		return $currentUser->getUID();
	}//end currentUserId()

	/**
	 * Whether a node exists at the path in the user's folder.
	 *
	 * @param \OCP\Files\Folder $userFolder The user folder
	 * @param string              $path       The path relative to the user folder
	 *
	 * @return bool True when the node exists
	 *
	 * @throws NotPermittedException When the folder may not be read
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function existsIn(\OCP\Files\Folder $userFolder, string $path): bool {
		try {
			$userFolder->get(path: $path);
		} catch (NotFoundException $e) {
			return false;
		}

		return true;
	}//end existsIn()

	/**
	 * Create a file in the user's folder and write its content.
	 *
	 * @param \OCP\Files\Folder                  $userFolder The user folder
	 * @param array{path: string, content: mixed} $file       The path relative to the user folder and the content to write
	 *
	 * @return bool Always true once written
	 *
	 * @throws NotPermittedException|GenericFileException|LockedException When the file cannot be created or written
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function createFileWith(\OCP\Files\Folder $userFolder, array $file): bool {
		$userFolder->newFile(path: $file['path']);
		$userFolder->get(path: $file['path'])->putContent($file['content']);

		return true;
	}//end createFileWith()

	/**
	 * Creates a public share link for an attachment file via the OpenRegister shares leaf.
	 *
	 * Thin adapter (ADR-022): resolves the user-relative path to an absolute NC path,
	 * then delegates to the OR FileService — the single owner of share creation, lookup,
	 * and URL resolution for files attached to OR objects (FIL-005 / FIL-006 / FIL-007).
	 * Degrades gracefully when OR is not installed.
	 *
	 * @param string $relativePath User-relative path to the file (e.g. Publicaties/folder/file.pdf).
	 *
	 * @return string The public share URL, or an empty string when the leaf is unavailable.
	 *
	 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-2
	 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-3
	 * @spec openspec/changes/migrate-share-links-to-shares-leaf/tasks.md#task-4
	 */
	public function createPublicShareLink(string $relativePath): string {
		$relativePath = trim(string: $relativePath, characters: '/');


		try {
			$absolutePath = $this->rootFolder->getUserFolder(userId: $this->currentUserId())->get($relativePath)->getPath();

			return $this->getOrFileService()->createShareLink(path: $absolutePath);
		} catch (NotFoundException $e) {
			$this->logger->warning("File not found for sharing at $relativePath: " . $e->getMessage());
			return '';
		} catch (RuntimeException $e) {
			$this->logger->warning('Sharing integration required: ' . $e->getMessage());
			return '';
		} catch (NotPermittedException $e) {
			$this->logger->error("Can't create share link for $relativePath: " . $e->getMessage());
			return "User folder couldn't be found";
		}

	}//end createPublicShareLink()

	/**
	 * Handles file upload and creates the necessary folder structure in NextCloud.
	 *
	 * @param IRequest $request The request object containing the uploaded file.
	 * @param array $data The data array containing all parameters from the request.
	 *
	 * @return JSONResponse|array An error response if creating the file in NextCloud failed
	 *                            or the updated data array containing info about the created file.
	 * @throws Exception In case creating a folder or new file fails.
	 *
	 * @spec openspec/specs/file-management/spec.md
	 */
	public function handleFile(IRequest $request, array $data): JSONResponse|array {
		// Uploaded _file and downloadURL are mutually exclusive.
		$uploadedFile = $this->checkUploadedFile(request: $request);
		if ($uploadedFile instanceof JSONResponse) {
			return $uploadedFile;
		}

		$filePath = $this->attachmentFolder(request: $request) . '/' . $uploadedFile['name'];

		$failure = $this->storeUpload(uploadedFile: $uploadedFile, filePath: $filePath);
		if ($failure !== null) {
			return $failure;
		}

		// Update the data array with file info, to create Attachment with.
		return $this->addFileInfoToData(data: $data, uploadedFile: $uploadedFile, filePath: $filePath);

	}//end handleFile()

	/**
	 * The publication's attachment folder, created when missing: the
	 * Publicaties folder, the publication's own folder and its Bijlagen
	 * folder.
	 *
	 * @param IRequest $request The request, naming the publication in its headers.
	 *
	 * @return string The folder path.
	 *
	 * @throws Exception In case creating a folder fails.
	 */
	private function attachmentFolder(IRequest $request): string {
		$publicationFolder = $this->getPublicationFolderName(
			publicationId: $request->getHeader('Publication-Id'),
			publicationTitle: $request->getHeader('Publication-Title')
		);

		$this->createFolder(folderPath: 'Publicaties');
		$this->createFolder(folderPath: "Publicaties/$publicationFolder");
		$this->createFolder(folderPath: "Publicaties/$publicationFolder/Bijlagen");

		return "Publicaties/$publicationFolder/Bijlagen";
	}//end attachmentFolder()

	/**
	 * Store the uploaded file at the path; the 400 answer when a file is
	 * already there or it cannot be written.
	 *
	 * @param array  $uploadedFile The uploaded file.
	 * @param string $filePath     Where to store it.
	 *
	 * @return JSONResponse|null The error answer, or null when stored.
	 *
	 * @throws Exception In case creating the file fails.
	 */
	private function storeUpload(array $uploadedFile, string $filePath): ?JSONResponse {
		$created = $this->uploadFile(
			content: file_get_contents(filename: $uploadedFile['tmp_name']),
			filePath: $filePath
		);
		if ($created === false) {
			return new JSONResponse(
				data: ['error' => "Failed to upload file. This file: $filePath might already exist"],
				statusCode: 400
			);
		}

		return null;
	}//end storeUpload()

	/**
	 * Gets info about the uploaded file from the request body, looks specifically for the field '_file'.
	 * If there is no file or there is an error loading it this will return an error response.
	 *
	 * @param IRequest $request The request object containing the uploaded file.
	 *
	 * @return JSONResponse|array An error response or an array containing the info about the uploaded file.
	 *
	 * @spec openspec/specs/file-management/spec.md
	 */
	private function checkUploadedFile(IRequest $request): JSONResponse|array {
		// Get the uploaded file from the request.
		$uploadedFile = $request->getUploadedFile(key: '_file');

		// Check if a file was uploaded.
		if (empty($uploadedFile) === true) {
			return new JSONResponse(
				data: ['error' => 'Please upload a file using key "_file" or give a "downloadUrl"'],
				statusCode: 400
			);
		}

		// Check for upload errors.
		if ($uploadedFile['error'] !== UPLOAD_ERR_OK) {
			return new JSONResponse(data: ['error' => 'File upload error: ' . $uploadedFile['error']], statusCode: 400);
		}

		return $uploadedFile;
	}//end checkUploadedFile()

	/**
	 * Creates a new folder in NextCloud, unless it already exists.
	 *
	 * @param string $folderPath Path (from root) to where you want to
	 *                           create a folder, include the name of
	 *                           the folder. (/Media/exampleFolder)
	 *
	 * @return boolean True if successfully created a new folder.
	 * @throws Exception In case we can't create the folder because it is not permitted.
	 *
	 * @spec openspec/specs/file-management/spec.md
	 */
	public function createFolder(string $folderPath): bool {
		$folderPath = trim(string: $folderPath, characters: '/');

		$userId = $this->currentUserId();

		$userFolder = $this->rootFolder->getUserFolder(userId: $userId);

		// Check if folder exists and if not create it.
		try {
			if ($this->existsIn(userFolder: $userFolder, path: $folderPath) === false) {
				$userFolder->newFolder(path: $folderPath);

				return true;
			}

			// Folder already exists.
			$this->logger->info("This folder already exits $folderPath");
			return false;
		} catch (NotPermittedException $e) {
			$this->logger->error("Can't create folder $folderPath: " . $e->getMessage());

			throw new Exception("Can\'t create folder $folderPath");
		}

	}//end createFolder()

	/**
	 * Set the access and download URLs from the share link, where the data has none yet.
	 *
	 * @param array  $data      The attachment data
	 * @param string $shareLink The public share link
	 *
	 * @return array The data with its URLs
	 *
	 * @spec openspec/specs/publications/spec.md
	 */
	private function withShareUrls(array $data, string $shareLink): array {
		if (empty($data['accessUrl']) === true) {
			$data['accessUrl'] = $shareLink;
		}

		if (empty($data['downloadUrl']) === true) {
			$data['downloadUrl'] = "$shareLink/download";
		}

		return $data;
	}//end withShareUrls()

	/**
	 * Adds information about the uploaded file to the appropriate Attachment fields. Inclusive share link.
	 *
	 * @param array $data The form-data fields and their
	 *                    values (/request body) that we are
	 *                    going to update before posting the
	 *                    Attachment.
	 * @param array $uploadedFile Information about the uploaded
	 *                            file from the request body.
	 * @param string $filePath The full file path to where the
	 *                         file is stored in NextCloud.
	 *
	 * @return array The updated $data array
	 * @throws Exception In case creating the share(link) fails.
	 *
	 * @spec openspec/specs/file-management/spec.md
	 */
	public function addFileInfoToData(array $data, array $uploadedFile, string $filePath): array {
		$userId = $this->currentUserId();

		// Update Attachment data.
		$data['reference'] = "$userId/$filePath";
		$data['type'] = $uploadedFile['type'];
		$data['size'] = $uploadedFile['size'];
		$explodedName = explode(separator: '.', string: $uploadedFile['name']);
		$data['title'] = $explodedName[0];
		$data['extension'] = end(array: $explodedName);

		// Request public share via the OpenRegister shares leaf (ADR-022 / FIL-005).
		$shareLink = $this->createPublicShareLink(relativePath: $filePath);

		return $this->withShareUrls(data: $data, shareLink: $shareLink);
	}//end addFileInfoToData()

	/**
	 * Uploads a file to NextCloud. Will create a new file if it doesn't exist yet.
	 *
	 * @param mixed $content The content of the file.
	 * @param string $filePath Path (from root) where to save the file.
	 *                         NOTE: include the name and extension of the file (example.pdf).
	 *
	 * @return boolean True if successful.
	 * @throws Exception In case we can't write to file because it is not permitted.
	 *
	 * @psalm-suppress UndefinedInterfaceMethod Node is actually a File here.
	 *
	 * @spec openspec/specs/file-management/spec.md
	 */
	public function uploadFile(mixed $content, string $filePath): bool {
		$filePath = trim(string: $filePath, characters: '/');

		$userId = $this->currentUserId();

		$userFolder = $this->rootFolder->getUserFolder(userId: $userId);

		// Check if file exists and create it if not.
		try {
			if ($this->existsIn(userFolder: $userFolder, path: $filePath) === false) {
				return $this->createFileWith(userFolder: $userFolder, file: ['path' => $filePath, 'content' => $content]);
			}

			// File already exists.
			$this->logger->warning("File $filePath already exists.");
			return false;
		} catch (NotPermittedException|GenericFileException|LockedException $e) {
			$this->logger->error("Can't create file $filePath: " . $e->getMessage());

			throw new Exception("Can't write to file $filePath");
		}//end try

	}//end uploadFile()

	// ⚠️ `updateFile()` and `deleteFile()` USED TO LIVE HERE. Removed 2026-08-16
	// as orphaned write capability (gate-57): both overwrote or deleted an
	// arbitrary path in the CALLER's user folder, and nothing in the app ever
	// called either one. The only references anywhere were their own unit
	// tests, which is the shape gate-57 exists to find — a write path that can
	// be minted but not reached, so no route, no guard and no review ever
	// applies to it, while the capability sits in the class waiting to be wired
	// up by someone who assumes it was already vetted.
	//
	// Checked before deleting, not after: fleet-wide grep found no PHP caller
	// outside `tests/`. The `deleteFile(...)` occurrences in
	// `PublicationDetail.vue` and `ViewObject.vue` are LOCAL VUE METHODS of the
	// same name calling the HTTP API — same word, different layer.
	//
	// The rest of this app already reaches OpenRegister's FileService for file
	// work (see EventService, PublicationService, DcatService); only
	// `DownloadService::createPdf` still uses this local one. Anything that
	// needs to overwrite or delete a file should go through OpenRegister
	// (ADR-022), where the write is authorised, not be revived here.

	/**
	 * Creates a pdf file in a /tmp folder using a twig template and given context.
	 *
	 * @param string $twigTemplate The path and filename of the twig template to use in the folder "lib/Templates".
	 * @param array $context The context to pass along while rendering the pdf with the given twig template.
	 *
	 * @return Mpdf A Mpdf object.
	 *              Use "$mpdf->Output(name: $filename, dest: Destination::FILE)"
	 *              to create the actual file or use one of the other
	 *              Destination::X options.
	 *              Please use the "rmdir(directory: '/tmp/mpdf');" function after this to clean up temporary files.
	 * @throws MpdfException|LoaderError|RuntimeError|SyntaxError
	 *
	 * @spec openspec/specs/file-management/spec.md
	 */
	public function createPdf(string $twigTemplate, array $context): Mpdf {
		// Initialize Twig.
		$loader = new FilesystemLoader(paths: 'lib/Templates', rootPath: __DIR__ . '/../../');
		$twig = new Environment($loader);

		// Render the Twig template.
		$html = $twig->render(name: $twigTemplate, context: $context);

		// Check if the directory exists, if not, create it.
		if (file_exists(filename: '/tmp/mpdf') === false) {
			mkdir(directory: '/tmp/mpdf', recursive: true);
		}

		// Set permissions for the directory (ensure it's writable).
		chmod(filename: '/tmp/mpdf', permissions: 0777);

		// Initialize mPDF.
		$mpdf = new Mpdf(config: ['tempDir' => '/tmp/mpdf']);

		// Write HTML to PDF.
		$mpdf->WriteHTML(html: $html);

		return $mpdf;
	}//end createPdf()
}//end class
