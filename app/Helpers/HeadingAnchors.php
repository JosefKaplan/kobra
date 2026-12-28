<?php declare(strict_types=1);

namespace App\Helpers;

use Nette\Utils\Html;
use Nette\Utils\Strings;

/** Gives the headings of a sanitized rich text an id made of their text, so links can target them (#nas-tym). */
final class HeadingAnchors
{
	public static function addTo(string $html): string
	{
		return Strings::replace($html, '~<(h[2-5])\b([^>]*)>(.*?)</\1>~s', function (array $match): string {
			[$heading, $tag, $attributes, $content] = $match;
			$id = Strings::webalize(Html::htmlToText($content));

			return $id === '' ? $heading : "<$tag id=\"$id\"$attributes>$content</$tag>";
		});
	}
}
