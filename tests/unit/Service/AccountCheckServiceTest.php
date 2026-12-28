<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Junovy Hosting
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Tests\Unit\Service;

use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\IToken;
use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Db\Session;
use OCA\UserOIDC\Db\SessionMapper;
use OCA\UserOIDC\Service\AccountCheckService;
use OCA\UserOIDC\Service\KeycloakAdminService;
use OCA\UserOIDC\Service\ProviderService;
use OCA\UserOIDC\Service\SessionRevocationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AccountCheckServiceTest extends TestCase {

	private const NOW = 2_000_000;
	private const SIGNED_IN_AT = 1_000_000;

	private IConfig&MockObject $config;
	private SessionMapper&MockObject $sessionMapper;
	private KeycloakAdminService&MockObject $keycloak;
	private SessionRevocationService&MockObject $revocationService;
	private IProvider&MockObject $authTokenProvider;
	private AccountCheckService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock(IConfig::class);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->keycloak = $this->createMock(KeycloakAdminService::class);
		$this->revocationService = $this->createMock(SessionRevocationService::class);
		$this->authTokenProvider = $this->createMock(IProvider::class);
		$provider = new Provider();
		$provider->setId(1);
		$providerService = $this->createMock(ProviderService::class);
		$providerService->method('getProviderByIdentifier')->with('keycloak')->willReturn($provider);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnArgument(0);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$this->service = new AccountCheckService(
			$this->config,
			$providerService,
			$this->sessionMapper,
			$this->keycloak,
			$this->revocationService,
			$this->authTokenProvider,
			$crypto,
			$time,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function enable(): void {
		$this->config->method('getSystemValue')->willReturn(['account_check_provider' => 'keycloak']);
	}

	private function session(string $sub, int $createdAt = self::NOW): Session {
		$session = new Session();
		$session->setSub($sub);
		$session->setUserId('nc-' . $sub);
		$session->setAuthtokenId(5);
		$session->setCreatedAt($createdAt);
		$session->setIdToken('header.' . rtrim(strtr(base64_encode(json_encode(['iat' => self::SIGNED_IN_AT])), '+/', '-_'), '=') . '.signature');
		return $session;
	}

	public function testDoesNothingByDefault(): void {
		$this->config->method('getSystemValue')->willReturn([]);
		$this->sessionMapper->expects(self::never())->method('findSessionsByProvider');
		$this->keycloak->expects(self::never())->method('getUser');

		$this->service->run();
	}

	public static function dataAccounts(): array {
		return [
			'fine' => [['id' => 'ann', 'enabled' => true, 'notBefore' => 0], false],
			'disabled' => [['id' => 'ann', 'enabled' => false], true],
			'deleted' => [null, true],
			'signed out after signing in' => [['id' => 'ann', 'enabled' => true, 'notBefore' => self::SIGNED_IN_AT + 1], true],
			'signed in after being signed out' => [['id' => 'ann', 'enabled' => true, 'notBefore' => self::SIGNED_IN_AT - 1], false],
			'answer without details' => [['id' => 'ann'], false],
		];
	}

	#[DataProvider('dataAccounts')]
	public function testRevokesSessions(?array $account, bool $revoked): void {
		$this->enable();
		$first = $this->session('ann');
		$second = $this->session('ann');
		$this->sessionMapper->method('findSessionsByProvider')->with(1)->willReturn([$first, $second]);
		$this->keycloak->expects(self::once())->method('getUser')->with('ann')->willReturn($account);
		$this->revocationService->expects(self::exactly($revoked ? 2 : 0))->method('revoke');

		$this->service->run();
	}

	public function testNobodyIsSignedOutWhenKeycloakDoesNotAnswer(): void {
		$this->enable();
		$this->sessionMapper->method('findSessionsByProvider')->willReturn([$this->session('ann'), $this->session('bob')]);
		$this->keycloak->expects(self::once())->method('getUser')->willThrowException(new \RuntimeException('down'));
		$this->revocationService->expects(self::never())->method('revoke');

		$this->service->run();
	}

	public function testKeepsTheSessionOfSomebodyWhoNeverLeaves(): void {
		$this->enable();
		$session = $this->session('ann', self::NOW - 10 * 24 * 60 * 60);
		$this->sessionMapper->method('findSessionsByProvider')->willReturn([$session]);
		$this->keycloak->method('getUser')->willReturn(['id' => 'ann', 'enabled' => true]);
		$this->authTokenProvider->method('getTokenById')->with(5)->willReturn($this->createMock(IToken::class));
		$this->sessionMapper->expects(self::once())->method('update')->with($session);

		$this->service->run();

		self::assertSame(self::NOW, $session->getCreatedAt());
	}
}
