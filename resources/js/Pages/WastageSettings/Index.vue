<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import PrimeDialog from 'primevue/dialog'
import { AlertTriangle, PackageOpen, ShieldCheck } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Label } from '@/components/ui/label'
import { Select } from '@/components/ui/select'
import { useToast } from '@/composables/useToast'

const props = defineProps({
  config: {
    type: Object,
    required: true,
  },
  // The entity these settings belong to: every one of them is saved per entity
  entityName: {
    type: String,
    default: null,
  },
})

const form = useForm({
  required_levels: String(props.config.required_levels ?? 2),
  allow_negative_stock: props.config.allow_negative_stock ?? true,
  allow_out_of_stock_items: props.config.allow_out_of_stock_items ?? false,
})

const entityLabel = computed(() => props.entityName || 'this entity')

const outOfStockOptions = computed(() => [
  {
    value: false,
    title: 'In-stock items only',
    description: 'A store can add only items it has stock on hand (SOH) of. Out-of-stock items are listed but cannot be added.',
  },
  {
    value: true,
    title: 'Allow out-of-stock items',
    description: `Stores of ${entityLabel.value} can add an item even with no stock on hand. Use it while stock is not yet complete in the system.`,
  },
])

const { toast } = useToast()

const approvalLevelOptions = [
  { label: 'No approval', value: '0' },
  { label: '1 level', value: '1' },
  { label: '2 levels', value: '2' },
]

const approvalLevelLabel = computed(() => approvalLevelOptions.find((option) => option.value === form.required_levels)?.label ?? '')
const noApproval = computed(() => form.required_levels === '0')
const approvalLevelsChanged = computed(() => form.required_levels !== String(props.config.required_levels ?? 2))
const approvalLevelHelp = computed(() => ({
  0: 'No approval: a wastage record is posted the moment the store saves it. Inventory is deducted at once and the record can no longer be edited.',
  1: 'In 1-level mode, Level 1 approval is final and inventory is deducted immediately.',
  2: 'In 2-level mode, Level 1 reviews the record and Level 2 gives the final approval, which deducts inventory.',
})[form.required_levels])

const negativeStockOptions = [
  {
    value: true,
    title: 'Allow negative stock',
    description: 'Wastage can be approved even when the store does not have enough stock on hand (SOH). The SOH of those items goes below zero.',
  },
  {
    value: false,
    title: 'Block approval',
    description: 'Wastage cannot be approved while any item does not have enough stock on hand (SOH).',
  },
]

const hasInFlightLevel1Records = computed(() => Boolean(props.config.has_in_flight_level1_records))
const hasInFlightLevel2Records = computed(() => Boolean(props.config.has_in_flight_level2_records))
const negativeStockChanged = computed(() => form.allow_negative_stock !== (props.config.allow_negative_stock ?? true))
const outOfStockChanged = computed(() => form.allow_out_of_stock_items !== (props.config.allow_out_of_stock_items ?? false))

const isConfirmOpen = ref(false)

const save = () => {
  isConfirmOpen.value = true
}

const confirmSave = () => {
  form.transform((data) => ({
    required_levels: Number(data.required_levels),
    allow_negative_stock: Boolean(data.allow_negative_stock),
    allow_out_of_stock_items: Boolean(data.allow_out_of_stock_items),
  })).post(route('wastage-settings.update'), {
    preserveScroll: true,
    onFinish: () => {
      isConfirmOpen.value = false
    },
    onSuccess: (page) => {
      toast.add({
        severity: 'success',
        summary: 'Saved',
        detail: page.props.flash?.success || 'Wastage approval settings saved successfully.',
        life: 3000,
      })
    },
  })
}
</script>

<template>
  <Layout heading="Wastage Settings">
    <div class="mx-auto max-w-3xl space-y-4">
      <Card>
        <CardHeader>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <CardTitle>Approval Requirement</CardTitle>
              <p class="mt-1 text-sm text-muted-foreground">For {{ entityLabel }} only. Switch entity to set it for another.</p>
            </div>
            <span
              class="rounded-full px-3 py-1 text-xs font-bold uppercase tracking-wide"
              :class="noApproval ? 'bg-amber-500 text-white' : 'bg-gray-200 text-gray-700'"
            >
              {{ noApproval ? 'Off - no approval' : `On - ${approvalLevelLabel}` }}
            </span>
          </div>
        </CardHeader>
        <CardContent class="space-y-5">
          <div class="space-y-2">
            <Label>Required approval levels</Label>
            <Select
              v-model="form.required_levels"
              :options="approvalLevelOptions"
              optionLabel="label"
              optionValue="value"
              placeholder="Select approval levels"
              class="w-full sm:w-72"
            />
            <p class="text-sm text-muted-foreground">{{ approvalLevelHelp }}</p>
          </div>

          <div v-if="noApproval" class="flex gap-3 rounded-md border-2 border-amber-400 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <AlertTriangle class="mt-0.5 h-5 w-5 flex-shrink-0 text-amber-600" />
            <div class="space-y-1">
              <p class="font-bold">Nobody reviews a wastage record of {{ entityLabel }}.</p>
              <p>
                Save Wastage Record posts the record itself. A mistake can no longer be edited or cancelled afterwards;
                it is corrected in stock (SOH Adjustment or the month end count).
                {{ form.allow_negative_stock
                  ? 'The store is shown the items its save takes below zero and confirms them, following Negative Stock on Approval below.'
                  : 'While Negative Stock on Approval below is off, a record with an item the store does not have enough of cannot be saved.' }}
              </p>
            </div>
          </div>

          <div v-if="hasInFlightLevel1Records && noApproval" class="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            Records saved before approval was switched off still wait for Level 1. Wastage Approval Level 1 stays visible until they are approved or cancelled, and Level 1 is their final approval.
          </div>

          <div v-if="hasInFlightLevel2Records" class="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            Existing records are already approved at Level 1. Level 2 will stay visible until those records are completed or cancelled.
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <CardTitle>Negative Stock on Approval</CardTitle>
              <p class="mt-1 text-sm text-muted-foreground">For {{ entityLabel }} only. Switch entity to set it for another.</p>
            </div>
            <span
              class="rounded-full px-3 py-1 text-xs font-bold uppercase tracking-wide"
              :class="form.allow_negative_stock ? 'bg-red-600 text-white' : 'bg-gray-200 text-gray-700'"
            >
              {{ form.allow_negative_stock ? 'On - negative SOH allowed' : 'Off - approval blocked' }}
            </span>
          </div>
        </CardHeader>
        <CardContent class="space-y-5">
          <div role="radiogroup" aria-label="Negative stock on approval" class="grid gap-3 sm:grid-cols-2">
            <button
              v-for="option in negativeStockOptions"
              :key="String(option.value)"
              type="button"
              role="radio"
              :aria-checked="form.allow_negative_stock === option.value"
              class="rounded-lg border-2 p-4 text-left transition-colors"
              :class="form.allow_negative_stock === option.value
                ? (option.value ? 'border-red-500 bg-red-50' : 'border-blue-500 bg-blue-50')
                : 'border-gray-200 hover:border-gray-300'"
              @click="form.allow_negative_stock = option.value"
            >
              <span class="flex items-center gap-2 font-semibold" :class="option.value ? 'text-red-700' : 'text-gray-900'">
                <AlertTriangle v-if="option.value" class="h-4 w-4" />
                <ShieldCheck v-else class="h-4 w-4" />
                {{ option.title }}
              </span>
              <span class="mt-1 block text-sm text-gray-600">{{ option.description }}</span>
            </button>
          </div>

          <div v-if="form.allow_negative_stock" class="flex gap-3 rounded-md border-2 border-red-400 bg-red-50 px-4 py-3 text-sm text-red-900">
            <AlertTriangle class="mt-0.5 h-5 w-5 flex-shrink-0 text-red-600" />
            <div class="space-y-1">
              <p class="font-bold">Negative stock is allowed.</p>
              <p>
                Approving a wastage with more than the store has on hand will make that item's stock on hand
                <strong>negative</strong>. Level 1 and Level 2 approvers are shown which items will go negative and must
                confirm before the wastage is approved. Correct the stock (receiving, adjustment or month end count) afterwards.
              </p>
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <CardTitle>Out-of-Stock Items on Create</CardTitle>
              <p class="mt-1 text-sm text-muted-foreground">For {{ entityLabel }} only. Switch entity to set it for another.</p>
            </div>
            <span
              class="rounded-full px-3 py-1 text-xs font-bold uppercase tracking-wide"
              :class="form.allow_out_of_stock_items ? 'bg-amber-500 text-white' : 'bg-gray-200 text-gray-700'"
            >
              {{ form.allow_out_of_stock_items ? 'On - out-of-stock items allowed' : 'Off - in-stock items only' }}
            </span>
          </div>
        </CardHeader>
        <CardContent class="space-y-5">
          <div role="radiogroup" aria-label="Out-of-stock items on create" class="grid gap-3 sm:grid-cols-2">
            <button
              v-for="option in outOfStockOptions"
              :key="String(option.value)"
              type="button"
              role="radio"
              :aria-checked="form.allow_out_of_stock_items === option.value"
              class="rounded-lg border-2 p-4 text-left transition-colors"
              :class="form.allow_out_of_stock_items === option.value
                ? (option.value ? 'border-amber-500 bg-amber-50' : 'border-blue-500 bg-blue-50')
                : 'border-gray-200 hover:border-gray-300'"
              @click="form.allow_out_of_stock_items = option.value"
            >
              <span class="flex items-center gap-2 font-semibold" :class="option.value ? 'text-amber-800' : 'text-gray-900'">
                <PackageOpen v-if="option.value" class="h-4 w-4" />
                <ShieldCheck v-else class="h-4 w-4" />
                {{ option.title }}
              </span>
              <span class="mt-1 block text-sm text-gray-600">{{ option.description }}</span>
            </button>
          </div>

          <div v-if="form.allow_out_of_stock_items" class="flex gap-3 rounded-md border-2 border-amber-400 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <AlertTriangle class="mt-0.5 h-5 w-5 flex-shrink-0 text-amber-600" />
            <div class="space-y-1">
              <p class="font-bold">Meant to be temporary.</p>
              <p>
                Approving such a wastage takes the item's stock on hand below zero, so it follows
                <strong>Negative Stock on Approval</strong> above:
                {{ form.allow_negative_stock ? 'approvers confirm the items going negative.' : 'while that is off, these wastages cannot be approved.' }}
                Switch this off once the stores' stock is complete in the system.
              </p>
            </div>
          </div>
        </CardContent>
      </Card>

      <div class="flex justify-end">
        <Button :disabled="form.processing" @click="save">
          {{ form.processing ? 'Saving...' : 'Save Changes' }}
        </Button>
      </div>
    </div>

    <PrimeDialog
      v-model:visible="isConfirmOpen"
      modal
      header="Save Wastage Settings?"
      :closable="!form.processing"
      :style="{ width: '34rem' }"
      :breakpoints="{ '641px': '92vw' }"
    >
      <div class="space-y-4 text-sm">
        <p class="text-gray-700">
          Required approval levels for {{ entityLabel }}:
          <strong>{{ approvalLevelLabel }}</strong>
        </p>

        <div v-if="noApproval" class="flex gap-3 rounded-md border-2 border-amber-400 bg-amber-50 px-4 py-3 text-amber-900">
          <AlertTriangle class="mt-0.5 h-5 w-5 flex-shrink-0 text-amber-600" />
          <div class="space-y-1">
            <p class="font-bold uppercase">Wastage approval will be off</p>
            <p>
              A wastage record of {{ entityLabel }} will be posted when the store saves it, with <strong>no approval</strong>.
              Inventory is deducted at once and the record can no longer be edited or cancelled.
            </p>
          </div>
        </div>

        <p v-if="approvalLevelsChanged" class="font-medium text-gray-900">
          This changes the approval levels of {{ entityLabel }} only. Records already waiting for approval stay with their approvers.
        </p>

        <div v-if="form.allow_negative_stock" class="flex gap-3 rounded-md border-2 border-red-400 bg-red-50 px-4 py-3 text-red-900">
          <AlertTriangle class="mt-0.5 h-5 w-5 flex-shrink-0 text-red-600" />
          <div class="space-y-1">
            <p class="font-bold uppercase">Negative stock will be allowed</p>
            <p>
              From now on, wastage approvals can make an item's stock on hand go <strong>below zero</strong> when the store
              does not have enough. Approvers will be warned and must confirm each time.
            </p>
          </div>
        </div>
        <div v-else class="flex gap-3 rounded-md border-2 border-blue-300 bg-blue-50 px-4 py-3 text-blue-900">
          <ShieldCheck class="mt-0.5 h-5 w-5 flex-shrink-0 text-blue-600" />
          <div class="space-y-1">
            <p class="font-bold uppercase">Negative stock will be blocked</p>
            <p>Wastage approvals will stop when any item does not have enough stock on hand.</p>
          </div>
        </div>

        <p v-if="negativeStockChanged" class="font-medium text-gray-900">
          This changes the negative stock setting for every store of {{ entityLabel }}.
        </p>

        <p v-if="outOfStockChanged" class="font-medium text-gray-900">
          Stores of {{ entityLabel }}
          <strong>{{ form.allow_out_of_stock_items ? 'will be able to add out-of-stock items' : 'will add in-stock items only' }}</strong>
          to a wastage record.
        </p>
      </div>

      <template #footer>
        <Button variant="outline" :disabled="form.processing" @click="isConfirmOpen = false">Cancel</Button>
        <Button
          :disabled="form.processing"
          :class="form.allow_negative_stock ? 'bg-red-600 hover:bg-red-700' : ''"
          @click="confirmSave"
        >
          {{ form.processing ? 'Saving...' : 'Yes, save settings' }}
        </Button>
      </template>
    </PrimeDialog>
  </Layout>
</template>
