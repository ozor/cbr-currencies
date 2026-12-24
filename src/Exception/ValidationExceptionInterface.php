<?php

declare(strict_types=1);

namespace App\Exception;

interface ValidationExceptionInterface
{
    /** @return array<string, string> */
    public function getErrors(): array;
}
