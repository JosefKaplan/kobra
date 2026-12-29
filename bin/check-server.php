<?php

// Can this server run the app? Run it on the server before the domain is switched to the new site:
//   php8.5 bin/check-server.php
// Changes nothing. Written without new syntax up to the version check, so that an old PHP answers too.

ob_start(); // the app sends headers while it starts, which must come before the output

$root = dirname(__DIR__);
$errors = 0;
$report = function ($ok, $text, $advice = '') use (&$errors) {
	$errors += $ok ? 0 : 1;
	echo $ok ? '  OK     ' : '  CHYBA  ', $text, $ok || $advice === '' ? '' : ' -> ' . $advice, "\n";
	return $ok;
};
$finish = function () use (&$errors) {
	echo $errors === 0 ? "\nVŠE V POŘÁDKU, web se může přepnout.\n" : "\nPOČET CHYB: $errors. Web zatím nepřepínat.\n";
	exit($errors === 0 ? 0 : 1);
};

echo "Kontrola serveru\n\n";

if (!$report(PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80600, 'PHP ' . PHP_VERSION, 'je potřeba PHP 8.5')) {
	$finish();
}

foreach (['pdo_mysql', 'gd', 'exif', 'intl', 'mbstring', 'iconv', 'openssl', 'fileinfo'] as $extension) {
	$report(extension_loaded($extension), "rozšíření $extension", 'zapnout v nastavení PHP');
}
$report(function_exists('imagewebp'), 'gd umí WebP', 'bez něj se nevytvoří náhledy obrázků');

// files.md5 is made by docker/staging/rebuild.sh: finds files FTP lost or damaged
if (is_file("$root/files.md5")) {
	$bad = [];
	foreach (file("$root/files.md5", FILE_IGNORE_NEW_LINES) as $line) {
		[$hash, $file] = explode('  ', $line, 2);
		if (!is_file("$root/$file") || md5_file("$root/$file") !== $hash) {
			$bad[] = $file;
		}
	}
	$report(!$bad, 'nahrané soubory' . ($bad ? ', chybí nebo jsou poškozené: ' . count($bad) : ''), 'nahrát znovu: ' . implode(', ', array_slice($bad, 0, 5)));
}

foreach (['log', 'temp', 'www/uploads', 'www/thumbs'] as $folder) {
	$report(is_writable("$root/$folder"), "zápis do $folder", 'práva 775 i pro podsložky');
}

if (!$report(is_file("$root/config/local.neon"), 'config/local.neon', 'soubor chybí')) {
	$finish();
}
if (!$report(!str_contains(file_get_contents("$root/config/local.neon"), "'DOPLNIT'"), 'config/local.neon je vyplněný', 'přepsat všechna DOPLNIT')) {
	$finish();
}

try {
	require "$root/vendor/autoload.php";
	$container = (new App\Bootstrap)->bootWebApplication();
	$connection = $container->getByType(Doctrine\DBAL\Connection::class);
	$report(true, 'databáze ' . $connection->fetchOne('SELECT VERSION()'));
	$report((int) $connection->fetchOne('SELECT COUNT(*) FROM page_components') > 0, 'obsah v databázi', 'importovat kobra.sql');
	$report($container->getByType(App\Core\Security\RootAdmin::class)->hasTotpSecret(), 'hlavní admin');
} catch (Throwable $e) {
	$report(false, get_class($e), $e->getMessage());
} finally {
	// made by the console's user; PHP on the web may run as another one and couldn't write there
	if (class_exists(Nette\Utils\FileSystem::class)) {
		Nette\Utils\FileSystem::delete("$root/temp/cache");
	}
}

$finish();
