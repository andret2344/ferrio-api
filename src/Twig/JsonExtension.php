<?php

namespace App\Twig;

use Override;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

class JsonExtension extends AbstractExtension
{
	#[Override]
	public function getFilters(): array
	{
		return [
			new TwigFilter('json_pretty', $this->jsonPretty(...)),
		];
	}

	/**
	 * A stored JSON object as text to read or edit. The cast keeps an empty one `{}`, not `[]`.
	 *
	 * @param array<string, mixed>|null $object
	 */
	public function jsonPretty(?array $object): string
	{
		if ($object === null) {
			return '';
		}
		return json_encode((object)$object, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}
}
