<script setup>
import { computed, ref, watch } from "vue";
import { router } from "@inertiajs/vue3";
import { debounce } from "lodash";
import { AlertTriangle, CheckCircle2 } from "lucide-vue-next";
import { useAuth } from "@/composables/useAuth";
import { formatReportCount, formatReportPercent } from "@/lib/reportNumbers";

const props = defineProps({
    // Orders per result, plus due, rate (null while no commit was due) and overdue_approval.
    summary: { type: Object, required: true },
    weeks: { type: Array, required: true },
    templates: { type: Array, required: true },
    stores: { type: Array, required: true },
    teams: { type: Array, required: true },
    orders: { type: Object, required: true },
    resultLabels: { type: Object, required: true },
    target: { type: Number, default: null },
    trackedFrom: { type: String, default: null },
    filters: { type: Object, required: true },
    storeOptions: { type: Array, required: true },
    templateOptions: { type: Array, required: true },
});

const { hasAccess } = useAuth();

// --- Filters ---
const dateFrom = ref(props.filters.date_from);
const dateTo = ref(props.filters.date_to);
const storeIds = ref([...props.filters.store_ids]);
const supplierIds = ref([...props.filters.supplier_ids]);
const result = ref(props.filters.result);

const query = computed(() => ({
    date_from: dateFrom.value,
    date_to: dateTo.value,
    ...(storeIds.value.length ? { store_ids: storeIds.value } : {}),
    ...(supplierIds.value.length ? { supplier_ids: supplierIds.value } : {}),
    ...(result.value ? { result: result.value } : {}),
}));

const applyFilters = debounce(() => {
    // A date being cleared or typed over is not a filter yet.
    if (!dateFrom.value || !dateTo.value) return;

    router.get(route("reports.commit-performance.index"), query.value, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}, 400);

watch(query, applyFilters);

const resetFilters = () => {
    storeIds.value = [];
    supplierIds.value = [];
    result.value = "";
};

const exportRoute = computed(() => route("reports.commit-performance.export", query.value));

const longDate = (date) =>
    new Date(`${date}T00:00:00`).toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" });

// --- Figures ---
const countedResults = ["on_time", "partly_auto", "fully_auto", "missed"];
const otherResults = ["waiting", "late_to_cs", "waiting_approval"];

const resultHelp = {
    on_time: "CS committed every item before the cutoff.",
    partly_auto: "CS committed some items. The system committed the rest after the cutoff.",
    fully_auto: "CS committed nothing before the cutoff. The system committed every item.",
    missed: "The cutoff passed and nothing auto-committed the order: Auto-Commit was off, or the store received it first.",
    waiting: "The cutoff has not passed yet.",
    late_to_cs: "The order was placed or approved too close to the cutoff, so it is not counted against CS.",
    waiting_approval: "Not approved yet, so CS cannot commit it and it is never auto-committed.",
};

const meetsTarget = computed(() =>
    props.target === null || props.summary.rate === null ? null : props.summary.rate >= props.target
);

const toggleResult = (key) => {
    result.value = result.value === key ? "" : key;
};

// --- Breakdown ---
const views = [
    { key: "weeks", label: "By Week", heading: "Week of Delivery" },
    { key: "templates", label: "By Ordering Template", heading: "Ordering Template" },
    { key: "stores", label: "By Store", heading: "Store" },
    { key: "teams", label: "By Team", heading: "Team" },
];
const activeView = ref("weeks");
const view = computed(() => views.find((option) => option.key === activeView.value));
const breakdown = computed(() => props[activeView.value]);

const resultBadge = (key) =>
    ({
        on_time: "bg-green-100 text-green-800",
        partly_auto: "bg-amber-100 text-amber-800",
        fully_auto: "bg-red-100 text-red-800",
        missed: "bg-red-100 text-red-800",
    })[key] ?? "bg-gray-100 text-gray-700";
</script>

<template>
    <Layout
        heading="Commit Performance"
        :hasExcelDownload="hasAccess('export commit performance report')"
        :exportRoute="exportRoute"
    >
        <div class="space-y-6">
            <!-- Filters -->
            <div class="rounded-lg border border-gray-200 bg-white p-5">
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <label for="date_from" class="mb-1 block text-sm font-medium text-gray-700">Delivery Date From</label>
                        <Input id="date_from" v-model="dateFrom" type="date" class="w-full" />
                    </div>
                    <div>
                        <label for="date_to" class="mb-1 block text-sm font-medium text-gray-700">Delivery Date To</label>
                        <Input id="date_to" v-model="dateTo" type="date" class="w-full" />
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700">Ordering Templates</label>
                        <MultiSelect
                            v-model="supplierIds"
                            filter
                            :options="templateOptions"
                            option-label="label"
                            option-value="value"
                            placeholder="All templates with a CS commit"
                            :max-selected-labels="2"
                            class="w-full"
                        />
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700">Stores</label>
                        <MultiSelect
                            v-model="storeIds"
                            filter
                            :options="storeOptions"
                            option-label="label"
                            option-value="value"
                            placeholder="All your assigned stores"
                            :max-selected-labels="2"
                            class="w-full"
                        />
                    </div>
                </div>
                <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-4">
                    <p class="text-sm text-gray-600">
                        Mass orders of the templates CS commits, by delivery date.
                        <template v-if="trackedFrom">Orders placed before {{ trackedFrom }} are not counted.</template>
                    </p>
                    <Button variant="outline" size="sm" @click="resetFilters">Reset Filters</Button>
                </div>
            </div>

            <!-- Commit Rate and results -->
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div class="rounded-lg border border-gray-200 bg-white p-5" data-testid="commit-rate">
                    <p class="text-sm font-medium text-gray-600">Commit Rate</p>
                    <p class="mt-1 text-4xl font-bold text-gray-900">
                        {{ summary.rate === null ? "N/A" : formatReportPercent(summary.rate) }}
                    </p>
                    <p class="mt-1 text-sm text-gray-600">
                        <template v-if="summary.due > 0">
                            CS committed {{ formatReportCount(summary.on_time) }} of {{ formatReportCount(summary.due) }}
                            {{ summary.due === 1 ? "order" : "orders" }} on time.
                        </template>
                        <template v-else>No commit was due in these dates.</template>
                    </p>
                    <p v-if="target !== null" class="mt-3 flex items-center gap-1.5 text-sm font-medium" :class="meetsTarget === false ? 'text-red-700' : 'text-gray-700'">
                        <CheckCircle2 v-if="meetsTarget === true" class="size-4 text-green-600" />
                        <AlertTriangle v-else-if="meetsTarget === false" class="size-4" />
                        Target {{ formatReportPercent(target) }}
                        <template v-if="meetsTarget !== null">({{ meetsTarget ? "met" : "not met" }})</template>
                    </p>
                    <p v-else class="mt-3 text-sm text-gray-500">
                        No target set. Set one in Ordering Template Approval, under Auto-Commit.
                    </p>
                </div>

                <div class="rounded-lg border border-gray-200 bg-white p-5 lg:col-span-2">
                    <p class="mb-3 text-sm text-gray-600">Choose a result to list only its orders below.</p>
                    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
                        <button
                            v-for="key in [...countedResults, ...otherResults]"
                            :key="key"
                            type="button"
                            :title="resultHelp[key]"
                            :aria-pressed="result === key"
                            :data-testid="`result-${key}`"
                            class="rounded-md border p-3 text-left transition-colors hover:bg-gray-50"
                            :class="result === key ? 'border-primary ring-1 ring-primary' : 'border-gray-200'"
                            @click="toggleResult(key)"
                        >
                            <span class="block text-xs font-medium text-gray-600">{{ resultLabels[key] }}</span>
                            <span class="block text-2xl font-bold text-gray-900">{{ formatReportCount(summary[key]) }}</span>
                            <span v-if="key === 'waiting_approval' && summary.overdue_approval > 0" class="block text-xs font-medium text-red-700">
                                {{ formatReportCount(summary.overdue_approval) }} past the cutoff
                            </span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- How it is counted -->
            <details class="rounded-lg border border-gray-200 bg-white p-5 text-sm text-gray-700">
                <summary class="cursor-pointer font-semibold text-gray-900">How the Commit Rate is counted</summary>
                <p class="mt-3">
                    Commit Rate = orders On Time, divided by all orders whose commit was due (On Time, Partly Auto-Committed, Fully
                    Auto-Committed and Not Committed on Time). The cutoff of each ordering template is set in Ordering Template Approval.
                </p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    <li v-for="key in [...countedResults, ...otherResults]" :key="key">
                        <strong>{{ resultLabels[key] }}:</strong> {{ resultHelp[key] }}
                    </li>
                </ul>
                <p class="mt-2">
                    By Team counts an order once for each team with items in it, by that team's own items, so its totals can be higher than
                    the number of orders. A CONTROL item is Control's whatever its category; the rest go to Finished Goods or Others by
                    category.
                </p>
            </details>

            <!-- Breakdown -->
            <div class="rounded-lg border border-gray-200 bg-white">
                <div class="flex flex-wrap gap-1 border-b border-gray-200 px-3 pt-2" role="tablist">
                    <button
                        v-for="option in views"
                        :key="option.key"
                        type="button"
                        role="tab"
                        :aria-selected="activeView === option.key"
                        class="border-b-2 px-4 py-2 text-sm font-medium"
                        :class="activeView === option.key ? 'border-primary text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-800'"
                        @click="activeView = option.key"
                    >
                        {{ option.label }}
                    </button>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm" data-testid="breakdown">
                        <thead class="bg-gray-50 text-gray-700">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold">{{ view.heading }}</th>
                                <th class="px-4 py-3 text-left font-semibold">Commit Rate</th>
                                <th class="px-4 py-3 text-right font-semibold">Commits Due</th>
                                <th v-for="key in [...countedResults, ...otherResults]" :key="key" class="px-4 py-3 text-right font-semibold">
                                    {{ resultLabels[key] }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in breakdown" :key="row.name" class="border-t border-gray-100">
                                <td class="whitespace-nowrap px-4 py-3 font-medium text-gray-900">{{ row.name }}</td>
                                <td class="px-4 py-3">
                                    <div v-if="row.rate !== null" class="flex items-center gap-3">
                                        <div class="relative h-2 w-28 shrink-0 rounded bg-blue-100" aria-hidden="true">
                                            <div class="h-2 rounded bg-blue-600" :style="{ width: `${row.rate}%` }"></div>
                                            <div
                                                v-if="target !== null"
                                                class="absolute -top-1 h-4 w-0.5 bg-gray-800"
                                                :style="{ left: `min(${target}%, calc(100% - 2px))` }"
                                                :title="`Target ${formatReportPercent(target)}`"
                                            ></div>
                                        </div>
                                        <span class="tabular-nums text-gray-900">{{ formatReportPercent(row.rate) }}</span>
                                    </div>
                                    <span v-else class="text-gray-400">N/A</span>
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ formatReportCount(row.due) }}</td>
                                <td v-for="key in [...countedResults, ...otherResults]" :key="key" class="px-4 py-3 text-right tabular-nums">
                                    {{ formatReportCount(row[key]) }}
                                </td>
                            </tr>
                            <tr v-if="breakdown.length === 0">
                                <td :colspan="3 + countedResults.length + otherResults.length" class="px-4 py-8 text-center text-gray-500">
                                    No orders to commit in these dates.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Orders -->
            <div class="rounded-lg border border-gray-200 bg-white">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 px-4 py-3">
                    <h2 class="font-semibold text-gray-900">
                        Orders{{ result ? `: ${resultLabels[result]}` : "" }}
                        <span class="font-normal text-gray-500">({{ longDate(filters.date_from) }} to {{ longDate(filters.date_to) }})</span>
                    </h2>
                    <Button v-if="result" variant="outline" size="sm" @click="result = ''">Show all results</Button>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm" data-testid="orders">
                        <thead class="bg-gray-50 text-gray-700">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold">Delivery Date</th>
                                <th class="px-4 py-3 text-left font-semibold">Order #</th>
                                <th class="px-4 py-3 text-left font-semibold">Store</th>
                                <th class="px-4 py-3 text-left font-semibold">Template</th>
                                <th class="px-4 py-3 text-left font-semibold">Result</th>
                                <th class="px-4 py-3 text-left font-semibold">Reached CS</th>
                                <th class="px-4 py-3 text-left font-semibold">Commit Cutoff</th>
                                <th class="px-4 py-3 text-left font-semibold">Last CS Commit</th>
                                <th class="px-4 py-3 text-right font-semibold">Items</th>
                                <th class="px-4 py-3 text-right font-semibold">Committed by CS</th>
                                <th class="px-4 py-3 text-right font-semibold">Auto-Committed</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="order in orders.data" :key="order.id" class="border-t border-gray-100 align-top">
                                <td class="whitespace-nowrap px-4 py-3">{{ order.delivery_date }}</td>
                                <td class="whitespace-nowrap px-4 py-3">
                                    <Link
                                        v-if="hasAccess('show mass orders')"
                                        :href="route('mass-orders.show', order.order_number)"
                                        class="text-blue-700 underline"
                                    >{{ order.order_number }}</Link>
                                    <template v-else>{{ order.order_number }}</template>
                                </td>
                                <td class="px-4 py-3">{{ order.store }}</td>
                                <td class="px-4 py-3" :title="order.template_name">{{ order.template }}</td>
                                <td class="px-4 py-3">
                                    <span class="inline-block whitespace-nowrap rounded px-2 py-0.5 text-xs font-semibold" :class="resultBadge(order.result)">
                                        {{ order.result_label }}
                                    </span>
                                    <span v-if="order.missed_by.length" class="mt-1 block text-xs text-gray-600">
                                        Not on time: {{ order.missed_by.join(", ") }}
                                    </span>
                                    <span v-if="order.overdue_approval" class="mt-1 block text-xs font-medium text-red-700">Past the cutoff</span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3">{{ order.reached_cs ?? "Not yet" }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ order.cutoff }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ order.last_cs_commit ?? "None" }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ order.lines }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ order.cs }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ order.auto }}</td>
                            </tr>
                            <tr v-if="orders.data.length === 0">
                                <td colspan="11" class="px-4 py-8 text-center text-gray-500">No orders to show.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-gray-200 px-4 py-3">
                    <Pagination :data="orders" />
                </div>
            </div>
        </div>
    </Layout>
</template>
