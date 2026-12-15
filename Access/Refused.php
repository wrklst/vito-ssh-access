<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Access;

use RuntimeException;

/**
 * Something that was asked for is not done, with the sentence that tells the person why and the HTTP status the
 * API answers with.
 */
class Refused extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
