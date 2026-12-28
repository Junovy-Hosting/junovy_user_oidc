<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Junovy Hosting
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Service;

use OC\Authentication\Token\IProvider;
use OCA\UserOIDC\AuditLog\AuditLogger;
use OCA\UserOIDC\AuditLog\Operation;
use OCA\UserOIDC\Db\Session;
use OCA\UserOIDC\Db\SessionMapper;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\DB\Exception;
use Psr\Log\LoggerInterface;

class SessionRevocationService {

	public function __construct(
		private SessionMapper $sessionMapper,
		private IProvider $authTokenProvider,
		private AuditLogger $auditLogger,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * End the Nextcloud session that belongs to an OIDC session the identity provider no longer accepts
	 *
	 * @param string $auditMessage gets the user ID and $context, in this order
	 * @param array<string, mixed> $context
	 * @throws Exception
	 */
	public function revoke(Session $oidcSession, string $auditMessage, array $context): void {
		// we know the IdP session is closed
		// we need this to prevent requesting the end_session_endpoint when we catch the TokenInvalidatedEvent
		$oidcSession->setIdpSessionClosed(1);
		$this->sessionMapper->update($oidcSession);

		$authTokenId = $oidcSession->getAuthtokenId();
		try {
			$authToken = $this->authTokenProvider->getTokenById($authTokenId);
			$userId = $authToken->getUID();
			$this->authTokenProvider->invalidateTokenById($userId, $authToken->getId());
			$this->auditLogger->log(
				Operation::SESSION_REVOKED,
				$auditMessage,
				['userId' => $userId] + $context + ['authTokenId' => $authToken->getId()],
			);
		} catch (InvalidTokenException $e) {
			$this->logger->warning('[SessionRevocation] Nextcloud session not found', ['authtoken_id' => $authTokenId]);
		}

		// cleanup
		$this->sessionMapper->delete($oidcSession);
	}
}
