<?php
/**
 * "Record Payment" dialog, shared by invoices.php and invoice_view.php.
 * Opened by any .js-record-payment button carrying data-id, data-number, data-total, data-paid and data-balance.
 */
?>
<style>
.pay-modal-backdrop{position:fixed;inset:0;background:rgba(15,23,42,.55);display:none;align-items:center;justify-content:center;z-index:250;padding:20px}
.pay-modal-backdrop.show{display:flex}
.pay-modal{width:100%;max-width:620px;max-height:100%;overflow:auto;background:#fff;border-radius:16px;box-shadow:0 25px 70px rgba(0,0,0,.22)}
.pay-modal-header,.pay-modal-footer{padding:16px 20px;display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.pay-modal-header{justify-content:space-between;border-bottom:1px solid #e5e7eb}
.pay-modal-footer{justify-content:flex-end;border-top:1px solid #e5e7eb}
.pay-modal-title{margin:0;font-size:1.05rem;font-weight:700;color:#111827}
.pay-modal-close{border:0;background:transparent;font-size:18px;cursor:pointer;color:#6b7280}
.pay-modal-body{padding:20px}
.pay-modal-summary{background:#f8fafc;border:1px solid #e5e7eb;border-radius:12px;padding:14px 16px;margin-bottom:16px;display:grid;gap:6px}
.pay-modal-hint{display:block;margin-top:6px;color:#6b7280}
.pay-modal-hint.error{color:#b91c1c}
</style>

<div id="paymentModalBackdrop" class="pay-modal-backdrop no-print" data-currency="<?= h($cfg['currency_symbol'] ?? 'UGX ') ?>">
    <div class="pay-modal" role="dialog" aria-modal="true" aria-labelledby="paymentModalTitle">
        <div class="pay-modal-header">
            <h3 class="pay-modal-title" id="paymentModalTitle">
                <i class="fas fa-money-check-alt" style="margin-right:8px;color:var(--gold)"></i>
                Record Payment
            </h3>
            <button type="button" class="pay-modal-close" id="paymentModalClose" aria-label="Close">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <div class="pay-modal-body">
            <div class="pay-modal-summary">
                <div>Invoice: <strong id="modalInvoiceNumber">-</strong></div>
                <div>Invoice total: <strong id="modalInvoiceTotal">-</strong></div>
                <div>Already paid: <strong id="modalInvoicePaid">-</strong></div>
                <div>Balance due: <strong id="modalInvoiceBalance">-</strong></div>
            </div>

            <div class="form-grid" style="gap:14px">
                <div class="form-group">
                    <label for="pay-amount">Amount Paid</label>
                    <input type="number" id="pay-amount" min="0.01" step="0.01" aria-describedby="pay-hint">
                    <small class="pay-modal-hint" id="pay-hint" aria-live="polite"></small>
                </div>

                <div class="form-group">
                    <label for="pay-date">Payment Date</label>
                    <input type="date" id="pay-date">
                </div>

                <div class="form-group">
                    <label for="pay-method">Payment Method</label>
                    <select id="pay-method">
                        <option value="cash">Cash</option>
                        <option value="bank_transfer">Bank Transfer</option>
                        <option value="mobile_money">Mobile Money</option>
                        <option value="cheque">Cheque</option>
                        <option value="card">Card</option>
                        <option value="other">Other</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="pay-ref">Reference / Transaction ID</label>
                    <input type="text" id="pay-ref" placeholder="Optional reference number">
                </div>

                <div class="form-group" style="grid-column:1/-1">
                    <label for="pay-notes">Notes</label>
                    <textarea id="pay-notes" rows="3" placeholder="Payment notes..."></textarea>
                </div>
            </div>
        </div>

        <div class="pay-modal-footer">
            <button type="button" class="btn btn-ghost" id="paymentModalCancel">
                <i class="fas fa-times"></i>
                Cancel
            </button>
            <button type="button" class="btn btn-primary" id="confirmPayBtn">
                <i class="fas fa-check"></i>
                Confirm Payment
            </button>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const $ = id => document.getElementById(id);
    const backdrop = $('paymentModalBackdrop');
    const amountInput = $('pay-amount');
    const hint = $('pay-hint');
    const confirmBtn = $('confirmPayBtn');
    const currency = backdrop.dataset.currency.trim();
    const money = value => currency + ' ' + Number(value).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const cents = value => Math.round(Number(value) * 100);

    let invoiceId = 0;
    let balance = 0;

    // Updates the hint; returns an error message, or '' when the amount can be recorded.
    function checkAmount() {
        const amount = cents(amountInput.value || 0);
        let error = '';
        if (!(amount > 0)) error = 'Enter an amount greater than zero.';
        else if (amount > cents(balance)) error = 'Amount is more than the balance due of ' + money(balance) + '.';

        const left = (cents(balance) - amount) / 100;
        hint.classList.toggle('error', error !== '');
        hint.textContent = error || (left > 0
            ? 'Partial payment. Balance after this: ' + money(left)
            : 'Pays the invoice in full.');
        return error;
    }

    function openPayment(data) {
        invoiceId = Number(data.id);
        balance = Number(data.balance);
        $('modalInvoiceNumber').textContent = data.number;
        $('modalInvoiceTotal').textContent = money(data.total);
        $('modalInvoicePaid').textContent = money(data.paid);
        $('modalInvoiceBalance').textContent = money(balance);

        amountInput.value = balance.toFixed(2);
        amountInput.max = balance.toFixed(2);
        const now = new Date();
        $('pay-date').value = [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-');
        $('pay-method').value = 'cash';
        $('pay-ref').value = '';
        $('pay-notes').value = '';
        checkAmount();

        backdrop.classList.add('show');
        document.body.style.overflow = 'hidden';
        amountInput.focus();
        amountInput.select();
    }

    function closePayment() {
        backdrop.classList.remove('show');
        document.body.style.overflow = '';
    }

    document.querySelectorAll('.js-record-payment').forEach(btn => btn.addEventListener('click', () => openPayment(btn.dataset)));
    amountInput.addEventListener('input', checkAmount);
    $('paymentModalClose').addEventListener('click', closePayment);
    $('paymentModalCancel').addEventListener('click', closePayment);
    backdrop.addEventListener('click', e => { if (e.target === backdrop) closePayment(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && backdrop.classList.contains('show')) closePayment(); });

    confirmBtn.addEventListener('click', async function () {
        const error = checkAmount();
        if (error) {
            amountInput.focus();
            return;
        }
        if (!$('pay-date').value) {
            showToast('Select payment date.', 'error');
            $('pay-date').focus();
            return;
        }

        const originalHtml = confirmBtn.innerHTML;
        confirmBtn.disabled = true;
        confirmBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';

        try {
            const data = await api('api/payments.php', {
                method: 'POST',
                body: JSON.stringify({
                    invoice_id: invoiceId,
                    amount_paid: cents(amountInput.value) / 100,
                    payment_date: $('pay-date').value,
                    payment_method: $('pay-method').value,
                    reference: $('pay-ref').value,
                    notes: $('pay-notes').value
                })
            });
            if (!data.success) throw new Error(data.error || 'Failed to record payment');

            // Keep the button disabled while the receipt loads so the payment cannot be sent twice.
            showToast(data.message || 'Payment recorded successfully');
            window.location.href = 'receipt_view.php?id=' + encodeURIComponent(data.receipt_id);
        } catch (err) {
            console.error(err);
            hint.classList.add('error');
            hint.textContent = err.message || 'Payment failed.';
            confirmBtn.disabled = false;
            confirmBtn.innerHTML = originalHtml;
        }
    });
});
</script>
