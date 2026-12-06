<?php

declare(strict_types=1);

namespace OCA\FullTextSearch_PgSql\AppInfo;

use OCA\FullTextSearch_PgSql\Listener\DrawingContentListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\EventDispatcher\GenericEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'fulltextsearch_pgsql';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		// All services are autowired; the platform is registered through appinfo/info.xml.
		// The Files provider sends no content for drawings; this listener supplies it.
		$context->registerEventListener(GenericEvent::class, DrawingContentListener::class);
	}

	public function boot(IBootContext $context): void {
	}
}
