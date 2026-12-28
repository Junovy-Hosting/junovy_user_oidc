<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Junovy Hosting
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Cron;

use OCA\UserOIDC\Service\AccountCheckService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class CheckAccounts extends TimedJob {

	public function __construct(
		ITimeFactory $time,
		private AccountCheckService $accountCheckService,
	) {
		parent::__construct($time);
		// every cron run, which is every 5 minutes on a normal setup
		$this->setInterval(4 * 60);
		$this->setAllowParallelRuns(false);
	}

	/**
	 * @param $argument
	 * @return void
	 */
	protected function run($argument): void {
		$this->accountCheckService->run();
	}
}
