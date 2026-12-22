<?php
// ─── SESSION + LOGIN CHECK (must be first, before any output) ────────────────
error_reporting(E_ALL);
ini_set('display_errors', 0);   // keep 0 on the live site; set to 1 only while debugging
session_start();
include 'db.php';

if (empty($_SESSION['user_id']) && empty($_SESSION['username']) && empty($_SESSION['role'])) {
    header("Location: index.html");
    exit;
}

// ─── SHOP DETAILS (change here once – used on screen, PDF and WhatsApp) ──────
$SHOP = [
    'name'    => 'AKV Traders',
    'place'   => 'Sivakasi, Tamil Nadu',
    'contact' => 'A. Balamurugan',
    'phone1'  => '9442431935',
    'phone2'  => '9944511476',
];

// ─── ENSURE PDF TABLES EXIST ONCE ────────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS retail_bill_pdfs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ref_no VARCHAR(60) NOT NULL UNIQUE,
    pdf_data LONGTEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");
$conn->query("CREATE TABLE IF NOT EXISTS wholesale_bill_pdfs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ref_no VARCHAR(60) NOT NULL UNIQUE,
    pdf_data LONGTEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");
$conn->query("ALTER TABLE wholesale_sales ADD COLUMN IF NOT EXISTS inv_no VARCHAR(60) NULL");

// ─── GST COLUMNS (percent + CGST + SGST saved with every sale row) ───────────
$conn->query("ALTER TABLE retail_sales    ADD COLUMN IF NOT EXISTS gst_percent DECIMAL(5,2)  NOT NULL DEFAULT 0");
$conn->query("ALTER TABLE retail_sales    ADD COLUMN IF NOT EXISTS cgst        DECIMAL(12,2) NOT NULL DEFAULT 0");
$conn->query("ALTER TABLE retail_sales    ADD COLUMN IF NOT EXISTS sgst        DECIMAL(12,2) NOT NULL DEFAULT 0");
$conn->query("ALTER TABLE wholesale_sales ADD COLUMN IF NOT EXISTS gst_percent DECIMAL(5,2)  NOT NULL DEFAULT 0");
$conn->query("ALTER TABLE wholesale_sales ADD COLUMN IF NOT EXISTS cgst        DECIMAL(12,2) NOT NULL DEFAULT 0");
$conn->query("ALTER TABLE wholesale_sales ADD COLUMN IF NOT EXISTS sgst        DECIMAL(12,2) NOT NULL DEFAULT 0");

// ─── ENSURE STOCK HISTORY TABLE EXISTS ───────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS stock_history (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    product_id   INT          NOT NULL,
    product_name VARCHAR(255) NOT NULL,
    action       ENUM('ADD','UPDATE','DELETE','SALE_RETAIL','SALE_WHOLESALE') NOT NULL,
    qty_before   INT          NOT NULL DEFAULT 0,
    qty_change   INT          NOT NULL,
    qty_after    INT          NOT NULL DEFAULT 0,
    ref_no       VARCHAR(60)  NULL,
    changed_by   VARCHAR(100) NOT NULL DEFAULT 'system',
    note         TEXT         NULL,
    created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_product (product_id),
    INDEX idx_action  (action),
    INDEX idx_created (created_at)
)");

// ─── SESSION ROLE ─────────────────────────────────────────────────────────────
$user_role  = $_SESSION['role']     ?? 'worker';
$user_name  = $_SESSION['username'] ?? 'Worker';
$role_label = strtoupper($user_role) === 'OWNER' ? '👑 Owner' : '🔧 Worker';
$role_color = strtoupper($user_role) === 'OWNER' ? '#ffcc44' : '#00e5ff';

// ─── HELPERS ──────────────────────────────────────────────────────────────────
function log_stock_history($conn, $product_id, $product_name, $action, $qty_before, $qty_change, $qty_after, $ref_no = null, $changed_by = 'system', $note = '') {
    $stmt = $conn->prepare(
        "INSERT INTO stock_history
         (product_id, product_name, action, qty_before, qty_change, qty_after, ref_no, changed_by, note)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param("isssiiiss",
        $product_id, $product_name, $action,
        $qty_before, $qty_change, $qty_after,
        $ref_no, $changed_by, $note
    );
    $stmt->execute();
}

// 9 / 2.5 / 0 → clean percent text (no trailing zeros)
function fmt_pct($v) {
    $s = number_format((float)$v, 2, '.', '');
    return rtrim(rtrim($s, '0'), '.') === '' ? '0' : rtrim(rtrim($s, '0'), '.');
}

// Shop name + contact lines shown on the on-screen bill
function shop_contact_html($SHOP) {
    return "<div class='bill-contact'>
        <strong>".htmlspecialchars($SHOP['name'])."</strong> &bull; ".htmlspecialchars($SHOP['place'])."<br>
        Contact: ".htmlspecialchars($SHOP['contact'])." &bull; &#128222; ".htmlspecialchars($SHOP['phone1'])." / ".htmlspecialchars($SHOP['phone2'])."
    </div>";
}

// Subtotal + CGST + SGST rows shown on the on-screen bill
function bill_tax_html($g) {
    $half = fmt_pct($g['pct'] / 2);
    return "<div class='bill-tax'>
        <div><span>Subtotal (Taxable)</span><span>&#8377;".number_format($g['sub'],2)."</span></div>
        <div><span>CGST @ {$half}%</span><span>&#8377;".number_format($g['cgst'],2)."</span></div>
        <div><span>SGST @ {$half}%</span><span>&#8377;".number_format($g['sgst'],2)."</span></div>
    </div>";
}

// ─── SAVE PDF TO DB (AJAX) ───────────────────────────────────────────────────
if (isset($_POST['save_pdf_ajax'])) {
    header('Content-Type: application/json');
    $type    = $conn->real_escape_string($_POST['pdf_type'] ?? '');
    $ref_no  = $conn->real_escape_string($_POST['ref_no']   ?? '');
    $pdf_b64 = $_POST['pdf_b64'] ?? '';
    if (!$type || !$ref_no || !$pdf_b64) { echo json_encode(['ok'=>false,'msg'=>'missing params']); exit; }
    $tbl = ($type === 'retail') ? 'retail_bill_pdfs' : 'wholesale_bill_pdfs';
    $stmt = $conn->prepare("INSERT INTO $tbl (ref_no, pdf_data) VALUES (?,?) ON DUPLICATE KEY UPDATE pdf_data = IF(pdf_data = VALUES(pdf_data), pdf_data, VALUES(pdf_data))");
    $stmt->bind_param("ss", $ref_no, $pdf_b64);
    if ($stmt->execute()) {
        echo json_encode(['ok'=>true, 'inserted'=>$conn->affected_rows]);
    } else {
        echo json_encode(['ok'=>false,'msg'=>$conn->error]);
    }
    exit;
}

// ─── GET PDF FROM DB (AJAX) ───────────────────────────────────────────────────
if (isset($_GET['get_pdf'])) {
    header('Content-Type: application/json');
    $type   = $conn->real_escape_string($_GET['pdf_type'] ?? '');
    $ref_no = $conn->real_escape_string($_GET['ref_no']   ?? '');
    $tbl    = ($type === 'retail') ? 'retail_bill_pdfs' : 'wholesale_bill_pdfs';
    $result = $conn->query("SELECT pdf_data FROM $tbl WHERE ref_no='$ref_no' LIMIT 1");
    $row    = $result ? $result->fetch_assoc() : null;
    echo json_encode($row ? ['ok'=>true,'pdf'=>$row['pdf_data']] : ['ok'=>false]);
    exit;
}

// ─── GET BILL DETAILS (AJAX) ──────────────────────────────────────────────────
if (isset($_GET['bill_detail'])) {
    header('Content-Type: application/json');
    $type   = $conn->real_escape_string($_GET['type']   ?? '');
    $ref_no = $conn->real_escape_string($_GET['ref_no'] ?? '');
    if ($type === 'retail') {
        $rows = [];
        $res  = $conn->query("
            SELECT rs.id, rs.bill_no, rs.quantity, rs.total, rs.customer_name,
                   rs.phone, rs.sale_date,
                   COALESCE(rs.gst_percent,0) AS gst_percent,
                   COALESCE(rs.cgst,0) AS cgst,
                   COALESCE(rs.sgst,0) AS sgst,
                   COALESCE(p.name,'Unknown Product') AS product_name,
                   COALESCE(p.price,0) AS unit_price,
                   COALESCE(p.barcode,'—') AS barcode
            FROM retail_sales rs
            LEFT JOIN products p ON p.id = rs.product_id
            WHERE rs.bill_no = '$ref_no'
            ORDER BY rs.id ASC
        ");
        if (!$res) { echo json_encode(['ok'=>false,'error'=>$conn->error]); exit; }
        while ($r = $res->fetch_assoc()) $rows[] = $r;
        $meta = count($rows) ? [
            'customer' => $rows[0]['customer_name'],
            'phone'    => $rows[0]['phone'],
            'bill_no'  => $rows[0]['bill_no'],
            'date'     => $rows[0]['sale_date']
        ] : null;
        echo json_encode(['ok'=>!!$meta,'meta'=>$meta,'items'=>$rows,'type'=>'retail']);
    } else {
        $rows = [];
        $res  = $conn->query("
            SELECT ws.id, ws.inv_no, ws.party_name, ws.phone, ws.address,
                   ws.quantity, ws.total, ws.sale_date,
                   COALESCE(ws.gst_percent,0) AS gst_percent,
                   COALESCE(ws.cgst,0) AS cgst,
                   COALESCE(ws.sgst,0) AS sgst,
                   COALESCE(p.name,'Unknown Product') AS product_name,
                   COALESCE(p.price,0) AS unit_price,
                   COALESCE(p.barcode,'—') AS barcode
            FROM wholesale_sales ws
            LEFT JOIN products p ON p.id = ws.product_id
            WHERE ws.inv_no = '$ref_no'
            ORDER BY ws.id ASC
        ");
        if ($res && $res->num_rows > 0) {
            while ($r = $res->fetch_assoc()) $rows[] = $r;
        } else {
            $res2 = $conn->query("
                SELECT ws.id, ws.inv_no, ws.party_name, ws.phone, ws.address,
                       ws.quantity, ws.total, ws.sale_date,
                       COALESCE(ws.gst_percent,0) AS gst_percent,
                       COALESCE(ws.cgst,0) AS cgst,
                       COALESCE(ws.sgst,0) AS sgst,
                       COALESCE(p.name,'Unknown Product') AS product_name,
                       COALESCE(p.price,0) AS unit_price,
                       COALESCE(p.barcode,'—') AS barcode
                FROM wholesale_sales ws
                LEFT JOIN products p ON p.id = ws.product_id
                WHERE ws.party_name = '$ref_no'
                ORDER BY ws.id DESC LIMIT 100
            ");
            if ($res2) { while ($r = $res2->fetch_assoc()) $rows[] = $r; }
        }
        $meta = count($rows) ? [
            'party'   => $rows[0]['party_name'],
            'phone'   => $rows[0]['phone'],
            'address' => $rows[0]['address'],
            'date'    => $rows[0]['sale_date']
        ] : null;
        echo json_encode(['ok'=>!!$meta,'meta'=>$meta,'items'=>$rows,'type'=>'wholesale']);
    }
    exit;
}

// ─── GET STOCK HISTORY (AJAX) ─────────────────────────────────────────────────
if (isset($_GET['stock_history_ajax'])) {
    header('Content-Type: application/json');
    $pid = (int)($_GET['product_id'] ?? 0);
    if (!$pid) { echo json_encode(['ok'=>false]); exit; }
    $res  = $conn->query("SELECT * FROM stock_history WHERE product_id=$pid ORDER BY created_at DESC LIMIT 50");
    $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    echo json_encode(['ok'=>true,'rows'=>$rows]);
    exit;
}

// ─── EDIT FETCH ───────────────────────────────────────────────────────────────
$editData = null;
if (isset($_GET['edit'])) {
    $eid      = (int)$_GET['edit'];
    $editData = $conn->query("SELECT * FROM products WHERE id=$eid")->fetch_assoc();
}

// ─── ADD PRODUCT ──────────────────────────────────────────────────────────────
if (isset($_POST['add'])) {
    $name    = $conn->real_escape_string($_POST['name']);
    $price   = (float)$_POST['price'];
    $qty     = (int)$_POST['qty'];
    $barcode = "CRK" . rand(10000, 99999);
    $stmt    = $conn->prepare("INSERT INTO products(name,price,quantity,barcode) VALUES(?,?,?,?)");
    $stmt->bind_param("sdis", $name, $price, $qty, $barcode);
    if ($stmt->execute()) {
        $new_id = $conn->insert_id;
        log_stock_history($conn, $new_id, $name, 'ADD', 0, $qty, $qty, null, $user_name, "New product added. Price: ₹$price, Barcode: $barcode");
        $msg = "<div class='popup success'>&#10003; Product added — Barcode: <strong>$barcode</strong></div>";
    } else {
        $msg = "<div class='popup error'>&#10007; Failed to add product.</div>";
    }
}

// ─── UPDATE PRODUCT ───────────────────────────────────────────────────────────
if (isset($_POST['update'])) {
    $id    = (int)$_POST['id'];
    $name  = $conn->real_escape_string($_POST['name']);
    $price = (float)$_POST['price'];
    $qty   = (int)$_POST['qty'];

    $old        = $conn->query("SELECT quantity, name FROM products WHERE id=$id")->fetch_assoc();
    $qty_before = $old ? (int)$old['quantity'] : 0;
    $qty_change = $qty - $qty_before;

    $stmt  = $conn->prepare("UPDATE products SET name=?,price=?,quantity=? WHERE id=?");
    $stmt->bind_param("sdii", $name, $price, $qty, $id);
    if ($stmt->execute()) {
        log_stock_history($conn, $id, $name, 'UPDATE', $qty_before, $qty_change, $qty, null, $user_name, "Price updated to ₹$price");
        $msg_inv = "<div class='popup success'>&#10003; Product updated successfully.</div>";
    } else {
        $msg_inv = "<div class='popup error'>&#10007; Update failed.</div>";
    }
    $editData = null;
}

// ─── DELETE ZERO-STOCK ────────────────────────────────────────────────────────
if (isset($_POST['delete_zero'])) {
    $did  = (int)$_POST['delete_id'];
    $prod = $conn->query("SELECT name FROM products WHERE id=$did AND quantity=0")->fetch_assoc();
    if ($prod) {
        $conn->query("DELETE FROM products WHERE id=$did AND quantity=0");
        log_stock_history($conn, $did, $prod['name'], 'DELETE', 0, 0, 0, null, $user_name, "Zero-stock product permanently deleted");
        $msg_inv = "<div class='popup success'>&#10003; Zero-stock product deleted.</div>";
    }
}

// ─── RETAIL SALE ─────────────────────────────────────────────────────────────
if (isset($_POST['retail_checkout'])) {
    $token = $_POST['checkout_token'] ?? '';
    if ($token && isset($_SESSION['used_tokens'][$token])) {
        header("Location: " . strtok($_SERVER['REQUEST_URI'], '?') . "?tab=retail&dup=1");
        exit;
    }
    if ($token) $_SESSION['used_tokens'][$token] = true;

    $customer     = $conn->real_escape_string($_POST['customer']);
    $phone        = $conn->real_escape_string($_POST['phone']);
    $payment_mode = $conn->real_escape_string($_POST['payment_mode']);
    $gst_pct      = max(0, min(100, (float)($_POST['gst_percent'] ?? 0)));   // dynamic GST %
    $bill_no      = "BILL" . time();
    $items        = json_decode($_POST['cart_data'], true);
    $subtotal     = 0;
    $cgst_total   = 0;
    $sgst_total   = 0;
    $grand        = 0;
    $rows         = "";
    $valid        = true;
    $bill_items_json = [];

    foreach ($items as $item) {
        $bc   = $conn->real_escape_string($item['barcode']);
        $iqty = (int)$item['qty'];
        $p    = $conn->query("SELECT * FROM products WHERE barcode='$bc'")->fetch_assoc();
        if (!$p) { $valid = false; $rows .= "<p class='err-msg'>&#10007; Barcode <strong>$bc</strong> not found.</p>"; continue; }
        if ($p['quantity'] <= 0) { $valid = false; $rows .= "<p class='err-msg'>&#10007; <strong>{$p['name']}</strong> out of stock.</p>"; continue; }
        if ($p['quantity'] < $iqty) { $valid = false; $rows .= "<p class='err-msg'>&#10007; Insufficient stock for <strong>{$p['name']}</strong>. Available: {$p['quantity']}.</p>"; continue; }
        $sub   = $p['price'] * $iqty;
        $cg    = round($sub * $gst_pct / 200, 2);   // half of GST
        $sg    = $cg;                               // other half
        $subtotal   += $sub;
        $cgst_total += $cg;
        $sgst_total += $sg;
        $qty_before = (int)$p['quantity'];
        $newq  = $qty_before - $iqty;
        $conn->query("UPDATE products SET quantity=$newq WHERE id={$p['id']}");
        $conn->query("INSERT INTO retail_sales(product_id,quantity,total,customer_name,phone,bill_no,gst_percent,cgst,sgst) VALUES('{$p['id']}','$iqty','$sub','$customer','$phone','$bill_no','$gst_pct','$cg','$sg')");
        log_stock_history($conn, $p['id'], $p['name'], 'SALE_RETAIL', $qty_before, -$iqty, $newq, $bill_no, $user_name, "Retail sale to $customer (Ph: $phone) GST {$gst_pct}%");
        $rows .= "<div class='bill-item'><span class='bill-name'>{$p['name']}</span><span>$iqty &times; &#8377;".number_format($p['price'],2)." = <strong>&#8377;".number_format($sub,2)."</strong></span></div>";
        $bill_items_json[] = ['name'=>$p['name'],'qty'=>$iqty,'price'=>$p['price'],'sub'=>$sub];
    }
    $grand   = round($subtotal + $cgst_total + $sgst_total, 2);
    $gst_arr = ['pct'=>$gst_pct,'sub'=>round($subtotal,2),'cgst'=>round($cgst_total,2),'sgst'=>round($sgst_total,2)];

    $pmIcon = $payment_mode === 'Cash' ? '💵' : '📱';
    if ($valid) {
        $js_args = htmlspecialchars(implode(',', [
            json_encode('retail'), json_encode($bill_no), json_encode($customer), json_encode($phone),
            json_encode($payment_mode), json_encode($grand), json_encode($bill_items_json),
            json_encode(''), json_encode($gst_arr)
        ]), ENT_QUOTES);
        $retail_bill = "<div class='bill-card' id='retail_bill_card'>
            <div class='bill-header'><span>&#128203; Retail Bill</span><span class='bill-no'>$bill_no</span></div>
            ".shop_contact_html($SHOP)."
            <div class='bill-meta'><span>Customer: <strong>$customer</strong></span><span>Ph: $phone</span></div>
            <div class='bill-meta'><span>Payment: <strong>$pmIcon $payment_mode</strong></span><span>".date('d/m/Y H:i')."</span></div>
            <div class='bill-items'>$rows</div>
            ".bill_tax_html($gst_arr)."
            <div class='bill-total-row'><span>Grand Total</span><span class='grand'>&#8377;".number_format($grand,2)."</span></div>
            <div class='bill-action-row'>
                <div class='top-btns'>
                    <button class='btn btn-pdf' onclick='generateAndSavePDF($js_args)'>&#11123; Download PDF</button>
                    <button class='btn btn-whatsapp' onclick='shareViaPDF($js_args)'>&#128242; WhatsApp</button>
                </div>
                <button class='btn btn-new-purchase' onclick='startNewPurchase()'>&#43; New Purchase</button>
            </div>
        </div>";
        $active_tab = 'retail';
    }
}

// ─── WHOLESALE SALE ───────────────────────────────────────────────────────────
if (isset($_POST['wholesale_checkout'])) {
    $token = $_POST['checkout_token'] ?? '';
    if ($token && isset($_SESSION['used_tokens'][$token])) {
        header("Location: " . strtok($_SERVER['REQUEST_URI'], '?') . "?tab=wholesale&dup=1");
        exit;
    }
    if ($token) $_SESSION['used_tokens'][$token] = true;

    $party        = $conn->real_escape_string($_POST['party']);
    $phone        = $conn->real_escape_string($_POST['phone']);
    $address      = $conn->real_escape_string($_POST['address']);
    $payment_mode = $conn->real_escape_string($_POST['payment_mode']);
    $gst_pct      = max(0, min(100, (float)($_POST['gst_percent'] ?? 0)));   // dynamic GST %
    $inv_no       = "INV-" . time();
    $items        = json_decode($_POST['ws_cart_data'], true);
    $subtotal     = 0;
    $cgst_total   = 0;
    $sgst_total   = 0;
    $grand        = 0;
    $rows         = "";
    $valid        = true;
    $bill_items_json = [];

    foreach ($items as $item) {
        $bc   = $conn->real_escape_string($item['barcode']);
        $iqty = (int)$item['qty'];
        $p    = $conn->query("SELECT * FROM products WHERE barcode='$bc'")->fetch_assoc();
        if (!$p) { $valid = false; $rows .= "<p class='err-msg'>&#10007; Barcode <strong>$bc</strong> not found.</p>"; continue; }
        if ($p['quantity'] <= 0) { $valid = false; $rows .= "<p class='err-msg'>&#10007; <strong>{$p['name']}</strong> out of stock.</p>"; continue; }
        if ($p['quantity'] < $iqty) { $valid = false; $rows .= "<p class='err-msg'>&#10007; Insufficient stock for <strong>{$p['name']}</strong>. Available: {$p['quantity']}.</p>"; continue; }
        $sub   = $p['price'] * $iqty;
        $cg    = round($sub * $gst_pct / 200, 2);
        $sg    = $cg;
        $subtotal   += $sub;
        $cgst_total += $cg;
        $sgst_total += $sg;
        $qty_before = (int)$p['quantity'];
        $newq  = $qty_before - $iqty;
        $conn->query("UPDATE products SET quantity=$newq WHERE id={$p['id']}");
        $conn->query("INSERT INTO wholesale_sales(party_name,product_id,quantity,total,phone,address,inv_no,gst_percent,cgst,sgst) VALUES('$party','{$p['id']}','$iqty','$sub','$phone','$address','$inv_no','$gst_pct','$cg','$sg')");
        log_stock_history($conn, $p['id'], $p['name'], 'SALE_WHOLESALE', $qty_before, -$iqty, $newq, $inv_no, $user_name, "Wholesale to $party (Ph: $phone, Addr: $address) GST {$gst_pct}%");
        $rows .= "<div class='bill-item'><span class='bill-name'>{$p['name']}</span><span>$iqty &times; &#8377;".number_format($p['price'],2)." = <strong>&#8377;".number_format($sub,2)."</strong></span></div>";
        $bill_items_json[] = ['name'=>$p['name'],'qty'=>$iqty,'price'=>$p['price'],'sub'=>$sub];
    }
    $grand   = round($subtotal + $cgst_total + $sgst_total, 2);
    $gst_arr = ['pct'=>$gst_pct,'sub'=>round($subtotal,2),'cgst'=>round($cgst_total,2),'sgst'=>round($sgst_total,2)];

    $pmIcon = $payment_mode === 'Cash' ? '💵' : '📱';
    if ($valid) {
        $js_args = htmlspecialchars(implode(',', [
            json_encode('wholesale'), json_encode($inv_no), json_encode($party), json_encode($phone),
            json_encode($payment_mode), json_encode($grand), json_encode($bill_items_json),
            json_encode($address), json_encode($gst_arr)
        ]), ENT_QUOTES);
        $ws_bill = "<div class='bill-card' id='ws_bill_card'>
            <div class='bill-header'><span>&#127978; Wholesale Invoice</span><span class='bill-no'>$inv_no</span></div>
            ".shop_contact_html($SHOP)."
            <div class='bill-meta'><span>Party: <strong>$party</strong></span><span>Ph: $phone</span></div>
            <div class='bill-meta' style='border-bottom:1px solid rgba(255,255,255,0.07);padding-bottom:10px;margin-bottom:10px;'><span>Address: $address</span><span>Payment: <strong>$pmIcon $payment_mode</strong></span></div>
            <div class='bill-meta'><span>Date: ".date('d/m/Y H:i')."</span></div>
            <div class='bill-items'>$rows</div>
            ".bill_tax_html($gst_arr)."
            <div class='bill-total-row'><span>Grand Total</span><span class='grand'>&#8377;".number_format($grand,2)."</span></div>
            <div class='bill-action-row'>
                <div class='top-btns'>
                    <button class='btn btn-pdf' onclick='generateAndSavePDF($js_args)'>&#11123; Download PDF</button>
                    <button class='btn btn-whatsapp' onclick='shareViaPDF($js_args)'>&#128242; WhatsApp</button>
                </div>
                <button class='btn btn-new-purchase' onclick='startNewPurchase()'>&#43; New Purchase</button>
            </div>
        </div>";
        $active_tab = 'wholesale';
    }
}

// ─── ACTIVE TAB ───────────────────────────────────────────────────────────────
if (!isset($active_tab)) {
    $active_tab = 'add';
    if (isset($_GET['tab']))  $active_tab = htmlspecialchars($_GET['tab']);
    if (isset($_GET['edit'])) $active_tab = 'editpanel';
    if (isset($_POST['add'])) $active_tab = 'add';
    if (isset($_POST['update'])) $active_tab = 'inventory';
    if (isset($_POST['delete_zero'])) $active_tab = 'inventory';
}

$available_products = [];
$res_avail = $conn->query("SELECT * FROM products WHERE quantity > 0 ORDER BY name ASC");
while ($row = $res_avail->fetch_assoc()) $available_products[] = $row;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>AKV Traders - Worker Panel</title>
<link href="https://fonts.googleapis.com/css2?family=Rajdhani:wght@400;500;600;700&family=Orbitron:wght@600;700;900&display=swap" rel="stylesheet">
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --gold:#ffcc44;--orange:#ff6b00;--pink:#ff0080;--purple:#7c00ff;
  --cyan:#00e5ff;--green:#00c853;--bg:#060008;--panel:rgba(10,0,22,0.82);
  --text:#f0e6c8;--text-dim:rgba(240,220,160,0.55);
}
body{font-family:'Rajdhani',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;overflow-x:hidden}
body::before{content:'';position:fixed;inset:0;
  background:radial-gradient(ellipse at 15% 85%,rgba(120,15,80,.4) 0%,transparent 55%),
    radial-gradient(ellipse at 85% 15%,rgba(50,8,130,.4) 0%,transparent 55%),
    radial-gradient(ellipse at 50% 50%,rgba(80,0,60,.2) 0%,transparent 70%),
    linear-gradient(180deg,#04000d 0%,#060008 50%,#0e0005 100%);
  z-index:-2}
.sparks-container{position:fixed;inset:0;pointer-events:none;z-index:-1;overflow:hidden}
.spark{position:absolute;border-radius:50%;animation:floatSpark linear infinite}
@keyframes floatSpark{0%{transform:translateY(100vh) scale(0);opacity:0}8%{opacity:1}92%{opacity:.8}100%{transform:translateY(-30px) scale(1.2);opacity:0}}
.burst{position:fixed;pointer-events:none;z-index:0;opacity:.6}
.burst.tl{top:-40px;left:-40px;width:180px;height:180px}
.burst.tr{top:-40px;right:-40px;width:180px;height:180px}
.burst.bl{bottom:-40px;left:-40px;width:130px;height:130px}
.burst.br{bottom:-40px;right:-40px;width:130px;height:130px}
.burst svg{width:100%;height:100%;animation:burstPulse 5s ease-in-out infinite}
.burst.tr svg{animation-delay:-2.5s}.burst.bl svg{animation-delay:-1.2s}.burst.br svg{animation-delay:-3.8s}
@keyframes burstPulse{0%,100%{opacity:.4;transform:scale(.88) rotate(0deg)}50%{opacity:.8;transform:scale(1.08) rotate(25deg)}}
.user-badge{position:fixed;top:14px;left:16px;z-index:9000;display:flex;flex-direction:column;align-items:flex-start;gap:6px}
.user-role-pill{display:flex;align-items:center;gap:8px;background:rgba(10,0,22,.88);border:1.5px solid rgba(255,200,68,.35);border-radius:30px;padding:7px 14px 7px 10px;backdrop-filter:blur(14px);box-shadow:0 4px 20px rgba(0,0,0,.5);white-space:nowrap}
.user-role-dot{width:9px;height:9px;border-radius:50%;background:var(--role-color,#00e5ff);box-shadow:0 0 8px var(--role-color,#00e5ff);flex-shrink:0;animation:pulseDot 2s ease-in-out infinite}
@keyframes pulseDot{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.6;transform:scale(1.4)}}
.user-role-name{font-family:'Orbitron',sans-serif;font-size:11px;font-weight:700;letter-spacing:1.5px;color:var(--role-color,#00e5ff);text-transform:uppercase}
.user-display-name{font-size:10px;color:var(--text-dim);letter-spacing:1px;padding-left:4px}
.btn-logout{display:flex;align-items:center;gap:6px;padding:7px 14px;background:rgba(255,30,30,.1);border:1.5px solid rgba(255,50,50,.35);border-radius:20px;color:#ff6b6b;font-family:'Rajdhani',sans-serif;font-size:12px;font-weight:700;letter-spacing:1px;cursor:pointer;transition:background .2s,border-color .2s,transform .15s;text-decoration:none;white-space:nowrap}
.btn-logout:hover{background:rgba(255,30,30,.22);border-color:rgba(255,50,50,.7);transform:translateY(-1px)}
.btn-logout svg{width:13px;height:13px;flex-shrink:0}
header{text-align:center;padding:34px 20px 8px;position:relative;z-index:1}
.header-badge{display:inline-block;background:linear-gradient(135deg,#ff6b00,#ff0080,#7c00ff);padding:2px;border-radius:50px;margin-bottom:10px}
.header-badge span{display:block;background:#060008;border-radius:48px;padding:5px 20px;font-size:11px;font-weight:700;letter-spacing:3.5px;color:var(--gold);text-transform:uppercase}
h1{font-family:'Orbitron',sans-serif;font-size:clamp(20px,4.5vw,42px);font-weight:900;background:linear-gradient(90deg,#ff6b00,#ffcc00,#ff0080,#7c00ff,#ff6b00);background-size:300%;-webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;animation:shimmerText 4s linear infinite;letter-spacing:2px}
@keyframes shimmerText{0%{background-position:0% 50%}100%{background-position:300% 50%}}
.tagline{font-size:12px;color:var(--text-dim);letter-spacing:3px;margin-top:5px;text-transform:uppercase}
.shop-contact{display:inline-flex;flex-wrap:wrap;justify-content:center;gap:6px 18px;margin-top:12px;padding:8px 18px;border:1px solid rgba(255,200,68,.22);border-radius:30px;background:rgba(255,255,255,.03);font-size:13px;font-weight:600;letter-spacing:.8px;color:var(--text)}
.shop-contact span strong{color:var(--gold)}
.deco-divider{display:flex;align-items:center;gap:12px;margin:16px auto;max-width:700px;padding:0 24px}
.deco-divider::before,.deco-divider::after{content:'';flex:1;height:1px;background:linear-gradient(90deg,transparent,rgba(255,107,0,.5),transparent)}
.deco-divider span{font-size:18px;animation:spinDeco 8s linear infinite;display:inline-block;color:var(--gold)}
@keyframes spinDeco{100%{transform:rotate(360deg)}}
.container{width:96%;max-width:1150px;margin:0 auto 60px;position:relative;z-index:1}
.tabs{display:flex;flex-wrap:wrap;gap:9px;justify-content:center;margin-bottom:26px}
.tab-btn{padding:10px 19px;border:none;border-radius:50px;font-family:'Rajdhani',sans-serif;font-weight:700;font-size:13px;letter-spacing:1px;cursor:pointer;transition:transform .2s,box-shadow .2s,filter .2s;color:#fff;position:relative;overflow:hidden}
.tab-btn::after{content:'';position:absolute;inset:0;background:rgba(255,255,255,0);transition:background .2s}
.tab-btn:hover{transform:translateY(-3px);filter:brightness(1.15)}
.tab-btn:hover::after{background:rgba(255,255,255,.08)}
.tab-btn:active{transform:scale(.97)}
.tab-btn.t-add{background:linear-gradient(135deg,#ff6b00,#ff0054);box-shadow:0 4px 18px rgba(255,80,0,.35)}
.tab-btn.t-edit{background:linear-gradient(135deg,#ffcc00,#ff8f00);box-shadow:0 4px 18px rgba(255,150,0,.35);color:#1a0500}
.tab-btn.t-inventory{background:linear-gradient(135deg,#7c00ff,#c000ff);box-shadow:0 4px 18px rgba(150,0,255,.35)}
.tab-btn.t-retail{background:linear-gradient(135deg,#00c853,#00e5ff);box-shadow:0 4px 18px rgba(0,200,83,.35);color:#001a0a}
.tab-btn.t-wholesale{background:linear-gradient(135deg,#ff8f00,#ff6d00);box-shadow:0 4px 18px rgba(255,140,0,.35)}
.tab-btn.t-report{background:linear-gradient(135deg,#0080ff,#00c6ff);box-shadow:0 4px 18px rgba(0,150,255,.35)}
.section{display:none;border-radius:22px;padding:30px;position:relative;overflow:hidden}
.section.active{display:block;animation:panelIn .32s cubic-bezier(.22,.68,.36,1.2)}
@keyframes panelIn{from{opacity:0;transform:translateY(16px) scale(.98)}to{opacity:1;transform:translateY(0) scale(1)}}
.section::before{content:'';position:absolute;inset:0;background:var(--panel);backdrop-filter:blur(22px);z-index:0;border-radius:22px}
.section::after{content:'';position:absolute;inset:0;border-radius:22px;padding:1.5px;background:var(--panel-border);-webkit-mask:linear-gradient(#fff 0 0) content-box,linear-gradient(#fff 0 0);-webkit-mask-composite:destination-out;mask-composite:exclude;z-index:0}
.section>*{position:relative;z-index:1}
#add{--panel-border:linear-gradient(135deg,#ff6b00,#ff0054,#7c00ff)}
#editpanel{--panel-border:linear-gradient(135deg,#ffcc00,#ff8f00,#ff0054)}
#inventory{--panel-border:linear-gradient(135deg,#7c00ff,#c000ff,#ff0080)}
#retail{--panel-border:linear-gradient(135deg,#00c853,#00e5ff,#0080ff)}
#wholesale{--panel-border:linear-gradient(135deg,#ff8f00,#ff6d00,#ffcc00)}
#report{--panel-border:linear-gradient(135deg,#0080ff,#00c6ff,#00e5ff)}
.section-title{font-family:'Orbitron',sans-serif;font-size:17px;font-weight:700;margin-bottom:22px;display:flex;align-items:center;gap:12px;color:var(--gold);letter-spacing:1px}
.s-icon{width:38px;height:38px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:19px;flex-shrink:0}
#add .s-icon,#editpanel .s-icon{background:rgba(255,100,0,.2)}
#inventory .s-icon{background:rgba(150,0,255,.2)}
#retail .s-icon{background:rgba(0,200,83,.2)}
#wholesale .s-icon{background:rgba(255,150,0,.2)}
#report .s-icon{background:rgba(0,150,255,.2)}
.form-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-bottom:18px}
.field{display:flex;flex-direction:column}
label{font-size:10px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:var(--text-dim);display:block;margin-bottom:7px}
input,select{width:100%;padding:12px 15px;border-radius:11px;border:1px solid rgba(255,150,0,.2);background:rgba(255,255,255,.04);color:var(--text);font-family:'Rajdhani',sans-serif;font-size:15px;outline:none;transition:border-color .25s,background .25s,box-shadow .25s}
input:focus,select:focus{border-color:rgba(255,150,0,.6);background:rgba(255,255,255,.07);box-shadow:0 0 0 3px rgba(255,100,0,.12)}
input[type="date"],input[type="month"]{color-scheme:dark}
select option{background:#0d0015;color:var(--text)}
.gst-hint{font-size:10px;color:var(--text-dim);letter-spacing:.5px;margin-top:5px}
.btn{padding:12px 28px;border:none;border-radius:13px;font-family:'Rajdhani',sans-serif;font-weight:700;font-size:15px;letter-spacing:1px;cursor:pointer;transition:transform .18s,box-shadow .18s,filter .18s;color:#fff}
.btn:hover{transform:translateY(-2px);filter:brightness(1.12)}
.btn:active{transform:scale(.97)}
.btn-add{background:linear-gradient(135deg,#ff6b00,#ff0054);box-shadow:0 4px 20px rgba(255,80,0,.35)}
.btn-update{background:linear-gradient(135deg,#ffcc00,#ff8f00);box-shadow:0 4px 20px rgba(255,150,0,.35);color:#1a0500}
.btn-retail{background:linear-gradient(135deg,#00c853,#00e5ff);box-shadow:0 4px 20px rgba(0,200,83,.35);color:#001a0a}
.btn-wholesale{background:linear-gradient(135deg,#ff8f00,#ffcc00);box-shadow:0 4px 20px rgba(255,150,0,.35);color:#1a0a00}
.btn-filter{background:linear-gradient(135deg,#0080ff,#00c6ff);box-shadow:0 4px 20px rgba(0,150,255,.35)}
.btn-cart{background:linear-gradient(135deg,#7c00ff,#c000ff);box-shadow:0 4px 20px rgba(150,0,255,.35);padding:10px 20px;font-size:14px}
.btn-remove{background:rgba(255,50,50,.12);border:1px solid rgba(255,50,50,.3);color:#ff6b6b;border-radius:9px;padding:5px 13px;font-family:'Rajdhani',sans-serif;font-size:13px;font-weight:700;cursor:pointer;transition:background .2s}
.btn-remove:hover{background:rgba(255,50,50,.28)}
.btn-checkout{background:linear-gradient(135deg,#00c853,#00e5ff);box-shadow:0 4px 20px rgba(0,200,83,.35);font-size:16px;padding:14px 36px;width:100%;margin-top:14px;color:#001a0a}
.btn-ws-checkout{background:linear-gradient(135deg,#ff8f00,#ffcc00);box-shadow:0 4px 20px rgba(255,150,0,.35);color:#1a0a00;font-size:16px;padding:14px 36px;width:100%;margin-top:14px}
.btn-delete-zero{background:linear-gradient(135deg,#ff2020,#ff0054);box-shadow:0 3px 14px rgba(255,0,50,.3);padding:6px 14px;font-size:12px;color:#fff}
.btn-pdf{background:linear-gradient(135deg,#7c00ff,#c000ff);box-shadow:0 4px 20px rgba(150,0,255,.35);font-size:14px;padding:12px 18px;flex:1}
.btn-whatsapp{background:linear-gradient(135deg,#25d366,#128c7e);box-shadow:0 4px 20px rgba(37,211,102,.35);font-size:14px;padding:12px 18px;flex:1;color:#fff;border:none;border-radius:13px;font-family:'Rajdhani',sans-serif;font-weight:700;letter-spacing:1px;cursor:pointer;transition:transform .18s,filter .18s}
.btn-whatsapp:hover{transform:translateY(-2px);filter:brightness(1.12)}
.bill-action-row{display:flex;flex-direction:column;gap:10px;margin-top:16px}
.bill-action-row .top-btns{display:flex;gap:10px;flex-wrap:wrap}
.bill-action-row .top-btns .btn,.bill-action-row .top-btns .btn-whatsapp{flex:1;min-width:140px}
.btn-new-purchase{background:linear-gradient(135deg,#ff6b00,#ff0054);box-shadow:0 4px 20px rgba(255,80,0,.35);width:100%;font-size:15px;padding:12px;color:#fff;font-family:'Rajdhani',sans-serif;font-weight:700;letter-spacing:1px;border:none;border-radius:13px;cursor:pointer;transition:transform .18s,filter .18s}
.btn-new-purchase:hover{transform:translateY(-2px);filter:brightness(1.12)}
.btn-view-history{background:linear-gradient(135deg,#7c00ff,#c000ff);box-shadow:0 3px 14px rgba(150,0,255,.3);padding:5px 12px;font-size:11px;color:#fff;border:none;border-radius:8px;font-family:'Rajdhani',sans-serif;font-weight:700;cursor:pointer;transition:filter .2s;letter-spacing:.5px}
.btn-view-history:hover{filter:brightness(1.15)}
.tbl-wrap{overflow-x:auto;margin-top:14px;border-radius:14px}
table{width:100%;border-collapse:collapse;min-width:480px}
thead tr{background:rgba(255,100,0,.08)}
th{padding:13px 14px;font-family:'Orbitron',sans-serif;font-size:10px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#ffaa44;text-align:left;border-bottom:1px solid rgba(255,100,0,.25);white-space:nowrap}
td{padding:11px 14px;font-size:14px;border-bottom:1px solid rgba(255,255,255,.045);vertical-align:middle}
tbody tr{transition:background .18s}
tbody tr:hover{background:rgba(255,100,0,.05)}
.report-row{cursor:pointer}
.report-row:hover{background:rgba(0,150,255,.08) !important}
td.barcode{font-family:'Orbitron',sans-serif;font-size:11px;color:#00ffcc;letter-spacing:1.5px}
a.edit-link{display:inline-block;padding:5px 14px;border-radius:8px;background:rgba(255,200,0,.08);border:1px solid rgba(255,200,0,.3);color:var(--gold);text-decoration:none;font-size:12px;font-weight:700;letter-spacing:1px;transition:background .2s}
a.edit-link:hover{background:rgba(255,200,0,.2)}
.qty-badge{display:inline-block;padding:4px 11px;border-radius:20px;font-size:12px;font-weight:700;letter-spacing:.5px}
.qty-ok{background:rgba(0,200,83,.12);color:#00e676;border:1px solid rgba(0,200,83,.28)}
.qty-low{background:rgba(255,80,0,.12);color:#ff6b00;border:1px solid rgba(255,80,0,.28)}
.qty-zero{background:rgba(255,20,20,.12);color:#ff3030;border:1px solid rgba(255,20,20,.28)}
.popup{padding:14px 20px;border-radius:13px;font-weight:700;font-size:14px;margin-bottom:18px;animation:popupIn .3s ease;letter-spacing:.5px}
.popup.success{background:linear-gradient(135deg,#00c853,#00e5ff);color:#001a0a;box-shadow:0 4px 22px rgba(0,200,83,.35)}
.popup.error{background:linear-gradient(135deg,#ff3030,#ff0054);color:#fff;box-shadow:0 4px 22px rgba(255,30,0,.35)}
@keyframes popupIn{from{transform:scale(.9) translateY(-8px);opacity:0}to{transform:scale(1) translateY(0);opacity:1}}
.err-msg{background:rgba(255,50,50,.1);border:1px solid rgba(255,50,50,.35);color:#ff6b6b;padding:12px 16px;border-radius:10px;font-weight:700;margin-top:10px;font-size:14px}
.payment-section{margin:16px 0}
.payment-label{font-size:10px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:var(--text-dim);margin-bottom:10px;display:block}
.payment-opts{display:flex;gap:10px;flex-wrap:wrap}
.pay-opt{display:none}
.pay-opt + label{display:flex;align-items:center;gap:8px;padding:11px 18px;border-radius:12px;border:1.5px solid rgba(255,200,0,.2);background:rgba(255,255,255,.03);cursor:pointer;font-size:14px;font-weight:600;transition:border-color .2s,background .2s,transform .15s;letter-spacing:.5px;color:var(--text);user-select:none}
.pay-opt + label:hover{border-color:rgba(255,200,0,.5);background:rgba(255,200,0,.06);transform:translateY(-1px)}
.pay-opt:checked + label{border-color:var(--gold);background:rgba(255,204,68,.1);box-shadow:0 0 0 3px rgba(255,204,68,.12)}
.qr-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.75);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(8px)}
.qr-overlay.show{display:flex;animation:fadeIn .25s ease}
@keyframes fadeIn{from{opacity:0}to{opacity:1}}
.qr-box{background:#0e0018;border:1.5px solid rgba(255,200,0,.3);border-radius:20px;padding:30px;text-align:center;max-width:380px;width:92%;position:relative}
.qr-title{font-family:'Orbitron',sans-serif;font-size:16px;color:var(--gold);margin-bottom:6px}
.qr-sub{font-size:13px;color:var(--text-dim);margin-bottom:16px;letter-spacing:1px}
.qr-img-wrap{width:220px;height:220px;margin:0 auto 14px;border-radius:14px;overflow:hidden;background:#fff;display:flex;align-items:center;justify-content:center}
.qr-img-wrap img{width:100%;height:100%;object-fit:contain}
.qr-amount{font-family:'Orbitron',sans-serif;font-size:28px;color:var(--gold);margin-bottom:8px;letter-spacing:1px}
.qr-amount-label{font-size:11px;color:var(--text-dim);letter-spacing:2px;text-transform:uppercase;margin-bottom:20px}
.qr-close{background:linear-gradient(135deg,#ff6b00,#ff0054);border:none;border-radius:10px;color:#fff;font-family:'Rajdhani',sans-serif;font-weight:700;font-size:14px;padding:10px 28px;cursor:pointer;transition:filter .2s}
.qr-close:hover{filter:brightness(1.15)}
.bill-popup-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.82);z-index:10000;align-items:center;justify-content:center;backdrop-filter:blur(10px);padding:16px}
.bill-popup-overlay.show{display:flex;animation:fadeIn .25s ease}
.bill-popup-box{background:#0d001e;border:1.5px solid rgba(255,200,0,.28);border-radius:22px;padding:28px;max-width:560px;width:100%;max-height:90vh;overflow-y:auto;position:relative;box-shadow:0 20px 60px rgba(0,0,0,.7)}
.bill-popup-close{position:absolute;top:14px;right:16px;background:rgba(255,50,50,.1);border:1px solid rgba(255,50,50,.35);color:#ff6b6b;border-radius:8px;padding:4px 13px;font-family:'Rajdhani',sans-serif;font-weight:700;font-size:14px;cursor:pointer;transition:background .2s}
.bill-popup-close:hover{background:rgba(255,50,50,.28)}
.bill-popup-title{font-family:'Orbitron',sans-serif;font-size:16px;color:var(--gold);margin-bottom:18px;padding-right:60px}
.bill-popup-meta{background:rgba(255,255,255,.03);border-radius:12px;padding:14px 16px;margin-bottom:16px;display:grid;grid-template-columns:1fr 1fr;gap:8px 16px}
.bill-popup-meta-item{font-size:13px}
.bill-popup-meta-item span{color:var(--text-dim);font-size:10px;letter-spacing:1.5px;text-transform:uppercase;display:block;margin-bottom:2px}
.bill-popup-grand{display:flex;justify-content:space-between;align-items:center;background:rgba(255,204,68,.06);border:1px solid rgba(255,204,68,.2);border-radius:12px;padding:13px 18px;margin-bottom:16px}
.bill-popup-grand span:first-child{font-size:11px;color:var(--text-dim);letter-spacing:1.5px;text-transform:uppercase}
.bill-popup-grand span:last-child{font-family:'Orbitron',sans-serif;font-size:22px;color:var(--gold)}
.bill-popup-actions{display:flex;gap:10px;flex-wrap:wrap}
.bill-popup-loading{text-align:center;padding:40px;color:var(--text-dim);font-size:14px;letter-spacing:1px}
.bill-popup-err{color:#ff6b6b;text-align:center;padding:30px;font-size:14px}
.saved-badge{display:inline-block;padding:2px 8px;background:rgba(0,200,83,.12);border:1px solid rgba(0,200,83,.3);color:#00e676;border-radius:5px;font-size:10px;font-weight:700;letter-spacing:1px;margin-left:6px;vertical-align:middle}
.cart-section{margin-top:22px;border-top:1px solid rgba(255,200,0,.12);padding-top:20px}
.cart-title{font-family:'Orbitron',sans-serif;font-size:13px;color:var(--gold);letter-spacing:1px;margin-bottom:14px}
.cart-table{width:100%;border-collapse:collapse}
.cart-table th{font-size:10px;letter-spacing:2px;text-transform:uppercase;color:var(--text-dim);padding:8px 10px;border-bottom:1px solid rgba(255,255,255,.07);text-align:left}
.cart-table td{padding:9px 10px;font-size:14px;border-bottom:1px solid rgba(255,255,255,.045)}
.cart-table th.num,.cart-table td.num{text-align:right}
.cart-total-bar{display:flex;justify-content:space-between;align-items:center;margin-top:14px;padding:13px 18px;background:rgba(255,200,0,.05);border-radius:12px;border:1px solid rgba(255,200,0,.12)}
.cart-total-label{font-size:12px;color:var(--text-dim);letter-spacing:1.5px;text-transform:uppercase}
.cart-total-val{font-family:'Orbitron',sans-serif;font-size:18px;color:var(--gold)}
.cart-empty{color:var(--text-dim);font-size:13px;letter-spacing:1px;text-align:center;padding:24px;border:1px dashed rgba(255,200,0,.15);border-radius:12px}
.cart-grand-row td{border-top:1px solid rgba(255,200,0,.2);padding-top:12px;font-family:'Orbitron',sans-serif;font-size:13px;color:var(--gold);font-weight:700}
.cart-tax-row td{border-bottom:none;padding:5px 10px;font-size:13px;color:var(--text-dim)}
.bill-card{background:rgba(255,255,255,.03);border:1px solid rgba(255,200,0,.22);border-radius:18px;padding:24px;margin-top:22px}
.bill-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;font-family:'Orbitron',sans-serif;font-size:14px;color:var(--gold)}
.bill-no{font-size:10px;color:#00ffcc;letter-spacing:2px;font-family:'Orbitron',sans-serif}
.bill-contact{font-size:12px;color:var(--text-dim);line-height:1.7;margin-bottom:14px;padding:10px 14px;border:1px dashed rgba(255,200,68,.2);border-radius:10px}
.bill-contact strong{color:var(--gold);letter-spacing:1px}
.bill-meta{display:flex;justify-content:space-between;font-size:13px;color:var(--text-dim);margin-bottom:12px;gap:16px;flex-wrap:wrap}
.bill-items{border-top:1px solid rgba(255,255,255,.07);border-bottom:1px solid rgba(255,255,255,.07);padding:14px 0;margin-bottom:14px}
.bill-item{display:flex;justify-content:space-between;padding:6px 0;font-size:14px;gap:12px;flex-wrap:wrap}
.bill-name{color:rgba(240,200,100,.8)}
.bill-tax{margin-bottom:12px}
.bill-tax div{display:flex;justify-content:space-between;padding:3px 0;font-size:13px;color:var(--text-dim)}
.bill-total-row{display:flex;justify-content:space-between;align-items:center}
.bill-total-row span:first-child{font-size:12px;color:var(--text-dim);letter-spacing:1.5px;text-transform:uppercase}
.grand{font-family:'Orbitron',sans-serif;font-size:24px;color:var(--gold)}
.report-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:14px;margin-bottom:24px}
.stat-card{background:rgba(255,255,255,.03);border-radius:14px;padding:18px;border:1px solid rgba(255,200,0,.1);text-align:center}
.stat-val{font-family:'Orbitron',sans-serif;font-size:22px;color:var(--gold);margin-bottom:4px}
.stat-lbl{font-size:11px;color:var(--text-dim);letter-spacing:1.5px;text-transform:uppercase}
.filter-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:12px;margin-bottom:18px}
.add-item-box{border:1px solid rgba(255,200,0,.13);border-radius:15px;padding:18px;margin-bottom:18px;background:rgba(255,255,255,.02)}
.add-item-box p{font-size:10px;letter-spacing:2px;text-transform:uppercase;color:var(--text-dim);margin-bottom:13px}
.out-of-stock-warning{display:flex;align-items:center;gap:10px;background:rgba(255,30,30,.08);border:1px solid rgba(255,30,30,.25);border-radius:11px;padding:12px 16px;margin-bottom:16px;font-size:13px;font-weight:600;color:#ff6b6b}
.click-hint{font-size:11px;color:var(--text-dim);letter-spacing:1px;margin-top:10px}
.click-hint span{color:#00c6ff}
.pdf-saving-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:99998;align-items:center;justify-content:center;backdrop-filter:blur(6px)}
.pdf-saving-overlay.show{display:flex}
.pdf-saving-box{background:#0d001e;border:1.5px solid rgba(150,0,255,.4);border-radius:18px;padding:28px 36px;text-align:center}
.pdf-saving-box p{font-family:'Orbitron',sans-serif;font-size:14px;color:var(--gold);margin-top:14px;letter-spacing:1px}
.spinner{width:44px;height:44px;border:4px solid rgba(150,0,255,.2);border-top-color:#c000ff;border-radius:50%;animation:spin .8s linear infinite;margin:0 auto}
@keyframes spin{to{transform:rotate(360deg)}}
.wa-sending-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:99999;align-items:center;justify-content:center;backdrop-filter:blur(8px)}
.wa-sending-overlay.show{display:flex;animation:fadeIn .2s ease}
.wa-sending-box{background:#0a1a0d;border:2px solid rgba(37,211,102,.5);border-radius:22px;padding:36px 40px;text-align:center;max-width:360px;width:92%}
.wa-sending-icon{font-size:48px;margin-bottom:12px;animation:waBounce .6s ease infinite alternate}
@keyframes waBounce{from{transform:scale(1)}to{transform:scale(1.15)}}
.wa-sending-title{font-family:'Orbitron',sans-serif;font-size:15px;color:#25d366;margin-bottom:8px;letter-spacing:1px}
.wa-sending-sub{font-size:13px;color:rgba(180,240,180,.6);letter-spacing:.5px;line-height:1.6}
.history-popup-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:10001;align-items:center;justify-content:center;backdrop-filter:blur(12px);padding:16px}
.history-popup-overlay.show{display:flex;animation:fadeIn .25s ease}
.history-popup-box{background:#0d001e;border:1.5px solid rgba(150,0,255,.4);border-radius:22px;padding:28px;max-width:700px;width:100%;max-height:88vh;overflow-y:auto;position:relative;box-shadow:0 20px 60px rgba(0,0,0,.8)}
.history-popup-close{position:absolute;top:14px;right:16px;background:rgba(255,50,50,.1);border:1px solid rgba(255,50,50,.35);color:#ff6b6b;border-radius:8px;padding:4px 13px;font-family:'Rajdhani',sans-serif;font-weight:700;font-size:14px;cursor:pointer;transition:background .2s}
.history-popup-close:hover{background:rgba(255,50,50,.28)}
.history-popup-title{font-family:'Orbitron',sans-serif;font-size:15px;color:var(--gold);margin-bottom:18px;padding-right:60px;letter-spacing:1px}
.action-badge{display:inline-block;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;letter-spacing:.5px}
.action-ADD{background:rgba(0,230,118,.1);color:#00e676;border:1px solid rgba(0,230,118,.3)}
.action-UPDATE{background:rgba(255,204,68,.1);color:#ffcc44;border:1px solid rgba(255,204,68,.3)}
.action-DELETE{background:rgba(255,48,48,.1);color:#ff3030;border:1px solid rgba(255,48,48,.3)}
.action-SALE_RETAIL{background:rgba(0,229,255,.1);color:#00e5ff;border:1px solid rgba(0,229,255,.3)}
.action-SALE_WHOLESALE{background:rgba(255,143,0,.1);color:#ff8f00;border:1px solid rgba(255,143,0,.3)}
.qty-plus{color:#00e676;font-weight:700}
.qty-minus{color:#ff6b6b;font-weight:700}
@media(max-width:620px){
  .section{padding:18px}
  .tab-btn{padding:9px 13px;font-size:12px}
  .bill-header{flex-direction:column;gap:6px;align-items:flex-start}
  .bill-popup-meta{grid-template-columns:1fr}
  .user-badge{top:10px;left:10px}
  .user-role-pill{padding:5px 10px 5px 8px}
  .user-role-name{font-size:9px}
}
</style>
</head>
<body>

<div class="sparks-container" id="sparks"></div>

<?php
function burst_svg($n,$r_min,$r_max){
    $colors=['#ff6b00','#ffcc00','#ff0080','#00e5ff','#c000ff'];
    $svg='<svg viewBox="0 0 180 180" xmlns="http://www.w3.org/2000/svg">';
    for($i=0;$i<$n;$i++){
        $angle=$i*(360/$n);$len=rand($r_min,$r_max);$rad=deg2rad($angle);
        $x2=round(90+cos($rad)*$len,2);$y2=round(90+sin($rad)*$len,2);
        $c=$colors[$i%count($colors)];
        $svg.="<line x1='90' y1='90' x2='$x2' y2='$y2' stroke='$c' stroke-width='2' opacity='0.7' stroke-linecap='round'/>";
        $svg.="<circle cx='$x2' cy='$y2' r='3' fill='$c' opacity='0.9'/>";
    }
    return $svg.'</svg>';
}
?>
<div class="burst tl"><?php echo burst_svg(18,38,72); ?></div>
<div class="burst tr"><?php echo burst_svg(18,38,72); ?></div>
<div class="burst bl"><?php echo burst_svg(14,28,55); ?></div>
<div class="burst br"><?php echo burst_svg(14,28,55); ?></div>

<!-- USER BADGE -->
<div class="user-badge">
    <div class="user-role-pill" style="--role-color:<?php echo $role_color; ?>">
        <div class="user-role-dot"></div>
        <span class="user-role-name"><?php echo htmlspecialchars($role_label); ?></span>
    </div>
    <span class="user-display-name">&#128100; <?php echo htmlspecialchars($user_name); ?></span>
    <a href="index.html" class="btn-logout">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
            <polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>
        </svg>
        Logout
    </a>
</div>

<!-- GPay QR Overlay -->
<div class="qr-overlay" id="qrOverlay" onclick="closeQR(event)">
    <div class="qr-box">
        <div class="qr-title">&#128242; GPay QR</div>
        <div class="qr-sub">Scan to pay via UPI</div>
        <div class="qr-img-wrap"><img id="qrAmountImg" src="" alt="GPay QR"></div>
        <div class="qr-amount" id="qrAmountDisplay">&#8377; 0.00</div>
        <div class="qr-amount-label">Grand Total Amount (incl. GST)</div>
        <button class="qr-close" onclick="closeQR()">&#10005; Close</button>
    </div>
</div>

<!-- PDF Spinner -->
<div class="pdf-saving-overlay" id="pdfSavingOverlay">
    <div class="pdf-saving-box">
        <div class="spinner"></div>
        <p id="pdfSavingMsg">Saving PDF…</p>
    </div>
</div>

<!-- WhatsApp Sending Overlay -->
<div class="wa-sending-overlay" id="waSendingOverlay">
    <div class="wa-sending-box">
        <div class="wa-sending-icon">📲</div>
        <div class="wa-sending-title">Opening WhatsApp…</div>
        <div class="wa-sending-sub">PDF is downloading &amp; WhatsApp is opening with your bill summary.</div>
    </div>
</div>

<!-- BILL DETAIL POPUP -->
<div class="bill-popup-overlay" id="billPopupOverlay" onclick="closeBillPopup(event)">
    <div class="bill-popup-box" id="billPopupBox">
        <button class="bill-popup-close" onclick="closeBillPopup()">&#10005; Close</button>
        <div id="billPopupContent">
            <div class="bill-popup-loading">&#9203; Loading bill details…</div>
        </div>
    </div>
</div>

<!-- STOCK HISTORY POPUP -->
<div class="history-popup-overlay" id="historyPopupOverlay" onclick="closeHistoryPopup(event)">
    <div class="history-popup-box">
        <button class="history-popup-close" onclick="closeHistoryPopup()">&#10005; Close</button>
        <div id="historyPopupContent">
            <div class="bill-popup-loading">&#9203; Loading history…</div>
        </div>
    </div>
</div>

<header>
    <div class="header-badge"><span>&#127879; Official System</span></div>
    <h1>AKV TRADERS</h1>
    <p class="tagline">Fireworks Inventory &amp; Sales Management &bull; <?php echo htmlspecialchars($SHOP['place']); ?></p>
    <div class="shop-contact">
        <span>&#128100; <strong><?php echo htmlspecialchars($SHOP['contact']); ?></strong></span>
        <span>&#128222; <?php echo htmlspecialchars($SHOP['phone1']); ?></span>
        <span>&#128222; <?php echo htmlspecialchars($SHOP['phone2']); ?></span>
        <span>&#128205; Sivakasi</span>
    </div>
</header>

<div class="deco-divider"><span>&#10022;</span></div>

<input type="hidden" id="php_active_tab" value="<?php echo htmlspecialchars($active_tab); ?>">

<div class="container">

<div class="tabs">
    <button class="tab-btn t-add"       onclick="show('add')">&#127878; Add Product</button>
    <button class="tab-btn t-edit"      onclick="show('editpanel')" id="editTabBtn" style="display:none">&#9998; Edit Product</button>
    <button class="tab-btn t-inventory" onclick="show('inventory')">&#128230; Inventory</button>
    <button class="tab-btn t-retail"    onclick="show('retail')">&#129534; Retail Sale</button>
    <button class="tab-btn t-wholesale" onclick="show('wholesale')">&#127978; Wholesale</button>
    <button class="tab-btn t-report"    onclick="show('report')">&#128202; Reports</button>
</div>

<!-- ==================== ADD PRODUCT ==================== -->
<div id="add" class="section">
    <div class="section-title"><span class="s-icon">&#127878;</span> Add New Product</div>
    <?php if (!empty($msg) && isset($_POST['add'])) echo $msg; ?>
    <form method="POST">
        <div class="form-grid">
            <div class="field"><label>Product Name</label><input type="text" name="name" placeholder="e.g. Golden Sparkle 500g" required></div>
            <div class="field"><label>Price (&#8377;)</label><input type="number" name="price" placeholder="0.00" step="0.01" min="0" required></div>
            <div class="field"><label>Quantity (pcs)</label><input type="number" name="qty" placeholder="0" min="0" required></div>
        </div>
        <button type="submit" name="add" class="btn btn-add">&#128640; Add Product</button>
    </form>
</div>

<!-- ==================== EDIT PRODUCT ==================== -->
<div id="editpanel" class="section">
    <div class="section-title"><span class="s-icon">&#9998;</span> Edit Product</div>
    <?php if (!empty($msg) && isset($_POST['update'])) echo $msg; ?>
    <?php if ($editData): ?>
    <form method="POST" action="?tab=inventory">
        <input type="hidden" name="id" value="<?php echo $editData['id']; ?>">
        <div class="form-grid">
            <div class="field"><label>Product Name</label><input type="text" name="name" value="<?php echo htmlspecialchars($editData['name']); ?>" required></div>
            <div class="field"><label>Price (&#8377;)</label><input type="number" name="price" step="0.01" min="0" value="<?php echo $editData['price']; ?>" required></div>
            <div class="field"><label>Quantity (pcs)</label><input type="number" name="qty" min="0" value="<?php echo $editData['quantity']; ?>" required></div>
        </div>
        <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
            <button type="submit" name="update" class="btn btn-update">&#9889; Update Product</button>
            <a href="?tab=inventory" style="color:var(--text-dim);font-size:13px;text-decoration:none;">&#8592; Cancel</a>
        </div>
    </form>
    <?php else: ?>
        <p style="color:var(--text-dim);letter-spacing:1px;font-size:14px;">Select a product to edit from the Inventory tab.</p>
    <?php endif; ?>
</div>

<!-- ==================== INVENTORY ==================== -->
<div id="inventory" class="section">
    <div class="section-title"><span class="s-icon">&#128230;</span> Current Inventory</div>
    <?php if (!empty($msg_inv)) echo $msg_inv; ?>
    <div class="tbl-wrap">
        <table>
            <thead><tr><th>#</th><th>Product Name</th><th>Barcode</th><th>Price &#8377;</th><th>Stock</th><th>Edit</th><th>History</th><th>Delete</th></tr></thead>
            <tbody>
            <?php
            $res = $conn->query("SELECT * FROM products ORDER BY quantity ASC");
            while ($r = $res->fetch_assoc()):
                $qtyClass = $r['quantity']==0 ? 'qty-zero' : ($r['quantity']<10 ? 'qty-low' : 'qty-ok');
            ?>
            <tr>
                <td><?php echo $r['id']; ?></td>
                <td><?php echo htmlspecialchars($r['name']); ?></td>
                <td class="barcode"><?php echo $r['barcode']; ?></td>
                <td>&#8377;<?php echo number_format($r['price'],2); ?></td>
                <td><span class="qty-badge <?php echo $qtyClass; ?>"><?php echo $r['quantity']; ?> pcs</span></td>
                <td><a href="?edit=<?php echo $r['id']; ?>" class="edit-link">&#9998; Edit</a></td>
                <td>
                    <button class="btn-view-history" onclick="openHistoryPopup(<?php echo $r['id']; ?>, '<?php echo htmlspecialchars($r['name'], ENT_QUOTES); ?>')">&#128203; Log</button>
                </td>
                <td>
                <?php if ($r['quantity']==0): ?>
                    <form method="POST" style="display:inline" onsubmit="return confirm('Delete permanently?')">
                        <input type="hidden" name="delete_id" value="<?php echo $r['id']; ?>">
                        <button type="submit" name="delete_zero" class="btn btn-delete-zero">&#128465; Delete</button>
                    </form>
                <?php else: ?>
                    <span style="color:var(--text-dim);font-size:12px;">—</span>
                <?php endif; ?>
                </td>
            </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
    <p style="margin-top:12px;font-size:11px;color:var(--text-dim);letter-spacing:1px;">&#9888; Red = out of stock (deletable). Orange = low stock (&lt;10). Click <strong>Log</strong> to view stock change history.</p>
</div>

<!-- ==================== RETAIL SALE ==================== -->
<div id="retail" class="section">
    <div class="section-title"><span class="s-icon">&#129534;</span> Retail Sale</div>
    <?php if (!empty($retail_bill)) echo $retail_bill; ?>
    <?php if (empty($available_products)): ?>
        <div class="out-of-stock-warning">&#9888; All products are out of stock.</div>
    <?php else: ?>
    <form method="POST" id="retailForm">
        <input type="hidden" name="cart_data" id="cart_data_input" value="[]">
        <input type="hidden" name="checkout_token" id="r_checkout_token" value="">
        <div class="form-grid">
            <div class="field"><label>Customer Name</label><input name="customer" id="r_customer" placeholder="Full name" required></div>
            <div class="field"><label>Phone Number</label><input name="phone" id="r_phone" placeholder="+91 XXXXX XXXXX" required></div>
            <div class="field">
                <label>GST % (editable)</label>
                <input type="number" name="gst_percent" id="r_gst" value="18" min="0" max="100" step="0.01" required oninput="renderCart('retail')">
                <span class="gst-hint">Split equally into CGST + SGST</span>
            </div>
        </div>
        <div class="payment-section">
            <span class="payment-label">Payment Method</span>
            <div class="payment-opts">
                <input type="radio" name="payment_mode" id="r_pay_cash"  class="pay-opt" value="Cash"     checked>
                <label for="r_pay_cash"><span>💵</span> Cash</label>
                <input type="radio" name="payment_mode" id="r_pay_gpay"  class="pay-opt" value="GPay">
                <label for="r_pay_gpay"><span>📱</span> GPay</label>
                <input type="radio" name="payment_mode" id="r_pay_gpayqr" class="pay-opt" value="GPay QR">
                <label for="r_pay_gpayqr" onclick="triggerQR('retail')"><span>&#128247;</span> GPay QR</label>
            </div>
        </div>
        <div class="add-item-box">
            <p>&#43; Add Item to Cart</p>
            <div class="form-grid" style="margin-bottom:12px;">
                <div class="field">
                    <label>Select Product</label>
                    <select id="r_product_select" onchange="fillBarcode('r')">
                        <option value="">— Select product —</option>
                        <?php foreach ($available_products as $ap): ?>
                        <option value="<?php echo $ap['barcode']; ?>" data-stock="<?php echo $ap['quantity']; ?>">
                            <?php echo htmlspecialchars($ap['name']); ?> (<?php echo $ap['barcode']; ?>) — Stock: <?php echo $ap['quantity']; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field"><label>Barcode</label><input type="text" id="r_barcode" placeholder="Or type barcode"></div>
                <div class="field"><label>Quantity</label><input type="number" id="r_qty" placeholder="Units" min="1" value="1"></div>
            </div>
            <button type="button" class="btn btn-cart" onclick="addToCart('retail')">&#43; Add to Cart</button>
        </div>
        <div class="cart-section">
            <div class="cart-title">&#128722; Cart Items</div>
            <div id="r_cart_empty" class="cart-empty">No items added yet.</div>
            <table class="cart-table" id="r_cart_table" style="display:none;">
                <thead><tr><th>#</th><th>Product</th><th>Barcode</th><th class="num">Unit Price</th><th class="num">Qty</th><th class="num">Amount</th><th></th></tr></thead>
                <tbody id="r_cart_body"></tbody>
                <tfoot id="r_cart_foot"></tfoot>
            </table>
            <div class="cart-total-bar" id="r_total_bar" style="display:none;">
                <span class="cart-total-label">&#128200; Grand Total (incl. GST)</span>
                <span class="cart-total-val" id="r_total_amount">&#8377;0.00</span>
            </div>
        </div>
        <button type="submit" name="retail_checkout" class="btn btn-checkout" id="r_checkout_btn" style="display:none;">&#128203; Generate Bill &amp; Checkout</button>
    </form>
    <?php endif; ?>
</div>

<!-- ==================== WHOLESALE ==================== -->
<div id="wholesale" class="section">
    <div class="section-title"><span class="s-icon">&#127978;</span> Wholesale Sale</div>
    <?php if (!empty($ws_bill)) echo $ws_bill; ?>
    <?php if (empty($available_products)): ?>
        <div class="out-of-stock-warning">&#9888; All products are out of stock.</div>
    <?php else: ?>
    <form method="POST" id="wsForm">
        <input type="hidden" name="ws_cart_data" id="ws_cart_data_input" value="[]">
        <input type="hidden" name="checkout_token" id="ws_checkout_token" value="">
        <div class="form-grid">
            <div class="field"><label>Party Name</label><input name="party" id="ws_party" placeholder="Business / party name" required></div>
            <div class="field"><label>Phone</label><input name="phone" id="ws_phone" placeholder="+91 XXXXX XXXXX" required></div>
            <div class="field"><label>Address</label><input name="address" id="ws_address" placeholder="Full address" required></div>
            <div class="field">
                <label>GST % (editable)</label>
                <input type="number" name="gst_percent" id="ws_gst" value="18" min="0" max="100" step="0.01" required oninput="renderCart('ws')">
                <span class="gst-hint">Split equally into CGST + SGST</span>
            </div>
        </div>
        <div class="payment-section">
            <span class="payment-label">Payment Method</span>
            <div class="payment-opts">
                <input type="radio" name="payment_mode" id="ws_pay_cash"  class="pay-opt" value="Cash"     checked>
                <label for="ws_pay_cash"><span>💵</span> Cash</label>
                <input type="radio" name="payment_mode" id="ws_pay_gpay"  class="pay-opt" value="GPay">
                <label for="ws_pay_gpay"><span>📱</span> GPay</label>
                <input type="radio" name="payment_mode" id="ws_pay_gpayqr" class="pay-opt" value="GPay QR">
                <label for="ws_pay_gpayqr" onclick="triggerQR('ws')"><span>&#128247;</span> GPay QR</label>
            </div>
        </div>
        <div class="add-item-box">
            <p>&#43; Add Item to Cart</p>
            <div class="form-grid" style="margin-bottom:12px;">
                <div class="field">
                    <label>Select Product</label>
                    <select id="ws_product_select" onchange="fillBarcode('ws')">
                        <option value="">— Select product —</option>
                        <?php foreach ($available_products as $ap): ?>
                        <option value="<?php echo $ap['barcode']; ?>" data-stock="<?php echo $ap['quantity']; ?>">
                            <?php echo htmlspecialchars($ap['name']); ?> (<?php echo $ap['barcode']; ?>) — Stock: <?php echo $ap['quantity']; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field"><label>Barcode</label><input type="text" id="ws_barcode" placeholder="Or type barcode"></div>
                <div class="field"><label>Quantity</label><input type="number" id="ws_qty" placeholder="Units" min="1" value="1"></div>
            </div>
            <button type="button" class="btn btn-cart" onclick="addToCart('ws')">&#43; Add to Cart</button>
        </div>
        <div class="cart-section">
            <div class="cart-title">&#128722; Cart Items</div>
            <div id="ws_cart_empty" class="cart-empty">No items added yet.</div>
            <table class="cart-table" id="ws_cart_table" style="display:none;">
                <thead><tr><th>#</th><th>Product</th><th>Barcode</th><th class="num">Unit Price</th><th class="num">Qty</th><th class="num">Amount</th><th></th></tr></thead>
                <tbody id="ws_cart_body"></tbody>
                <tfoot id="ws_cart_foot"></tfoot>
            </table>
            <div class="cart-total-bar" id="ws_total_bar" style="display:none;">
                <span class="cart-total-label">&#128200; Grand Total (incl. GST)</span>
                <span class="cart-total-val" id="ws_total_amount">&#8377;0.00</span>
            </div>
        </div>
        <button type="submit" name="wholesale_checkout" class="btn btn-ws-checkout" id="ws_checkout_btn" style="display:none;">&#127978; Generate Invoice &amp; Checkout</button>
    </form>
    <?php endif; ?>
</div>

<!-- ==================== REPORTS ==================== -->
<div id="report" class="section">
    <div class="section-title"><span class="s-icon">&#128202;</span> Sales Reports</div>
    <form method="GET" action="">
        <input type="hidden" name="tab" value="report">
        <div class="filter-grid">
            <div class="field"><label>By Date</label><input type="date" name="date" value="<?php echo htmlspecialchars($_GET['date']??''); ?>"></div>
            <div class="field"><label>By Month</label><input type="month" name="month" value="<?php echo htmlspecialchars($_GET['month']??''); ?>"></div>
            <div class="field"><label>Party / Customer Name</label><input type="text" name="party" placeholder="Filter name..." value="<?php echo htmlspecialchars($_GET['party']??''); ?>"></div>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;">
            <button class="btn btn-filter" type="submit">&#128269; Apply Filter</button>
            <a href="?tab=report" class="btn" style="background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.15);color:var(--text);">&#10005; Clear</a>
        </div>
    </form>
    <?php
    $date_filter  = $_GET['date']  ?? '';
    $month_filter = $_GET['month'] ?? '';
    $party_filter = $_GET['party'] ?? '';
    $r_where  = "1=1";
    $ws_where = "1=1";
    function esc_sql($v,$c){ return $c->real_escape_string($v); }
    if (!empty($date_filter))  { $d=esc_sql($date_filter,$conn);  $r_where.=" AND DATE(sale_date)='$d'";               $ws_where.=" AND DATE(sale_date)='$d'"; }
    if (!empty($month_filter)) { $m=esc_sql($month_filter,$conn); $r_where.=" AND DATE_FORMAT(sale_date,'%Y-%m')='$m'"; $ws_where.=" AND DATE_FORMAT(sale_date,'%Y-%m')='$m'"; }
    if (!empty($party_filter)) { $p=esc_sql($party_filter,$conn); $r_where.=" AND customer_name LIKE '%$p%'";           $ws_where.=" AND party_name LIKE '%$p%'"; }
    // Revenue includes GST (taxable amount + CGST + SGST)
    $r_total  = $conn->query("SELECT COUNT(*) as cnt,COALESCE(SUM(total+COALESCE(cgst,0)+COALESCE(sgst,0)),0) as tot FROM retail_sales WHERE $r_where")->fetch_assoc();
    $ws_total = $conn->query("SELECT COUNT(*) as cnt,COALESCE(SUM(total+COALESCE(cgst,0)+COALESCE(sgst,0)),0) as tot FROM wholesale_sales WHERE $ws_where")->fetch_assoc();
    $grand_total = $r_total['tot'] + $ws_total['tot'];
    ?>
    <div class="deco-divider" style="margin:24px 0 18px;"><span>&#10022;</span></div>
    <div class="report-stats">
        <div class="stat-card"><div class="stat-val">&#8377;<?php echo number_format($r_total['tot'],2); ?></div><div class="stat-lbl">&#129534; Retail Revenue</div></div>
        <div class="stat-card"><div class="stat-val">&#8377;<?php echo number_format($ws_total['tot'],2); ?></div><div class="stat-lbl">&#127978; Wholesale Revenue</div></div>
        <div class="stat-card"><div class="stat-val">&#8377;<?php echo number_format($grand_total,2); ?></div><div class="stat-lbl">&#128200; Total Revenue</div></div>
        <div class="stat-card"><div class="stat-val"><?php echo (int)$r_total['cnt']+(int)$ws_total['cnt']; ?></div><div class="stat-lbl">&#128203; Transactions</div></div>
    </div>

    <!-- RETAIL SALES TABLE -->
    <div class="section-title" style="font-size:15px;margin-bottom:8px;"><span class="s-icon" style="background:rgba(0,200,83,.15);font-size:16px;">&#129534;</span> Retail Sales</div>
    <p class="click-hint" style="margin-bottom:10px;">&#128073; <span>Click any row</span> to view bill &amp; download PDF</p>
    <div class="tbl-wrap">
        <table>
            <thead><tr><th>Bill No</th><th>Customer</th><th>Phone</th><th>Amount &#8377;</th><th>GST &#8377;</th><th>Total &#8377;</th><th>Date &amp; Time</th><th>PDF</th></tr></thead>
            <tbody>
            <?php
            $res = $conn->query("SELECT bill_no,customer_name,phone,SUM(total) as base,SUM(COALESCE(cgst,0)+COALESCE(sgst,0)) as gst,MIN(sale_date) as sale_date FROM retail_sales WHERE $r_where GROUP BY bill_no,customer_name,phone ORDER BY sale_date DESC");
            $has_r = false;
            while ($r = $res->fetch_assoc()):
                $has_r = true;
                $hr = $conn->query("SELECT id FROM retail_bill_pdfs WHERE ref_no='{$conn->real_escape_string($r['bill_no'])}' LIMIT 1");
                $has_pdf = $hr && $hr->num_rows > 0;
            ?>
            <tr class="report-row" onclick="openBillPopup('retail','<?php echo htmlspecialchars($r['bill_no'],ENT_QUOTES); ?>')">
                <td class="barcode"><?php echo htmlspecialchars($r['bill_no']); ?></td>
                <td><?php echo htmlspecialchars($r['customer_name']); ?></td>
                <td><?php echo htmlspecialchars($r['phone']); ?></td>
                <td>&#8377;<?php echo number_format($r['base'],2); ?></td>
                <td>&#8377;<?php echo number_format($r['gst'],2); ?></td>
                <td><strong>&#8377;<?php echo number_format($r['base']+$r['gst'],2); ?></strong></td>
                <td><?php echo $r['sale_date']; ?></td>
                <td><?php echo $has_pdf ? "<span class='saved-badge'>&#10003; Saved</span>" : "<span style='color:var(--text-dim);font-size:12px;'>—</span>"; ?></td>
            </tr>
            <?php endwhile;
            if (!$has_r): ?><tr><td colspan="8" style="text-align:center;color:var(--text-dim);padding:24px;">No retail sales found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="deco-divider" style="margin:26px 0 18px;"><span>&#10022;</span></div>

    <!-- WHOLESALE SALES TABLE -->
    <div class="section-title" style="font-size:15px;margin-bottom:8px;"><span class="s-icon" style="background:rgba(255,150,0,.15);font-size:16px;">&#127978;</span> Wholesale Sales</div>
    <p class="click-hint" style="margin-bottom:10px;">&#128073; <span>Click any row</span> to view invoice &amp; download PDF</p>
    <div class="tbl-wrap">
        <table>
            <thead><tr><th>Invoice No</th><th>Party</th><th>Phone</th><th>Address</th><th>Amount &#8377;</th><th>GST &#8377;</th><th>Total &#8377;</th><th>Date &amp; Time</th><th>PDF</th></tr></thead>
            <tbody>
            <?php
            $res = $conn->query("SELECT inv_no,party_name,phone,address,SUM(total) as base,SUM(COALESCE(cgst,0)+COALESCE(sgst,0)) as gst,MIN(sale_date) as sale_date FROM wholesale_sales WHERE $ws_where GROUP BY inv_no,party_name,phone,address ORDER BY sale_date DESC");
            $has_ws = false;
            while ($r = $res->fetch_assoc()):
                $has_ws = true;
                $inv = $r['inv_no'] ?: $r['party_name'];
                $hw = $conn->query("SELECT id FROM wholesale_bill_pdfs WHERE ref_no='{$conn->real_escape_string($inv)}' LIMIT 1");
                $has_pdf = $hw && $hw->num_rows > 0;
            ?>
            <tr class="report-row" onclick="openBillPopup('wholesale','<?php echo htmlspecialchars($inv,ENT_QUOTES); ?>')">
                <td class="barcode"><?php echo htmlspecialchars($inv); ?></td>
                <td><?php echo htmlspecialchars($r['party_name']); ?></td>
                <td><?php echo htmlspecialchars($r['phone']); ?></td>
                <td><?php echo htmlspecialchars($r['address']); ?></td>
                <td>&#8377;<?php echo number_format($r['base'],2); ?></td>
                <td>&#8377;<?php echo number_format($r['gst'],2); ?></td>
                <td><strong>&#8377;<?php echo number_format($r['base']+$r['gst'],2); ?></strong></td>
                <td><?php echo $r['sale_date']; ?></td>
                <td><?php echo $has_pdf ? "<span class='saved-badge'>&#10003; Saved</span>" : "<span style='color:var(--text-dim);font-size:12px;'>—</span>"; ?></td>
            </tr>
            <?php endwhile;
            if (!$has_ws): ?><tr><td colspan="9" style="text-align:center;color:var(--text-dim);padding:24px;">No wholesale sales found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

</div><!-- /report -->

</div><!-- /container -->

<div class="deco-divider"><span>&#127879;</span></div>
<p style="text-align:center;font-size:11px;color:rgba(240,200,100,.25);letter-spacing:2.5px;padding-bottom:34px;text-transform:uppercase;">AKV Traders &bull; Sivakasi &bull; All Rights Reserved</p>

<script>
// ═══════════════════════════════════════════════════════════════════════════════
// SHOP DETAILS (from PHP – edit them at the top of this file)
// ═══════════════════════════════════════════════════════════════════════════════
const SHOP = <?php echo json_encode($SHOP); ?>;

// ═══════════════════════════════════════════════════════════════════════════════
// TAB SWITCHER
// ═══════════════════════════════════════════════════════════════════════════════
function show(id) {
    document.querySelectorAll('.section').forEach(s => s.classList.remove('active'));
    document.getElementById(id).classList.add('active');
}
(function(){
    const phpTab = document.getElementById('php_active_tab').value;
    const params = new URLSearchParams(location.search);
    const isEdit = params.get('edit');
    if (isEdit) { show('editpanel'); document.getElementById('editTabBtn').style.display='inline-block'; }
    else if (phpTab && phpTab !== 'add') show(phpTab);
    else show('add');
})();

// ═══════════════════════════════════════════════════════════════════════════════
// ONE-TIME CHECKOUT TOKENS
// ═══════════════════════════════════════════════════════════════════════════════
function genToken(){ return Date.now().toString(36) + Math.random().toString(36).slice(2,8); }
document.getElementById('r_checkout_token').value  = genToken();
document.getElementById('ws_checkout_token').value = genToken();

document.getElementById('retailForm').addEventListener('submit', function(){
    setTimeout(() => { document.getElementById('r_checkout_token').value = genToken(); }, 500);
});
document.getElementById('wsForm') && document.getElementById('wsForm').addEventListener('submit', function(){
    setTimeout(() => { document.getElementById('ws_checkout_token').value = genToken(); }, 500);
});

// ═══════════════════════════════════════════════════════════════════════════════
// GST HELPERS (dynamic – percentage is read from the GST % box every time)
// ═══════════════════════════════════════════════════════════════════════════════
function fmtPct(v){ return String(parseFloat(Number(v||0).toFixed(2))); }
function round2(v){ return Math.round((Number(v)+Number.EPSILON)*100)/100; }

function getGstPct(type){
    const el = document.getElementById((type==='retail'?'r':'ws')+'_gst');
    let v = parseFloat(el && el.value);
    if (isNaN(v) || v < 0) v = 0;
    if (v > 100) v = 100;
    return v;
}

// Same maths as the server: CGST = SGST = (amount × GST%) ÷ 200 per line
function calcTotals(items, pct){
    let sub = 0, cg = 0;
    items.forEach(i => { const s = i.price * i.qty; sub += s; cg += round2(s * pct / 200); });
    sub = round2(sub); cg = round2(cg);
    return { pct: pct, sub: sub, cgst: cg, sgst: cg, grand: round2(sub + cg + cg) };
}

// ═══════════════════════════════════════════════════════════════════════════════
// PRODUCT MAP & CART
// ═══════════════════════════════════════════════════════════════════════════════
function fillBarcode(prefix) {
    const sel = document.getElementById(prefix + '_product_select');
    document.getElementById(prefix === 'r' ? 'r_barcode' : 'ws_barcode').value = sel.value;
}

const productMap = {
    <?php foreach ($available_products as $ap): ?>
    "<?php echo $ap['barcode']; ?>": { name: <?php echo json_encode($ap['name']); ?>, price: <?php echo (float)$ap['price']; ?>, stock: <?php echo (int)$ap['quantity']; ?> },
    <?php endforeach; ?>
};

const carts = { retail: [], ws: [] };

function addToCart(type) {
    const prefix = type === 'retail' ? 'r' : 'ws';
    const barcode = document.getElementById(prefix + '_barcode').value.trim();
    const qty = parseInt(document.getElementById(prefix + '_qty').value) || 1;
    if (!barcode) { showAlert('⚠️ Please select or enter a barcode.', 'warn'); return; }
    const prod = productMap[barcode];
    if (!prod)  { showAlert('❌ Barcode not found in available products!', 'error'); return; }
    if (prod.stock === 0) { showAlert('🚫 Product is OUT OF STOCK!', 'error'); return; }
    const existing = carts[type].find(i => i.barcode === barcode);
    const inCart = existing ? existing.qty : 0;
    if (inCart + qty > prod.stock) { showAlert(`⚠️ Only ${prod.stock} pcs available. Already in cart: ${inCart}.`, 'warn'); return; }
    if (existing) existing.qty += qty;
    else carts[type].push({ barcode, qty, name: prod.name, price: prod.price });
    document.getElementById(prefix + '_barcode').value = '';
    document.getElementById(prefix + '_qty').value = 1;
    document.getElementById(prefix + '_product_select').value = '';
    renderCart(type);
}

function removeFromCart(type, index) { carts[type].splice(index,1); renderCart(type); }

function renderCart(type) {
    const prefix = type === 'retail' ? 'r' : 'ws';
    const items = carts[type];
    const body = document.getElementById(prefix+'_cart_body');
    const foot = document.getElementById(prefix+'_cart_foot');
    const table = document.getElementById(prefix+'_cart_table');
    const empty = document.getElementById(prefix+'_cart_empty');
    const bar   = document.getElementById(prefix+'_total_bar');
    const amtEl = document.getElementById(prefix+'_total_amount');
    const btn   = document.getElementById(prefix+'_checkout_btn');
    const inp   = document.getElementById(type==='retail'?'cart_data_input':'ws_cart_data_input');
    inp.value   = JSON.stringify(items);
    if (!items.length) { table.style.display='none'; empty.style.display='block'; bar.style.display='none'; btn.style.display='none'; return; }
    empty.style.display='none'; table.style.display='table'; bar.style.display='flex'; btn.style.display='block';
    body.innerHTML='';
    items.forEach((item,i)=>{
        const sub=item.price*item.qty;
        const tr=document.createElement('tr');
        tr.innerHTML=`<td>${i+1}</td><td style="color:rgba(240,200,100,.9);font-weight:600;">${esc(item.name)}</td><td style="font-family:'Orbitron',sans-serif;font-size:11px;color:#00ffcc;letter-spacing:1.5px">${item.barcode}</td><td class="num">₹${item.price.toFixed(2)}</td><td class="num">${item.qty}</td><td class="num" style="color:var(--gold);font-weight:700;">₹${sub.toFixed(2)}</td><td><button type="button" class="btn-remove" onclick="removeFromCart('${type}',${i})">✕</button></td>`;
        body.appendChild(tr);
    });
    const g = calcTotals(items, getGstPct(type));
    const half = fmtPct(g.pct/2);
    foot.innerHTML =
        `<tr class="cart-tax-row"><td colspan="5" style="text-align:right;letter-spacing:1.5px;text-transform:uppercase;font-size:11px;">Subtotal (Taxable)</td><td class="num">₹${g.sub.toFixed(2)}</td><td></td></tr>` +
        `<tr class="cart-tax-row"><td colspan="5" style="text-align:right;letter-spacing:1.5px;text-transform:uppercase;font-size:11px;">CGST @ ${half}%</td><td class="num">₹${g.cgst.toFixed(2)}</td><td></td></tr>` +
        `<tr class="cart-tax-row"><td colspan="5" style="text-align:right;letter-spacing:1.5px;text-transform:uppercase;font-size:11px;">SGST @ ${half}%</td><td class="num">₹${g.sgst.toFixed(2)}</td><td></td></tr>` +
        `<tr class="cart-grand-row"><td colspan="5" style="text-align:right;padding-right:10px;font-size:11px;letter-spacing:2px;color:var(--text-dim);text-transform:uppercase;">Grand Total</td><td class="num" style="color:var(--gold);font-family:'Orbitron',sans-serif;font-size:16px;">₹${g.grand.toFixed(2)}</td><td></td></tr>`;
    amtEl.textContent='₹'+g.grand.toFixed(2);
}

document.getElementById('retailForm').addEventListener('submit', function(e){
    if (!carts.retail.length){ e.preventDefault(); showAlert('⚠️ Add at least one item to the cart.','warn'); }
});
document.getElementById('wsForm').addEventListener('submit', function(e){
    if (!carts.ws.length){ e.preventDefault(); showAlert('⚠️ Add at least one item to the cart.','warn'); }
});

// ═══════════════════════════════════════════════════════════════════════════════
// CUSTOM ALERT
// ═══════════════════════════════════════════════════════════════════════════════
function showAlert(msg, type='warn') {
    const ex = document.getElementById('customAlert');
    if (ex) ex.remove();
    const el = document.createElement('div');
    el.id = 'customAlert';
    const styles = {
        error:   'background:linear-gradient(135deg,#ff3030,#ff0054);color:#fff;box-shadow:0 6px 28px rgba(255,30,0,.5)',
        success: 'background:linear-gradient(135deg,#00c853,#00e5ff);color:#001a0a;box-shadow:0 6px 28px rgba(0,200,83,.5)',
        warn:    'background:linear-gradient(135deg,#ff8f00,#ffcc00);color:#1a0500;box-shadow:0 6px 28px rgba(255,150,0,.4)'
    };
    el.style.cssText=`position:fixed;top:24px;left:50%;transform:translateX(-50%);z-index:99999;padding:14px 26px;border-radius:14px;font-family:'Rajdhani',sans-serif;font-weight:700;font-size:15px;letter-spacing:.5px;text-align:center;animation:popupIn .3s ease;max-width:90vw;${styles[type]||styles.warn}`;
    el.textContent=msg;
    document.body.appendChild(el);
    setTimeout(()=>{ el.style.opacity='0'; el.style.transition='opacity .4s'; setTimeout(()=>el.remove(),400); },3500);
}

// ═══════════════════════════════════════════════════════════════════════════════
// GPay QR  (amount = grand total including GST)
// ═══════════════════════════════════════════════════════════════════════════════
const UPI_ID='YourUPIID@bank', UPI_NAME='AKVTraders';
function getCartTotal(ctx){ return calcTotals(carts[ctx]||[], getGstPct(ctx)).grand; }
function triggerQR(ctx){ showQR(getCartTotal(ctx)); }
function showQR(amount){
    const a=amount.toFixed(2);
    const upi=`upi://pay?pa=${encodeURIComponent(UPI_ID)}&pn=${encodeURIComponent(UPI_NAME)}&am=${a}&cu=INR`;
    document.getElementById('qrAmountImg').src=`https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=${encodeURIComponent(upi)}`;
    document.getElementById('qrAmountDisplay').textContent='₹ '+parseFloat(a).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
    document.getElementById('qrOverlay').classList.add('show');
}
function closeQR(e){
    if (!e||e.target===document.getElementById('qrOverlay'))
        document.getElementById('qrOverlay').classList.remove('show');
}

// ═══════════════════════════════════════════════════════════════════════════════
// PDF BUILDER  – formal white layout (navy header, aligned columns, GST summary)
// ═══════════════════════════════════════════════════════════════════════════════
function buildPDFBase64(type, billNo, name, phone, payMode, grand, items, address='', gst=null) {
    const { jsPDF } = window.jspdf;
    const doc = new jsPDF({ unit:'mm', format:'a5', orientation:'portrait' });
    const pw = doc.internal.pageSize.getWidth();    // 148
    const ph = doc.internal.pageSize.getHeight();   // 210

    // ── Formal colour scheme (white paper, navy accents) ─────────────────────
    const NAVY = [31,41,85], GREY = [244,245,249], LINE = [200,205,215];
    const TEXT = [30,30,30], DIM = [100,105,115];
    const M = 8;                       // page margin
    const COL_NO = M+2, COL_PROD = M+10;
    const COL_QTY = 92, COL_PRICE = 116, COL_AMT = pw-M-2;   // right-aligned columns
    const fmt = v => 'Rs.' + Number(v).toFixed(2);

    let y = 0;

    // ── Header ───────────────────────────────────────────────────────────────
    doc.setFont('helvetica','bold'); doc.setFontSize(17); doc.setTextColor(...NAVY);
    doc.text(SHOP.name.toUpperCase(), pw/2, 16, {align:'center'});
    doc.setFont('helvetica','normal'); doc.setFontSize(8.5); doc.setTextColor(...DIM);
    doc.text(SHOP.place, pw/2, 22, {align:'center'});
    doc.text('Contact: ' + SHOP.contact + '   |   Ph: ' + SHOP.phone1 + ' / ' + SHOP.phone2, pw/2, 27, {align:'center'});
    doc.setDrawColor(...NAVY); doc.setLineWidth(0.6); doc.line(M, 31, pw-M, 31);

    // Title bar
    doc.setFillColor(...NAVY); doc.rect(M, 35, pw-2*M, 8, 'F');
    doc.setFont('helvetica','bold'); doc.setFontSize(10); doc.setTextColor(255,255,255);
    doc.text(type==='retail' ? 'RETAIL BILL' : 'WHOLESALE INVOICE', pw/2, 40.5, {align:'center'});

    // ── Bill / customer details ──────────────────────────────────────────────
    const infoRows = [
        [type==='retail' ? 'Bill No' : 'Invoice No', billNo],
        ['Date', new Date().toLocaleString('en-IN')],
        [type==='retail' ? 'Customer' : 'Party', name],
        ['Phone', phone]
    ];
    if (type==='wholesale' && address) infoRows.push(['Address', address]);
    infoRows.push(['Payment', payMode]);

    const infoTop = 47, rowGap = 6;
    const infoH = infoRows.length * rowGap + 4;
    doc.setFillColor(...GREY); doc.setDrawColor(...LINE); doc.setLineWidth(0.3);
    doc.rect(M, infoTop, pw-2*M, infoH, 'FD');
    infoRows.forEach((r,i)=>{
        const yy = infoTop + 6 + i*rowGap - 0.5;
        doc.setFont('helvetica','bold');   doc.setFontSize(8.5); doc.setTextColor(...NAVY);
        doc.text(r[0] + ':', M+3, yy);
        doc.setFont('helvetica','normal'); doc.setTextColor(...TEXT);
        doc.text(String(r[1]).substring(0,52), M+30, yy);
    });
    y = infoTop + infoH + 6;

    // ── Items table ──────────────────────────────────────────────────────────
    const drawHead = () => {
        doc.setFillColor(...NAVY); doc.rect(M, y, pw-2*M, 8, 'F');
        doc.setFont('helvetica','bold'); doc.setFontSize(8); doc.setTextColor(255,255,255);
        const ty = y + 5.4;
        doc.text('#', COL_NO, ty);
        doc.text('PRODUCT', COL_PROD, ty);
        doc.text('QTY', COL_QTY, ty, {align:'right'});
        doc.text('UNIT PRICE', COL_PRICE, ty, {align:'right'});
        doc.text('AMOUNT', COL_AMT, ty, {align:'right'});
        y += 8;                                  // rows start exactly below the header
    };
    drawHead();

    let subtotal = 0;
    items.forEach((item, idx) => {
        const lines = doc.splitTextToSize(String(item.name), 54);
        const rh = Math.max(8, lines.length * 4 + 4);
        if (y + rh > ph - 70) { doc.addPage(); y = 14; drawHead(); }

        if (idx % 2 === 1) { doc.setFillColor(...GREY); doc.rect(M, y, pw-2*M, rh, 'F'); }
        doc.setDrawColor(...LINE); doc.setLineWidth(0.2); doc.line(M, y+rh, pw-M, y+rh);

        const ty = y + 5.4;
        const sub = Number(item.sub || (item.price * item.qty));
        doc.setFont('helvetica','normal'); doc.setFontSize(8.5); doc.setTextColor(...TEXT);
        doc.text(String(idx+1), COL_NO, ty);
        doc.text(lines, COL_PROD, ty);
        doc.text(String(item.qty), COL_QTY, ty, {align:'right'});
        doc.text(fmt(item.price), COL_PRICE, ty, {align:'right'});
        doc.setFont('helvetica','bold');
        doc.text(fmt(sub), COL_AMT, ty, {align:'right'});

        subtotal += sub;
        y += rh;
    });
    doc.setDrawColor(...NAVY); doc.setLineWidth(0.5); doc.line(M, y, pw-M, y);
    y += 8;

    // ── Totals ───────────────────────────────────────────────────────────────
    const g    = gst || { pct:0, cgst:0, sgst:0 };
    const cg   = Number(g.cgst) || 0;
    const sg   = Number(g.sgst) || 0;
    const half = fmtPct((Number(g.pct) || 0) / 2);
    const total = subtotal + cg + sg;

    if (y > ph - 55) { doc.addPage(); y = 14; }
    const lx = pw - 84, rx = pw - M - 2;
    const sumRow = (label, val) => {
        doc.setFont('helvetica','normal'); doc.setFontSize(8.5); doc.setTextColor(...DIM);
        doc.text(label, lx, y);
        doc.setTextColor(...TEXT); doc.text(fmt(val), rx, y, {align:'right'});
        y += 6;
    };
    sumRow('Subtotal (Taxable)', subtotal);
    sumRow('CGST @ ' + half + '%', cg);
    sumRow('SGST @ ' + half + '%', sg);

    y += 1;
    doc.setFillColor(...NAVY); doc.rect(lx - 3, y - 4.5, pw - M - (lx - 3), 10, 'F');
    doc.setFont('helvetica','bold'); doc.setFontSize(9); doc.setTextColor(255,255,255);
    doc.text('GRAND TOTAL', lx, y + 2);
    doc.setFontSize(11);
    doc.text(fmt(total), rx, y + 2.3, {align:'right'});
    y += 16;

    // ── Signature + footer ───────────────────────────────────────────────────
    if (y > ph - 30) { doc.addPage(); y = 14; }
    doc.setFont('helvetica','normal'); doc.setFontSize(8); doc.setTextColor(...DIM);
    doc.text('For ' + SHOP.name.toUpperCase(), pw - M - 2, y, {align:'right'});
    doc.setDrawColor(...LINE); doc.line(pw - 60, y + 12, pw - M - 2, y + 12);
    doc.text('Authorised Signatory', pw - M - 2, y + 16, {align:'right'});

    doc.setDrawColor(...NAVY); doc.setLineWidth(0.4); doc.line(M, ph - 16, pw - M, ph - 16);
    doc.setFontSize(7.5); doc.setTextColor(...DIM);
    doc.text('Thank you for your purchase!  -  ' + SHOP.name, pw/2, ph - 11, {align:'center'});
    doc.text('All fireworks sold subject to local regulations.', pw/2, ph - 7, {align:'center'});

    const arr = new Uint8Array(doc.output('arraybuffer')); let bin = '';
    const chunk = 8192;
    for (let i = 0; i < arr.length; i += chunk) bin += String.fromCharCode(...arr.subarray(i, i + chunk));
    return btoa(bin);
}

// ═══════════════════════════════════════════════════════════════════════════════
// GENERATE + SAVE PDF
// ═══════════════════════════════════════════════════════════════════════════════
async function generateAndSavePDF(type, billNo, name, phone, payMode, grand, items, address='', gst=null) {
    const spinner = document.getElementById('pdfSavingOverlay');
    const msg     = document.getElementById('pdfSavingMsg');
    const b64     = buildPDFBase64(type, billNo, name, phone, payMode, grand, items, address, gst);
    triggerDownload(b64, (type==='retail'?'Bill_':'Invoice_')+billNo+'.pdf');
    msg.textContent = 'Saving PDF to database…';
    spinner.classList.add('show');
    try {
        const fd = new FormData();
        fd.append('save_pdf_ajax','1');
        fd.append('pdf_type', type);
        fd.append('ref_no', String(billNo));
        fd.append('pdf_b64', b64);
        const res = await fetch(location.pathname, { method:'POST', body:fd });
        const data = await res.json();
        spinner.classList.remove('show');
        if (data.ok) showAlert('✅ PDF downloaded & saved!', 'success');
        else showAlert('⚠️ PDF downloaded. DB: '+data.msg, 'warn');
    } catch(e) {
        spinner.classList.remove('show');
        showAlert('⚠️ PDF downloaded but not saved (network error).', 'warn');
    }
}

function triggerDownload(b64, filename) {
    const a = document.createElement('a');
    a.href = 'data:application/pdf;base64,'+b64;
    a.download = filename;
    document.body.appendChild(a); a.click(); document.body.removeChild(a);
}

// ═══════════════════════════════════════════════════════════════════════════════
// AUTO-SAVE on new bill render (runs after page load so the hidden inputs exist)
// ═══════════════════════════════════════════════════════════════════════════════
window.addEventListener('load', async function autoSaveOnLoad(){
    const check = async (type, billNo, name, phone, payMode, grand, items, address, gst) => {
        try {
            const r = await fetch(`${location.pathname}?get_pdf=1&pdf_type=${encodeURIComponent(type)}&ref_no=${encodeURIComponent(billNo)}`);
            const d = await r.json();
            if (d.ok) return;
        } catch(e){}
        const b64 = buildPDFBase64(type, billNo, name, phone, payMode, grand, items, address, gst);
        const fd  = new FormData();
        fd.append('save_pdf_ajax','1');
        fd.append('pdf_type', type);
        fd.append('ref_no', String(billNo));
        fd.append('pdf_b64', b64);
        try {
            const r2 = await fetch(location.pathname, { method:'POST', body:fd });
            const d2 = await r2.json();
            if (d2.ok) {
                const card = document.getElementById(type==='retail'?'retail_bill_card':'ws_bill_card');
                if (card) {
                    const bn = card.querySelector('.bill-no');
                    if (bn && !bn.querySelector('.saved-badge')) {
                        const badge = document.createElement('span');
                        badge.className='saved-badge'; badge.style.marginLeft='8px';
                        badge.innerHTML='&#10003; Saved'; bn.appendChild(badge);
                    }
                }
            }
        } catch(e){}
    };
    const rEl  = document.getElementById('auto_save_retail');
    const wsEl = document.getElementById('auto_save_ws');
    if (rEl)  { try{ const d=JSON.parse(rEl.value);  await check('retail',    d.billNo,d.name,d.phone,d.payMode,d.grand,d.items,'',d.gst); }catch(e){} }
    if (wsEl) { try{ const d=JSON.parse(wsEl.value); await check('wholesale', d.billNo,d.name,d.phone,d.payMode,d.grand,d.items,d.address||'',d.gst); }catch(e){} }
});

// ═══════════════════════════════════════════════════════════════════════════════
// WHATSAPP SHARE
// ═══════════════════════════════════════════════════════════════════════════════
function shareViaPDF(type, billNo, name, phone, payMode, grand, items, address='', gst=null) {
    const b64 = buildPDFBase64(type, billNo, name, phone, payMode, grand, items, address, gst);
    const filename = (type === 'retail' ? 'Bill_' : 'Invoice_') + billNo + '.pdf';
    triggerDownload(b64, filename);
    (async () => {
        try {
            const fd = new FormData();
            fd.append('save_pdf_ajax', '1');
            fd.append('pdf_type', type);
            fd.append('ref_no', String(billNo));
            fd.append('pdf_b64', b64);
            await fetch(location.pathname, { method: 'POST', body: fd });
        } catch(e) {}
    })();
    let cleanPhone = String(phone).replace(/\D/g, '');
    if (cleanPhone.length === 10) cleanPhone = '91' + cleanPhone;
    if (!cleanPhone || cleanPhone.length < 10) {
        showAlert('⚠️ Invalid phone number — PDF downloaded. Open WhatsApp manually.', 'warn');
        return;
    }
    const msg = buildBillText(type, billNo, name, phone, payMode, grand, items, address, gst);
    const overlay = document.getElementById('waSendingOverlay');
    overlay.classList.add('show');
    setTimeout(() => {
        overlay.classList.remove('show');
        window.open('https://wa.me/' + cleanPhone + '?text=' + encodeURIComponent(msg), '_blank');
        showAlert('📲 PDF saved! Attach it in the WhatsApp chat that opened.', 'success');
    }, 900);
}

function buildBillText(type, billNo, name, phone, payMode, grand, items, address='', gst=null) {
    const now = new Date().toLocaleString('en-IN');
    const isR = type === 'retail';
    const g = gst || { pct:0, cgst:0, sgst:0 };
    const half = fmtPct((Number(g.pct)||0)/2);
    let t = `🎆 *${SHOP.name.toUpperCase()}*\n`;
    t += `📍 ${SHOP.place}\n`;
    t += `👤 Contact: ${SHOP.contact}\n`;
    t += `📞 ${SHOP.phone1} / ${SHOP.phone2}\n`;
    t += isR ? `🧾 *RETAIL BILL*\n` : `🏭 *WHOLESALE INVOICE*\n`;
    t += `━━━━━━━━━━━━━━━━━━━━\n`;
    t += `📄 *${isR ? 'Bill No' : 'Invoice No'}:* ${billNo}\n`;
    t += `📅 *Date:* ${now}\n`;
    t += `${isR ? '👤 *Customer:*' : '🏢 *Party:*'} ${name}\n`;
    t += `📞 *Phone:* ${phone}\n`;
    if (!isR && address) t += `📍 *Address:* ${address}\n`;
    t += `💳 *Payment:* ${payMode}\n`;
    t += `━━━━━━━━━━━━━━━━━━━━\n`;
    t += `📦 *ITEMS:*\n\n`;
    let subtotal = 0;
    items.forEach((item, i) => {
        const sub = Number(item.sub || (item.price * item.qty));
        subtotal += sub;
        t += `${i + 1}. ${item.name}\n   ${item.qty} × ₹${Number(item.price).toFixed(2)} = ₹${sub.toFixed(2)}\n`;
    });
    const total = subtotal + (Number(g.cgst)||0) + (Number(g.sgst)||0);
    t += `━━━━━━━━━━━━━━━━━━━━\n`;
    t += `Subtotal: ₹${subtotal.toFixed(2)}\n`;
    t += `CGST @ ${half}%: ₹${(Number(g.cgst)||0).toFixed(2)}\n`;
    t += `SGST @ ${half}%: ₹${(Number(g.sgst)||0).toFixed(2)}\n`;
    t += `💰 *GRAND TOTAL: ₹${total.toFixed(2)}*\n`;
    t += `━━━━━━━━━━━━━━━━━━━━\n`;
    t += `✨ Thank you for your purchase!\n`;
    t += `📎 _PDF bill attached separately_`;
    return t;
}

// ═══════════════════════════════════════════════════════════════════════════════
// BILL DETAIL POPUP
// ═══════════════════════════════════════════════════════════════════════════════
let popupCtx = null;

async function openBillPopup(type, refNo) {
    const overlay = document.getElementById('billPopupOverlay');
    const content = document.getElementById('billPopupContent');
    overlay.classList.add('show');
    content.innerHTML = '<div class="bill-popup-loading">⏳ Loading…</div>';
    try {
        const r = await fetch(`${location.pathname}?bill_detail=1&type=${encodeURIComponent(type)}&ref_no=${encodeURIComponent(refNo)}`);
        const data = await r.json();
        if (!data.ok || !data.meta) { content.innerHTML='<div class="bill-popup-err">No records found.</div>'; return; }
        renderBillPopup(data, refNo);
    } catch(e) {
        content.innerHTML='<div class="bill-popup-err">Server connection error.</div>';
    }
}

function renderBillPopup(data, refNo) {
    const m = data.meta, isR = data.type==='retail';
    let meta = isR
        ? `<div class="bill-popup-meta-item"><span>Bill No</span>${esc(refNo)}</div>
           <div class="bill-popup-meta-item"><span>Customer</span>${esc(m.customer)}</div>
           <div class="bill-popup-meta-item"><span>Phone</span>${esc(m.phone)}</div>
           <div class="bill-popup-meta-item"><span>Date</span>${esc(m.date)}</div>`
        : `<div class="bill-popup-meta-item"><span>Invoice No</span>${esc(refNo)}</div>
           <div class="bill-popup-meta-item"><span>Party</span>${esc(m.party)}</div>
           <div class="bill-popup-meta-item"><span>Phone</span>${esc(m.phone)}</div>
           <div class="bill-popup-meta-item"><span>Address</span>${esc(m.address)}</div>
           <div class="bill-popup-meta-item"><span>Date</span>${esc(m.date)}</div>`;
    let base=0, cg=0, sg=0, rows='';
    data.items.forEach((item,i)=>{
        const sub=parseFloat(item.total); base+=sub;
        cg += parseFloat(item.cgst)||0;
        sg += parseFloat(item.sgst)||0;
        rows+=`<tr><td>${i+1}</td><td style="color:rgba(240,200,100,.9);font-weight:600;">${esc(item.product_name)}</td><td class="barcode">${esc(item.barcode)}</td><td style="text-align:right;">₹${parseFloat(item.unit_price).toFixed(2)}</td><td style="text-align:right;">${item.quantity}</td><td style="text-align:right;color:var(--gold);font-weight:700;">₹${sub.toFixed(2)}</td></tr>`;
    });
    base = round2(base); cg = round2(cg); sg = round2(sg);
    const pct   = parseFloat(data.items[0] && data.items[0].gst_percent) || 0;
    const grand = round2(base + cg + sg);
    const half  = fmtPct(pct/2);
    const pdfItems = data.items.map(i=>({name:i.product_name,qty:parseInt(i.quantity),price:parseFloat(i.unit_price),sub:parseFloat(i.total)}));
    popupCtx = {
        type: data.type,
        refNo: refNo,
        name: isR ? m.customer : m.party,
        phone: m.phone,
        grand: grand,
        items: pdfItems,
        address: isR ? '' : (m.address||''),
        gst: { pct: pct, sub: base, cgst: cg, sgst: sg }
    };
    document.getElementById('billPopupContent').innerHTML=`
        <div class="bill-popup-title">${isR?'📋 Retail Bill':'🏭 Wholesale Invoice'} — <span style="color:#00ffcc;font-size:12px;">${esc(refNo)}</span></div>
        <div class="bill-popup-meta">${meta}</div>
        <div class="bill-popup-items"><div class="tbl-wrap"><table>
            <thead><tr><th>#</th><th>Product</th><th>Barcode</th><th style="text-align:right;">Unit Price</th><th style="text-align:right;">Qty</th><th style="text-align:right;">Amount ₹</th></tr></thead>
            <tbody>${rows}</tbody>
        </table></div></div>
        <div class="bill-tax" style="margin:14px 0 12px;padding:0 4px;">
            <div><span>Subtotal (Taxable)</span><span>₹${base.toFixed(2)}</span></div>
            <div><span>CGST @ ${half}%</span><span>₹${cg.toFixed(2)}</span></div>
            <div><span>SGST @ ${half}%</span><span>₹${sg.toFixed(2)}</span></div>
        </div>
        <div class="bill-popup-grand"><span>Grand Total</span><span>₹${grand.toFixed(2)}</span></div>
        <div class="bill-popup-actions">
            <button class="btn btn-pdf" style="flex:1;" onclick="popupDownloadPDF()">⬇ Download PDF</button>
            <button class="btn-whatsapp" style="flex:1;" onclick="popupShare()">📲 WhatsApp</button>
        </div>`;
}

function popupShare() {
    if (!popupCtx) return;
    const c = popupCtx;
    closeBillPopup();
    shareViaPDF(c.type, c.refNo, c.name, c.phone, '—', c.grand, c.items, c.address, c.gst);
}

async function popupDownloadPDF() {
    if (!popupCtx) return;
    const c = popupCtx;
    try {
        const r = await fetch(`${location.pathname}?get_pdf=1&pdf_type=${encodeURIComponent(c.type)}&ref_no=${encodeURIComponent(c.refNo)}`);
        const d = await r.json();
        if (d.ok && d.pdf) {
            triggerDownload(d.pdf,(c.type==='retail'?'Bill_':'Invoice_')+c.refNo+'.pdf');
            showAlert('✅ PDF from saved copy!','success'); return;
        }
    } catch(e){}
    const b64 = buildPDFBase64(c.type, c.refNo, c.name, c.phone, '—', c.grand, c.items, c.address, c.gst);
    triggerDownload(b64,(c.type==='retail'?'Bill_':'Invoice_')+c.refNo+'.pdf');
    const fd=new FormData();
    fd.append('save_pdf_ajax','1'); fd.append('pdf_type',c.type);
    fd.append('ref_no',String(c.refNo)); fd.append('pdf_b64',b64);
    try { await fetch(location.pathname,{method:'POST',body:fd}); } catch(e){}
    showAlert('⚠️ PDF regenerated (no saved copy found).','warn');
}

function closeBillPopup(e) {
    if (!e || e.target===document.getElementById('billPopupOverlay'))
        document.getElementById('billPopupOverlay').classList.remove('show');
}

// ═══════════════════════════════════════════════════════════════════════════════
// STOCK HISTORY POPUP (per product)
// ═══════════════════════════════════════════════════════════════════════════════
async function openHistoryPopup(productId, productName) {
    const overlay = document.getElementById('historyPopupOverlay');
    const content = document.getElementById('historyPopupContent');
    overlay.classList.add('show');
    content.innerHTML = '<div class="bill-popup-loading">⏳ Loading history…</div>';
    try {
        const r = await fetch(`${location.pathname}?stock_history_ajax=1&product_id=${productId}`);
        const data = await r.json();
        if (!data.ok || !data.rows.length) {
            content.innerHTML = `<div class="history-popup-title">📋 Stock History — ${esc(productName)}</div><div class="bill-popup-err">No history found for this product.</div>`;
            return;
        }
        const actionLabel = {
            'ADD':            '+ ADD',
            'UPDATE':         '✎ UPDATE',
            'DELETE':         '✕ DELETE',
            'SALE_RETAIL':    '🛒 RETAIL',
            'SALE_WHOLESALE': '🏭 WHOLESALE'
        };
        let rows = '';
        data.rows.forEach(h => {
            const sign = h.qty_change > 0 ? '+' : '';
            const changeColor = h.qty_change >= 0 ? '#00e676' : '#ff6b6b';
            rows += `<tr>
                <td class="barcode" style="font-size:10px;">${esc(h.created_at)}</td>
                <td><span class="action-badge action-${h.action}">${actionLabel[h.action]||h.action}</span></td>
                <td style="text-align:right;color:var(--text-dim);">${h.qty_before}</td>
                <td style="text-align:right;font-weight:700;color:${changeColor};">${sign}${h.qty_change}</td>
                <td style="text-align:right;font-weight:700;">${h.qty_after}</td>
                <td style="font-family:'Orbitron',sans-serif;font-size:10px;color:#00ffcc;">${esc(h.ref_no||'—')}</td>
                <td style="color:var(--text-dim);font-size:12px;">${esc(h.changed_by)}</td>
                <td style="color:var(--text-dim);font-size:11px;max-width:140px;">${esc(h.note||'')}</td>
            </tr>`;
        });
        content.innerHTML = `
            <div class="history-popup-title">📋 Stock History — ${esc(productName)}</div>
            <div class="tbl-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Date &amp; Time</th>
                            <th>Action</th>
                            <th style="text-align:right;">Before</th>
                            <th style="text-align:right;">Change</th>
                            <th style="text-align:right;">After</th>
                            <th>Ref No</th>
                            <th>By</th>
                            <th>Note</th>
                        </tr>
                    </thead>
                    <tbody>${rows}</tbody>
                </table>
            </div>`;
    } catch(e) {
        content.innerHTML = '<div class="bill-popup-err">Failed to load history.</div>';
    }
}

function closeHistoryPopup(e) {
    if (!e || e.target===document.getElementById('historyPopupOverlay'))
        document.getElementById('historyPopupOverlay').classList.remove('show');
}

function esc(s){ const d=document.createElement('div'); d.textContent=s==null?'':s; return d.innerHTML; }

// ═══════════════════════════════════════════════════════════════════════════════
// NEW PURCHASE  (GST % is kept as it was, so you don't have to retype it)
// ═══════════════════════════════════════════════════════════════════════════════
function startNewPurchase() {
    ['retail_bill_card','ws_bill_card'].forEach(id=>{
        const el=document.getElementById(id);
        if (el) el.closest('.bill-card')?.remove();
    });
    carts.retail=[]; carts.ws=[];
    renderCart('retail'); renderCart('ws');
    ['r_customer','r_phone'].forEach(id=>{const el=document.getElementById(id);if(el)el.value='';});
    ['ws_party','ws_phone','ws_address'].forEach(id=>{const el=document.getElementById(id);if(el)el.value='';});
    const rc=document.getElementById('r_pay_cash');  if(rc) rc.checked=true;
    const wc=document.getElementById('ws_pay_cash'); if(wc) wc.checked=true;
    document.getElementById('r_checkout_token').value  = genToken();
    document.getElementById('ws_checkout_token').value = genToken();
    showAlert('✅ Ready for new purchase!','success');
}

// ═══════════════════════════════════════════════════════════════════════════════
// FLOATING SPARKS
// ═══════════════════════════════════════════════════════════════════════════════
(function(){
    const c=document.getElementById('sparks');
    const cols=['#ff6b00','#ffcc00','#ff0080','#00e5ff','#c000ff','#00ff88','#ff4488'];
    function mk(){
        const s=document.createElement('div'); s.className='spark';
        const z=Math.random()*3.5+1;
        s.style.cssText=`left:${Math.random()*100}%;width:${z}px;height:${z}px;background:${cols[Math.floor(Math.random()*cols.length)]};animation-duration:${5+Math.random()*9}s;animation-delay:${Math.random()*5}s;box-shadow:0 0 ${z*4}px currentColor;`;
        c.appendChild(s); setTimeout(()=>s.remove(),16000);
    }
    for(let i=0;i<40;i++) setTimeout(mk,i*120);
    setInterval(mk,380);
})();
</script>

<?php
if (!empty($retail_bill) && !empty($bill_items_json)):
    $auto_r = json_encode(['billNo'=>$bill_no,'name'=>$customer,'phone'=>$phone,'payMode'=>$payment_mode,'grand'=>$grand,'items'=>$bill_items_json,'gst'=>$gst_arr]);
?>
<input type="hidden" id="auto_save_retail" value="<?php echo htmlspecialchars($auto_r,ENT_QUOTES); ?>">
<?php endif; ?>
<?php
if (!empty($ws_bill) && !empty($bill_items_json)):
    $auto_ws = json_encode(['billNo'=>$inv_no,'name'=>$party,'phone'=>$phone,'payMode'=>$payment_mode,'grand'=>$grand,'items'=>$bill_items_json,'address'=>$address,'gst'=>$gst_arr]);
?>
<input type="hidden" id="auto_save_ws" value="<?php echo htmlspecialchars($auto_ws,ENT_QUOTES); ?>">
<?php endif; ?>

</body>
</html>