<script setup>
import { ref, reactive, computed, watch, nextTick } from 'vue'
import { useForm, Link, router, usePage } from '@inertiajs/vue3'
import { useConfirm } from 'primevue/useconfirm'
import { useToast } from 'primevue/usetoast'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { Label } from '@/components/ui/label'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { ArrowLeft, Package, AlertTriangle, Calculator, ChevronDown, Plus, Trash2, Image as ImageIcon, CircleCheck } from 'lucide-vue-next'
import axios from 'axios'
import Select from 'primevue/select'
import ItemAutoComplete from '@/components/ItemAutoComplete.vue'
import ImageUpload from '@/components/ImageUpload.vue'
import NegativeStockConfirmDialog from '@/components/wastage/NegativeStockConfirmDialog.vue'
import { useSelectOptions } from '@/composables/useSelectOptions'
import { EVIDENCE_PHOTO_MAX_KB, EVIDENCE_PHOTO_MAX_DIMENSION } from '@/lib/imageCompression'
import { uploadProblem } from '@/lib/uploadLimits'

const props = defineProps({
  branches: Array,
  canViewCost: Boolean,
  // Last date each store closed with a final approved month end count, by store id
  closedThrough: { type: Object, default: () => ({}) },
  // Store and date filled in when opened from an unmarked No Wastage day
  prefill: { type: Object, default: () => ({}) },
  // What the server takes in one save: { max_files, max_file_bytes, max_request_bytes }
  uploadLimits: { type: Object, default: null },
})

// Create branch options using composable
const { options: branchesOptions } = useSelectOptions(props.branches)

const reasonOptions = ref(['Spoilage', 'Wastage', 'Scrap'])

// Initialize confirm and toast services
const confirm = useConfirm()
const toast = useToast()

// Form state
// Local calendar date, so the default and the max match what the user sees.
const todayString = (() => {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
})()

const form = useForm({
  store_branch_id: props.prefill?.store_branch_id ?? '',
  wastage_date: props.prefill?.wastage_date ?? todayString,
  remarks: '',
  cartItems: [],
})

// Wastage Settings of the entity: with no approval, Save Wastage Record posts the record itself
// (stock is deducted at once), so the save is checked against stock before it is sent.
const postsOnSave = computed(() => Boolean(usePage().props.wastageApprovalConfig?.no_approval))
const isCheckingStock = ref(false)
const negativeStockItems = ref([])
const isNegativeStockDialogOpen = ref(false)

// Local state
const selectedAutoCompleteItem = ref(null)
const isLoading = ref(false)
const cartItems = ref([])
const showErrors = ref(false)

// Product details reactive object for item search
const productDetails = reactive({
  id: null,
  inventory_code: null,
  name: null,
  description: null,
  unit_of_measurement: null,
  base_uom: null,
  base_qty: null,
  quantity: null,
  cost: null,
  total_cost: null,
  uom: null,
  stock: 0,
})

// Accordion state management
const openSections = ref({
  wastageDetails: true,
  itemSelection: true,
  summary: true
})

const toggleSection = (section) => {
  openSections.value[section] = !openSections.value[section]
}

// Computed properties
const selectedBranch = computed(() => {
  return props.branches.find(branch => branch.value === form.store_branch_id)
})

// Wastage cannot be dated inside a period the store closed with a final approved month end count
const closedThroughDate = computed(() => props.closedThrough[form.store_branch_id] || null)

const minWastageDate = computed(() => {
  if (!closedThroughDate.value) return undefined
  const [year, month, day] = closedThroughDate.value.split('-').map(Number)
  const next = new Date(year, month - 1, day + 1)
  return `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}-${String(next.getDate()).padStart(2, '0')}`
})

const isWastageDateClosed = computed(() => !!closedThroughDate.value && !!form.wastage_date && form.wastage_date <= closedThroughDate.value)

const closedThroughLabel = computed(() => closedThroughDate.value
  ? new Date(`${closedThroughDate.value}T00:00:00`).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
  : '')

// "No Wastage for the Day": the store states it had no wastage on the Wastage Date, so accounting
// does not wait for a record. The server answers whether the store and date already are, or can be.
const noWastage = reactive({ loading: false, declared: null, problem: null })
const markingNoWastage = ref(false)
let noWastageSeq = 0

const loadNoWastageStatus = async () => {
  const seq = ++noWastageSeq
  noWastage.declared = null
  noWastage.problem = null

  if (!form.store_branch_id || !form.wastage_date || isWastageDateClosed.value) {
    noWastage.loading = false
    return
  }

  noWastage.loading = true
  try {
    const { data } = await axios.get(route('wastage.no-wastage.status'), {
      params: { store_branch_id: form.store_branch_id, wastage_date: form.wastage_date },
    })
    if (seq !== noWastageSeq) return
    noWastage.declared = data.declared
    noWastage.problem = data.problem
  } catch (error) {
    if (seq !== noWastageSeq) return
    noWastage.problem = error.response?.data?.message || 'Could not check this date. Try again.'
  } finally {
    if (seq === noWastageSeq) noWastage.loading = false
  }
}

watch(() => [form.store_branch_id, form.wastage_date], loadNoWastageStatus)

// A store filled in on opening (from an unmarked No Wastage day) is checked straight away.
if (form.store_branch_id) {
  loadNoWastageStatus()
}

const noWastageHint = computed(() => {
  if (!form.store_branch_id) return 'Select a store to mark a day with no wastage.'
  if (isWastageDateClosed.value) return null
  if (noWastage.problem) return noWastage.problem
  if (cartItems.value.length > 0) return 'The cart has items: save them as a wastage record instead.'
  return 'No wastage today? Mark the day so accounting does not follow it up.'
})

const canMarkNoWastage = computed(() => form.store_branch_id
  && form.wastage_date
  && !isWastageDateClosed.value
  && !noWastage.loading
  && !noWastage.declared
  && !noWastage.problem
  && cartItems.value.length === 0
  && !markingNoWastage.value)

// A marked day takes no wastage items: the mark is already saved, and there is nothing else to save.
const isMarkedNoWastage = computed(() => !!noWastage.declared)

// A day marked by mistake is unmarked, after which items can be added.
const unmarkNoWastage = () => {
  if (!isMarkedNoWastage.value || markingNoWastage.value) return

  const store = selectedBranch.value?.label || 'this store'
  confirm.require({
    header: 'Unmark No Wastage',
    message: `Unmark ${store} for ${formatDateLabel(form.wastage_date)}? Do this only if the day was marked by mistake. You can then add the wastage items and save them.`,
    icon: 'pi pi-undo',
    rejectProps: { label: 'Cancel', severity: 'secondary', outlined: true, size: 'small' },
    acceptProps: { label: 'Yes, unmark', severity: 'warn', size: 'small' },
    accept: () => {
      markingNoWastage.value = true
      router.post(route('wastage.no-wastage.unmark'), {
        store_branch_id: form.store_branch_id,
        wastage_date: form.wastage_date,
      }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
          toast.add({ severity: 'success', summary: 'Unmarked', detail: `${store}: you can now record wastage for ${formatDateLabel(form.wastage_date)}.`, life: 4000 })
          loadNoWastageStatus()
        },
        onError: (errors) => {
          toast.add({ severity: 'error', summary: 'Not unmarked', detail: errors.wastage_date || errors.store_branch_id || 'Could not unmark the day.', life: 5000 })
          loadNoWastageStatus()
        },
        onFinish: () => {
          markingNoWastage.value = false
        },
      })
    },
  })
}

const formatDateLabel = (value) => value
  ? new Date(`${value}T00:00:00`).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
  : ''

const markNoWastage = () => {
  if (!canMarkNoWastage.value) return

  const store = selectedBranch.value?.label || 'this store'
  confirm.require({
    header: 'No Wastage for the Day',
    message: `Mark ${store} as having no wastage on ${formatDateLabel(form.wastage_date)}? If wastage turns up later, saving a wastage record for this date replaces the mark.`,
    icon: 'pi pi-check-circle',
    rejectProps: { label: 'Cancel', severity: 'secondary', outlined: true, size: 'small' },
    acceptProps: { label: 'Yes, no wastage', severity: 'success', size: 'small' },
    accept: () => {
      markingNoWastage.value = true
      router.post(route('wastage.no-wastage.store'), {
        store_branch_id: form.store_branch_id,
        wastage_date: form.wastage_date,
      }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
          toast.add({ severity: 'success', summary: 'No Wastage recorded', detail: `${store}: no wastage on ${formatDateLabel(form.wastage_date)}.`, life: 4000 })
          loadNoWastageStatus()
        },
        onError: (errors) => {
          toast.add({ severity: 'error', summary: 'Not recorded', detail: errors.wastage_date || errors.store_branch_id || 'Could not record No Wastage.', life: 5000 })
          loadNoWastageStatus()
        },
        onFinish: () => {
          markingNoWastage.value = false
        },
      })
    },
  })
}

const cartTotalCost = computed(() => {
  return cartItems.value.reduce((total, item) => {
    return total + (parseFloat(item.quantity || 0) * parseFloat(item.cost || 0))
  }, 0)
})

const formattedCartTotal = computed(() => {
  return new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP'
  }).format(cartTotalCost.value)
})

const isFormValid = computed(() => {
  return form.store_branch_id &&
         !isWastageDateClosed.value &&
         !isMarkedNoWastage.value &&
         form.remarks && form.remarks.trim() !== '' &&  // Required remarks
         cartItems.value.length > 0 &&
         cartItems.value.every(item =>
           (item.sap_masterfile_id || item.pos_masterfile_id) &&
           parseFloat(item.quantity) > 0 &&
           parseFloat(item.cost) >= 0 &&
           item.reason &&
           item.images && item.images.length > 0 // Required per-item image
         )
})

const validateAndScroll = () => {
  showErrors.value = true
  
  if (!form.store_branch_id) {
    openSections.value.wastageDetails = true
    nextTick(() => {
      const el = document.querySelector('.p-select')
      el?.scrollIntoView({ behavior: 'smooth', block: 'center' })
    })
    return false
  }

  if (isWastageDateClosed.value || isMarkedNoWastage.value) {
    openSections.value.wastageDetails = true
    nextTick(() => {
      const el = document.getElementById('wastage_date')
      el?.scrollIntoView({ behavior: 'smooth', block: 'center' })
      el?.focus()
    })
    return false
  }

  if (!form.remarks || form.remarks.trim() === '') {
    openSections.value.wastageDetails = true
    nextTick(() => {
      const el = document.getElementById('remarks')
      el?.scrollIntoView({ behavior: 'smooth', block: 'center' })
      el?.focus()
    })
    return false
  }

  if (cartItems.value.length === 0) {
    openSections.value.itemSelection = true
    nextTick(() => {
      const el = document.querySelector('.item-search-container')
      el?.scrollIntoView({ behavior: 'smooth', block: 'center' })
    })
    return false
  }

  // Check each item
  for (let i = 0; i < cartItems.value.length; i++) {
    const item = cartItems.value[i]
    
    if (!(parseFloat(item.quantity) > 0)) {
      openSections.value.itemSelection = true
      nextTick(() => {
        const el = document.getElementById(`item-qty-${item.id}`)
        el?.scrollIntoView({ behavior: 'smooth', block: 'center' })
        el?.focus()
      })
      return false
    }
    
    if (!(item.images && item.images.length > 0)) {
      openSections.value.itemSelection = true
      nextTick(() => {
        const el = document.getElementById(`item-images-${item.id}`)
        el?.scrollIntoView({ behavior: 'smooth', block: 'center' })
      })
      return false
    }
  }

  return true
}

// Computed for summary section
const hasSelectedStore = computed(() => form.store_branch_id)
const cartItemsCount = computed(() => cartItems.value.length)
const isCartEmpty = computed(() => cartItems.value.length === 0)

// Handler for auto-complete item selection
const handleAutoCompleteItemSelect = (item) => {
  if (!item) {
    Object.keys(productDetails).forEach((key) => {
      productDetails[key] = null
    })
    selectedAutoCompleteItem.value = null
    return
  }

  // Directly populate productDetails from the auto-complete selection
  productDetails.id = item.id
  productDetails.inventory_code = String(item.item_code)
  productDetails.description = item.description || 'No description'
  productDetails.unit_of_measurement = item.alt_uom || item.uom
  productDetails.cost = Number(item.cost_per_quantity || 1.0)
  productDetails.uom = item.uom
  productDetails.stock = item.stock || 0

  // Set the selected item for reference
  selectedAutoCompleteItem.value = item
}

// Cart management functions
// The cart line of an item picked from the search
const cartLineFor = (item, id) => {
  // A POS item is valued by the server (a Sub-Prep at its Supplier Items cost, a finished good at the
  // total cost of its BOM), 0 when it has none; any other item with no cost counts as 1.
  const isPosItem = Boolean(item.pos_masterfile_id)
  const cost = isPosItem ? Number(item.cost_per_quantity || 0) : Number(item.cost_per_quantity || 1.0)

  return {
    id, // unique client-side ID
    // A line is a SAP item or - a Sub-Prep or a finished good - a POS item, never both.
    sap_masterfile_id: isPosItem ? null : item.id,
    pos_masterfile_id: isPosItem ? item.pos_masterfile_id : null,
    pos_item_type: isPosItem ? (item.pos_item_type || 'Sub-Prep') : null,
    item_code: item.item_code,
    description: item.description || 'No description',
    quantity: 1,
    cost,
    uom: item.alt_uom || item.uom,
    total_cost: cost,
    reason: 'Spoilage',
    images: [], // Per-item images
    recipe_note: isPosItem ? `${item.pos_item_type || 'Sub-Prep'}: its raw materials are deducted on approval` : null,
  }
}

// Whether a cart line already holds the item picked in the search
const isSameItem = (line, item) => (item.pos_masterfile_id
  ? line.pos_masterfile_id === item.pos_masterfile_id
  : line.sap_masterfile_id === item.id)

const addToCart = () => {
  if (!selectedAutoCompleteItem.value || isMarkedNoWastage.value) {
    return
  }

  // Check if item already exists in cart
  const existingItem = cartItems.value.find(item => isSameItem(item, selectedAutoCompleteItem.value))

  if (existingItem) {
    alert('This item is already in the cart. You can update the quantity there.')
    return
  }

  // Newest item goes on top of the cart
  cartItems.value.unshift(cartLineFor(selectedAutoCompleteItem.value, Date.now()))

  // Clear selected item
  selectedAutoCompleteItem.value = null
  Object.keys(productDetails).forEach((key) => {
    productDetails[key] = null
  })
}

const removeFromCart = (itemId) => {
  const index = cartItems.value.findIndex(item => item.id === itemId)
  if (index > -1) {
    cartItems.value.splice(index, 1)
  }
}

const updateCartItemQuantity = (itemId, quantity) => {
  const item = cartItems.value.find(item => item.id === itemId)
  if (item) {
    item.quantity = parseFloat(quantity) || 0
    item.total_cost = item.quantity * item.cost
  }
}

const clearCart = () => {
  cartItems.value = []
}

// Methods
const performSubmit = (confirmNegativeStock = false) => {
  // The store saw the items going below zero and confirmed them (no-approval saves only)
  form.transform((data) => ({ ...data, confirm_negative_stock: confirmNegativeStock ? 1 : 0 }))

  // Submit with Inertia's form object directly
  // Inertia handles nested files automatically when using useForm
  form.cartItems = cartItems.value.map(item => ({
    ...(item.pos_masterfile_id ? { pos_masterfile_id: item.pos_masterfile_id } : { sap_masterfile_id: item.sap_masterfile_id }),
    quantity: parseFloat(item.quantity),
    cost: parseFloat(item.cost),
    reason: item.reason,
    images: item.images, // File objects
  }))

  form.post(route('wastage.store'), {
    forceFormData: true, // Ensure multipart/form-data is used for files
    onFinish: () => {
      isNegativeStockDialogOpen.value = false
    },
    onSuccess: () => {
      // Clear cart and reset form
      clearCart()
      resetForm()
      // Show success toast
      toast.add({
        severity: "success",
        summary: "Success",
        detail: "Wastage record saved successfully!",
        life: 3000,
      })
    },
    onError: (errors) => {
      console.error('Form validation errors:', errors)
      
      // Extract error messages for better visibility
      const errorMsg = Object.values(errors).flat().join(' ')
      
      // Show error toast
      toast.add({
        severity: "error",
        summary: "Error",
        detail: errorMsg || "Failed to save wastage record. Please check the form.",
        life: 5000,
      })
    }
  })
}

const submit = () => {
  if (isMarkedNoWastage.value) {
    validateAndScroll()
    toast.add({
      severity: "info",
      summary: "Marked No Wastage",
      detail: "This day is marked No Wastage, so there is nothing to save. Unmark it under the Wastage Date to record wastage.",
      life: 5000,
    })
    return
  }

  if (!validateAndScroll()) {
    toast.add({
      severity: "error",
      summary: "Validation Error",
      detail: "Please check the form for missing required fields.",
      life: 3000,
    })
    return
  }

  // A save too large for the server never reaches the app: the browser shows a bare
  // "413 Request Entity Too Large" page instead. Say so here, before anything is sent.
  const photoProblem = uploadProblem(cartItems.value.flatMap(item => item.images || []), props.uploadLimits)
  if (photoProblem) {
    toast.add({
      severity: "error",
      summary: "Too many or too large photos",
      detail: photoProblem,
      life: 12000,
    })
    return
  }

  if (postsOnSave.value) {
    checkStockThenSave()
    return
  }

  confirmSave('Are you sure you want to save this wastage record?', 'Confirm Save')
}

// A record posted as it is saved: ask the server what the save does to stock before any photo is sent
const checkStockThenSave = async () => {
  let check

  isCheckingStock.value = true
  try {
    const { data } = await axios.post(route('wastage.stock-check'), {
      store_branch_id: form.store_branch_id,
      cartItems: cartItems.value.map(item => ({
        ...(item.pos_masterfile_id ? { pos_masterfile_id: item.pos_masterfile_id } : { sap_masterfile_id: item.sap_masterfile_id }),
        quantity: parseFloat(item.quantity),
        cost: parseFloat(item.cost),
        reason: item.reason,
      })),
    })
    check = data
  } catch (error) {
    toast.add({
      severity: "error",
      summary: "Stock not checked",
      detail: error.response?.data?.message || "The stock of this record could not be checked. Please try again.",
      life: 6000,
    })
    return
  } finally {
    isCheckingStock.value = false
  }

  // Approval was switched back on since the page opened: an ordinary save
  if (!check.posts_on_save) {
    confirmSave('Are you sure you want to save this wastage record?', 'Confirm Save')
    return
  }

  if (check.blocked?.length) {
    toast.add({
      severity: "error",
      summary: "Cannot save this wastage record",
      detail: check.blocked.map(item => item.message).filter(Boolean).join(' '),
      life: 12000,
    })
    return
  }

  // Items without enough stock get their own dialog, which names them and what their SOH becomes
  if (check.negative?.length) {
    negativeStockItems.value = check.negative
    isNegativeStockDialogOpen.value = true
    return
  }

  confirmSave(
    'Wastage needs no approval here. Saving posts this record at once: its stock is deducted and it can no longer be edited. Save it?',
    'Save and Post'
  )
}

const confirmSave = (message, header) => {
  // Show confirmation dialog
  confirm.require({
    message,
    header,
    icon: 'pi pi-exclamation-triangle',
    rejectProps: {
      label: 'No',
      severity: 'danger',
      outlined: true,
      size: 'small'
    },
    acceptProps: {
      label: 'Yes',
      severity: 'success',
      size: 'small'
    },
    accept: () => {
      // Proceed with form submission
      performSubmit()
    },
    reject: () => {
      // User cancelled - do nothing
    }
  })
}

const resetForm = () => {
  form.reset()
  clearCart()
  selectedAutoCompleteItem.value = null
  Object.keys(productDetails).forEach((key) => {
    productDetails[key] = null
  })
}

const cancel = () => {
  router.get(route('wastage.index'))
}

const getSelectedBranchName = () => {
  return selectedBranch.value?.label || 'Select a store'
}

// Format functions
const formatNumber = (value) => {
  if (!value) return '0'
  return parseFloat(value).toFixed(2)
}

const formatCurrency = (amount) => {
  if (!amount) return '₱0.00'
  return new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP'
  }).format(amount)
}

const handleReasonBlur = (item) => {
  if (!item.reason || item.reason.trim() === '') {
    item.reason = 'Spoilage'
  }
}

// No longer needed - "Others" option removed from reason dropdown

</script>

<template>
  <Layout heading="Create Wastage Record">
    <template #header-actions>
      <Button variant="outline" @click="cancel">
        <ArrowLeft class="w-4 h-4 mr-2" />
        Back to Records
      </Button>
    </template>

    <!-- Accordion-style Form Sections -->
    <div class="space-y-4">
      <!-- Wastage Details Section -->
      <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
        <!-- Section Header -->
        <button
          @click="toggleSection('wastageDetails')"
          class="w-full px-4 sm:px-6 py-4 bg-gradient-to-r from-blue-50 to-blue-100 border-b border-blue-200 flex items-center justify-between text-left hover:from-blue-100 hover:to-blue-200 transition-colors"
        >
          <div class="flex items-center gap-3">
            <div class="p-2 bg-blue-600 rounded-lg">
              <Package class="w-5 h-5 text-white" />
            </div>
            <div>
              <h2 class="text-lg font-semibold text-gray-900">Wastage Details</h2>
              <p class="text-sm text-gray-600">Basic wastage information</p>
            </div>
          </div>
          <ChevronDown
            :class="['w-5 h-5 text-gray-600 transition-transform duration-200', { 'rotate-180': openSections.wastageDetails }]"
          />
        </button>

        <!-- Section Content -->
        <div v-show="openSections.wastageDetails" class="px-4 sm:px-6 py-4">
          <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <!-- Store Branch -->
            <div class="space-y-2">
              <Label for="store_branch_id">Store Branch *</Label>
              <Select
                v-model="form.store_branch_id"
                filter
                placeholder="Select a store branch"
                :options="branchesOptions"
                optionLabel="label"
                optionValue="value"
                class="w-full"
                :class="{ 'border-red-500': showErrors && !form.store_branch_id }"
              />
              <p v-if="form.errors.store_branch_id" class="text-sm text-red-600">
                {{ form.errors.store_branch_id }}
              </p>
            </div>

            <!-- Wastage Date -->
            <div class="space-y-2">
              <Label for="wastage_date">Wastage Date *</Label>
              <Input
                id="wastage_date"
                v-model="form.wastage_date"
                type="date"
                :min="minWastageDate"
                :max="todayString"
                :class="{ 'border-red-500': form.errors.wastage_date || isWastageDateClosed || (showErrors && !form.wastage_date) }"
                required
              />
              <p class="text-xs text-gray-500">The day the wastage happened. Record it within 1 working day.</p>
              <p v-if="closedThroughDate" :class="['text-xs', isWastageDateClosed ? 'text-red-600' : 'text-gray-500']">
                Dates up to {{ closedThroughLabel }} are closed: the month end count of this store is final approved.
              </p>
              <p v-if="form.errors.wastage_date" class="text-sm text-red-600">
                {{ form.errors.wastage_date }}
              </p>

              <!-- No Wastage for the Day -->
              <div class="pt-1">
                <div
                  v-if="noWastage.declared"
                  class="flex items-start gap-2 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm text-emerald-800"
                >
                  <CircleCheck class="mt-0.5 h-4 w-4 flex-shrink-0" />
                  <div class="flex-1">
                    <p class="font-semibold">Marked No Wastage for this day</p>
                    <p class="text-xs">
                      By {{ noWastage.declared.by }} on {{ noWastage.declared.at }}. It is already saved: no wastage items can be recorded for this day.
                    </p>
                    <p class="mt-2 text-xs">
                      Marked by mistake?
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        class="ml-1 h-7 border-amber-500 bg-white px-2 text-amber-700 hover:bg-amber-50 hover:text-amber-800"
                        :disabled="markingNoWastage"
                        @click="unmarkNoWastage"
                      >
                        {{ markingNoWastage ? 'Unmarking...' : 'Unmark' }}
                      </Button>
                    </p>
                  </div>
                </div>
                <template v-else>
                  <Button
                    type="button"
                    variant="outline"
                    class="border-emerald-500 text-emerald-700 hover:bg-emerald-50 hover:text-emerald-800"
                    :disabled="!canMarkNoWastage"
                    @click="markNoWastage"
                  >
                    <CircleCheck class="w-4 h-4 mr-2" />
                    {{ markingNoWastage ? 'Saving...' : 'No Wastage for the Day' }}
                  </Button>
                  <p v-if="noWastageHint" class="mt-1 text-xs text-gray-500">{{ noWastageHint }}</p>
                </template>
              </div>
            </div>

            <!-- Remarks -->
            <div class="space-y-2 md:col-span-2">
              <Label for="remarks">Remarks *</Label>
              <Textarea
                id="remarks"
                v-model="form.remarks"
                rows="3"
                placeholder="Enter remarks"
                :class="{ 'border-red-500': form.errors.remarks || (showErrors && !form.remarks) }"
                required
              />
              <p v-if="form.errors.remarks" class="text-sm text-red-600">
                {{ form.errors.remarks }}
              </p>
            </div>

          </div>
        </div>
      </div>

      <!-- Item Selection Section -->
      <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
        <!-- Section Header -->
        <button
          @click="toggleSection('itemSelection')"
          class="w-full px-4 sm:px-6 py-4 bg-gradient-to-r from-green-50 to-green-100 border-b border-green-200 flex items-center justify-between text-left hover:from-green-100 hover:to-green-200 transition-colors"
        >
          <div class="flex items-center gap-3">
            <div class="p-2 bg-green-600 rounded-lg">
              <Plus class="w-5 h-5 text-white" />
            </div>
            <div>
              <h3 class="text-lg font-semibold text-gray-900">Item Selection & Cart</h3>
              <p class="text-sm text-gray-600">Search items and add to cart ({{ cartItemsCount }} items)</p>
            </div>
          </div>
          <ChevronDown
            :class="['w-5 h-5 text-gray-600 transition-transform duration-200', { 'rotate-180': openSections.itemSelection }]"
          />
        </button>

        <!-- Section Content -->
        <div v-show="openSections.itemSelection" class="px-4 sm:px-6 py-4">
          <div v-if="!hasSelectedStore" class="mb-4">
            <Alert class="border-yellow-200 bg-yellow-50">
              <AlertTriangle class="w-4 h-4 text-yellow-600" />
              <AlertDescription class="text-yellow-800">
                Please select a store branch first to search for items.
              </AlertDescription>
            </Alert>
          </div>

          <div v-if="isMarkedNoWastage" class="mb-4">
            <Alert class="border-emerald-300 bg-emerald-50">
              <CircleCheck class="w-4 h-4 text-emerald-600" />
              <AlertDescription class="text-emerald-800">
                This day is marked No Wastage for {{ getSelectedBranchName() }}, so no items can be added.
                Unmark it under the Wastage Date if it was marked by mistake.
              </AlertDescription>
            </Alert>
          </div>

          <!-- Item Search and Add -->
          <div class="grid grid-cols-1 md:grid-cols-12 gap-4 mb-6 item-search-container">
            <!-- Item Search -->
            <div class="space-y-2 md:col-span-8">
              <Label class="text-sm font-medium text-gray-700">Search Items *</Label>
              <ItemAutoComplete
                v-model="selectedAutoCompleteItem"
                :sending-store-id="parseInt(form.store_branch_id)"
                search-route="wastage.items.search"
                placeholder="Type an item, a Sub-Prep or a finished good, at least 3 characters..."
                no-results-label="items, Sub-Preps or finished goods"
                :dropdown-max-width="480"
                :disabled="!form.store_branch_id || isLoading || isMarkedNoWastage"
                @item-selected="handleAutoCompleteItemSelect"
              />
              <p class="text-xs text-gray-500">
                Search by item code or item name. A Sub-Prep or a finished good is found by its POS code or name and is added as itself; its raw materials are deducted on approval.
              </p>
            </div>

            <!-- Add to Cart Button -->
            <div class="space-y-2 md:col-span-4 flex items-end">
              <Button
                @click="addToCart"
                :disabled="!selectedAutoCompleteItem || !form.store_branch_id || isMarkedNoWastage"
                class="w-full h-10 bg-green-600 hover:bg-green-700"
              >
                <Plus class="w-4 h-4 mr-2" />
                Add Items
              </Button>
            </div>
          </div>

          <!-- Selected Item Details -->
          <div v-if="selectedAutoCompleteItem" class="mb-6 grid grid-cols-1 md:grid-cols-3 gap-4 text-sm bg-blue-50 p-3 rounded-lg">
            <div>
              <span class="text-gray-600">Item Code:</span>
              <div class="font-medium">{{ selectedAutoCompleteItem.item_code }}</div>
            </div>
            <div>
              <span class="text-gray-600">Description:</span>
              <div class="font-medium">{{ selectedAutoCompleteItem.description || 'No description' }}</div>
            </div>
            <div>
              <span class="text-gray-600">UoM:</span>
              <div class="font-medium">{{ productDetails.unit_of_measurement }}</div>
            </div>
          </div>

          <!-- Cart Items Table -->
          <div v-if="cartItems.length > 0" class="space-y-4">
            <div class="flex items-center justify-between">
              <h4 class="text-md font-semibold text-gray-900">Cart Items</h4>
              <Button variant="outline" size="sm" @click="clearCart">
                Clear Cart
              </Button>
            </div>

            <div class="border rounded-lg overflow-x-auto">
              <table class="w-full">
                <thead class="bg-gray-50">
                  <tr>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Item</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Reason</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Evidence *</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">UoM</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Quantity</th>
                    <th v-if="canViewCost" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Cost</th>
                    <th v-if="canViewCost" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Total</th>
                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase">Action</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-200">
                  <tr v-for="(item, index) in cartItems" :key="item.id" class="hover:bg-gray-50 bg-white">
                    <td class="px-4 py-3">
                      <div>
                        <div class="font-medium text-gray-900">
                          {{ item.item_code }}
                          <span v-if="item.pos_masterfile_id" class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold text-amber-800">{{ item.pos_item_type || 'Sub-Prep' }}</span>
                        </div>
                        <div class="text-sm text-gray-500">{{ item.description }}</div>
                        <div v-if="item.recipe_note" class="text-xs text-amber-700">{{ item.recipe_note }}</div>
                      </div>
                    </td>
                    <td class="px-4 py-3" style="min-width: 170px;">
                      <Select
                        v-model="item.reason"
                        :options="reasonOptions"
                        class="w-full"
                        @blur="handleReasonBlur(item)"
                      />
                    </td>
                    <td class="px-4 py-3" style="min-width: 150px;">
                      <div :id="`item-images-${item.id}`">
                        <ImageUpload
                          v-model="item.images"
                          compact
                          :disabled="form.processing"
                          multiple
                          required
                          :target-size-kb="EVIDENCE_PHOTO_MAX_KB"
                          :max-dimension="EVIDENCE_PHOTO_MAX_DIMENSION"
                          :has-error="showErrors && !(item.images && item.images.length > 0)"
                        />
                        <p v-if="form.errors[`cartItems.${index}.images`]" class="text-xs text-red-600 mt-1">
                          {{ form.errors[`cartItems.${index}.images`] }}
                        </p>
                      </div>
                    </td>
                    <td class="px-4 py-3">
                      <div class="text-sm text-gray-900">{{ item.uom }}</div>
                    </td>
                    <td class="px-4 py-3">
                      <Input
                        :id="`item-qty-${item.id}`"
                        type="number"
                        v-model="item.quantity"
                        @input="updateCartItemQuantity(item.id, $event.target.value)"
                        step="0.001"
                        min="0.001"
                        class="w-24 h-8 text-sm"
                        :class="{ 'border-red-500': showErrors && !(parseFloat(item.quantity) > 0) }"
                      />
                    </td>
                    <td v-if="canViewCost" class="px-4 py-3">
                      <Input
                        type="number"
                        v-model="item.cost"
                        step="0.01"
                        min="0"
                        class="w-24 h-8 text-sm bg-gray-100"
                        readonly
                      />
                    </td>
                    <td v-if="canViewCost" class="px-4 py-3">
                      <div class="text-sm font-medium text-gray-900">
                        {{ formatCurrency(item.total_cost) }}
                      </div>
                    </td>
                    <td class="px-4 py-3 text-center">
                      <Button
                        variant="ghost"
                        size="sm"
                        @click="removeFromCart(item.id)"
                        class="text-red-600 hover:text-red-700 hover:bg-red-50"
                      >
                        <Trash2 class="w-4 h-4" />
                      </Button>
                    </td>
                  </tr>
                </tbody>
                <tfoot class="bg-gray-50" v-if="canViewCost">
                  <tr>
                    <td colspan="6" class="px-4 py-3 text-right font-medium text-gray-900">
                      Cart Total:
                    </td>
                    <td colspan="2" class="px-4 py-3 font-bold text-green-600">
                      {{ formattedCartTotal }}
                    </td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </div>

          <!-- Empty Cart Message -->
          <div v-else class="text-center py-8 border-2 border-dashed border-gray-300 rounded-lg">
            <div class="text-gray-500">
              <Package class="w-12 h-12 mx-auto mb-4 text-gray-400" />
              <h3 class="text-lg font-medium mb-2">No items in cart</h3>
              <p class="text-sm">Search for items above and add them to the cart to continue.</p>
            </div>
          </div>
        </div>
      </div>

      <!-- Summary Section -->
      <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
        <!-- Section Header -->
        <button
          @click="toggleSection('summary')"
          class="w-full px-4 sm:px-6 py-4 bg-gradient-to-r from-purple-50 to-purple-100 border-b border-purple-200 flex items-center justify-between text-left hover:from-purple-100 hover:to-purple-200 transition-colors"
        >
          <div class="flex items-center gap-3">
            <div class="p-2 bg-purple-600 rounded-lg">
              <Calculator class="w-5 h-5 text-white" />
            </div>
            <div>
              <h3 class="text-lg font-semibold text-gray-900">Summary & Submit</h3>
              <p class="text-sm text-gray-600">Review and create wastage record</p>
            </div>
          </div>
          <ChevronDown
            :class="['w-5 h-5 text-gray-600 transition-transform duration-200', { 'rotate-180': openSections.summary }]"
          />
        </button>

        <!-- Section Content -->
        <div v-show="openSections.summary" class="px-4 sm:px-6 py-4">
          <!-- Cart Summary Display -->
          <div v-if="!isCartEmpty" class="bg-blue-50 p-4 rounded-lg mb-4">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
              <div class="text-center">
                <div class="text-2xl font-bold text-blue-600">{{ cartItemsCount }}</div>
                <div class="text-sm text-gray-600">Items in Cart</div>
              </div>
              <div class="text-center" v-if="canViewCost">
                <div class="text-2xl font-bold text-green-600">{{ formattedCartTotal }}</div>
                <div class="text-sm text-gray-600">Total Cost</div>
              </div>
              <div class="text-center">
                <div class="text-lg font-semibold text-purple-600">{{ getSelectedBranchName() }}</div>
                <div class="text-sm text-gray-600">Store Branch</div>
              </div>
            </div>
          </div>

          <!-- A marked day: the mark is already saved, nothing else to save -->
          <Alert v-if="isMarkedNoWastage" class="mb-4 border-emerald-300 bg-emerald-50">
            <CircleCheck class="h-4 w-4 text-emerald-600" />
            <AlertDescription class="text-emerald-800">
              This day is already saved as No Wastage. There is nothing else to save.
              <span v-if="!isCartEmpty">Clear the cart, or unmark the day to save these items.</span>
            </AlertDescription>
          </Alert>

          <!-- Empty Cart Alert -->
          <Alert v-else-if="isCartEmpty" class="mb-4 border-yellow-200 bg-yellow-50">
            <AlertTriangle class="h-4 w-4 text-yellow-600" />
            <AlertDescription class="text-yellow-800">
              Please add at least one item to the cart before saving.
            </AlertDescription>
          </Alert>

          <!-- Validation Alert -->
          <Alert v-else-if="!isFormValid" class="mb-4">
            <AlertTriangle class="h-4 w-4 text-yellow-600" />
            <AlertDescription class="text-yellow-800">
              Please fill in all required fields and ensure all items have valid quantities, costs, and at least one image attached per item.
            </AlertDescription>
          </Alert>

          <!-- No approval: the save is the final step -->
          <Alert v-if="postsOnSave" class="mb-4 border-amber-300 bg-amber-50">
            <AlertTriangle class="h-4 w-4 text-amber-600" />
            <AlertDescription class="text-amber-900">
              Wastage needs no approval here. Save Wastage Record posts this record at once: its stock is deducted and it can no longer be edited.
            </AlertDescription>
          </Alert>

          <!-- Action Buttons -->
          <div class="flex flex-col sm:flex-row gap-3">
            <Button
              @click="submit"
              :disabled="form.processing || isCheckingStock || isMarkedNoWastage"
              class="flex-1"
              size="lg"
            >
              <Calculator class="w-4 h-4 mr-2" />
              {{ form.processing ? 'Saving...' : (isCheckingStock ? 'Checking stock...' : 'Save Wastage Record') }}
            </Button>
          </div>
        </div>
      </div>
    </div>

    <NegativeStockConfirmDialog
      v-model:visible="isNegativeStockDialogOpen"
      mode="save"
      :items="negativeStockItems"
      :processing="form.processing"
      @confirm="performSubmit(true)"
    />
  </Layout>
</template>

<style scoped>
/* Custom styles for better responsive design */
.grid-cols-1 {
  grid-template-columns: 1fr;
}

@media (min-width: 768px) {
  .grid-cols-1.md\:grid-cols-2 {
    grid-template-columns: repeat(2, 1fr);
  }

  .md\:col-span-2 {
    grid-column: span 2;
  }

  .md\:col-span-3 {
    grid-column: span 3;
  }
}

@media (min-width: 1024px) {
  .md\:col-span-3 {
    grid-template-columns: repeat(3, 1fr);
  }
}

/* Accordion transitions */
.transition-colors {
  transition-property: background-color, border-color;
  transition-timing-function: cubic-bezier(0.4, 0, 0.2, 1);
  transition-duration: 200ms;
}

.transition-transform {
  transition-property: transform;
  transition-timing-function: cubic-bezier(0.4, 0, 0.2, 1);
  transition-duration: 200ms;
}

.rotate-180 {
  transform: rotate(180deg);
}
</style>
