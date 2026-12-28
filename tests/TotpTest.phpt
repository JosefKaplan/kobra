<?php declare(strict_types=1);

use App\Core\Security\Totp;
use Tester\Assert;

require __DIR__ . '/../vendor/autoload.php';

Tester\Environment::setup();

// RFC 6238, appendix B (SHA-1; the last 6 of its 8 digits), the secret "12345678901234567890"
$secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
	Assert::same(intdiv($time, 30), Totp::matchStep($secret, $code, time: $time));
}

// one step of tolerance on each side: the code of step 1 (30–59 s)
Assert::same(1, Totp::matchStep($secret, '287082', time: 0));
Assert::same(1, Totp::matchStep($secret, '287082', time: 89));
Assert::null(Totp::matchStep($secret, '287082', time: 90));

// a used code never works again
Assert::null(Totp::matchStep($secret, '287082', lastUsedStep: 1, time: 59));
Assert::same(1, Totp::matchStep($secret, '287082', lastUsedStep: 0, time: 59));

// the longest possible link still fits into the QR code
new App\Helpers\QrCode(Totp::uri($secret, str_repeat('Přihlášení – & ', 20), str_repeat('žluťoučký kůň ', 20)));
Assert::contains('issuer=Kobra%20-%20ctecka', Totp::uri($secret, 'Kobra – čtečka', 'admin'));

Assert::null(Totp::matchStep($secret, '', time: 59));
Assert::true(Totp::isValidSecret(Totp::generateSecret()));
Assert::false(Totp::isValidSecret(''));
Assert::false(Totp::isValidSecret('gezdgnbvgy3tqojqgezdgnbvgy3tqojq'));
