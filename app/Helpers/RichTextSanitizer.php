<?php

declare(strict_types=1);

namespace App\Helpers;

use HTMLPurifier;
use HTMLPurifier_AttrDef_Enum;
use HTMLPurifier_Config;
use HTMLPurifier_TagTransform_Simple;
use Nette\Utils\FileSystem;

/**
 * Sanitizes HTML posted from the Quill rich-text editor before it is persisted.
 * Defense in depth: the client-side toolbar already restricts formatting to the
 * same allowlist, but posted HTML is never trusted as-is.
 */
final class RichTextSanitizer
{
	/** Names of the editor's text colors; must match TEXT_COLORS in richtext.js and $rich-text-colors in _colors.scss. */
	private const array TEXT_COLORS = ['black100', 'black90', 'black80', 'black70', 'violet', 'raspberry', 'terracotta', 'olive', 'teal'];

	private ?HTMLPurifier $purifier = null;

	public function __construct(
		private readonly string $cacheDir,
	) {
	}

	public function sanitize(string $html): string
	{
		$clean = $this->getPurifier()->purify($html);

		$textOnly = trim(str_replace("\u{a0}", '', strip_tags(str_replace('&nbsp;', "\u{a0}", $clean))));
		return $textOnly === '' ? '' : $clean;
	}

	private function getPurifier(): HTMLPurifier
	{
		if ($this->purifier !== null) {
			return $this->purifier;
		}

		FileSystem::createDir($this->cacheDir);

		$config = HTMLPurifier_Config::createDefault();
		$config->set('Core.Encoding', 'UTF-8');
		$config->set('HTML.Doctype', 'HTML 4.01 Transitional');
		// Quill toolbar output (assets/admin/richtext.js): headings, bold/italic/underline/strike, links, lists,
		// blockquote, alignment as a class on the block and text color as a class on a span or directly on the inline tag.
		$config->set('HTML.Allowed', 'h2[class],h3[class],h4[class],h5[class],p[class],br,strong[class],em[class],u[class],s[class],span[class],a[href|title|class],ul,ol,li[data-list|class],blockquote[class]');
		$config->set('Attr.AllowedClasses', [
			'ql-align-center', 'ql-align-right', 'ql-align-justify',
			...array_map(static fn(string $name): string => "ql-color-$name", self::TEXT_COLORS),
		]);
		$config->set('AutoFormat.RemoveSpansWithoutAttributes', true);
		$config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
		$config->set('HTML.TargetBlank', true);
		$config->set('Cache.SerializerPath', $this->cacheDir);

		// Quill 2 marks bullet vs. ordered list items via data-list rather than <ul> vs <ol>.
		$definition = $config->getHTMLDefinition(true);
		$definition->addAttribute('li', 'data-list', new HTMLPurifier_AttrDef_Enum(['bullet', 'ordered']));

		// Levels the toolbar doesn't offer (text pasted from Word): the nearest one, not a heading stripped to bare text.
		$definition->getAnonymousModule()->info_tag_transform = [
			'h1' => new HTMLPurifier_TagTransform_Simple('h2'),
			'h6' => new HTMLPurifier_TagTransform_Simple('h5'),
		];

		return $this->purifier = new HTMLPurifier($config);
	}
}
