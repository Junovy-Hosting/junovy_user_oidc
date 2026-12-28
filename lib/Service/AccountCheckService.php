<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Junovy Hosting
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Service;

use OC\Authentication\Token\IProvider;
use OCA\UserOIDC\Db\Session;
use OCA\UserOIDC\Db\SessionMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\DB\Exception;
use OCP\IConfig;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/**
 * Keycloak only sends a back-channel logout while its own session exists, and never when an account is disabled.
 * So ask Keycloak about everybody with an open session.
 */
class AccountCheckService {

	private const KEEP_ALIVE_INTERVAL = 24 * 60 * 60;

	public function __construct(
		private IConfig $config,
		private ProviderService $providerService,
		private SessionMapper $sessionMapper,
		private KeycloakAdminService $keycloak,
		private SessionRevocationService $revocationService,
		private IProvider $authTokenProvider,
		private ICrypto $crypto,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws Exception
	 */
	public function run(): void {
		$identifier = $this->config->getSystemValue('junovy_user_oidc', [])['account_check_provider'] ?? '';
		if (!is_string($identifier) || $identifier === '') {
			return;
		}
		$provider = $this->providerService->getProviderByIdentifier($identifier);
		if ($provider === null) {
			$this->logger->error('[AccountCheck] account_check_provider is not a known provider', ['identifier' => $identifier]);
			return;
		}

		$sessionsBySub = [];
		foreach ($this->sessionMapper->findSessionsByProvider($provider->getId()) as $oidcSession) {
			$sessionsBySub[$oidcSession->getSub()][] = $oidcSession;
		}

		foreach ($sessionsBySub as $sub => $oidcSessions) {
			try {
				$account = $this->keycloak->getUser((string)$sub);
			} catch (\RuntimeException $e) {
				// no answer is no reason to sign anybody out, and the next request would most likely fail too
				$this->logger->error('[AccountCheck] Could not check accounts in Keycloak, no more sessions are checked in this run', ['exception' => $e]);
				return;
			}
			foreach ($oidcSessions as $oidcSession) {
				$reason = $this->getRevocationReason($account, $oidcSession);
				if ($reason === null) {
					$this->keepSession($oidcSession);
					continue;
				}
				$this->logger->info('[AccountCheck] Ending a session', ['user_id' => $oidcSession->getUserId(), 'reason' => $reason]);
				$this->revocationService->revoke(
					$oidcSession,
					'Session of user %s was revoked because the account at OpenID Connect provider "%s" %s',
					['identifier' => $identifier, 'reason' => $reason, 'providerId' => $provider->getId()],
				);
			}
		}
	}

	private function getRevocationReason(?array $account, Session $oidcSession): ?string {
		if ($account === null) {
			return 'was deleted';
		}
		if (($account['enabled'] ?? null) === false) {
			return 'was disabled';
		}
		// Keycloak sets this when an admin signs somebody out, also if there was no Keycloak session left
		$notBefore = (int)($account['notBefore'] ?? 0);
		if ($notBefore > 0) {
			$signedInAt = $this->getSignInTime($oidcSession);
			if ($signedInAt !== null && $signedInAt < $notBefore) {
				return 'was signed out';
			}
		}
		return null;
	}

	/**
	 * The creation time of the OIDC session is no use here, it restarts on every remembered login
	 */
	private function getSignInTime(Session $oidcSession): ?int {
		try {
			$parts = explode('.', $this->crypto->decrypt((string)$oidcSession->getIdToken()));
			$payload = json_decode((string)base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
			return isset($payload['iat']) ? (int)$payload['iat'] : null;
		} catch (\Exception $e) {
			$this->logger->warning('[AccountCheck] Could not read the stored id token', ['user_id' => $oidcSession->getUserId(), 'exception' => $e]);
			return null;
		}
	}

	/**
	 * CleanupSessions deletes OIDC sessions by creation time, but a session in daily use is never renewed
	 */
	private function keepSession(Session $oidcSession): void {
		$now = $this->timeFactory->getTime();
		if ($oidcSession->getCreatedAt() > $now - self::KEEP_ALIVE_INTERVAL) {
			return;
		}
		try {
			$this->authTokenProvider->getTokenById($oidcSession->getAuthtokenId());
		} catch (InvalidTokenException $e) {
			return;
		}
		$oidcSession->setCreatedAt($now);
		$this->sessionMapper->update($oidcSession);
	}
}
