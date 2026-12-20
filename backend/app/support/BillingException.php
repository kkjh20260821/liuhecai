<?php
namespace app\support;

final class BillingException extends \RuntimeException
{
    public function __construct(public string $errorCode, string $message, public int $httpStatus=409)
    {
        parent::__construct($message,$httpStatus);
    }
}
