<?php

namespace support;

use Monolog\Logger;

final class Log
{
    private static array $channels = [];

    public static function channel(string $name = 'default'): Logger
    {
        if (!isset(self::$channels[$name])) {
            $config = config("log.$name", []);
            $handlers = [];
            foreach ($config['handlers'] ?? [] as $handler) {
                $class = $handler['class'];
                $handlers[] = new $class(...array_values($handler['constructor'] ?? []));
            }
            self::$channels[$name] = new Logger($name, $handlers);
        }
        return self::$channels[$name];
    }

    public static function __callStatic(string $method, array $arguments): mixed
    {
        return self::channel()->{$method}(...$arguments);
    }
}
