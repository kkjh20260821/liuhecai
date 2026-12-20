<?php
namespace app\support;

final class StoreFactory
{
    public static function create(): JsonStore
    {
        return (getenv('DB_DRIVER')==='mysql') ? new MySqlStore() : new JsonStore();
    }
}
