<?php
include 'db.php';
error_reporting(E_ALL);
ini_set('display_errors', 0);
session_start();

// ─── AUTH CHECK ───────────────────────────────────────────────────────────────
$user_role = strtoupper($_SESSION['role'] ?? '');
$user_name = $_SESSION['username'] ?? 'Owner';
// Uncomment to enforce auth:
// if ($user_role !== 'OWNER') { header('Location: login.html'); exit; }

// ─── ENSURE TABLES ───────────────────────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS retail_bill_pdfs (id INT AUTO_INCREMENT PRIMARY KEY, ref_no VARCHAR(60) NOT NULL UNIQUE, pdf_data LONGTEXT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$conn->query("CREATE TABLE IF NOT EXISTS wholesale_bill_pdfs (id INT AUTO_INCREMENT PRIMARY KEY, ref_no VARCHAR(60) NOT NULL UNIQUE, pdf_data LONGTEXT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$conn->query("ALTER TABLE wholesale_sales ADD COLUMN IF NOT EXISTS inv_no VARCHAR(60) NULL");
$conn->query("CREATE TABLE IF NOT EXISTS stock_history (id INT AUTO_INCREMENT PRIMARY KEY, product_id INT NULL, product_name VARCHAR(200) NULL, action VARCHAR(50) NOT NULL, qty_before INT DEFAULT 0, qty_change INT DEFAULT 0, qty_after INT DEFAULT 0, ref_no VARCHAR(60) NULL, changed_by VARCHAR(100) DEFAULT 'system', note TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

// ─── SAVE PDF AJAX ────────────────────────────────────────────────────────────
if (isset($_POST['save_pdf_ajax'])) {
    header('Content-Type: application/json');
    $type   = $conn->real_escape_string($_POST['pdf_type'] ?? '');
    $ref    = $conn->real_escape_string($_POST['ref_no']   ?? '');
    $b64    = $_POST['pdf_b64'] ?? '';
    if (!$type || !$ref || !$b64) { echo json_encode(['ok'=>false,'msg'=>'missing']); exit; }
    $tbl = $type==='retail' ? 'retail_bill_pdfs' : 'wholesale_bill_pdfs';
    $st  = $conn->prepare("INSERT INTO $tbl (ref_no,pdf_data) VALUES(?,?) ON DUPLICATE KEY UPDATE pdf_data=IF(pdf_data=VALUES(pdf_data),pdf_data,VALUES(pdf_data))");
    $st->bind_param("ss",$ref,$b64);
    echo json_encode($st->execute() ? ['ok'=>true] : ['ok'=>false,'msg'=>$conn->error]);
    exit;
}
// ─── GET PDF AJAX ─────────────────────────────────────────────────────────────
if (isset($_GET['get_pdf'])) {
    header('Content-Type: application/json');
    $type = $conn->real_escape_string($_GET['pdf_type']??'');
    $ref  = $conn->real_escape_string($_GET['ref_no']??'');
    $tbl  = $type==='retail'?'retail_bill_pdfs':'wholesale_bill_pdfs';
    $res  = $conn->query("SELECT pdf_data FROM $tbl WHERE ref_no='$ref' LIMIT 1");
    $row  = $res?$res->fetch_assoc():null;
    echo json_encode($row?['ok'=>true,'pdf'=>$row['pdf_data']]:['ok'=>false]);
    exit;
}
// ─── BILL DETAIL AJAX ─────────────────────────────────────────────────────────
if (isset($_GET['bill_detail'])) {
    header('Content-Type: application/json');
    $type = $conn->real_escape_string($_GET['type']??'');
    $ref  = $conn->real_escape_string($_GET['ref_no']??'');
    if ($type==='retail') {
        $rows=[];
        $res=$conn->query("SELECT rs.id,rs.bill_no,rs.quantity,rs.total,rs.customer_name,rs.phone,rs.sale_date,COALESCE(p.name,'Unknown') AS product_name,COALESCE(p.price,0) AS unit_price,COALESCE(p.barcode,'—') AS barcode FROM retail_sales rs LEFT JOIN products p ON p.id=rs.product_id WHERE rs.bill_no='$ref' ORDER BY rs.id ASC");
        if($res) while($r=$res->fetch_assoc()) $rows[]=$r;
        $meta=count($rows)?['customer'=>$rows[0]['customer_name'],'phone'=>$rows[0]['phone'],'bill_no'=>$rows[0]['bill_no'],'date'=>$rows[0]['sale_date']]:null;
        echo json_encode(['ok'=>!!$meta,'meta'=>$meta,'items'=>$rows,'type'=>'retail']);
    } else {
        $rows=[];
        $res=$conn->query("SELECT ws.id,ws.inv_no,ws.party_name,ws.phone,ws.address,ws.quantity,ws.total,ws.sale_date,COALESCE(p.name,'Unknown') AS product_name,COALESCE(p.price,0) AS unit_price,COALESCE(p.barcode,'—') AS barcode FROM wholesale_sales ws LEFT JOIN products p ON p.id=ws.product_id WHERE ws.inv_no='$ref' ORDER BY ws.id ASC");
        if($res&&$res->num_rows>0) while($r=$res->fetch_assoc()) $rows[]=$r;
        else {
            $res2=$conn->query("SELECT ws.id,ws.inv_no,ws.party_name,ws.phone,ws.address,ws.quantity,ws.total,ws.sale_date,COALESCE(p.name,'Unknown') AS product_name,COALESCE(p.price,0) AS unit_price,COALESCE(p.barcode,'—') AS barcode FROM wholesale_sales ws LEFT JOIN products p ON p.id=ws.product_id WHERE ws.party_name='$ref' ORDER BY ws.id DESC LIMIT 100");
            if($res2) while($r=$res2->fetch_assoc()) $rows[]=$r;
        }
        $meta=count($rows)?['party'=>$rows[0]['party_name'],'phone'=>$rows[0]['phone'],'address'=>$rows[0]['address'],'date'=>$rows[0]['sale_date']]:null;
        echo json_encode(['ok'=>!!$meta,'meta'=>$meta,'items'=>$rows,'type'=>'wholesale']);
    }
    exit;
}
// ─── CHART DATA AJAX ─────────────────────────────────────────────────────────
if (isset($_GET['chart_data'])) {
    header('Content-Type: application/json');
    $period = $_GET['period'] ?? 'year';
    $year   = (int)($_GET['year'] ?? date('Y'));
    $month  = (int)($_GET['month'] ?? date('m'));

    $retail_monthly=[]; $ws_monthly=[];
    if ($period==='year') {
        for($m=1;$m<=12;$m++){
            $r=$conn->query("SELECT COALESCE(SUM(total),0) as tot FROM retail_sales WHERE YEAR(sale_date)=$year AND MONTH(sale_date)=$m")->fetch_assoc();
            $w=$conn->query("SELECT COALESCE(SUM(total),0) as tot FROM wholesale_sales WHERE YEAR(sale_date)=$year AND MONTH(sale_date)=$m")->fetch_assoc();
            $retail_monthly[]=(float)$r['tot'];
            $ws_monthly[]=(float)$w['tot'];
        }
        $labels=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    } elseif($period==='month') {
        $days=cal_days_in_month(CAL_GREGORIAN,$month,$year);
        $labels=[]; $retail_monthly=[]; $ws_monthly=[];
        for($d=1;$d<=$days;$d++){
            $labels[]=$d;
            $r=$conn->query("SELECT COALESCE(SUM(total),0) as tot FROM retail_sales WHERE DATE(sale_date)='$year-".str_pad($month,2,'0',STR_PAD_LEFT)."-".str_pad($d,2,'0',STR_PAD_LEFT)."'")->fetch_assoc();
            $w=$conn->query("SELECT COALESCE(SUM(total),0) as tot FROM wholesale_sales WHERE DATE(sale_date)='$year-".str_pad($month,2,'0',STR_PAD_LEFT)."-".str_pad($d,2,'0',STR_PAD_LEFT)."'")->fetch_assoc();
            $retail_monthly[]=(float)$r['tot'];
            $ws_monthly[]=(float)$w['tot'];
        }
    } else { // week
        $labels=[]; $retail_monthly=[]; $ws_monthly=[];
        for($i=6;$i>=0;$i--){
            $date=date('Y-m-d',strtotime("-$i days"));
            $labels[]=date('D d',strtotime($date));
            $r=$conn->query("SELECT COALESCE(SUM(total),0) as tot FROM retail_sales WHERE DATE(sale_date)='$date'")->fetch_assoc();
            $w=$conn->query("SELECT COALESCE(SUM(total),0) as tot FROM wholesale_sales WHERE DATE(sale_date)='$date'")->fetch_assoc();
            $retail_monthly[]=(float)$r['tot'];
            $ws_monthly[]=(float)$w['tot'];
        }
    }
    // Top products
    $top_res=$conn->query("SELECT p.name,SUM(rs.quantity) as total_qty FROM retail_sales rs LEFT JOIN products p ON p.id=rs.product_id WHERE YEAR(rs.sale_date)=$year GROUP BY rs.product_id ORDER BY total_qty DESC LIMIT 5");
    $top_products=[]; $top_labels=[];
    if($top_res) while($r=$top_res->fetch_assoc()){ $top_labels[]=$r['name']; $top_products[]=(int)$r['total_qty']; }
    // Stock stats
    $stock=$conn->query("SELECT SUM(quantity) as total,COUNT(*) as items,SUM(CASE WHEN quantity=0 THEN 1 ELSE 0 END) as zero_items,SUM(CASE WHEN quantity<10 AND quantity>0 THEN 1 ELSE 0 END) as low_items FROM products")->fetch_assoc();
    echo json_encode(['ok'=>true,'labels'=>$labels,'retail'=>$retail_monthly,'wholesale'=>$ws_monthly,'top_labels'=>$top_labels,'top_products'=>$top_products,'stock'=>$stock]);
    exit;
}

// ─── ADD PRODUCT ──────────────────────────────────────────────────────────────
$msg=''; $msg_inv='';
if (isset($_POST['add'])) {
    $name=$conn->real_escape_string($_POST['name']);
    $price=(float)$_POST['price'];
    $qty=(int)$_POST['qty'];
    $barcode="CRK".rand(10000,99999);
    $st=$conn->prepare("INSERT INTO products(name,price,quantity,barcode) VALUES(?,?,?,?)");
    $st->bind_param("sdis",$name,$price,$qty,$barcode);
    $msg=$st->execute()?"<div class='popup success'>&#10003; Product added — Barcode: <strong>$barcode</strong></div>":"<div class='popup error'>&#10007; Failed to add product.</div>";
}
// ─── UPDATE PRODUCT ───────────────────────────────────────────────────────────
$editData=null;
if (isset($_GET['edit'])) {
    $eid=(int)$_GET['edit'];
    $editData=$conn->query("SELECT * FROM products WHERE id=$eid")->fetch_assoc();
}
if (isset($_POST['update'])) {
    $id=(int)$_POST['id'];
    $name=$conn->real_escape_string($_POST['name']);
    $price=(float)$_POST['price'];
    $qty=(int)$_POST['qty'];
    $st=$conn->prepare("UPDATE products SET name=?,price=?,quantity=? WHERE id=?");
    $st->bind_param("sdii",$name,$price,$qty,$id);
    $msg=$st->execute()?"<div class='popup success'>&#10003; Updated successfully.</div>":"<div class='popup error'>&#10007; Update failed.</div>";
    $editData=null;
}
// ─── DELETE ZERO-STOCK ────────────────────────────────────────────────────────
if (isset($_POST['delete_zero'])) {
    $did=(int)$_POST['delete_id'];
    $conn->query("DELETE FROM products WHERE id=$did AND quantity=0");
    $msg_inv="<div class='popup success'>&#10003; Zero-stock product deleted.</div>";
}
// ─── ADD STOCK ────────────────────────────────────────────────────────────────
if (isset($_POST['add_stock'])) {
    $sid=(int)$_POST['stock_id'];
    $sadd=(int)$_POST['stock_add'];
    if ($sadd>0) {
        $conn->query("UPDATE products SET quantity=quantity+$sadd WHERE id=$sid");
        $msg_inv="<div class='popup success'>&#10003; Stock updated successfully.</div>";
    }
}

// ─── ACTIVE TAB ───────────────────────────────────────────────────────────────
$active_tab='dashboard';
if (isset($_GET['tab'])) $active_tab=htmlspecialchars($_GET['tab']);
if (isset($_GET['edit'])) $active_tab='editpanel';
if (isset($_POST['update'])||isset($_POST['add'])) $active_tab='stock';
if (isset($_POST['delete_zero'])||isset($_POST['add_stock'])) $active_tab='inventory';

// ─── STATS FOR DASHBOARD ─────────────────────────────────────────────────────
$cur_year=date('Y');
$total_retail=$conn->query("SELECT COALESCE(SUM(total),0) as tot,COUNT(DISTINCT bill_no) as cnt FROM retail_sales WHERE YEAR(sale_date)=$cur_year")->fetch_assoc();
$total_ws=$conn->query("SELECT COALESCE(SUM(total),0) as tot,COUNT(DISTINCT inv_no) as cnt FROM wholesale_sales WHERE YEAR(sale_date)=$cur_year")->fetch_assoc();
$total_products=$conn->query("SELECT COUNT(*) as cnt,SUM(quantity) as qty FROM products")->fetch_assoc();
$today_retail=$conn->query("SELECT COALESCE(SUM(total),0) as tot FROM retail_sales WHERE DATE(sale_date)=CURDATE()")->fetch_assoc();
$today_ws=$conn->query("SELECT COALESCE(SUM(total),0) as tot FROM wholesale_sales WHERE DATE(sale_date)=CURDATE()")->fetch_assoc();
$low_stock=$conn->query("SELECT COUNT(*) as cnt FROM products WHERE quantity<10 AND quantity>0")->fetch_assoc();
$out_stock=$conn->query("SELECT COUNT(*) as cnt FROM products WHERE quantity=0")->fetch_assoc();

$available_products=[];
$res_avail=$conn->query("SELECT * FROM products WHERE quantity>0 ORDER BY name ASC");
while($row=$res_avail->fetch_assoc()) $available_products[]=$row;

// Report filters
function esc_sql($v,$c){return $c->real_escape_string($v);}
$date_filter=$_GET['date']??''; $month_filter=$_GET['month']??''; $party_filter=$_GET['party']??'';
$r_where="1=1"; $ws_where="1=1";
if(!empty($date_filter)){$d=esc_sql($date_filter,$conn);$r_where.=" AND DATE(sale_date)='$d'";$ws_where.=" AND DATE(sale_date)='$d'";}
if(!empty($month_filter)){$m=esc_sql($month_filter,$conn);$r_where.=" AND DATE_FORMAT(sale_date,'%Y-%m')='$m'";$ws_where.=" AND DATE_FORMAT(sale_date,'%Y-%m')='$m'";}
if(!empty($party_filter)){$p=esc_sql($party_filter,$conn);$r_where.=" AND customer_name LIKE '%$p%'";$ws_where.=" AND party_name LIKE '%$p%'";}
$r_total=$conn->query("SELECT COUNT(*) as cnt,COALESCE(SUM(total),0) as tot FROM retail_sales WHERE $r_where")->fetch_assoc();
$ws_total=$conn->query("SELECT COUNT(*) as cnt,COALESCE(SUM(total),0) as tot FROM wholesale_sales WHERE $ws_where")->fetch_assoc();

// ─── STOCK HISTORY FILTERS ────────────────────────────────────────────────────
$sh_date   = $_GET['sh_date']   ?? '';
$sh_month  = $_GET['sh_month']  ?? '';
$sh_action = $_GET['sh_action'] ?? '';
$sh_search = $_GET['sh_search'] ?? '';
$sh_where  = "1=1";
if(!empty($sh_date))   { $d=esc_sql($sh_date,$conn);   $sh_where.=" AND DATE(created_at)='$d'"; }
if(!empty($sh_month))  { $m=esc_sql($sh_month,$conn);  $sh_where.=" AND DATE_FORMAT(created_at,'%Y-%m')='$m'"; }
if(!empty($sh_action)) { $a=esc_sql($sh_action,$conn);  $sh_where.=" AND action='$a'"; }
if(!empty($sh_search)) { $s=esc_sql($sh_search,$conn); $sh_where.=" AND (product_name LIKE '%$s%' OR changed_by LIKE '%$s%' OR note LIKE '%$s%' OR ref_no LIKE '%$s%')"; }
$sh_total_count=$conn->query("SELECT COUNT(*) as cnt FROM stock_history WHERE $sh_where")->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>AKV Traders Owner Dashboard 👑</title>
<link href="https://fonts.googleapis.com/css2?family=Rajdhani:wght@400;500;600;700&family=Orbitron:wght@600;700;900&family=Exo+2:wght@300;400;600;700&display=swap" rel="stylesheet">
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --gold:#ffcc44;--orange:#ff6b00;--pink:#ff0080;--purple:#7c00ff;
  --cyan:#00e5ff;--green:#00c853;--bg:#04000c;--panel:rgba(8,0,18,0.85);
  --text:#f0e6c8;--text-dim:rgba(240,220,160,0.5);--red:#ff3030;
  --panel-border:rgba(255,200,68,0.15);
}
html{scroll-behavior:smooth}
body{font-family:'Rajdhani',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;overflow-x:hidden}
body::before{content:'';position:fixed;inset:0;background:
  radial-gradient(ellipse at 10% 90%,rgba(120,0,80,.45) 0%,transparent 50%),
  radial-gradient(ellipse at 90% 10%,rgba(40,0,120,.45) 0%,transparent 50%),
  radial-gradient(ellipse at 50% 50%,rgba(80,0,50,.2) 0%,transparent 65%),
  linear-gradient(180deg,#03000a 0%,#04000c 60%,#0a0003 100%);z-index:-2}
.sparks-container{position:fixed;inset:0;pointer-events:none;z-index:-1;overflow:hidden}
.spark{position:absolute;border-radius:50%;animation:floatSpark linear infinite}
@keyframes floatSpark{0%{transform:translateY(100vh) scale(0);opacity:0}8%{opacity:1}92%{opacity:.7}100%{transform:translateY(-30px) scale(1.3);opacity:0}}
.firework{position:fixed;pointer-events:none;z-index:-1}
@keyframes fwPulse{0%,100%{opacity:.3;transform:scale(.9)}50%{opacity:.7;transform:scale(1.1)}}

/* ── LAYOUT ── */
.layout{display:flex;min-height:100vh}
.sidebar{width:240px;flex-shrink:0;background:rgba(6,0,14,.95);border-right:1px solid rgba(255,200,68,.1);display:flex;flex-direction:column;position:fixed;top:0;left:0;height:100vh;z-index:500;overflow-y:auto}
.main{margin-left:240px;flex:1;display:flex;flex-direction:column;min-height:100vh}
.topbar{background:rgba(6,0,14,.95);border-bottom:1px solid rgba(255,200,68,.1);padding:14px 28px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:400;backdrop-filter:blur(20px)}
.content{padding:28px;flex:1}

/* ── SIDEBAR ── */
.sidebar-logo{padding:24px 20px 20px;border-bottom:1px solid rgba(255,200,68,.1);text-align:center}
.sidebar-logo .logo-icon{font-size:32px;display:block;margin-bottom:8px;animation:spinLogo 8s linear infinite}
@keyframes spinLogo{0%,100%{transform:rotate(-5deg)}50%{transform:rotate(5deg)}}
.sidebar-logo h2{font-family:'Orbitron',sans-serif;font-size:13px;font-weight:700;letter-spacing:2px;background:linear-gradient(90deg,#ff6b00,#ffcc00,#ff0080);-webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;line-height:1.4}
.sidebar-logo p{font-size:10px;color:var(--text-dim);letter-spacing:1.5px;margin-top:3px}
.sidebar-contact{margin:0 16px 4px;padding:12px 14px;background:rgba(255,255,255,.03);border:1px solid rgba(255,204,68,.15);border-radius:12px;font-size:12px;line-height:1.6;color:var(--text)}
.sidebar-contact .sc-title{font-family:'Orbitron',sans-serif;font-size:9px;color:var(--gold);letter-spacing:2px;margin-bottom:6px;font-weight:700}
.sidebar-contact .sc-row{display:flex;gap:8px;align-items:flex-start;color:rgba(240,230,200,.85)}
.sidebar-contact .sc-row span:first-child{flex-shrink:0}
.owner-badge{margin:16px;background:linear-gradient(135deg,rgba(255,204,68,.12),rgba(255,100,0,.08));border:1px solid rgba(255,204,68,.25);border-radius:14px;padding:12px 14px;display:flex;align-items:center;gap:10px}
.owner-badge .dot{width:8px;height:8px;border-radius:50%;background:#ffcc44;box-shadow:0 0 8px #ffcc44;animation:pulseDot 2s ease-in-out infinite;flex-shrink:0}
@keyframes pulseDot{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.5;transform:scale(1.4)}}
.owner-badge .info .role{font-family:'Orbitron',sans-serif;font-size:10px;color:var(--gold);letter-spacing:1.5px;font-weight:700}
.owner-badge .info .name{font-size:13px;color:var(--text);margin-top:2px}
.nav-section{padding:8px 14px 4px;font-size:9px;color:var(--text-dim);letter-spacing:2.5px;text-transform:uppercase;font-weight:700;margin-top:8px}
.nav-item{display:flex;align-items:center;gap:12px;padding:12px 20px;cursor:pointer;transition:all .2s;border-left:3px solid transparent;color:var(--text-dim);font-size:14px;font-weight:600;letter-spacing:.5px;text-decoration:none;position:relative;overflow:hidden}
.nav-item::before{content:'';position:absolute;inset:0;background:linear-gradient(90deg,rgba(255,204,68,.08),transparent);opacity:0;transition:opacity .2s}
.nav-item:hover{color:var(--text);border-left-color:rgba(255,204,68,.4)}
.nav-item:hover::before{opacity:1}
.nav-item.active{color:var(--gold);border-left-color:var(--gold);background:rgba(255,204,68,.06)}
.nav-item.active::before{opacity:1}
.nav-item .nav-icon{font-size:18px;flex-shrink:0;width:22px;text-align:center}
.nav-item .nav-badge{margin-left:auto;background:rgba(255,50,50,.2);border:1px solid rgba(255,50,50,.4);color:#ff6b6b;border-radius:10px;padding:2px 8px;font-size:10px;font-weight:700}
.sidebar-footer{margin-top:auto;padding:16px;border-top:1px solid rgba(255,200,68,.1)}
.btn-logout{display:flex;align-items:center;gap:8px;padding:10px 16px;background:rgba(255,30,30,.08);border:1px solid rgba(255,50,50,.25);border-radius:12px;color:#ff6b6b;font-family:'Rajdhani',sans-serif;font-size:13px;font-weight:700;letter-spacing:1px;cursor:pointer;transition:all .2s;text-decoration:none;width:100%;justify-content:center}
.btn-logout:hover{background:rgba(255,30,30,.18);border-color:rgba(255,50,50,.5)}

/* ── TOPBAR ── */
.topbar-left h1{font-family:'Orbitron',sans-serif;font-size:16px;font-weight:700;color:var(--gold);letter-spacing:1px}
.topbar-left p{font-size:11px;color:var(--text-dim);letter-spacing:1.5px;margin-top:2px}
.topbar-right{display:flex;align-items:center;gap:14px}
.time-display{font-family:'Orbitron',sans-serif;font-size:13px;color:var(--cyan);letter-spacing:1px}
.date-display{font-size:11px;color:var(--text-dim);letter-spacing:1px}

/* ── SECTIONS ── */
.section{display:none;animation:panelIn .3s cubic-bezier(.22,.68,.36,1.2)}
.section.active{display:block}
@keyframes panelIn{from{opacity:0;transform:translateY(14px)}to{opacity:1;transform:translateY(0)}}
.section-title{font-family:'Orbitron',sans-serif;font-size:16px;font-weight:700;color:var(--gold);letter-spacing:1px;margin-bottom:22px;display:flex;align-items:center;gap:12px}
.s-icon{width:36px;height:36px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0}

/* ── STAT CARDS ── */
.stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px;margin-bottom:28px}
.stat-card{background:var(--panel);backdrop-filter:blur(20px);border-radius:18px;padding:20px 22px;border:1px solid var(--panel-border);position:relative;overflow:hidden;transition:transform .2s,box-shadow .2s}
.stat-card::before{content:'';position:absolute;top:0;left:0;right:0;height:2px;background:var(--accent,linear-gradient(90deg,#ff6b00,#ffcc00))}
.stat-card:hover{transform:translateY(-4px);box-shadow:0 12px 40px rgba(0,0,0,.4)}
.stat-card .card-icon{font-size:28px;margin-bottom:10px;display:block}
.stat-card .card-val{font-family:'Orbitron',sans-serif;font-size:22px;color:var(--gold);font-weight:700;margin-bottom:4px;line-height:1}
.stat-card .card-lbl{font-size:10px;color:var(--text-dim);letter-spacing:2px;text-transform:uppercase}
.stat-card .card-sub{font-size:11px;color:var(--text-dim);margin-top:6px;letter-spacing:.5px}
.stat-card.danger::before{background:linear-gradient(90deg,#ff3030,#ff0054)}
.stat-card.danger .card-val{color:#ff6b6b}
.stat-card.success::before{background:linear-gradient(90deg,#00c853,#00e5ff)}
.stat-card.success .card-val{color:#00e676}
.stat-card.info::before{background:linear-gradient(90deg,#0080ff,#00c6ff)}
.stat-card.info .card-val{color:#00c6ff}
.stat-card.warn::before{background:linear-gradient(90deg,#ff8f00,#ffcc00)}
.stat-card.warn .card-val{color:#ffcc00}

/* ── CHART PANELS ── */
.charts-grid{display:grid;grid-template-columns:2fr 1fr;gap:18px;margin-bottom:24px}
.chart-panel{background:var(--panel);backdrop-filter:blur(20px);border-radius:18px;padding:22px;border:1px solid var(--panel-border)}
.chart-panel.full{grid-column:1/-1}
.chart-header{display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;flex-wrap:wrap;gap:10px}
.chart-title{font-family:'Orbitron',sans-serif;font-size:12px;color:var(--gold);letter-spacing:1.5px;font-weight:700}
.chart-filters{display:flex;gap:8px;flex-wrap:wrap}
.filter-btn{padding:6px 14px;border-radius:20px;border:1px solid rgba(255,200,68,.2);background:rgba(255,255,255,.03);color:var(--text-dim);font-family:'Rajdhani',sans-serif;font-size:12px;font-weight:600;cursor:pointer;transition:all .2s;letter-spacing:.5px}
.filter-btn:hover,.filter-btn.active{border-color:var(--gold);color:var(--gold);background:rgba(255,204,68,.08)}
.filter-select{padding:6px 12px;border-radius:20px;border:1px solid rgba(255,200,68,.2);background:rgba(10,0,22,.8);color:var(--text);font-family:'Rajdhani',sans-serif;font-size:12px;outline:none}
.filter-select option{background:#0d0015}
canvas{max-width:100%}

/* ── PROFIT SUMMARY STRIP ── */
.profit-strip{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:14px;margin-bottom:24px}
.profit-card{background:var(--panel);backdrop-filter:blur(20px);border:1px solid var(--panel-border);border-radius:14px;padding:16px 18px;text-align:center;position:relative;overflow:hidden}
.profit-card::after{content:'';position:absolute;inset:0;background:var(--glow,rgba(255,204,68,.04));border-radius:14px}
.profit-card .pval{font-family:'Orbitron',sans-serif;font-size:18px;color:var(--gold);font-weight:700;margin-bottom:4px}
.profit-card .plbl{font-size:9px;color:var(--text-dim);letter-spacing:2px;text-transform:uppercase}
.profit-card.green{--glow:rgba(0,200,83,.06)} .profit-card.green .pval{color:#00e676}
.profit-card.blue{--glow:rgba(0,150,255,.06)} .profit-card.blue .pval{color:#00c6ff}
.profit-card.red{--glow:rgba(255,50,50,.06)} .profit-card.red .pval{color:#ff6b6b}
.profit-card.orange{--glow:rgba(255,150,0,.06)} .profit-card.orange .pval{color:#ffcc00}

/* ── FORMS ── */
.form-panel{background:var(--panel);backdrop-filter:blur(20px);border-radius:18px;padding:26px;border:1px solid var(--panel-border);margin-bottom:20px}
.form-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-bottom:18px}
.field{display:flex;flex-direction:column}
label{font-size:10px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:var(--text-dim);margin-bottom:7px}
input,select{width:100%;padding:12px 15px;border-radius:11px;border:1px solid rgba(255,150,0,.18);background:rgba(255,255,255,.04);color:var(--text);font-family:'Rajdhani',sans-serif;font-size:15px;outline:none;transition:border-color .25s,background .25s,box-shadow .25s}
input:focus,select:focus{border-color:rgba(255,150,0,.55);background:rgba(255,255,255,.07);box-shadow:0 0 0 3px rgba(255,100,0,.1)}
select option{background:#0d0015;color:var(--text)}
input[type="date"],input[type="month"]{color-scheme:dark}

/* ── BUTTONS ── */
.btn{padding:12px 28px;border:none;border-radius:13px;font-family:'Rajdhani',sans-serif;font-weight:700;font-size:15px;letter-spacing:1px;cursor:pointer;transition:transform .18s,filter .18s;color:#fff}
.btn:hover{transform:translateY(-2px);filter:brightness(1.12)}
.btn:active{transform:scale(.97)}
.btn-add{background:linear-gradient(135deg,#ff6b00,#ff0054);box-shadow:0 4px 20px rgba(255,80,0,.3)}
.btn-update{background:linear-gradient(135deg,#ffcc00,#ff8f00);box-shadow:0 4px 20px rgba(255,150,0,.3);color:#1a0500}
.btn-filter{background:linear-gradient(135deg,#0080ff,#00c6ff);box-shadow:0 4px 18px rgba(0,150,255,.3)}
.btn-stock{background:linear-gradient(135deg,#00c853,#00e5ff);box-shadow:0 4px 18px rgba(0,200,83,.3);color:#001a0a;padding:9px 18px;font-size:13px}
.btn-delete-zero{background:linear-gradient(135deg,#ff2020,#ff0054);box-shadow:0 3px 12px rgba(255,0,50,.25);padding:6px 14px;font-size:12px}
.btn-pdf{background:linear-gradient(135deg,#7c00ff,#c000ff);box-shadow:0 4px 18px rgba(150,0,255,.3);font-size:14px;padding:11px 18px;flex:1}
.btn-whatsapp{background:linear-gradient(135deg,#25d366,#128c7e);box-shadow:0 4px 18px rgba(37,211,102,.3);font-size:14px;padding:11px 18px;flex:1;color:#fff;border:none;border-radius:13px;font-family:'Rajdhani',sans-serif;font-weight:700;letter-spacing:1px;cursor:pointer;transition:transform .18s,filter .18s}
.btn-whatsapp:hover{transform:translateY(-2px);filter:brightness(1.12)}
.edit-link{display:inline-block;padding:5px 14px;border-radius:8px;background:rgba(255,200,0,.08);border:1px solid rgba(255,200,0,.28);color:var(--gold);text-decoration:none;font-size:12px;font-weight:700;letter-spacing:1px;transition:background .2s}
.edit-link:hover{background:rgba(255,200,0,.18)}

/* ── TABLES ── */
.tbl-wrap{overflow-x:auto;border-radius:14px}
table{width:100%;border-collapse:collapse;min-width:420px}
thead tr{background:rgba(255,100,0,.06)}
th{padding:12px 14px;font-family:'Orbitron',sans-serif;font-size:9px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#ffaa44;text-align:left;border-bottom:1px solid rgba(255,100,0,.2);white-space:nowrap}
td{padding:11px 14px;font-size:14px;border-bottom:1px solid rgba(255,255,255,.04);vertical-align:middle}
tbody tr{transition:background .18s}
tbody tr:hover{background:rgba(255,100,0,.04)}
.report-row{cursor:pointer}
.report-row:hover{background:rgba(0,150,255,.07)!important}
td.barcode{font-family:'Orbitron',sans-serif;font-size:11px;color:#00ffcc;letter-spacing:1.5px}
.qty-badge{display:inline-block;padding:4px 11px;border-radius:20px;font-size:12px;font-weight:700;letter-spacing:.5px}
.qty-ok{background:rgba(0,200,83,.1);color:#00e676;border:1px solid rgba(0,200,83,.25)}
.qty-low{background:rgba(255,80,0,.1);color:#ff6b00;border:1px solid rgba(255,80,0,.25)}
.qty-zero{background:rgba(255,20,20,.1);color:#ff3030;border:1px solid rgba(255,20,20,.25)}

/* ── ACTION BADGES (Stock History) ── */
.action-badge{display:inline-block;padding:4px 11px;border-radius:20px;font-size:11px;font-weight:700;letter-spacing:1px;font-family:'Orbitron',sans-serif}
.action-ADD{background:rgba(0,200,83,.12);color:#00e676;border:1px solid rgba(0,200,83,.3)}
.action-DELETE{background:rgba(255,30,30,.12);color:#ff6b6b;border:1px solid rgba(255,30,30,.3)}
.action-SALE{background:rgba(0,150,255,.12);color:#00c6ff;border:1px solid rgba(0,150,255,.3)}
.action-UPDATE{background:rgba(255,200,0,.12);color:#ffcc00;border:1px solid rgba(255,200,0,.3)}
.action-ADJUST{background:rgba(150,0,255,.12);color:#c084ff;border:1px solid rgba(150,0,255,.3)}

/* ── POPUP / ALERTS ── */
.popup{padding:13px 18px;border-radius:13px;font-weight:700;font-size:14px;margin-bottom:18px;animation:popupIn .3s ease;letter-spacing:.5px}
.popup.success{background:linear-gradient(135deg,#00c853,#00e5ff);color:#001a0a;box-shadow:0 4px 20px rgba(0,200,83,.3)}
.popup.error{background:linear-gradient(135deg,#ff3030,#ff0054);color:#fff;box-shadow:0 4px 20px rgba(255,30,0,.3)}
@keyframes popupIn{from{transform:scale(.9) translateY(-8px);opacity:0}to{transform:scale(1) translateY(0);opacity:1}}
.saved-badge{display:inline-block;padding:2px 8px;background:rgba(0,200,83,.1);border:1px solid rgba(0,200,83,.28);color:#00e676;border-radius:5px;font-size:10px;font-weight:700;letter-spacing:1px;margin-left:6px;vertical-align:middle}

/* ── BILL POPUP ── */
.bill-popup-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.82);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(10px);padding:16px}
.bill-popup-overlay.show{display:flex;animation:fadeIn .25s ease}
@keyframes fadeIn{from{opacity:0}to{opacity:1}}
.bill-popup-box{background:#0d001e;border:1.5px solid rgba(255,200,0,.25);border-radius:22px;padding:28px;max-width:560px;width:100%;max-height:90vh;overflow-y:auto;position:relative;box-shadow:0 20px 60px rgba(0,0,0,.7)}
.bill-popup-close{position:absolute;top:14px;right:16px;background:rgba(255,50,50,.1);border:1px solid rgba(255,50,50,.35);color:#ff6b6b;border-radius:8px;padding:4px 13px;font-family:'Rajdhani',sans-serif;font-weight:700;font-size:14px;cursor:pointer;transition:background .2s}
.bill-popup-close:hover{background:rgba(255,50,50,.28)}
.bill-popup-title{font-family:'Orbitron',sans-serif;font-size:15px;color:var(--gold);margin-bottom:18px;padding-right:60px}
.bill-popup-meta{background:rgba(255,255,255,.03);border-radius:12px;padding:14px 16px;margin-bottom:16px;display:grid;grid-template-columns:1fr 1fr;gap:8px 16px}
.bill-popup-meta-item{font-size:13px}
.bill-popup-meta-item span{color:var(--text-dim);font-size:10px;letter-spacing:1.5px;text-transform:uppercase;display:block;margin-bottom:2px}
.bill-popup-grand{display:flex;justify-content:space-between;align-items:center;background:rgba(255,204,68,.05);border:1px solid rgba(255,204,68,.18);border-radius:12px;padding:13px 18px;margin-bottom:16px}
.bill-popup-grand span:first-child{font-size:11px;color:var(--text-dim);letter-spacing:1.5px;text-transform:uppercase}
.bill-popup-grand span:last-child{font-family:'Orbitron',sans-serif;font-size:22px;color:var(--gold)}
.bill-popup-actions{display:flex;gap:10px;flex-wrap:wrap}
.bill-popup-loading{text-align:center;padding:40px;color:var(--text-dim);font-size:14px;letter-spacing:1px}

/* ── PDF SPINNER ── */
.pdf-saving-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:99998;align-items:center;justify-content:center;backdrop-filter:blur(6px)}
.pdf-saving-overlay.show{display:flex}
.pdf-saving-box{background:#0d001e;border:1.5px solid rgba(150,0,255,.4);border-radius:18px;padding:28px 36px;text-align:center}
.pdf-saving-box p{font-family:'Orbitron',sans-serif;font-size:13px;color:var(--gold);margin-top:14px;letter-spacing:1px}
.spinner{width:44px;height:44px;border:4px solid rgba(150,0,255,.2);border-top-color:#c000ff;border-radius:50%;animation:spin .8s linear infinite;margin:0 auto}
@keyframes spin{to{transform:rotate(360deg)}}

/* ── WHATSAPP OVERLAY ── */
.wa-sending-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:99999;align-items:center;justify-content:center;backdrop-filter:blur(8px)}
.wa-sending-overlay.show{display:flex;animation:fadeIn .2s ease}
.wa-sending-box{background:#0a1a0d;border:2px solid rgba(37,211,102,.5);border-radius:22px;padding:36px 40px;text-align:center;max-width:360px;width:92%}
.wa-sending-icon{font-size:48px;margin-bottom:12px;animation:waBounce .6s ease infinite alternate}
@keyframes waBounce{from{transform:scale(1)}to{transform:scale(1.15)}}
.wa-sending-title{font-family:'Orbitron',sans-serif;font-size:15px;color:#25d366;margin-bottom:8px}
.wa-sending-sub{font-size:13px;color:rgba(180,240,180,.6);line-height:1.6}

/* ── STOCK INDICATOR BARS ── */
.stock-bar-wrap{display:flex;align-items:center;gap:10px}
.stock-bar{flex:1;height:6px;background:rgba(255,255,255,.08);border-radius:3px;overflow:hidden}
.stock-bar-fill{height:100%;border-radius:3px;transition:width .4s ease}
.stock-bar-fill.high{background:linear-gradient(90deg,#00c853,#00e5ff)}
.stock-bar-fill.low{background:linear-gradient(90deg,#ff8f00,#ffcc00)}
.stock-bar-fill.zero{background:linear-gradient(90deg,#ff3030,#ff0054)}

/* ── ADD STOCK INLINE ── */
.add-stock-form{display:flex;gap:8px;align-items:center}
.add-stock-form input{width:80px;padding:7px 10px;font-size:13px}
.click-hint{font-size:11px;color:var(--text-dim);letter-spacing:1px;margin-bottom:10px}
.click-hint span{color:#00c6ff}

/* ── REPORT STATS ── */
.report-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:14px;margin-bottom:24px}
.rstat{background:var(--panel);border:1px solid var(--panel-border);border-radius:14px;padding:18px;text-align:center}
.rstat .rv{font-family:'Orbitron',sans-serif;font-size:20px;color:var(--gold);margin-bottom:4px}
.rstat .rl{font-size:10px;color:var(--text-dim);letter-spacing:1.5px;text-transform:uppercase}

/* ── TOP PRODUCTS ── */
.top-prod-list{margin-top:8px}
.top-prod-item{display:flex;align-items:center;gap:12px;padding:10px 0;border-bottom:1px solid rgba(255,255,255,.04)}
.top-prod-item:last-child{border-bottom:none}
.top-rank{font-family:'Orbitron',sans-serif;font-size:11px;color:var(--text-dim);width:22px;text-align:center;flex-shrink:0}
.top-rank.r1{color:#ffcc44}.top-rank.r2{color:#c0c0c0}.top-rank.r3{color:#cd7f32}
.top-prod-name{flex:1;font-size:13px;color:var(--text)}
.top-prod-qty{font-family:'Orbitron',sans-serif;font-size:12px;color:var(--cyan)}

/* ── DECO ── */
.deco-divider{display:flex;align-items:center;gap:12px;margin:20px 0;padding:0 4px}
.deco-divider::before,.deco-divider::after{content:'';flex:1;height:1px;background:linear-gradient(90deg,transparent,rgba(255,107,0,.4),transparent)}
.deco-divider span{font-size:16px;animation:spinDeco 8s linear infinite;display:inline-block;color:var(--gold)}
@keyframes spinDeco{100%{transform:rotate(360deg)}}

/* ── LEGEND DOTS ── */
.legend{display:flex;gap:16px;flex-wrap:wrap;margin-top:6px}
.legend-item{display:flex;align-items:center;gap:6px;font-size:11px;color:var(--text-dim);letter-spacing:.5px}
.legend-dot{width:10px;height:10px;border-radius:50%;flex-shrink:0}

/* ── STOCK HISTORY SUMMARY CARDS ── */
.sh-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;margin-bottom:22px}
.sh-card{background:var(--panel);border:1px solid var(--panel-border);border-radius:14px;padding:16px 18px;text-align:center;position:relative;overflow:hidden}
.sh-card::before{content:'';position:absolute;top:0;left:0;right:0;height:2px;background:var(--accent2,linear-gradient(90deg,#00c853,#00e5ff))}
.sh-card .shv{font-family:'Orbitron',sans-serif;font-size:20px;color:var(--gold);font-weight:700;margin-bottom:4px}
.sh-card .shl{font-size:9px;color:var(--text-dim);letter-spacing:2px;text-transform:uppercase}

/* ── MOBILE ── */
@media(max-width:768px){
  .sidebar{width:200px}
  .main{margin-left:200px}
  .charts-grid{grid-template-columns:1fr}
  .stats-grid{grid-template-columns:repeat(2,1fr)}
}
@media(max-width:580px){
  .sidebar{transform:translateX(-100%);transition:transform .3s}
  .sidebar.open{transform:translateX(0)}
  .main{margin-left:0}
  .topbar{padding:12px 16px}
  .content{padding:16px}
  .stats-grid{grid-template-columns:1fr}
}
</style>
</head>
<body>

<div class="sparks-container" id="sparks"></div>

<!-- PDF Spinner -->
<div class="pdf-saving-overlay" id="pdfSavingOverlay"><div class="pdf-saving-box"><div class="spinner"></div><p id="pdfSavingMsg">Saving PDF…</p></div></div>
<!-- WA Overlay -->
<div class="wa-sending-overlay" id="waSendingOverlay"><div class="wa-sending-box"><div class="wa-sending-icon">📲</div><div class="wa-sending-title">Opening WhatsApp…</div><div class="wa-sending-sub">PDF downloading &amp; WhatsApp opening with bill summary.</div></div></div>
<!-- Bill Popup -->
<div class="bill-popup-overlay" id="billPopupOverlay" onclick="closeBillPopup(event)"><div class="bill-popup-box" id="billPopupBox"><button class="bill-popup-close" onclick="closeBillPopup()">✕ Close</button><div id="billPopupContent"><div class="bill-popup-loading">⏳ Loading…</div></div></div></div>

<div class="layout">

<!-- ══ SIDEBAR ══════════════════════════════════════════════════════════════ -->
<aside class="sidebar" id="sidebar">
  <div class="sidebar-logo">
    <span class="logo-icon">🎆</span>
    <h2>AKV TRADERS</h2>
    <p>WHOLESALE &amp; RETAIL SALES</p>
  </div>

  <div class="sidebar-contact">
    <div class="sc-title">CONTACT</div>
    <div class="sc-row"><span>👤</span><span>A. Balamurugan</span></div>
    <div class="sc-row"><span>📞</span><span>9442431934 / 99445 11476</span></div>
    <div class="sc-row"><span>📍</span><span>Sivakasi</span></div>
  </div>

  <div class="owner-badge">
    <div class="dot"></div>
    <div class="info">
      <div class="role">👑 OWNER</div>
      <div class="name"><?php echo htmlspecialchars($user_name); ?></div>
    </div>
  </div>

  <div class="nav-section">Main</div>
  <a class="nav-item <?php echo $active_tab==='dashboard'?'active':''; ?>" onclick="show('dashboard')" href="#">
    <span class="nav-icon">📊</span> Dashboard
  </a>
  <a class="nav-item <?php echo $active_tab==='reports'?'active':''; ?>" onclick="show('reports')" href="#">
    <span class="nav-icon">📋</span> Reports
  </a>
  <a class="nav-item <?php echo $active_tab==='stock_history'?'active':''; ?>" onclick="show('stock_history')" href="#">
    <span class="nav-icon">🕓</span> Stock History
  </a>

  <div class="nav-section">Inventory</div>
  <a class="nav-item <?php echo $active_tab==='inventory'?'active':''; ?>" onclick="show('inventory')" href="#">
    <span class="nav-icon">📦</span> Inventory
    <?php if(($out_stock['cnt']??0)>0): ?><span class="nav-badge"><?php echo $out_stock['cnt']; ?></span><?php endif; ?>
  </a>
  <a class="nav-item <?php echo $active_tab==='stock'?'active':''; ?>" onclick="show('stock')" href="#">
    <span class="nav-icon">➕</span> Add Product
  </a>
  <?php if ($editData): ?>
  <a class="nav-item <?php echo $active_tab==='editpanel'?'active':''; ?>" onclick="show('editpanel')" href="#">
    <span class="nav-icon">✏️</span> Edit Product
  </a>
  <?php endif; ?>

  <div class="sidebar-footer">
    <a href="index.html" class="btn-logout">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
      Logout
    </a>
  </div>
</aside>

<!-- ══ MAIN ══════════════════════════════════════════════════════════════════ -->
<div class="main">
<div class="topbar">
  <div class="topbar-left">
    <h1 id="pageTitle">📊 Dashboard</h1>
    <p id="pageSubtitle">Sales overview &amp; analytics</p>
  </div>
  <div class="topbar-right">
    <div>
      <div class="time-display" id="liveClock"></div>
      <div class="date-display" id="liveDate"></div>
    </div>
  </div>
</div>

<div class="content">
<input type="hidden" id="php_active_tab" value="<?php echo htmlspecialchars($active_tab); ?>">

<!-- ══════════════════════════════════════════════════════════════════
     DASHBOARD
══════════════════════════════════════════════════════════════════ -->
<div id="dashboard" class="section">

  <!-- KPI CARDS -->
  <div class="stats-grid">
    <div class="stat-card success" style="--accent:linear-gradient(90deg,#00c853,#00e5ff)">
      <span class="card-icon">💰</span>
      <div class="card-val">₹<?php echo number_format($total_retail['tot'],0); ?></div>
      <div class="card-lbl">Retail Revenue <?php echo $cur_year; ?></div>
      <div class="card-sub">📋 <?php echo $total_retail['cnt']; ?> Bills</div>
    </div>
    <div class="stat-card info" style="--accent:linear-gradient(90deg,#ff8f00,#ffcc00)">
      <span class="card-icon">🏭</span>
      <div class="card-val">₹<?php echo number_format($ws_total['tot'],0); ?></div>
      <div class="card-lbl">Wholesale Revenue <?php echo $cur_year; ?></div>
      <div class="card-sub">📋 <?php echo $ws_total['cnt']; ?> Invoices</div>
    </div>
    <div class="stat-card" style="--accent:linear-gradient(90deg,#7c00ff,#c000ff)">
      <span class="card-icon">📈</span>
      <div class="card-val">₹<?php echo number_format($total_retail['tot']+$ws_total['tot'],0); ?></div>
      <div class="card-lbl">Total Revenue <?php echo $cur_year; ?></div>
      <div class="card-sub">Combined sales</div>
    </div>
    <div class="stat-card warn">
      <span class="card-icon">☀️</span>
      <div class="card-val">₹<?php echo number_format($today_retail['tot']+$today_ws['tot'],0); ?></div>
      <div class="card-lbl">Today's Revenue</div>
      <div class="card-sub">Retail ₹<?php echo number_format($today_retail['tot'],0); ?> | WS ₹<?php echo number_format($today_ws['tot'],0); ?></div>
    </div>
    <div class="stat-card" style="--accent:linear-gradient(90deg,#0080ff,#00c6ff)">
      <span class="card-icon">📦</span>
      <div class="card-val"><?php echo number_format($total_products['qty'],0); ?></div>
      <div class="card-lbl">Total Stock (pcs)</div>
      <div class="card-sub"><?php echo $total_products['cnt']; ?> Product Types</div>
    </div>
    <div class="stat-card <?php echo ($out_stock['cnt']>0)?'danger':''; ?>" style="--accent:<?php echo $out_stock['cnt']>0?'linear-gradient(90deg,#ff3030,#ff0054)':'linear-gradient(90deg,#ff8f00,#ffcc00)'; ?>">
      <span class="card-icon">⚠️</span>
      <div class="card-val"><?php echo $low_stock['cnt']+$out_stock['cnt']; ?></div>
      <div class="card-lbl">Stock Alerts</div>
      <div class="card-sub">🔴 <?php echo $out_stock['cnt']; ?> Out | 🟠 <?php echo $low_stock['cnt']; ?> Low</div>
    </div>
  </div>

  <!-- CHART FILTERS -->
  <div class="chart-panel full" style="margin-bottom:18px;">
    <div class="chart-header">
      <div>
        <div class="chart-title">📊 SALES OVERVIEW</div>
        <div class="legend" style="margin-top:8px;">
          <div class="legend-item"><div class="legend-dot" style="background:#00c853"></div>Retail Sales</div>
          <div class="legend-item"><div class="legend-dot" style="background:#ff8f00"></div>Wholesale Sales</div>
        </div>
      </div>
      <div class="chart-filters">
        <button class="filter-btn" onclick="setChartPeriod('week',this)">Week</button>
        <button class="filter-btn active" onclick="setChartPeriod('year',this)">Year</button>
        <button class="filter-btn" onclick="setChartPeriod('month',this)">Month</button>
        <select class="filter-select" id="chartYear" onchange="reloadChart()"><?php for($y=date('Y');$y>=date('Y')-5;$y--) echo "<option value='$y'".($y==date('Y')?' selected':'').">$y</option>"; ?></select>
        <select class="filter-select" id="chartMonth" onchange="reloadChart()"><?php $months=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec']; for($m=1;$m<=12;$m++) echo "<option value='$m'".($m==date('m')?' selected':'').">".($months[$m-1])."</option>"; ?></select>
      </div>
    </div>
    <canvas id="salesChart" height="90"></canvas>
  </div>

  <!-- PIE + TOP PRODUCTS -->
  <div class="charts-grid">
    <div class="chart-panel">
      <div class="chart-header">
        <div class="chart-title">🍩 SALES DISTRIBUTION</div>
      </div>
      <div style="max-width:260px;margin:0 auto;">
        <canvas id="pieChart" height="200"></canvas>
      </div>
      <div class="legend" style="justify-content:center;margin-top:14px;">
        <div class="legend-item"><div class="legend-dot" style="background:#00c853"></div>Retail</div>
        <div class="legend-item"><div class="legend-dot" style="background:#ff8f00"></div>Wholesale</div>
      </div>
    </div>
    <div class="chart-panel">
      <div class="chart-header">
        <div class="chart-title">🏆 TOP PRODUCTS</div>
      </div>
      <div class="top-prod-list" id="topProdList">
        <div style="color:var(--text-dim);font-size:13px;text-align:center;padding:20px;">Loading…</div>
      </div>
    </div>
  </div>

  <!-- STOCK CHART -->
  <div class="chart-panel" style="margin-bottom:18px;">
    <div class="chart-header">
      <div class="chart-title">📦 STOCK LEVELS — TOP 10 PRODUCTS</div>
    </div>
    <canvas id="stockChart" height="100"></canvas>
  </div>

  <!-- PROFIT SUMMARY -->
  <div class="deco-divider"><span>🎇</span></div>
  <div class="profit-strip" id="profitStrip">
    <?php
    $rt=$total_retail['tot']; $wt=$ws_total['tot']; $grand=$rt+$wt;
    $r_tx=$conn->query("SELECT COUNT(DISTINCT bill_no) as c FROM retail_sales WHERE YEAR(sale_date)=$cur_year")->fetch_assoc();
    $w_tx=$conn->query("SELECT COUNT(DISTINCT inv_no) as c FROM wholesale_sales WHERE YEAR(sale_date)=$cur_year")->fetch_assoc();
    $best_month_r=$conn->query("SELECT MONTH(sale_date) as m,SUM(total) as tot FROM retail_sales WHERE YEAR(sale_date)=$cur_year GROUP BY MONTH(sale_date) ORDER BY tot DESC LIMIT 1")->fetch_assoc();
    $months_arr=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    $best_m_name=$best_month_r?$months_arr[$best_month_r['m']-1]:'—';
    $avg_r=$r_tx['c']>0?$rt/$r_tx['c']:0;
    $avg_w=$w_tx['c']>0?$wt/$w_tx['c']:0;
    ?>
    <div class="profit-card green"><div class="pval">₹<?php echo number_format($rt,0); ?></div><div class="plbl">Retail Total</div></div>
    <div class="profit-card orange"><div class="pval">₹<?php echo number_format($wt,0); ?></div><div class="plbl">Wholesale Total</div></div>
    <div class="profit-card"><div class="pval">₹<?php echo number_format($grand,0); ?></div><div class="plbl">Combined Revenue</div></div>
    <div class="profit-card blue"><div class="pval">₹<?php echo number_format($avg_r,0); ?></div><div class="plbl">Avg Retail Bill</div></div>
    <div class="profit-card blue"><div class="pval">₹<?php echo number_format($avg_w,0); ?></div><div class="plbl">Avg WS Invoice</div></div>
    <div class="profit-card orange"><div class="pval"><?php echo $best_m_name; ?></div><div class="plbl">Best Retail Month</div></div>
  </div>

</div><!-- /dashboard -->

<!-- ══════════════════════════════════════════════════════════════════
     REPORTS
══════════════════════════════════════════════════════════════════ -->
<div id="reports" class="section">
  <div class="section-title"><span class="s-icon" style="background:rgba(0,150,255,.15);">📋</span> Sales Reports</div>

  <div class="form-panel">
    <form method="GET" action="">
      <input type="hidden" name="tab" value="reports">
      <div class="form-grid">
        <div class="field"><label>By Date</label><input type="date" name="date" value="<?php echo htmlspecialchars($date_filter); ?>"></div>
        <div class="field"><label>By Month</label><input type="month" name="month" value="<?php echo htmlspecialchars($month_filter); ?>"></div>
        <div class="field"><label>Party / Customer</label><input type="text" name="party" placeholder="Filter by name…" value="<?php echo htmlspecialchars($party_filter); ?>"></div>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <button class="btn btn-filter" type="submit">🔍 Apply Filter</button>
        <a href="?tab=reports" class="btn" style="background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.12);color:var(--text);">✕ Clear</a>
      </div>
    </form>
  </div>

  <div class="report-stats">
    <div class="rstat"><div class="rv">₹<?php echo number_format($r_total['tot'],2); ?></div><div class="rl">🛒 Retail Revenue</div></div>
    <div class="rstat"><div class="rv">₹<?php echo number_format($ws_total['tot'],2); ?></div><div class="rl">🏭 Wholesale Revenue</div></div>
    <div class="rstat"><div class="rv">₹<?php echo number_format($r_total['tot']+$ws_total['tot'],2); ?></div><div class="rl">💰 Total Revenue</div></div>
    <div class="rstat"><div class="rv"><?php echo (int)$r_total['cnt']+(int)$ws_total['cnt']; ?></div><div class="rl">📋 Transactions</div></div>
  </div>

  <div class="section-title" style="font-size:14px;margin-bottom:8px;"><span class="s-icon" style="background:rgba(0,200,83,.12);font-size:15px;">🛒</span> Retail Sales</div>
  <p class="click-hint" style="margin-bottom:10px;">👉 <span>Click any row</span> to view bill &amp; download PDF</p>
  <div class="form-panel" style="padding:0;overflow:hidden;">
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Bill No</th><th>Customer</th><th>Phone</th><th>Total ₹</th><th>Date &amp; Time</th><th>PDF</th></tr></thead>
      <tbody>
      <?php
      $res=$conn->query("SELECT bill_no,customer_name,phone,SUM(total) as total,MIN(sale_date) as sale_date FROM retail_sales WHERE $r_where GROUP BY bill_no,customer_name,phone ORDER BY sale_date DESC");
      $has_r=false;
      while($r=$res->fetch_assoc()):
        $has_r=true;
        $hr=$conn->query("SELECT id FROM retail_bill_pdfs WHERE ref_no='{$conn->real_escape_string($r['bill_no'])}' LIMIT 1");
        $has_pdf=$hr&&$hr->num_rows>0;
      ?>
      <tr class="report-row" onclick="openBillPopup('retail','<?php echo htmlspecialchars($r['bill_no'],ENT_QUOTES); ?>')">
        <td class="barcode"><?php echo htmlspecialchars($r['bill_no']); ?></td>
        <td><?php echo htmlspecialchars($r['customer_name']); ?></td>
        <td><?php echo htmlspecialchars($r['phone']); ?></td>
        <td><strong>₹<?php echo number_format($r['total'],2); ?></strong></td>
        <td><?php echo $r['sale_date']; ?></td>
        <td><?php echo $has_pdf?"<span class='saved-badge'>✓ Saved</span>":"<span style='color:var(--text-dim);font-size:12px;'>—</span>"; ?></td>
      </tr>
      <?php endwhile;
      if(!$has_r):?><tr><td colspan="6" style="text-align:center;color:var(--text-dim);padding:24px;">No retail sales found.</td></tr><?php endif;?>
      </tbody>
    </table>
  </div>
  </div>

  <div class="deco-divider" style="margin:22px 0;"><span>🎇</span></div>

  <div class="section-title" style="font-size:14px;margin-bottom:8px;"><span class="s-icon" style="background:rgba(255,150,0,.12);font-size:15px;">🏭</span> Wholesale Sales</div>
  <p class="click-hint" style="margin-bottom:10px;">👉 <span>Click any row</span> to view invoice &amp; download PDF</p>
  <div class="form-panel" style="padding:0;overflow:hidden;">
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Invoice No</th><th>Party</th><th>Phone</th><th>Address</th><th>Total ₹</th><th>Date &amp; Time</th><th>PDF</th></tr></thead>
      <tbody>
      <?php
      $res=$conn->query("SELECT inv_no,party_name,phone,address,SUM(total) as total,MIN(sale_date) as sale_date FROM wholesale_sales WHERE $ws_where GROUP BY inv_no,party_name,phone,address ORDER BY sale_date DESC");
      $has_ws=false;
      while($r=$res->fetch_assoc()):
        $has_ws=true;
        $inv=$r['inv_no']?:$r['party_name'];
        $hw=$conn->query("SELECT id FROM wholesale_bill_pdfs WHERE ref_no='{$conn->real_escape_string($inv)}' LIMIT 1");
        $has_pdf=$hw&&$hw->num_rows>0;
      ?>
      <tr class="report-row" onclick="openBillPopup('wholesale','<?php echo htmlspecialchars($inv,ENT_QUOTES); ?>')">
        <td class="barcode"><?php echo htmlspecialchars($inv); ?></td>
        <td><?php echo htmlspecialchars($r['party_name']); ?></td>
        <td><?php echo htmlspecialchars($r['phone']); ?></td>
        <td><?php echo htmlspecialchars($r['address']); ?></td>
        <td><strong>₹<?php echo number_format($r['total'],2); ?></strong></td>
        <td><?php echo $r['sale_date']; ?></td>
        <td><?php echo $has_pdf?"<span class='saved-badge'>✓ Saved</span>":"<span style='color:var(--text-dim);font-size:12px;'>—</span>"; ?></td>
      </tr>
      <?php endwhile;
      if(!$has_ws):?><tr><td colspan="7" style="text-align:center;color:var(--text-dim);padding:24px;">No wholesale sales found.</td></tr><?php endif;?>
      </tbody>
    </table>
  </div>
  </div>
</div><!-- /reports -->

<!-- ══════════════════════════════════════════════════════════════════
     STOCK HISTORY
══════════════════════════════════════════════════════════════════ -->
<div id="stock_history" class="section">
  <div class="section-title">
    <span class="s-icon" style="background:rgba(0,200,255,.15);">🕓</span> Stock History
  </div>

  <!-- FILTER FORM -->
  <div class="form-panel">
    <form method="GET" action="">
      <input type="hidden" name="tab" value="stock_history">
      <div class="form-grid">
        <div class="field">
          <label>By Date</label>
          <input type="date" name="sh_date" value="<?php echo htmlspecialchars($sh_date); ?>">
        </div>
        <div class="field">
          <label>By Month</label>
          <input type="month" name="sh_month" value="<?php echo htmlspecialchars($sh_month); ?>">
        </div>
        <div class="field">
          <label>Action Type</label>
          <select name="sh_action">
            <option value="">— All Actions —</option>
            <?php
            $acts=['ADD','DELETE','SALE','UPDATE','ADJUST'];
            foreach($acts as $act) echo "<option value='$act'".($sh_action===$act?' selected':'').">$act</option>";
            ?>
          </select>
        </div>
        <div class="field">
          <label>Search</label>
          <input type="text" name="sh_search" placeholder="Product, user, note, ref…" value="<?php echo htmlspecialchars($sh_search); ?>">
        </div>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <button class="btn btn-filter" type="submit">🔍 Apply Filter</button>
        <a href="?tab=stock_history" class="btn" style="background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.12);color:var(--text);">✕ Clear</a>
      </div>
    </form>
  </div>

  <!-- SUMMARY CARDS -->
  <?php
  $sh_counts = [];
  $acts_list  = ['ADD','DELETE','SALE','UPDATE','ADJUST'];
  foreach($acts_list as $act){
    $r=$conn->query("SELECT COUNT(*) as cnt FROM stock_history WHERE action='$act' AND $sh_where");
    $sh_counts[$act]=$r?$r->fetch_assoc()['cnt']:0;
  }
  $sh_total_add    = (int)($conn->query("SELECT COALESCE(SUM(qty_change),0) as s FROM stock_history WHERE action='ADD' AND $sh_where")->fetch_assoc()['s']);
  $sh_total_remove = (int)($conn->query("SELECT COALESCE(SUM(ABS(qty_change)),0) as s FROM stock_history WHERE action IN('DELETE','SALE') AND $sh_where")->fetch_assoc()['s']);
  ?>
  <div class="sh-summary">
    <div class="sh-card" style="--accent2:linear-gradient(90deg,#00c853,#00e5ff)">
      <div class="shv"><?php echo number_format($sh_total_count['cnt']??0); ?></div>
      <div class="shl">Total Events</div>
    </div>
    <div class="sh-card" style="--accent2:linear-gradient(90deg,#00c853,#00e5ff)">
      <div class="shv" style="color:#00e676;">+<?php echo number_format($sh_total_add); ?></div>
      <div class="shl">Stock Added (pcs)</div>
    </div>
    <div class="sh-card" style="--accent2:linear-gradient(90deg,#ff3030,#ff0054)">
      <div class="shv" style="color:#ff6b6b;">-<?php echo number_format($sh_total_remove); ?></div>
      <div class="shl">Stock Removed (pcs)</div>
    </div>
    <div class="sh-card" style="--accent2:linear-gradient(90deg,#ff3030,#ff0054)">
      <div class="shv" style="color:#ff6b6b;"><?php echo $sh_counts['DELETE']; ?></div>
      <div class="shl">Deletions</div>
    </div>
    <div class="sh-card" style="--accent2:linear-gradient(90deg,#0080ff,#00c6ff)">
      <div class="shv" style="color:#00c6ff;"><?php echo $sh_counts['SALE']; ?></div>
      <div class="shl">Sale Events</div>
    </div>
    <div class="sh-card" style="--accent2:linear-gradient(90deg,#ffcc00,#ff8f00)">
      <div class="shv" style="color:#ffcc00;"><?php echo $sh_counts['UPDATE']; ?></div>
      <div class="shl">Updates</div>
    </div>
  </div>

  <!-- HISTORY TABLE -->
  <div class="form-panel" style="padding:0;overflow:hidden;">
  <div class="tbl-wrap">
    <table>
      <thead>
        <tr>
          <th>#</th>
          <th>Date &amp; Time</th>
          <th>Product</th>
          <th>Action</th>
          <th style="text-align:right;">Before</th>
          <th style="text-align:right;">Change</th>
          <th style="text-align:right;">After</th>
          <th>Ref No</th>
          <th>Changed By</th>
          <th>Note</th>
        </tr>
      </thead>
      <tbody>
      <?php
      $sh_res=$conn->query("SELECT * FROM stock_history WHERE $sh_where ORDER BY created_at DESC LIMIT 500");
      $has_sh=false;
      if($sh_res) while($sh=$sh_res->fetch_assoc()):
        $has_sh=true;
        $chg=(int)$sh['qty_change'];
        $chg_color=$chg>0?'#00e676':($chg<0?'#ff6b6b':'#ffcc44');
        $chg_prefix=$chg>0?'+':'';
        $act_cls='action-'.(isset($sh['action'])?htmlspecialchars($sh['action']):'');
      ?>
      <tr>
        <td style="color:var(--text-dim);font-size:12px;"><?php echo $sh['id']; ?></td>
        <td style="font-size:12px;white-space:nowrap;color:rgba(240,220,160,.75);"><?php echo htmlspecialchars($sh['created_at']); ?></td>
        <td style="font-weight:600;color:rgba(240,210,130,.9);max-width:160px;"><?php echo htmlspecialchars($sh['product_name']??'—'); ?></td>
        <td><span class="action-badge <?php echo $act_cls; ?>"><?php echo htmlspecialchars($sh['action']); ?></span></td>
        <td style="text-align:right;font-family:'Orbitron',sans-serif;font-size:12px;color:var(--text-dim);"><?php echo (int)$sh['qty_before']; ?></td>
        <td style="text-align:right;font-family:'Orbitron',sans-serif;font-size:13px;font-weight:700;color:<?php echo $chg_color; ?>;"><?php echo $chg_prefix.$chg; ?></td>
        <td style="text-align:right;font-family:'Orbitron',sans-serif;font-size:12px;color:var(--text-dim);"><?php echo (int)$sh['qty_after']; ?></td>
        <td class="barcode" style="font-size:10px;"><?php echo htmlspecialchars($sh['ref_no']??'—'); ?></td>
        <td style="font-size:12px;color:#c084ff;"><?php echo htmlspecialchars($sh['changed_by']??'—'); ?></td>
        <td style="font-size:12px;color:var(--text-dim);max-width:180px;"><?php echo htmlspecialchars($sh['note']??''); ?></td>
      </tr>
      <?php endwhile;
      if(!$has_sh):?>
      <tr><td colspan="10" style="text-align:center;color:var(--text-dim);padding:32px;font-size:13px;letter-spacing:1px;">
        📭 No stock history records found<?php echo ($sh_where!=='1=1')?' for the selected filter':''; ?>.
      </td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  </div>
  <p style="margin-top:10px;font-size:11px;color:var(--text-dim);letter-spacing:.8px;">
    Showing up to 500 most recent records.
    <span style="color:#00e676;">Green = stock added</span> ·
    <span style="color:#ff6b6b;">Red = stock removed/deleted</span>
  </p>
</div><!-- /stock_history -->

<!-- ══════════════════════════════════════════════════════════════════
     INVENTORY
══════════════════════════════════════════════════════════════════ -->
<div id="inventory" class="section">
  <div class="section-title"><span class="s-icon" style="background:rgba(150,0,255,.15);">📦</span> Current Inventory</div>
  <?php if(!empty($msg_inv)) echo $msg_inv; ?>
  <div class="form-panel" style="padding:0;overflow:hidden;">
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>#</th><th>Product Name</th><th>Barcode</th><th>Price ₹</th><th>Stock</th><th>Level</th><th>Add Stock</th><th>Edit</th><th>Del</th></tr></thead>
      <tbody>
      <?php
      $res=$conn->query("SELECT * FROM products ORDER BY quantity ASC");
      $max_qty_res=$conn->query("SELECT MAX(quantity) as mx FROM products"); $max_qty=max(1,$max_qty_res->fetch_assoc()['mx']??1);
      while($r=$res->fetch_assoc()):
        $qc=$r['quantity']==0?'qty-zero':($r['quantity']<10?'qty-low':'qty-ok');
        $bc=$r['quantity']==0?'zero':($r['quantity']<10?'low':'high');
        $pct=min(100,round($r['quantity']/$max_qty*100));
      ?>
      <tr>
        <td><?php echo $r['id']; ?></td>
        <td style="font-weight:600;color:rgba(240,220,160,.9);"><?php echo htmlspecialchars($r['name']); ?></td>
        <td class="barcode"><?php echo $r['barcode']; ?></td>
        <td>₹<?php echo number_format($r['price'],2); ?></td>
        <td><span class="qty-badge <?php echo $qc; ?>"><?php echo $r['quantity']; ?> pcs</span></td>
        <td style="min-width:100px;">
          <div class="stock-bar-wrap">
            <div class="stock-bar"><div class="stock-bar-fill <?php echo $bc; ?>" style="width:<?php echo $pct; ?>%"></div></div>
            <span style="font-size:10px;color:var(--text-dim);width:32px;text-align:right;"><?php echo $pct; ?>%</span>
          </div>
        </td>
        <td>
          <form method="POST" class="add-stock-form">
            <input type="hidden" name="stock_id" value="<?php echo $r['id']; ?>">
            <input type="number" name="stock_add" placeholder="Add" min="1" style="width:70px;padding:6px 8px;font-size:12px;">
            <button type="submit" name="add_stock" class="btn btn-stock">➕</button>
          </form>
        </td>
        <td><a href="?tab=inventory&edit=<?php echo $r['id']; ?>" class="edit-link">✏️ Edit</a></td>
        <td>
          <?php if($r['quantity']==0): ?>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete permanently?')">
            <input type="hidden" name="delete_id" value="<?php echo $r['id']; ?>">
            <button type="submit" name="delete_zero" class="btn btn-delete-zero">🗑</button>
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
  </div>
  <p style="margin-top:12px;font-size:11px;color:var(--text-dim);letter-spacing:1px;">⚠️ Red = out of stock (deletable). Orange = low stock (&lt;10).</p>
</div><!-- /inventory -->

<!-- ══════════════════════════════════════════════════════════════════
     ADD PRODUCT
══════════════════════════════════════════════════════════════════ -->
<div id="stock" class="section">
  <div class="section-title"><span class="s-icon" style="background:rgba(255,100,0,.15);">🎆</span> Add New Product</div>
  <?php if(!empty($msg)&&isset($_POST['add'])) echo $msg; ?>
  <div class="form-panel">
    <form method="POST">
      <div class="form-grid">
        <div class="field"><label>Product Name</label><input type="text" name="name" placeholder="e.g. Golden Sparkle 500g" required></div>
        <div class="field"><label>Price (₹)</label><input type="number" name="price" placeholder="0.00" step="0.01" min="0" required></div>
        <div class="field"><label>Quantity (pcs)</label><input type="number" name="qty" placeholder="0" min="0" required></div>
      </div>
      <button type="submit" name="add" class="btn btn-add">🚀 Add Product</button>
    </form>
  </div>
</div><!-- /stock -->

<!-- ══════════════════════════════════════════════════════════════════
     EDIT PRODUCT
══════════════════════════════════════════════════════════════════ -->
<div id="editpanel" class="section">
  <div class="section-title"><span class="s-icon" style="background:rgba(255,200,0,.15);">✏️</span> Edit Product</div>
  <?php if(!empty($msg)&&isset($_POST['update'])) echo $msg; ?>
  <?php if($editData): ?>
  <div class="form-panel">
    <form method="POST">
      <input type="hidden" name="id" value="<?php echo $editData['id']; ?>">
      <div class="form-grid">
        <div class="field"><label>Product Name</label><input type="text" name="name" value="<?php echo htmlspecialchars($editData['name']); ?>" required></div>
        <div class="field"><label>Price (₹)</label><input type="number" name="price" step="0.01" min="0" value="<?php echo $editData['price']; ?>" required></div>
        <div class="field"><label>Quantity (pcs)</label><input type="number" name="qty" min="0" value="<?php echo $editData['quantity']; ?>" required></div>
      </div>
      <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
        <button type="submit" name="update" class="btn btn-update">⚡ Update Product</button>
        <a href="?tab=inventory" style="color:var(--text-dim);font-size:13px;text-decoration:none;">← Cancel</a>
      </div>
    </form>
  </div>
  <?php else: ?>
    <div class="form-panel"><p style="color:var(--text-dim);font-size:14px;letter-spacing:1px;">Select a product to edit from the Inventory tab.</p></div>
  <?php endif; ?>
</div><!-- /editpanel -->

</div><!-- /content -->
</div><!-- /main -->
</div><!-- /layout -->

<!-- ══ SCRIPTS ══════════════════════════════════════════════════════════════ -->
<script>
// ── BUSINESS DETAILS (used in PDF & WhatsApp) ────────────────────────────────
const BIZ = {
  name:    'AKV TRADERS',
  tagline: 'Wholesale & Retail Sales',
  contact: 'A. Balamurugan',
  phones:  '9442431934 / 99445 11476',
  place:   'Sivakasi'
};

// ── NAV & TAB SWITCHER ────────────────────────────────────────────────────────
const pageTitles = {
  dashboard:     ['📊 Dashboard','Sales overview & analytics'],
  reports:       ['📋 Reports','Detailed sales records'],
  stock_history: ['🕓 Stock History','Full stock activity log'],
  inventory:     ['📦 Inventory','Stock management'],
  stock:         ['➕ Add Product','Add new product'],
  editpanel:     ['✏️ Edit Product','Update product details'],
};
function show(id) {
  document.querySelectorAll('.section').forEach(s=>s.classList.remove('active'));
  const el=document.getElementById(id);
  if(el) el.classList.add('active');
  document.querySelectorAll('.nav-item').forEach(n=>n.classList.remove('active'));
  document.querySelectorAll(`.nav-item[onclick*="${id}"]`).forEach(n=>n.classList.add('active'));
  const t=pageTitles[id]||[id,''];
  document.getElementById('pageTitle').textContent=t[0];
  document.getElementById('pageSubtitle').textContent=t[1];
  if(id==='dashboard') initCharts();
}
(function(){
  const tab=document.getElementById('php_active_tab').value||'dashboard';
  show(tab);
})();

// ── LIVE CLOCK ────────────────────────────────────────────────────────────────
function updateClock(){
  const now=new Date();
  document.getElementById('liveClock').textContent=now.toLocaleTimeString('en-IN',{hour:'2-digit',minute:'2-digit',second:'2-digit'});
  document.getElementById('liveDate').textContent=now.toLocaleDateString('en-IN',{weekday:'short',day:'numeric',month:'short',year:'numeric'});
}
updateClock(); setInterval(updateClock,1000);

// ── CHART STATE ───────────────────────────────────────────────────────────────
let chartPeriod='year';
let salesChartInst=null, pieChartInst=null, stockChartInst=null;
let chartsInited=false;

function setChartPeriod(p, btn) {
  chartPeriod=p;
  document.querySelectorAll('.filter-btn').forEach(b=>b.classList.remove('active'));
  if(btn) btn.classList.add('active');
  loadChartData();
}
function reloadChart(){ loadChartData(); }

async function loadChartData() {
  const year=document.getElementById('chartYear').value;
  const month=document.getElementById('chartMonth').value;
  try {
    const res=await fetch(`?chart_data=1&period=${chartPeriod}&year=${year}&month=${month}`);
    const data=await res.json();
    if(!data.ok) return;
    renderSalesChart(data);
    renderPieChart(data);
    renderTopProducts(data);
  } catch(e){ console.error(e); }
}

async function initCharts(){
  if(chartsInited) return; chartsInited=true;
  await loadChartData();
  loadStockChart();
}

function renderSalesChart(data){
  const ctx=document.getElementById('salesChart').getContext('2d');
  if(salesChartInst) salesChartInst.destroy();
  salesChartInst=new Chart(ctx,{
    type:'bar',
    data:{
      labels:data.labels,
      datasets:[
        {label:'Retail ₹',data:data.retail,backgroundColor:'rgba(0,200,83,.55)',borderColor:'rgba(0,200,83,1)',borderWidth:1.5,borderRadius:5,hoverBackgroundColor:'rgba(0,200,83,.8)'},
        {label:'Wholesale ₹',data:data.wholesale,backgroundColor:'rgba(255,143,0,.55)',borderColor:'rgba(255,143,0,1)',borderWidth:1.5,borderRadius:5,hoverBackgroundColor:'rgba(255,143,0,.8)'}
      ]
    },
    options:{
      responsive:true,maintainAspectRatio:true,
      plugins:{legend:{display:false},tooltip:{backgroundColor:'rgba(8,0,18,.95)',titleColor:'#ffcc44',bodyColor:'#f0e6c8',borderColor:'rgba(255,200,68,.2)',borderWidth:1,callbacks:{label:ctx=>`₹${ctx.parsed.y.toLocaleString('en-IN',{minimumFractionDigits:2})}`}}},
      scales:{
        x:{grid:{color:'rgba(255,255,255,.04)'},ticks:{color:'rgba(240,220,160,.6)',font:{family:'Rajdhani',size:11}}},
        y:{grid:{color:'rgba(255,255,255,.06)'},ticks:{color:'rgba(240,220,160,.6)',font:{family:'Rajdhani',size:11},callback:v=>'₹'+v.toLocaleString('en-IN')}}
      }
    }
  });
}

function renderPieChart(data){
  const ctx=document.getElementById('pieChart').getContext('2d');
  const rTotal=data.retail.reduce((a,b)=>a+b,0);
  const wTotal=data.wholesale.reduce((a,b)=>a+b,0);
  if(pieChartInst) pieChartInst.destroy();
  pieChartInst=new Chart(ctx,{
    type:'doughnut',
    data:{
      labels:['Retail','Wholesale'],
      datasets:[{data:[rTotal,wTotal],backgroundColor:['rgba(0,200,83,.8)','rgba(255,143,0,.8)'],borderColor:['rgba(0,200,83,1)','rgba(255,143,0,1)'],borderWidth:2,hoverOffset:8}]
    },
    options:{
      responsive:true,cutout:'68%',
      plugins:{
        legend:{display:false},
        tooltip:{backgroundColor:'rgba(8,0,18,.95)',titleColor:'#ffcc44',bodyColor:'#f0e6c8',borderColor:'rgba(255,200,68,.2)',borderWidth:1,callbacks:{label:ctx=>`₹${ctx.parsed.toLocaleString('en-IN',{minimumFractionDigits:2})}`}}
      }
    }
  });
}

function renderTopProducts(data){
  const el=document.getElementById('topProdList');
  if(!data.top_labels||!data.top_labels.length){
    el.innerHTML='<div style="color:var(--text-dim);font-size:13px;text-align:center;padding:20px;">No data available.</div>'; return;
  }
  const rankClass=['r1','r2','r3','r4','r5'];
  el.innerHTML=data.top_labels.map((name,i)=>`
    <div class="top-prod-item">
      <span class="top-rank ${rankClass[i]||''}">#${i+1}</span>
      <span class="top-prod-name">${esc(name)}</span>
      <span class="top-prod-qty">${data.top_products[i]} pcs</span>
    </div>`).join('');
}

async function loadStockChart(){
  const stockData = <?php
    $sr=$conn->query("SELECT name,quantity FROM products ORDER BY quantity DESC LIMIT 10");
    $snames=[]; $sqtys=[];
    while($r=$sr->fetch_assoc()){$snames[]=substr($r['name'],0,18);$sqtys[]=(int)$r['quantity'];}
    echo json_encode(['labels'=>$snames,'data'=>$sqtys]);
  ?>;
  const ctx2=document.getElementById('stockChart').getContext('2d');
  if(stockChartInst) stockChartInst.destroy();
  const colors=stockData.data.map(v=>v===0?'rgba(255,50,50,.7)':v<10?'rgba(255,143,0,.7)':'rgba(0,200,83,.65)');
  stockChartInst=new Chart(ctx2,{
    type:'bar',
    data:{labels:stockData.labels,datasets:[{label:'Stock (pcs)',data:stockData.data,backgroundColor:colors,borderColor:colors.map(c=>c.replace('.7','.9').replace('.65','.9')),borderWidth:1.5,borderRadius:6}]},
    options:{
      indexAxis:'y',responsive:true,maintainAspectRatio:true,
      plugins:{legend:{display:false},tooltip:{backgroundColor:'rgba(8,0,18,.95)',titleColor:'#ffcc44',bodyColor:'#f0e6c8',borderColor:'rgba(255,200,68,.2)',borderWidth:1}},
      scales:{
        x:{grid:{color:'rgba(255,255,255,.05)'},ticks:{color:'rgba(240,220,160,.6)',font:{family:'Rajdhani',size:11}}},
        y:{grid:{color:'rgba(255,255,255,.03)'},ticks:{color:'rgba(240,220,160,.75)',font:{family:'Rajdhani',size:12}}}
      }
    }
  });
}

// ── BILL POPUP ────────────────────────────────────────────────────────────────
async function openBillPopup(type, refNo) {
  const overlay=document.getElementById('billPopupOverlay');
  const content=document.getElementById('billPopupContent');
  overlay.classList.add('show');
  content.innerHTML='<div class="bill-popup-loading">⏳ Loading…</div>';
  try {
    const r=await fetch(`?bill_detail=1&type=${encodeURIComponent(type)}&ref_no=${encodeURIComponent(refNo)}`);
    const data=await r.json();
    if(!data.ok||!data.meta){content.innerHTML='<div style="color:#ff6b6b;text-align:center;padding:30px;">No records found.</div>';return;}
    renderBillPopup(data,refNo);
  } catch(e){content.innerHTML='<div style="color:#ff6b6b;text-align:center;padding:30px;">Connection error.</div>';}
}
function renderBillPopup(data,refNo){
  const m=data.meta,isR=data.type==='retail';
  let meta=isR
    ?`<div class="bill-popup-meta-item"><span>Bill No</span>${esc(refNo)}</div><div class="bill-popup-meta-item"><span>Customer</span>${esc(m.customer)}</div><div class="bill-popup-meta-item"><span>Phone</span>${esc(m.phone)}</div><div class="bill-popup-meta-item"><span>Date</span>${esc(m.date)}</div>`
    :`<div class="bill-popup-meta-item"><span>Invoice No</span>${esc(refNo)}</div><div class="bill-popup-meta-item"><span>Party</span>${esc(m.party)}</div><div class="bill-popup-meta-item"><span>Phone</span>${esc(m.phone)}</div><div class="bill-popup-meta-item"><span>Address</span>${esc(m.address)}</div><div class="bill-popup-meta-item"><span>Date</span>${esc(m.date)}</div>`;
  let grand=0,rows='';
  data.items.forEach((item,i)=>{
    const sub=parseFloat(item.total);grand+=sub;
    rows+=`<tr><td>${i+1}</td><td style="color:rgba(240,200,100,.9);font-weight:600;">${esc(item.product_name)}</td><td class="barcode">${esc(item.barcode)}</td><td style="text-align:right;">₹${parseFloat(item.unit_price).toFixed(2)}</td><td style="text-align:right;">${item.quantity}</td><td style="text-align:right;color:var(--gold);font-weight:700;">₹${sub.toFixed(2)}</td></tr>`;
  });
  const pdfItems=data.items.map(i=>({name:i.product_name,qty:parseInt(i.quantity),price:parseFloat(i.unit_price),sub:parseFloat(i.total)}));
  const addr=isR?'':(m.address||''),cName=isR?m.customer:m.party,cPhone=m.phone;
  document.getElementById('billPopupContent').innerHTML=`
    <div class="bill-popup-title">${isR?'📋 Retail Bill':'🏭 Wholesale Invoice'} — <span style="color:#00ffcc;font-size:12px;">${esc(refNo)}</span></div>
    <div class="bill-popup-meta">${meta}</div>
    <div class="tbl-wrap" style="margin-bottom:16px;"><table>
      <thead><tr><th>#</th><th>Product</th><th>Barcode</th><th style="text-align:right;">Unit Price</th><th style="text-align:right;">Qty</th><th style="text-align:right;">Amount ₹</th></tr></thead>
      <tbody>${rows}</tbody>
    </table></div>
    <div class="bill-popup-grand"><span>Grand Total</span><span>₹${grand.toFixed(2)}</span></div>
    <div class="bill-popup-actions">
      <button class="btn btn-pdf" style="flex:1;" onclick='popupDownloadPDF(${JSON.stringify(data.type)},${JSON.stringify(refNo)},${JSON.stringify(cName)},${JSON.stringify(cPhone)},"—",${grand},${JSON.stringify(pdfItems)},${JSON.stringify(addr)})'>⬇ Download PDF</button>
      <button class="btn-whatsapp" style="flex:1;" onclick='closeBillPopup();shareViaPDF(${JSON.stringify(data.type)},${JSON.stringify(refNo)},${JSON.stringify(cName)},${JSON.stringify(cPhone)},"—",${grand},${JSON.stringify(pdfItems)},${JSON.stringify(addr)})'>📲 WhatsApp</button>
    </div>`;
}
function closeBillPopup(e){if(!e||e.target===document.getElementById('billPopupOverlay'))document.getElementById('billPopupOverlay').classList.remove('show');}
function esc(s){const d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}

// ── PDF BUILDER ───────────────────────────────────────────────────────────────
function buildPDFBase64(type,billNo,name,phone,payMode,grand,items,address=''){
  const{jsPDF}=window.jspdf;
  const doc=new jsPDF({unit:'mm',format:'a5',orientation:'portrait'});
  const pw=doc.internal.pageSize.getWidth();let y=14;
  doc.setFillColor(10,0,22);doc.rect(0,0,pw,210,'F');

  // ── Header: business name, bill type, tagline, contact ──
  doc.setFillColor(30,5,55);doc.roundedRect(6,6,pw-12,32,4,4,'F');
  doc.setFont('helvetica','bold');doc.setTextColor(255,204,68);doc.setFontSize(15);
  doc.text(BIZ.name,pw/2,15,{align:'center'});
  doc.setFontSize(8);doc.setTextColor(0,229,255);
  doc.text(type==='retail'?'RETAIL BILL':'WHOLESALE INVOICE',pw/2,21,{align:'center'});
  doc.setFont('helvetica','normal');doc.setTextColor(180,180,200);doc.setFontSize(7);
  doc.text(BIZ.tagline,pw/2,26,{align:'center'});
  doc.setTextColor(220,200,140);doc.setFontSize(7);
  doc.text('Contact: '+BIZ.contact+'  |  Ph: '+BIZ.phones,pw/2,31,{align:'center'});
  doc.text('Location: '+BIZ.place,pw/2,35,{align:'center'});

  y=46;
  const infoH=type==='retail'?30:38;
  doc.setFillColor(20,5,35);doc.roundedRect(6,y-4,pw-12,infoH,3,3,'F');
  const c1=10,c2=42;
  const row=(lbl,val,yy,vc=[200,200,220])=>{doc.setFontSize(8);doc.setTextColor(255,204,68);doc.setFont('helvetica','bold');doc.text(lbl,c1,yy);doc.setTextColor(...vc);doc.setFont('helvetica','normal');doc.text(String(val).substring(0,50),c2,yy);};
  row('BILL NO:',billNo,y+2,[0,255,200]);row('DATE:',new Date().toLocaleString('en-IN'),y+9);
  row(type==='retail'?'CUSTOMER:':'PARTY:',name,y+16,[240,230,200]);row('PHONE:',phone,y+23);
  if(type==='wholesale'&&address){row('ADDRESS:',address,y+30);y+=8;}
  row('PAYMENT:',payMode,y+30,[0,229,255]);y+=infoH+8;
  const C_PROD=8,C_QTY=90,C_PRICE=108,C_AMT=pw-8;
  doc.setFillColor(60,10,100);doc.rect(6,y,pw-12,8,'F');
  doc.setTextColor(255,204,68);doc.setFontSize(7.5);doc.setFont('helvetica','bold');
  doc.text('PRODUCT',C_PROD,y+5.5);doc.text('QTY',C_QTY,y+5.5);doc.text('UNIT PRICE',C_PRICE,y+5.5);doc.text('AMOUNT',C_AMT,y+5.5,{align:'right'});
  y+=10;doc.setFont('helvetica','normal');
  let total=0;
  items.forEach((item,idx)=>{
    doc.setFillColor(...(idx%2===0?[20,5,35]:[15,3,28]));doc.rect(6,y-5,pw-12,8,'F');
    doc.setTextColor(240,220,160);doc.setFontSize(8);doc.text(String(item.name).substring(0,30),C_PROD,y);
    doc.setTextColor(0,229,255);doc.text(String(item.qty),C_QTY,y);
    doc.setTextColor(200,200,220);doc.text('Rs.'+Number(item.price).toFixed(2),C_PRICE,y);
    doc.setTextColor(255,204,68);doc.setFont('helvetica','bold');
    const sub=Number(item.sub||(item.price*item.qty));
    doc.text('Rs.'+sub.toFixed(2),C_AMT,y,{align:'right'});doc.setFont('helvetica','normal');
    total+=sub;y+=8;
  });
  doc.setDrawColor(100,50,160);doc.setLineWidth(.5);doc.line(6,y+2,pw-6,y+2);y+=8;
  doc.setFillColor(50,8,90);doc.roundedRect(pw-80,y-4,74,13,3,3,'F');
  doc.setTextColor(200,180,100);doc.setFontSize(8);doc.setFont('helvetica','bold');doc.text('GRAND TOTAL:',pw-78,y+4);
  doc.setTextColor(255,204,68);doc.setFontSize(11);doc.text('Rs.'+total.toFixed(2),pw-8,y+4.5,{align:'right'});
  y+=20;
  if(y<178){
    doc.setFillColor(20,5,35);doc.roundedRect(6,y,pw-12,22,3,3,'F');
    doc.setFont('helvetica','normal');doc.setTextColor(120,100,160);doc.setFontSize(7);
    doc.text('Thank you for your purchase!',pw/2,y+6,{align:'center'});
    doc.text('All fireworks sold subject to local regulations.',pw/2,y+11,{align:'center'});
    doc.setTextColor(220,200,140);
    doc.text(BIZ.name+' | '+BIZ.contact+' | '+BIZ.phones+' | '+BIZ.place,pw/2,y+17,{align:'center'});
  }
  const arr=new Uint8Array(doc.output('arraybuffer'));let bin='';
  const chunk=8192;for(let i=0;i<arr.length;i+=chunk)bin+=String.fromCharCode(...arr.subarray(i,i+chunk));
  return btoa(bin);
}
function triggerDownload(b64,filename){const a=document.createElement('a');a.href='data:application/pdf;base64,'+b64;a.download=filename;document.body.appendChild(a);a.click();document.body.removeChild(a);}
async function popupDownloadPDF(type,refNo,name,phone,payMode,grand,items,address){
  try{const r=await fetch(`?get_pdf=1&pdf_type=${encodeURIComponent(type)}&ref_no=${encodeURIComponent(refNo)}`);const d=await r.json();if(d.ok&&d.pdf){triggerDownload(d.pdf,(type==='retail'?'Bill_':'Invoice_')+refNo+'.pdf');showAlert('✅ PDF from saved copy!','success');return;}}catch(e){}
  const b64=buildPDFBase64(type,refNo,name,phone,payMode,grand,items,address);
  triggerDownload(b64,(type==='retail'?'Bill_':'Invoice_')+refNo+'.pdf');
  showAlert('⚠️ PDF regenerated.','warn');
}
async function generateAndSavePDF(type,billNo,name,phone,payMode,grand,items,address=''){
  const b64=buildPDFBase64(type,billNo,name,phone,payMode,grand,items,address);
  triggerDownload(b64,(type==='retail'?'Bill_':'Invoice_')+billNo+'.pdf');
  const spinner=document.getElementById('pdfSavingOverlay');
  document.getElementById('pdfSavingMsg').textContent='Saving PDF…';
  spinner.classList.add('show');
  try{const fd=new FormData();fd.append('save_pdf_ajax','1');fd.append('pdf_type',type);fd.append('ref_no',String(billNo));fd.append('pdf_b64',b64);const res=await fetch(location.pathname,{method:'POST',body:fd});const data=await res.json();spinner.classList.remove('show');if(data.ok)showAlert('✅ PDF downloaded & saved!','success');else showAlert('⚠️ '+data.msg,'warn');}catch(e){spinner.classList.remove('show');showAlert('⚠️ PDF downloaded but not saved.','warn');}
}
function shareViaPDF(type,billNo,name,phone,payMode,grand,items,address=''){
  const b64=buildPDFBase64(type,billNo,name,phone,payMode,grand,items,address);
  triggerDownload(b64,(type==='retail'?'Bill_':'Invoice_')+billNo+'.pdf');
  (async()=>{try{const fd=new FormData();fd.append('save_pdf_ajax','1');fd.append('pdf_type',type);fd.append('ref_no',String(billNo));fd.append('pdf_b64',b64);await fetch(location.pathname,{method:'POST',body:fd});}catch(e){}})();
  let cp=String(phone).replace(/\D/g,'');if(cp.length===10)cp='91'+cp;
  if(!cp||cp.length<10){showAlert('⚠️ Invalid phone — PDF downloaded.','warn');return;}
  const msg=buildBillText(type,billNo,name,phone,payMode,grand,items,address);
  const overlay=document.getElementById('waSendingOverlay');overlay.classList.add('show');
  setTimeout(()=>{overlay.classList.remove('show');window.open('https://wa.me/'+cp+'?text='+encodeURIComponent(msg),'_blank');showAlert('📲 PDF saved! Attach it in WhatsApp.','success');},900);
}
function buildBillText(type,billNo,name,phone,payMode,grand,items,address=''){
  const now=new Date().toLocaleString('en-IN');const isR=type==='retail';
  let t=`🎆 *AKV TRADERS - WHOLESALE & RETAIL SALES*\n`;
  t+=`👤 *Contact:* ${BIZ.contact}\n📞 *Ph:* ${BIZ.phones}\n📍 *Location:* ${BIZ.place}\n`;
  t+=isR?`🧾 *RETAIL BILL*\n`:`🏭 *WHOLESALE INVOICE*\n`;
  t+=`━━━━━━━━━━━━━━━━━━━━\n📄 *${isR?'Bill No':'Invoice No'}:* ${billNo}\n📅 *Date:* ${now}\n`;
  t+=`${isR?'👤 *Customer:*':'🏢 *Party:*'} ${name}\n📞 *Phone:* ${phone}\n`;
  if(!isR&&address)t+=`📍 *Address:* ${address}\n`;
  t+=`💳 *Payment:* ${payMode}\n━━━━━━━━━━━━━━━━━━━━\n📦 *ITEMS:*\n\n`;
  let total=0;
  items.forEach((item,i)=>{const sub=Number(item.sub||(item.price*item.qty));total+=sub;t+=`${i+1}. ${item.name}\n   ${item.qty} × ₹${Number(item.price).toFixed(2)} = ₹${sub.toFixed(2)}\n`;});
  t+=`━━━━━━━━━━━━━━━━━━━━\n💰 *GRAND TOTAL: ₹${total.toFixed(2)}*\n━━━━━━━━━━━━━━━━━━━━\n✨ Thank you!\n📎 _PDF attached separately_`;
  return t;
}

// ── CUSTOM ALERT ─────────────────────────────────────────────────────────────
function showAlert(msg,type='warn'){
  const ex=document.getElementById('customAlert');if(ex)ex.remove();
  const el=document.createElement('div');el.id='customAlert';
  const styles={error:'background:linear-gradient(135deg,#ff3030,#ff0054);color:#fff',success:'background:linear-gradient(135deg,#00c853,#00e5ff);color:#001a0a',warn:'background:linear-gradient(135deg,#ff8f00,#ffcc00);color:#1a0500'};
  el.style.cssText=`position:fixed;top:24px;left:50%;transform:translateX(-50%);z-index:99999;padding:13px 24px;border-radius:14px;font-family:'Rajdhani',sans-serif;font-weight:700;font-size:15px;letter-spacing:.5px;text-align:center;animation:popupIn .3s ease;max-width:90vw;box-shadow:0 8px 32px rgba(0,0,0,.5);${styles[type]||styles.warn}`;
  el.textContent=msg;document.body.appendChild(el);
  setTimeout(()=>{el.style.opacity='0';el.style.transition='opacity .4s';setTimeout(()=>el.remove(),400);},3500);
}

// ── FLOATING SPARKS ───────────────────────────────────────────────────────────
(function(){
  const c=document.getElementById('sparks');
  const cols=['#ff6b00','#ffcc00','#ff0080','#00e5ff','#c000ff','#00ff88','#ff4488'];
  function mk(){
    const s=document.createElement('div');s.className='spark';
    const z=Math.random()*3+.8;
    s.style.cssText=`left:${Math.random()*100}%;width:${z}px;height:${z}px;background:${cols[Math.floor(Math.random()*cols.length)]};animation-duration:${6+Math.random()*10}s;animation-delay:${Math.random()*5}s;box-shadow:0 0 ${z*5}px currentColor;`;
    c.appendChild(s);setTimeout(()=>s.remove(),18000);
  }
  for(let i=0;i<35;i++)setTimeout(mk,i*130);
  setInterval(mk,400);
})();

// ── FIREWORK DECORATIONS ──────────────────────────────────────────────────────
(function(){
  const positions=[{t:'-30px',l:'-30px'},{t:'-30px',r:'-30px'},{b:'-20px',l:'-20px'},{b:'-20px',r:'-20px'}];
  const cols=['#ff6b00','#ffcc00','#ff0080','#00e5ff','#c000ff'];
  positions.forEach((pos,pi)=>{
    const fw=document.createElement('div');fw.className='firework';
    Object.entries(pos).forEach(([k,v])=>fw.style[k]=v);
    const sz=pi<2?160:120;fw.style.width=sz+'px';fw.style.height=sz+'px';
    const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
    svg.setAttribute('viewBox',`0 0 ${sz} ${sz}`);svg.style.cssText=`width:100%;height:100%;opacity:.5;animation:fwPulse ${4+pi}s ease-in-out infinite;animation-delay:${pi*1.2}s`;
    const n=16,cx=sz/2,cy=sz/2;
    for(let i=0;i<n;i++){
      const angle=i*(360/n),len=sz*.35+Math.random()*sz*.1,rad=angle*Math.PI/180;
      const x2=cx+Math.cos(rad)*len,y2=cy+Math.sin(rad)*len;
      const line=document.createElementNS('http://www.w3.org/2000/svg','line');
      line.setAttribute('x1',cx);line.setAttribute('y1',cy);line.setAttribute('x2',x2.toFixed(1));line.setAttribute('y2',y2.toFixed(1));
      line.setAttribute('stroke',cols[i%cols.length]);line.setAttribute('stroke-width','1.5');line.setAttribute('stroke-linecap','round');line.setAttribute('opacity','0.7');
      svg.appendChild(line);
      const dot=document.createElementNS('http://www.w3.org/2000/svg','circle');
      dot.setAttribute('cx',x2.toFixed(1));dot.setAttribute('cy',y2.toFixed(1));dot.setAttribute('r','2.5');dot.setAttribute('fill',cols[i%cols.length]);dot.setAttribute('opacity','0.9');
      svg.appendChild(dot);
    }
    fw.appendChild(svg);document.body.appendChild(fw);
  });
})();
</script>
</body>
</html>