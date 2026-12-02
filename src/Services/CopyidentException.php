<?php
declare(strict_types=1);

namespace App\Services;

final class CopyidentException extends \RuntimeException
{
    /** @param bool $permanent vrai si renvoyer la même image échouerait encore */
    public function __construct(string $message, public readonly bool $permanent)
    {
        parent::__construct($message);
    }
}
