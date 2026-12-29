<?php declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// the login form starts the session in the middle of rendering, which needs a buffer even where the hosting's output_buffering is off
ob_start();

$bootstrap = new App\Bootstrap;
$container = $bootstrap->bootWebApplication();
$application = $container->getByType(Nette\Application\Application::class);
$application->run();
