<?php
ob_start();
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require 'vendor/autoload.php';
require_once 'config.php';
use setasign\Fpdi\Tcpdf\Fpdi;

session_start();

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: home.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $username = sanitize_string($_POST['username']);
    $password = $_POST['password'];

    try {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? AND password = ?');
        $stmt->execute([$username, $password]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['role'] = $user['role'];
            header('Location: invoice.php');
            exit;
        } else {
            $errors[] = 'Invalid username or password.';
        }
    } catch (PDOException $e) {
        $errors[] = 'Login failed: ' . $e->getMessage();
    }
}

if (!isset($_SESSION['user_id'])) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Login - Invoice Management</title>
        <script src="https://cdn.tailwindcss.com"></script>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
        <style>
            body { font-family: 'Inter', sans-serif; }
            .btn-primary { background-color: #2CA01C; }
            .btn-primary:hover { background-color: #248614; }
        </style>
    </head>
    <body class="bg-gray-50 min-h-screen flex items-center justify-center">
        <div class="bg-white p-8 rounded-xl shadow-sm max-w-md w-full">
            <h2 class="text-2xl font-semibold text-gray-900 mb-6 text-center">INVOICE - LOGIN</h2>
            <?php if (!empty($errors)): ?>
                <div class="bg-red-50 border-l-4 border-red-500 text-red-700 p-4 rounded-lg mb-6">
                    <ul class="list-disc pl-5">
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo htmlspecialchars($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <form method="POST" class="space-y-4">
                <div>
                    <label for="username" class="block text-sm font-medium text-gray-700">Username</label>
                    <input type="text" id="username" name="username" required class="mt-1 w-full border border-gray-300 rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition" placeholder="Enter your username">
                </div>
                <div>
                    <label for="password" class="block text-sm font-medium text-gray-700">Password</label>
                    <input type="password" id="password" name="password" required class="mt-1 w-full border border-gray-300 rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition" placeholder="Enter your password">
                </div>
                <button type="submit" name="login" value="1" class="w-full btn-primary text-white font-medium py-2.5 px-4 rounded-md hover:bg-[#248614] focus:ring-2 focus:ring-[#2CA01C] transition">Sign In</button>
            </form>
        </div>
    </body>
    </html>
    <?php
    ob_end_flush();
    exit;
}

function sanitize_string($input) {
    if ($input === null || $input === '') {
        return '';
    }
    $input = filter_var($input, FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH);
    return trim(htmlspecialchars($input, ENT_QUOTES, 'UTF-8'));
}

$errors = [];
$success = false;
$successMessage = '';
$searchErrors = [];
$editMode = false;
$invoiceData = [
    'invoice_no' => '',
    'quotation_no' => '',
    'date' => date('Y-m-d'),
    'client_name' => '',
    'rep' => '',
    'items' => [],
    'subtotal' => '0.00',
    'tax' => '0.00',
    'total' => '0.00',
    'vat_mode' => 'exclusive',
    'status' => 'draft',
    'version' => 1,
];
$invoiceFiles = [];
$searchInvoiceNo = '';
$searchRep = '';
$searchStatus = '';
$searchType = 'invoice_no';
$quotations = [];

$userRole = $_SESSION['role'];
$userId = $_SESSION['user_id'];

// Fetch available quotations
try {
    $query = "SELECT quotation_no, client_name, employee_id FROM quotations WHERE status = 'generated'";
    $params = [];
    if ($userRole !== 'admin') {
        $query .= " AND employee_id = ?";
        $params[] = $userId;
    }
    $query .= " ORDER BY created_at DESC";
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $quotations = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $errors[] = 'Error fetching quotations: ' . $e->getMessage();
}

function generateUniqueInvoiceNo($pdo, $quotationNo = null) {
    if ($quotationNo) {
        // Check if the quotation number exists and is unique for invoices
        // If quotationNo starts with 'Q-', replace with 'F-' for invoice
        $invoiceNo = $quotationNo;
        if (strpos($quotationNo, 'Q-') === 0) {
            $invoiceNo = 'F-' . substr($quotationNo, 2);
        }
        
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE invoice_no = ?');
        $stmt->execute([$invoiceNo]);
        if ($stmt->fetchColumn() == 0) {
            return $invoiceNo;
        } else {
            throw new Exception('Invoice number ' . $invoiceNo . ' already exists.');
        }
    }

    // Fallback to original random generation
    $prefix = 'F-';
    $maxAttempts = 100;
    $attempt = 0;

    try {
        $pdo->beginTransaction();
        while ($attempt < $maxAttempts) {
            $randomNum = str_pad(mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
            $invoiceNo = $prefix . $randomNum;

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE invoice_no = ?');
            $stmt->execute([$invoiceNo]);
            if ($stmt->fetchColumn() == 0) {
                $pdo->commit();
                return $invoiceNo;
            }
            $attempt++;
            usleep(10000);
        }
        $pdo->rollBack();
        throw new Exception('Unable to generate unique invoice number after ' . $maxAttempts . ' attempts.');
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function generateUniqueFileName($outputDir, $clientName, $pdo, $quotationNo = null) {
    $invoiceNo = generateUniqueInvoiceNo($pdo, $quotationNo);
    $safeClientName = preg_replace('/[^A-Za-z0-9\-]/', '_', sanitize_string($clientName));
    $safeClientName = substr($safeClientName, 0, 50);
    $fileName = $invoiceNo . '_' . $safeClientName . '.pdf';
    $filePath = $outputDir . DIRECTORY_SEPARATOR . $fileName;
    if (file_exists($filePath)) {
        throw new Exception('File already exists for invoice number: ' . $invoiceNo);
    }
    return [
        'invoice_no' => $invoiceNo,
        'file_name' => $fileName
    ];
}

function getInvoiceFilesFromDB($pdo, $searchValue = '', $searchType = 'invoice_no') {
    $query = 'SELECT i.invoice_no, i.client_name, i.rep, i.date, i.file_path, i.status 
              FROM invoices i 
              WHERE 1=1';
    $params = [];
    if ($searchType === 'rep' && !empty($searchValue)) {
        $query .= ' AND i.rep LIKE ?';
        $params[] = '%' . sanitize_string($searchValue) . '%';
    } elseif ($searchType === 'invoice_no' && !empty($searchValue)) {
        $query .= ' AND i.invoice_no LIKE ?';
        $params[] = '%' . sanitize_string($searchValue) . '%';
    } elseif ($searchType === 'status' && !empty($searchValue)) {
        $allowedStatuses = ['draft', 'sent', 'paid', 'void'];
        $searchValue = sanitize_string($searchValue);
        if (in_array($searchValue, $allowedStatuses)) {
            $query .= ' AND i.status = ?';
            $params[] = $searchValue;
        } else {
            return ['error' => 'Invalid status value.'];
        }
    }
    $query .= ' ORDER BY i.date DESC';
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $results = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $results[] = [
            'file' => basename($row['file_path']),
            'url' => str_replace(dirname(__FILE__) . DIRECTORY_SEPARATOR, '', $row['file_path']),
            'absolute_path' => realpath($row['file_path']),
            'invoice_no' => $row['invoice_no'],
            'client_name' => $row['client_name'],
            'rep' => $row['rep'],
            'date' => $row['date'],
            'status' => $row['status']
        ];
    }
    return empty($results) ? ['error' => 'No invoices found.'] : ['results' => $results];
}

function loadInvoiceData($invoiceNo, $pdo) {
    $safeInvoiceNo = sanitize_string($invoiceNo);
    $safeInvoiceNo = preg_replace('/[^A-Za-z0-9\-]/', '', $safeInvoiceNo);
    try {
        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE invoice_no = ?');
        $stmt->execute([$safeInvoiceNo]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$invoice) {
            return ['error' => 'Invoice not found: ' . htmlspecialchars($safeInvoiceNo, ENT_QUOTES, 'UTF-8')];
        }
        
        $stmt = $pdo->prepare('SELECT * FROM invoice_items WHERE invoice_no = ?');
        $stmt->execute([$safeInvoiceNo]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $formattedItems = array_map(function($item) {
            return [
                'item' => $item['item'],
                'description_select' => $item['description_select'],
                'description_custom' => $item['description_custom'],
                'description' => $item['description'],
                'quantity' => number_format($item['quantity'], 2),
                'rate' => number_format($item['rate'], 2),
                'amount' => number_format($item['amount'], 2),
                'vat' => number_format($item['vat'], 2),
                'vat_amount' => number_format($item['vat_amount'], 2),
                'display_rate' => number_format($item['display_rate'], 2)
            ];
        }, $items);
        
        // Derive original quotation_no from invoice_no if it starts with F-
        $quotationNo = $invoice['invoice_no'];
        if (strpos($quotationNo, 'F-') === 0) {
            $quotationNo = 'Q-' . substr($quotationNo, 2);
        }
        
        return [
            'invoice_no' => $invoice['invoice_no'],
            'quotation_no' => $quotationNo,
            'client_name' => $invoice['client_name'],
            'rep' => $invoice['rep'],
            'date' => $invoice['date'],
            'vat_mode' => $invoice['vat_mode'],
            'subtotal' => number_format($invoice['subtotal'], 2),
            'tax' => number_format($invoice['tax'], 2),
            'total' => number_format($invoice['total'], 2),
            'items' => $formattedItems,
            'file_path' => $invoice['file_path'],
            'status' => $invoice['status'],
            'version' => $invoice['version']
        ];
    } catch (PDOException $e) {
        return ['error' => 'Failed to load invoice data: ' . $e->getMessage()];
    }
}

function logInvoiceAction($pdo, $invoiceNo, $action, $userId, $details) {
    $stmt = $pdo->prepare('INSERT INTO invoice_audit (invoice_no, action, user_id, details) VALUES (?, ?, ?, ?)');
    $stmt->execute([$invoiceNo, $action, $userId, json_encode($details)]);
}

function logError($pdo, $message, $context = []) {
    $stmt = $pdo->prepare('INSERT INTO error_logs (message, user_id, context) VALUES (?, ?, ?)');
    $stmt->execute([$message, $_SESSION['user_id'] ?? 'anonymous', json_encode($context)]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['success']) && $_GET['success'] == 1) {
        $success = true;
        $successMessage = 'Invoice created successfully!';
    } elseif (isset($_GET['success']) && $_GET['success'] == 2) {
        $success = true;
        $successMessage = 'Invoice updated successfully!';
    }
    if (isset($_GET['error'])) {
        $errors[] = urldecode($_GET['error']);
    }
    if (isset($_GET['search_type'])) {
        $searchType = sanitize_string($_GET['search_type']);
    }
    if (isset($_GET['search'])) {
        if ($searchType === 'rep') {
            $searchRep = sanitize_string($_GET['search']);
        } elseif ($searchType === 'status') {
            $searchStatus = sanitize_string($_GET['search']);
        } else {
            $searchInvoiceNo = sanitize_string($_GET['search']);
            $searchInvoiceNo = preg_replace('/[^A-Za-z0-9\-]/', '', $searchInvoiceNo);
        }
    }
    if (isset($_GET['edit_invoice'])) {
        if (!in_array($userRole, ['admin', 'editor'])) {
            $errors[] = 'Unauthorized to edit invoices.';
        } else {
            $editInvoiceNo = sanitize_string($_GET['edit_invoice']);
            $editInvoiceNo = preg_replace('/[^A-Za-z0-9\-]/', '', $editInvoiceNo);
            $loadedData = loadInvoiceData($editInvoiceNo, $pdo);
            if (isset($loadedData['error'])) {
                $errors[] = $loadedData['error'];
            } else {
                $editMode = true;
                $invoiceData = array_merge($invoiceData, $loadedData);
                if (empty($invoiceData['items'])) {
                    $invoiceData['items'][] = [
                        'item' => '.',
                        'description_select' => 'INSTALLATION OF VEHICLE TRACKING SYSTEM FOR',
                        'description_custom' => '',
                        'description' => 'INSTALLATION OF VEHICLE TRACKING SYSTEM FOR',
                        'quantity' => '1.00',
                        'rate' => '0.00',
                        'amount' => '0.00',
                        'vat' => '0.00',
                        'vat_amount' => '0.00',
                        'display_rate' => '0.00'
                    ];
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['search_type'])) {
    $searchType = sanitize_string($_POST['search_type']);
    $searchValue = sanitize_string($_POST['search_value']);
    if ($searchType === 'invoice_no') {
        $searchValue = preg_replace('/[^A-Za-z0-9\-]/', '', $searchValue);
    }
    
    if ($searchType === 'rep') {
        $searchRep = $searchValue;
        $invoiceFilesData = getInvoiceFilesFromDB($pdo, $searchRep, 'rep');
    } elseif ($searchType === 'status') {
        $searchStatus = $searchValue;
        $invoiceFilesData = getInvoiceFilesFromDB($pdo, $searchStatus, 'status');
    } else {
        $searchInvoiceNo = $searchValue;
        $invoiceFilesData = getInvoiceFilesFromDB($pdo, $searchInvoiceNo, 'invoice_no');
    }
    
    if (isset($invoiceFilesData['error'])) {
        header('Location: invoice.php?error=' . urlencode($invoiceFilesData['error']) . '&search_type=' . urlencode($searchType) . '&search=' . urlencode($searchValue));
        exit;
    } else {
        $invoiceFiles = $invoiceFilesData['results'];
        header('Location: invoice.php?search_type=' . urlencode($searchType) . '&search=' . urlencode($searchValue));
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['search_type'])) {
    if (!in_array($userRole, ['admin', 'editor'])) {
        header('Location: invoice.php?error=' . urlencode('Unauthorized access.'));
        exit;
    }

    $editMode = isset($_POST['edit_invoice_no']) && !empty($_POST['edit_invoice_no']);
    $invoiceData['invoice_no'] = $editMode ? sanitize_string($_POST['edit_invoice_no']) : '';
    $invoiceData['quotation_no'] = sanitize_string($_POST['quotation_no'] ?? '');
    $invoiceData['client_name'] = sanitize_string($_POST['client_name'] ?? '');
    $invoiceData['rep'] = sanitize_string($_POST['rep'] ?? '');
    $invoiceData['date'] = sanitize_string($_POST['date'] ?? date('Y-m-d'));
    $invoiceData['vat_mode'] = sanitize_string($_POST['vat_mode'] ?? 'exclusive');
    $invoiceData['status'] = sanitize_string($_POST['status'] ?? 'draft');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $invoiceData['date']) || !strtotime($invoiceData['date'])) {
        header('Location: invoice.php?error=' . urlencode('Invalid date format. Use YYYY-MM-DD.'));
        exit;
    }

    $safeRepName = preg_replace('/[^A-Za-z0-9\-]/', '_', $invoiceData['rep']);
    $outputDir = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'invoices' . DIRECTORY_SEPARATOR . $safeRepName;
    if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true)) {
        header('Location: invoice.php?error=' . urlencode('Failed to create directory: ' . $outputDir));
        exit;
    }
    
    if (!$editMode) {
        try {
            $fileInfo = generateUniqueFileName($outputDir, $invoiceData['client_name'], $pdo, $invoiceData['quotation_no']);
            $invoiceData['invoice_no'] = $fileInfo['invoice_no'];
            $outputFileName = $fileInfo['file_name'];
        } catch (Exception $e) {
            header('Location: invoice.php?error=' . urlencode($e->getMessage()));
            exit;
        }
    } else {
        $loadedData = loadInvoiceData($invoiceData['invoice_no'], $pdo);
        if (isset($loadedData['error'])) {
            header('Location: invoice.php?error=' . urlencode($loadedData['error']));
            exit;
        }
        $outputFileName = basename($loadedData['file_path']);
        $outputDir = dirname($loadedData['file_path']);
        $invoiceData['version'] = $loadedData['version'];
    }
    
    $items = $_POST['item'] ?? [];
    $description_selects = $_POST['description_select'] ?? [];
    $description_customs = $_POST['description_custom'] ?? [];
    $quantities = $_POST['quantity'] ?? [];
    $rates = $_POST['rate'] ?? [];
    $amounts = $_POST['amount'] ?? [];
    $vats = $_POST['vat'] ?? [];
    
    if (count($items) !== count($description_selects) || count($description_selects) !== count($quantities) || 
        count($quantities) !== count($rates) || count($rates) !== count($amounts) || count($amounts) !== count($vats)) {
        header('Location: invoice.php?error=' . urlencode('Invalid item data submitted.'));
        exit;
    }
    
    $maxRows = 6;
    if (count($items) > $maxRows) {
        header('Location: invoice.php?error=' . urlencode('Too many items. The quotation template supports up to ' . $maxRows . ' rows.'));
        exit;
    }
    
    for ($i = 0; $i < count($items); $i++) {
        $item = sanitize_string($items[$i]);
        $predefined = sanitize_string($description_selects[$i]);
        $custom = sanitize_string($description_customs[$i] ?? '');
        $description = $predefined;
        if (!empty($custom)) {
            $description .= ' - ' . $custom;
        }
        $vat = !empty($vats[$i]) && is_numeric($vats[$i]) ? bcadd($vats[$i], '0', 2) : '0.00';
        $quantity = !empty($quantities[$i]) && is_numeric($quantities[$i]) ? bcadd($quantities[$i], '0', 2) : '0.00';
        $rate = !empty($rates[$i]) && is_numeric($rates[$i]) ? bcadd($rates[$i], '0', 2) : '0.00';
        $amount = !empty($amounts[$i]) && is_numeric($amounts[$i]) ? bcadd($amounts[$i], '0', 2) : '0.00';
        
        if (!is_numeric($quantity) || $quantity <= 0) {
            header('Location: invoice.php?error=' . urlencode('Quantity must be a positive number at row ' . ($i + 1) . '.'));
            exit;
        }
        if (!is_numeric($rate) || $rate <= 0) {
            header('Location: invoice.php?error=' . urlencode('Rate must be a positive number at row ' . ($i + 1) . '.'));
            exit;
        }
        
        if ($invoiceData['vat_mode'] === 'inclusive') {
            $vat_divisor = bcadd('1', bcdiv($vat, '100', 8), 8);
            $rate_exclusive = bcdiv($rate, $vat_divisor, 2);
            $amount_exclusive = bcmul($quantity, $rate_exclusive, 2);
            $vat_amount = bcmul($amount_exclusive, bcdiv($vat, '100', 8), 2);
        } else {
            $amount_exclusive = bcmul($quantity, $rate, 2);
            $vat_amount = bcmul($amount_exclusive, bcdiv($vat, '100', 8), 2);
        }
        
        $expected_amount = $invoiceData['vat_mode'] === 'inclusive' ? bcmul($quantity, $rate, 2) : $amount_exclusive;
        if (bccomp($amount, $expected_amount, 2) !== 0) {
            header('Location: invoice.php?error=' . urlencode('Amount mismatch at row ' . ($i + 1) . '.'));
            exit;
        }
        
        $invoiceData['items'][] = [
            'item' => $item,
            'description' => $description,
            'quantity' => $quantity,
            'rate' => $rate_exclusive ?? $rate,
            'amount' => $amount_exclusive,
            'vat' => $vat,
            'vat_amount' => $vat_amount,
            'description_select' => $predefined,
            'description_custom' => $custom,
            'display_rate' => $rate,
        ];
        $invoiceData['subtotal'] = bcadd($invoiceData['subtotal'], $amount_exclusive, 2);
        $invoiceData['tax'] = bcadd($invoiceData['tax'], $vat_amount, 2);
    }
    
    $invoiceData['total'] = bcadd($invoiceData['subtotal'], $invoiceData['tax'], 2);
    
    if (empty($invoiceData['client_name'])) {
        header('Location: invoice.php?error=' . urlencode('Client name is required.'));
        exit;
    }
    if (empty($invoiceData['rep'])) {
        header('Location: invoice.php?error=' . urlencode('Representative name is required.'));
        exit;
    }
    if (empty($invoiceData['items'])) {
        header('Location: invoice.php?error=' . urlencode('At least one complete item is required.'));
        exit;
    }
    
    try {
        $sourceFile = realpath(dirname(__FILE__) . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . 'quot.pdf');
        if (!file_exists($sourceFile)) {
            header('Location: invoice.php?error=' . urlencode('Template file not found: ' . $sourceFile));
            exit;
        }
        
        $outputFile = $outputDir . DIRECTORY_SEPARATOR . $outputFileName;
        
        if (!is_writable($outputDir)) {
            header('Location: invoice.php?error=' . urlencode('Output directory is not writable: ' . $outputDir));
            exit;
        }
        
        $pdo->beginTransaction();
        
        if ($editMode) {
            $stmt = $pdo->prepare('SELECT version FROM invoices WHERE invoice_no = ?');
            $stmt->execute([$invoiceData['invoice_no']]);
            $currentVersion = $stmt->fetchColumn();
            if ($currentVersion !== $invoiceData['version']) {
                $pdo->rollBack();
                header('Location: invoice.php?error=' . urlencode('Invoice has been modified by another user. Please reload and try again.'));
                exit;
            }
        } else {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE invoice_no = ?');
            $stmt->execute([$invoiceData['invoice_no']]);
            if ($stmt->fetchColumn() > 0) {
                $pdo->rollBack();
                header('Location: invoice.php?error=' . urlencode('Invoice number ' . $invoiceData['invoice_no'] . ' already exists.'));
                exit;
            }
        }

        $stmt = $pdo->prepare('
            INSERT INTO invoices (invoice_no, client_name, rep, date, vat_mode, subtotal, tax, total, file_path, status, version)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                client_name = VALUES(client_name),
                rep = VALUES(rep),
                date = VALUES(date),
                vat_mode = VALUES(vat_mode),
                subtotal = VALUES(subtotal),
                tax = VALUES(tax),
                total = VALUES(total),
                file_path = VALUES(file_path),
                status = VALUES(status),
                version = version + 1
        ');
        $stmt->execute([
            $invoiceData['invoice_no'],
            $invoiceData['client_name'],
            $invoiceData['rep'],
            $invoiceData['date'],
            $invoiceData['vat_mode'],
            $invoiceData['subtotal'],
            $invoiceData['tax'],
            $invoiceData['total'],
            $outputFile,
            $invoiceData['status'],
            $editMode ? $invoiceData['version'] + 1 : 1
        ]);
        
        if ($editMode) {
            $stmt = $pdo->prepare('DELETE FROM invoice_items WHERE invoice_no = ?');
            $stmt->execute([$invoiceData['invoice_no']]);
        }
        
        $stmt = $pdo->prepare('
            INSERT INTO invoice_items (
                invoice_no, item, description, quantity, rate, amount, vat, vat_amount,
                description_select, description_custom, display_rate
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        foreach ($invoiceData['items'] as $item) {
            $stmt->execute([
                $invoiceData['invoice_no'],
                $item['item'],
                $item['description'],
                $item['quantity'],
                $item['rate'],
                $item['amount'],
                $item['vat'],
                $item['vat_amount'],
                $item['description_select'],
                $item['description_custom'],
                $item['display_rate']
            ]);
        }

        logInvoiceAction($pdo, $invoiceData['invoice_no'], $editMode ? 'UPDATE' : 'CREATE', $userId, [
            'client_name' => $invoiceData['client_name'],
            'rep' => $invoiceData['rep'],
            'date' => $invoiceData['date'],
            'items_count' => count($invoiceData['items']),
            'status' => $invoiceData['status'],
            'quotation_no' => $invoiceData['quotation_no']
        ]);
        
        $pdo->commit();
        
        $pdf = new Fpdi();
        $pageCount = $pdf->setSourceFile($sourceFile);
        if ($pageCount === 0) {
            header('Location: invoice.php?error=' . urlencode('Invalid or empty PDF template.'));
            exit;
        }
        
        $templateId = $pdf->importPage(1);
        $size = $pdf->getTemplateSize($templateId);
        
        $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
        $pdf->useTemplate($templateId);
        $pdf->SetFont('times', '', 9.12);
        
        $pdf->SetXY(180, 82);
        $pdf->Write(0, $invoiceData['invoice_no']);
        
        $pdf->SetXY(180, 76);
        $pdf->Write(0, $invoiceData['date']);
        
        $clientName = $invoiceData['client_name'];
        $x = 20;
        $y = 90;
        $lineHeight = 10;
        $clientWidth = 100;
        if (strlen($clientName) > 38) {
            $wrappedLines = explode("\n", wordwrap($clientName, 38, "\n", true));
            foreach ($wrappedLines as $index => $line) {
                $pdf->SetXY($x, $y + ($index * $lineHeight));
                $pdf->MultiCell($clientWidth, $lineHeight, $line, 0, 'L');
            }
        } else {
            $pdf->SetXY($x, $y);
            $pdf->MultiCell($clientWidth, $lineHeight, $clientName, 0, 'L');
        }
        
        $pdf->SetXY(175, 96);
        $pdf->Write(0, $invoiceData['rep']);
        
        $tableX = 25;
        $tableY = 130;
        $rowHeight = 12;
        $colWidths = [
            'item' => 20,
            'description' => 60,
            'quantity' => 25,
            'rate' => 23,
            'amount' => 25,
            'vat' => 26,
        ];
        
        $y = $tableY;
        foreach ($invoiceData['items'] as $item) {
            $pdf->SetXY($tableX, $y);
            $pdf->MultiCell($colWidths['item'], $rowHeight, $item['item'], 0, 'L');
            
            $pdf->SetXY($tableX + $colWidths['item'], $y);
            $pdf->MultiCell($colWidths['description'], $rowHeight, $item['description'], 0, 'L');
            
            $pdf->SetXY($tableX + $colWidths['item'] + $colWidths['description'], $y);
            $pdf->MultiCell($colWidths['quantity'], $rowHeight, number_format($item['quantity'], 2), 0, 'L');
            
            $pdf->SetXY($tableX + $colWidths['item'] + $colWidths['description'] + $colWidths['quantity'], $y);
            $pdf->MultiCell($colWidths['rate'], $rowHeight, number_format($item['display_rate'], 2), 0, 'L');
            
            $pdf->SetXY($tableX + $colWidths['item'] + $colWidths['description'] + $colWidths['quantity'] + $colWidths['rate'], $y);
            $pdf->MultiCell($colWidths['amount'], $rowHeight, number_format($item['amount'], 2), 0, 'L');
            
            $pdf->SetXY($tableX + $colWidths['item'] + $colWidths['description'] + $colWidths['quantity'] + $colWidths['rate'] + $colWidths['amount'], $y);
            $pdf->MultiCell($colWidths['vat'], $rowHeight, number_format($item['vat'], 2), 0, 'L');
            
            $y += $rowHeight;
        }
        
        $totalsX = 132;
        $totalsY = $tableY + 88;
        $labelWidth = 40;
        $valueWidth = 30;
        
        $pdf->SetFont('times', '', 9.12);
        $pdf->SetXY($totalsX, $totalsY);
        $pdf->Cell($labelWidth, 8, '', 0, 0, 'R');
        $pdf->Cell($valueWidth, 8, 'KES ' . number_format(round($invoiceData['subtotal'], 0), 2), 0, 0, 'L');
        
        $pdf->SetXY($totalsX, $totalsY + 11);
        $pdf->Cell($labelWidth, 8, '', 0, 0, 'R');
        $pdf->Cell($valueWidth, 8, 'KES ' . number_format($invoiceData['tax'], 2), 0, 0, 'L');
        
        $pdf->SetXY($totalsX, $totalsY + 23);
        $pdf->Cell($labelWidth, 8, '', 0, 0, 'R');
        $pdf->Cell($valueWidth, 8, 'KES ' . number_format(round($invoiceData['total'], 0), 2), 0, 0, 'L');
        
        $pdf->Output($outputFile, 'F');
        $success = true;
        $successMessage = $editMode ? 'Invoice updated successfully: ' . basename($outputFile) : 'Invoice created successfully: ' . basename($outputFile);
        
        $invoiceFilesData = getInvoiceFilesFromDB($pdo, $searchType === 'rep' ? $searchRep : ($searchType === 'status' ? $searchStatus : $searchInvoiceNo), $searchType);
        if (isset($invoiceFilesData['error'])) {
            $searchErrors[] = $invoiceFilesData['error'];
        } else {
            $invoiceFiles = $invoiceFilesData['results'];
        }
        
        header('Location: invoice.php?success=' . ($editMode ? '2' : '1'));
        exit;
    } catch (Exception $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        logError($pdo, 'PDF generation failed: ' . $e->getMessage(), ['invoice_no' => $invoiceData['invoice_no'], 'quotation_no' => $invoiceData['quotation_no']]);
        header('Location: invoice.php?error=' . urlencode('PDF generation failed: ' . $e->getMessage()));
        exit;
    }
}

$invoiceFilesData = getInvoiceFilesFromDB($pdo, $searchType === 'rep' ? $searchRep : ($searchType === 'status' ? $searchStatus : $searchInvoiceNo), $searchType);
if (isset($invoiceFilesData['error'])) {
    $searchErrors[] = $invoiceFilesData['error'];
} else {
    $invoiceFiles = $invoiceFilesData['results'];
}

ob_end_flush();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice Management</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background-color: #f5f6f5;
            margin: 0;
        }
        .btn-primary {
            background-color: #2CA01C;
            color: white;
        }
        .btn-primary:hover {
            background-color: #248614;
        }
        .btn-secondary {
            background-color: #6b7280;
            color: white;
        }
        .btn-secondary:hover {
            background-color: #4b5563;
        }
        .btn-danger {
            background-color: #dc2626;
            color: white;
        }
        .btn-danger:hover {
            background-color: #b91c1c;
        }
        .btn-view {
            background-color: #2563eb;
            color: white;
        }
        .btn-view:hover {
            background-color: #1d4ed8;
        }
        .btn-download {
            background-color: #10b981;
            color: white;
        }
        .btn-download:hover {
            background-color: #059669;
        }
        .btn-edit {
            background-color: #f59e0b;
            color: white;
        }
        .btn-edit:hover {
            background-color: #d97706;
        }
        .card {
            background-color: white;
            border-radius: 0.75rem;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }
        .truncate {
            max-width: 200px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .truncate:hover::after {
            content: attr(data-fulltext);
            position: absolute;
            background: #1f2937;
            color: white;
            padding: 0.5rem;
            border-radius: 0.25rem;
            z-index: 10;
            max-width: 300px;
            white-space: normal;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }
        .pdf-viewer {
            display: none;
            transition: all 0.3s ease;
        }
        .pdf-viewer.active {
            display: block;
        }
        .item-row {
            min-width: 0;
        }
        .message-dismissible {
            transition: opacity 0.3s ease;
        }
        .container {
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
            padding: 1.5rem;
            padding-top: 5rem;
        }
        @media (min-width: 640px) {
            .container {
                padding: 2rem;
                padding-top: 5rem;
            }
        }
        .navbar {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 1000;
            background-color: white;
            border-bottom: 1px solid #e5e7eb;
            padding: 1rem 1.5rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }
        .input-field {
            transition: all 0.2s ease;
            border: 1px solid #d1d5db;
        }
        .input-field:focus {
            border-color: #2CA01C;
            outline: none;
            box-shadow: 0 0 0 2px rgba(44, 160, 28, 0.2);
        }
    </style>
</head>
<body>
    <div class="navbar bg-white py-4 px-6 flex justify-between items-center">
        <h1 class="text-xl font-semibold text-gray-900">Invoice Management</h1>
        <div class="flex items-center gap-4">
            <span class="text-sm text-gray-600">Welcome, <?php echo htmlspecialchars($_SESSION['user_id']); ?> (<?php echo htmlspecialchars($userRole); ?>)</span>
            <a href="?logout=1" class="text-[#2CA01C] hover:underline text-sm font-medium">Sign Out</a>
        </div>
    </div>
    <div class="container">
        <?php if (in_array($userRole, ['admin', 'editor'])): ?>
        <div class="card p-6 md:p-8 mb-8">
            <h2 class="text-2xl font-semibold text-gray-900 mb-6"><?php echo $editMode ? 'Edit Invoice' : 'Create New Invoice'; ?></h2>

            <form method="POST" class="mb-8">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 max-w-3xl mx-auto">
                    <div>
                        <label for="search_type" class="block text-sm font-medium text-gray-700 mb-1">Search By</label>
                        <select id="search_type" name="search_type" class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                            <option value="invoice_no" <?php echo $searchType === 'invoice_no' ? 'selected' : ''; ?>>Invoice Number</option>
                            <option value="rep" <?php echo $searchType === 'rep' ? 'selected' : ''; ?>>Representative</option>
                            <option value="status" <?php echo $searchType === 'status' ? 'selected' : ''; ?>>Status</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label for="search_value" class="block text-sm font-medium text-gray-700 mb-1">Search Value</label>
                        <div id="search_input_container">
                            <?php if ($searchType === 'status'): ?>
                                <select id="search_value" name="search_value" class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                                    <option value="" <?php echo empty($searchStatus) ? 'selected' : ''; ?>>Select status</option>
                                    <option value="draft" <?php echo $searchStatus === 'draft' ? 'selected' : ''; ?>>Draft</option>
                                    <option value="sent" <?php echo $searchStatus === 'sent' ? 'selected' : ''; ?>>Sent</option>
                                    <option value="paid" <?php echo $searchStatus === 'paid' ? 'selected' : ''; ?>>Paid</option>
                                    <option value="void" <?php echo $searchStatus === 'void' ? 'selected' : ''; ?>>Void</option>
                                </select>
                            <?php else: ?>
                                <input type="text" id="search_value" name="search_value" placeholder="<?php echo $searchType === 'rep' ? 'Enter representative name' : 'Enter invoice number (e.g., F-1234)'; ?>" value="<?php echo htmlspecialchars($searchType === 'rep' ? $searchRep : $searchInvoiceNo); ?>" class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="flex gap-2 sm:col-span-3 justify-end">
                        <button type="submit" class="btn-primary font-medium py-2 px-4 rounded-md focus:ring-2 focus:ring-[#2CA01C] transition">Search</button>
                        <button type="button" onclick="clearSearch()" class="btn-secondary font-medium py-2 px-4 rounded-md focus:ring-2 focus:ring-gray-400 transition">Clear</button>
                    </div>
                </div>
            </form>

            <?php if ($success): ?>
                <div id="success-message" class="bg-green-50 border-l-4 border-green-500 text-green-700 p-4 rounded-lg max-w-3xl mx-auto mb-6 flex justify-between items-center message-dismissible">
                    <span><?php echo htmlspecialchars($successMessage); ?></span>
                    <button onclick="dismissMessage(this.parentElement)" class="text-green-700 hover:text-green-900 focus:outline-none">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>
            <?php endif; ?>
            
            <?php if (!empty($errors) || !empty($searchErrors)): ?>
                <div id="error-message" class="bg-red-50 border-l-4 border-red-500 text-red-700 p-4 rounded-lg max-w-3xl mx-auto mb-6 message-dismissible">
                    <ul class="list-disc pl-5">
                        <?php foreach (array_merge($errors, $searchErrors) as $index => $error): ?>
                            <li id="error-<?php echo $index; ?>" class="flex justify-between items-center">
                                <span><?php echo htmlspecialchars($error); ?></span>
                                <button onclick="dismissMessage(this.parentElement);if(!document.querySelector('#error-message li'))dismissMessage(document.getElementById('error-message'))" class="text-red-700 hover:text-red-900 focus:outline-none">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                    </svg>
                                </button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            
            <form method="POST" class="space-y-6 max-w-4xl mx-auto" onsubmit="return validateForm()">
                <?php if ($editMode): ?>
                    <input type="hidden" name="edit_invoice_no" value="<?php echo htmlspecialchars($invoiceData['invoice_no']); ?>">
                    <input type="hidden" name="version" value="<?php echo htmlspecialchars($invoiceData['version']); ?>">
                <?php endif; ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="quotation_no" class="block text-sm font-medium text-gray-700">Quotation Number</label>
                        <select id="quotation_no" name="quotation_no" class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition" onchange="updateClientName(this)">
                            <option value="">Generate new invoice number</option>
                            <?php foreach ($quotations as $quotation): ?>
                                <option value="<?php echo htmlspecialchars($quotation['quotation_no']); ?>" data-client="<?php echo htmlspecialchars($quotation['client_name']); ?>" <?php echo $invoiceData['quotation_no'] === $quotation['quotation_no'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($quotation['quotation_no']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="mt-1 text-xs text-gray-500">Selecting a quotation will convert Q-XXXX to F-XXXX for the invoice number</p>
                    </div>
                    <div>
                        <label for="vat_mode" class="block text-sm font-medium text-gray-700">VAT Calculation Mode</label>
                        <select id="vat_mode" name="vat_mode" class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                            <option value="exclusive" <?php echo $invoiceData['vat_mode'] === 'exclusive' ? 'selected' : ''; ?>>VAT Exclusive</option>
                            <option value="inclusive" <?php echo $invoiceData['vat_mode'] === 'inclusive' ? 'selected' : ''; ?>>VAT Inclusive</option>
                        </select>
                    </div>
                    <div>
                        <label for="date" class="block text-sm font-medium text-gray-700">Invoice Date</label>
                        <input type="date" id="date" name="date" value="<?php echo htmlspecialchars($invoiceData['date']); ?>" required class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                    </div>
                    <div>
                        <label for="client_name" class="block text-sm font-medium text-gray-700">Client Name</label>
                        <input type="text" id="client_name" name="client_name" value="<?php echo htmlspecialchars($invoiceData['client_name']); ?>" required class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition" placeholder="Enter client name">
                    </div>
                    <div>
                        <label for="rep" class="block text-sm font-medium text-gray-700">Representative</label>
                        <input type="text" id="rep" name="rep" value="<?php echo htmlspecialchars($invoiceData['rep']); ?>" required class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition" placeholder="Enter representative name">
                    </div>
                    <div>
                        <label for="status" class="block text-sm font-medium text-gray-700">Invoice Status</label>
                        <select id="status" name="status" class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                            <option value="draft" <?php echo $invoiceData['status'] === 'draft' ? 'selected' : ''; ?>>Draft</option>
                            <option value="sent" <?php echo $invoiceData['status'] === 'sent' ? 'selected' : ''; ?>>Sent</option>
                            <option value="paid" <?php echo $invoiceData['status'] === 'paid' ? 'selected' : ''; ?>>Paid</option>
                            <option value="void" <?php echo $invoiceData['status'] === 'void' ? 'selected' : ''; ?>>Void</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Invoice Number</label>
                        <p class="mt-1 text-sm text-gray-500"><?php echo htmlspecialchars($invoiceData['invoice_no'] ?: 'Will be autogenerated or set to quotation number (Q- to F-)'); ?></p>
                    </div>
                </div>
                
                <div>
                    <div class="flex justify-between items-center mb-4">
                        <h3 class="text-lg font-medium text-gray-900">Items</h3>
                        <span id="item-count" class="text-sm text-gray-500">Items: <?php echo count($invoiceData['items']); ?>/6</span>
                    </div>
                    <div id="items" class="space-y-4">
                        <?php foreach ($invoiceData['items'] as $index => $item): ?>
                            <div class="item-row grid grid-cols-1 sm:grid-cols-[2rem,1fr,1fr,0.5fr,0.5fr,0.5fr,0.5fr,auto] gap-2">
                                <input type="text" name="item[]" value="<?php echo htmlspecialchars($item['item']); ?>" readonly required class="input-field w-full bg-gray-100 text-sm p-2 rounded-md cursor-not-allowed">
                                <select name="description_select[]" required class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                                    <option value="INSTALLATION OF VEHICLE TRACKING SYSTEM FOR" <?php echo $item['description_select'] === 'INSTALLATION OF VEHICLE TRACKING SYSTEM FOR' ? 'selected' : ''; ?>>INSTALLATION OF VEHICLE TRACKING SYSTEM FOR</option>
                                </select>
                                <input type="text" name="description_custom[]" value="<?php echo htmlspecialchars($item['description_custom']); ?>" placeholder="Additional description" class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                                <input type="number" name="quantity[]" value="<?php echo htmlspecialchars($item['quantity']); ?>" placeholder="Qty" min="1" step="0.01" required class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                                <input type="number" name="rate[]" value="<?php echo htmlspecialchars($item['display_rate']); ?>" placeholder="Rate" step="0.01" required class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                                <input type="number" name="amount[]" value="<?php echo htmlspecialchars($item['amount']); ?>" placeholder="Amount" step="0.01" required class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                                <input type="number" name="vat[]" value="<?php echo htmlspecialchars($item['vat']); ?>" placeholder="VAT (%)" step="0.01" class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                                <button type="button" onclick="removeItemRow(this)" class="btn-danger font-medium py-2 px-2 rounded-md hover:bg-[#b91c1c] focus:ring-2 focus:ring-red-500 transition text-sm">Remove</button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="flex justify-end gap-4">
                    <button type="button" id="add-item-btn" onclick="addItemRow()" class="btn-primary font-medium py-2 px-4 rounded-md hover:bg-[#248614] focus:ring-2 focus:ring-[#2CA01C] transition disabled:bg-gray-400 disabled:cursor-not-allowed">Add Item</button>
                    <button type="submit" class="btn-primary font-medium py-2 px-4 rounded-md hover:bg-[#248614] focus:ring-2 focus:ring-[#2CA01C] transition"><?php echo $editMode ? 'Update Invoice' : 'Create Invoice'; ?></button>
                    <?php if ($editMode): ?>
                        <button type="button" onclick="window.location.href='invoice.php'" class="btn-secondary font-medium py-2 px-4 rounded-md hover:bg-[#4b5563] focus:ring-2 focus:ring-gray-500 transition">Cancel</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
        <?php else: ?>
        <div class="card p-6 md:p-8 mb-8">
            <p class="text-center text-gray-700">You do not have permission to create or edit invoices.</p>
        </div>
        <?php endif; ?>

        <div class="card p-6 md:p-8">
            <h2 class="text-xl font-semibold text-gray-900 mb-6">Invoices</h2>

            <div id="loading" class="hidden text-center text-gray-600 mb-6">
                <svg class="animate-spin inline-block w-8 h-8 mr-3" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2m-4-4l-4 4m0 0l-4-4m4 4V4"/>
                </svg>
                Loading invoices...
            </div>

            <?php if (!empty($invoiceFiles)): ?>
                <div id="invoice-list" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6">
                    <?php foreach ($invoiceFiles as $index => $file): ?>
                        <div class="card p-5 transition hover:shadow-md">
                            <div class="flex items-center justify-between mb-4">
                                <div class="flex items-center gap-3">
                                    <svg class="w-6 h-6 text-[#2CA01C]" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m2 8H7a2 2 0 01-2-2V6a2 2 0 012-2h5l5 5v11a2 2 0 01-2 2z"/>
                                    </svg>
                                    <span class="text-sm font-semibold text-gray-800 truncate" data-fulltext="<?php echo htmlspecialchars($file['file']); ?>">
                                        <?php echo htmlspecialchars($file['file']); ?>
                                    </span>
                                </div>
                            </div>
                            <div class="text-sm text-gray-600 mb-4 space-y-1">
                                <p><span class="font-medium">Invoice:</span> <?php echo htmlspecialchars($file['invoice_no']); ?></p>
                                <p><span class="font-medium">Client:</span> <?php echo htmlspecialchars($file['client_name']); ?></p>
                                <p><span class="font-medium">Rep:</span> <?php echo htmlspecialchars($file['rep']); ?></p>
                                <p><span class="font-medium">Date:</span> <?php echo htmlspecialchars($file['date']); ?></p>
                                <p><span class="font-medium">Status:</span> <?php echo htmlspecialchars(ucfirst($file['status'])); ?></p>
                            </div>
                            <div class="flex gap-2">
                                <button onclick="togglePdfViewer(<?php echo $index; ?>)" class="btn-view flex-1 py-2 px-3 rounded-md text-sm font-medium">View</button>
                                <button onclick="initiateDownload('<?php echo htmlspecialchars($file['url'], ENT_QUOTES); ?>')" class="btn-download flex-1 py-2 px-3 rounded-md text-sm font-medium">Download</button>
                                <?php if (in_array($userRole, ['admin', 'editor'])): ?>
                                <button onclick="editInvoice('<?php echo htmlspecialchars($file['invoice_no'], ENT_QUOTES); ?>')" class="btn-edit flex-1 py-2 px-3 rounded-md text-sm font-medium">Edit</button>
                                <?php endif; ?>
                            </div>
                            <div id="pdf-viewer-<?php echo $index; ?>" class="pdf-viewer mt-4">
                                <?php
                                $absoluteFilePath = realpath(dirname(__FILE__) . DIRECTORY_SEPARATOR . $file['url']);
                                $documentRoot = $_SERVER['DOCUMENT_ROOT'];
                                $relativeUrl = str_replace($documentRoot, '', $absoluteFilePath);
                                $relativeUrl = ltrim($relativeUrl, '/\\');
                                if (file_exists($absoluteFilePath)): ?>
                                    <iframe src="/<?php echo htmlspecialchars($relativeUrl); ?>" class="w-full h-[350px] rounded-md border border-gray-200" title="PDF preview for <?php echo htmlspecialchars($file['file']); ?>"></iframe>
                                    <p class="text-sm text-gray-600 mt-3 text-center">
                                        <a href="/<?php echo htmlspecialchars($relativeUrl); ?>" target="_blank" class="text-[#2CA01C] hover:underline">Open in new tab</a>
                                    </p>
                                <?php else: ?>
                                    <p class="text-red-600 text-sm text-center">Failed to load PDF: <?php echo htmlspecialchars($file['file']); ?> (File not found)</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="text-gray-600 text-sm text-center">No invoices found. Use the search or create a new invoice above.</p>
            <?php endif; ?>
        </div>
    </div>

    <script>
        let itemCounter = <?php echo count($invoiceData['items']); ?>;
        const maxItems = 6;

        function dismissMessage(element) {
            element.style.opacity = '0';
            setTimeout(() => element.remove(), 300);
        }

        function addItemRow() {
            if (itemCounter >= maxItems) {
                document.getElementById('add-item-btn').disabled = true;
                return;
            }
            itemCounter++;
            document.getElementById('item-count').textContent = `Items: ${itemCounter}/${maxItems}`;
            const itemsDiv = document.getElementById('items');
            const newRow = document.createElement('div');
            newRow.className = 'item-row grid grid-cols-1 sm:grid-cols-[2rem,1fr,1fr,0.5fr,0.5fr,0.5fr,0.5fr,auto] gap-2';
            newRow.innerHTML = `
                <input type="text" name="item[]" value="." readonly required class="input-field w-full bg-gray-100 text-sm p-2 rounded-md cursor-not-allowed">
                <select name="description_select[]" required class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                    <option value="INSTALLATION OF VEHICLE TRACKING SYSTEM FOR" selected>INSTALLATION OF VEHICLE TRACKING SYSTEM FOR</option>
                </select>
                <input type="text" name="description_custom[]" placeholder="Additional description" class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                <input type="number" name="quantity[]" placeholder="Qty" min="1" step="0.01" required class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                <input type="number" name="rate[]" placeholder="Rate" step="0.01" required class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                <input type="number" name="amount[]" placeholder="Amount" step="0.01" required class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                <input type="number" name="vat[]" placeholder="VAT (%)" step="0.01" class="input-field w-full text-sm p-2 rounded-md focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                <button type="button" onclick="removeItemRow(this)" class="btn-danger font-medium py-2 px-2 rounded-md hover:bg-[#b91c1c] focus:ring-2 focus:ring-red-500 transition text-sm">Remove</button>
            `;
            itemsDiv.appendChild(newRow);
            updateAmountCalculations();
        }

        function removeItemRow(button) {
            button.parentNode.remove();
            itemCounter--;
            document.getElementById('item-count').textContent = `Items: ${itemCounter}/${maxItems}`;
            document.getElementById('add-item-btn').disabled = itemCounter >= maxItems;
            updateAmountCalculations();
        }

        function updateAmountCalculations() {
            const vatMode = document.getElementById('vat_mode').value;
            document.querySelectorAll('.item-row').forEach(row => {
                const qtyInput = row.querySelector('input[name="quantity[]"]');
                const rateInput = row.querySelector('input[name="rate[]"]');
                const amountInput = row.querySelector('input[name="amount[]"]');
                const vatInput = row.querySelector('input[name="vat[]"]');
                
                const updateAmount = () => {
                    const qty = parseFloat(qtyInput.value) || 0;
                    const rate = parseFloat(rateInput.value) || 0;
                    if (qty && rate) {
                        amountInput.value = (qty * rate).toFixed(2);
                    } else {
                        amountInput.value = '0.00';
                    }
                };
                
                qtyInput.addEventListener('input', updateAmount);
                rateInput.addEventListener('input', updateAmount);
                vatInput.addEventListener('input', updateAmount);
            });
        }

        function validateForm() {
            const vatMode = document.getElementById('vat_mode').value;
            const dateInput = document.getElementById('date').value;
            let isValid = true;

            const dateRegex = /^\d{4}-\d{2}-\d{2}$/;
            if (!dateRegex.test(dateInput) || !Date.parse(dateInput)) {
                alert('Invalid date format. Please use YYYY-MM-DD.');
                isValid = false;
            }

            document.querySelectorAll('.item-row').forEach((row, index) => {
                const qty = parseFloat(row.querySelector('input[name="quantity[]"]').value) || 0;
                const rate = parseFloat(row.querySelector('input[name="rate[]"]').value) || 0;
                const amount = parseFloat(row.querySelector('input[name="amount[]"]').value) || 0;
                const expectedAmount = (qty * rate).toFixed(2);
                if (Math.abs(amount - expectedAmount) > 0.01) {
                    alert(`Amount mismatch at row ${index + 1}. Expected: ${expectedAmount}`);
                    isValid = false;
                }
            });
            return isValid;
        }

        function updateClientName(select) {
            const selectedOption = select.options[select.selectedIndex];
            const clientNameInput = document.getElementById('client_name');
            if (selectedOption.value) {
                clientNameInput.value = selectedOption.getAttribute('data-client') || '';
            } else {
                clientNameInput.value = '';
            }
        }

        function togglePdfViewer(index) {
            document.querySelectorAll('.pdf-viewer').forEach(viewer => {
                viewer.classList.remove('active');
            });
            const viewer = document.getElementById(`pdf-viewer-${index}`);
            if (viewer) {
                viewer.classList.toggle('active');
            }
        }

        function initiateDownload(fileUrl) {
            const link = document.createElement('a');
            link.href = 'download.php?file=' + encodeURIComponent(fileUrl);
            const fileName = fileUrl.split('/').pop();
            link.download = fileName;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        function editInvoice(invoiceNo) {
            window.location.href = 'invoice.php?edit_invoice=' + encodeURIComponent(invoiceNo);
        }

        function clearSearch() {
            const searchType = document.getElementById('search_type');
            searchType.value = 'invoice_no';
            updateSearchInput();
        }

        function updateSearchInput() {
            const searchType = document.getElementById('search_type').value;
            const searchContainer = document.getElementById('search_input_container');
            if (searchType === 'status') {
                searchContainer.innerHTML = `
                    <select id="search_value" name="search_value" class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                        <option value="">Select status</option>
                        <option value="draft">Draft</option>
                        <option value="sent">Sent</option>
                        <option value="paid">Paid</option>
                        <option value="void">Void</option>
                    </select>
                `;
            } else {
                const placeholder = searchType === 'rep' ? 'Enter representative name' : 'Enter invoice number (e.g., F-1234)';
                searchContainer.innerHTML = `
                    <input type="text" id="search_value" name="search_value" placeholder="${placeholder}" class="input-field w-full rounded-md p-2.5 text-sm focus:ring-2 focus:ring-[#2CA01C] focus:border-[#2CA01C] transition">
                `;
            }
        }

        document.getElementById('search_type').addEventListener('change', updateSearchInput);

        document.getElementById('vat_mode').addEventListener('change', updateAmountCalculations);

        document.querySelector('form[method="POST"]').addEventListener('submit', function() {
            document.getElementById('loading').classList.remove('hidden');
            document.getElementById('invoice-list')?.classList.add('opacity-50');
        });

        document.addEventListener('DOMContentLoaded', function() {
            const successMessage = document.getElementById('success-message');
            const errorMessage = document.getElementById('error-message');
            
            if (successMessage) {
                setTimeout(() => dismissMessage(successMessage), 5000);
            }
            
            if (errorMessage) {
                setTimeout(() => dismissMessage(errorMessage), 5000);
            }
            
            updateAmountCalculations();
            updateSearchInput();
        });
    </script>
</body>
</html>