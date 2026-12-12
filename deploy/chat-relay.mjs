// Local sockets only. No message data, token or cookie enters the event stream.
import { createServer as http } from 'node:http';
import { createServer as net } from 'node:net';
import { chmodSync, lstatSync, unlinkSync } from 'node:fs';

const dir = process.env.CHAT_RUNTIME || '/run/avto-chat';
const users = new Map();
const streams = http((request, response) => {
    const id = /^\/_avto_chat\/([1-9]\d{0,19})$/.exec(request.url.split('?')[0])?.[1];
    if (!id || request.method !== 'GET') return response.writeHead(404).end();
    const group = users.get(id) ?? new Set();
    if (group.size >= 20) return response.writeHead(429).end();
    users.set(id, group);
    group.add(response);
    response.writeHead(200, {
        'Content-Type': 'text/event-stream; charset=utf-8',
        'Cache-Control': 'private, no-store, no-transform',
        'X-Accel-Buffering': 'no',
    });
    response.write('retry: 2000\ndata: ready\n\n');
    // Require periodic re-authentication. Only an opaque refresh hint is visible.
    const expiry = setTimeout(() => response.end(), 240000 + Math.random() * 30000);
    response.on('close', () => {
        clearTimeout(expiry);
        group.delete(response);
        if (!group.size) users.delete(id);
    });
});

function write(group, line) {
    for (const stream of group ?? []) {
        if (stream.writableLength > 4096) stream.destroy();
        else if (!stream.writableEnded) stream.write(line);
    }
}

setInterval(() => {
    for (const group of users.values()) write(group, ': heartbeat\n\n');
}, 15000).unref();

const publish = net(socket => {
    socket.setTimeout(1000, () => socket.destroy());
    socket.on('error', () => socket.destroy());
    let buf = '';
    socket.on('data', part => {
        buf += part.toString('utf8');
        if (buf.length > 128) return socket.destroy();
        if (!buf.includes('\n')) return;
        socket.destroy();
        try {
            const ids = JSON.parse(buf);
            if (Array.isArray(ids) && ids.length === 2 && ids.every(id => typeof id === 'string' && /^[1-9]\d{0,19}$/.test(id))) {
                for (const id of new Set(ids)) write(users.get(id), 'data: change\n\n');
            }
        } catch { /* malformed local notification */ }
    });
});

for (const [server, name, mode] of [[publish, 'publish', 0o600], [streams, 'stream', 0o660]]) {
    const path = dir + '/' + name + '.sock';
    if (lstatSync(path, { throwIfNoEntry: false })?.isSocket()) unlinkSync(path);
    server.listen(path, () => chmodSync(path, mode));
}
