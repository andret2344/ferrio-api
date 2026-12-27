<?php

namespace App\Service\Generator;

final class TaggedAnswer
{
	/**
	 * What the model put between the `<result>` tags the prompts ask for. It likes to open with a remark
	 * about its work ("I have enough information..."); outside the tags that is dropped instead of
	 * costing the whole paid answer. The last pair wins, as earlier ones are drafts, and a missing closing
	 * tag is forgiven. Without tags the answer stays whole, for GeneratedTextGuard to judge.
	 */
	public static function of(string $text): string
	{
		$start = strrpos($text, '<result>');
		if ($start === false) {
			return $text;
		}
		return trim(explode('</result>', substr($text, $start + strlen('<result>')), 2)[0]);
	}
}
