<?php
namespace app\support;

final class PairingException extends \RuntimeException
{
    public function __construct(public string $errorCode, string $message, int $status = 422)
    {
        parent::__construct($message, $status);
    }
}
