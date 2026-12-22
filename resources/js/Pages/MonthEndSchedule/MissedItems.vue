<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import { ArrowLeft, Loader2, PlusCircle, Search } from 'lucide-vue-next';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/composables/useToast';

// Add Missed Items: the office adds the items a store left blank to its posted month end count.
const props = defineProps({
    schedule: { type: Object, required: true },
    branch: { type: Object, required: true },
    problem: { type: String, default: null },
    postedOn: { type: String, default: null },
    postedBy: { type: String, default: null },
    countedLines: { type: Number, default: 0 },
    missingLines: { type: Array, default: () => [] },
    added: { type: Array, default: () => [] },
});

const confirm = useConfirm();
const { toast } = useToast();
const page = usePage();

// What is typed per template line, kept by template id so the search does not lose it.
const entries = reactive(Object.fromEntries(props.missingLines.map((line) => [line.id, { bulk_qty: '', loose_qty: '' }])));
const search = ref('');

const visibleLines = computed(() => {
    const term = search.value.trim().toLowerCase();
    if (!term) return props.missingLines;
    return props.missingLines.filter((line) =>
        [line.item_code, line.item_name, line.category, line.area].some((v) => String(v ?? '').toLowerCase().includes(term)));
});

const typed = (value) => value !== '' && value !== null && value !== undefined;
const chosenLines = computed(() => props.missingLines
    .filter((line) => typed(entries[line.id].bulk_qty) || typed(entries[line.id].loose_qty)));

const totalOf = (line) => {
    const bulk = parseFloat(entries[line.id].bulk_qty) || 0;
    const loose = parseFloat(entries[line.id].loose_qty) || 0;
    const config = parseFloat(line.config) || 0;
    return (config > 0 ? bulk + loose / config : bulk + loose).toFixed(4);
};

const form = useForm({ lines: [], reason: '' });
const errorList = computed(() => Object.values(form.errors));

const submit = () => {
    const count = chosenLines.value.length;
    if (!count || !form.reason.trim()) return;

    confirm.require({
        header: 'Add and Post Missed Items',
        message: `${count} ${count === 1 ? 'item' : 'items'} will be added to the ${props.schedule.label} count of ${props.branch.name} `
            + `and posted to its stock as of ${props.postedOn}, the day the count was posted. Once added, an item cannot be changed or taken back. Continue?`,
        icon: 'pi pi-exclamation-triangle',
        accept: () => {
            form.lines = chosenLines.value.map((line) => ({
                template_id: line.id,
                bulk_qty: typed(entries[line.id].bulk_qty) ? entries[line.id].bulk_qty : null,
                loose_qty: typed(entries[line.id].loose_qty) ? entries[line.id].loose_qty : null,
            }));
            form.post(route('month-end-count.missed-items.store', { schedule: props.schedule.id, branch: props.branch.id }), {
                preserveScroll: true,
                // The page is not re-created by the redirect back to itself, so the saved message is shown here.
                onSuccess: () => {
                    form.reset();
                    toast.add({ severity: 'success', summary: 'Items Added', detail: page.props.flash?.success || 'The missed items were added.', life: 5000 });
                },
                onError: () => toast.add({ severity: 'error', summary: 'Not Added', detail: errorList.value[0] || 'The items could not be added.', life: 6000 }),
            });
        },
    });
};

const goBack = () => router.get(route('month-end-schedules.index'));
const qty = (value) => (value === null || value === undefined || value === '' ? '' : Number(value).toFixed(4));
</script>

<template>
    <Head :title="`Add Missed Items - ${branch.name}`" />

    <Layout :heading="`Add Missed Items - ${branch.name}`">
        <div class="mb-4">
            <Button @click="goBack" variant="outline">
                <ArrowLeft class="h-4 w-4 mr-2" /> Back to Month End Count Schedules
            </Button>
        </div>

        <div class="mb-4 p-4 bg-white rounded-lg shadow-md grid gap-1 sm:grid-cols-2 text-sm">
            <p><strong>Store:</strong> {{ branch.name }}</p>
            <p><strong>Count:</strong> {{ schedule.label }}</p>
            <p><strong>MEC Scheduled Date:</strong> {{ schedule.calculated_date }}</p>
            <p v-if="postedOn"><strong>Posted:</strong> {{ postedOn }}<template v-if="postedBy"> by {{ postedBy }}</template></p>
            <p><strong>Items counted by the store:</strong> {{ countedLines }}</p>
        </div>

        <div v-if="problem" class="mb-4 p-4 border border-red-300 bg-red-50 rounded-md text-red-800" data-testid="missed-items-problem">
            {{ problem }}
        </div>

        <template v-else>
            <div class="mb-4 p-4 border border-indigo-200 bg-indigo-50 rounded-md text-sm text-indigo-900 space-y-1">
                <p>Listed are the count template items this count left out. An item the store already counted cannot be changed here.</p>
                <p>Enter what was counted for the forgotten items and give the reason. Each item is posted to the store's stock as of
                    <strong>{{ postedOn }}</strong>, the day the count was posted, the same way as the rest of the count, and it shows in
                    the count and its reports. Once added, it cannot be changed or taken back.</p>
            </div>

            <div v-if="errorList.length" class="mb-4 p-4 border border-red-300 bg-red-50 rounded-md text-red-800 text-sm" data-testid="missed-items-errors">
                <p v-for="(error, i) in errorList" :key="i">{{ error }}</p>
            </div>

            <div class="mb-3 relative max-w-md">
                <Search class="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" />
                <Input v-model="search" placeholder="Search item code, name, classification or area" class="pl-9" />
            </div>

            <TableContainer>
                <div class="overflow-y-auto max-h-[60vh]">
                    <Table>
                        <TableHead class="sticky top-0 z-10 bg-gray-100">
                            <TH>Item Code</TH>
                            <TH>Item Name</TH>
                            <TH>Classification</TH>
                            <TH>Area</TH>
                            <TH>Bulk UOM</TH>
                            <TH>Conversion</TH>
                            <TH>Loose UOM</TH>
                            <TH>Bulk Qty</TH>
                            <TH>Loose Qty</TH>
                            <TH>Total Qty</TH>
                        </TableHead>
                        <TableBody>
                            <tr v-if="!missingLines.length">
                                <td colspan="10" class="text-center py-4 text-gray-500">Every item on the count template is in this count. Nothing is missing.</td>
                            </tr>
                            <tr v-else-if="!visibleLines.length">
                                <td colspan="10" class="text-center py-4 text-gray-500">No item matches the search.</td>
                            </tr>
                            <tr v-for="line in visibleLines" :key="line.id" :data-testid="`missed-line-${line.item_code}`">
                                <TD>{{ line.item_code }}</TD>
                                <TD>{{ line.item_name }}</TD>
                                <TD>{{ line.category }}</TD>
                                <TD>{{ line.area }}</TD>
                                <TD>{{ line.uom }}</TD>
                                <TD>{{ line.config }}</TD>
                                <TD>{{ line.loose_uom }}</TD>
                                <TD>
                                    <Input v-model="entries[line.id].bulk_qty" type="number" min="0" step="any" class="w-24 text-right py-1" data-testid="missed-bulk-qty" />
                                </TD>
                                <TD>
                                    <Input v-model="entries[line.id].loose_qty" type="number" min="0" step="any" class="w-24 text-right py-1" data-testid="missed-loose-qty" />
                                </TD>
                                <TD class="text-right">{{ typed(entries[line.id].bulk_qty) || typed(entries[line.id].loose_qty) ? totalOf(line) : '' }}</TD>
                            </tr>
                        </TableBody>
                    </Table>
                </div>
            </TableContainer>

            <div v-if="missingLines.length" class="mt-4 p-4 bg-white rounded-lg shadow-md space-y-3">
                <div>
                    <label for="missed_reason" class="block text-sm font-medium text-gray-700 mb-1">Reason the items were left out of the count</label>
                    <Textarea id="missed_reason" v-model="form.reason" rows="2" maxlength="1000" class="w-full" data-testid="missed-reason" />
                </div>
                <div class="flex items-center justify-between gap-3">
                    <span class="text-sm text-gray-600">{{ chosenLines.length }} {{ chosenLines.length === 1 ? 'item' : 'items' }} entered</span>
                    <Button :disabled="!chosenLines.length || !form.reason.trim() || form.processing" @click="submit"
                            class="bg-green-600 hover:bg-green-700 text-white whitespace-nowrap inline-flex items-center" data-testid="missed-submit">
                        <Loader2 v-if="form.processing" class="h-4 w-4 mr-2 animate-spin" />
                        <PlusCircle v-else class="h-4 w-4 mr-2" />
                        Add and Post
                    </Button>
                </div>
            </div>
        </template>

        <div v-if="added.length" class="mt-6">
            <h3 class="text-base font-semibold mb-2">Added after posting</h3>
            <TableContainer>
                <Table>
                    <TableHead class="bg-gray-100">
                        <TH>Item Code</TH>
                        <TH>Item Name</TH>
                        <TH>Bulk Qty</TH>
                        <TH>Loose Qty</TH>
                        <TH>Total Qty</TH>
                        <TH>Added By</TH>
                        <TH>Added On</TH>
                        <TH>Reason</TH>
                    </TableHead>
                    <TableBody>
                        <tr v-for="line in added" :key="line.id" data-testid="missed-added-row">
                            <TD>{{ line.item_code }}</TD>
                            <TD>{{ line.item_name }}</TD>
                            <TD class="text-right">{{ qty(line.bulk_qty) }} {{ line.uom }}</TD>
                            <TD class="text-right">{{ qty(line.loose_qty) }} {{ line.loose_uom }}</TD>
                            <TD class="text-right">{{ qty(line.total_qty) }} {{ line.uom }}</TD>
                            <TD>{{ line.added_by }}</TD>
                            <TD class="whitespace-nowrap">{{ line.added_at }}</TD>
                            <TD>{{ line.reason }}</TD>
                        </tr>
                    </TableBody>
                </Table>
            </TableContainer>
        </div>
    </Layout>
</template>
