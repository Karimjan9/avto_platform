<?php

namespace App\Services;

use Throwable;

class ChatUpdates
{
    // Best effort. The committed database and the client's cursor guarantee recovery.
    public function publish(array $participants): void
    {
        $path = '/run/avto-chat/publish.sock';
        if (PHP_OS_FAMILY !== 'Linux' || ! file_exists($path)) {
            return;
        }
        try {
            $socket = @stream_socket_client('unix://'.$path, $errno, $error, 0.025);
            if ($socket) {
                stream_set_blocking($socket, false);
                @fwrite($socket, json_encode(array_map('strval', $participants))."\n");
                fclose($socket);
            }
        } catch (Throwable) {
            // Never turn a committed send into an HTTP error if the relay restarts.
        }
    }
}
