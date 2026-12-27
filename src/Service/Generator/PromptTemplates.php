<?php

namespace App\Service\Generator;

use RuntimeException;

/** The prompt files of config/prompts, with their placeholders filled in. */
final readonly class PromptTemplates
{
	private string $directory;

	public function __construct(?string $promptDir = null)
	{
		$this->directory = $promptDir ?? dirname(__DIR__, 3) . '/config/prompts';
	}

	/** @param array<string, string> $vars placeholder, braces included => value */
	public function load(string $name, array $vars = []): string
	{
		$path = $this->directory . '/' . $name . '.txt';
		$template = file_get_contents($path);
		if ($template === false) {
			throw new RuntimeException(sprintf('Prompt template not found: %s', $path));
		}

		// "{file:description_style_pl}" pulls in a shared prompt file: the style rules are also served to
		// agents (GET /agent/vocabulary), which must not get the generator's output contract.
		$template = (string)preg_replace_callback(
			'/\{file:([a-z_]+)\}/',
			fn(array $match) => rtrim($this->load($match[1])),
			$template
		);
		return strtr($template, $vars);
	}
}
