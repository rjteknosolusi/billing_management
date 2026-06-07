<?php
/**
 * Sales - Process Payment V2 (Invoice Based)
 */

require_once '../includes/auth.php';
requireSalesLogin();

$salesId = $_SESSION['sales']['id'];
$salesUser = getSalesUser($salesId);

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

$customer = fetchOne(
    "SELECT * FROM customers WHERE id = ?",
    [$id]
);

if (!$customer) {
    setFlash('error', 'Pelanggan tidak ditemukan.');
    redirect('pay.php');
}

$pageTitle = 'Bayar: ' . $customer['name'];

// Get Package Info (only for display)
$package = fetchOne(
    "SELECT * FROM packages WHERE id = ?",
    [$customer['package_id']]
);

// ===============================
// GET UNPAID INVOICES (SOURCE OF TRUTH)
// ===============================
$unpaidInvoices = fetchAll(
    "SELECT *
     FROM invoices
     WHERE customer_id = ?
     AND status = 'unpaid'
     ORDER BY due_date ASC",
    [$id]
);

// ===============================
// HANDLE PAYMENT
// ===============================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!isset($_POST['csrf_token']) || !verifyCsrfToken($_POST['csrf_token'])) {
        setFlash('error', 'Sesi tidak valid.');
        redirect("pay_process.php?id=$id");
    }

    $selectedInvoices = $_POST['selected_invoices'] ?? [];

    if (empty($selectedInvoices)) {
        setFlash('error', 'Pilih minimal 1 invoice.');
        redirect("pay_process.php?id=$id");
    }

    $billDiscount = $salesUser['bill_discount'] ?? 0;

    // Fetch selected invoices
    $invoiceRows = fetchAll(
        "SELECT *
         FROM invoices
         WHERE id IN (" .
            implode(',', array_fill(0, count($selectedInvoices), '?')) .
        ")
         AND status = 'unpaid'",
        $selectedInvoices
    );

    if (empty($invoiceRows)) {
        setFlash('error', 'Invoice tidak valid.');
        redirect("pay_process.php?id=$id");
    }

    // ===============================
    // CALCULATE TOTAL
    // ===============================
    $totalBill = 0;
    $totalCost = 0;

    foreach ($invoiceRows as $invoice) {

        $amount = (float)$invoice['amount'];

        $totalBill += $amount;

        $cost = max(0, $amount - $billDiscount);

        $totalCost += $cost;
    }

    // Check balance
    if ($salesUser['deposit_balance'] < $totalCost) {
        setFlash(
            'error',
            'Saldo tidak cukup. Dibutuhkan: ' . formatCurrency($totalCost)
        );
        redirect("pay_process.php?id=$id");
    }

    $pdo = getDB();

    try {

        $pdo->beginTransaction();

        // Deduct balance
        $newBalance = $salesUser['deposit_balance'] - $totalCost;

        update(
            'sales_users',
            ['deposit_balance' => $newBalance],
            'id = ?',
            [$salesId]
        );

        $generatedInvoiceIds = [];

        // ===============================
        // PROCESS INVOICE PAYMENT
        // ===============================
        foreach ($invoiceRows as $invoice) {

            $amount = (float)$invoice['amount'];
            $cost = max(0, $amount - $billDiscount);

            update(
                'invoices',
                [
                    'status' => 'paid',
                    'paid_at' => date('Y-m-d H:i:s'),
                    'payment_method' => 'sales_deposit',
                    'updated_at' => date('Y-m-d H:i:s')
                ],
                'id = ?',
                [$invoice['id']]
            );

            $generatedInvoiceIds[] = $invoice['id'];

            // Sales transaction per invoice
            insert(
                'sales_transactions',
                [
                    'sales_user_id' => $salesId,
                    'type' => 'bill_payment',
                    'amount' => -$cost,
                    'description' =>
                        "Pembayaran Invoice {$invoice['invoice_number']} ({$customer['name']})",
                    'related_username' =>
                        $customer['pppoe_username'],
                    'created_at' =>
                        date('Y-m-d H:i:s')
                ]
            );
        }

        $pdo->commit();

        // ===============================
        // WA NOTIFICATION
        // ===============================
        if (function_exists('sendWhatsApp') && !empty($customer['phone'])) {

            $msg = "Pembayaran Berhasil\n\n";
            $msg .= "Nama: {$customer['name']}\n";
            $msg .= "Total: " . formatCurrency($totalBill) . "\n";
            $msg .= "Invoice: " . count($invoiceRows) . " item\n";
            $msg .= "Sales: {$salesUser['name']}\n\n";
            $msg .= "Terima kasih.";

            if (function_exists('getWhatsAppFooter')) {
                $msg .= getWhatsAppFooter();
            }

            sendWhatsApp($customer['phone'], $msg);
        }

        setFlash(
            'success',
            'Pembayaran berhasil diproses.'
        );

        $ids = implode(',', $generatedInvoiceIds);

        redirect("print_invoice.php?ids=$ids");

    } catch (Exception $e) {

        $pdo->rollBack();

        logError("Payment Error: " . $e->getMessage());

        setFlash('error', 'Gagal memproses pembayaran.');

        redirect("pay_process.php?id=$id");
    }
}

// ===============================
// UI DATA
// ===============================
ob_start();
?>

<div class="row">

    <div class="col-md-12">

        <div class="card">

            <div class="card-header">
                <h3>Detail Pelanggan</h3>
            </div>

            <div class="card-body">
                <p><b>Nama:</b> <?php echo $customer['name']; ?></p>
                <p><b>Paket:</b> <?php echo $package['name']; ?> (<?php echo formatCurrency($package['price']); ?>)</p>
                <p><b>Alamat:</b> <?php echo $customer['address']; ?></p>
            </div>

        </div>

    </div>

    <div class="col-md-12">

        <div class="card">

            <div class="card-header">
                <h3>Pilih Invoice Belum Bayar</h3>
            </div>

            <div class="card-body">

                <form method="POST" id="payForm">

                    <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">

                    <?php if (empty($unpaidInvoices)): ?>

                        <p>Tidak ada invoice belum bayar.</p>

                    <?php else: ?>

                        <?php foreach ($unpaidInvoices as $inv): ?>

                            <div style="border:1px solid #333;padding:10px;margin-bottom:10px;cursor:pointer;"
                                 onclick="toggleInv(<?php echo $inv['id']; ?>)">

                                <input type="checkbox"
                                       name="selected_invoices[]"
                                       value="<?php echo $inv['id']; ?>"
                                       data-amount="<?php echo $inv['amount']; ?>"
                                       id="inv_<?php echo $inv['id']; ?>"
                                       style="display:none"
                                       onchange="updateTotal()">

                                <b><?php echo $inv['invoice_number']; ?></b><br>
                                Periode: <?php echo date('F Y', strtotime($inv['due_date'])); ?><br>
                                Nominal: <?php echo formatCurrency($inv['amount']); ?>

                            </div>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    <hr>

                    <h3>Total: <span id="totalBillDisplay">Rp 0</span></h3>
                    <h4>Modal: <span id="totalCostDisplay">Rp 0</span></h4>

                    <button type="button" onclick="confirmPayment()">
                        Bayar
                    </button>

                </form>

            </div>

        </div>

    </div>

</div>

<script>

const discount = <?php echo $salesUser['bill_discount'] ?? 0; ?>;

function toggleInv(id) {
    const cb = document.getElementById('inv_' + id);
    cb.checked = !cb.checked;
    updateTotal();
}

function updateTotal() {

    let total = 0;
    let count = 0;

    document.querySelectorAll('input[name="selected_invoices[]"]:checked')
        .forEach(cb => {
            total += parseFloat(cb.dataset.amount);
            count++;
        });

    const totalCost = Math.max(0, total - (discount * count));

    document.getElementById('totalBillDisplay').innerText =
        new Intl.NumberFormat('id-ID',{style:'currency',currency:'IDR'}).format(total);

    document.getElementById('totalCostDisplay').innerText =
        new Intl.NumberFormat('id-ID',{style:'currency',currency:'IDR'}).format(totalCost);
}

function confirmPayment() {
    const checked = document.querySelectorAll('input[name="selected_invoices[]"]:checked');
    if (checked.length === 0) {
        alert('Pilih invoice dulu');
        return;
    }

    if (confirm('Proses pembayaran?')) {
        document.getElementById('payForm').submit();
    }
}

</script>

<?php
$content = ob_get_clean();
require_once '../includes/sales_layout.php';
?>