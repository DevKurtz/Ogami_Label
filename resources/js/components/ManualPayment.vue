<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    documents: { type: Array, default: () => [] },
    endsAt: { type: String, default: null },
    desktopMode: { type: Boolean, default: false },
    activePaid: { type: Boolean, default: false },
    userName: { type: String, default: '' },
    userEmail: { type: String, default: '' },
});
const emit = defineEmits(['back', 'document', 'updated']);
const images = import.meta.glob('../../qr/*-code.png', { eager: true, query: '?url', import: 'default' });
const plans = [
    { id: 'monthly', title: 'Monthly', heading: 'Flexible billing', description: 'Full company access billed month to month.', price: '₱1,499', period: 'month', image: images['../../qr/monthly-code.png'],
      benefits: ['Valid for 1 month', 'One subscription for the company', 'Web and desktop access', 'Higher monthly workbook upload allowance', 'Cancel with a recorded reason'] },
    { id: 'yearly', title: 'Yearly', heading: 'Pay once a year', description: 'About ₱1,249 per month, billed annually.', price: '₱14,990', period: 'year', image: images['../../qr/yearly-code.png'],
      benefits: ['Valid for 1 full year', 'One subscription for the company', 'Web and desktop access', 'Higher monthly workbook upload allowance', 'Cancel with a recorded reason'] },
];
const selected = ref(null);
const warningPlanId = ref(null);
const warningPlan = computed(() => plans.find(item => item.id === warningPlanId.value));
const plan = computed(() => plans.find(item => item.id === selected.value));
const name = ref(props.userName);
const email = ref(props.userEmail);
const referenceNumber = ref('');
const proof = ref(null);
const proofInput = ref(null);
const preview = ref('');
const submission = ref(null);
const pendingModalDismissed = ref(false);
const approvedModalOpen = ref(false);
const submitSuccess = ref('');
const busy = ref(false);
const error = ref('');

function choosePlan(planId) {
    warningPlanId.value = planId;
}
function confirmPlanWarning() {
    if (warningPlanId.value) {
        selected.value = warningPlanId.value;
    }
    warningPlanId.value = null;
}
function closePlanWarning() {
    warningPlanId.value = null;
}
async function syncDesktop() {
    busy.value = true;
    error.value = '';
    try {
        await window.ogamiDesktop.syncSubscription();
        emit('updated');
    } catch (exception) {
        error.value = exception.message;
    } finally {
        busy.value = false;
    }
}
async function openPortal() {
    error.value = '';
    try {
        await window.ogamiDesktop.openPaymentPortal();
    } catch (exception) {
        error.value = exception.message;
    }
}
let refreshTimer;
let disposed = false;

async function paymentRequest(url, options = {}) {
    const response = await fetch(url, {
        credentials: 'same-origin', cache: 'no-store', ...options,
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
    });
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(Object.values(body.errors ?? {})[0]?.[0] ?? body.message ?? 'Payment service is unavailable.');
    return body;
}
function scheduleRefresh() {
    clearTimeout(refreshTimer);
    if (!disposed && submission.value?.status === 'pending') {
        refreshTimer = setTimeout(loadSubmission, 15000);
    }
}
async function loadSubmission() {
    try {
        const result = await paymentRequest('/api/payment-submissions/latest');
        const previous = submission.value?.status;
        submission.value = result.submission;
        if (submission.value?.status !== 'pending') {
            pendingModalDismissed.value = false;
        }
        if (previous === 'pending' && submission.value?.status !== 'pending') {
            emit('updated');
            if (submission.value?.status === 'approved') {
                approvedModalOpen.value = true;
            }
        }
    } catch (exception) {
        error.value = exception.message;
    } finally {
        scheduleRefresh();
    }
}
async function submitPayment() {
    if (busy.value || !plan.value || !name.value.trim() || !email.value.trim() || !referenceNumber.value.trim() || !proof.value) return;
    busy.value = true;
    error.value = '';
    submitSuccess.value = '';
    try {
        const form = new FormData();
        form.append('payer_name', name.value.trim());
        form.append('payer_email', email.value.trim());
        form.append('reference_number', referenceNumber.value.trim());
        form.append('billing_interval', plan.value.id);
        form.append('proof', proof.value);
        const result = await paymentRequest('/api/payment-submissions', { method: 'POST', body: form });
        submission.value = result.submission;
        pendingModalDismissed.value = false;
        submitSuccess.value = `Proof of payment submitted! Submission #${result.submission.id} (Ref: ${result.submission.reference_number}). Please wait while the admin verifies your payment.`;
        if (preview.value) URL.revokeObjectURL(preview.value);
        preview.value = '';
        proof.value = null;
        referenceNumber.value = '';
        if (proofInput.value) proofInput.value.value = '';
        scheduleRefresh();
    } catch (exception) {
        error.value = exception.message;
    } finally {
        busy.value = false;
    }
}
onMounted(() => { if (!props.desktopMode) loadSubmission(); });
const expiryNotice = computed(() => {
    if (!props.endsAt) return null;
    const end = new Date(props.endsAt);
    if (Number.isNaN(end.getTime())) return null;
    const days = Math.ceil((end.getTime() - Date.now()) / 86400000);
    if (days > 7) return null;
    return { expired: end.getTime() <= Date.now(), days: Math.max(0, days),
        date: end.toLocaleDateString(undefined, { year: 'numeric', month: 'long', day: 'numeric' }) };
});
function selectProof(event) {
    if (preview.value) URL.revokeObjectURL(preview.value);
    proof.value = event.target.files?.[0] ?? null;
    error.value = '';
    if (proof.value && (proof.value.size > 2 * 1024 * 1024 || !['image/jpeg', 'image/png', 'image/webp'].includes(proof.value.type))) {
        error.value = 'Choose a JPG, PNG, or WebP image up to 2 MB.';
        proof.value = null;
        event.target.value = '';
    }
    preview.value = proof.value ? URL.createObjectURL(proof.value) : '';
}
onBeforeUnmount(() => {
    disposed = true;
    clearTimeout(refreshTimer);
    if (preview.value) URL.revokeObjectURL(preview.value);
});
</script>

<template>
  <section class="mx-auto max-w-5xl px-5 py-8">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
      <div class="flex items-center gap-3">
        <img :src="'/ogami-mark.svg'" alt="Ogami" class="h-12 w-12 shrink-0" />
        <div>
          <p class="text-lg font-extrabold tracking-tight text-slate-950">OGAMI <span class="text-blue-700">LABEL STUDIO</span></p>
          <p class="text-sm text-slate-500">Company subscription</p>
        </div>
      </div>
      <button type="button" @click="emit('back')" aria-label="Back to Upload"
        class="inline-flex min-h-11 items-center gap-2 rounded-xl bg-blue-700 px-5 py-3 font-bold text-white shadow-sm transition hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path d="M19 12H5m0 0 7-7m-7 7 7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        <span>Back to Upload</span>
      </button>
    </div>
    <h1 class="mb-5 text-3xl font-bold">Company subscription</h1>
    <div v-if="desktopMode" class="rounded-xl border border-blue-200 bg-blue-50 p-5">
      <p class="font-bold text-blue-950">Online payment portal</p>
      <p class="mt-1 text-sm text-slate-700">Open the portal in your default browser to submit a receipt and check its approval status.</p>
      <p class="mt-1 text-sm text-emerald-800">Sign in on each device with the same Ogami account. Approved company access syncs automatically on every online device, usually within 30 seconds.</p>
      <button @click="openPortal" class="mt-4 rounded-lg bg-blue-700 px-4 py-3 font-semibold text-white">Open Payment Portal</button>
      <button @click="syncDesktop" :disabled="busy" class="ml-2 mt-4 rounded-lg border border-blue-700 px-4 py-3 font-semibold text-blue-800">Sync payment status</button>
      <p v-if="activePaid" class="mt-3 text-sm font-semibold text-emerald-800">Company access is active{{ endsAt ? ' until ' + new Date(endsAt).toLocaleDateString() : '' }}.</p>
      <p v-if="error" role="alert" class="mt-3 text-sm text-red-800">{{ error }}</p>
    </div>
    <template v-else>
    <p class="text-slate-600">Choose a billing period, scan the matching QR, then attach your payment receipt.</p>
    <div v-if="submitSuccess" role="status" class="mt-4 rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-sm font-semibold text-emerald-900">
      ✓ {{ submitSuccess }}
    </div>
    <div v-if="submission" role="status" class="mt-4 rounded-xl border border-slate-200 bg-white p-4">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="font-bold">Payment #{{ submission.id }} · {{ submission.status }}</p>
        <button v-if="submission.status === 'pending'" type="button" @click="pendingModalDismissed = false"
          class="rounded-lg bg-amber-100 px-3 py-1.5 text-xs font-bold text-amber-900 hover:bg-amber-200">
          View waiting status
        </button>
      </div>
      <p v-if="submission.reference_number" class="mt-1 text-sm font-medium text-slate-700">Reference No.: {{ submission.reference_number }}</p>
      <p class="mt-1 text-sm text-slate-600">{{ submission.status === 'pending' ? 'Your receipt is awaiting admin review. You will also receive an email update.' : submission.status === 'approved' ? 'Payment approved. Company access is active for the selected period.' : 'Payment declined.' }}</p>
      <p v-if="submission.review_reason" class="mt-1 text-sm text-red-700">Reason: {{ submission.review_reason }}</p>
    </div>
    <p v-if="error" role="alert" class="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ error }}</p>
    <div v-if="expiryNotice" role="status" class="mt-4 rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-950">
      <p class="font-bold">{{ expiryNotice.expired ? 'Subscription expired' : 'Subscription expires soon' }}</p>
      <p class="mt-1 text-sm">{{ expiryNotice.expired ? 'Ended' : 'Ends' }} on {{ expiryNotice.date }}.
        <template v-if="!expiryNotice.expired"> {{ expiryNotice.days }} day(s) remaining.</template>
      </p>
    </div>
    <p class="mt-6 text-xs font-bold uppercase tracking-widest text-blue-700">Step 1 · Select plan</p>
    <div class="mt-4 grid gap-5 sm:grid-cols-3">
      <article class="flex flex-col rounded-2xl border border-slate-300 bg-white p-6 text-slate-900 shadow-sm">
        <span class="text-lg font-bold">Free plan</span>
        <h2 class="mt-5 text-2xl font-bold">Basic label generation</h2>
        <p class="mt-1 text-sm text-slate-600">For continued use without a paid subscription.</p>
        <span class="mt-5 block text-4xl font-extrabold">₱0 <small class="text-sm font-medium">/ month</small></span>
        <ul class="mt-5 flex-1 space-y-3 text-sm text-slate-700">
          <li>✓ 1 workbook file upload per company each month</li>
          <li>✓ All tables in that file count as one upload</li>
          <li>✓ Existing history remains available</li>
        </ul>
        <button @click="emit('back')" class="mt-6 rounded-xl bg-slate-100 px-4 py-3 text-sm font-bold text-slate-800 hover:bg-slate-200">
          Continue with Free
        </button>
      </article>
      <button v-for="item in plans" :key="item.id" @click="choosePlan(item.id)"
        class="flex flex-col rounded-2xl border-2 p-6 text-left shadow-sm transition hover:shadow-lg focus-visible:outline-2 focus-visible:outline-blue-500"
        :aria-pressed="selected === item.id"
        :class="[item.id === 'yearly' ? 'border-indigo-700 bg-gradient-to-br from-slate-950 to-indigo-900 text-white' : 'border-blue-600 bg-white text-slate-900', selected === item.id ? 'ring-4 ring-blue-400' : '']">
        <span class="flex items-center justify-between gap-2">
          <span class="text-lg font-bold">{{ item.title }} plan</span>
          <span v-if="item.id === 'yearly'" class="rounded-full bg-indigo-300 px-3 py-1 text-xs font-bold text-indigo-950">Save ₱2,998/year</span>
        </span>
        <span class="mt-5 block text-2xl font-bold">{{ item.heading }}</span>
        <span class="mt-1 block text-sm">{{ item.description }}</span>
        <span class="mt-5 block text-4xl font-extrabold">{{ item.price }} <small class="text-sm font-medium">/ {{ item.period }}</small></span>
        <span class="mt-5 block flex-1 space-y-3 text-sm">
          <span v-for="benefit in item.benefits" :key="benefit" class="block">✓ {{ benefit }}</span>
        </span>
        <span class="mt-6 block rounded-xl px-4 py-3 text-center text-sm font-bold"
          :class="selected === item.id ? 'bg-emerald-100 text-emerald-800' : item.id === 'yearly' ? 'bg-indigo-300 text-indigo-950' : 'bg-blue-600 text-white'">
          {{ selected === item.id ? '✓ Selected' : 'Select ' + item.title }}
        </span>
      </button>
    </div>
    <article v-if="plan" class="mt-5 rounded-xl border border-slate-200 bg-white p-6">
      <p class="text-xs font-bold uppercase tracking-widest text-blue-700">Step 2 · Scan to pay</p>
      <h2 class="mt-2 text-xl font-bold">{{ plan.title }} payment · {{ plan.price }}</h2>
      <p class="mt-1 text-sm text-slate-600">Scan with your payment app. Check the recipient and amount before paying.</p>
      <div v-if="plan.image" class="my-5 grid items-center gap-5 rounded-2xl border border-blue-100 bg-blue-50 p-5 sm:grid-cols-[auto_1fr]">
        <img :src="plan.image" :alt="plan.title + ' payment QR'" class="mx-auto w-56 max-w-full rounded-lg bg-white object-contain" />
        <div>
          <p class="text-xs font-bold uppercase tracking-widest text-blue-700">GCash · InstaPay</p>
          <p class="mt-2 text-xl font-bold text-slate-900">SH***L D.</p>
          <p class="mt-1 text-sm text-slate-600">+63 908 529 ••••</p>
          <p class="mt-3 text-2xl font-bold text-blue-800">{{ plan.price }}</p>
          <p class="mt-2 text-sm text-slate-600">Confirm the recipient and amount in your payment app.</p>
        </div>
      </div>
      <p v-else class="my-4 rounded-lg bg-amber-50 p-4 text-sm text-amber-900">The payment QR image has not been supplied yet.</p>
      <p class="mb-3 mt-6 text-xs font-bold uppercase tracking-widest text-blue-700">Step 3 · Payment details</p>
      <div class="grid gap-4 sm:grid-cols-2">
        <label class="text-sm font-semibold">Payer name
          <input v-model="name" placeholder="Name on payment receipt" class="mt-1 block w-full rounded-lg border border-slate-300 p-3 focus:border-blue-600 focus:outline-blue-600" autocomplete="name" />
        </label>
        <label class="text-sm font-semibold">Payer email
          <input v-model="email" type="email" placeholder="you@example.com" class="mt-1 block w-full rounded-lg border border-slate-300 p-3 focus:border-blue-600 focus:outline-blue-600" autocomplete="email" />
        </label>
      </div>
      <label class="mt-4 block text-sm font-semibold">GCash Reference Number
        <input v-model="referenceNumber" maxlength="64" placeholder="e.g. 1234 567 890123" class="mt-1 block w-full rounded-lg border border-slate-300 p-3 focus:border-blue-600 focus:outline-blue-600" />
        <span class="mt-1 block text-xs font-normal text-slate-500">Enter the exact reference number shown on your GCash receipt to prevent duplicates and speed up verification.</span>
      </label>
      <label class="mt-4 block rounded-xl border border-dashed border-slate-300 bg-slate-50 p-4 text-sm font-semibold">Proof of payment
        <span class="mt-1 block font-normal text-slate-600">Choose a clear, uncropped image of your payment receipt (JPG, PNG, or WebP, max 2 MB).</span>
        <input ref="proofInput" type="file" accept="image/jpeg,image/png,image/webp" @change="selectProof" class="mt-3 block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-blue-100 file:px-4 file:py-2 file:font-semibold file:text-blue-800" />
      </label>
      <img v-if="preview" :src="preview" alt="Proof preview" class="mt-4 max-h-48 rounded-lg" />
      <button @click="submitPayment" :disabled="busy || activePaid || submission?.status === 'pending' || !name.trim() || !email.trim() || referenceNumber.trim().length < 6 || !proof"
        class="mt-5 rounded-lg bg-blue-700 px-5 py-3 font-semibold text-white disabled:cursor-not-allowed disabled:bg-slate-300">
        {{ busy ? 'Submitting…' : 'Submit for confirmation' }}
      </button>
      <p class="mt-2 text-sm text-slate-500">Your receipt will be sent to the admin for review. Check the status here or in your email after submission.</p>
    </article>
    <div v-if="warningPlan" role="dialog" aria-modal="true" aria-labelledby="payment-warning-title"
      class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4" @click.self="closePlanWarning">
      <div class="w-full max-w-lg rounded-2xl border border-amber-300 bg-white p-6 shadow-2xl">
        <div class="flex items-start gap-3">
          <span class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-amber-100 text-xl font-bold text-amber-800" aria-hidden="true">!</span>
          <div>
            <p class="text-xs font-bold uppercase tracking-widest text-amber-700">Important payment reminder</p>
            <h2 id="payment-warning-title" class="mt-1 text-xl font-bold text-slate-900">Before paying for {{ warningPlan.title }} ({{ warningPlan.price }})</h2>
          </div>
        </div>
        <p class="mt-4 text-sm text-slate-700">
          Payments are <strong>verified manually</strong> by the admin — access is activated only after the receipt and actual payment are confirmed.
        </p>
        <div class="mt-4 rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-950">
          <p class="font-bold">Please contact the admin early before sending payment</p>
          <p class="mt-1">Developer / Admin: <strong>Kurt Daryl DE Mesa</strong></p>
          <p class="mt-1 text-xs text-blue-900">Alternative contact — PPC Head: <strong>Domingo De Mesa</strong></p>
          <p class="mt-2 text-xs text-blue-900">Phone / Email: <a class="underline" href="tel:09085292366">0908 529 2366</a> · <a class="underline" href="tel:09666591797">0966 659 1797</a> · <a class="underline" href="mailto:demesakurtdaryl@gmail.com">demesakurtdaryl@gmail.com</a></p>
        </div>
        <div class="mt-4">
          <p class="text-sm font-bold text-slate-900">Tips for faster approval:</p>
          <ul class="mt-2 list-disc space-y-1.5 pl-5 text-sm text-slate-700">
            <li>Confirm the exact <strong>GCash recipient</strong> and <strong>amount ({{ warningPlan.price }})</strong> before sending.</li>
            <li>Enter the exact <strong>GCash Reference Number</strong> shown on your receipt.</li>
            <li>Upload a <strong>clear, uncropped screenshot</strong> showing date, time, amount, and reference number.</li>
            <li>Use a <strong>valid email address</strong> so you receive your confirmation and approval notice.</li>
            <li>Send a quick heads-up via <strong>Admin chat</strong> after submitting your receipt.</li>
          </ul>
        </div>
        <div class="mt-6 flex flex-wrap justify-end gap-2">
          <button type="button" @click="closePlanWarning" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
            Cancel
          </button>
          <button type="button" @click="confirmPlanWarning" class="rounded-lg bg-blue-700 px-5 py-2 text-sm font-semibold text-white hover:bg-blue-800">
            I understand, proceed to QR
          </button>
        </div>
      </div>
    </div>
    <div v-if="submission?.status === 'pending' && !pendingModalDismissed" role="dialog" aria-modal="true" aria-labelledby="pending-approval-title"
      class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4">
      <div class="w-full max-w-md rounded-2xl border border-blue-200 bg-white p-6 text-center shadow-2xl">
        <div class="mx-auto h-12 w-12 animate-spin rounded-full border-4 border-blue-200 border-t-blue-700" aria-hidden="true"></div>
        <h2 id="pending-approval-title" class="mt-4 text-xl font-bold text-slate-900">Waiting for admin approval</h2>
        <p class="mt-2 text-sm text-slate-600">
          Your payment submission <strong>#{{ submission.id }}</strong>
          <template v-if="submission.reference_number"> (Ref: <strong>{{ submission.reference_number }}</strong>)</template>
          has been received and is being reviewed.
        </p>
        <div class="mt-4 rounded-xl bg-slate-50 p-3 text-left text-xs text-slate-700">
          <p>• This page checks automatically every <strong>15 seconds</strong>.</p>
          <p class="mt-1">• You will also receive an <strong>email</strong> as soon as your payment is approved or declined.</p>
          <p class="mt-1">• Need help? Developer / Admin: <strong>Kurt Daryl DE Mesa</strong> (Alt: PPC Head <strong>Domingo De Mesa</strong>).</p>
        </div>
        <div class="mt-5 flex flex-wrap justify-center gap-2">
          <button type="button" @click="loadSubmission" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">
            Check status now
          </button>
          <button type="button" @click="pendingModalDismissed = true" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
            Minimize (chat admin)
          </button>
        </div>
      </div>
    </div>
    <div v-if="approvedModalOpen && submission?.status === 'approved'" role="dialog" aria-modal="true" aria-labelledby="approved-modal-title"
      class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4" @click.self="approvedModalOpen = false">
      <div class="w-full max-w-md rounded-2xl border border-emerald-300 bg-white p-6 text-center shadow-2xl">
        <div class="mx-auto grid h-14 w-14 place-items-center rounded-full bg-emerald-100 text-3xl font-bold text-emerald-700" aria-hidden="true">✓</div>
        <h2 id="approved-modal-title" class="mt-4 text-2xl font-bold text-slate-900">Payment approved!</h2>
        <p class="mt-2 text-sm text-slate-600">
          Your <strong>{{ submission.billing_interval === 'yearly' ? 'Yearly' : 'Monthly' }} tier</strong>
          subscription (<strong>₱{{ Number(submission.amount).toLocaleString() }}</strong>) is now active.
        </p>
        <div class="mt-4 rounded-xl bg-emerald-50 p-3 text-left text-xs text-emerald-950">
          <p v-if="submission.reference_number">Reference No.: <strong>{{ submission.reference_number }}</strong></p>
          <p v-if="endsAt" class="mt-1">Active until: <strong>{{ new Date(endsAt).toLocaleDateString(undefined, { year: 'numeric', month: 'long', day: 'numeric' }) }}</strong></p>
          <p class="mt-1">A confirmation email has also been sent to <strong>{{ submission.payer_email }}</strong>.</p>
        </div>
        <div class="mt-5 flex flex-wrap justify-center gap-2">
          <button type="button" @click="approvedModalOpen = false; emit('back')"
            class="rounded-lg bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700">
            Start using paid access
          </button>
          <button type="button" @click="approvedModalOpen = false"
            class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
            Close
          </button>
        </div>
      </div>
    </div>
    </template>
    <aside v-if="documents.length" class="sticky bottom-3 mt-5 rounded-xl border border-slate-200 bg-white p-4 shadow-md">
      <p class="text-sm font-semibold text-slate-800">Terms and cancellation</p>
      <div class="mt-2 flex flex-wrap gap-2">
        <button v-for="doc in documents" :key="doc.id" @click="emit('document', doc.id)"
          class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-medium text-blue-700 hover:bg-blue-50">{{ doc.title }}</button>
      </div>
    </aside>
    <footer class="mt-6 rounded-2xl border border-slate-200 bg-white p-5 text-sm text-slate-700">
      <h2 class="font-bold text-slate-900">Payment support</h2>
      <p class="mt-1">Need help with a payment or receipt? Contact the system owner.</p>
      <div class="mt-3 flex flex-wrap gap-x-5 gap-y-2">
        <a class="text-blue-700 underline" href="mailto:demesakurtdaryl@gmail.com">demesakurtdaryl@gmail.com</a>
        <a class="text-blue-700 underline" href="tel:09085292366">0908 529 2366</a>
        <a class="text-blue-700 underline" href="tel:09666591797">0966 659 1797</a>
      </div>
    </footer>
  </section>
</template>
