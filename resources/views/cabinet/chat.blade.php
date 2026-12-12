@extends('layouts.app')
@section('title', 'Xabarlar — '.config('brand.name'))
@section('robots', 'noindex,nofollow')
@push('styles')
<link rel="stylesheet" href="{{ asset('chat/inbox.css') }}?v=20261212">
@endpush
@section('content')
<main class="shell av-chat" data-inbox data-user="{{ auth()->id() }}" data-url="{{ route('api.v1.me.conversations.index', [], false) }}">
    <aside>
        <header><h1>Xabarlar</h1><a href="{{ route('cabinet') }}">Kabinet</a></header>
        <div id="threads"></div>
        <button id="more" hidden>Ko‘proq suhbatlar</button>
    </aside>
    <section aria-label="Suhbat">
        <header><button id="back" aria-label="Suhbatlarga qaytish">←</button><h2 id="participant">Suhbatni tanlang</h2><small id="connection" role="status"></small></header>
        <div id="history" tabindex="0" aria-label="Xabarlar tarixi">
            <button id="earlier" hidden>Oldingi xabarlar</button>
            <div id="messages" role="log" aria-live="polite"></div>
        </div>
        <p id="chat-error" role="alert" hidden></p>
        <form id="compose" hidden>
            <label title="Rasm biriktirish">＋<input type="file" aria-label="Rasm biriktirish" accept="image/png,image/jpeg,image/webp"></label>
            <div><textarea aria-label="Xabar" placeholder="Xabar yozing…" maxlength="4000" rows="1"></textarea>
                <button type="button" id="attachment" hidden></button>
            </div>
            <button type="submit">Yuborish</button>
        </form>
    </section>
</main>
@push('scripts')
<script type="module" src="{{ asset('chat/inbox.js') }}?v=20261212-2"></script>
@endpush
@endsection
