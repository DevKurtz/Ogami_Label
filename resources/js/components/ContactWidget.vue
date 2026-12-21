<script setup>
import { onMounted, onBeforeUnmount, ref } from 'vue';
import { handleMessageEnter } from '../messageInput.js';
const open = ref(false);
const online = ref(navigator.onLine);
const draft = ref('');
const busy = ref(false);
const status = ref('');
const error = ref('');
const desktop = Boolean(window.ogamiDesktop?.sendSupportMessage);
const refresh = () => { online.value = navigator.onLine; };

async function send() {
  const message = draft.value.trim();
  if (!online.value || busy.value || !message) return;
  busy.value = true;
  status.value = '';
  error.value = '';
  try {
    if (desktop) {
      await window.ogamiDesktop.sendSupportMessage(message);
    } else {
      const response = await fetch('/api/client-messages', {
        method: 'POST', credentials: 'same-origin',
        headers: {
          Accept: 'application/json', 'Content-Type': 'application/json',
          'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        },
        body: JSON.stringify({ body: message }),
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.message ?? 'Could not send your message.');
    }
    if (draft.value.trim() === message) draft.value = '';
    status.value = 'Message sent to support.';
  } catch (exception) {
    error.value = exception.message || 'Could not send your message.';
  } finally {
    busy.value = false;
  }
}

onMounted(() => {
  window.addEventListener('online', refresh);
  window.addEventListener('offline', refresh);
});
onBeforeUnmount(() => {
  window.removeEventListener('online', refresh);
  window.removeEventListener('offline', refresh);
});
</script>

<template>
  <div class="fixed bottom-5 right-5 z-40 flex flex-col items-end gap-3">
    <section v-if="open" id="contact-panel" aria-label="Contact support"
      class="w-[min(340px,calc(100vw-40px))] rounded-2xl border border-slate-200 bg-white p-4 shadow-xl">
      <h2 class="font-bold text-slate-900">Contact Ogami support</h2>
      <p v-if="!online" role="status" class="mt-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Connect to the internet to send a message.</p>
      <template>
        <p class="mt-1 text-sm text-slate-600">Send a message directly to Ogami support.</p>
        <label class="mt-3 block text-sm font-medium">Message
          <textarea v-model="draft" rows="4" maxlength="2000" placeholder="How can we help?" @keydown.enter="handleMessageEnter($event, send)"
            class="mt-1 w-full rounded-lg border border-slate-300 p-3"></textarea>
        </label>
        <div class="mt-2">
          <button type="button" @click="send" :disabled="!online || busy || !draft.trim()"
            class="block w-full rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white disabled:opacity-50">{{ busy ? 'Sending…' : 'Send' }}</button>
        </div>
        <p v-if="status" role="status" class="mt-2 text-sm text-emerald-800">{{ status }}</p>
        <p v-if="error" role="alert" class="mt-2 text-sm text-red-800">{{ error }}</p>
      </template>
    </section>
    <button type="button" @click="open = !open" :aria-expanded="open" aria-controls="contact-panel"
      :aria-label="open ? 'Close contact panel' : 'Contact support'"
      class="grid h-14 w-14 place-items-center rounded-full bg-blue-700 text-white shadow-lg hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-blue-500">
      <svg v-if="!open" width="26" height="26" viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H8l-5 2 1.5-5A8.5 8.5 0 1 1 21 11.5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>
        <path d="M8 11h9M8 14h6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
      </svg>
      <span v-else class="text-2xl" aria-hidden="true">×</span>
    </button>
  </div>
</template>
