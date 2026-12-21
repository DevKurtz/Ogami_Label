<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Swal from 'sweetalert2';
import 'sweetalert2/dist/sweetalert2.min.css';
import QRCode from 'qrcode';
import ConnectionNotice from './ConnectionNotice.vue';
import ContactWidget from './ContactWidget.vue';
import ClientChat from './ClientChat.vue';
import ManualPayment from './ManualPayment.vue';
import { resolveLandingPage } from '../landingPage.js';

const toast = Swal.mixin({
    toast: true,
    position: 'top-end',
    showConfirmButton: false,
    timer: 3800,
    timerProgressBar: true,
});
function notify(icon, title, text = '') {
    return toast.fire({ icon, title, text });
}
async function confirmDelete(title, text, confirmButtonText) {
    const result = await Swal.fire({
        title,
        text,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText,
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#dc2626',
        reverseButtons: true,
        focusCancel: true,
    });
    return result.isConfirmed;
}

const batches = ref([]);
const selectedBatch = ref(null);
const selectedRecord = ref(null);
const loadingBatchId = ref(null);
const loadingRecordId = ref(null);
let recordDetailRequestId = 0;
const file = ref(null);
const fileInput = ref(null);
const batchName = ref('');
const query = ref('');
const loading = ref(false);
const error = ref('');
const success = ref(null);
const activePage = ref(window.location.pathname.toLowerCase().includes('history') || new URLSearchParams(window.location.search).get('page') === 'history' ? 'history' : 'upload');
const labelImage = ref(null);
const labelImageLoading = ref(false);
const labelImageFailed = ref(false);
const downloading = ref(false);
const pdfDownloading = ref(false);
const pdfProgress = ref({ current: 0, total: 0 });
const pdfBatchId = ref(null);
const pdfStage = ref('Loading labels');
const pdfBatchName = ref('');
const pdfProgressPercent = computed(() => pdfStage.value === 'Building PDF' ? 100 : pdfProgress.value.total ? Math.round(pdfProgress.value.current / pdfProgress.value.total * 100) : 0);
const downloadError = ref('');
const deleteEnabled = ref(false);
const userName = document.querySelector('meta[name="user-name"]')?.content ?? '';
const userEmail = document.querySelector('meta[name="user-email"]')?.content ?? '';
const subscription = ref(null);
const subscriptionPage = ref(true);
const initializing = ref(true);
const subscriptionLoadError = ref('');
let pendingLandingPage = null;
const subscriptionBadge = computed(() => {
    if (!subscription.value?.active_paid) {
        return { label: 'Free tier', classes: 'bg-slate-100 text-slate-600 border-slate-200' };
    }
    const isYearly = subscription.value.billing_interval === 'yearly';
    return {
        label: isYearly ? 'Yearly tier' : 'Monthly tier',
        classes: isYearly
            ? 'bg-indigo-100 text-indigo-800 border-indigo-200'
            : 'bg-blue-100 text-blue-800 border-blue-200',
    };
});
const checkoutBusy = ref(false);
const cancellationBusy = ref(false);
const documentsModalOpen = ref(false);
const legalDocumentTab = ref('terms');
const viewedLegalDocuments = ref({ terms: false, privacy: false, cancellation: false });
const termsAccepted = ref(false);
const viewedLegalCount = computed(() => Object.values(viewedLegalDocuments.value).filter(Boolean).length);
const allLegalDocumentsViewed = computed(() => subscription.value?.documents?.every(doc => viewedLegalDocuments.value[doc.id]) ?? false);
const nextUnviewedLegalDocument = computed(() => subscription.value?.documents?.find(doc => !viewedLegalDocuments.value[doc.id]) ?? null);
const canAcceptDocuments = computed(() => termsAccepted.value && allLegalDocumentsViewed.value);
function openLegalDocument(id) {
    legalDocumentTab.value = id;
    viewedLegalDocuments.value[id] = true;
}
function goToNextLegalDocument() {
    if (nextUnviewedLegalDocument.value) {
        openLegalDocument(nextUnviewedLegalDocument.value.id);
    }
}
const companyNameDraft = ref('');
const desktopMode = document.querySelector('meta[name="desktop-mode"]')?.content === 'true';
const desktopInstallerUrl = document.querySelector('meta[name="desktop-installer-url"]')?.content ?? '';
let redirectingAfterAuthFailure = false;
const deletingId = ref(null);
const deletingFolderName = ref('');
const deletingFolder = computed(() => typeof deletingId.value === 'string' && deletingId.value.startsWith('batch-'));
const historyLoading = ref(true);
const historyMessage = ref('');
const historyError = ref('');
const analysis = ref(null);
const analyzing = ref(false);
const canvaFile = ref(null);
const canvaFileInput = ref(null);
const designName = ref('');
const savedDesigns = ref([]);
const selectedDesignId = ref('default');
const uploadAction = ref(null);
const samplePreviewUrl = ref('');
const samplePreviewLoading = ref(false);
const samplePreviewError = ref('');
let samplePreviewRequestId = 0;
const designUndoStack = [];
const designRedoStack = [];
let restoringDesignHistory = false;
const selectedTableIds = ref([]);
const codeTypes = ref({});
const editorOpen = ref(false);
const templateElements = ref([]);
const editingTextId = ref(null);
const canvasElement = ref(null);
const draggingOverCanvas = ref(false);
const qrPreviews = ref({});
const templateSaving = ref(false);
const templateMessage = ref('');
const templateError = ref('');
const draftDesignMode = ref(false);
const canvaAuthoring = ref(false);
const draftTemplates = ref({});
const designTableIndex = ref(0);
const builtInFields = [
    ['partNumber', 'Part number'], ['partName', 'Part name'], ['quantity', 'Quantity'], ['modelName', 'Model name'],
    ['cartonWeight', 'Carton weight'], ['supplierNumber', 'Supplier number'], ['mfgDate', 'Manufacturing date'],
    ['serialNo', 'Serial number'], ['supplierPn', 'Supplier part number'], ['qrCode', 'QR code'],
    ['serialCode', 'Serial code'], ['quantityCode', 'Quantity code'], ['partNumberCode', 'Part number code'], ['supplierCode', 'Supplier code'],
];
const selectedTables = computed(() => (analysis.value?.tables ?? []).filter((table) => selectedTableIds.value.includes(table.id)));
const hasUnmatchedSelectedTables = computed(() => selectedTables.value.some((table) => !table.legacyFormat && !savedDesigns.value.some((design) => design.signature === designSignature(table.headers))));
const designTables = computed(() => selectedTables.value.filter((table) => canvaAuthoring.value || !table.legacyFormat));
const designTable = computed(() => designTables.value[designTableIndex.value] ?? null);
const designSignature = (headers) => [...(headers ?? [])].map((header) => String(header).trim().toLowerCase()).sort().join('|');
function normalizeSavedDesign(design) { return { ...design, signature: designSignature(design.headers), codeTypes: design.code_types ?? design.codeTypes ?? {}, elements: design.template?.elements ?? design.elements ?? [] }; }
async function loadSavedDesigns() {
    try { savedDesigns.value = (await request('/api/designs')).map(normalizeSavedDesign); }
    catch { savedDesigns.value = []; }
}
const matchingDesigns = computed(() => {
    const signatures = new Set((analysis.value?.tables ?? []).map((table) => designSignature(table.headers)));
    return savedDesigns.value.filter((design) => signatures.has(design.signature));
});
function designMatchesWorkbook(design) {
    return (analysis.value?.tables ?? []).some((table) => design.signature === designSignature(table.headers));
}
const selectedSavedDesign = computed(() => savedDesigns.value.find((design) => design.id === selectedDesignId.value) ?? null);
const previewSelection = computed(() => {
    if (!analysis.value || !file.value || selectedDesignId.value === 'new') return null;
    const tables = selectedTables.value;
    const design = selectedDesignId.value === 'default' ? null : selectedSavedDesign.value;
    const table = design
        ? tables.find((item) => design.signature === designSignature(item.headers))
        : selectedDesignId.value === 'default'
            ? tables.find((item) => item.legacyFormat)
            : tables.find((item) => savedDesigns.value.some((saved) => saved.signature === designSignature(item.headers)));
    if (!table) return null;
    const matchedDesign = design ?? savedDesigns.value.find((saved) => saved.signature === designSignature(table.headers));
    if (!table.legacyFormat && !matchedDesign) return null;
    return { table, design: matchedDesign ?? null };
});
function selectSavedDesign() {
    if (selectedDesignId.value === 'new') { canvaFile.value = file.value; activePage.value = 'canva'; return; }
    if (selectedDesignId.value === 'default') {
        const table = analysis.value?.tables?.find((item) => item.legacyFormat);
        if (!table) return;
        selectedTableIds.value = [table.id];
        codeTypes.value = { ...codeTypes.value, [table.id]: initialCodeTypes([table])[table.id] };
        return;
    }
    const design = selectedSavedDesign.value;
    if (!design || !analysis.value) return;
    const table = analysis.value.tables.find((item) => design.signature === designSignature(item.headers));
    if (!table) return;
    selectedTableIds.value = [table.id];
    codeTypes.value = { ...codeTypes.value, [table.id]: { ...(design.codeTypes ?? {}) } };
    draftTemplates.value = { ...draftTemplates.value, [table.id]: { elements: structuredClone(design.elements) } };
}
function applyMatchingSavedDesigns() {
    if (!analysis.value) return;
    const templates = { ...draftTemplates.value };
    const mappedCodeTypes = { ...codeTypes.value };
    for (const table of selectedTables.value) {
        if (table.legacyFormat) continue;
        const design = savedDesigns.value.find((item) => item.signature === designSignature(table.headers));
        if (design) {
            templates[table.id] = { elements: structuredClone(design.elements) };
            mappedCodeTypes[table.id] = { ...design.codeTypes };
        }
    }
    draftTemplates.value = templates;
    codeTypes.value = mappedCodeTypes;
}
function initialCodeTypes(tables) {
    return Object.fromEntries(tables.map((table) => [table.id, Object.fromEntries((table.codeColumns ?? []).map((column) => [column.header, column.suggestedType ?? '']))]));
}
function selectRecommendedTables() {
    const tables = analysis.value?.tables ?? [];
    selectedTableIds.value = tables.filter((table) => table.defaultSelected !== false).map((table) => table.id);
    codeTypes.value = initialCodeTypes(tables);
}
function selectAllTables() {
    selectedTableIds.value = (analysis.value?.tables ?? []).map((table) => table.id);
    codeTypes.value = initialCodeTypes(analysis.value?.tables ?? []);
}
function selectNoTables() { selectedTableIds.value = []; }
const errorLines = computed(() => error.value.split('\n').filter(Boolean));
const errorSummary = computed(() => {
    const missing = errorLines.value.map((line) => line.match(/^Row (\d+): (.+) is blank\.$/));
    if (missing.length > 1 && missing.every(Boolean)) {
        const fields = [...new Set(missing.map((match) => match[2]))];
        if (fields.length === 1) {
            const field = fields[0];
            const column = field === 'manufacturing date' ? 'MFG. DATE' : field;
            return `${missing.length} rows are missing ${field}. Fill in the “${column}” column for those rows, then upload again.`;
        }
    }
    return errorLines.value.length > 1
        ? `${errorLines.value.length} validation issues found. Review the details before uploading again.`
        : (errorLines.value[0] ?? 'Please review the workbook and try again.');
});

const normalizeHistorySearch = (value) => String(value ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLocaleLowerCase()
    .replace(/[^a-z0-9]/g, '');
const historyTimeZone = 'Asia/Manila';
const formatBatchDate = (value) => {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return 'Date unavailable';
    const formatted = new Intl.DateTimeFormat('en-US', {
        timeZone: historyTimeZone, month: 'short', day: 'numeric', year: 'numeric',
        hour: 'numeric', minute: '2-digit', hour12: true,
    }).format(date);
    return `${formatted} · Philippine Time`;
};
const batchDateSearchValues = (value) => {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return [];
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-US', {
        timeZone: historyTimeZone, month: 'numeric', day: 'numeric', year: 'numeric',
    }).formatToParts(date).map(({ type, value: partValue }) => [type, partValue]));
    const month = Number(parts.month);
    const day = Number(parts.day);
    const year = Number(parts.year);
    const shortYear = String(year).slice(-2);
    const monthName = new Intl.DateTimeFormat('en-US', { timeZone: historyTimeZone, month: 'long' }).format(date);
    const shortMonthName = new Intl.DateTimeFormat('en-US', { timeZone: historyTimeZone, month: 'short' }).format(date);
    const pad = (number) => String(number).padStart(2, '0');
    return [
        `${monthName} ${day}, ${year}`, `${shortMonthName} ${day}, ${year}`,
        `${month}/${day}/${year}`, `${pad(month)}/${pad(day)}/${year}`,
        `${month}/${day}/${shortYear}`, `${pad(month)}/${pad(day)}/${shortYear}`,
        `${year}-${pad(month)}-${pad(day)}`, `${day} ${monthName} ${year}`,
    ].map(normalizeHistorySearch);
};
const visibleBatches = computed(() => {
    const term = query.value.trim();
    if (!term) return batches.value;
    const normalizedTerm = normalizeHistorySearch(term);
    const lowerTerm = term.toLocaleLowerCase();
    return batches.value.filter((batch) => {
        const name = String(batch.name ?? '');
        const filename = String(batch.original_filename ?? '');
        return name.toLocaleLowerCase().includes(lowerTerm)
            || filename.toLocaleLowerCase().includes(lowerTerm)
            || (normalizedTerm !== '' && (
                normalizeHistorySearch(name).includes(normalizedTerm)
                || normalizeHistorySearch(filename).includes(normalizedTerm)
                || batchDateSearchValues(batch.created_at).some((date) => date.includes(normalizedTerm))
            ));
    });
});
const records = computed(() => selectedBatch.value?.records ?? []);
const recordIndex = computed(() => records.value.findIndex((record) => record.id === selectedRecord.value?.id));
const availableFields = computed(() => {
    if (draftDesignMode.value) return (designTable.value?.headers ?? []).map((field) => [field, field]);
    const custom = selectedRecord.value?.data?.customFields ?? [];
    return [...builtInFields, ...custom.map((field) => [field.name, field.name])];
});
const elementValue = (element) => {
    if (draftDesignMode.value) {
        const headers = designTable.value?.headers ?? [];
        const row = designTable.value?.sample?.[0] ?? [];
        const index = headers.indexOf(element.field);
        return index >= 0 ? String(row[index] ?? '') : '';
    }
    const data = selectedRecord.value?.data ?? {};
    if (element.type === 'text' && !element.field) return element.label ?? '';
    return data[element.field] ?? data.customFields?.find((field) => field.name === element.field)?.value ?? '';
};
let qrPreviewRequest = 0;
watch(
    () => templateElements.value.filter((element) => element.type === 'qr').map((element) => ({ id: element.id, value: String(elementValue(element) ?? '') })),
    async (codes) => {
        const requestId = ++qrPreviewRequest;
        const next = {};
        await Promise.all(codes.map(async ({ id, value }) => {
            if (!value.trim()) { next[id] = ''; return; }
            try { next[id] = await QRCode.toDataURL(value, { errorCorrectionLevel: 'M', margin: 2, width: 360, color: { dark: '#000000', light: '#ffffff' } }); }
            catch { next[id] = null; }
        }));
        if (requestId === qrPreviewRequest) qrPreviews.value = next;
    },
    { immediate: true },
);
async function request(url, options = {}) {
    const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', ...options, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '', ...options.headers } });
    if (response.status === 401 && url.startsWith('/api/') && !redirectingAfterAuthFailure) {
        redirectingAfterAuthFailure = true;
        window.location.replace('/history');
        throw new Error('Your sign-in session expired. Sign in again to load History.');
    }
    const body = await response.json();
    if (!response.ok) throw new Error(Object.values(body.errors ?? {})[0]?.[0] ?? body.message ?? 'Something went wrong. Please try again.');
    return body;
}
async function loadSubscription() {
    subscriptionLoadError.value = '';
    try {
        subscription.value = await request('/api/subscription');
        companyNameDraft.value = subscription.value.company === 'Ogami Local Workspace' ? '' : subscription.value.company;
        termsAccepted.value = Boolean(subscription.value.terms_accepted_at);
        return subscription.value;
    } catch (exception) {
        subscriptionLoadError.value = exception.message || 'Could not load your subscription.';
        return null;
    }
}
async function saveCompanyProfile() {
    try { await request('/api/subscription/profile', { method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ company_name: companyNameDraft.value }) }); await loadSubscription(); await notify('success', 'Company profile saved'); }
    catch (exception) { await notify('error', 'Could not save', exception.message); }
}
async function acceptLocalTerms() {
    try {
        await request('/api/subscription/terms', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ accepted: true, document_versions: { terms: subscription.value.terms_version, privacy: subscription.value.terms_version, cancellation: subscription.value.terms_version } }) });
        const updated = await loadSubscription();
        if (!updated) throw new Error(subscriptionLoadError.value);
        documentsModalOpen.value = false;
        if (pendingLandingPage) {
            const landing = pendingLandingPage;
            pendingLandingPage = null;
            await showLandingPage(landing);
        } else {
            subscriptionPage.value = true;
        }
        await notify('success', 'Document acceptance recorded');
    }
    catch (exception) { await notify('error', 'Could not record acceptance', exception.message); }
}
function declineDocuments() {
    if (desktopMode) { window.ogamiDesktop?.quit(); return; }
    logout();
}
async function enterLabelSystem() {
    subscriptionPage.value = false;
    await loadSavedDesigns();
    historyLoading.value = true;
    try { await refreshBatches(); } catch (exception) { error.value = exception.message; notify('error', 'Could not load History', exception.message); }
    finally { historyLoading.value = false; }
    try { deleteEnabled.value = (await request('/api/delete-status')).enabled; } catch { deleteEnabled.value = false; }
}

async function returnToUpload() {
    activePage.value = 'upload';
    await enterLabelSystem();
}

async function showLandingPage(page) {
    if (page === 'subscription') {
        subscriptionPage.value = true;
        return;
    }
    if (desktopMode || activePage.value !== 'history') activePage.value = 'upload';
    await enterLabelSystem();
}

async function handlePaymentUpdated() {
    const wasPaid = Boolean(subscription.value?.active_paid);
    const updated = await loadSubscription();
    if (!wasPaid && updated?.active_paid && subscriptionPage.value && !documentsModalOpen.value) {
        activePage.value = 'upload';
        const entering = enterLabelSystem();
        notify('success', 'Subscription approved!', `Your ${updated.billing_interval === 'yearly' ? 'Yearly' : 'Monthly'} tier is now active.`);
        await entering;
    }
}

async function initializeWorkspace() {
    initializing.value = true;
    const current = await loadSubscription();
    if (!current) { initializing.value = false; return; }
    const params = new URLSearchParams(window.location.search);
    const paymentAttempt = params.get('payment_attempt');
    if (paymentAttempt) {
        window.history.replaceState({}, '', window.location.pathname);
        await confirmSandboxCheckout(paymentAttempt);
    }
    const landing = resolveLandingPage(subscription.value, params.get('page'));
    if (subscription.value?.needs_acceptance) {
        pendingLandingPage = landing;
        viewedLegalDocuments.value.terms = true;
        documentsModalOpen.value = true;
    } else {
        await showLandingPage(landing);
    }
    initializing.value = false;
}
async function startSandboxCheckout(interval) {
    if (!subscription.value?.payment_configured || checkoutBusy.value) return;
    checkoutBusy.value = true;
    let checkout;
    try {
        const form = await Swal.fire({
            title: 'PayMongo sandbox · test card',
            html: `<p class="mb-3 text-left text-sm">Test only. No real charge. Enter the PayMongo test card here; the card number and CVC are sent directly to PayMongo, never to Ogami.</p><input id="pay-card" class="swal2-input" inputmode="numeric" autocomplete="cc-number" placeholder="Card number" value="4120000000000007"><div class="flex gap-2"><input id="pay-exp-month" class="swal2-input" inputmode="numeric" placeholder="MM" value="12"><input id="pay-exp-year" class="swal2-input" inputmode="numeric" placeholder="YYYY" value="2030"><input id="pay-cvc" class="swal2-input" inputmode="numeric" autocomplete="cc-csc" placeholder="CVC" value="123"></div><input id="pay-name" class="swal2-input" autocomplete="cc-name" placeholder="Name on card" value="${userName.replace(/[&<>"']/g, '')}">`,
            showCancelButton: true, confirmButtonText: `Continue · ₱${(interval === 'yearly' ? 14990 : 1499).toLocaleString('en-PH', { minimumFractionDigits: 2 })}`, cancelButtonText: 'Cancel',
            preConfirm: () => {
                const number = document.getElementById('pay-card').value.replace(/\s+/g, '');
                const month = Number(document.getElementById('pay-exp-month').value);
                const year = Number(document.getElementById('pay-exp-year').value);
                const cvc = document.getElementById('pay-cvc').value.trim();
                const name = document.getElementById('pay-name').value.trim();
                if (!/^\d{12,19}$/.test(number) || month < 1 || month > 12 || year < new Date().getFullYear() || !/^\d{3,4}$/.test(cvc) || !name) { Swal.showValidationMessage('Check the test card fields.'); return false; }
                return { number, month, year, cvc, name };
            },
        });
        if (!form.isConfirmed) return;
        checkout = await request('/api/subscription/checkout', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ billing_interval: interval }) });
        const direct = await fetch('https://api.paymongo.com/v1/payment_methods', { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: `Basic ${btoa(`${checkout.public_key}:`)}` }, body: JSON.stringify({ data: { attributes: { type: 'card', details: { card_number: form.value.number, exp_month: form.value.month, exp_year: form.value.year, cvc: form.value.cvc }, billing: { name: form.value.name, email: userEmail } } } }) });
        const methodResult = await direct.json();
        if (!direct.ok || !methodResult.data?.id) throw new Error(methodResult.errors?.[0]?.detail ?? 'PayMongo could not create the test payment method.');
        const attached = await fetch(`https://api.paymongo.com/v1/payment_intents/${encodeURIComponent(checkout.payment_intent_id)}/attach`, { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: `Basic ${btoa(`${checkout.public_key}:`)}` }, body: JSON.stringify({ data: { attributes: { payment_method: methodResult.data.id, client_key: checkout.client_key, return_url: `${window.location.origin}/?payment_attempt=${encodeURIComponent(checkout.attempt_id)}` } } }) });
        const paymentResult = await attached.json();
        if (!attached.ok) throw new Error(paymentResult.errors?.[0]?.detail ?? 'PayMongo could not attach this test card.');
        const nextAction = paymentResult.data?.attributes?.next_action?.redirect?.url;
        if (paymentResult.data?.attributes?.status === 'awaiting_next_action' && nextAction) { window.location.assign(nextAction); return; }
        await confirmSandboxCheckout(checkout.attempt_id);
    } catch (exception) {
        await notify('error', 'Sandbox checkout did not finish', exception.message);
    } finally { checkoutBusy.value = false; }
}
async function confirmSandboxCheckout(attemptId) {
    try {
        const result = await request(`/api/subscription/checkout/${encodeURIComponent(attemptId)}`);
        if (result.status === 'active') { await loadSubscription(); await notify('success', 'Sandbox subscription active', 'The test payment is verified.'); }
        else await notify('info', 'Payment not confirmed', 'Paid access stays locked until PayMongo confirms payment. Retry from the subscription page.');
    } catch (exception) { await notify('error', 'Could not verify payment', exception.message); }
}
async function cancelSubscription() {
    if (cancellationBusy.value) return;
    const result = await Swal.fire({
        title: 'Cancel company subscription?',
        html: '<p class="text-left text-sm">This sandbox subscription ends immediately after PayMongo confirms cancellation. Paid features will stop, and the company returns to one workbook upload per month. Any already-open PayMongo invoice may still be collectible.</p><label class="mt-4 block text-left text-sm">Reason<select id="cancel-reason" class="swal2-select w-full"><option value="unused">We no longer use the system</option><option value="too_expensive">Price or budget</option><option value="missing_features">Missing features</option><option value="switched_service">Switched to another service</option><option value="technical_issue">Technical problem</option><option value="other">Other</option></select></label><textarea id="cancel-details" class="swal2-textarea" maxlength="1000" placeholder="For a technical problem or other reason, please describe (at least 10 characters)."></textarea>',
        showCancelButton: true, confirmButtonText: 'Request cancellation', confirmButtonColor: '#dc2626', cancelButtonText: 'Keep subscription',
        preConfirm: () => {
            const reason = document.getElementById('cancel-reason').value;
            const details = document.getElementById('cancel-details').value.trim();
            if (['technical_issue', 'other'].includes(reason) && details.length < 10) { Swal.showValidationMessage('Add at least 10 characters for this reason.'); return false; }
            return { reason, details };
        },
    });
    if (!result.isConfirmed) return;
    cancellationBusy.value = true;
    try {
        await request('/api/subscription/cancel', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(result.value) });
        await loadSubscription();
        await notify('success', 'Subscription canceled', 'Paid access has stopped. Your company is now on Free.');
    } catch (exception) { await notify('error', 'Cancellation not confirmed', exception.message); }
    finally { cancellationBusy.value = false; }
}
async function refreshBatches() {
    batches.value = await request('/api/batches');
}
async function upload() {
    if (!file.value || !selectedTables.value.length) return;
    loading.value = true; error.value = ''; success.value = null;
    const form = new FormData(); form.append('file', file.value); form.append('name', batchName.value || file.value.name.replace(/\.[^.]+$/, ''));
    form.append('tables', JSON.stringify(selectedTables.value.map((table) => {
        const chosen = { ...table, codeTypes: codeTypes.value[table.id] ?? {} };
        if (!table.legacyFormat) chosen.labelTemplate = draftTemplates.value[table.id] ?? null;
        return chosen;
    })));
    try {
        const result = await request('/api/batches', { method: 'POST', body: form });
        await refreshBatches();
        const saved = result.batches?.[0];
        if (!saved) throw new Error('No workbook tables were saved. Analyze the file and choose at least one table.');
        selectedBatch.value = saved;
        selectedRecord.value = saved.records?.[0] ?? null;
        success.value = { name: batchName.value || file.value.name.replace(/\.[^.]+$/, ''), filename: saved.original_filename, count: result.batches.reduce((total, batch) => total + batch.row_count, 0), batchCount: result.batches.length };
        notify('success', 'Upload complete', `${success.value.count} label record(s) saved to History.`);
        file.value = null;
        batchName.value = '';
        analysis.value = null; selectedTableIds.value = []; codeTypes.value = {}; draftTemplates.value = {};
        if (fileInput.value) fileInput.value.value = '';
        activePage.value = 'history';
    } catch (exception) { error.value = exception.message; notify('error', 'Upload failed', exception.message); }
    finally { loading.value = false; }
}
async function analyzeWorkbook() {
    if (!file.value || analyzing.value) return;
    canvaFile.value = file.value;
    await analyzeCanvaWorkbook();
}
async function analyzeCanvaWorkbook() {
    if (!canvaFile.value || analyzing.value) return;
    analyzing.value = true; error.value = ''; analysis.value = null; selectedTableIds.value = []; codeTypes.value = {};
    file.value = canvaFile.value;
    const form = new FormData(); form.append('file', canvaFile.value);
    try {
        analysis.value = await request('/api/analyze', { method: 'POST', body: form });
        selectRecommendedTables();
        draftTemplates.value = {};
        const firstSelected = selectedTables.value[0];
        selectedDesignId.value = firstSelected?.legacyFormat
            ? 'default'
            : (savedDesigns.value.find((design) => design.signature === designSignature(firstSelected?.headers ?? []))?.id ?? 'new');
        codeTypes.value = initialCodeTypes(analysis.value.tables.map((table) => ({
            ...table,
            codeColumns: (table.codeColumns ?? []).map((column) => ({ ...column, suggestedType: table.legacyFormat ? column.suggestedType : '' })),
        })));
        applyMatchingSavedDesigns();
        notify('success', 'Analysis complete', `${analysis.value.tables.length} table(s) found. Choose the table for your design; assign its columns to widgets in the Canva editor.`);
    } catch (exception) { error.value = exception.message; notify('error', 'Analysis failed', exception.message); }
    finally { analyzing.value = false; }
}
async function loadSamplePreview(target) {
    const requestId = ++samplePreviewRequestId;
    samplePreviewLoading.value = false;
    samplePreviewError.value = '';
    if (samplePreviewUrl.value) URL.revokeObjectURL(samplePreviewUrl.value);
    samplePreviewUrl.value = '';
    if (!target || !file.value) return;

    samplePreviewLoading.value = true;
    const form = new FormData();
    form.append('file', file.value);
    form.append('table', JSON.stringify(target.table));
    form.append('codeTypes', JSON.stringify(codeTypes.value[target.table.id] ?? target.design?.codeTypes ?? {}));
    if (!target.table.legacyFormat) form.append('labelTemplate', JSON.stringify(draftTemplates.value[target.table.id] ?? { elements: target.design?.elements ?? [] }));
    try {
        const response = await fetch('/api/preview-label', {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', body: form,
            headers: { Accept: 'image/svg+xml, application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
        });
        const body = await response.text();
        if (!response.ok) {
            let message = 'Could not render a sample label for this workbook.';
            try { const parsed = JSON.parse(body); message = Object.values(parsed.errors ?? {})[0]?.[0] ?? parsed.message ?? message; } catch {}
            throw new Error(message);
        }
        if (requestId !== samplePreviewRequestId) return;
        samplePreviewUrl.value = URL.createObjectURL(new Blob([body], { type: 'image/svg+xml' }));
    } catch (exception) {
        if (requestId === samplePreviewRequestId) samplePreviewError.value = exception.message;
    } finally {
        if (requestId === samplePreviewRequestId) samplePreviewLoading.value = false;
    }
}
watch(previewSelection, (target) => loadSamplePreview(target), { deep: true });
function onFileChange(event) {
    error.value = '';
    success.value = null;
    analysis.value = null; selectedTableIds.value = []; codeTypes.value = {}; draftTemplates.value = {};
    file.value = event.target.files?.[0] ?? null;
    if (file.value && file.value.size > 4 * 1024 * 1024) {
        error.value = 'This file is larger than 4 MB. Choose a smaller Excel file.';
        file.value = null;
        event.target.value = '';
    }
}
function clearFile(input) {
    file.value = null;
    error.value = '';
    success.value = null;
    analysis.value = null; selectedTableIds.value = []; codeTypes.value = {}; draftTemplates.value = {};
    if (input) input.value = '';
}
async function openBatch(id) {
    const summary = batches.value.find((batch) => batch.id === id);
    selectedBatch.value = { ...(summary ?? { id }), records: [] };
    selectedRecord.value = null;
    loadingBatchId.value = id;
    try {
        const batch = await request(`/api/batches/${id}`);
        if (selectedBatch.value?.id !== id) return;
        selectedBatch.value = batch;
        const firstRecord = batch.records?.[0] ?? null;
        if (firstRecord) selectRecord(firstRecord);
    }
    catch (exception) {
        if (selectedBatch.value?.id === id) { selectedBatch.value = null; selectedRecord.value = null; }
        error.value = exception.message; notify('error', 'Could not open folder', exception.message);
    }
    finally { if (loadingBatchId.value === id) loadingBatchId.value = null; }
}
function toggleBatch(id) {
    if (selectedBatch.value?.id === id) {
        selectedBatch.value = null; selectedRecord.value = null; loadingBatchId.value = null;
        loadingRecordId.value = null; recordDetailRequestId++;
        return;
    }
    openBatch(id);
}
function selectRecord(record) {
    selectedRecord.value = record;
    if (record.data) return;
    const requestId = ++recordDetailRequestId;
    loadingRecordId.value = record.id;
    request(`/api/records/${record.id}`)
        .then((details) => { if (requestId === recordDetailRequestId && selectedRecord.value?.id === record.id) selectedRecord.value = details; })
        .catch((exception) => { if (requestId === recordDetailRequestId) notify('error', 'Could not load row details', exception.message); })
        .finally(() => { if (requestId === recordDetailRequestId) loadingRecordId.value = null; });
}
function makeLegacyTemplate() {
    let index = 0;
    const elements = [];
    const add = (type, field, label, x, y, w, h, fontSize = 18, align = 'left') => elements.push({ id: `legacy-${++index}`, type, field, label, x, y, w, h, fontSize, align });
    const box = (x, y, w, h) => add('box', '', '', x, y, w, h);
    const text = (field, label, x, y, w, h, fontSize = 18, align = 'left') => add('text', field, label, x, y, w, h, fontSize, align);
    const barcode = (field, x, y, w, h) => add('barcode', field, '', x, y, w, h);

    [[0,0,760,143],[0,143,253,146],[253,143,293,77],[546,143,214,77],[253,220,293,69],[546,220,214,69],[0,289,253,116],[253,289,293,116],[253,350,293,55],[546,289,214,116],[0,405,437,130],[437,405,323,130]].forEach((cell) => box(...cell));
    text('', 'PART NO.', 8, 5, 150, 22, 17); text('', '(P)', 8, 25, 60, 22, 17); text('partNumber', '', 0, 20, 650, 52, 62, 'center');
    barcode('partNumberCode', 95, 75, 460, 42); text('partNumberCode', '', 95, 120, 460, 20, 10, 'center'); add('qr', 'qrCode', '', 600, 12, 110, 110);
    text('', 'QUANTITY', 8, 146, 180, 22, 17); text('', '(Q)', 8, 172, 60, 22, 17); text('quantity', '', 71, 185, 190, 49, 55);
    barcode('quantityCode', 23, 237, 224, 28); text('quantityCode', '', 40, 268, 190, 20, 10, 'center');
    text('', 'PARTS DESCRIPTION', 260, 146, 275, 22, 17); text('partName', '', 260, 180, 280, 35, 22, 'center');
    text('', 'MODEL NAME', 552, 146, 205, 22, 17); text('modelName', '', 552, 180, 205, 35, 22, 'center');
    text('', 'CARTON WEIGHT (Kg)', 260, 224, 275, 22, 17); text('cartonWeight', '', 260, 250, 280, 35, 25, 'center');
    text('', 'COMPONENT S/N', 552, 224, 205, 22, 17);
    text('', 'SUPPLIER NUMBER', 8, 293, 245, 22, 17); text('', '(V)', 8, 319, 60, 22, 17); text('supplierNumber', '', 8, 319, 225, 34, 22, 'right');
    barcode('supplierCode', 23, 351, 224, 28); text('supplierCode', '', 40, 382, 190, 20, 10, 'center');
    text('', 'MFG DATE', 260, 293, 275, 22, 17); text('mfgDate', '', 260, 315, 280, 38, 25, 'center');
    text('', 'SUPPLIER PN', 552, 293, 205, 22, 17); text('', '(2P)', 552, 327, 205, 22, 17);
    text('', 'SERIAL NO', 8, 410, 180, 22, 17); text('', '(S)', 8, 435, 45, 22, 17); text('serialNo', '', 15, 435, 405, 32, 22, 'center');
    barcode('serialCode', 38, 470, 361, 32); text('serialCode', '', 38, 505, 361, 20, 10, 'center');
    text('', 'MADE IN PHILIPPINES', 444, 410, 310, 22, 17); text('', 'PHILIPPINES OGAMI', 450, 460, 300, 30, 17); text('', 'CORPORATION', 450, 482, 300, 30, 17);
    return elements;
}
function beginInlineTextEdit(event, element) {
    if (element.field) return;
    recordUndoSnapshot();
    editingTextId.value = element.id;
    nextTick(() => {
        const editor = canvasElement.value?.querySelector(`[data-text-widget="${element.id}"]`);
        if (!editor) return;
        editor.focus();
        const selection = window.getSelection();
        const range = document.createRange();
        range.selectNodeContents(editor);
        selection?.removeAllRanges();
        selection?.addRange(range);
    });
}
function updateInlineText(event, element) { element.label = event.currentTarget.textContent ?? ''; }
function finishInlineTextEdit() { editingTextId.value = null; }
function recordUndoSnapshot() {
    if (!editorOpen.value || restoringDesignHistory) return;
    designUndoStack.push(structuredClone(templateElements.value));
    if (designUndoStack.length > 50) designUndoStack.shift();
    designRedoStack.length = 0;
}
watch(activePage, async (page) => {
    if (page !== 'upload' || !analysis.value) return;
    await nextTick();
    uploadAction.value?.scrollIntoView({ behavior:'smooth', block:'center' });
});
function restoreDesignSnapshot(target, source) {
    if (!target.length) return;
    restoringDesignHistory = true;
    source.push(structuredClone(templateElements.value));
    templateElements.value = target.pop();
    nextTick(() => { restoringDesignHistory = false; });
}
function handleDesignShortcut(event) {
    if (!editorOpen.value || !(event.ctrlKey || event.metaKey)) return;
    const key = event.key.toLowerCase();
    if (key === 'z') {
        event.preventDefault();
        restoreDesignSnapshot(event.shiftKey ? designRedoStack : designUndoStack, event.shiftKey ? designUndoStack : designRedoStack);
    } else if (key === 'y') {
        event.preventDefault();
        restoreDesignSnapshot(designRedoStack, designUndoStack);
    }
}
function openEditor() {
    draftDesignMode.value = false;
    const savedElements = selectedBatch.value?.label_template?.elements;
    templateElements.value = structuredClone(Array.isArray(savedElements) && savedElements.length ? savedElements : makeLegacyTemplate());
    const isLegacyLayout = templateElements.value.some((element) => String(element.id ?? '').startsWith('legacy-'));
    if (isLegacyLayout) {
        templateElements.value.forEach((element) => {
            if (element.type === 'text' && element.field === 'partNumber' && Number(element.y) < 143) {
                element.x = 0;
                element.w = 650;
                element.align = 'center';
            }
            if (element.type === 'barcode' && element.field === 'quantityCode' && Number(element.y) >= 200 && Number(element.y) < 289) {
                element.x = 23; element.y = 237; element.w = 224; element.h = 28;
            }
            if (element.type === 'text' && element.field === 'quantityCode' && Number(element.y) >= 250 && Number(element.y) < 300) {
                element.x = 40; element.y = 268; element.w = 190; element.h = 20; element.align = 'center';
            }
        });
    }
    editingTextId.value = null;
    templateMessage.value = ''; templateError.value = ''; editorOpen.value = true;
}
function startDesign(authoring = false) {
    canvaAuthoring.value = authoring;
    draftDesignMode.value = true;
    designTableIndex.value = 0;
    templateElements.value = structuredClone(draftTemplates.value[designTables.value[0]?.id]?.elements ?? []);
    designUndoStack.length = 0; designRedoStack.length = 0;
    templateMessage.value = ''; templateError.value = ''; editorOpen.value = true;
}
async function startCanvaDesign() {
    if (!designName.value.trim()) { notify('warning', 'Name your design', 'Enter a design name first.'); return; }
    if (canvaFile.value && !analysis.value) {
        await analyzeCanvaWorkbook();
        if (!analysis.value) return;
    }
    templateError.value = '';
    canvaAuthoring.value = true;
    draftDesignMode.value = true;
    designTableIndex.value = 0;
    draftTemplates.value = {};
    templateElements.value = [];
    designUndoStack.length = 0; designRedoStack.length = 0;
    startDesign(true);
}
async function renameCanvasWidget(event, element) {
    event.stopPropagation();
    const result = await Swal.fire({ title: 'Rename design item', input: 'text', inputValue: element.name || (element.field ? `${element.field} field` : element.type), showCancelButton: true, confirmButtonText: 'Save name', inputValidator: (value) => value.trim() ? undefined : 'Enter a name.' });
    if (result.isConfirmed) { recordUndoSnapshot(); element.name = result.value.trim(); }
}
function addCanvasElement(type, field = '') {
    recordUndoSnapshot();
    const label = type === 'text' && !field ? 'Text' : '';
    const isBorder = type === 'box';
    const element = { id:`el-${Date.now()}-${Math.random().toString(16).slice(2)}`, type, field, label, x:isBorder ? 0 : 30, y:isBorder ? 0 : 30, w:isBorder ? 760 : type === 'qr' ? 120 : 220, h:isBorder ? 535 : type === 'qr' ? 120 : 44, fontSize:20 };
    templateElements.value.push(element);
    return element;
}
function startToolDrag(event, type) {
    if (!event.dataTransfer) return;
    event.dataTransfer.effectAllowed = 'copy';
    event.dataTransfer.setData('text/plain', type);
}
function canvasDrop(event) {
    event.preventDefault();
    draggingOverCanvas.value = false;
    if (!canvasElement.value) return;
    const type = event.dataTransfer?.getData('text/plain');
    if (!['text','barcode','qr'].includes(type)) return;
    const rect = canvasElement.value.getBoundingClientRect();
    const element = addCanvasElement(type);
    const x = (event.clientX - rect.left) * 760 / rect.width;
    const y = (event.clientY - rect.top) * 535 / rect.height;
    element.x = Math.round(Math.max(0, Math.min(760 - element.w, x - element.w / 2)));
    element.y = Math.round(Math.max(0, Math.min(535 - element.h, y - element.h / 2)));
}
let activeCanvasInteraction = null;
function beginCanvasInteraction(event, element, mode) {
    if (event.button !== 0 || !canvasElement.value) return;
    event.preventDefault();
    recordUndoSnapshot();
    const bounds = canvasElement.value.getBoundingClientRect();
    activeCanvasInteraction = {
        element,
        mode,
        startX: event.clientX,
        startY: event.clientY,
        elementX: Number(element.x),
        elementY: Number(element.y),
        elementW: Number(element.w),
        elementH: Number(element.h),
        scaleX: bounds.width / 760,
        scaleY: bounds.height / 535,
    };
    window.addEventListener('pointermove', moveCanvasInteraction);
    window.addEventListener('pointerup', endCanvasInteraction);
    window.addEventListener('pointercancel', endCanvasInteraction);
}
function moveCanvasInteraction(event) {
    const active = activeCanvasInteraction;
    if (!active) return;
    const dx = (event.clientX - active.startX) / active.scaleX;
    const dy = (event.clientY - active.startY) / active.scaleY;
    if (active.mode === 'resize') {
        active.element.w = Math.round(Math.max(20, Math.min(760 - active.elementX, active.elementW + dx)));
        active.element.h = Math.round(Math.max(20, Math.min(535 - active.elementY, active.elementH + dy)));
    } else {
        active.element.x = Math.round(Math.max(0, Math.min(760 - active.elementW, active.elementX + dx)));
        active.element.y = Math.round(Math.max(0, Math.min(535 - active.elementH, active.elementY + dy)));
    }
}
function endCanvasInteraction() {
    activeCanvasInteraction = null;
    window.removeEventListener('pointermove', moveCanvasInteraction);
    window.removeEventListener('pointerup', endCanvasInteraction);
    window.removeEventListener('pointercancel', endCanvasInteraction);
}
async function saveTemplate() {
    if (draftDesignMode.value) {
        templateError.value = '';
        if (!designName.value.trim()) { templateError.value = 'Enter a design name before saving.'; return; }
        if (!templateElements.value.length) { templateError.value = 'Add at least one text, barcode, QR code, or border element to the canvas.'; notify('warning', 'Your canvas is empty', 'Add at least one design element before continuing.'); return; }
        templateSaving.value = true;
        try {
            const tableToSave = designTable.value;
            if (tableToSave) draftTemplates.value[tableToSave.id] = { elements: structuredClone(templateElements.value) };
            const elementCodeTypes = Object.fromEntries(templateElements.value.filter((element) => ['barcode','qr'].includes(element.type) && element.field).map((element) => [element.field, element.type]));
            const saved = normalizeSavedDesign(await request('/api/designs', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({ name:designName.value.trim(), headers:tableToSave?.headers ?? [], codeTypes:elementCodeTypes, template:{ elements:templateElements.value } }) }));
            savedDesigns.value = [saved, ...savedDesigns.value.filter((item) => item.id !== saved.id)];
            if (designTableIndex.value + 1 < designTables.value.length) {
                designTableIndex.value += 1;
                templateElements.value = structuredClone(draftTemplates.value[designTables.value[designTableIndex.value]?.id]?.elements ?? []);
                templateMessage.value = '';
                return;
            }
            templateMessage.value = saved.headers.length ? `“${saved.name}” saved for matching Excel columns.` : `“${saved.name}” saved as a static design.`;
            notify('success', 'Design saved', saved.headers.length ? 'It will appear in Upload when the workbook columns match exactly.' : 'This static design is saved to your account; upload a workbook to create a design linked to its columns.');
            if (tableToSave) selectedDesignId.value = saved.id;
            editorOpen.value = false;
            draftDesignMode.value = false;
            canvaAuthoring.value = false;
            activePage.value = 'upload';
            await nextTick();
            uploadAction.value?.scrollIntoView({ behavior:'smooth', block:'center' });
        } catch (exception) { templateError.value = exception.message; notify('error', 'Could not save design', exception.message); }
        finally { templateSaving.value = false; }
        return;
    }
    if (!selectedBatch.value) return;
    templateSaving.value = true; templateError.value = ''; templateMessage.value = '';
    try {
        const updated = await request(`/api/batches/${selectedBatch.value.id}/template`, { method:'PUT', headers:{'Content-Type':'application/json'}, body:JSON.stringify({ template:{ elements:templateElements.value } }) });
        selectedBatch.value = updated;
        selectedRecord.value = updated.records?.find((row) => row.id === selectedRecord.value?.id) ?? updated.records?.[0] ?? null;
        templateMessage.value = 'Design saved for this workbook.';
        notify('success', 'Design saved', 'The label design was updated for this workbook.');
    } catch (exception) { templateError.value = exception.message; notify('error', 'Could not save design', exception.message); }
    finally { templateSaving.value = false; }
}
async function deleteBatch(batch) {
    if (!deleteEnabled.value || deletingId.value) return;
    if (!await confirmDelete('Delete this folder?', `“${batch.name}” and all ${batch.row_count} label record(s) will be permanently deleted.`, 'Delete folder')) return;
    deletingId.value = `batch-${batch.id}`;
    deletingFolderName.value = batch.name;
    historyError.value = '';
    historyMessage.value = '';
    try {
        await request(`/api/batches/${batch.id}`, { method: 'DELETE' });
        batches.value = batches.value.filter((item) => item.id !== batch.id);
        if (selectedBatch.value?.id === batch.id) {
            selectedBatch.value = null;
            selectedRecord.value = null;
        }
        historyMessage.value = `Workbook folder “${batch.name}” and its labels were deleted.`;
        notify('success', 'Folder deleted', 'The workbook and its labels were removed.');
    } catch (exception) { historyError.value = exception.message; notify('error', 'Could not delete folder', exception.message); }
    finally { deletingId.value = null; deletingFolderName.value = ''; }
}
async function deleteRecord(record) {
    if (!deleteEnabled.value || deletingId.value) return;
    if (!await confirmDelete('Delete this label?', `The label for Row ${record.row_number} will be permanently deleted.`, 'Delete label')) return;
    const batchId = selectedBatch.value?.id;
    const previousIndex = recordIndex.value;
    const deletingSelectedRecord = selectedRecord.value?.id === record.id;
    deletingId.value = `record-${record.id}`;
    historyError.value = '';
    historyMessage.value = '';
    try {
        await request(`/api/records/${record.id}`, { method: 'DELETE' });
        if (batchId) {
            const remainingRecords = records.value.filter((item) => item.id !== record.id);
            const updatedBatch = { ...selectedBatch.value, row_count: remainingRecords.length, records: remainingRecords };
            selectedBatch.value = updatedBatch;
            batches.value = batches.value.map((item) => item.id === batchId ? { ...item, row_count: remainingRecords.length } : item);
            if (deletingSelectedRecord) {
                selectedRecord.value = null;
                const nextRecord = remainingRecords[Math.min(previousIndex, remainingRecords.length - 1)] ?? null;
                if (nextRecord) selectRecord(nextRecord);
            }
        }
        historyMessage.value = `Row ${record.row_number} label was deleted.`;
        notify('success', 'Label deleted', `Row ${record.row_number} was removed from this workbook.`);
    } catch (exception) { historyError.value = exception.message; notify('error', 'Could not delete label', exception.message); }
    finally { deletingId.value = null; }
}
function logout() {
    if (desktopMode && window.ogamiDesktop?.logout) {
        window.ogamiDesktop.logout();
        return;
    }
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = '/logout';
    const token = document.createElement('input');
    token.type = 'hidden';
    token.name = '_token';
    token.value = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    form.appendChild(token);
    document.body.appendChild(form);
    form.submit();
}
function moveRecord(step) {
    const next = records.value[recordIndex.value + step]; if (next) selectRecord(next);
}
// Bump this when the server-side SVG renderer changes so immutable cached label images are refreshed.
const labelRenderRevision = `barcode-overlap-fix-20261128-v1:${new URL(import.meta.url).pathname.split('/').pop() ?? 'app'}`;
function labelUrl(record) { return `/api/records/${record.id}/label.svg?v=${encodeURIComponent(selectedBatch.value?.updated_at ?? record.updated_at ?? '')}&r=${encodeURIComponent(labelRenderRevision)}`; }
function onLabelImageLoad() { labelImageLoading.value = false; labelImageFailed.value = false; }
function onLabelImageError() { labelImageLoading.value = false; labelImageFailed.value = true; }
watch(() => selectedRecord.value?.id, (id) => {
    labelImageFailed.value = false;
    labelImageLoading.value = Boolean(id);
});
function printLabel() {
    if (!selectedRecord.value) return;
    window.print();
}
async function downloadLabel(record) {
    const image = labelImage.value;
    if (!image || downloading.value) return;
    downloading.value = true;
    downloadError.value = '';
    try {
        if (typeof image.decode === 'function') await image.decode();
        else if (!image.complete) await new Promise((resolve, reject) => { image.onload = resolve; image.onerror = reject; });

        const canvas = document.createElement('canvas');
        canvas.width = 1800;
        canvas.height = Math.round(canvas.width * 124.5 / 174.5);
        const context = canvas.getContext('2d');
        if (!context) throw new Error('PNG conversion is not available in this browser.');
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(image, 0, 0, canvas.width, canvas.height);

        const png = await new Promise((resolve, reject) => canvas.toBlob((blob) => blob ? resolve(blob) : reject(new Error('The PNG image could not be created.')), 'image/png'));
        const safeName = (selectedBatch.value?.name || 'ogami-label').replace(/[<>:"/\\|?*\u0000-\u001F]/g, '-').trim() || 'ogami-label';
        const url = URL.createObjectURL(png);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${safeName}-row-${record.row_number}.png`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
        notify('success', 'PNG downloaded', `Row ${record.row_number} label is saved to your downloads.`);
    } catch (exception) {
        downloadError.value = 'Could not create the PNG image. Please wait for the label to load and try again.';
        notify('error', 'PNG download failed', exception.message || downloadError.value);
    } finally {
        downloading.value = false;
    }
}

async function rasterizeLabelForPdf(record, svgMarkup, width = 1500) {
    const image = new Image();
    image.decoding = 'async';
    const svgUrl = URL.createObjectURL(new Blob([svgMarkup], { type: 'image/svg+xml;charset=utf-8' }));
    image.src = svgUrl;
    const loadImage = typeof image.decode === 'function'
        ? image.decode()
        : new Promise((resolve, reject) => {
            if (image.complete && image.naturalWidth > 0) return resolve();
            image.onload = resolve;
            image.onerror = () => reject(new Error(`The label image for Row ${record.row_number} could not be loaded.`));
        });
    let imageTimeout;
    try {
        await Promise.race([
            loadImage,
            new Promise((_, reject) => { imageTimeout = window.setTimeout(() => reject(new Error(`Preparing Row ${record.row_number} took too long. Please retry the PDF download.`)), 20000); }),
        ]);
    } finally {
        window.clearTimeout(imageTimeout);
        URL.revokeObjectURL(svgUrl);
    }

    const height = Math.round(width * 124.5 / 174.5);
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext('2d');
    if (!context) throw new Error('This browser could not prepare a label image for the PDF.');
    context.fillStyle = '#fff';
    context.fillRect(0, 0, width, height);
    context.drawImage(image, 0, 0, width, height);
    // Render at 218 DPI, enough for sharp printed codes while avoiding unnecessary
    // pixel work and large intermediate images at the old 337-DPI setting.
    // Let the browser's native encoder compress the label instead of copying
    // millions of pixels through JavaScript and deflating them by hand.
    const jpeg = await new Promise((resolve, reject) => canvas.toBlob(
        (blob) => blob ? resolve(blob) : reject(new Error('The browser could not encode a label image for the PDF.')),
        'image/jpeg',
        0.96,
    ));
    return { width, height, bytes: new Uint8Array(await jpeg.arrayBuffer()), jpeg: true };
}

function buildTwoUpPdf(images) {
    const pageWidth = 595.28; // A4 portrait, points
    const pageHeight = 841.89;
    const labelWidth = 494.72; // exact outer label width measured from the client PDF
    const labelHeight = 352.8; // exact outer label height measured from the client PDF
    const gap = 47.5; // space between the two guide labels
    const top = 17.5; // guide places the first label near the page top
    const x = 45.9; // guide's left edge on A4
    const pageCount = Math.ceil(images.length / 2);
    const objects = new Array(3 + pageCount * 4);
    const ascii = (value) => new TextEncoder().encode(value);
    const setObject = (id, data) => { objects[id] = typeof data === 'string' ? ascii(data) : data; };

    setObject(1, '<< /Type /Catalog /Pages 2 0 R >>');
    const pageIds = Array.from({ length: pageCount }, (_, index) => 3 + index * 4);
    setObject(2, `<< /Type /Pages /Kids [${pageIds.map((id) => `${id} 0 R`).join(' ')}] /Count ${pageCount} >>`);

    for (let page = 0; page < pageCount; page++) {
        const pageId = pageIds[page];
        const contentId = pageId + 1;
        const imageIds = [pageId + 2, pageId + 3];
        const firstIndex = page * 2;
        const pageImages = images.slice(firstIndex, firstIndex + 2);
        const blankImage = { width: 1, height: 1, bytes: new Uint8Array([120, 156, 99, 248, 255, 255, 63, 0, 5, 254, 2, 254]), jpeg: false };
        const xobjects = pageImages.map((_, index) => `/Im${index + 1} ${imageIds[index]} 0 R`).join(' ');
        setObject(pageId, `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${pageWidth} ${pageHeight}] /Resources << /XObject << ${xobjects} >> >> /Contents ${contentId} 0 R >>`);
        const commands = pageImages.map((_, index) => {
            const slotBottom = pageHeight - top - labelHeight - index * (labelHeight + gap);
            return `q ${labelWidth} 0 0 ${labelHeight} ${x} ${slotBottom} cm /Im${index + 1} Do Q`;
        }).join('\n');
        const content = ascii(commands);
        setObject(contentId, concatBytes([ascii(`<< /Length ${content.length} >>\nstream\n`), content, ascii('\nendstream')]));
        [pageImages[0], pageImages[1] ?? blankImage].forEach((image, index) => {
            const encoding = image.jpeg
                ? '/Filter /DCTDecode'
                : '/Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 3 /BitsPerComponent 8 /Columns ' + image.width + ' >>';
            setObject(imageIds[index], concatBytes([
                ascii(`<< /Type /XObject /Subtype /Image /Width ${image.width} /Height ${image.height} /ColorSpace /DeviceRGB /BitsPerComponent 8 ${encoding} /Length ${image.bytes.length} >>\nstream\n`),
                image.bytes,
                ascii('\nendstream'),
            ]));
        });
    }

    const parts = [ascii('%PDF-1.4\n')];
    const offsets = [0];
    let length = parts[0].length;
    for (let id = 1; id < objects.length; id++) {
        offsets[id] = length;
        const object = concatBytes([ascii(`${id} 0 obj\n`), objects[id], ascii('\nendobj\n')]);
        parts.push(object);
        length += object.length;
    }
    const xrefOffset = length;
    let xref = `xref\n0 ${objects.length}\n0000000000 65535 f \n`;
    for (let id = 1; id < objects.length; id++) xref += `${String(offsets[id]).padStart(10, '0')} 00000 n \n`;
    xref += `trailer\n<< /Size ${objects.length} /Root 1 0 R >>\nstartxref\n${xrefOffset}\n%%EOF`;
    parts.push(ascii(xref));
    return new Blob(parts, { type: 'application/pdf' });
}

function concatBytes(parts) {
    const result = new Uint8Array(parts.reduce((sum, part) => sum + part.length, 0));
    let offset = 0;
    for (const part of parts) { result.set(part, offset); offset += part.length; }
    return result;
}

async function downloadBatchPdf(batch = selectedBatch.value) {
    if (!batch || pdfDownloading.value) return;
    pdfDownloading.value = true;
    pdfBatchId.value = batch.id;
    pdfBatchName.value = batch.name;
    try {
        let pdfBatch = batch;
        let batchRecords = selectedBatch.value?.id === batch.id ? records.value : null;
        if (!batchRecords) {
            pdfBatch = await request(`/api/batches/${batch.id}`);
            batchRecords = pdfBatch.records ?? [];
        }
        if (!batchRecords.length) throw new Error('This folder has no label records to export.');
        pdfProgress.value = { current: 0, total: batchRecords.length };
        const images = [];
        const labelsPerRequest = 12;
        const parallelRasterizations = 4;
        for (let start = 0; start < batchRecords.length; start += labelsPerRequest) {
            pdfStage.value = 'Loading labels';
            const pageGroup = batchRecords.slice(start, start + labelsPerRequest);
            const payload = await request(`/api/batches/${batch.id}/label-svgs?offset=${start}&limit=${labelsPerRequest}`);
            if (!Array.isArray(payload.labels) || payload.labels.length !== pageGroup.length || payload.labels.some((label, index) => label.id !== pageGroup[index].id)) {
                throw new Error(`The server returned ${payload.labels?.length ?? 0} label image(s) for rows ${start + 1}–${start + pageGroup.length}; expected ${pageGroup.length}. Refresh History and try again.`);
            }
            for (let groupStart = 0; groupStart < pageGroup.length; groupStart += parallelRasterizations) {
                const records = pageGroup.slice(groupStart, groupStart + parallelRasterizations);
                const labelSvgs = payload.labels.slice(groupStart, groupStart + parallelRasterizations);
                const results = await Promise.allSettled(records.map((record, index) => rasterizeLabelForPdf(record, labelSvgs[index].svg)));
                const failed = results.findIndex((result) => result.status === 'rejected');
                if (failed >= 0) {
                    const record = records[failed];
                    throw new Error(`PDF stopped at Row ${record.row_number}: ${results[failed].reason?.message ?? 'The label image could not be prepared.'}`);
                }
                images.push(...results.map((result) => result.value));
                pdfProgress.value = { current: images.length, total: batchRecords.length };
                // Give the browser a paint opportunity so the per-row progress is visible.
                await new Promise((resolve) => window.requestAnimationFrame(() => resolve()));
            }
        }
        pdfStage.value = 'Building PDF';
        await new Promise((resolve) => window.requestAnimationFrame(() => resolve()));
        const pdf = buildTwoUpPdf(images);
        const url = URL.createObjectURL(pdf);
        const link = document.createElement('a');
        const safeName = (pdfBatch.name || 'ogami-label').replace(/[<>:"/\\|?*\u0000-\u001F]/g, '-').trim() || 'ogami-label';
        link.href = url;
        link.download = `${safeName}-labels.pdf`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 60000);
        notify('success', 'PDF downloaded', `${images.length} labels from “${pdfBatch.name}” saved, two per A4 page (${Math.ceil(images.length / 2)} pages).`);
    } catch (exception) {
        notify('error', 'PDF download failed', exception.message || 'Could not create the PDF. Please try again.');
    } finally {
        pdfDownloading.value = false;
        pdfBatchId.value = null;
        pdfBatchName.value = '';
    }
}

let unsubscribeDesktopSync = null;
onMounted(async () => {
    window.addEventListener('keydown', handleDesignShortcut);
    if (desktopMode && window.ogamiDesktop?.onSubscriptionUpdated) {
        unsubscribeDesktopSync = window.ogamiDesktop.onSubscriptionUpdated(handlePaymentUpdated);
    }
    window.ogamiDesktop?.ready();
    await initializeWorkspace();
    window.addEventListener('pageshow', handlePageShow);
});
function handlePageShow(event) {
    if (!event.persisted) return;
    const previouslyOpenBatchId = selectedBatch.value?.id;
    historyLoading.value = true;
    error.value = '';
    selectedBatch.value = null;
    selectedRecord.value = null;
    refreshBatches()
        .then(async () => {
            deleteEnabled.value = (await request('/api/delete-status')).enabled;
            if (previouslyOpenBatchId && batches.value.some((batch) => batch.id === previouslyOpenBatchId)) {
                await openBatch(previouslyOpenBatchId);
            }
        })
        .catch((exception) => { error.value = exception.message; })
        .finally(() => { historyLoading.value = false; });
}
onBeforeUnmount(() => {
    window.removeEventListener('keydown', handleDesignShortcut);
    window.removeEventListener('pageshow', handlePageShow);
    if (unsubscribeDesktopSync) { unsubscribeDesktopSync(); unsubscribeDesktopSync = null; }
    samplePreviewRequestId++;
    if (samplePreviewUrl.value) URL.revokeObjectURL(samplePreviewUrl.value);
    endCanvasInteraction();
});
</script>

<template>
  <div class="min-h-screen bg-slate-100 text-slate-900">
    <ContactWidget />
    <ClientChat v-if="!desktopMode" />
    <div v-if="documentsModalOpen && subscription" class="fixed inset-0 z-50 grid place-items-center bg-slate-950/70 p-4" role="dialog" aria-modal="true" aria-labelledby="legal-title">
      <section class="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
        <header class="border-b bg-slate-50 p-6">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-xs font-bold uppercase tracking-wider text-blue-700">Before continuing</p>
            <span class="rounded-full px-3 py-1 text-xs font-bold"
              :class="allLegalDocumentsViewed ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900'">
              {{ viewedLegalCount }} / {{ subscription.documents.length }} reviewed {{ allLegalDocumentsViewed ? '✓' : '' }}
            </span>
          </div>
          <h1 id="legal-title" class="mt-1 text-2xl font-bold text-slate-900">Review and accept our service policies</h1>
          <p class="mt-1 text-sm text-slate-600">Please review all <strong>{{ subscription.documents.length }} tabs</strong> below before accepting. You only need to accept this once for the current version.</p>
        </header>
        <nav class="flex gap-2 overflow-x-auto border-b bg-white px-6 pt-3" aria-label="Service policy documents">
          <button v-for="(doc, index) in subscription.documents" :key="doc.id" type="button"
            @click="openLegalDocument(doc.id)"
            class="flex items-center gap-2 whitespace-nowrap rounded-t-lg border-b-2 px-4 py-2.5 text-sm font-semibold transition"
            :class="legalDocumentTab===doc.id ? 'border-blue-700 bg-blue-50 text-blue-800' : 'border-transparent text-slate-500 hover:bg-slate-50 hover:text-slate-700'">
            <span>{{ index + 1 }}. {{ doc.title }}</span>
            <span v-if="viewedLegalDocuments[doc.id]" class="grid h-5 w-5 place-items-center rounded-full bg-emerald-100 text-[11px] font-bold text-emerald-800" aria-label="Reviewed">✓</span>
            <span v-else class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-900">Unread</span>
          </button>
        </nav>
        <article class="min-h-0 flex-1 overflow-y-auto p-6 text-sm leading-6 text-slate-700">
          <template v-if="legalDocumentTab==='terms'">
            <h2 class="text-lg font-bold text-slate-900">Terms of Service</h2>
            <p class="mt-3"><strong>1. Software and data ownership.</strong> Ogami Label Studio is operated by its owner/developer, Kurt Daryl DE Mesa. The software and source code remain the property of the provider. Your company retains full ownership of all uploaded Excel workbooks, label designs, and generated label records.</p>
            <p class="mt-3"><strong>2. Plans and pricing.</strong> You may use the <strong>Free tier</strong> (1 workbook upload per company each month) or upgrade to a paid company subscription: <strong>Monthly tier (₱1,499 / month)</strong> or <strong>Yearly tier (₱14,990 / year)</strong>. Paid plans do not renew automatically.</p>
            <p class="mt-3"><strong>3. Manual payment verification.</strong> Paid subscriptions are paid via the official GCash / InstaPay QR shown inside the app. You must submit your payer name, email, exact GCash Reference Number, and a clear proof of payment image. Paid access activates only after the admin manually verifies and approves your payment.</p>
            <p class="mt-3"><strong>4. Subscription duration and history.</strong> Paid access lasts for exactly one month or one year from the approval date. When a paid period ends, the account returns to the Free tier. Your previously generated labels and upload history remain saved and accessible.</p>
            <p class="mt-3"><strong>5. Acceptable use and support.</strong> Duplicate reference numbers, altered screenshots, or unauthorized access attempts may be declined or suspended. For urgent payment or system concerns, contact <strong>Developer / Admin: Kurt Daryl DE Mesa</strong> (Alternative: <strong>PPC Head Domingo De Mesa</strong>) at 0908 529 2366 / 0966 659 1797 or demesakurtdaryl@gmail.com.</p>
          </template>
          <template v-else-if="legalDocumentTab==='privacy'">
            <h2 class="text-lg font-bold text-slate-900">Privacy Policy</h2>
            <p class="mt-3"><strong>1. Information we store.</strong> To operate Ogami Label Studio, we store your account details (name, username, email), company subscription status, uploaded workbook data, label designs, generated label records, and support chat messages.</p>
            <p class="mt-3"><strong>2. Payment submission records.</strong> When you submit a paid subscription request, we store your payer name, payer email, GCash Reference Number, selected plan, amount, and uploaded proof of payment image solely for manual verification, audit history, and email updates. We do <strong>not</strong> ask for or store card numbers, CVCs, or GCash MPINs.</p>
            <p class="mt-3"><strong>3. Web and desktop storage.</strong> On the web portal, data is stored securely in the shared cloud database. On the desktop app, uploaded workbooks and generated label records are stored locally on that device so you can keep working offline.</p>
            <p class="mt-3"><strong>4. Notifications and communication.</strong> Your submitted email address is used to send payment confirmation, approval, and decline notices. Chat messages are shared only between your signed-in account and the system admin.</p>
            <p class="mt-3"><strong>5. Contact for privacy concerns.</strong> For data export, correction, or privacy requests, contact <strong>Developer / Admin: Kurt Daryl DE Mesa</strong> at demesakurtdaryl@gmail.com or 0908 529 2366 / 0966 659 1797.</p>
          </template>
          <template v-else>
            <h2 class="text-lg font-bold text-slate-900">Cancellation and Refund Policy</h2>
            <p class="mt-3"><strong>1. No automatic charges.</strong> Because payments are made manually through GCash / InstaPay QR, there are no recurring automatic deductions. Simply choose not to submit a new payment if you do not wish to renew.</p>
            <p class="mt-3"><strong>2. Declined payments and refunds.</strong> If your payment submission is declined after review, the admin will send you the reason via email and in-app chat. If funds were actually received for a declined or duplicate transaction, the admin is committed to returning the payment to your original account after verification.</p>
            <p class="mt-3"><strong>3. Before paying.</strong> To avoid delays or incorrect transfers, please contact the admin early (<strong>Developer / Admin: Kurt Daryl DE Mesa</strong>, or alternative <strong>PPC Head Domingo De Mesa</strong>), verify the exact recipient and amount, and upload a clear, uncropped screenshot with the exact GCash Reference Number.</p>
            <p class="mt-3"><strong>4. After a subscription ends.</strong> Existing label history and saved designs are not deleted when a subscription expires or is not renewed. Only new monthly workbook uploads follow Free tier limits.</p>
          </template>
        </article>
        <footer class="border-t bg-slate-50 p-5">
          <div v-if="nextUnviewedLegalDocument" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-950">
            <span>Please read <strong>{{ nextUnviewedLegalDocument.title }}</strong> to unlock acceptance ({{ viewedLegalCount }}/{{ subscription.documents.length }} reviewed).</span>
            <button type="button" @click="goToNextLegalDocument" class="rounded-lg bg-amber-600 px-3 py-1.5 font-bold text-white hover:bg-amber-700">
              Next: {{ nextUnviewedLegalDocument.title }} →
            </button>
          </div>
          <label class="flex items-start gap-3 text-sm" :class="!allLegalDocumentsViewed ? 'opacity-60' : ''">
            <input v-model="termsAccepted" :disabled="!allLegalDocumentsViewed" type="checkbox" class="mt-1"/>
            <span>I have read and agree to the <strong>Terms of Service</strong>, <strong>Privacy Policy</strong>, and <strong>Cancellation and Refund Policy</strong>.</span>
          </label>
          <div class="mt-4 flex flex-wrap justify-between gap-3">
            <button type="button" @click="declineDocuments" class="rounded-lg border border-slate-300 px-4 py-2 font-semibold text-slate-700 hover:bg-white">Decline and exit</button>
            <button type="button" :disabled="!canAcceptDocuments" @click="acceptLocalTerms" class="rounded-lg bg-blue-700 px-5 py-2 font-semibold text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:opacity-40">Accept and continue</button>
          </div>
        </footer>
      </section>
    </div>
    <div v-if="initializing" role="status" class="mx-auto max-w-5xl px-5 py-8 text-slate-600">Loading company subscription…</div>
    <template v-else-if="subscriptionPage && subscription">
      <ManualPayment :documents="subscription.documents" :ends-at="subscription.ends_at"
        :desktop-mode="desktopMode" :active-paid="subscription.active_paid" :user-name="userName" :user-email="userEmail"
        @updated="handlePaymentUpdated" @back="returnToUpload"
        @document="id => { openLegalDocument(id); documentsModalOpen=true; termsAccepted=Boolean(subscription.terms_accepted_at); }" />
    </template>
    <div v-else-if="subscriptionPage" class="mx-auto max-w-5xl px-5 py-8">
      <p role="alert" class="text-red-800">{{ subscriptionLoadError || 'Could not load your subscription.' }}</p>
      <button type="button" @click="initializeWorkspace" class="mt-3 rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white">Retry</button>
    </div>
    <template v-else>
    <header class="sticky top-0 z-10 border-b border-slate-200 bg-white">
      <div class="mx-auto flex h-16 max-w-7xl items-center gap-9 px-5">
        <div class="flex shrink-0 items-center gap-2 whitespace-nowrap text-lg font-extrabold"><img :src="'/ogami-mark.svg'" alt="" class="h-9 w-9"/><span>OGAMI <span class="text-blue-600">LABEL STUDIO</span></span></div>
        <nav class="flex h-full gap-2">
          <button v-for="page in ['upload','canva','history']" :key="page" @click="activePage=page" class="border-b-2 px-4 capitalize" :class="activePage===page?'border-blue-600 font-bold text-blue-700':'border-transparent text-slate-500'">{{ page==='canva'?'Canva Design':page }}</button><button @click="subscriptionPage=true; loadSubscription()" class="flex items-center gap-2 border-b-2 border-transparent px-4 font-semibold text-indigo-700"><span>Subscription</span><span v-if="subscription" class="rounded-full border px-2 py-0.5 text-[11px] font-bold" :class="subscriptionBadge.classes">{{ subscriptionBadge.label }}</span></button>
        </nav>
        <div class="ml-auto flex items-center gap-3 text-xs text-slate-500"><span v-if="desktopMode" class="rounded-full bg-emerald-50 px-3 py-1.5 font-semibold text-emerald-700">Offline · saved on this device</span><template v-else><a v-if="desktopInstallerUrl" :href="desktopInstallerUrl" download target="_blank" rel="noopener noreferrer" class="rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 font-semibold text-indigo-800 hover:bg-indigo-100">Download desktop app</a><button v-else type="button" disabled title="Set the desktop installer download URL to publish this download." class="cursor-not-allowed rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 font-medium text-slate-400">Desktop app · preparing</button></template><span>{{ userName }}</span><button @click="logout" class="rounded-lg border border-slate-300 px-3 py-2 font-medium text-slate-700 hover:bg-slate-50">Sign out</button></div>
      </div>
    </header>
    <ConnectionNotice />
    <main class="mx-auto max-w-7xl px-5 py-8">
      <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div><h1 class="text-3xl font-bold">{{ {upload:'Upload Excel',canva:'Canva Design',history:'Upload history'}[activePage] }}</h1><p class="mt-1 text-sm text-slate-500">{{ activePage==='canva' ? 'Analyze your workbook, map code columns, then create a reusable label layout.' : 'Each selected table gets its own history folder and label canvas; every data row gets a label.' }}</p></div>
        <label v-if="activePage==='history'" class="w-full sm:w-80">
          <span class="sr-only">Search history folders by name or upload date</span>
          <input v-model="query" type="search" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" placeholder="Search folder or date (e.g. Jan 1, 2000 or 1/1/00)…" />
        </label>
      </div>
      <div v-if="error" role="alert" class="mb-5 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">
        <b class="block">Upload needs a correction</b>
        <p class="mt-1">{{ errorSummary }}</p>
        <details v-if="errorLines.length > 1" class="mt-2">
          <summary class="w-fit cursor-pointer font-medium text-red-900 underline underline-offset-2">Show {{ errorLines.length }} affected rows</summary>
          <ul class="mt-2 max-h-36 space-y-1 overflow-y-auto rounded-lg border border-red-200/80 bg-white/70 p-3 text-xs sm:text-sm">
            <li v-for="(line, index) in errorLines" :key="index">{{ line }}</li>
          </ul>
        </details>
        <p class="mt-2 text-red-700">No records were saved. Your selected file is still here; correct the workbook and upload it again.</p>
      </div>
      <div v-if="success" role="status" class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
        <div><b class="block">Upload complete and saved</b><span>{{ success.filename }} · {{ success.batchCount }} separate table canvas(es) · {{ success.count }} row labels · “{{ success.name }}”</span></div>
        <button @click="activePage='history'; openBatch(selectedBatch.id)" class="rounded-lg border border-emerald-300 bg-white px-3 py-2 font-semibold text-emerald-800">View in history</button>
      </div>

      <section v-if="activePage==='upload'" class="grid gap-5 lg:grid-cols-2">
        <article class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <h2 class="text-lg font-bold">Upload one Excel file</h2><p class="mb-5 mt-1 text-sm text-slate-500">One file per submission · .xlsx, .xlsm, .xls, or .csv · up to 4 MB.</p>
          <div class="flex min-h-[88px] items-center gap-4 rounded-xl border border-slate-200 bg-slate-50 p-4">
            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-blue-100 text-blue-700" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" class="h-6 w-6" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M7 3.75h6l5 5v11.5H7a2 2 0 0 1-2-2v-12.5a2 2 0 0 1 2-2Z"/><path stroke-linecap="round" stroke-linejoin="round" d="M13 3.75v5h5M8.5 14h7M8.5 17h7"/></svg>
            </div>
            <div class="min-w-0 flex-1">
              <strong class="block truncate text-sm">{{ file?.name ?? 'No file selected' }}</strong>
              <span class="mt-1 block text-xs text-slate-500">{{ file ? `${(file.size / 1024 / 1024).toFixed(2)} MB · 1 file` : 'Choose one Excel file · worksheets and table sections will be analyzed' }}</span>
            </div>
            <label class="shrink-0 cursor-pointer rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:border-blue-400 hover:text-blue-700 focus-within:ring-2 focus-within:ring-blue-500">
              {{ file ? 'Change file' : 'Browse files' }}
              <input ref="fileInput" class="sr-only" type="file" accept=".xlsx,.xlsm,.xls,.csv" @click="fileInput.value = ''" @change="onFileChange" />
            </label>
          </div>
          <button v-if="file && !analysis" :disabled="analyzing" @click="analyzeWorkbook" class="mt-4 rounded-lg border border-blue-300 bg-blue-50 px-4 py-2.5 font-semibold text-blue-800 disabled:opacity-50">{{ analyzing ? 'Analyzing workbook…' : 'Upload & analyze Excel' }}</button>
          <div class="mt-4 rounded-xl border border-indigo-100 bg-indigo-50/60 p-4">
            <label class="block text-sm font-semibold">Label design</label>
            <select v-model="selectedDesignId" class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-3 py-2" @change="selectSavedDesign"><option value="default" :disabled="analysis && !analysis.tables.some(table=>table.legacyFormat)">Default · Ogami standard (locked)</option><option v-for="design in savedDesigns" :key="design.id" :value="design.id" :disabled="analysis && !designMatchesWorkbook(design)">{{ design.name }}{{ analysis && !designMatchesWorkbook(design) ? ' · does not match this workbook' : ' · saved design' }}</option><option value="new">+ Create a new Canva design</option></select>
            <p v-if="analysis && selectedDesignId==='default'" class="mt-2 text-xs text-slate-600">Ogami standard format matched. This built-in design is read-only.</p>
            <p v-else-if="analysis && selectedSavedDesign" class="mt-2 text-xs text-emerald-700">{{ selectedSavedDesign.name }} matches the workbook’s column headers.</p>
            <p v-else-if="analysis && selectedDesignId==='new'" class="mt-2 text-xs text-amber-700">No saved design matches these headers. Create a matching design in Canva Design.</p>
          </div>
          <label class="mt-4 block text-sm font-medium">Workbook / folder name<input v-model="batchName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="Excel 1" /></label>
          <button v-if="analysis && selectedDesignId==='new' || (analysis && hasUnmatchedSelectedTables)" ref="uploadAction" :disabled="!file||!selectedTables.length||loading" @click="canvaFile=file; activePage='canva'" class="mt-4 flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-3 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
            Create matching label design
          </button>
          <button v-else-if="analysis && selectedTables.length" ref="uploadAction" :disabled="!file||!selectedTables.length||loading" @click="applyMatchingSavedDesigns();upload()" class="mt-4 flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-3 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
            <span v-if="loading" class="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
            {{ loading?'Uploading and generating labels…':'Upload and generate labels' }}
          </button>
          <p v-if="loading" role="status" class="mt-3 text-sm text-blue-700">Uploading and validating your file. Keep this page open; confirmation will appear once it has been saved.</p>
        </article>
        <article class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <h2 class="text-lg font-bold">Sample label</h2>
          <p v-if="previewSelection" class="mt-1 text-xs text-emerald-700">{{ previewSelection.design?.name ?? 'Ogami standard layout' }} · {{ previewSelection.table.sheetName }} · first detected row</p>
          <div v-if="samplePreviewLoading" role="status" class="mt-4 grid aspect-[760/535] place-items-center rounded-xl border border-slate-200 bg-slate-50 text-sm text-slate-600"><span class="flex items-center gap-3"><span class="h-5 w-5 animate-spin rounded-full border-2 border-blue-200 border-t-blue-600" aria-hidden="true"></span>Preparing sample label…</span></div>
          <img v-else-if="samplePreviewUrl" :src="samplePreviewUrl" class="mt-4 block w-full rounded-lg border border-slate-200 bg-white" alt="Sample label rendered from the first detected workbook row" />
          <p v-else-if="samplePreviewError" role="alert" class="mt-4 rounded-lg bg-amber-50 p-4 text-sm text-amber-800">{{ samplePreviewError }}</p>
          <p v-else class="mt-4 rounded-lg bg-slate-50 p-4 text-sm text-slate-600">Choose a workbook and analyze it in Canva Design. A label sample appears here only when a saved design matches its columns or it matches the Ogami layout.</p>
          <button type="button" @click="canvaFile=file; activePage='canva'" class="mt-4 rounded-lg border border-indigo-200 px-4 py-2 text-sm font-semibold text-indigo-800">+ Create Canva design</button>
        </article>
      </section>

      <section v-if="activePage==='canva'" class="mx-auto max-w-4xl space-y-5">
        <article class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <h2 class="text-lg font-bold">Create a reusable label design</h2>
          <label class="mt-4 block text-sm font-medium">Design name<input v-model="designName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="e.g. Ogami Access Label" /></label>
          <div class="mt-4 flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4"><input ref="canvaFileInput" type="file" accept=".xlsx,.xlsm,.xls,.csv" class="block max-w-full text-sm" @change="canvaFile=$event.target.files?.[0]??null; analysis=null; selectedTableIds=[]; codeTypes={}"/><span class="text-xs text-slate-500">{{ canvaFile?.name ?? 'Excel file is optional' }}</span><button @click="analyzeCanvaWorkbook" :disabled="!canvaFile||analyzing" class="rounded-lg border border-slate-300 bg-white px-4 py-2 font-semibold text-slate-700 disabled:opacity-50">{{ analyzing?'Analyzing…':'Analyze workbook' }}</button></div>
          <p class="mt-3 text-sm text-slate-500">Excel is optional. Create the design to open Canva directly, then drag Text, Barcode, or QR Code elements onto the canvas and assign an Excel column in Design elements.</p>
          <button @click="startCanvaDesign" :disabled="analyzing||!designName.trim()" class="mt-4 rounded-lg bg-blue-600 px-5 py-3 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">{{ analyzing ? 'Preparing design…' : 'Create Design' }}</button>
          <div v-if="analysis" class="mt-5 space-y-3">
            <h3 class="font-semibold">{{ analysis.tables.length }} detected table(s) · choose which one this design uses</h3>
            <article v-for="table in analysis.tables" :key="table.id" class="rounded-xl border p-4" :class="selectedTableIds.includes(table.id)?'border-blue-400 bg-blue-50/40':'border-slate-200'"><label class="flex items-start gap-3"><input v-model="selectedTableIds" type="checkbox" :value="table.id" class="mt-1"><span><b>{{ table.sheetName }} · {{ table.tableName }}</b><small class="mt-1 block text-slate-500">Excel columns available on Canva: {{ table.headers.join(' · ') }}</small></span></label><details class="ml-7 mt-2"><summary class="cursor-pointer text-xs text-blue-700">Preview sample data</summary><div class="mt-2 overflow-x-auto"><table class="min-w-full text-left text-xs"><thead><tr><th v-for="(header,index) in table.headers" :key="index" class="border border-slate-200 px-2 py-1">{{ header }}</th></tr></thead><tbody><tr v-for="(row,index) in table.sample" :key="index"><td v-for="(value,column) in row" :key="column" class="max-w-36 truncate border border-slate-200 px-2 py-1">{{ value }}</td></tr></tbody></table></div></details></article>
            <p class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Field names are the Excel headers exactly as detected. A saved design appears in Upload only when the incoming table has the same set of headers. Each table gets a separate canvas.</p>
          </div>
          <div v-if="analysis" class="mt-6 rounded-xl border border-slate-200 bg-slate-50 p-4">
            <h3 class="font-bold">Expected label sample</h3>
            <p v-if="previewSelection" class="mt-1 text-xs text-emerald-700">{{ previewSelection.design?.name ?? 'Ogami standard layout' }} · {{ previewSelection.table.sheetName }} · first detected row</p>
            <div v-if="samplePreviewLoading" role="status" class="mt-3 grid aspect-[760/535] place-items-center rounded-lg bg-white text-sm text-slate-600"><span class="flex items-center gap-3"><span class="h-5 w-5 animate-spin rounded-full border-2 border-blue-200 border-t-blue-600" aria-hidden="true"></span>Preparing label sample…</span></div>
            <img v-else-if="samplePreviewUrl" :src="samplePreviewUrl" class="mt-3 block w-full rounded-lg border border-slate-200 bg-white" alt="Expected label rendered from the first detected workbook row" />
            <p v-else-if="samplePreviewError" role="alert" class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{{ samplePreviewError }}</p>
            <p v-else class="mt-3 rounded-lg bg-white p-3 text-sm text-slate-600">No saved label matches these exact headers yet. Create a design to preview this workbook.</p>
            <button v-if="previewSelection" @click="activePage='upload'" class="mt-3 rounded-lg bg-blue-600 px-4 py-2.5 font-semibold text-white">Continue with this design</button>
          </div>
        </article>
        <article class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"><h2 class="font-bold">Saved designs</h2><ul class="mt-3 space-y-2"><li class="flex items-center justify-between rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm"><span><b>Default · Ogami standard</b><small class="mt-1 block text-slate-500">Built-in original label layout · available for matching Ogami workbooks</small></span><span class="rounded-full bg-slate-200 px-2 py-1 text-xs font-semibold text-slate-600">Locked</span></li><li v-for="design in savedDesigns" :key="design.id" class="flex items-center justify-between rounded-lg bg-slate-50 p-3 text-sm"><span><b>{{ design.name }}</b><small class="mt-1 block text-slate-500">{{ design.headers.length ? design.headers.join(' · ') : 'Static design · no Excel columns' }}</small></span><button @click="request(`/api/designs/${design.id}`,{method:'DELETE'}).then(()=>savedDesigns=savedDesigns.filter(item=>item.id!==design.id)).catch(e=>notify('error','Could not delete design',e.message))" class="text-red-700">Delete</button></li></ul><p class="mt-3 text-xs text-slate-500">Your designs are saved to your account and available across your signed-in devices. Designs made without Excel columns are static and will not auto-match uploaded workbooks. The built-in Default design is read-only.</p></article>
      </section>

      <section v-if="activePage==='history'" class="space-y-4">
        <div v-if="!deleteEnabled && !desktopMode" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Sign in again to manage your workbook history.</div>
        <div v-if="historyMessage" role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{{ historyMessage }}</div>
        <div v-if="historyError" role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ historyError }}</div>
        <div class="grid gap-5 lg:grid-cols-[minmax(0,430px)_minmax(0,1fr)]">
        <article class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
          <div v-if="historyLoading" role="status" aria-live="polite" class="space-y-3 p-3"><div class="flex items-center gap-3 rounded-lg bg-blue-50 p-4 text-sm font-medium text-blue-800"><span class="h-5 w-5 animate-spin rounded-full border-2 border-blue-200 border-t-blue-700" aria-hidden="true"></span>Loading your folders…</div><div v-for="item in 3" :key="item" class="animate-pulse rounded-xl border border-slate-200 p-4"><div class="h-4 w-2/3 rounded bg-slate-200"></div><div class="mt-3 h-3 w-1/2 rounded bg-slate-100"></div></div></div>
          <div v-else-if="!visibleBatches.length" class="p-8 text-center text-sm text-slate-500">No matching uploads yet.</div>
          <div v-for="batch in visibleBatches" :key="batch.id" class="mb-3 overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
            <div class="p-3">
              <div class="flex min-w-0 items-start gap-3">
                <span class="mt-0.5 shrink-0 text-lg" aria-hidden="true">📁</span>
                <button @click="toggleBatch(batch.id)" :aria-expanded="selectedBatch?.id===batch.id" class="min-w-0 flex-1 rounded-lg py-1 text-left hover:text-blue-800">
                  <b class="block whitespace-normal break-words text-sm leading-5 text-slate-900">{{ batch.name }}</b>
                  <small class="mt-1 block whitespace-normal break-words text-slate-600">{{ batch.row_count }} rows · {{ batch.original_filename }}</small>
                  <small class="mt-1 block whitespace-normal break-words text-xs font-medium text-slate-700">Uploaded {{ formatBatchDate(batch.created_at) }}</small>
                </button>
                <button @click="toggleBatch(batch.id)" :aria-expanded="selectedBatch?.id===batch.id" :aria-label="selectedBatch?.id===batch.id?'Collapse folder':'Open folder'" class="grid h-9 w-9 shrink-0 place-items-center rounded-full border border-slate-200 bg-white text-lg text-slate-600 hover:bg-blue-50">{{ selectedBatch?.id===batch.id?'⌄':'›' }}</button>
              </div>
              <div class="mt-3 flex flex-wrap items-center justify-end gap-2 border-t border-slate-200/80 pt-2">
                <button @click="downloadBatchPdf(batch)" :disabled="pdfDownloading||deletingId!==null||loadingBatchId===batch.id" class="rounded-lg border border-indigo-200 bg-white px-3 py-2 text-xs font-semibold text-indigo-800 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-50" :title="`Download all ${batch.row_count} labels in this folder as a two-per-page PDF`">Download PDF</button>
                <button @click="deleteBatch(batch)" :disabled="!deleteEnabled||deletingId!==null||pdfDownloading" class="rounded-lg px-3 py-2 text-sm font-medium text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-40" :title="deleteEnabled ? 'Delete this workbook folder and all its labels' : 'Sign in again to delete your data'">Delete folder</button>
              </div>
            </div>
            <div v-if="selectedBatch?.id===batch.id" class="max-h-[60vh] overflow-auto p-2">
              <div v-if="loadingBatchId===batch.id" role="status" class="flex items-center justify-center gap-2 rounded-lg bg-blue-50 px-4 py-6 text-sm text-blue-800"><span class="h-4 w-4 animate-spin rounded-full border-2 border-blue-200 border-t-blue-700" aria-hidden="true"></span>Loading rows…</div>
              <div v-else v-for="record in records" :key="record.id" class="flex items-center gap-1 border-b border-slate-100 hover:bg-blue-50" :class="selectedRecord?.id===record.id?'bg-blue-50':''">
                <button @click="selectRecord(record)" class="flex min-w-0 flex-1 items-center justify-between px-3 py-3 text-left"><span class="min-w-0"><b>Row {{ record.row_number }}</b><small class="mt-1 block truncate text-slate-500">{{ record.serial_no }} · {{ record.part_number }}</small></span><span class="text-xs text-blue-600">Open label ›</span></button>
                <button @click="deleteRecord(record)" :disabled="!deleteEnabled||deletingId!==null" class="inline-flex shrink-0 items-center gap-2 rounded-lg px-2 py-2 text-xs font-medium text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-40" :title="deleteEnabled ? 'Delete this label record' : 'Sign in again to delete your data'"><span v-if="deletingId===`record-${record.id}`" class="h-3 w-3 animate-spin rounded-full border-2 border-red-200 border-t-red-700" aria-hidden="true"></span>{{ deletingId===`record-${record.id}` ? 'Deleting…' : 'Delete' }}</button>
              </div>
            </div>
          </div>
        </article>
        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
          <template v-if="selectedRecord">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3"><span class="text-sm text-slate-500">{{ selectedBatch?.name }} / Row {{ selectedRecord.row_number }} · {{ recordIndex+1}} of {{ records.length }}</span><div class="flex flex-wrap gap-2"><button @click="moveRecord(-1)" :disabled="recordIndex<=0||downloading||pdfDownloading||loadingRecordId!==null" class="rounded-lg bg-slate-100 px-3 py-2 disabled:opacity-40">‹ Previous</button><button @click="moveRecord(1)" :disabled="recordIndex>=records.length-1||downloading||pdfDownloading||loadingRecordId!==null" class="rounded-lg bg-slate-100 px-3 py-2 disabled:opacity-40">Next ›</button><button @click="openEditor" :disabled="!selectedBatch?.label_template?.elements?.length||pdfDownloading||loadingRecordId!==null" :title="selectedBatch?.label_template?.elements?.length ? 'Edit this saved design' : 'The built-in Default design is locked'" class="rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 font-medium text-indigo-800 hover:bg-indigo-100 disabled:cursor-not-allowed disabled:opacity-50">{{ selectedBatch?.label_template?.elements?.length ? 'Edit design' : 'Default design · locked' }}</button><button @click="printLabel" :disabled="pdfDownloading" class="rounded-lg border border-slate-300 bg-white px-3 py-2 font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50">Print label</button><button @click="downloadLabel(selectedRecord)" :disabled="downloading||pdfDownloading||labelImageLoading||labelImageFailed" class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-3 py-2 text-white disabled:opacity-50"><span v-if="downloading" class="h-4 w-4 animate-spin rounded-full border-2 border-blue-200 border-t-white" aria-hidden="true"></span>{{ downloading ? 'Preparing PNG…' : 'Download PNG' }}</button></div></div>
            <p class="mb-2 text-xs text-slate-500">Label preview · Row {{ selectedRecord.row_number }} · Serial no. {{ selectedRecord.serial_no }}</p>
            <div class="relative mx-auto min-h-[180px] w-full max-w-[900px]" aria-live="polite">
              <div v-if="labelImageLoading" class="absolute inset-0 z-10 grid min-h-[180px] place-items-center rounded-lg border border-slate-200 bg-white/90 text-sm text-slate-600"><span class="flex items-center gap-3"><span class="h-5 w-5 animate-spin rounded-full border-2 border-blue-200 border-t-blue-600" aria-hidden="true"></span>Loading label image…</span></div>
              <div v-else-if="labelImageFailed" class="grid min-h-[180px] place-items-center rounded-lg border border-red-200 bg-red-50 px-4 text-center text-sm text-red-700">Could not load this label image. Reopen the row or refresh History.</div>
              <img ref="labelImage" :key="selectedRecord.id" :src="labelUrl(selectedRecord)" @load="onLabelImageLoad" @error="onLabelImageError" class="mx-auto block w-full max-w-[900px] transition-opacity" :class="labelImageLoading||labelImageFailed ? 'opacity-0' : 'opacity-100'" alt="Accurately encoded Ogami product label" />
            </div>
            <div class="print-label" aria-hidden="true"><img :src="labelUrl(selectedRecord)" alt="" /></div>
            <p v-if="downloadError" role="alert" class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ downloadError }}</p>
            <div class="mt-4 grid gap-2 rounded-lg bg-slate-50 p-4 text-xs sm:grid-cols-2"><div>QR CODE: <code>{{ selectedRecord.qr_code }}</code></div><div>SERIAL CODE: <code>{{ selectedRecord.serial_code }}</code></div><div>QUANTITY CODE: <code>{{ selectedRecord.quantity_code }}</code></div><div>PART NUMBER CODE: <code>{{ selectedRecord.part_number_code }}</code></div><div>SUPPLIER CODE: <code>{{ selectedRecord.supplier_code }}</code></div></div>
          </template>
          <div v-else class="p-14 text-center text-slate-500">Select a row to view its label.</div>
        </article>
        </div>
      </section>
    </main>
    </template>
    <div v-if="pdfDownloading||deletingFolder" class="fixed inset-0 z-[60] grid place-items-center bg-slate-950/40 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-live="polite" aria-busy="true" :aria-label="pdfDownloading ? 'Preparing folder PDF' : 'Deleting workbook folder'">
      <section class="w-full max-w-md rounded-2xl bg-white p-7 text-center shadow-2xl ring-1 ring-slate-200">
        <div class="relative mx-auto mb-5 grid h-16 w-16 place-items-center"><span class="absolute inset-0 animate-ping rounded-full bg-blue-100 opacity-60" style="animation-duration: 2s"></span><span class="relative h-12 w-12 animate-spin rounded-full border-[5px] border-blue-100 border-t-blue-600" aria-hidden="true"></span></div>
        <h2 class="text-xl font-bold text-slate-900">{{ pdfDownloading ? 'Preparing your PDF' : 'Deleting folder' }}</h2>
        <p class="mt-2 break-words text-sm text-slate-600">{{ pdfDownloading ? pdfBatchName : deletingFolderName }}</p>
        <template v-if="pdfDownloading">
          <p class="mt-4 text-sm font-medium text-blue-700">{{ pdfStage === 'Building PDF' ? 'Assembling the two-per-page PDF…' : `Loading label ${Math.min(pdfProgress.current + 1, pdfProgress.total || 1)} of ${pdfProgress.total || '…'}…` }}</p>
          <div class="mt-3 h-2 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full bg-blue-600 transition-[width] duration-300" :style="{ width: `${pdfProgressPercent}%` }"></div></div>
          <p class="mt-2 text-xs text-slate-500">{{ pdfProgressPercent }}% complete · Keep this page open.</p>
        </template>
        <p v-else class="mt-4 text-sm text-slate-600">Removing this workbook and its label records from your account…</p>
      </section>
    </div>
    <div v-if="editorOpen" class="fixed inset-0 z-40 flex flex-col bg-slate-100" role="dialog" aria-modal="true" aria-label="Label design editor">
      <header class="flex flex-wrap items-center gap-3 border-b border-slate-200 bg-white px-5 py-3"><div class="mr-auto"><b class="text-lg">{{ draftDesignMode ? (designTable ? `Design ${designTableIndex + 1} of ${designTables.length} · ${designTable.sheetName} / ${designTable.tableName}` : `Blank design · ${designName}`) : 'Label design editor' }}</b><p class="text-xs text-slate-500">{{ draftDesignMode ? 'Start with a blank canvas. Add and arrange the fields, barcodes, QR codes, and borders you want.' : 'Double-click static text on the canvas to edit it. Drag items to move or resize them.' }}</p></div><span v-if="templateMessage" class="text-sm text-emerald-700">{{ templateMessage }}</span><span v-if="templateError" class="text-sm text-red-700">{{ templateError }}</span><button @click="saveTemplate" :disabled="templateSaving" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{{ templateSaving ? 'Saving…' : (draftDesignMode ? (designTableIndex + 1 < designTables.length ? 'Save design & next table' : 'Save design') : 'Save design') }}</button><button @click="editorOpen=false; draftDesignMode=false" class="rounded-lg border border-slate-300 px-4 py-2">{{ draftDesignMode ? 'Cancel' : 'Close' }}</button></header>
      <div class="grid min-h-0 flex-1 lg:grid-cols-[270px_minmax(0,1fr)_300px]">
        <aside class="overflow-auto border-r border-slate-200 bg-white p-4">
          <h3 class="mb-2 font-bold">Elements</h3>
          <p class="mb-4 text-xs leading-5 text-slate-500">Drag an item onto the canvas, then choose its Excel column in Design elements.</p>
          <div class="space-y-2">
            <button v-for="tool in [{type:'text',label:'Text',icon:'T'}, {type:'barcode',label:'Barcode',icon:'▥'}, {type:'qr',label:'QR Code',icon:'▦'}]" :key="tool.type" draggable="true" @dragstart="startToolDrag($event,tool.type)" @click="addCanvasElement(tool.type)" class="flex w-full cursor-grab items-center gap-3 rounded-lg border border-slate-200 bg-white p-3 text-left font-semibold shadow-sm transition hover:border-blue-400 hover:bg-blue-50 active:cursor-grabbing"><span class="grid h-9 w-9 place-items-center rounded-md bg-blue-50 text-lg text-blue-700">{{ tool.icon }}</span>{{ tool.label }}<span class="ml-auto text-xs font-normal text-slate-400">Drag or click</span></button>
          </div>
          <button @click="addCanvasElement('box')" class="mt-4 w-full rounded-lg border border-dashed border-slate-300 p-2 text-sm font-semibold text-slate-700 hover:border-blue-400">+ Add page border</button>
        </aside>
        <section class="flex min-w-0 items-center justify-center overflow-auto p-5 lg:p-10" @dragover.prevent @dragenter.prevent="draggingOverCanvas=true" @dragleave="draggingOverCanvas=false" @drop="canvasDrop($event)">
          <div ref="canvasElement" class="relative aspect-[760/535] w-full max-w-[1100px] shrink-0 overflow-hidden bg-white shadow-xl ring-1" :class="draggingOverCanvas?'ring-4 ring-blue-500':'ring-slate-300'" @dragover.prevent @dragenter.prevent="draggingOverCanvas=true" @drop.prevent.stop="canvasDrop($event)">
            <div class="pointer-events-none absolute inset-0 border-2 border-dashed border-slate-300"></div>
            <div v-for="element in templateElements" :key="element.id" @pointerdown="beginCanvasInteraction($event,element,'move')" @dblclick="renameCanvasWidget($event,element)" class="absolute cursor-move select-none overflow-hidden text-slate-900" :class="element.type==='box'?'border-2 border-black bg-transparent':'border border-dashed border-blue-300/80 bg-white/30 px-1 hover:border-blue-600'" :style="{left:`${element.x/760*100}%`,top:`${element.y/535*100}%`,width:`${element.w/760*100}%`,height:`${element.h/535*100}%`,fontSize:`${element.fontSize||20}px`}">
              <span v-if="element.type==='box'" class="pointer-events-none block h-full w-full"></span>
              <span v-else-if="element.type==='qr'" class="flex h-full w-full items-center justify-center bg-white p-1"><img v-if="qrPreviews[element.id]" :src="qrPreviews[element.id]" class="pointer-events-none block h-full w-full object-contain" alt="Scannable QR code preview"><span v-else class="px-2 text-center text-xs text-slate-500">{{ elementValue(element) ? 'QR preview unavailable for this value' : 'No value in the preview row' }}</span></span>
              <span v-else-if="element.type==='barcode'" class="pointer-events-none grid h-full place-items-center bg-white text-3xl tracking-widest">▥ ▥ ▥</span>
              <span v-else-if="element.field" class="pointer-events-none block truncate" :style="{textAlign:element.align||'left'}">{{ elementValue(element) || `[${element.field}]` }}</span>
              <span v-else :data-text-widget="element.id" :contenteditable="editingTextId===element.id" @pointerdown="editingTextId===element.id && $event.stopPropagation()" @dblclick.stop="beginInlineTextEdit($event,element)" @input="updateInlineText($event,element)" @blur="finishInlineTextEdit" @keydown.enter.prevent="finishInlineTextEdit" class="block min-h-5 cursor-text whitespace-pre-wrap break-words outline-none" :style="{textAlign:element.align||'left'}">{{ element.label || 'Double-click to edit' }}</span>
              <button type="button" title="Drag to resize" aria-label="Resize design element" class="absolute bottom-0 right-0 h-4 w-4 touch-none cursor-nwse-resize border-l border-t border-blue-600 bg-white" @pointerdown.stop="beginCanvasInteraction($event,element,'resize')" @click.stop></button>
            </div>
          </div>
        </section>
        <aside class="overflow-auto border-l border-slate-200 bg-white p-4">
          <h3 class="font-bold">Design elements</h3>
          <p class="mt-1 text-xs text-slate-500">Drag an item to move it. Drag its bottom-right corner to resize it; no measurement guesswork needed.</p>
          <div class="mt-4 space-y-3">
            <div v-for="element in templateElements" :key="element.id" class="rounded-xl border border-slate-200 p-3">
              <div class="mb-2 flex items-center justify-between"><b class="text-sm">{{ element.name || (element.type==='text' ? 'Readable text' : element.type==='qr' ? 'Scannable QR code' : element.type==='box' ? 'Resizable border' : 'Barcode') }}</b><button @click="recordUndoSnapshot();templateElements=templateElements.filter(item=>item.id!==element.id)" class="text-xs text-red-600">Remove</button></div>
              <button @click="renameCanvasWidget($event,element)" class="mb-2 text-xs text-blue-700 underline">Rename this item</button>
              <small v-if="element.type==='qr'" class="mb-2 block text-xs text-slate-500">QR image encodes the value from the selected Excel column.</small>
              <small v-else-if="element.type==='text'&&element.field" class="mb-2 block text-xs text-slate-500">Prints the value as readable text.</small>
              <label v-if="element.type==='qr'||element.type==='barcode'||element.type==='text'" class="mb-2 block text-xs text-slate-600">{{ element.type==='text' ? 'Text field / Excel column (optional)' : 'Excel code column' }}<select v-model="element.field" @focus="recordUndoSnapshot" class="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-2 text-xs"><option value="">{{ element.type==='text' ? 'Static text' : 'Choose column…' }}</option><option v-for="[field,label] in availableFields" :key="field" :value="field">{{ label }}</option></select><small v-if="element.type==='text'&&!availableFields.length" class="mt-1 block text-slate-500">Upload and analyze an Excel file to choose a header such as MFG DAT.</small></label>
              <label v-if="element.type==='text'" class="mb-2 block text-xs text-slate-500">Text alignment<select v-model="element.align" @focus="recordUndoSnapshot" class="mt-1 w-full rounded border border-slate-300 px-2 py-1 text-xs"><option value="left">Left</option><option value="center">Center</option><option value="right">Right</option></select></label>
              <div class="grid grid-cols-2 gap-2"><label v-for="key in ['x','y','w','h']" :key="key" class="text-xs capitalize text-slate-500">{{ key }}<input v-model.number="element[key]" @focus="recordUndoSnapshot" type="number" min="0" :max="key==='w'?760-element.x:key==='h'?535-element.y:key==='x'?760-element.w:535-element.h" class="mt-1 w-full rounded border border-slate-300 px-2 py-1 text-sm"></label></div>
              <label v-if="element.type==='text'" class="mt-2 block text-xs text-slate-500">Font size<input v-model.number="element.fontSize" @focus="recordUndoSnapshot" type="number" min="8" max="64" class="mt-1 w-full rounded border border-slate-300 px-2 py-1 text-sm"></label>
            </div>
          </div>
          <p v-if="!templateElements.length" class="mt-4 text-sm text-slate-500">Your canvas is blank. Add an Excel field or a border to start.</p>
        </aside>
      </div>
    </div>
  </div>
</template>
