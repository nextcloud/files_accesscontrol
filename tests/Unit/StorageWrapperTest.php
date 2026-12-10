<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesAccessControl\Tests\Unit;

use OC\Files\Storage\Storage;
use OCA\FilesAccessControl\Operation;
use OCA\FilesAccessControl\StorageWrapper;
use OCP\Constants;
use OCP\Files\Cache\ICache;
use OCP\Files\ForbiddenException;
use OCP\Files\Mount\IMountPoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class StorageWrapperTest extends TestCase {
	protected Storage&MockObject $storage;
	protected Operation&MockObject $operation;

	/** @var IMountPoint|MockObject */
	protected $mountPoint;

	protected function setUp(): void {
		parent::setUp();

		$this->storage = $this->createMock(Storage::class);
		$this->operation = $this->createMock(Operation::class);

		$this->mountPoint = $this->createMock(IMountPoint::class);
		$this->mountPoint->method('getMountPoint')
			->willReturn('mountPoint');
		$this->mountPoint->method('getStorage')
			->willReturn($this->storage);
	}

	protected function getInstance(array $methods = []): StorageWrapper&MockObject {
		return $this->getMockBuilder(StorageWrapper::class)
			->setConstructorArgs([
				[
					'storage' => $this->storage,
					'mountPoint' => 'mountPoint',
					'mount' => $this->mountPoint,
					'operation' => $this->operation,
				]
			])
			->onlyMethods($methods)
			->getMock();
	}

	public static function dataCheckFileAccess(): array {
		return [
			['path1', true],
			['path2', false],
		];
	}

	#[DataProvider('dataCheckFileAccess')]
	public function testCheckFileAccess(string $path, bool $isDir): void {
		$storage = $this->getInstance();

		$this->operation->expects($this->once())
			->method('checkFileAccess')
			->with($path, $this->mountPoint, $isDir);

		self::invokePrivate($storage, 'checkFileAccess', [$path, $isDir]);
	}

	public function testCheckFileAccessPassesPermissions(): void {
		$storage = $this->getInstance();

		$this->operation->expects($this->once())
			->method('checkFileAccess')
			->with('path', $this->mountPoint, false, null, Constants::PERMISSION_READ);

		self::invokePrivate($storage, 'checkFileAccess', ['path', false, Constants::PERMISSION_READ]);
	}

	public function testCheckFileAccessLogsDenial(): void {
		$storage = $this->getInstance();
		$exception = new ForbiddenException('Access denied', false);

		$this->operation->method('checkFileAccess')
			->willThrowException($exception);
		$this->operation->expects($this->once())
			->method('logAccessDenied')
			->with($this->mountPoint, 'path', Constants::PERMISSION_READ);

		$this->expectExceptionObject($exception);
		self::invokePrivate($storage, 'checkFileAccess', ['path', false, Constants::PERMISSION_READ]);
	}

	public function testCheckFileAccessWithoutAuditDoesNotLogDenial(): void {
		$storage = $this->getInstance();
		$exception = new ForbiddenException('Access denied', false);

		$this->operation->method('checkFileAccess')
			->willThrowException($exception);
		$this->operation->expects($this->never())
			->method('logAccessDenied');

		$this->expectExceptionObject($exception);
		self::invokePrivate($storage, 'checkFileAccess', ['path', false, Constants::PERMISSION_READ, false]);
	}

	public function testIsReadableDoesNotLogDenial(): void {
		$storage = $this->getInstance(['is_dir']);

		$this->operation->method('checkFileAccess')
			->willThrowException(new ForbiddenException('Access denied', false));
		$this->operation->expects($this->never())
			->method('logAccessDenied');

		$this->assertFalse($storage->isReadable('path'));
	}

	public static function dataSinglePath(): array {
		$methods = ['mkdir', 'rmdir', 'file_get_contents', 'unlink', 'getDirectDownload'];

		$tests = [];
		foreach ($methods as $method) {
			if ($method !== 'file_get_contents' && $method !== 'getDirectDownload') {
				$tests[] = [$method, 'path1', true, null];
			}
			$tests[] = [$method, 'path2', false, null];
			$tests[] = [$method, 'path3', true, new ForbiddenException('Access denied', false)];
			$tests[] = [$method, 'path4', false, new ForbiddenException('Access denied', false)];
		}
		return $tests;
	}

	#[DataProvider('dataSinglePath')]
	public function testSinglePath(string $method, string $path, bool $return, ?\Exception $expected): void {
		$storage = $this->getInstance(['checkFileAccess']);

		if (is_null($expected)) {
			$storage->expects($this->once())
				->method('checkFileAccess')
				->with($path);

			$this->storage->expects($this->once())
				->method($method)
				->with($path)
				->willReturn($return);

			$this->assertSame($return, self::invokePrivate($storage, $method, [$path]));
		} else {
			$storage->expects($this->once())
				->method('checkFileAccess')
				->with($path)
				->willThrowException($expected);

			$this->storage->expects($this->never())
				->method($method)
				->with($path)
				->willReturn($return);

			try {
				self::invokePrivate($storage, $method, [$path]);
				$this->fail('Should throw an exception before this');
			} catch (\Exception $e) {
				$this->assertSame($expected, $e);
			}
		}
	}

	public static function dataSinglePathOverWritten(): array {
		$methods = ['isCreatable', 'isReadable', 'isUpdatable', 'isDeletable'];

		$tests = [];
		foreach ($methods as $method) {
			$tests[] = [$method, 'path1', true, null, true];
			$tests[] = [$method, 'path2', false, null, false];
			$tests[] = [$method, 'path3', true, new ForbiddenException('Access denied', false), false];
			$tests[] = [$method, 'path4', false, new ForbiddenException('Access denied', false), false];
		}
		return $tests;
	}

	public static function dataGetPermissions(): array {
		return [
			// operation returns null (no rule matched) → unmodified storage permissions
			[null, null, Constants::PERMISSION_ALL, Constants::PERMISSION_ALL],
			// operation returns granted permissions → intersected with storage
			[Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, null, Constants::PERMISSION_ALL, Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE],
			// operation grants more than storage has → storage wins
			[Constants::PERMISSION_ALL, null, Constants::PERMISSION_READ, Constants::PERMISSION_READ],
			// operation throws ForbiddenException → mask (PERMISSION_SHARE only)
			[null, new ForbiddenException('denied', false), Constants::PERMISSION_ALL, Constants::PERMISSION_SHARE],
		];
	}

	#[DataProvider('dataGetPermissions')]
	public function testGetPermissions(?int $operationReturn, ?\Exception $operationException, int $storagePermissions, int $expected): void {
		$storageWrapper = $this->getInstance(['checkFileAccess']);

		if ($operationException !== null) {
			$storageWrapper->method('checkFileAccess')->willThrowException($operationException);
		} else {
			$storageWrapper->method('checkFileAccess')->willReturn($operationReturn);
		}

		$this->storage->method('getPermissions')->willReturn($storagePermissions);

		$this->assertSame($expected, $storageWrapper->getPermissions('path'));
	}

	public static function dataFopenModes(): array {
		$rw = Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE;
		$cw = Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE;
		$crw = Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE | Constants::PERMISSION_READ;
		return [
			['r',   Constants::PERMISSION_READ],
			['rb',  Constants::PERMISSION_READ],
			['r+',  $rw],
			['r+b', $rw],
			['rb+', $rw],
			['w',   $cw],
			['wb',  $cw],
			['w+',  $crw],
			['a',   $cw],
			['a+',  $crw],
			['c',   $cw],
			['c+',  $crw],
			['x',   Constants::PERMISSION_CREATE],
			['x+',  Constants::PERMISSION_CREATE | Constants::PERMISSION_READ],
			['+zpZ', Constants::PERMISSION_ALL], // invalid mode → safe default
		];
	}

	#[DataProvider('dataFopenModes')]
	public function testFopenPermissionMapping(string $mode, int $expectedPermissions): void {
		$storageWrapper = $this->getInstance(['checkFileAccess']);

		$storageWrapper->expects($this->once())
			->method('checkFileAccess')
			->with('path', false, $expectedPermissions);

		$this->storage->method('fopen')->willReturn(false);

		$storageWrapper->fopen('path', $mode);
	}

	#[DataProvider('dataSinglePathOverWritten')]
	public function testSinglePathOverWritten(string $method, string $path, bool $return, ?\Exception $checkAccess, bool $expected): void {
		$storage = $this->getInstance(['checkFileAccess']);

		if ($checkAccess === null) {
			$storage->expects($this->once())
				->method('checkFileAccess')
				->with($path);

			$this->storage->expects($this->once())
				->method($method)
				->with($path)
				->willReturn($return);
		} else {
			$storage->expects($this->once())
				->method('checkFileAccess')
				->with($path)
				->willThrowException($checkAccess);

			$this->storage->expects($this->never())
				->method($method)
				->with($path)
				->willReturn($return);
		}

		$this->assertSame($expected, self::invokePrivate($storage, $method, [$path]));
	}

	public static function dataContentReadingMethods(): array {
		return [
			['hash', ['md5', 'path', false], 'd41d8cd98f00b204e9800998ecf8427e'],
			['getLocalFile', ['path'], '/tmp/localfile'],
		];
	}

	#[DataProvider('dataContentReadingMethods')]
	public function testContentReadingMethodRequiresReadAccess(string $method, array $arguments, string $return): void {
		$storage = $this->getInstance(['checkFileAccess']);

		$storage->expects($this->once())
			->method('checkFileAccess')
			->with('path', false, Constants::PERMISSION_READ);

		$this->storage->expects($this->once())
			->method($method)
			->with(...$arguments)
			->willReturn($return);

		$this->assertSame($return, self::invokePrivate($storage, $method, $arguments));
	}

	#[DataProvider('dataContentReadingMethods')]
	public function testContentReadingMethodDeniedByRule(string $method, array $arguments, string $return): void {
		$storage = $this->getInstance(['checkFileAccess']);
		$expected = new ForbiddenException('Access denied', false);

		$storage->expects($this->once())
			->method('checkFileAccess')
			->with('path', false, Constants::PERMISSION_READ)
			->willThrowException($expected);

		$this->storage->expects($this->never())
			->method($method);

		try {
			self::invokePrivate($storage, $method, $arguments);
			$this->fail('Should throw an exception before this');
		} catch (\Exception $e) {
			$this->assertSame($expected, $e);
		}
	}

	public function testGetDirectDownloadByIdNotSupported(): void {
		$storage = $this->getInstance(['checkFileAccess', 'getCache']);

		$this->storage->expects($this->once())
			->method('getDirectDownloadById')
			->with('42')
			->willReturn(false);
		$storage->expects($this->never())
			->method('getCache');
		$storage->expects($this->never())
			->method('checkFileAccess');

		$this->assertFalse($storage->getDirectDownloadById('42'));
	}

	public function testGetDirectDownloadByIdUnresolvablePath(): void {
		$storage = $this->getInstance(['checkFileAccess', 'getCache']);
		$cache = $this->createMock(ICache::class);
		$cache->method('getPathById')
			->with(42)
			->willReturn(null);
		$storage->method('getCache')
			->willReturn($cache);

		$storage->expects($this->never())
			->method('checkFileAccess');
		$this->storage->expects($this->once())
			->method('getDirectDownloadById')
			->with('42')
			->willReturn(['expiration' => 3600, 'url' => 'https://example.com/signed']);

		$this->assertFalse($storage->getDirectDownloadById('42'));
	}

	public function testGetDirectDownloadByIdRequiresReadAccess(): void {
		$storage = $this->getInstance(['checkFileAccess', 'getCache']);
		$cache = $this->createMock(ICache::class);
		$cache->method('getPathById')
			->with(42)
			->willReturn('path');
		$storage->method('getCache')
			->willReturn($cache);
		$data = ['expiration' => 3600, 'url' => 'https://example.com/signed'];

		$storage->expects($this->once())
			->method('checkFileAccess')
			->with('path', false, Constants::PERMISSION_READ);
		$this->storage->expects($this->once())
			->method('getDirectDownloadById')
			->with('42')
			->willReturn($data);

		$this->assertSame($data, $storage->getDirectDownloadById('42'));
	}

	public function testGetDirectDownloadByIdDeniedByRule(): void {
		$storage = $this->getInstance(['checkFileAccess', 'getCache']);
		$cache = $this->createMock(ICache::class);
		$cache->method('getPathById')
			->with(42)
			->willReturn('path');
		$storage->method('getCache')
			->willReturn($cache);
		$expected = new ForbiddenException('Access denied', false);

		$storage->expects($this->once())
			->method('checkFileAccess')
			->with('path', false, Constants::PERMISSION_READ)
			->willThrowException($expected);
		$this->storage->expects($this->once())
			->method('getDirectDownloadById')
			->with('42')
			->willReturn(['expiration' => 3600, 'url' => 'https://example.com/signed']);

		$this->expectExceptionObject($expected);
		$storage->getDirectDownloadById('42');
	}
}
