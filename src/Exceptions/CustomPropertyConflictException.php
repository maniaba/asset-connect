<?php

declare(strict_types=1);

namespace Maniaba\AssetConnect\Exceptions;

final class CustomPropertyConflictException extends AssetException
{
    public function __construct()
    {
        $message = 'The asset custom properties have changed. Reload the asset and try again.';

        parent::__construct($message, $message, 409);
    }
}
