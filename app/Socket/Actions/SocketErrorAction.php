<?php

namespace App\Socket\Actions;

use OpenSwoole\Server;

class SocketErrorAction
{

    public static function run(Server $server, int $connectionId, string $error) {
        self::notify($server, $connectionId, $error);
        $server->close($connectionId);
    }

    public static function notify(Server $server, int $connectionId, string $error): void
    {
        $server->push($connectionId, json_encode([
            'type' => 'error',
            'message' => $error,
        ]));
    }

}
