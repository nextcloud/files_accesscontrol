<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesAccessControl;

use OC\Files\Storage\Storage;
use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Constants;
use OCP\Files\Cache\ICache;
use OCP\Files\ForbiddenException;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use OCP\Files\Storage\IWriteStreamStorage;

class StorageWrapper extends Wrapper implements IWriteStreamStorage {
	protected readonly Operation $operation;
	public readonly string $mountPoint;
	/** @var int-mask-of<Constants::PERMISSION_*> */
	protected readonly int $mask;
	protected readonly IMountPoint $mount;

	public function __construct(array $parameters) {
		parent::__construct($parameters);
		$this->operation = $parameters['operation'];
		$this->mountPoint = $parameters['mountPoint'];
		$this->mount = $parameters['mount'];

		$this->mask = Constants::PERMISSION_ALL
			& ~Constants::PERMISSION_READ
			& ~Constants::PERMISSION_CREATE
			& ~Constants::PERMISSION_UPDATE
			& ~Constants::PERMISSION_DELETE;
	}

	/**
	 * Denials are recorded in the audit log unless $audit is false.
	 *
	 * @see Operation::checkFileAccess()
	 * @throws ForbiddenException
	 */
	protected function checkFileAccess(string $path, ?bool $isDir = null, ?int $permissions = null, bool $audit = true): ?int {
		$permissions ??= Constants::PERMISSION_ALL;
		try {
			return $this->operation->checkFileAccess($path, $this->mount, is_bool($isDir) ? $isDir : $this->is_dir($path), null, $permissions);
		} catch (ForbiddenException $e) {
			if ($audit) {
				$this->operation->logAccessDenied($this->mount, $path, $permissions);
			}
			throw $e;
		}
	}

	/*
	 * Storage wrapper methods
	 */

	/**
	 * see http://php.net/manual/en/function.mkdir.php
	 *
	 * @param string $path
	 * @return bool
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function mkdir(string $path): bool {
		$this->checkFileAccess($path, true, Constants::PERMISSION_CREATE);
		return $this->storage->mkdir($path);
	}

	/**
	 * see http://php.net/manual/en/function.rmdir.php
	 *
	 * @param string $path
	 * @return bool
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function rmdir(string $path): bool {
		$this->checkFileAccess($path, true, Constants::PERMISSION_DELETE);
		return $this->storage->rmdir($path);
	}

	/**
	 * check if a file can be created in $path
	 *
	 * @param string $path
	 * @return bool
	 */
	#[\Override]
	public function isCreatable(string $path): bool {
		try {
			$this->checkFileAccess($path, null, Constants::PERMISSION_CREATE, false);
		} catch (ForbiddenException) {
			return false;
		}
		return $this->storage->isCreatable($path);
	}

	/**
	 * check if a file can be read
	 *
	 * @param string $path
	 * @return bool
	 */
	#[\Override]
	public function isReadable(string $path): bool {
		try {
			$this->checkFileAccess($path, null, Constants::PERMISSION_READ, false);
		} catch (ForbiddenException) {
			return false;
		}
		return $this->storage->isReadable($path);
	}

	/**
	 * check if a file can be written to
	 *
	 * @param string $path
	 * @return bool
	 */
	#[\Override]
	public function isUpdatable(string $path): bool {
		try {
			$this->checkFileAccess($path, null, Constants::PERMISSION_UPDATE, false);
		} catch (ForbiddenException) {
			return false;
		}
		return $this->storage->isUpdatable($path);
	}

	/**
	 * check if a file can be deleted
	 *
	 * @param string $path
	 * @return bool
	 */
	#[\Override]
	public function isDeletable(string $path): bool {
		try {
			$this->checkFileAccess($path, null, Constants::PERMISSION_DELETE, false);
		} catch (ForbiddenException) {
			return false;
		}
		return $this->storage->isDeletable($path);
	}

	/**
	 * @return int-mask-of<Constants::PERMISSION_*>
	 */
	#[\Override]
	public function getPermissions(string $path): int {
		try {
			$permissions = $this->checkFileAccess($path, null, 0, false);
		} catch (ForbiddenException) {
			return $this->mask;
		}

		if ($permissions !== null) {
			// override with permissions granted by the operation, if any
			return $permissions & $this->storage->getPermissions($path);
		}

		return $this->storage->getPermissions($path);
	}

	/**
	 * see http://php.net/manual/en/function.file_get_contents.php
	 *
	 * @param string $path
	 * @return string|false
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function file_get_contents(string $path): string|false {
		$this->checkFileAccess($path, false, Constants::PERMISSION_READ);
		return $this->storage->file_get_contents($path);
	}

	/**
	 * see http://php.net/manual/en/function.file_put_contents.php
	 *
	 * @param string $path
	 * @param mixed $data
	 * @return int|float|false
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function file_put_contents(string $path, mixed $data): int|float|false {
		$this->checkFileAccess($path, false, Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE);
		return $this->storage->file_put_contents($path, $data);
	}

	/**
	 * see http://php.net/manual/en/function.unlink.php
	 *
	 * @param string $path
	 * @return bool
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function unlink(string $path): bool {
		$this->checkFileAccess($path, false, Constants::PERMISSION_DELETE);
		return $this->storage->unlink($path);
	}

	/**
	 * see http://php.net/manual/en/function.rename.php
	 *
	 * @param string $source
	 * @param string $target
	 * @return bool
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function rename(string $source, string $target): bool {
		$isDir = $this->is_dir($source);
		$this->checkFileAccess($source, $isDir, Constants::PERMISSION_READ | Constants::PERMISSION_DELETE);
		$this->checkFileAccess($target, $isDir, Constants::PERMISSION_CREATE);
		return $this->storage->rename($source, $target);
	}

	/**
	 * see http://php.net/manual/en/function.copy.php
	 *
	 * @param string $path1
	 * @param string $path2
	 * @return bool
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function copy(string $source, string $target): bool {
		$isDir = $this->is_dir($source);
		$this->checkFileAccess($source, $isDir, Constants::PERMISSION_READ);
		$this->checkFileAccess($target, $isDir, Constants::PERMISSION_CREATE);
		return $this->storage->copy($source, $target);
	}

	/**
	 * see http://php.net/manual/en/function.fopen.php
	 *
	 * @param string $path
	 * @param string $mode
	 * @return resource|false
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function fopen(string $path, string $mode) {
		$hasPlus = str_contains($mode, '+');
		$isRead = str_contains($mode, 'r');
		$isExclusive = str_contains($mode, 'x');
		$isWac = str_contains($mode, 'w') || str_contains($mode, 'a') || str_contains($mode, 'c');
		$checkPermissions = match (true) {
			$isWac => Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE | ($hasPlus ? Constants::PERMISSION_READ : 0),
			$isExclusive => Constants::PERMISSION_CREATE | ($hasPlus ? Constants::PERMISSION_READ : 0),
			$isRead => Constants::PERMISSION_READ | ($hasPlus ? Constants::PERMISSION_UPDATE : 0),
			default => Constants::PERMISSION_ALL,
		};

		$this->checkFileAccess($path, false, $checkPermissions);
		return $this->storage->fopen($path, $mode);
	}

	/**
	 * see http://php.net/manual/en/function.hash-file.php
	 *
	 * @param string $type
	 * @param string $path
	 * @param bool $raw
	 * @return string|false
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function hash(string $type, string $path, bool $raw = false): string|false {
		$this->checkFileAccess($path, false, Constants::PERMISSION_READ);
		return $this->storage->hash($type, $path, $raw);
	}

	/**
	 * @param string $path
	 * @return string|false
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function getLocalFile(string $path): string|false {
		$this->checkFileAccess($path, false, Constants::PERMISSION_READ);
		return $this->storage->getLocalFile($path);
	}

	/**
	 * see http://php.net/manual/en/function.touch.php
	 * If the backend does not support the operation, false should be returned
	 *
	 * @param string $path
	 * @param int $mtime
	 * @return bool
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function touch(string $path, ?int $mtime = null): bool {
		$this->checkFileAccess($path, false, Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE);
		return $this->storage->touch($path, $mtime);
	}

	/**
	 * get a cache instance for the storage
	 *
	 * @param string $path
	 * @param ?IStorage $storage (optional) the storage to pass to the cache
	 * @return ICache
	 */
	#[\Override]
	public function getCache(string $path = '', ?IStorage $storage = null): ICache {
		if (!$storage) {
			$storage = $this;
		}
		$cache = $this->storage->getCache($path, $storage);
		return new CacheWrapper($cache, $this->mount, $this->operation);
	}

	/**
	 * A custom storage implementation can return a url for direct download of a give file.
	 *
	 * For now the returned array can hold the parameter url - in future more attributes might follow.
	 *
	 * @param string $path
	 * @return array{expiration: ?int, url: ?string}|false
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function getDirectDownload(string $path): array|false {
		$this->checkFileAccess($path, false, Constants::PERMISSION_READ);
		return $this->storage->getDirectDownload($path);
	}

	/**
	 * A custom storage implementation can return a url for direct download of a give file.
	 *
	 * For now the returned array can hold the parameter url - in future more attributes might follow.
	 *
	 * @param string $fileId
	 * @return array{expiration: ?int, url: ?string}|false
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function getDirectDownloadById(string $fileId): array|false {
		// We first check if something is providing direct download, to save ID to path resolution
		$data = $this->storage->getDirectDownloadById($fileId);
		if ($data === false) {
			return false;
		}

		$path = $this->getCache()->getPathById((int)$fileId);
		if ($path === null) {
			return false;
		}

		// We would have actually a result, so lets see if the user should be able to access it
		$this->checkFileAccess($path, false, Constants::PERMISSION_READ);
		return $data;
	}

	/**
	 * @param IStorage $sourceStorage
	 * @param string $sourceInternalPath
	 * @param string $targetInternalPath
	 * @return bool
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function copyFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		if ($sourceStorage === $this) {
			return $this->copy($sourceInternalPath, $targetInternalPath);
		}

		$this->checkFileAccess($targetInternalPath, $sourceStorage->is_dir($sourceInternalPath), Constants::PERMISSION_CREATE);
		return $this->storage->copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	/**
	 * @param IStorage $sourceStorage
	 * @param string $sourceInternalPath
	 * @param string $targetInternalPath
	 * @return bool
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		if ($sourceStorage === $this) {
			return $this->rename($sourceInternalPath, $targetInternalPath);
		}

		$this->checkFileAccess($targetInternalPath, $sourceStorage->is_dir($sourceInternalPath), Constants::PERMISSION_CREATE);
		return $this->storage->moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	/**
	 * @throws ForbiddenException
	 */
	#[\Override]
	public function writeStream(string $path, $stream, ?int $size = null): int {
		if (!$this->isPartFile($path)) {
			$this->checkFileAccess($path, false, Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE);
		}

		$result = parent::writeStream($path, $stream, $size);
		if (!$this->isPartFile($path)) {
			return $result;
		}

		// Required for object storage since part file is not in the storage so we cannot check it before moving it to the storage
		// As an alternative we might be able to check on the cache update/insert/delete though the Cache wrapper
		try {
			$this->checkFileAccess($path, false, Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE);
		} catch (\Exception $e) {
			$this->storage->unlink($path);
			throw $e;
		}
		return $result;
	}

	private function isPartFile(string $path): bool {
		$extension = pathinfo($path, PATHINFO_EXTENSION);
		return $extension === 'part';
	}

	public function getMount(): IMountPoint {
		return $this->mount;
	}
}
