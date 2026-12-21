<?php

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * A request's JSON body as an array. What a caller answers when there is none stays the caller's:
 * the public API, the agent API and the admin pages each have their own error shape.
 */
final class JsonBody
{
	/**
	 * @return array<mixed>|null null when the body is not a JSON object or array
	 */
	public static function of(Request $request): ?array
	{
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return null;
		}
		return $data;
	}
}
