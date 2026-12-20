<script setup>
import { Head, router } from '@inertiajs/vue3';
import { ref, computed, nextTick } from 'vue';
import { Check, X, Pencil, Save, Ban, ArrowLeft } from 'lucide-vue-next';
import { useConfirm } from "primevue/useconfirm";
import { useToast } from "@/composables/useToast";
import RejectCountDialog from "@/components/month-end-count/RejectCountDialog.vue";

const props = defineProps({
    schedule: { type: Object, required: true },
    branch: { type: Object, required: true },
    countItems: { type: Array, required: true },
    rejection: { type: Object, default: null },
    canEditItems: { type: Boolean, required: true },
    canApproveLevel1: { type: Boolean, required: true },
    canApproveLevel2: { type: Boolean, required: true },
    // No Level 2 follows for this store's entity: approving here posts the count to stock.
    level1IsFinal: { type: Boolean, default: false },
});

const confirm = useConfirm();
const { toast } = useToast();

const editingCell = ref(null);
const editValue = ref('');
const editInput = ref(null);

const vFocusSelect = {
  mounted: (el) => {
    const input = el.tagName === 'INPUT' ? el : el.querySelector('input');
    if (input) {
      input.focus();
      input.select();
    }
  }
}

const getMonthName = (monthNumber) => {
    if (!monthNumber) return '';
    const date = new Date();
    date.setMonth(monthNumber - 1);
    return date.toLocaleString('en-US', { month: 'long' });
};

const formatDate = (dateString) => {
    if (!dateString) return 'N/A';
    const date = new Date(dateString);
    const userTimezoneOffset = date.getTimezoneOffset() * 60000;
    const correctedDate = new Date(date.getTime() + userTimezoneOffset);
    return new Intl.DateTimeFormat('en-US', {
        year: 'numeric', month: '2-digit', day: '2-digit',
    }).format(correctedDate);
};

const isEditableStatus = (itemStatus) => {
    return itemStatus === 'pending_level1_approval';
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

    router.put(route('month-end-count-approvals.update-item', item.id), {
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

const approve = () => {
    confirm.require({
        message: props.level1IsFinal
            ? 'Level 1 is the final approval for this count. Approving posts it at once: the stock of the store is set to what was counted and the dates of the period close. Approve it?'
            : 'Are you sure you want to approve this count?',
        header: props.level1IsFinal ? 'Confirm Final Approval' : 'Confirm Approval',
        icon: 'pi pi-check-circle',
        rejectClass: 'p-button-danger',
        accept: () => {
            router.post(route('month-end-count-approvals.approve-level1', { schedule_id: props.schedule.id, branch_id: props.branch.id }), {}, {
                onSuccess: () => {
                    toast.add({ severity: 'success', summary: 'Approved', detail: props.level1IsFinal ? 'Count has been approved and posted. Inventory updated.' : 'Count has been approved.', life: 3000 });
                },
                onError: (errors) => {
                    const errorMsg = Object.values(errors)[0] || 'An unknown error occurred.';
                    toast.add({ severity: 'error', summary: 'Approval Failed', detail: errorMsg, life: 5000 });
                }
            });
        },
    });
};

// --- Rejecting: sends the count back and reopens the upload for this store ---
const showRejectDialog = ref(false);

const goBack = () => {
    router.get(route('month-end-count-approvals.index'));
};

const hasPendingL1Items = computed(() => {
    return props.countItems.some(item => item.status === 'pending_level1_approval');
});

const branchStatus = computed(() => {
    return props.countItems.length > 0 ? props.countItems[0].status : props.schedule.status;
});

</script>

<template>
    <Head :title="`Month End Approval - ${branch.name}`" />

    <Layout :heading="`Month End Approval - ${branch.name}`">
        <div class="mb-6 p-4 bg-white rounded-lg shadow-md">
            <h3 class="text-lg font-semibold mb-2">Schedule Details</h3>
            <p><strong>Year:</strong> {{ schedule.year }}</p>
            <p><strong>Month:</strong> {{ getMonthName(schedule.month) }}</p>
            <p><strong>MEC Schedule Date:</strong> {{ formatDate(schedule.calculated_date) }}</p>
            <p><strong>Branch:</strong> {{ branch.name }}</p>
            <p><strong>Current Status:</strong>
                <Badge class="capitalize" :class="{
                    'bg-yellow-500 text-white': branchStatus === 'pending' || branchStatus === 'uploaded',
                    'bg-purple-500 text-white': branchStatus === 'pending_level1_approval',
                    'bg-blue-500 text-white': branchStatus === 'level1_approved',
                    'bg-green-500 text-white': branchStatus === 'level2_approved',
                    'bg-red-500 text-white': branchStatus === 'rejected' || branchStatus === 'expired',
                }">{{ branchStatus ? branchStatus.replace(/_/g, ' ') : '' }}</Badge>
            </p>
        </div>

        <div v-if="branchStatus === 'rejected' && rejection" class="mb-6 p-4 border border-red-300 bg-red-50 rounded-md text-red-800" data-testid="mec-rejection">
            <p class="font-medium">Returned to the store for re-upload</p>
            <p class="text-sm mt-1">Reason: {{ rejection.reason }}</p>
            <p class="text-xs mt-1 opacity-80">Rejected at Level {{ rejection.level }} by {{ rejection.rejected_by || 'N/A' }} on {{ rejection.rejected_at }}</p>
        </div>

        <div class="flex justify-between items-center mb-4">
            <Button @click="goBack" variant="outline">
                <ArrowLeft class="h-4 w-4 mr-2" /> Back
            </Button>
            <div class="flex gap-4" v-if="hasPendingL1Items && canApproveLevel1">
                <Button @click="showRejectDialog = true" variant="outline" class="border-red-300 text-red-700 hover:bg-red-50" data-testid="mec-reject">
                    <Ban class="h-4 w-4 mr-2" /> Reject
                </Button>
                <Button @click="approve" variant="success" class="bg-green-600 hover:bg-green-700 text-white">
                    <Check class="h-4 w-4 mr-2" /> Approve
                </Button>
            </div>
        </div>

        <RejectCountDialog
            v-model:visible="showRejectDialog"
            :branch-name="branch.name"
            :action="route('month-end-count-approvals.reject-level1', { schedule_id: schedule.id, branch_id: branch.id })"
        />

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
                        <TH>Status</TH>
                        <TH>Uploaded By</TH>
                    </TableHead>
                    <TableBody>
                        <tr v-if="!countItems.length">
                            <td colspan="16" class="text-center py-4">No items awaiting approval found for this count.</td>
                        </tr>
                        <tr v-for="item in countItems" :key="item.id">
                            <TD>{{ item.item_code }}</TD>
                            <TD>{{ item.item_name }}</TD>
                            <TD>{{ item.category }}</TD>
                            <TD>{{ item.area }}</TD>
                            <TD>{{ item.category_2 }}</TD>
                            <TD>{{ item.packaging_config }}</TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'config'" class="flex items-center gap-1">
                                    <Input v-focus-select type="number" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'config')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': canEditItems && isEditableStatus(item.status) && !item.packaging_config,
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !canEditItems || !isEditableStatus(item.status) || item.packaging_config
                                    }"
                                >
                                    {{ item.config }}
                                    <Pencil v-if="canEditItems && isEditableStatus(item.status) && !item.packaging_config" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>{{ item.uom }}</TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'loose_uom'" class="flex items-center gap-1">
                                    <Input v-focus-select type="text" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'loose_uom')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': canEditItems && isEditableStatus(item.status),
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !canEditItems || !isEditableStatus(item.status)
                                    }"
                                >
                                    {{ item.loose_uom }}
                                    <Pencil v-if="canEditItems && isEditableStatus(item.status)" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>{{ item.current_soh }}</TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'bulk_qty'" class="flex items-center gap-1">
                                    <Input v-focus-select type="number" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'bulk_qty')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': canEditItems && isEditableStatus(item.status),
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !canEditItems || !isEditableStatus(item.status)
                                    }"
                                >
                                    {{ item.bulk_qty }}
                                    <Pencil v-if="canEditItems && isEditableStatus(item.status)" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'loose_qty'" class="flex items-center gap-1">
                                    <Input v-focus-select type="number" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'loose_qty')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': canEditItems && isEditableStatus(item.status),
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !canEditItems || !isEditableStatus(item.status)
                                    }"
                                >
                                    {{ item.loose_qty }}
                                    <Pencil v-if="canEditItems && isEditableStatus(item.status)" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>
                                <div v-if="editingCell && editingCell.itemId === item.id && editingCell.field === 'remarks'" class="flex items-center gap-1">
                                    <Input v-focus-select type="text" v-model="editValue" class="w-24 text-right py-1" @keyup.enter="saveItemEdit(item)" @keyup.esc="cancelEditing" />
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-green-600 hover:bg-green-100" @click="saveItemEdit(item)"><Save class="h-4 w-4" /></Button>
                                    <Button variant="ghost" size="icon" class="h-7 w-7 text-red-600 hover:bg-red-100" @click="cancelEditing"><X class="h-4 w-4" /></Button>
                                </div>
                                <div v-else
                                    @click="startEditing(item, 'remarks')"
                                    class="group p-1 rounded min-h-[36px] flex items-center justify-end transition-all duration-150"
                                    :class="{
                                        'cursor-pointer hover:bg-blue-100 hover:ring-1 hover:ring-blue-400 bg-blue-50': canEditItems && isEditableStatus(item.status),
                                        'cursor-not-allowed bg-gray-50 text-gray-500': !canEditItems || !isEditableStatus(item.status)
                                    }"
                                >
                                    {{ item.remarks }}
                                    <Pencil v-if="canEditItems && isEditableStatus(item.status)" class="h-3 w-3 ml-1 text-gray-500 opacity-0 group-hover:opacity-100" />
                                </div>
                            </TD>
                            <TD>{{ calculateTotalQty(item) }}</TD>
                            <TD>
                                <Badge class="capitalize" :class="{
                                    'bg-yellow-500 text-white': item.status === 'pending' || item.status === 'uploaded',
                                    'bg-purple-500 text-white': item.status === 'pending_level1_approval',
                                    'bg-blue-500 text-white': item.status === 'level1_approved',
                                    'bg-green-500 text-white': item.status === 'level2_approved',
                                    'bg-red-500 text-white': item.status === 'rejected' || item.status === 'expired',
                                }">{{ item.status ? item.status.replace(/_/g, ' ') : '' }}</Badge>
                            </TD>
                            <TD>{{ item.uploader ? `${item.uploader.first_name} ${item.uploader.last_name}` : 'N/A' }}</TD>
                        </tr>
                    </TableBody>
                </Table>
            </div>
        </TableContainer>
    </Layout>
</template>
