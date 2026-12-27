<?php

namespace App\Service\Generator;

use RuntimeException;

/** Anthropic gave no answer to use; the message is a sentence for the admin. */
final class AnthropicFailure extends RuntimeException
{
}
