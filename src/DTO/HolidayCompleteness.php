<?php

namespace App\DTO;

/**
 * What a stored holiday still lacks: its Polish description and its translations. A translation is
 * complete only with both a name and a description.
 */
readonly class HolidayCompleteness
{
	/**
	 * @param list<string> $noName codes of languages whose translation has only a description
	 * @param list<string> $noDescription codes of languages whose translation has only a name
	 * @param list<string> $missing codes of languages with no translation at all
	 */
	public function __construct(
		public bool  $hasDescription,
		public int   $languages,
		public array $noName,
		public array $noDescription,
		public array $missing,
	)
	{
	}

	/** How many things are to be filled in; 0 for a complete holiday. */
	public function gaps(): int
	{
		$gaps = $this->incompleteTranslations();
		if (!$this->hasDescription) {
			$gaps++;
		}
		return $gaps;
	}

	/** Translations that exist, complete or not. */
	public function storedTranslations(): int
	{
		return $this->languages - count($this->missing);
	}

	/** The details as aligned plain text, for a monospace tooltip. */
	public function summary(): string
	{
		$description = 'missing';
		if ($this->hasDescription) {
			$description = 'OK';
		}
		$lines = [
			['Description', $description],
			['Translations', sprintf('%d/%d', $this->languages - $this->incompleteTranslations(), $this->languages)],
		];
		foreach (['no name' => $this->noName, 'no description' => $this->noDescription, 'missing' => $this->missing] as $label => $codes) {
			if ($codes !== []) {
				$lines[] = ['  ' . $label, strtoupper(implode(', ', $codes))];
			}
		}
		return implode("\n", array_map(fn(array $line) => sprintf('%-18s%s', ...$line), $lines));
	}

	private function incompleteTranslations(): int
	{
		return count($this->noName) + count($this->noDescription) + count($this->missing);
	}
}
