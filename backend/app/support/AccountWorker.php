<?php
namespace app\support;

final class AccountWorker
{
    public function __construct(private JsonStore $store) {}
    public function tick(): void
    {
        // All identities are scanned so an inactive account's queued work reaches a failed receipt.
        foreach(AccountDirectory::all($this->store->read()) as $row)
            (new QuickTaskService(new AccountStore($this->store,$row['id'],true)))->tick();
    }
}
