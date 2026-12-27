<script setup>
    import { onMounted, onUnmounted, ref } from 'vue';

    const props = defineProps({ baseUrl: String, csrf: String });
    const batches = ref([]);
    const batchPage = ref(1);
    const batchLastPage = ref(1);
    const batch = ref(null);
    const error = ref('');
    const pendingCount = ref(null);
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

    const loadBatches = async () => {
        const result = await request(`/batches?page=${batchPage.value}`);
        batches.value = result.data;
        batchLastPage.value = result.last_page;
    };

    const refresh = async () => {
        try {
            const [, count] = await Promise.all([loadBatches(), request('/count')]);
            pendingCount.value = count.count;
            window.Livewire?.dispatch('refresh-crew-orders');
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

    const onCreated = async (event) => {
        error.value = '';
        await refresh();
        await showBatch(event.detail.id);
    };
    const onError = (event) => { error.value = event.detail.message; };
    let countTimer;
    onMounted(() => {
        window.addEventListener('crew-batch-created', onCreated);
        window.addEventListener('crew-orders-changed', refresh);
        window.addEventListener('crew-orders-error', onError);
        refresh();
        countTimer = setInterval(async () => {
            try {
                pendingCount.value = (await request('/count')).count;
            } catch (e) {
                pendingCount.value = null;
                error.value = e.message;
            }
        }, 30000);
    });
    onUnmounted(() => {
        clearTimeout(timer);
        clearInterval(countTimer);
        window.removeEventListener('crew-batch-created', onCreated);
        window.removeEventListener('crew-orders-changed', refresh);
        window.removeEventListener('crew-orders-error', onError);
    });
</script>

<template>
    <div>
        <p>Pending online orders: <span class="badge bg-primary">{{ pendingCount ?? 'Unavailable' }}</span></p>
        <p v-if="error" role="alert" class="alert alert-danger">{{ error }}</p>
        <section class="card mb-4">
            <div class="card-header"><strong>Recent batches</strong></div>
            <div class="card-body">
            <button v-for="entry in batches" :key="entry.id" type="button" class="btn btn-link" @click="showBatch(entry.id)">
                Batch {{ entry.id }} ({{ entry.status }})
            </button>
            <div class="d-flex align-items-center gap-2">
                <button type="button" :disabled="batchPage <= 1" class="btn btn-outline-secondary btn-sm" @click="changeBatchPage(batchPage - 1)">Previous batches</button>
                <span>Page {{ batchPage }} of {{ batchLastPage }}</span>
                <button type="button" :disabled="batchPage >= batchLastPage" class="btn btn-outline-secondary btn-sm" @click="changeBatchPage(batchPage + 1)">Next batches</button>
            </div>
            </div>
        </section>
        <section v-if="batch" class="card mb-4" aria-live="polite">
            <div class="card-body">
            <h2 class="h5">Batch {{ batch.id }}: {{ batch.status }}</h2>
            <p v-if="batch.error" class="text-danger">{{ batch.error }}</p>
            <ul>
                <li v-for="item in batch.items" :key="item.order_number">
                    {{ item.order_number }}: {{ item.status }} <span v-if="item.error" class="text-danger">{{ item.error }}</span>
                </li>
            </ul>
            <div v-if="batch.label">
                <p>Labels: {{ batch.label.status }} ({{ batch.label.processed_count ?? 0 }}/{{ batch.label.order_count ?? 0 }})</p>
                <p v-if="batch.label.error" class="text-danger">{{ batch.label.error }}</p>
                <a v-if="batch.label.print_url" :href="batch.label.print_url" target="_blank" rel="noopener noreferrer">Open shipping labels for printing</a>
                <p v-else-if="batch.label.status === 'completed'" class="text-danger">Label URL is unavailable or not trusted. Contact an administrator.</p>
            </div>
            <button v-if="batch.can_retry_labels" type="button" class="btn btn-outline-primary me-2" @click="retryLabels">Generate or retry labels</button>
            <button v-if="batch.can_recover" type="button" class="btn btn-outline-warning me-2" @click="recoverBatch">Recover stalled batch</button>
            <button type="button" class="btn btn-outline-secondary" @click="showBatch(batch.id)">Refresh batch</button>
            <p v-if="pollCount >= 60">Automatic updates paused. Refresh the batch to resume.</p>
            </div>
        </section>
    </div>
</template>
