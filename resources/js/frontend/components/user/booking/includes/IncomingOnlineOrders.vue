<script setup>
    import { onMounted, onUnmounted, ref } from 'vue';

    const props = defineProps({ baseUrl: String, csrf: String });
    const emit = defineEmits(['changed']);
    const orders = ref([]);
    const page = ref(1);
    const lastPage = ref(1);
    const selected = ref([]);
    const batches = ref([]);
    const batchPage = ref(1);
    const batchLastPage = ref(1);
    const batch = ref(null);
    const loading = ref(false);
    const error = ref('');
    let timer;
    let pollCount = 0;

    const request = async (path, options = {}) => {
        const response = await fetch(`${props.baseUrl}${path}`, {
            credentials: 'same-origin',
            ...options,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': props.csrf,
                ...options.headers
            }
        });
        if (!response.headers.get('content-type')?.includes('application/json')) {
            throw new Error(`Request failed (${response.status}).`);
        }
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || 'The request failed.');
        return data;
    };

    const loadOrders = async () => {
        const result = await request(`?page=${page.value}`);
        orders.value = result.data;
        lastPage.value = result.last_page;
    };

    const loadBatches = async () => {
        const result = await request(`/batches?page=${batchPage.value}`);
        batches.value = result.data;
        batchLastPage.value = result.last_page;
    };

    const refresh = async () => {
        try {
            await Promise.all([loadOrders(), loadBatches()]);
            emit('changed');
        } catch (e) {
            error.value = e.message;
        }
    };

    const changePage = async (nextPage) => {
        page.value = nextPage;
        try {
            await loadOrders();
        } catch (e) {
            error.value = e.message;
        }
    };

    const claim = async (id) => {
        error.value = '';
        try {
            await request(`/orders/${id}/claim`, { method: 'POST' });
            await refresh();
        } catch (e) {
            error.value = e.message;
        }
    };

    const showBatch = async (id, reset = true) => {
        if (reset) {
            clearTimeout(timer);
            pollCount = 0;
        }
        try {
            batch.value = await request(`/batches/${id}`);
            if (['queued', 'processing', 'label_queued', 'label_creating', 'label_pending'].includes(batch.value.status) && pollCount < 60) {
                pollCount++;
                timer = setTimeout(() => showBatch(id, false), 5000);
            } else {
                await refresh();
            }
        } catch (e) {
            error.value = e.message;
        }
    };

    const allocate = async () => {
        if (!selected.value.length || selected.value.length > 10) return;
        loading.value = true;
        error.value = '';
        try {
            const result = await request('/batches', {
                method: 'POST',
                body: JSON.stringify({ order_ids: selected.value })
            });
            selected.value = [];
            await refresh();
            await showBatch(result.id);
        } catch (e) {
            error.value = e.message;
        } finally {
            loading.value = false;
        }
    };

    const retryLabels = async () => {
        error.value = '';
        try {
            await request(`/batches/${batch.value.id}/labels`, { method: 'POST' });
            await showBatch(batch.value.id);
        } catch (e) {
            error.value = e.message;
        }
    };

    const recoverBatch = async () => {
        error.value = '';
        try {
            await request(`/batches/${batch.value.id}/recover`, { method: 'POST' });
            await showBatch(batch.value.id);
        } catch (e) {
            error.value = e.message;
        }
    };

    const changeBatchPage = async (nextPage) => {
        batchPage.value = nextPage;
        try {
            await loadBatches();
        } catch (e) {
            error.value = e.message;
        }
    };

    onMounted(refresh);
    onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <div class="container py-10 space-y-6">
        <p>Pending orders are paid and awaiting shipment. Pickup may begin immediately after allocation.</p>
        <p v-if="error" role="alert" class="text-red-700">{{ error }}</p>
        <div class="flex items-center gap-4">
            <button type="button" class="bg-primary-50 px-4 py-2 text-white disabled:opacity-50" :disabled="loading || !selected.length || selected.length > 10" @click="allocate">
                Allocate selected ({{ selected.length }}/10)
            </button>
            <button type="button" class="underline" @click="refresh">Refresh</button>
        </div>
        <p v-if="selected.length > 10" class="text-red-700">Select no more than 10 orders.</p>
        <div v-if="!orders.length">No incoming online orders.</div>
        <div v-for="order in orders" :key="order.id" class="border-b py-4">
            <div class="flex flex-wrap items-center gap-4">
                <input v-model="selected" type="checkbox" :value="order.id" :disabled="!order.eligible" :aria-label="`Select ${order.order_number}`">
                <strong>{{ order.order_number }}</strong>
                <span>{{ order.customer }}</span>
                <span>Status: {{ order.status }}</span>
                <span>PIC: {{ order.pic || 'Unassigned' }}</span>
                <span>Shipment: {{ order.shipment_status || 'Not available' }}</span>
                <button v-if="order.eligible && !order.pic_id" type="button" class="underline" @click="claim(order.id)">Process</button>
            </div>
            <ul class="pl-8">
                <li v-for="(item, index) in order.items" :key="index">{{ item.name }} × {{ item.quantity }}</li>
            </ul>
        </div>
        <div class="flex gap-4">
            <button type="button" :disabled="page <= 1" class="underline disabled:opacity-50" @click="changePage(page - 1)">Previous</button>
            <span>Page {{ page }} of {{ lastPage }}</span>
            <button type="button" :disabled="page >= lastPage" class="underline disabled:opacity-50" @click="changePage(page + 1)">Next</button>
        </div>
        <section>
            <h2 class="font-bold text-lg">Recent batches</h2>
            <button v-for="entry in batches" :key="entry.id" type="button" class="mr-4 underline" @click="showBatch(entry.id)">
                Batch {{ entry.id }} ({{ entry.status }})
            </button>
            <div class="flex gap-4">
                <button type="button" :disabled="batchPage <= 1" class="underline disabled:opacity-50" @click="changeBatchPage(batchPage - 1)">Previous batches</button>
                <span>Page {{ batchPage }} of {{ batchLastPage }}</span>
                <button type="button" :disabled="batchPage >= batchLastPage" class="underline disabled:opacity-50" @click="changeBatchPage(batchPage + 1)">Next batches</button>
            </div>
        </section>
        <section v-if="batch" class="border p-4 space-y-2" aria-live="polite">
            <h2 class="font-bold">Batch {{ batch.id }}: {{ batch.status }}</h2>
            <p v-if="batch.error" class="text-red-700">{{ batch.error }}</p>
            <ul>
                <li v-for="item in batch.items" :key="item.order_number">
                    {{ item.order_number }}: {{ item.status }} <span v-if="item.error" class="text-red-700">{{ item.error }}</span>
                </li>
            </ul>
            <div v-if="batch.label">
                <p>Labels: {{ batch.label.status }} ({{ batch.label.processed_count ?? 0 }}/{{ batch.label.order_count ?? 0 }})</p>
                <p v-if="batch.label.error" class="text-red-700">{{ batch.label.error }}</p>
                <a v-if="batch.label.print_url" :href="batch.label.print_url" target="_blank" rel="noopener noreferrer" class="underline">Open shipping labels for printing</a>
                <p v-else-if="batch.label.status === 'completed'" class="text-red-700">Label URL is unavailable or not trusted. Contact an administrator.</p>
            </div>
            <button v-if="batch.can_retry_labels" type="button" class="underline" @click="retryLabels">Generate or retry labels</button>
            <button v-if="batch.can_recover" type="button" class="underline" @click="recoverBatch">Recover stalled batch</button>
            <button type="button" class="ml-4 underline" @click="showBatch(batch.id)">Refresh batch</button>
            <p v-if="pollCount >= 60">Automatic updates paused. Refresh the batch to resume.</p>
        </section>
    </div>
</template>
