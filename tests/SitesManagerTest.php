<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\External\Tests;

use OCA\External\AuditLog\Operation;
use OCA\External\Exceptions\InvalidURLException;
use OCA\External\JWTManager;
use OCA\External\SitesManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SitesManagerTest extends TestCase {
	private IAppConfig&MockObject $config;
	private SitesManager $sitesManager;
	/** @var list<CriticalActionPerformedEvent> */
	private array $events = [];

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('groupExists')->willReturn(true);
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willThrowException(new NotFoundException());
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			if ($event instanceof CriticalActionPerformedEvent) {
				$this->events[] = $event;
			}
		});
		$this->sitesManager = new SitesManager(
			$this->createMock(IRequest::class),
			$this->config,
			$groupManager,
			$this->createMock(IUserSession::class),
			$this->createMock(IFactory::class),
			$this->createMock(JWTManager::class),
			$appData,
			$eventDispatcher,
		);
	}

	private function assertEvent(Operation $operation, string $message, array $parameters): void {
		$this->assertCount(1, $this->events);
		$this->assertSame($message, $this->events[0]->getLogMessage());
		$this->assertSame($parameters, $this->events[0]->getParameters());
		if (method_exists($this->events[0], 'getOperation')) {
			$this->assertSame($operation->value, $this->events[0]->getOperation());
		}
	}

	private function withSites(string $sites): void {
		$this->config->method('getValueString')->with('external', 'sites', '')->willReturn($sites);
	}

	public function testAddSiteLogsCreation(): void {
		$this->withSites('');
		$this->config->method('getValueInt')->willReturn(2);

		$this->sitesManager->addSite('Wiki', 'https://wiki.example/?u={uid}', '', SitesManager::TYPE_LINK, SitesManager::DEVICE_ALL, '', ['admin', 'staff'], false);

		$this->assertEvent(Operation::SiteCreated, 'External site %s was created with URL %s for groups %s', [
			'siteId' => 3,
			'url' => 'https://wiki.example/?u={uid}',
			'groups' => 'admin, staff',
		]);
	}

	public function testInvalidSiteIsNotLogged(): void {
		$this->withSites('');

		$this->expectException(InvalidURLException::class);
		try {
			$this->sitesManager->addSite('Wiki', 'not a url', '', SitesManager::TYPE_LINK, SitesManager::DEVICE_ALL, '', [], false);
		} finally {
			$this->assertSame([], $this->events);
		}
	}

	public function testUpdateSiteLogsUpdate(): void {
		$this->withSites('{"4":{"id":4,"name":"Wiki","url":"https://old.example"}}');

		$this->sitesManager->updateSite(4, 'Wiki', 'https://new.example', '', SitesManager::TYPE_LINK, SitesManager::DEVICE_ALL, '', [], false);

		$this->assertEvent(Operation::SiteUpdated, 'External site %s was updated with URL %s for groups %s', [
			'siteId' => 4,
			'url' => 'https://new.example',
			'groups' => '',
		]);
	}

	public function testDeleteSiteLogsDeletion(): void {
		$this->withSites('{"4":{"id":4,"name":"Wiki","url":"https://old.example"}}');

		$this->sitesManager->deleteSite(4);

		$this->assertEvent(Operation::SiteDeleted, 'External site %s was deleted', ['siteId' => 4]);
	}

	public function testDeleteUnknownSiteIsNotLogged(): void {
		$this->withSites('{"4":{"id":4,"name":"Wiki","url":"https://old.example"}}');

		$this->sitesManager->deleteSite(5);

		$this->assertSame([], $this->events);
	}
}
