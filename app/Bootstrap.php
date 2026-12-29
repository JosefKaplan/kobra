<?php declare(strict_types=1);

namespace App;

use Nette;
use Nette\Bootstrap\Configurator;
use Nette\Utils\FileSystem;
use Tracy\Debugger;


class Bootstrap
{
	private readonly Configurator $configurator;
	private readonly string $rootDir;


	public function __construct()
	{
		$this->rootDir = dirname(__DIR__);
		$this->configurator = new Configurator;
		$this->configurator->setTempDirectory($this->rootDir . '/temp');
		// Nette derives %wwwDir% from the entry script's directory, so it's www/ under www/index.php but
		// bin/ under bin/console. Services that build filesystem paths from it (ImageUploader's
		// %wwwDir%/uploads in services.neon) must get the same answer from both — pin it explicitly.
		$this->configurator->addStaticParameters(['wwwDir' => $this->rootDir . '/www']);
	}


	public function bootWebApplication(): Nette\DI\Container
	{
		// PHP's own "X-Powered-By: PHP/8.x" (expose_php, a php.ini setting the hosting may not let us change)
		header_remove('X-Powered-By');
		$this->initializeEnvironment();
		$this->setupContainer();
		return $this->configurator->createContainer();
	}


	public function initializeEnvironment(): void
	{
		// Debug mode (Tracy with source code, paths, SQL) only for web requests in the local Docker setup, never by
		// Nette's detection: behind a proxy on the hosting every visitor could come from 127.0.0.1 and get it.
		// The console stays in non-debug mode.
		$this->configurator->setDebugMode(self::isLocalDocker() && PHP_SAPI !== 'cli');

		// an FTP client may skip empty folders, and without these two every page (log/) or the login (sessions/) is an error 500
		FileSystem::createDir($this->rootDir . '/log');
		FileSystem::createDir($this->rootDir . '/temp/sessions');

		$this->configurator->enableTracy($this->rootDir . '/log');
		// two-factor secrets and codes must not end up in the error reports in log/ (Tracy hides only keys named exactly "password")
		array_push(Debugger::getBlueScreen()->keysToHide, 'passwordHash', 'totpSecret', 'totpEncryptionKey', 'encryptionKey', 'newSecret', 'enrolmentSecret', 'enrolmentQr', 'recoveryCodes', 'secret', 'code');
	}


	private function setupContainer(): void
	{
		$configDir = $this->rootDir . '/config';
		$this->configurator->addConfig($configDir . '/common.neon');
		$this->configurator->addConfig($configDir . '/services.neon');

		// Machine-specific overrides (DB credentials, debug mode…) — not committed to git
		if (is_file($configDir . '/local.neon')) {
			$this->configurator->addConfig($configDir . '/local.neon');
			// Part of the cached container's key: production mode never notices a changed config, so on the server
			// a corrected database password would do nothing until someone deleted temp/cache.
			$this->configurator->addStaticParameters(['localConfigTime' => filemtime($configDir . '/local.neon')]);
		}

		// After local.neon, which belongs to the Mac: in Docker the database is the `db` container
		if (self::isLocalDocker()) {
			$this->configurator->addConfig($configDir . '/docker.neon');
		}
	}


	/** Set by compose.yaml, which is local development only (published on the Mac's 127.0.0.1). */
	private static function isLocalDocker(): bool
	{
		return getenv('KOBRA_DOCKER') === '1';
	}
}
