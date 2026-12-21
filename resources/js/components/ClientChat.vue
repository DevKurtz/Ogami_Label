<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import Pusher from 'pusher-js';
import { handleMessageEnter } from '../messageInput.js';

const open = ref(false);
const online = ref(typeof navigator !== 'undefined' ? navigator.onLine : true);
const messages = ref([]);
const draft = ref('');
const error = ref('');
const busy = ref(false);
const live = ref(false);
const listRef = ref(null);
let timer;
let pusher = null;
let channel = null;

function updateOnline() {
    online.value = navigator.onLine;
    if (!online.value) {
        disconnectRealtime();
        error.value = 'No internet connection. Messaging admin requires internet.';
    } else if (open.value) {
        error.value = '';
        refresh();
    }
}

function scrollToBottom() {
    nextTick(() => {
        if (listRef.value) listRef.value.scrollTop = listRef.value.scrollHeight;
    });
}
function mergeMessage(incoming) {
    if (!incoming || incoming.id == null) return;
    if (messages.value.some(m => Number(m.id) === Number(incoming.id))) return;
    messages.value = [...messages.value, incoming];
    scrollToBottom();
}
function disconnectRealtime() {
    if (pusher) {
        pusher.disconnect();
        pusher = null;
        channel = null;
    }
    live.value = false;
}
function connectRealtime(realtime, channelName) {
    if (!realtime?.enabled || !realtime.key || !realtime.cluster || !channelName || pusher) return;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    pusher = new Pusher(realtime.key, {
        cluster: realtime.cluster,
        forceTLS: true,
        channelAuthorization: {
            endpoint: '/api/client-messages/auth',
            transport: 'ajax',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
        },
    });
    pusher.connection.bind('connected', () => { live.value = true; });
    pusher.connection.bind('disconnected', () => { live.value = false; });
    pusher.connection.bind('error', () => { live.value = false; });
    channel = pusher.subscribe(channelName);
    channel.bind('message.sent', (payload) => {
        if (payload?.message) mergeMessage(payload.message);
        else refresh();
    });
}

async function request(options = {}) {
    const response = await fetch('/api/client-messages', {
        credentials: 'same-origin', cache: 'no-store', ...options,
        headers: {
            Accept: 'application/json', 'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        },
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.message ?? 'Chat is unavailable.');
    return data;
}
async function refresh() {
    try {
        const data = await request();
        messages.value = data.messages ?? [];
        error.value = '';
        if (open.value && data.realtime?.enabled) {
            connectRealtime(data.realtime, data.channel);
        }
        scrollToBottom();
    } catch (e) { error.value = e.message; }
}
function toggle() {
    open.value = !open.value;
    clearInterval(timer);
    if (open.value) {
        refresh();
        timer = setInterval(() => { if (!live.value) refresh(); }, 15000);
    } else {
        disconnectRealtime();
    }
}
async function send() {
    if (!online.value) {
        error.value = 'No internet connection. Messaging admin requires internet.';
        return;
    }
    if (!draft.value.trim() || busy.value) return;
    busy.value = true;
    try {
        const data = await request({ method: 'POST', body: JSON.stringify({ body: draft.value.trim() }) });
        messages.value = data.messages ?? [];
        draft.value = ''; error.value = '';
        scrollToBottom();
    } catch (e) { error.value = e.message; }
    finally { busy.value = false; }
}
onMounted(() => {
    window.addEventListener('online', updateOnline);
    window.addEventListener('offline', updateOnline);
});
onBeforeUnmount(() => {
    window.removeEventListener('online', updateOnline);
    window.removeEventListener('offline', updateOnline);
    clearInterval(timer);
    disconnectRealtime();
});
</script>

<template>
  <div class="fixed bottom-5 right-24 z-40 flex flex-col items-end gap-3">
    <section v-if="open" class="w-[min(360px,calc(100vw-40px))] rounded-2xl border bg-white p-4 shadow-xl" aria-label="Admin chat">
      <div class="flex items-center justify-between">
        <h2 class="font-bold">Chat with admin</h2>
        <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold"
          :class="!online ? 'bg-amber-100 text-amber-900' : live ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'">
          {{ !online ? 'No Internet' : live ? '● Live' : 'Auto-refresh' }}
        </span>
      </div>
      <p v-if="!online" role="status" class="mt-2 rounded-lg bg-amber-50 p-2.5 text-xs font-semibold text-amber-900">
        No internet connection. Messaging the admin is disabled until you reconnect.
      </p>
      <div ref="listRef" class="my-3 max-h-64 space-y-2 overflow-y-auto">
        <p v-if="!messages.length" class="text-sm text-slate-500">No messages yet.</p>
        <p v-for="message in messages" :key="message.id" class="rounded-lg p-2 text-sm"
          :class="message.from_admin ? 'bg-slate-100' : 'bg-blue-50'">
          <strong>{{ message.from_admin ? 'Admin' : 'You' }}</strong><br />{{ message.body }}
        </p>
      </div>
      <form @submit.prevent="send">
        <textarea v-model="draft" :disabled="!online" maxlength="2000" rows="2" placeholder="Your message" @keydown.enter="handleMessageEnter($event, send)" class="w-full rounded-lg border p-2 disabled:bg-slate-100 disabled:text-slate-400"></textarea>
        <p v-if="error && online" role="alert" class="text-sm text-red-700">{{ error }}</p>
        <button :disabled="!online || busy || !draft.trim()" class="rounded-lg bg-blue-700 px-4 py-2 text-white disabled:opacity-50">Send</button>
      </form>
    </section>
    <button @click="toggle" :aria-expanded="open" class="rounded-full bg-blue-700 px-5 py-3 font-semibold text-white shadow-lg">Admin chat</button>
  </div>
</template>
