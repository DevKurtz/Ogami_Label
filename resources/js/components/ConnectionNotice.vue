<script setup>
import { onMounted, onBeforeUnmount, ref } from 'vue';

const online = ref(navigator.onLine);
function refreshConnectionStatus() {
    online.value = navigator.onLine;
}
onMounted(() => {
    window.addEventListener('online', refreshConnectionStatus);
    window.addEventListener('offline', refreshConnectionStatus);
});
onBeforeUnmount(() => {
    window.removeEventListener('online', refreshConnectionStatus);
    window.removeEventListener('offline', refreshConnectionStatus);
});
</script>

<template>
    <div v-if="!online" role="status" class="border-b border-amber-300 bg-amber-50 px-5 py-3 text-sm text-amber-900">
        No internet connection. Login, chat and subscriptions need internet. Local label work can continue where available.
    </div>
</template>
