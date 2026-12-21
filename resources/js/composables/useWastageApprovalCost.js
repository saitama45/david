import { computed } from 'vue';

const peso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });

/**
 * The amounts of a wastage record on its approval pages. A line's Total Cost is its cost times the
 * quantity being approved, not the quantity filed, so it follows the approver's edits.
 *
 * @param lines the page's lines (ref): id, cost and the approved quantity
 * @param approvedQtyKey the quantity that level approves: approverlvl1_qty or approverlvl2_qty
 */
export function useWastageApprovalCost(lines, approvedQtyKey) {
    const amount = (line) => (Number(line?.[approvedQtyKey]) || 0) * (Number(line?.cost) || 0);

    const lineCost = (itemId) => amount(lines.value.find((line) => line.id === itemId));
    const totalCost = computed(() => lines.value.reduce((total, line) => total + amount(line), 0));
    const formatCurrency = (value) => peso.format(Number(value) || 0);

    return { lineCost, totalCost, formatCurrency };
}
