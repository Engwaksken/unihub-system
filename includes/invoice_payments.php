<?php
declare(strict_types=1);

/**
 * Shared rules for invoices paid in one or more instalments.
 * Every payment is a row in `receipts`; paid totals and balances are always derived from those rows.
 */

const INVOICE_CLOSED_STATUSES = ['cancelled', 'void'];

/** Paid amount, balance and whether another payment can be recorded. */
function invoicePaymentSummary(float $total, float $paid, ?string $status): array
{
    $status = strtolower(trim((string)$status));
    $total  = round($total, 2);
    $paid   = round($paid, 2);
    $closed = in_array($status, INVOICE_CLOSED_STATUSES, true);

    // Invoices marked paid without any receipt count as fully paid.
    if ($status === 'paid') {
        $paid = max($paid, $total);
    }
    $balance = $closed ? 0.0 : max(0.0, round($total - $paid, 2));

    return [
        'paid'            => $paid,
        'balance'         => $balance,
        'accepts_payment' => !$closed && $balance > 0,
    ];
}

function invoicePaidTotal(PDO $pdo, int $invoiceId): float
{
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount_paid), 0) FROM receipts WHERE invoice_id = ?');
    $stmt->execute([$invoiceId]);
    return round((float)$stmt->fetchColumn(), 2);
}

/**
 * Set the invoice and order status from the receipts on file.
 * Returns the new invoice status, or null when the invoice is missing, cancelled or void.
 */
function syncInvoicePaymentStatus(PDO $pdo, int $invoiceId): ?string
{
    $stmt = $pdo->prepare('SELECT total, order_id, status FROM invoices WHERE id = ?');
    $stmt->execute([$invoiceId]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$invoice || in_array(strtolower((string)$invoice['status']), INVOICE_CLOSED_STATUSES, true)) {
        return null;
    }

    $paid   = invoicePaidTotal($pdo, $invoiceId);
    $total  = round((float)$invoice['total'], 2);
    $status = $paid >= $total ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');

    $pdo->prepare('UPDATE invoices SET status = ? WHERE id = ?')->execute([$status, $invoiceId]);
    if (!empty($invoice['order_id'])) {
        $pdo->prepare('UPDATE orders SET status = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$status === 'unpaid' ? 'pending' : $status, (int)$invoice['order_id']]);
    }
    return $status;
}

/**
 * Receipt position within its invoice: what was paid before it and what was left after it.
 * Later payments do not change it, so reprinting an old receipt gives the same figures.
 */
function receiptPaymentPosition(PDO $pdo, int $receiptId, int $invoiceId, float $invoiceTotal, float $amountPaid): array
{
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount_paid), 0) FROM receipts WHERE invoice_id = ? AND id < ?');
    $stmt->execute([$invoiceId, $receiptId]);
    $previous = round((float)$stmt->fetchColumn(), 2);

    return [
        'previously_paid' => $previous,
        'balance'         => max(0.0, round($invoiceTotal - $previous - $amountPaid, 2)),
    ];
}

/**
 * Older databases may define status as an ENUM without 'partial'; add it when missing.
 * ALTER TABLE commits implicitly, so call this before starting a transaction.
 */
function ensurePartialStatus(PDO $pdo): void
{
    foreach (['invoices', 'orders'] as $table) {
        $column = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        $type   = (string)($column['Type'] ?? '');
        if (stripos($type, 'enum(') !== 0 || stripos($type, "'partial'") !== false) {
            continue;
        }
        $definition = substr($type, 0, -1) . ",'partial')"
            . ($column['Null'] === 'NO' ? ' NOT NULL' : ' NULL')
            . ($column['Default'] !== null ? ' DEFAULT ' . $pdo->quote((string)$column['Default']) : '');
        $pdo->exec("ALTER TABLE `{$table}` MODIFY COLUMN `status` {$definition}");
    }
}
