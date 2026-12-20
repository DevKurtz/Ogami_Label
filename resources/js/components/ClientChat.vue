<script setup>
import { onBeforeUnmount, ref } from 'vue';

const open = ref(false);
const messages = ref([]);
const draft = ref('');
const error = ref('');
const busy = ref(false);
let timer;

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
    return data.messages;
}
async function refresh() {
    try { messages.value = await request(); error.value = ''; }
    catch (e) { error.value = e.message; }
}
function toggle() {
    open.value = !open.value;
    clearInterval(timer);
    if (open.value) { refresh(); timer = setInterval(refresh, 15000); }
}
async function send() {
    if (!draft.value.trim() || busy.value) return;
    busy.value = true;
    try {
        messages.value = await request({ method: 'POST', body: JSON.stringify({ body: draft.value.trim() }) });
        draft.value = ''; error.value = '';
    } catch (e) { error.value = e.message; }
    finally { busy.value = false; }
}
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
  <div class="fixed bottom-5 right-24 z-40 flex flex-col items-end gap-3">
    <section v-if="open" class="w-[min(360px,calc(100vw-40px))] rounded-2xl border bg-white p-4 shadow-xl" aria-label="Admin chat">
      <h2 class="font-bold">Chat with admin</h2>
      <div class="my-3 max-h-64 space-y-2 overflow-y-auto">
        <p v-if="!messages.length" class="text-sm text-slate-500">No messages yet.</p>
        <p v-for="message in messages" :key="message.id" class="rounded-lg p-2 text-sm"
          :class="message.from_admin ? 'bg-slate-100' : 'bg-blue-50'">
          <strong>{{ message.from_admin ? 'Admin' : 'You' }}</strong><br />{{ message.body }}
        </p>
      </div>
      <form @submit.prevent="send">
        <textarea v-model="draft" maxlength="2000" rows="2" placeholder="Your message" class="w-full rounded-lg border p-2"></textarea>
        <p v-if="error" role="alert" class="text-sm text-red-700">{{ error }}</p>
        <button :disabled="busy || !draft.trim()" class="rounded-lg bg-blue-700 px-4 py-2 text-white disabled:opacity-50">Send</button>
      </form>
    </section>
    <button @click="toggle" :aria-expanded="open" class="rounded-full bg-blue-700 px-5 py-3 font-semibold text-white shadow-lg">Admin chat</button>
  </div>
</template>
