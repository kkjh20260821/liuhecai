<?php
namespace app\support;

final class QuickParseException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'QUICK_BET_NEW_UNSUPPORTED', int $status = 400)
    {
        parent::__construct($message, $status);
    }
}
