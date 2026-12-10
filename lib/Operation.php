<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesAccessControl;

use Exception;
use OC\Files\FileInfo;
use OC\Files\Node\Folder;
use OC\Files\Storage\Wrapper\Jail;
use OC\Files\View;
use OCA\FilesAccessControl\AuditLog\Operation as AuditOperation;
use OCA\GroupFolders\Mount\GroupMountPoint;
use OCA\WorkflowEngine\Entity\File;
use OCP\Constants;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\ForbiddenException;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\WorkflowEngine\IComplexOperation;
use OCP\WorkflowEngine\IManager;
use OCP\WorkflowEngine\IRuleMatcher;
use OCP\WorkflowEngine\ISpecificOperation;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

class Operation implements IComplexOperation, ISpecificOperation {
	protected int $nestingLevel = 0;

	public function __construct(
		protected readonly IManager $manager,
		protected readonly IL10N $l,
		protected readonly IURLGenerator $urlGenerator,
		protected readonly File $fileEntity,
		protected readonly IMountManager $mountManager,
		protected readonly IRootFolder $rootFolder,
		protected readonly LoggerInterface $logger,
		protected readonly IFileAccess $fileAccess,
		protected readonly IEventDispatcher $eventDispatcher,
	) {
	}

	/**
	 * Records in the audit log that an operation on a path was denied by access control.
	 */
	public function logAccessDenied(IMountPoint $mountPoint, string $path, int $requiredPermissions): void {
		$this->eventDispatcher->dispatchTyped(AuditOperation::AccessDenied->event('Access to %s requiring permissions %s was denied by access control', [
			'path' => $mountPoint->getMountPoint() . ltrim($path, '/'),
			'requiredPermissions' => $requiredPermissions,
		]));
	}

	/**
	 * Checks if the user can access the file according to the configured flows.
	 *
	 * Flows with `deny` operation always take precedence and make the check fail.
	 *
	 * If only flows with permissions match, requiredPermissions is used to decide
	 * when the check should fail or succeed. If its value is 0, the function simply
	 * returns the permissions granted by the flows.
	 *
	 * @param array|ICacheEntry|null $cacheEntry
	 * @param int $requiredPermissions Permissions required for the check
	 * @return int|null If access is not blocked, the permissions allowed by the operations or null if not relevant.
	 * @throws ForbiddenException
	 */
	public function checkFileAccess(string $path, IMountPoint $mountPoint, bool $isDir, $cacheEntry = null, int $requiredPermissions = Constants::PERMISSION_ALL): ?int {
		if (!$this->isBlockablePath($mountPoint, $path) || $this->isCreatingSkeletonFiles() || $this->nestingLevel !== 0) {
			// Allow creating skeletons and theming
			// https://github.com/nextcloud/files_accesscontrol/issues/5
			// https://github.com/nextcloud/files_accesscontrol/issues/12
			return null;
		}
		$storage = $mountPoint->getStorage();
		if ($storage === null) {
			return null;
		}

		$this->nestingLevel++;

		$filePath = $this->translatePath($mountPoint, $storage, $path);
		$ruleMatcher = $this->manager->getRuleMatcher();
		$ruleMatcher->setFileInfo($storage, $filePath, $isDir);
		$node = $this->getNode($path, $mountPoint, $cacheEntry);
		if ($node !== null) {
			$ruleMatcher->setEntitySubject($this->fileEntity, $node);
		}
		$ruleMatcher->setOperation($this);
		$match = $ruleMatcher->getFlows(false);

		$this->nestingLevel--;

		if (!empty($match)) {
			$isDenied = false;
			$computedPermissions = 0;
			foreach ($match as $operation) {
				$operationString = $operation['operation'];
				if ($operationString === 'deny') {
					$isDenied = true;
					// block file access as if a deny operation is present it should take precedence
					break;
				}

				try {
					$parsedOperationParams = json_decode((string)$operationString, true, flags: JSON_THROW_ON_ERROR);
				} catch (\JsonException) {
					// if we can't decode as JSON ignore...
					continue;
				}

				$computedPermissions |= (int)($parsedOperationParams['permissions'] ?? 0);
			}

			if (!$isDenied && ($computedPermissions & $requiredPermissions) === $requiredPermissions) {
				// enough permissions to perform the operation
				return $computedPermissions;
			}

			$e = new \RuntimeException('Access denied for path ' . $path . ' that is ' . ($isDir ? '' : 'not ') . 'a directory and matches rules: ' . (string)json_encode($match));
			$this->logger->debug($e->getMessage(), ['exception' => $e]);
			// All Checks of one operation matched: prevent access
			throw new ForbiddenException('Access denied by access control', false);
		}

		return null;
	}

	protected function isBlockablePath(IMountPoint $mountPoint, string $path): bool {
		$fullPath = $mountPoint->getMountPoint() . ltrim($path, '/');

		if (substr_count($fullPath, '/') < 3) {
			return false;
		}

		if (preg_match('/\.ocTransferId\d+\.part$/i', $path)) {
			return false;
		}

		// '', admin, 'files', 'path/to/file.txt'
		// '', admin, 'files_trashbin', 'versions', 'path/to/file.txt'
		$segment = explode('/', $fullPath, 5);

		if (isset($segment[2]) && $segment[1] === '__groupfolders' && $segment[2] === 'trash') {
			// Special case, a file was deleted inside a groupfolder
			return true;
		}

		if (isset($segment[3]) && $segment[2] === 'files_trashbin'
			&& ($segment[3] === 'keys' || !isset($segment[4]))) {
			// Ignore encryption keys in trashbin and the files and version folder themselves
			return false;
		}

		return isset($segment[2]) && in_array($segment[2], [
			'files',
			'thumbnails',
			'files_trashbin',
			'files_versions',
		]);
	}

	/**
	 * For thumbnails and versions we want to check the tags of the original file
	 */
	protected function translatePath(IMountPoint $mountPoint, IStorage &$storage, string $path): string {
		if ($mountPoint instanceof GroupMountPoint) {
			/**
			 * Case    | Mount point path                       | Path ($path)
			 * --------+----------------------------------------+--------------------------------
			 * Files   | /user/files/$folderName/               | Subfolder/File.txt
			 * Trash   | /user/files_trashbin/groupfolders/$id/ | Subfolder/File.txt.d{timestamp}
			 * Version | /user/files_versions/groupfolders/$id/ | Subfolder/File.txt.v{timestamp}
			 * Version | /user/files_versions/groupfolders/$id/ | {fileId}/{timestamp}
			 */
			$mountPath = $mountPoint->getMountPoint();
			if (substr_count($mountPath, '/') >= 3) {
				[,, $folder] = explode('/', $mountPath);
				if ($folder === 'files_versions' && preg_match('/.+\.v\d{10}$/', basename($path))) {
					// Remove trailing ".v{timestamp}"
					return substr($path, 0, -12);
				}
				if ($folder === 'files_versions' && preg_match('/^\d+\/\d+$/', $path)) {
					// Map "{fileId}/{timestamp}" to the original file
					/** @var Jail $storage */
					$cacheEntry = $this->fileAccess->getByFileIdInStorage((int)basename(dirname($path)), $storage->getCache()->getNumericStorageId());
					if ($cacheEntry !== null) {
						if ($storage->instanceOfStorage(Jail::class)) {
							$storage = $storage->getUnjailedStorage();
						}
						return $cacheEntry->getPath();
					}
					$node = $this->rootFolder->getFirstNodeById((int)basename(dirname($path)));
					if ($node !== null) {
						$storage = $node->getStorage();
						return $node->getInternalPath();
					}
				}
				if ($folder === 'files_trashbin' && preg_match('/.+\.d\d{10}$/', basename($path))) {
					// Remove trailing ".d{timestamp}"
					return substr($path, 0, -12);
				}
			}
			return $path;
		}

		if (substr_count($path, '/') === 0) {
			return $path;
		}

		// 'files', 'path/to/file.txt'
		[$folder, $innerPath] = explode('/', $path, 2);

		if ($folder === 'files_versions') {
			if (preg_match('/.+\.v\d{10}$/', basename($innerPath))) {
				// Remove trailing ".v{timestamp}"
				$innerPath = substr($innerPath, 0, -12);
			}
			return 'files/' . $innerPath;
		} elseif ($folder === 'files_trashbin') {
			// 'files', 'path/to/file.txt'
			// 'versions', 'path/to/file.txt'
			$segments = explode('/', $innerPath, 2);
			if (isset($segments[1])) {
				[$folder, $innerPath] = $segments;
			}

			if (preg_match('/.+\.d\d{10}$/', basename($innerPath))) {
				// Remove trailing ".d{timestamp}" of trashbin
				$innerPath = substr($innerPath, 0, -12);
			}

			if ($folder === 'versions' && preg_match('/.+\.v\d{10}$/', basename($innerPath))) {
				// Remove trailing ".v{timestamp}" of versions inside trashbin
				$innerPath = substr($innerPath, 0, -12);
			}

			return 'files/' . $innerPath;
		} elseif ($folder === 'thumbnails') {
			[$fileId,] = explode('/', $innerPath, 2);
			$innerPath = $storage->getCache()->getPathById((int)$fileId);

			if ($innerPath !== null) {
				return 'files/' . $innerPath;
			}
		}

		return $path;
	}

	/**
	 * Check if we are in the LoginController and if so, ignore the firewall
	 */
	protected function isCreatingSkeletonFiles(): bool {
		$exception = new Exception();
		$trace = $exception->getTrace();

		foreach ($trace as $step) {
			if (isset($step['class']) && $step['class'] === \OC\Core\Controller\LoginController::class
				&& isset($step['function']) && $step['function'] === 'tryLogin') {
				return true;
			}
			if (isset($step['class']) && $step['class'] === \OCA\GroupFolders\Trash\TrashBackend::class
				&& isset($step['function']) && $step['function'] === 'setupTrashFolder') {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $name
	 * @param array $checks
	 * @param string $operation
	 * @throws UnexpectedValueException
	 */
	#[\Override]
	public function validateOperation(string $name, array $checks, string $operation): void {
		if (empty($checks)) {
			throw new UnexpectedValueException($this->l->t('No rule given'));
		}
	}

	/**
	 * returns a translated name to be presented in the web interface
	 *
	 * Example: "Automated tagging" (en), "Aŭtomata etikedado" (eo)
	 *
	 * @since 18.0.0
	 */
	#[\Override]
	public function getDisplayName(): string {
		return $this->l->t('Block access to a file');
	}

	/**
	 * returns a translated, descriptive text to be presented in the web interface.
	 *
	 * It should be short and precise.
	 *
	 * Example: "Tag based automatic deletion of files after a given time." (en)
	 *
	 * @since 18.0.0
	 */
	#[\Override]
	public function getDescription(): string {
		return '';
	}

	/**
	 * returns the URL to the icon of the operator for display in the web interface.
	 *
	 * Usually, the implementation would utilize the `imagePath()` method of the
	 * `\OCP\IURLGenerator` instance and simply return its result.
	 *
	 * Example implementation: return $this->urlGenerator->imagePath('myApp', 'cat.svg');
	 *
	 * @since 18.0.0
	 */
	#[\Override]
	public function getIcon(): string {
		return $this->urlGenerator->imagePath('files_accesscontrol', 'app.svg');
	}

	/**
	 * returns whether the operation can be used in the requested scope.
	 *
	 * Scope IDs are defined as constants in OCP\WorkflowEngine\IManager. At
	 * time of writing these are SCOPE_ADMIN and SCOPE_USER.
	 *
	 * For possibly unknown future scopes the recommended behaviour is: if
	 * user scope is permitted, the default behaviour should return `true`,
	 * otherwise `false`.
	 *
	 * @since 18.0.0
	 */
	#[\Override]
	public function isAvailableForScope(int $scope): bool {
		return $scope === IManager::SCOPE_ADMIN;
	}

	/**
	 * returns the id of the entity the operator is designed for
	 *
	 * Example: 'WorkflowEngine_Entity_File'
	 *
	 * @since 18.0.0
	 */
	#[\Override]
	public function getEntityId(): string {
		return File::class;
	}

	/**
	 * As IComplexOperation chooses the triggering events itself, a hint has
	 * to be shown to the user so make clear when this operation is becoming
	 * active. This method returns such a translated string.
	 *
	 * Example: "When a file is accessed" (en)
	 *
	 * @since 18.0.0
	 */
	#[\Override]
	public function getTriggerHint(): string {
		return $this->l->t('File is accessed');
	}

	#[\Override]
	public function onEvent(string $eventName, Event $event, IRuleMatcher $ruleMatcher): void {
		// Noop
	}

	private function getNode(string $path, IMountPoint $mountPoint, ICacheEntry|array|null $cacheEntry = null): ?Node {
		$fullPath = $mountPoint->getMountPoint() . $path;
		if (!$cacheEntry) {
			$cacheEntry = $mountPoint->getStorage()?->getCache()->get($path);
		}
		if (!$cacheEntry) {
			return null;
		}

		// todo: LazyNode?
		$info = new FileInfo($fullPath, $mountPoint->getStorage(), $path, $cacheEntry, $mountPoint);
		$isDir = $info->getType() === \OCP\Files\FileInfo::TYPE_FOLDER;
		$view = new View('');
		if ($isDir) {
			return new Folder($this->rootFolder, $view, $path, $info);
		}
		return new \OC\Files\Node\File($this->rootFolder, $view, $path, $info);
	}
}
