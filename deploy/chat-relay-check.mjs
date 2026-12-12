// Run on Linux against a temporary, isolated relay.
import { spawn } from 'node:child_process';
import { mkdtemp, rmdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { request } from 'node:http';
import { connect } from 'node:net';
import { once } from 'node:events';
import { setTimeout as wait } from 'node:timers/promises';
import { strict as assert } from 'node:assert';
import { fileURLToPath } from 'node:url';

const dir = await mkdtemp(tmpdir() + '/avto-check-');
const relay = spawn(process.execPath, [fileURLToPath(new URL('chat-relay.mjs', import.meta.url))],
    {env: {...process.env, CHAT_RUNTIME: dir}, stdio:'inherit'});
const clients = [];
function watch(id) {
    return new Promise((resolve, reject) => {
        const socket = request({socketPath:dir+'/stream.sock', path:'/_avto_chat/'+id}, response => {
            const state = {count:0};
            let buffer = '';
            response.on('data', s => {
                buffer += s;
                while (buffer.includes('\n\n')) {
                    const i = buffer.indexOf('\n\n');
                    const msg = buffer.slice(0, i);
                    buffer = buffer.slice(i+2);
                    if (msg.includes('data: ready')) resolve(state);
                    else if (msg === 'data: change') state.count++;
                    else if (!msg.startsWith(':')) reject(Error('Unexpected relay output'));
                }
            });
        });
        clients.push(socket);
        socket.on('error',reject);
        socket.end();
    });
}
async function emit() {
    const socket = connect(dir+'/publish.sock');
    await once(socket,'connect');
    socket.end('["10","20"]\n');
}
const timeout = setTimeout(() => { relay.kill(); process.exitCode=1; }, 12000);
try {
    let first;
    for (let i=0; i<50 && !first; i++) {
        await wait(50);
        try { first=await watch(10); } catch {}
    }
    assert.ok(first);
    const [ios, android, peer, stranger] = await Promise.all([10,10,20,30].map(watch));
    const latencies = [];
    for (let i=1; i<=50; i++) {
        const start = performance.now();
        await emit();
        while ([first,ios,android,peer].some(x=>x.count<i) && performance.now()-start<1000) await wait(1);
        latencies.push(performance.now()-start);
        assert.deepEqual([first.count,ios.count,android.count,peer.count,stranger.count],[i,i,i,i,0]);
    }
    console.log('Verified 50 events across three sessions, peer, and unrelated user. Local relay p95 ms:',
        latencies.sort((a,b)=>a-b)[47].toFixed(2));
} finally {
    clearTimeout(timeout);
    for (const client of clients) client.destroy();
    relay.kill();
    await once(relay, 'exit');
    const { unlink } = await import('node:fs/promises');
    for (const name of ['/stream.sock','/publish.sock']) await unlink(dir + name).catch(()=>{});
    await rmdir(dir);
}
