<?php declare(strict_types=1);

namespace App\Helpers;

/**
 * The company's schema.org business card (JSON-LD), which search engines and AI assistants read
 * the name, address, phone… from — built from the "Kontaktní údaje" block, so the details are entered in one place only.
 */
final class LocalBusinessJsonLd
{
	private const array CZECH_COUNTRY_NAMES =['česká republika', 'česko', 'czech republic', 'czechia'];

	/**
	 * @param array<string, mixed> $contactInfo content of a `contact_info` component
	 * @return array<string, mixed>|null null without a company name: a business card has to name the business
	 */
	public static function fromContactInfo(array $contactInfo, string $siteUrl, ?string $logoUrl): ?array
	{
		$text = fn (string $key): string => is_string($contactInfo[$key] ?? null) ? trim($contactInfo[$key]) : '';

		$name = $text('company');
		if ($name === '') {
			return null;
		}

		// the studio is where clients come; the billing address (registered office) stands in when there is none
		$address = self::postalAddress($text('studio_address') ?: $text('billing_address'));
		$data = [
			'@context' => 'https://schema.org',
			'@type' => $address !== null ? 'LocalBusiness' : 'Organization',
			'name' => $name,
			'url' => $siteUrl,
			'logo' => $logoUrl,
			'image' => $logoUrl,
			'email' => $text('email'),
			'telephone' => $text('phone'),
			'address' => $address,
			'taxID' => $text('ico'),
			'vatID' => str_replace(' ', '', $text('dic')),
			'sameAs' => LinkList::parse($text('social'))
				|> (fn (array $links): array => array_column($links, 'url'))
				// a network's front page (the block's placeholder) identifies nobody
				|> (fn (array $urls): array => array_filter($urls, fn (string $url): bool => trim((string) parse_url($url, PHP_URL_PATH), '/') !== ''))
				|> array_values(...),
		];

		return array_filter($data, fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
	}

	/**
	 * Splits a multiline address at the line that starts with a postcode ("615 00 Brno"):
	 * the lines above are the street, the ones below the country.
	 *
	 * @return array<string, string>|null
	 */
	private static function postalAddress(string $address): ?array
	{
		$lines = (preg_split('~\R~u', $address) ?: [])
			|> (fn (array $lines): array => array_map(trim(...), $lines))
			|> (fn (array $lines): array => array_filter($lines, fn (string $line): bool => $line !== ''))
			|> array_values(...);
		if ($lines === []) {
			return null;
		}

		foreach ($lines as $index => $line) {
			if (preg_match('~^(\d{3} ?\d{2})\s+(.+)$~u', $line, $match)) {
				$country = implode(', ', array_slice($lines, $index + 1));
				return array_filter([
					'@type' => 'PostalAddress',
					'streetAddress' => implode(', ', array_slice($lines, 0, $index)),
					'postalCode' => $match[1],
					'addressLocality' => $match[2],
					// Google asks for the ISO code
					'addressCountry' => in_array(mb_strtolower($country), self::CZECH_COUNTRY_NAMES, true) ? 'CZ' : $country,
				], fn (string $value): bool => $value !== '');
			}
		}

		return ['@type' => 'PostalAddress', 'streetAddress' => implode(', ', $lines)];
	}
}
