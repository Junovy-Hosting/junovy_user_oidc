<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Junovy Hosting
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Tests\Unit\Listener;

use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\IToken;
use OCA\UserOIDC\Db\Session;
use OCA\UserOIDC\Db\SessionMapper;
use OCA\UserOIDC\Listener\RememberedLoginListener;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\EventDispatcher\Event;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\User\Events\UserLoggedInWithCookieEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RememberedLoginListenerTest extends TestCase {

	private LoggerInterface&MockObject $logger;
	private SessionMapper&MockObject $sessionMapper;
	private IProvider&MockObject $authTokenProvider;
	private ISession&MockObject $session;
	private IRequest&MockObject $request;
	private RememberedLoginListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->authTokenProvider = $this->createMock(IProvider::class);
		$this->session = $this->createMock(ISession::class);
		$this->request = $this->createMock(IRequest::class);
		$this->listener = new RememberedLoginListener(
			$this->logger,
			$this->sessionMapper,
			$this->authTokenProvider,
			$this->session,
			$this->request,
		);
	}

	private function rememberedLoginOf(string $userId): UserLoggedInWithCookieEvent {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		return new UserLoggedInWithCookieEvent($user, null);
	}

	public function testMovesOidcSessionToRenewedSession(): void {
		$oidcSession = new Session();
		$token = $this->createMock(IToken::class);
		$token->method('getId')->willReturn(42);
		$this->request->method('getCookie')->with('nc_session_id')->willReturn('old-session');
		$this->session->method('getId')->willReturn('new-session');
		$this->authTokenProvider->method('getToken')->with('new-session')->willReturn($token);
		$this->sessionMapper->expects(self::once())
			->method('findSessionByNcSessionIdAndUid')
			->with('old-session', 'ann')
			->willReturn($oidcSession);
		$this->sessionMapper->expects(self::once())
			->method('moveToNcSession')
			->with($oidcSession, 42, 'new-session');

		$this->listener->handle($this->rememberedLoginOf('ann'));
	}

	public function testIgnoresUsersWithoutOidcSession(): void {
		$this->request->method('getCookie')->willReturn('old-session');
		$this->sessionMapper->method('findSessionByNcSessionIdAndUid')->willThrowException(new DoesNotExistException(''));
		$this->sessionMapper->expects(self::never())->method('moveToNcSession');
		$this->logger->expects(self::never())->method('error');

		$this->listener->handle($this->rememberedLoginOf('ann'));
	}

	public function testMissingAuthTokenDoesNotBreakTheLogin(): void {
		$this->request->method('getCookie')->willReturn('old-session');
		$this->session->method('getId')->willReturn('new-session');
		$this->sessionMapper->method('findSessionByNcSessionIdAndUid')->willReturn(new Session());
		$this->authTokenProvider->method('getToken')->willThrowException(new InvalidTokenException());
		$this->sessionMapper->expects(self::never())->method('moveToNcSession');
		$this->logger->expects(self::once())->method('error');

		$this->listener->handle($this->rememberedLoginOf('ann'));
	}

	public function testIgnoresOtherEvents(): void {
		$this->sessionMapper->expects(self::never())->method('findSessionByNcSessionIdAndUid');

		$this->listener->handle(new Event());
	}
}
