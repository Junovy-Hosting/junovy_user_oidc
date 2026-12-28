<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Junovy Hosting
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Listener;

use OC\Authentication\Token\IProvider;
use OCA\UserOIDC\Db\SessionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\DB\Exception;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IRequest;
use OCP\ISession;
use OCP\Session\Exceptions\SessionNotAvailableException;
use OCP\User\Events\UserLoggedInWithCookieEvent;
use Psr\Log\LoggerInterface;

/**
 * Nextcloud replaces the session and its auth token when the remember-me cookie signs a user in again.
 * The OIDC session has to follow, otherwise a back-channel logout can't find the session it should end.
 *
 * @implements IEventListener<UserLoggedInWithCookieEvent|Event>
 */
class RememberedLoginListener implements IEventListener {

	public function __construct(
		private LoggerInterface $logger,
		private SessionMapper $sessionMapper,
		private IProvider $authTokenProvider,
		private ISession $session,
		private IRequest $request,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserLoggedInWithCookieEvent) {
			return;
		}

		// the server has checked that this session belonged to the user before it dispatched the event
		$oldSessionId = $this->request->getCookie('nc_session_id');
		if (!is_string($oldSessionId) || $oldSessionId === '') {
			return;
		}
		$userId = $event->getUser()->getUID();

		try {
			$oidcSession = $this->sessionMapper->findSessionByNcSessionIdAndUid($oldSessionId, $userId);
		} catch (DoesNotExistException $e) {
			$this->logger->debug('[RememberedLoginListener] No OIDC session for this remembered login', ['user_id' => $userId]);
			return;
		} catch (Exception|MultipleObjectsReturnedException $e) {
			$this->logger->error('[RememberedLoginListener] Could not look up the OIDC session of a remembered login', [
				'user_id' => $userId,
				'exception' => $e,
			]);
			return;
		}

		try {
			$sessionId = $this->session->getId();
			$this->sessionMapper->moveToNcSession(
				$oidcSession,
				$this->authTokenProvider->getToken($sessionId)->getId(),
				$sessionId,
			);
		} catch (Exception|InvalidTokenException|SessionNotAvailableException $e) {
			$this->logger->error('[RememberedLoginListener] Could not move the OIDC session to the renewed session', [
				'user_id' => $userId,
				'exception' => $e,
			]);
		}
	}
}
