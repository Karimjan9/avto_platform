const ui = document.querySelector('[data-inbox]');
const $ = id => ui.querySelector('#' + id);
const endpoint = ui.dataset.url;
const viewer = Number(ui.dataset.user);
const historyBox = $('history'), log = $('messages'), form = $('compose');
const text = form.querySelector('textarea'), photo = form.querySelector('input');
const threads = new Map(), drafts = new Map();
let active, stream, live = false, busy = false, dirty = false, page = 1, pages = 1;
let timer, batch, stopped = false, loaded = 1;

function problem(message = '') {
    $('chat-error').hidden = !message;
    $('chat-error').textContent = message;
    if (!ui.classList.contains('opened') && message && !threads.size) $('threads').textContent = message;
}

async function api(path, method = 'GET', body) {
    const headers = {Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
        'X-Chat-Viewer': String(viewer)};
    if (body && !(body instanceof FormData)) {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(body);
    }
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), body instanceof FormData ? 60000 : 15000);
    try {
        const res = await fetch(endpoint + path, {method, headers, body, cache:'no-store', signal:controller.signal});
        if ([401, 419, 412].includes(res.status)) {
            stopped = true;
            disconnect();
            location.reload();
            throw Error('Sessiya tugadi');
        }
        if (!res.ok) throw Error(res.status === 422 ? 'Xabar yoki rasmni tekshiring.' : 'Ulanish uzildi. Qayta urinib ko‘ring.');
        return await res.json();
    } finally { clearTimeout(timeout); }
}

function element(tag, value) {
    const node = document.createElement(tag);
    if (value != null) node.textContent = value;
    return node;
}

function renderInbox() {
    const nodes = [];
    for (const t of [...threads.values()].sort((a,b) => (b.last_message?.id || 0) - (a.last_message?.id || 0))) {
        const entry = element('button');
        entry.setAttribute('aria-current', String(active?.id === t.id));
        entry.append(element('strong', t.other_user.name), element('span', t.last_message?.text || t.listing.title));
        if (t.unread_count) entry.append(element('b', t.unread_count));
        entry.onclick = () => select(t.id);
        nodes.push(entry);
    }
    $('threads').replaceChildren(...(nodes.length ? nodes : [element('p', 'Hozircha xabarlar yo‘q')]));
    $('more').hidden = loaded >= pages;
}

function showDraft() {
    const draft = drafts.get(active?.id);
    text.value = draft?.text || '';
    photo.value = '';
    $('attachment').hidden = !draft?.file;
    $('attachment').textContent = draft?.file ? draft.file.name + ' ×' : '';
    for (const input of form.elements) input.disabled = !!draft?.sending;
    form.querySelector('[type=submit]').textContent = draft?.retry ? 'Qayta yuborish' : 'Yuborish';
}

function select(id) {
    if (active?.id === id) return;
    active = id ? {id, first:0, cursor:0, read:0, peer:0, own:new Map()} : null;
    log.replaceChildren();
    ui.classList.toggle('opened', !!id);
    form.hidden = !id;
    $('earlier').hidden = true;
    $('participant').textContent = threads.get(id)?.other_user.name || 'Suhbatni tanlang';
    problem();
    showDraft();
    renderInbox();
    window.history.replaceState(null, '', location.pathname + (id ? '?thread=' + id : ''));
    schedule();
}

const atEnd = () => historyBox.scrollHeight - historyBox.scrollTop - historyBox.clientHeight < 45;
const bottom = () => { historyBox.scrollTop = historyBox.scrollHeight; };
function receipts(s, data) {
    s.read = Math.max(s.read, data.last_read_message_id || 0);
    s.peer = Math.max(s.peer, data.other_last_read_message_id || 0);
    for (const [id, label] of s.own) {
        if (id > s.peer) continue;
        label.textContent += ' · O‘qildi';
        s.own.delete(id);
    }
}

function bubble(s, item) {
    const node = element('article');
    if (item.type === 'listing') {
        const link = element('a', item.listing.title);
        link.href = '/elonlar/' + Number(item.listing.id);
        node.append(link);
    }
    if (item.type === 'photo') {
        const img = element('img');
        img.alt = 'Suhbatdagi rasm';
        img.onload = () => { if (active === s && s.stick) bottom(); };
        img.src = endpoint + '/' + s.id + '/messages/' + item.id + '/photo';
        node.append(img);
    }
    if (item.attachment && ['audio', 'video', 'file'].includes(item.type)) {
        const file = element('a', item.attachment.name || 'Faylni yuklash');
        file.href = endpoint + '/' + s.id + '/messages/' + item.id + '/attachment';
        file.download = '';
        node.append(file);
    } else if (item.text) {
        node.append(document.createTextNode(item.text));
    }
    const label = element('small', new Date(item.created_at).toLocaleString('uz-UZ', {day:'numeric', month:'short', hour:'2-digit', minute:'2-digit'}));
    if (item.sender_id === viewer) {
        node.className = 'mine';
        s.own.set(item.id, label);
        const draft = drafts.get(s.id);
        if (draft && draft.uuid === item.client_request_id) {
            drafts.delete(s.id);
            showDraft();
            problem();
        }
    }
    node.append(label);
    return node;
}

async function messages(s, earlier = false) {
    let again;
    do {
        const query = earlier ? '?before_id=' + s.first : s.cursor ? '?compact=1&after_id=' + s.cursor : '';
        const json = await api('/' + s.id + '/messages' + query);
        if (active !== s) return;
        const previous = historyBox.scrollHeight;
        const pin = !s.cursor || atEnd() || s.forceScroll;
        const nodes = json.data.map(item => bubble(s, item));
        if (!s.first || earlier) {
            s.first = json.meta.first_id || s.first;
            $('earlier').hidden = !json.meta.has_more;
        }
        if (earlier) {
            log.prepend(...nodes);
            historyBox.scrollTop += historyBox.scrollHeight - previous;
        } else if (nodes.length) {
            s.cursor = json.meta.last_id;
            log.append(...nodes);
            if (pin) bottom();
            s.stick = pin;
            s.forceScroll = false;
        }
        if (json.conversation) {
            $('participant').textContent = json.conversation.other_user.name;
            threads.set(s.id, json.conversation);
        }
        receipts(s, json.receipts || json.conversation);
        again = !earlier && query && nodes.length && json.meta.has_more;
    } while (again && active === s && !document.hidden);
}

async function readVisible() {
    const s = active;
    if (!s || s.reading || s.cursor <= s.read || document.hidden || !atEnd() || !log.clientWidth) return;
    const through = s.cursor;
    s.reading = true;
    try {
        const {data} = await api('/' + s.id + '/read', 'PATCH', {last_read_message_id:through});
        if (active !== s) return;
        receipts(s, data);
        if (data.last_message?.id >= threads.get(s.id)?.last_message?.id) threads.set(s.id, data);
        renderInbox();
        if (s.cursor > through) schedule();
    } catch { /* next successful sync retries the same visible cursor */ }
    finally { s.reading = false; }
}

async function sync() {
    if (document.hidden || stopped) return;
    if (busy) { dirty = true; return; }
    busy = true;
    clearTimeout(timer);
    try {
        const s = active;
        if (s) await messages(s);
        const wanted = page;
        const json = await api('?per_page=30&page=' + wanted);
        pages = json.meta.last_page;
        for (const item of json.data) threads.set(item.id, item);
        loaded = Math.max(loaded, wanted);
        if (page === wanted) page = 1;
        renderInbox();
        $('connection').textContent = live ? 'Ulangan' : '';
        if (!drafts.get(active?.id)?.retry) problem();
        await readVisible();
    } catch {
        $('connection').textContent = 'Qayta ulanmoqda…';
        if (!threads.size) problem('Aloqa tiklanishi kutilmoqda…');
    } finally {
        busy = false;
        timer = setTimeout(sync, dirty ? 0 : live ? 30000 : 4500);
        dirty = false;
    }
}
function schedule() {
    if (!batch) batch = setTimeout(() => { batch = null; sync(); }, 70);
}

$('more').onclick = () => { if (loaded < pages) { page = loaded + 1; schedule(); } };
$('back').onclick = () => select(null);
$('earlier').onclick = async () => {
    if (!active || $('earlier').disabled) return;
    $('earlier').disabled = true;
    try { await messages(active, true); } catch { problem('Tarixni qayta yuklang.'); }
    finally { $('earlier').disabled = false; }
};
historyBox.onscroll = () => { if (active) active.stick = atEnd(); readVisible(); };
function updateDraft(file = drafts.get(active.id)?.file) {
    drafts.set(active.id, {text:text.value, file, uuid:crypto.randomUUID()});
    problem();
    form.querySelector('[type=submit]').textContent = 'Yuborish';
}
text.oninput = () => updateDraft();
text.onkeydown = event => {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) { event.preventDefault(); form.requestSubmit(); }
};
photo.onchange = () => {
    const file = photo.files[0];
    if (!file) return;
    if (file.size > 8388608) { problem('Rasm 8 MB dan oshmasligi kerak.'); photo.value = ''; return; }
    updateDraft(file);
    showDraft();
};
$('attachment').onclick = () => { updateDraft(null); showDraft(); };
form.onsubmit = async event => {
    event.preventDefault();
    const s = active, draft = drafts.get(s.id);
    if (!draft || draft.sending || (!draft.file && !draft.text.trim())) return;
    draft.sending = true;
    showDraft();
    const body = new FormData();
    body.append('client_request_id', draft.uuid);
    body.append('type', draft.file ? 'photo' : 'text');
    if (draft.text.trim()) body.append('text', draft.text.trim());
    if (draft.file) body.append('photo', draft.file);
    try {
        await api('/' + s.id + '/messages', 'POST', body);
        if (drafts.get(s.id) === draft) drafts.delete(s.id);
        s.forceScroll = true;
        schedule();
    } catch (e) {
        if (drafts.get(s.id) === draft) {
            draft.retry = true;
            if (active?.id === s.id) problem(e.message);
        }
    } finally {
        draft.sending = false;
        if (active?.id === s.id && (!drafts.has(s.id) || drafts.get(s.id) === draft)) {
            showDraft();
            text.focus();
        }
    }
};
function disconnect() {
    live = false;
    stream?.close();
    stream = null;
    clearTimeout(timer);
}
function connect() {
    disconnect();
    if (document.hidden || stopped) return;
    schedule();
    if (!window.EventSource) return;
    stream = new EventSource(endpoint + '/stream');
    stream.onmessage = () => { live = true; schedule(); };
    stream.onerror = () => { live = false; schedule(); };
}
document.addEventListener('visibilitychange', connect);
window.addEventListener('online', connect);
window.addEventListener('pagehide', disconnect);
window.addEventListener('pageshow', () => { if (!stream) connect(); });
const initial = Number(new URLSearchParams(location.search).get('thread'));
if (Number.isSafeInteger(initial) && initial > 0) select(initial);
connect();
