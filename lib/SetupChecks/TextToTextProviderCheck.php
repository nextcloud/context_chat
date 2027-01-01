<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\SetupChecks;

use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\TaskTypes\TextToText;

class TextToTextProviderCheck implements ISetupCheck {
	public function __construct(
		private IL10N $l10n,
		private IManager $taskProcessingManager,
	) {
	}

	public function getCategory(): string {
		return 'ai';
	}

	public function getName(): string {
		return $this->l10n->t('Context Chat text generation provider');
	}

	public function run(): SetupResult {
		if (!in_array(TextToText::ID, $this->taskProcessingManager->getAvailableTaskTypeIds(), true)) {
			return SetupResult::warning($this->l10n->t('No text generation provider is available, so Context Chat cannot answer questions. Install a provider app or enable the text generation task type in the "Assistant" administration settings.'));
		}
		return SetupResult::success($this->l10n->t('A text generation provider is available.'));
	}
}
