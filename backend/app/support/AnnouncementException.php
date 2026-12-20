<?php
namespace app\support;

final class AnnouncementException extends \RuntimeException
{
    public function __construct(public string $errorCode,string $message,int $status=409) { parent::__construct($message,$status); }
}
