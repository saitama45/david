<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref, computed, nextTick } from 'vue';
import { Check, X, Pencil, Save, Ban, ArrowLeft, Upload, Loader2 } from 'lucide-vue-next';
import Dialog from "primevue/dialog";
import { useConfirm } from "primevue/useconfirm";
import { useToast } from "@/composables/useToast";

const props = defineProps({
    schedule: { type: Object, required: true },
    branch: { type: Object, required: true },
    countItems: { type: Array, required: true }, // Changed from Object to Array
    canEditItems: { type: Boolean, required: true },
    // The count is still 'uploaded' (not submitted) and the user may upload counts.
    canReupload: { type: Boolean, default: false },
    // Approvals the entity requires for a count. 0: submitting posts it to stock, with no approval.
    approvalLevels: { type: Number, default: 2 },
    // Before submitting: the count template items this count left blank (they keep their system stock).
    uncountedTemplateItems: { type: Array, default: () => [] },
});

const postsOnSubmit = computed(() => props.approvalLevels === 0);

const confirm = useConfirm();
const { toast } = useToast();

const editingCell = ref(null); // { itemId, field }
const editValue = ref('');
const editInput = ref(null);

// Custom directive to focus and select text on mount
const vFocusSelect = {
  mounted: (el) => {
    const input = el.querySelector('input');
    if (input) {
      input.focus();
      input.select();
    } else if (typeof el.focus === 'function') {
      el.focus();
      if (typeof el.select === 'function') {
        el.select();
      }
    }
  }
}

const getMonthName = (monthNumber) => {
    const date = new Date();
    date.setMonth(monthNumber - 1); // Month is 0-indexed
    return date.toLocaleString('en-US', { month: 'long' });
};

const isEditableStatus = (itemStatus) => {
    return itemStatus === 'uploaded' || itemStatus === 'upload';
};

const calculateTotalQty = (item) => {
    const bulk = parseFloat(item.bulk_qty) || 0;
    const loose = parseFloat(item.loose_qty) || 0;
    const config = parseFloat(item.config) || 1;
    if (config === 0) return bulk + loose;
    return (bulk + (loose / config)).toFixed(4);
};

const startEditing = (item, field) => {
    if (!props.canEditItems || !isEditableStatus(item.status)) {
        toast.add({ severity: 'warn', summary: 'Editing Disabled', detail: 'You do not have permission or the item status prevents editing.', life: 3000 });
        return;
    }
    if (field === 'total_qty') return;

    if (field === 'config' && item.packaging_config) {
        toast.add({ severity: 'warn', summary: 'Editing Disabled', detail: 'Config cannot be edited when Packaging Config has a value.', life: 4000 });
        return;
    }

    editingCell.value = { itemId: item.id, field };
    editValue.value = item[field];

    nextTick(() => {
        if (editInput.value) {
            editInput.value.select();
        }
    });
};

const cancelEditing = () => {
    editingCell.value = null;
    editValue.value = '';
};

const saveItemEdit = (item) => {
    if (!editingCell.value) return;

    const { field } = editingCell.value;
    let newValue = editValue.value;

    if (['bulk_qty', 'loose_qty', 'config'].includes(field)) {
        newValue = parseFloat(newValue);
        if (isNaN(newValue) || (field === 'config' && newValue <= 0) || (field !== 'config' && newValue < 0)) {
            const message = field === 'config' ? 'Config must be a positive number.' : `${field} must be a non-negative number.`;
            toast.add({ severity: 'error', summary: 'Invalid Input', detail: message, life: 3000 });
            return;
        }
    }

    router.put(route('month-end-count.update-review-item', item.id), {
        [field]: newValue,
    }, {
        preserveScroll: true,
        onSuccess: () => {
            toast.add({ severity: 'success', summary: 'Success', detail: 'Item updated successfully.', life: 3000 });
            cancelEditing();
        },
        onError: (errors) => {
            const errorMsg = Object.values(errors)[0] || 'An unknown error occurred.';
            toast.add({ severity: 'error', summary: 'Update Failed', detail: errorMsg, life: 5000 });
        }
    });
};

const uncountedCount = computed(() => props.uncountedTemplateItems.length);

const submitForApproval = () => {
    const blank = uncountedCount.value
        ? `${uncountedCount.value} ${uncountedCount.value === 1 ? 'item' : 'items'} on the count template ${uncountedCount.value === 1 ? 'was' : 'were'} left blank and will not be counted (see the list above the table). `
        : '';
    confirm.require({
        message: blank + (postsOnSubmit.value
            ? 'Month end count needs no approval here. Submitting posts this count at once: the stock of the store is set to what was counted and the dates of the period close. It can no longer be changed, and only the office can add a forgotten item after it. Submit it?'
            : 'Are you sure you want to submit this count for Level 1 approval? You will no longer be able to edit it.'),
        header: postsOnSubmit.value ? 'Submit and Post Count' : 'Confirm Submission',
        icon: 'pi pi-exclamation-triangle',
        rejectClass: 'p-button-danger',
        accept: () => {
            router.post(route('month-end-count.submit-for-approval', { schedule: props.schedule.id, branch: props.branch.id }), {}, {
                onSuccess: () => {
                    toast.add({ severity: 'success', summary: 'Success', detail: postsOnSubmit.value ? 'Count submitted and posted. Inventory updated.' : 'Count submitted for Level 1 approval.', life: 3000 });
                },
                onError: (errors) => {
                    const errorMsg = Object.values(errors)[0] || 'An unknown error occurred.';
                    toast.add({ severity: 'error', summary: 'Submission Failed', detail: errorMsg, life: 5000 });
                }
            });
        },
    });
};

const goBack = () => {
    router.get(route('month-end-count.index'));
};

const hasPendingItems = computed(() => {
    return props.countItems.some(item => item.status === 'uploaded');
});

const branchStatus = computed(() => {
    return props.countItems.length > 0 ? props.countItems[0].status : props.schedule.status;
});

// Nothing counted at all: the sheet was uploaded before it was filled in. The server
// refuses to submit it, so say so before the store tries.
const hasNoQuantities = computed(() => hasPendingItems.value && props.countItems.every(
    item => !(parseFloat(item.bulk_qty) || 0) && !(parseFloat(item.loose_qty) || 0)
));

// Re-upload: the new file replaces every line of this count (lines missing from it are removed).
const showReuploadDialog = ref(false);
const reuploadForm = useForm({
    schedule_id: props.schedule.id,
    branch_id: props.branch.id,
    replace: 1,
    file: null,
});

const openReupload = () => {
    reuploadForm.reset('file');
    reuploadForm.clearErrors();
    showReuploadDialog.value = true;
};

const submitReupload = () => {
    if (!reuploadForm.file) return;

    reuploadForm.post(route('month-end-count.upload'), {
        onSuccess: () => {
            showReuploadDialog.value = false;
            reuploadForm.reset('file');
            toast.add({ severity: 'success', summary: 'Count Replaced', detail: 'The count was replaced with the new file. Please review and submit for approval.', life: 4000 });
        },
        onError: (errors) => {
            const errorMsg = errors.error || errors.file || Object.values(errors)[0] || 'Re-upload failed. Please try again.';
            toast.add({ severity: 'error', summary: 'Re-upload Failed', detail: errorMsg, life: 6000 });
        },
    });
};

</script>

<template>
    <Head :title="`Month End Count Review - ${branch.name}`" />

    <Layout :heading="`Month End Count Review - ${branch.name}`">
        <div class="mb-6 p-4 bg-white rounded-lg shadow-md">
            <h3 class="text-lg font-semibold mb-2">Schedule Details</h3>
            <p><strong>Year:</strong> {{ schedule.year }}</p>
            <p><strong>Month:</strong> {{ getMonthName(schedule.month) }}</p>
            <p><strong>MEC Schedule Date:</strong> {{ schedule.calculated_date }}</p>
            <p><strong>Branch:</strong> {{ branch.name }}</p>
            <p><strong>Current Status:</strong> 
                <Badge class="capitalize" :class="{
                    'bg-yellow-500 text-white': branchStatus === 'pending' || branchStatus === 'uploaded',
                    'bg-blue-500 text-white': branchStatus === 'level1_approved',
                    'bg-green-500 text-white': branchStatus === 'level2_approved',
                    'bg-red-500 text-white': branchStatus === 'rejected' || branchStatus === 'expired',
                    'bg-purple-500 text-white': branchStatus === 'pending_level1_approval',
                }">{{ branchStatus.replace('_', ' ') }}</Badge>
            </p>
        </div>

        <div class="flex justify-between items-center mb-4">
            <Button @click="goBack" variant="outline">
                <ArrowLeft class="h-4 w-4 mr-2" /> Back
            </Button>
            <div class="flex items-center gap-2">
                <Button v-if="canReupload" @click="openReupload" variant="outline" data-testid="mec-reupload-button">
                    <Upload class="h-4 w-4 mr-2" /> Re-upload Count
                </Button>
                <Button v-if="hasPendingItems" @click="submitForApproval" variant="success" class="bg-green-600 hover:bg-green-700 text-white">
                    <Check class="h-4 w-4 mr-2" /> {{ postsOnSubmit ? 'Submit Count' : 'Submit for Level 1 Approval' }}
                </Button>
            </div>
        </div>

        <div v-if="hasNoQuantities" class="mb-4 p-4 border border-red-300 bg-red-50 rounded-md text-red-800" data-testid="mec-no-quantities">
            <p class="font-semibold">This count has no quantities.</p>
            <p class="text-sm mt-1">
                Every Bulk Qty and Loose Qty is 0, so it cannot be submitted.
                <template v-if="canReupload">Use Re-upload Count to replace it with the filled-in count sheet.</template>
            </p>
        </div>

        <div v-if="hasPendingItems && uncountedCount" class="mb-4 p-4 border border-amber-300 bg-amber-50 rounded-md text-amber-900" data-testid="mec-uncounted-items">
            <p class="font-semibold">
                {{ uncountedCount }} {{ uncountedCount === 1 ? 'item' : 'items' }} on the count template {{ uncountedCount === 1 ? 'has' : 'have' }} no count.
            </p>
            <p class="text-sm mt-1">
                A line left blank is not part of the count, and its stock stays as the system has it. If an item was forgotten,
                <template v-if="canReupload">use Re-upload Count with the completed sheet</template><template v-else>add it to the sheet and upload it again</template>
                before submitting.
            </p>
            <details class="mt-2 text-sm">
                <summary class="cursor-pointer font-medium">Show the items</summary>
                <ul class="mt-2 max-h-48 overflow-y-auto list-disc pl-5">
                    <li v-for="item in uncountedTemplateItems" :key="`${item.item_code}-${item.uom}`">
                        {{ item.item_code }} - {{ item.item_name }} ({{ item.uom }})
                    </li>
                </ul>
            </details>
        </div>

        <Dialog v-model:visible="showReuploadDialog" modal header="Re-upload Month End Count" :style="{ width: '32rem' }">
            <div class="space-y-4">
                <p class="text-sm text-gray-600">
                    The new file replaces this count for <strong>{{ branch.name }}</strong>
                    ({{ getMonthName(schedule.month) }} {{ schedule.year }}, MEC Schedule Date {{ schedule.calculated_date }}).
                    Every line here is overwritten, and lines that are not in the new file are removed.
                </p>
                <div>
                    <label for="reupload_file" class="block text-sm font-medium text-gray-700">Completed Count Sheet</label>
                    <input
                        id="reupload_file"
                        type="file"
                        accept=".xlsx,.xls"
                        @input="reuploadForm.file = $event.target.files[0]"
                        class="mt-1 block w-full text-sm file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-semibold file:bg-gray-100 file:text-gray-700 hover:file:bg-gray-200"
                    />
                </div>
                <div class="flex justify-end gap-2">
                    <Button type="button" variant="outline" @click="showReuploadDialog = false">Cancel</Button>
                    <Button type="button" :disabled="!reuploadForm.file || reuploadForm.processing" @click="submitReupload">
                        <Loader2 v-if="reuploadForm.processing" class="h-4 w-4 mr-2 animate-spin" />
                        <Upload v-else class="h-4 w-4 mr-2" />
                        Replace Count
                    </Button>
                </div>
            </div>
        </Dialog>

        <TableContainer>
            <div class="overflow-y-auto max-h-[75vh]">
                <Table>
                    <TableHead class="sticky top-0 z-10 bg-gray-100">
                        <TH>Item Code</TH>
                        <TH>Item Name</TH>
                        <TH>Classification</TH>
                        <TH>Area</TH>
                        <TH>Category 2</TH>
                        <TH>Packaging</TH>
                        <TH>Conversion</TH>
                        <TH>Bulk UOM</TH>
                        <TH>Loose UOM</TH>
                        <TH>Current SOH</TH>
                        <TH>Bulk Qty</TH>
                        <TH>Loose Qty</TH>
                        <TH>Remarks</TH>
                        <TH>Total Qty</TH>
                        <TH>Uploaded By</TH>
                    </TableHead>
                    <TableBody>
                        <tr v-if="!countItems.length">
                            <td colspan="15" class="text-center py-4">No count items found for this schedule and branch.</td>
                        </tr>
                        <tr v-for="item in countItems" :key="item.id">
                            <TD>{{ item.item_code }}</TD>
                            <TD>{{ item.item_name }}</TD>
                            <TD>{{ item.category }}</TD>
                            <TD>{{ item.area }}</TD>
                            <TD>{{ item.category2 }}</TD>
                            <TD>{{ item.packaging_config }}</TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'config'" class="flex items-center gap-1">
                                    <Input ref="editInput" v-focus-select type="number" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'config')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': props.canEditItems && isEditableStatus(item.status) && !item.packaging_config,
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !props.canEditItems || !isEditableStatus(item.status) || item.packaging_config
                                    }"
                                >
                                    {{ item.config }}
                                    <Pencil v-if="props.canEditItems && isEditableStatus(item.status) && !item.packaging_config" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>{{ item.uom }}</TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'loose_uom'" class="flex items-center gap-1">
                                    <Input ref="editInput" v-focus-select type="text" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'loose_uom')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': props.canEditItems && isEditableStatus(item.status),
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !props.canEditItems || !isEditableStatus(item.status)
                                    }"
                                >
                                    {{ item.loose_uom }}
                                    <Pencil v-if="props.canEditItems && isEditableStatus(item.status)" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>{{ item.current_soh }}</TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'bulk_qty'" class="flex items-center gap-1">
                                    <Input ref="editInput" v-focus-select type="number" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'bulk_qty')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': props.canEditItems && isEditableStatus(item.status),
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !props.canEditItems || !isEditableStatus(item.status)
                                    }"
                                >
                                    {{ item.bulk_qty }}
                                    <Pencil v-if="props.canEditItems && isEditableStatus(item.status)" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'loose_qty'" class="flex items-center gap-1">
                                    <Input ref="editInput" v-focus-select type="number" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'loose_qty')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': props.canEditItems && isEditableStatus(item.status),
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !props.canEditItems || !isEditableStatus(item.status)
                                    }"
                                >
                                    {{ item.loose_qty }}
                                    <Pencil v-if="props.canEditItems && isEditableStatus(item.status)" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'remarks'" class="flex items-center gap-1">
                                    <Input ref="editInput" v-focus-select type="text" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'remarks')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': props.canEditItems && isEditableStatus(item.status),
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !props.canEditItems || !isEditableStatus(item.status)
                                    }"
                                >
                                    {{ item.remarks }}
                                    <Pencil v-if="props.canEditItems && isEditableStatus(item.status)" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>{{ calculateTotalQty(item) }}</TD>
                            <TD>
                                {{ item.uploader ? `${item.uploader.first_name} ${item.uploader.last_name}` : 'N/A' }}
                                <span v-if="item.added_after_posting_at" class="block text-xs text-indigo-700" :title="item.added_after_posting_reason">
                                    Added after posting<template v-if="item.added_by"> by {{ item.added_by.first_name }} {{ item.added_by.last_name }}</template>
                                </span>
                            </TD>
                        </tr>
                    </TableBody>
                </Table>
            </div>
        </TableContainer>
    </Layout>
</template>
