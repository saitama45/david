import test from 'node:test';
import assert from 'node:assert/strict';
import { ref } from 'vue';
import { useWastageApprovalCost } from '../resources/js/composables/useWastageApprovalCost.js';

// The server sends quantities and costs as text ("95.000", "0.89").
const lines = () => ref([
    { id: 1, wastage_qty: '95.000', approverlvl1_qty: '95.000', approverlvl2_qty: '40.000', cost: '0.89' },
    { id: 2, wastage_qty: '2.000', approverlvl1_qty: '2.000', approverlvl2_qty: '2.000', cost: '150.50' },
]);

test('a line costs its unit cost times the quantity its level approves', () => {
    const level1 = useWastageApprovalCost(lines(), 'approverlvl1_qty');
    const level2 = useWastageApprovalCost(lines(), 'approverlvl2_qty');

    assert.equal(level1.formatCurrency(level1.lineCost(1)), '₱84.55');
    assert.equal(level1.formatCurrency(level1.totalCost.value), '₱385.55');
    assert.equal(level2.formatCurrency(level2.lineCost(1)), '₱35.60');
    assert.equal(level2.formatCurrency(level2.totalCost.value), '₱336.60');
});

test('the amounts follow the approver editing a quantity', () => {
    const items = lines();
    const { lineCost, totalCost } = useWastageApprovalCost(items, 'approverlvl1_qty');

    items.value[1].approverlvl1_qty = 1;

    assert.equal(lineCost(2), 150.5);
    assert.equal(totalCost.value.toFixed(2), '235.05');
});

test('a line with no cost, or that is not there, amounts to nothing', () => {
    const { lineCost, totalCost, formatCurrency } = useWastageApprovalCost(ref([{ id: 1, approverlvl1_qty: '3.000', cost: null }]), 'approverlvl1_qty');

    assert.equal(lineCost(1), 0);
    assert.equal(lineCost(99), 0);
    assert.equal(formatCurrency(totalCost.value), '₱0.00');
});
