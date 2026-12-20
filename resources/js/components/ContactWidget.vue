<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue';
const open = ref(false);
const online = ref(navigator.onLine);
const draft = ref('');
const refresh = () => { online.value = navigator.onLine; };
const emailLink = computed(() => 'mailto:demesakurtdaryl@gmail.com?subject=' +
  encodeURIComponent('Ogami Label Studio support') + '&body=' + encodeURIComponent(draft.value));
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
      <p v-if="!online" role="status" class="mt-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Internet is required to contact support.</p>
      <template v-else>
        <p class="mt-1 text-sm text-slate-600">Prepare an email to the system owner.</p>
        <label class="mt-3 block text-sm font-medium">Message
          <textarea v-model="draft" rows="4" placeholder="How can we help?"
            class="mt-1 w-full rounded-lg border border-slate-300 p-3"></textarea>
        </label>
        <a :href="emailLink" class="mt-2 block rounded-lg bg-blue-700 px-4 py-2 text-center font-semibold text-white">Open email app</a>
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
