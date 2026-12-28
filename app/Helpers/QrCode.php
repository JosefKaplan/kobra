<?php declare(strict_types=1);

namespace App\Helpers;

use InvalidArgumentException;

/**
 * A small QR code generator (ISO/IEC 18004): byte mode, error correction level M, versions 1 to 10, so up to 213 bytes.
 * It draws the authenticator setup link here, so the secret goes to no online generator.
 */
final class QrCode
{
	/** Version => [error-correction codewords per block, [[number of blocks, data codewords in each], …]]. */
	private const array VERSIONS = [
		1 => [10, [[1, 16]]],
		2 => [16, [[1, 28]]],
		3 => [26, [[1, 44]]],
		4 => [18, [[2, 32]]],
		5 => [24, [[2, 43]]],
		6 => [16, [[4, 27]]],
		7 => [18, [[4, 31]]],
		8 => [22, [[2, 38], [2, 39]]],
		9 => [22, [[3, 36], [2, 37]]],
		10 => [26, [[4, 43], [1, 44]]],
	];
	private const array ALIGNMENT_POSITIONS = [
		1 => [], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50],
	];
	/** The light margin scanners need. */
	private const int QUIET_ZONE = 4;

	/** @var list<list<bool>> rows of modules, true = dark */
	private readonly array $matrix;

	public function __construct(#[\SensitiveParameter] string $text)
	{
		$version = self::chooseVersion(strlen($text));
		$codewords = self::interleaveBlocks($version, self::encodeData($version, $text));

		$best = [];
		$lowestPenalty = PHP_INT_MAX;
		for ($mask = 0; $mask < 8; $mask++) {
			$matrix = self::buildMatrix($version, $codewords, $mask);
			$penalty = self::getPenalty($matrix);
			if ($penalty < $lowestPenalty) {
				[$best, $lowestPenalty] = [$matrix, $penalty];
			}
		}
		$this->matrix = $best;
	}

	/** @return list<list<bool>> */
	public function getMatrix(): array
	{
		return $this->matrix;
	}

	/** Made of numbers only, so it is safe to print unescaped. */
	public function toSvg(): string
	{
		$path = '';
		foreach ($this->matrix as $y => $row) {
			foreach ($row as $x => $isDark) {
				$path .= $isDark ? sprintf('M%d %dh1v1h-1z', $x + self::QUIET_ZONE, $y + self::QUIET_ZONE) : '';
			}
		}
		$size = count($this->matrix) + 2 * self::QUIET_ZONE;

		return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 $size $size\" shape-rendering=\"crispEdges\" role=\"img\" aria-label=\"QR\">"
			. "<path d=\"M0 0h{$size}v{$size}H0z\" fill=\"#fff\"/><path d=\"$path\" fill=\"#000\"/></svg>";
	}

	/** Two rows per line in explicit colours, so it can be scanned from a terminal of any theme. */
	public function toTerminal(): string
	{
		$size = count($this->matrix);
		$isDark = fn (int $x, int $y): bool => $this->matrix[$y][$x] ?? false;

		$lines = '';
		for ($y = -self::QUIET_ZONE; $y < $size + self::QUIET_ZONE; $y += 2) {
			for ($x = -self::QUIET_ZONE; $x < $size + self::QUIET_ZONE; $x++) {
				$lines .= sprintf("\e[%d;%dm▀", $isDark($x, $y) ? 30 : 97, $isDark($x, $y + 1) ? 40 : 107);
			}
			$lines .= "\e[0m\n";
		}

		return $lines;
	}

	private static function chooseVersion(int $length): int
	{
		foreach (array_keys(self::VERSIONS) as $version) {
			if (4 + self::getLengthBits($version) + 8 * $length <= 8 * self::getDataCapacity($version)) {
				return $version;
			}
		}

		throw new InvalidArgumentException('The text is too long for the QR code.');
	}

	private static function getLengthBits(int $version): int
	{
		return $version < 10 ? 8 : 16;
	}

	private static function getDataCapacity(int $version): int
	{
		return array_sum(array_map(fn (array $group): int => $group[0] * $group[1], self::VERSIONS[$version][1]));
	}

	/** @return list<int> */
	private static function encodeData(int $version, #[\SensitiveParameter] string $text): array
	{
		$capacity = self::getDataCapacity($version);
		$bits = '0100' . sprintf('%0' . self::getLengthBits($version) . 'b', strlen($text));
		foreach (str_split($text) as $char) {
			$bits .= sprintf('%08b', ord($char));
		}
		$bits .= str_repeat('0', min(4, 8 * $capacity - strlen($bits)));
		$bits = str_pad($bits, (int) ceil(strlen($bits) / 8) * 8, '0');

		$codewords = array_map(fn (string $byte): int => (int) bindec($byte), str_split($bits, 8));
		for ($padding = 0xEC; count($codewords) < $capacity; $padding ^= 0xEC ^ 0x11) {
			$codewords[] = $padding;
		}

		return $codewords;
	}

	/**
	 * Splits the data into blocks, adds error correction to each and interleaves them.
	 *
	 * @param list<int> $data
	 * @return list<int>
	 */
	private static function interleaveBlocks(int $version, array $data): array
	{
		[$correctionLength, $groups] = self::VERSIONS[$version];
		$dataBlocks = $correctionBlocks = [];
		$offset = 0;
		foreach ($groups as [$count, $size]) {
			for ($i = 0; $i < $count; $i++) {
				$block = array_slice($data, $offset, $size);
				$offset += $size;
				$dataBlocks[] = $block;
				$correctionBlocks[] = self::getErrorCorrection($block, $correctionLength);
			}
		}

		$result = [];
		foreach ([$dataBlocks, $correctionBlocks] as $blocks) {
			$longest = max(array_map(count(...), $blocks));
			for ($i = 0; $i < $longest; $i++) {
				foreach ($blocks as $block) {
					if (isset($block[$i])) {
						$result[] = $block[$i];
					}
				}
			}
		}

		return $result;
	}

	/**
	 * Reed–Solomon.
	 *
	 * @param list<int> $data
	 * @return list<int>
	 */
	private static function getErrorCorrection(array $data, int $length): array
	{
		$generator = [1];
		for ($i = 0, $root = 1; $i < $length; $i++, $root = self::multiply($root, 2)) {
			$next = array_fill(0, count($generator) + 1, 0);
			foreach ($generator as $index => $coefficient) {
				$next[$index] ^= $coefficient;
				$next[$index + 1] ^= self::multiply($coefficient, $root);
			}
			$generator = $next;
		}

		$remainder = array_fill(0, $length, 0);
		foreach ($data as $byte) {
			$factor = $byte ^ array_shift($remainder);
			$remainder[] = 0;
			foreach ($remainder as $i => $value) {
				$remainder[$i] = $value ^ self::multiply($generator[$i + 1], $factor);
			}
		}

		return $remainder;
	}

	/** In GF(256) with the polynomial 0x11D. */
	private static function multiply(int $a, int $b): int
	{
		$product = 0;
		for (; $b > 0; $b >>= 1) {
			if ($b & 1) {
				$product ^= $a;
			}
			$a <<= 1;
			if ($a & 0x100) {
				$a ^= 0x11D;
			}
		}

		return $product;
	}

	/**
	 * @param list<int> $codewords
	 * @return list<list<bool>>
	 */
	private static function buildMatrix(int $version, array $codewords, int $mask): array
	{
		$size = 17 + 4 * $version;
		$dark = $isFunction = array_fill(0, $size, array_fill(0, $size, false));
		$set = function (int $x, int $y, bool $isDark) use (&$dark, &$isFunction): void {
			$dark[$y][$x] = $isDark;
			$isFunction[$y][$x] = true;
		};
		$bit = fn (int $value, int $index): bool => (($value >> $index) & 1) === 1;

		// timing lines
		for ($i = 0; $i < $size; $i++) {
			$set(6, $i, $i % 2 === 0);
			$set($i, 6, $i % 2 === 0);
		}

		// the three corner squares
		foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$centerX, $centerY]) {
			for ($dy = -4; $dy <= 4; $dy++) {
				for ($dx = -4; $dx <= 4; $dx++) {
					[$x, $y] = [$centerX + $dx, $centerY + $dy];
					if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
						$set($x, $y, !in_array(max(abs($dx), abs($dy)), [2, 4], true));
					}
				}
			}
		}

		// alignment squares, except where the corner squares are
		$positions = self::ALIGNMENT_POSITIONS[$version];
		$last = count($positions) - 1;
		foreach ($positions as $i => $centerX) {
			foreach ($positions as $j => $centerY) {
				if (in_array([$i, $j], [[0, 0], [0, $last], [$last, 0]], true)) {
					continue;
				}
				for ($dy = -2; $dy <= 2; $dy++) {
					for ($dx = -2; $dx <= 2; $dx++) {
						$set($centerX + $dx, $centerY + $dy, max(abs($dx), abs($dy)) !== 1);
					}
				}
			}
		}

		// format: level M (00) and the mask, protected by a BCH code
		$remainder = $mask;
		for ($i = 0; $i < 10; $i++) {
			$remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
		}
		$format = (($mask << 10) | $remainder) ^ 0x5412;
		for ($i = 0; $i <= 5; $i++) {
			$set(8, $i, $bit($format, $i));
		}
		$set(8, 7, $bit($format, 6));
		$set(8, 8, $bit($format, 7));
		$set(7, 8, $bit($format, 8));
		for ($i = 9; $i < 15; $i++) {
			$set(14 - $i, 8, $bit($format, $i));
		}
		for ($i = 0; $i < 8; $i++) {
			$set($size - 1 - $i, 8, $bit($format, $i));
		}
		for ($i = 8; $i < 15; $i++) {
			$set(8, $size - 15 + $i, $bit($format, $i));
		}
		$set(8, $size - 8, true);

		if ($version >= 7) {
			$remainder = $version;
			for ($i = 0; $i < 12; $i++) {
				$remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
			}
			$versionBits = ($version << 12) | $remainder;
			for ($i = 0; $i < 18; $i++) {
				[$a, $b] = [$size - 11 + $i % 3, intdiv($i, 3)];
				$set($a, $b, $bit($versionBits, $i));
				$set($b, $a, $bit($versionBits, $i));
			}
		}

		// the data, in two-column strips from the bottom right, masked
		$bitIndex = 0;
		for ($right = $size - 1; $right >= 1; $right -= 2) {
			if ($right === 6) {
				$right = 5;
			}
			for ($vertical = 0; $vertical < $size; $vertical++) {
				$y = (($right + 1) & 2) === 0 ? $size - 1 - $vertical : $vertical;
				foreach ([$right, $right - 1] as $x) {
					if ($isFunction[$y][$x]) {
						continue;
					}
					$isDark = isset($codewords[$bitIndex >> 3]) && $bit($codewords[$bitIndex >> 3], 7 - ($bitIndex & 7));
					$dark[$y][$x] = $isDark !== self::isMasked($mask, $x, $y);
					$bitIndex++;
				}
			}
		}

		return $dark;
	}

	private static function isMasked(int $mask, int $x, int $y): bool
	{
		return match ($mask) {
			0 => ($x + $y) % 2 === 0,
			1 => $y % 2 === 0,
			2 => $x % 3 === 0,
			3 => ($x + $y) % 3 === 0,
			4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
			5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
			6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
			default => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
		};
	}

	/**
	 * How hard the code is to read: the four penalty rules of the standard.
	 *
	 * @param list<list<bool>> $dark
	 */
	private static function getPenalty(array $dark): int
	{
		$size = count($dark);
		$rows = array_map(fn (array $row): string => implode('', array_map(fn (bool $isDark): string => $isDark ? '1' : '0', $row)), $dark);
		$columns = array_map(fn (int $x): string => implode('', array_column(array_map(str_split(...), $rows), $x)), range(0, $size - 1));

		$penalty = 0;
		foreach ([...$rows, ...$columns] as $line) {
			preg_match_all('~0{5,}|1{5,}~', $line, $runs);
			foreach ($runs[0] as $run) {
				$penalty += strlen($run) - 2;
			}
			$penalty += 40 * preg_match_all('~(?=10111010000|00001011101)~', $line);
		}
		for ($y = 0; $y < $size - 1; $y++) {
			for ($x = 0; $x < $size - 1; $x++) {
				if ($dark[$y][$x] === $dark[$y][$x + 1] && $dark[$y][$x] === $dark[$y + 1][$x] && $dark[$y][$x] === $dark[$y + 1][$x + 1]) {
					$penalty += 3;
				}
			}
		}
		$darkCount = substr_count(implode('', $rows), '1');

		return $penalty + 10 * max(0, (int) ceil(abs($darkCount * 20 / $size ** 2 - 10)) - 1);
	}
}
