<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import ToggleSwitch from 'primevue/toggleswitch';
import { useToast } from 'primevue/usetoast';

const toast = useToast();

const props = defineProps({
  suppliers: Array,
  // The most approval levels a template can have.
  maxLevels: {
    type: Number,
    default: 1,
  },
  // Per level: its approve / reject permissions and the roles holding them.
  levelRoles: {
    type: Array,
    default: () => [],
  },
  // The most days before the delivery a commit cutoff can be, and hours CS can be given.
  maxCommitDaysBefore: {
    type: Number,
    default: 14,
  },
  maxCommitHours: {
    type: Number,
    default: 72,
  },
  // The Commit Rate this entity aims for, shown on Commit Performance.
  commitTarget: {
    type: Number,
    default: null,
  },
});

const suppliers = ref(props.suppliers.map((supplier) => ({ ...supplier })));

// A save returns the list again; CS Commit Required's "on since" comes from the server.
watch(() => props.suppliers, (fresh) => {
  suppliers.value = fresh.map((supplier) => ({ ...supplier }));
  // A cutoff still being typed in another row is kept.
  cutoffs.value = { ...cutoffDrafts(fresh), ...cutoffs.value };
});

const levelOptions = computed(() =>
  Array.from({ length: props.maxLevels }, (_, index) => ({
    label: index === 0 ? '1 level' : `${index + 1} levels`,
    value: index + 1,
  }))
);

// The highest level any template that waits for approval goes to.
const levelsInUse = computed(() =>
  Math.max(1, ...suppliers.value.filter((supplier) => supplier.is_forapproval_massorders).map((supplier) => supplier.mass_order_approval_levels))
);

// admin holds every permission, so it does not count as a level's approver.
const approverRoles = (level) =>
  (props.levelRoles.find((row) => row.level === level)?.approve_roles ?? []).filter((name) => name !== 'admin');

// Levels of this template that no role (other than admin) can approve yet.
const levelsWithoutApprover = (supplier) => {
  if (!supplier.is_forapproval_massorders) return [];
  return Array.from({ length: supplier.mass_order_approval_levels }, (_, index) => index + 1)
    .filter((level) => approverRoles(level).length === 0);
};

// --- Auto-Commit: the templates CS commits, each with its own commit cutoff ---
const committedTemplates = computed(() => suppliers.value.filter((supplier) => supplier.has_cs_commit));

// What is typed in each template's cutoff boxes; saved with its Save button.
const cutoffFields = ['auto_commit_days_before', 'auto_commit_time', 'auto_commit_min_hours'];
const cutoffDrafts = (list) =>
  Object.fromEntries(list.map((supplier) => [supplier.id, Object.fromEntries(cutoffFields.map((field) => [field, supplier[field]]))]));
const cutoffs = ref(cutoffDrafts(props.suppliers));
const savingCutoff = ref(null);

const cutoffChanged = (supplier) => cutoffFields.some((field) => String(cutoffs.value[supplier.id][field]) !== String(supplier[field]));

// The cutoff of a delivery one week from now, to read the setting back in dates.
const cutoffExample = (supplier) => {
  const { auto_commit_days_before: daysBefore, auto_commit_time: time } = cutoffs.value[supplier.id];
  const [hours, minutes] = String(time || '').split(':').map(Number);
  if (daysBefore === '' || daysBefore === null || Number.isNaN(Number(daysBefore)) || Number.isNaN(hours) || Number.isNaN(minutes)) return '';

  const delivery = new Date();
  delivery.setDate(delivery.getDate() + 7);
  const cutoff = new Date(delivery.getFullYear(), delivery.getMonth(), delivery.getDate() - Number(daysBefore), hours, minutes);
  const day = { weekday: 'short', month: 'short', day: 'numeric' };

  return `Delivery ${delivery.toLocaleDateString('en-US', day)}: cutoff ${cutoff.toLocaleDateString('en-US', day)}, ${cutoff.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' })}`;
};

const saveCutoff = (supplier) => {
  savingCutoff.value = supplier.id;
  router.post(route('ordering-template-approval.update', { supplier: supplier.id }), {
    is_forapproval_massorders: supplier.is_forapproval_massorders,
    ...cutoffs.value[supplier.id],
  }, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      toast.add({ severity: 'success', summary: 'Success', detail: `${supplier.supplier_code} commit cutoff saved.`, life: 3000 });
    },
    onError: (errors) => {
      toast.add({ severity: 'error', summary: 'Error', detail: Object.values(errors)[0] ?? 'Failed to save the commit cutoff.', life: 5000 });
    },
    onFinish: () => {
      savingCutoff.value = null;
    },
  });
};

const targetForm = useForm({ target: props.commitTarget ?? '' });

const saveTarget = () => {
  targetForm.post(route('ordering-template-approval.commit-target'), {
    preserveScroll: true,
    onSuccess: () => {
      toast.add({ severity: 'success', summary: 'Success', detail: 'Commit Rate target saved.', life: 3000 });
    },
  });
};

const updateSupplier = (supplier, field, value) => {
  const previous = supplier[field];
  supplier[field] = value;

  router.post(route('ordering-template-approval.update', { supplier: supplier.id }), {
    is_forapproval_massorders: supplier.is_forapproval_massorders,
    mass_order_approval_levels: supplier.mass_order_approval_levels,
    cs_commit_required: supplier.cs_commit_required,
    auto_commit: supplier.auto_commit,
  }, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      toast.add({ severity: 'success', summary: 'Success', detail: 'Supplier update saved.', life: 3000 });
    },
    onError: (errors) => {
      supplier[field] = previous;
      toast.add({
        severity: 'error',
        summary: 'Error',
        detail: errors.error ?? errors.mass_order_approval_levels ?? 'Failed to save supplier update.',
        life: 5000,
      });
    },
  });
};
</script>

<template>
  <Head title="Ordering Template Approval" />
  <Layout>
    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <Card>
                <CardHeader>
                    <CardTitle>Ordering Template Approval</CardTitle>
                </CardHeader>
                <CardContent class="space-y-4">
                    <p class="text-sm text-gray-600">
                        Turn on approval for a template to send its mass orders to Mass Orders Approval, then choose how many
                        levels approve them. An order waits for Level 1, then Level 2, and so on, and is approved only when its
                        last level approves. Any level can reject it. A new number of levels applies to orders nobody has approved
                        yet; an order already approved at a level keeps the levels it started with. Approval cannot be switched off
                        while the template still has orders waiting in Mass Orders Approval.
                    </p>
                    <p class="text-sm text-gray-600">
                        Turn on CS Commit Required for a template to keep its new orders out of Inbound Orders until CS commits them
                        in CS Mass Commits. An order is listed as soon as CS commits at least one of its items. It applies only to
                        orders placed after it is turned on; older orders can be received as before. Turning it off releases the
                        orders still waiting. While off, orders can be received without a commit.
                    </p>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Supplier Code</TableHead>
                                <TableHead>Name</TableHead>
                                <TableHead>Is For Approval (Mass Orders)</TableHead>
                                <TableHead>Approval Levels</TableHead>
                                <TableHead>CS Commit Required</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <TableRow v-for="supplier in suppliers" :key="supplier.id">
                                <TableCell>{{ supplier.supplier_code }}</TableCell>
                                <TableCell>{{ supplier.name }}</TableCell>
                                <TableCell>
                                    <ToggleSwitch
                                        :model-value="supplier.is_forapproval_massorders"
                                        @update:model-value="(value) => updateSupplier(supplier, 'is_forapproval_massorders', value)"
                                    />
                                    <p v-if="supplier.supplier_code === 'CPO' && !supplier.is_forapproval_massorders" class="mt-1 text-xs text-gray-500">
                                        Off: CPO orders are placed approved.
                                    </p>
                                </TableCell>
                                <TableCell>
                                    <Select
                                        :model-value="supplier.mass_order_approval_levels"
                                        :options="levelOptions"
                                        option-label="label"
                                        option-value="value"
                                        :disabled="!supplier.is_forapproval_massorders"
                                        class="w-32"
                                        @update:model-value="(value) => updateSupplier(supplier, 'mass_order_approval_levels', value)"
                                    />
                                    <p
                                        v-if="levelsWithoutApprover(supplier).length"
                                        class="mt-1 text-xs text-amber-700"
                                    >
                                        No role can approve Level {{ levelsWithoutApprover(supplier).join(', Level ') }} yet.
                                    </p>
                                </TableCell>
                                <TableCell>
                                    <ToggleSwitch
                                        :model-value="supplier.cs_commit_required"
                                        :disabled="!supplier.has_cs_commit"
                                        @update:model-value="(value) => updateSupplier(supplier, 'cs_commit_required', value)"
                                    />
                                    <p v-if="!supplier.has_cs_commit" class="mt-1 text-xs text-gray-500">
                                        Not applicable: this template has no CS commit.
                                    </p>
                                    <p v-else-if="supplier.cs_commit_required_since" class="mt-1 text-xs text-gray-500">
                                        For orders placed since {{ supplier.cs_commit_required_since }}.
                                    </p>
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Auto-Commit</CardTitle>
                </CardHeader>
                <CardContent class="space-y-4">
                    <p class="text-sm text-gray-600">
                        An approved order CS has not finished committing by its commit cutoff is committed by the system, at the
                        quantity already on each item, so the store can still receive it. What CS committed before the cutoff stays as
                        it is, and CS can no longer change an auto-committed item. An order still waiting in Mass Orders Approval is
                        never auto-committed: it must be approved first.
                    </p>
                    <p class="text-sm text-gray-600">
                        Turned on, it applies to orders placed from then on. An order that reaches CS close to the cutoff, or after it,
                        is committed only after CS has had the minimum hours below, and is not counted against CS in Reports &gt;
                        Commit Performance. A new cutoff applies to orders CS has not started committing.
                    </p>
                    <Table data-testid="auto-commit-table">
                        <TableHeader>
                            <TableRow>
                                <TableHead>Supplier Code</TableHead>
                                <TableHead>Name</TableHead>
                                <TableHead>Auto-Commit</TableHead>
                                <TableHead>Commit Cutoff</TableHead>
                                <TableHead>Minimum Hours for CS</TableHead>
                                <TableHead></TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <TableRow v-for="supplier in committedTemplates" :key="supplier.id">
                                <TableCell>{{ supplier.supplier_code }}</TableCell>
                                <TableCell>{{ supplier.name }}</TableCell>
                                <TableCell>
                                    <ToggleSwitch
                                        :model-value="supplier.auto_commit"
                                        :aria-label="`Auto-Commit ${supplier.supplier_code}`"
                                        @update:model-value="(value) => updateSupplier(supplier, 'auto_commit', value)"
                                    />
                                    <p class="mt-1 text-xs text-gray-500">
                                        {{ supplier.auto_commit ? `For orders placed since ${supplier.auto_commit_since}.` : 'Off: orders wait for CS.' }}
                                    </p>
                                </TableCell>
                                <TableCell>
                                    <div class="flex flex-wrap items-center gap-2 text-sm text-gray-700">
                                        <input
                                            v-model.number="cutoffs[supplier.id].auto_commit_days_before"
                                            type="number"
                                            min="0"
                                            :max="maxCommitDaysBefore"
                                            :aria-label="`Days before delivery ${supplier.supplier_code}`"
                                            class="w-16 rounded-md border border-gray-300 px-2 py-1.5 text-sm"
                                        />
                                        day(s) before delivery, at
                                        <input
                                            v-model="cutoffs[supplier.id].auto_commit_time"
                                            type="time"
                                            :aria-label="`Cutoff time ${supplier.supplier_code}`"
                                            class="w-32 rounded-md border border-gray-300 px-2 py-1.5 text-sm"
                                        />
                                    </div>
                                    <p class="mt-1 text-xs text-gray-500">{{ cutoffExample(supplier) }}</p>
                                </TableCell>
                                <TableCell>
                                    <input
                                        v-model.number="cutoffs[supplier.id].auto_commit_min_hours"
                                        type="number"
                                        min="0"
                                        :max="maxCommitHours"
                                        :aria-label="`Minimum hours for CS ${supplier.supplier_code}`"
                                        class="w-20 rounded-md border border-gray-300 px-2 py-1.5 text-sm"
                                    />
                                </TableCell>
                                <TableCell>
                                    <Button
                                        v-if="cutoffChanged(supplier)"
                                        size="sm"
                                        :disabled="savingCutoff === supplier.id"
                                        @click="saveCutoff(supplier)"
                                    >Save</Button>
                                </TableCell>
                            </TableRow>
                            <TableRow v-if="committedTemplates.length === 0">
                                <TableCell colspan="6" class="text-center text-sm text-gray-500">No template of this entity has a CS commit.</TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>

                    <form class="rounded-lg border border-gray-200 p-4" @submit.prevent="saveTarget">
                        <label for="commit-target" class="block text-sm font-semibold text-gray-900">Commit Rate target (%)</label>
                        <p class="mb-2 text-sm text-gray-600">
                            The share of orders CS should commit on time, shown beside the actual rate in Reports &gt; Commit Performance.
                            Leave it blank for no target.
                        </p>
                        <div class="flex items-center gap-2">
                            <input
                                id="commit-target"
                                v-model="targetForm.target"
                                type="number"
                                min="0"
                                max="100"
                                step="any"
                                class="w-32 rounded-md border border-gray-300 px-2 py-1.5 text-sm"
                            />
                            <Button type="submit" size="sm" :disabled="targetForm.processing || !targetForm.isDirty">Save Target</Button>
                        </div>
                        <p v-if="targetForm.errors.target" class="mt-1 text-sm text-red-600">{{ targetForm.errors.target }}</p>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Approvers per Level</CardTitle>
                </CardHeader>
                <CardContent class="space-y-4">
                    <p class="text-sm text-gray-600">
                        Each level has its own permissions. Give them to the approvers' roles in Roles, under Ordering &gt;
                        Regular Mass Orders. Approvers also need "view mass order approval" and to be assigned to the order's store.
                    </p>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Level</TableHead>
                                <TableHead>Permission to Approve</TableHead>
                                <TableHead>Permission to Reject</TableHead>
                                <TableHead>Roles that can Approve</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <TableRow v-for="row in levelRoles" :key="row.level">
                                <TableCell class="font-semibold">Level {{ row.level }}</TableCell>
                                <TableCell><code class="text-xs">{{ row.approve_permission }}</code></TableCell>
                                <TableCell><code class="text-xs">{{ row.reject_permission }}</code></TableCell>
                                <TableCell>
                                    <span v-if="approverRoles(row.level).length">{{ approverRoles(row.level).join(', ') }}</span>
                                    <span
                                        v-else-if="row.level <= levelsInUse"
                                        class="text-sm font-medium text-amber-700"
                                    >No role yet: orders will wait at this level.</span>
                                    <span v-else class="text-sm text-gray-400">None (no template uses this level)</span>
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </CardContent>
            </Card>
        </div>
    </div>
  </Layout>
</template>
