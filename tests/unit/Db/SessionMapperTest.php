<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Junovy Hosting
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Tests\Unit\Db;

use OCA\UserOIDC\Db\Session;
use OCA\UserOIDC\Db\SessionMapper;
use OCP\IDBConnection;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('requires-nextcloud')]
class SessionMapperTest extends TestCase {

	public function testMoveToNcSessionRestartsTheLifetime(): void {
		$mapper = $this->getMockBuilder(SessionMapper::class)
			->setConstructorArgs([$this->createMock(IDBConnection::class), $this->createMock(ICrypto::class)])
			->onlyMethods(['update'])
			->getMock();
		$mapper->expects(self::once())->method('update')->willReturnArgument(0);

		$session = new Session();
		$session->setSid('idp-session');
		$session->setAuthtokenId(1);
		$session->setNcSessionId('old-session');
		$session->setCreatedAt(1000);
		$before = time();

		$moved = $mapper->moveToNcSession($session, 2, 'new-session');

		self::assertSame('idp-session', $moved->getSid());
		self::assertSame(2, $moved->getAuthtokenId());
		self::assertSame('new-session', $moved->getNcSessionId());
		self::assertGreaterThanOrEqual($before, $moved->getCreatedAt());
	}
}
