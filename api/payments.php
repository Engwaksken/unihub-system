<?php
declare(strict_types=1);

require_once '../config/db.php';
require_once '../includes/invoice_payments.php';

header('Content-Type: application/json; charset=utf-8');

if (!function_exists('jsonResponse')) {
    function jsonResponse(array $data, int $status = 200): void
    {
        http_response_code($status);
        echo json_encode($data);
        exit;
    }
}

if (!function_exists('normalizeStatus')) {
    function normalizeStatus(?string $status): string
    {
        $status = strtolower(trim((string)$status));
        return $status !== '' ? $status : 'unpaid';
    }
}

requireApiLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse([
        'success' => false,
        'error'   => 'Method not allowed'
    ], 405);
}

try {
    $raw  = file_get_contents('php://input');
    $data = json_decode($raw, true);

    if (!is_array($data)) {
        $data = $_POST ?: [];
    }

    $pdo = getDB();
    ensureUserSignatureProfile($pdo);
    $cfg = getSettings();
    $profileStmt = $pdo->prepare('SELECT authorized_name, profile_signature_data FROM users WHERE id=? LIMIT 1');
    $profileStmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
    $signatory = $profileStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $invoiceId     = (int)($data['invoice_id'] ?? 0);
    $amountPaid    = round((float)($data['amount_paid'] ?? 0), 2);
    $paymentDate   = trim((string)($data['payment_date'] ?? date('Y-m-d')));
    $paymentMethod = trim((string)($data['payment_method'] ?? 'cash'));
    $reference     = trim((string)($data['reference'] ?? ''));
    $notes         = trim((string)($data['notes'] ?? ''));

    if ($invoiceId <= 0) {
        jsonResponse([
            'success' => false,
            'error'   => 'Invoice ID required'
        ], 400);
    }

    if ($amountPaid <= 0) {
        jsonResponse([
            'success' => false,
            'error'   => 'Amount must be greater than zero'
        ], 400);
    }

    if ($paymentDate === '') {
        $paymentDate = date('Y-m-d');
    }

    $dateObj = DateTime::createFromFormat('Y-m-d', $paymentDate);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $paymentDate) {
        jsonResponse([
            'success' => false,
            'error'   => 'Invalid payment date format'
        ], 400);
    }

    ensurePartialStatus($pdo);

    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        SELECT *
        FROM invoices
        WHERE id = ?
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([$invoiceId]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$invoice) {
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'error'   => 'Invoice not found'
        ], 404);
    }

    $invoiceStatus = normalizeStatus($invoice['status'] ?? 'unpaid');

    if (in_array($invoiceStatus, INVOICE_CLOSED_STATUSES, true)) {
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'error'   => 'Invoice is ' . $invoiceStatus
        ], 400);
    }

    $invoiceTotal = (float)($invoice['total'] ?? 0);
    if ($invoiceTotal <= 0) {
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'error'   => 'Invoice total is invalid'
        ], 400);
    }

    $alreadyPaid   = invoicePaidTotal($pdo, $invoiceId);
    $balanceBefore = max(0, round($invoiceTotal - $alreadyPaid, 2));

    if ($balanceBefore <= 0 || $invoiceStatus === 'paid') {
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'error'   => 'Invoice already paid'
        ], 400);
    }

    if ($amountPaid > $balanceBefore) {
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'error'   => 'Amount paid exceeds outstanding balance of ' . number_format($balanceBefore, 2)
        ], 400);
    }

    $receiptPrefix = $cfg['receipt_prefix'] ?? 'RCP-';
    $receiptNumber = nextNumber('receipts', 'receipt_number', $receiptPrefix);

    $insert = $pdo->prepare("
        INSERT INTO receipts (
            receipt_number,
            invoice_id,
            payment_date,
            amount_paid,
            payment_method,
            reference,
            notes,
            authorized_name,
            signature_type,
            signature_data,
            signed_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'draw', ?, CASE WHEN ? IS NULL OR ? = '' THEN NULL ELSE NOW() END)
    ");
    $insert->execute([
        $receiptNumber,
        $invoiceId,
        $paymentDate,
        $amountPaid,
        $paymentMethod,
        $reference,
        $notes,
        $signatory['authorized_name'] ?? null,
        $signatory['profile_signature_data'] ?? null,
        $signatory['profile_signature_data'] ?? null,
        $signatory['profile_signature_data'] ?? null
    ]);

    $receiptId = (int)$pdo->lastInsertId();

    $newPaidTotal = round($alreadyPaid + $amountPaid, 2);
    $balanceAfter = max(0, round($invoiceTotal - $newPaidTotal, 2));
    $newInvStatus = syncInvoicePaymentStatus($pdo, $invoiceId);

    $pdo->commit();

    jsonResponse([
        'success'          => true,
        'receipt_id'       => $receiptId,
        'receipt_number'   => $receiptNumber,
        'invoice_id'       => $invoiceId,
        'invoice_total'    => $invoiceTotal,
        'previous_paid'    => $alreadyPaid,
        'amount_paid'      => $amountPaid,
        'total_paid'       => $newPaidTotal,
        'balance'          => $balanceAfter,
        'invoice_status'   => $newInvStatus,
        'message'          => $newInvStatus === 'paid'
            ? 'Payment recorded successfully. Invoice marked as paid.'
            : 'Partial payment recorded. Balance due: ' . number_format($balanceAfter, 2)
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    jsonResponse([
        'success' => false,
        'error'   => $e->getMessage()
    ], 500);
}
