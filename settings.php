<?php
require_once 'config/db.php';
requireLogin();
require_once __DIR__ . '/includes/stamp.php';
require_once __DIR__ . '/includes/print_layout.php';

$pdo = getDB();

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('setting_value')) {
    function setting_value(array $settings, string $key, string $default = ''): string {
        return isset($settings[$key]) ? (string)$settings[$key] : $default;
    }
}

if (!function_exists('ensureSettingsKeys')) {
    function ensureSettingsKeys(PDO $pdo, array $keys): void {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE `key` = ?");
        $ins = $pdo->prepare("INSERT INTO settings (`key`, `value`) VALUES (?, '')");
        foreach ($keys as $key) {
            $chk->execute([$key]);
            if (!(int)$chk->fetchColumn()) $ins->execute([$key]);
        }
    }
}

if (!function_exists('saveSetting')) {
    function saveSetting(PDO $pdo, string $key, ?string $value): void {
        $pdo->prepare("INSERT INTO settings (`key`,`value`) VALUES (:k,:v) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)")
            ->execute([':k' => $key, ':v' => $value]);
    }
}

$requiredKeys = [
    'company_name','company_tagline','company_address','company_email','company_phone',
    'company_tin','company_website','currency','currency_symbol',
    'invoice_footer','invoice_prefix','order_prefix','receipt_prefix',
    'payment_terms','vat_rate','bank_name','account_name',
    'account_number','bank_branch','company_logo','company_favicon','company_stamp','stamp_mode','stamp_bottom_text',
    'efris_enabled','efris_environment','efris_taxpayer_type','efris_branch_id','efris_device_id',
    'brand_primary_color','brand_accent_color','brand_font_family',
    'auto_reminders_enabled','reminder_interval_days'
];
foreach (PRINT_DOCUMENT_TYPES as $printType) $requiredKeys = array_merge($requiredKeys, array_keys(printLayoutDefaults($printType)));

ensureSettingsKeys($pdo, $requiredKeys);
$canManageEfris = strtolower((string)($_SESSION['user_role'] ?? '')) === 'admin';
$canManagePrint = $canManageEfris; // print layout is admin-only too
$storedEfrisSettings = getSettings();

$success = '';
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $companyName    = trim($_POST['company_name']    ?? '');
        $companyTagline = trim($_POST['company_tagline'] ?? '');
        $companyAddress = trim($_POST['company_address'] ?? '');
        $companyEmail   = trim($_POST['company_email']   ?? '');
        $companyPhone   = trim($_POST['company_phone']   ?? '');
        $companyTin     = trim($_POST['company_tin']     ?? '');
        $companyWebsite = trim($_POST['company_website'] ?? '');
        $currency       = trim($_POST['currency']        ?? 'UGX');
        $currencySymbol = trim($_POST['currency_symbol'] ?? 'UGX');
        $invoiceFooter  = trim($_POST['invoice_footer']  ?? '');
        $invoicePrefix  = trim($_POST['invoice_prefix']  ?? 'INV');
        $orderPrefix    = trim($_POST['order_prefix']    ?? 'ORD');
        $receiptPrefix  = trim($_POST['receipt_prefix']  ?? 'RCP');
        $paymentTerms   = trim($_POST['payment_terms']   ?? '30');
        $vatRate        = trim($_POST['vat_rate']        ?? '18');
        $autoReminders  = isset($_POST['auto_reminders_enabled']) ? '1' : '0';
        $reminderDays   = (string)max(1, (int)($_POST['reminder_interval_days'] ?? 7));
        $bankName       = trim($_POST['bank_name']       ?? '');
        $accountName    = trim($_POST['account_name']    ?? '');
        $accountNumber  = trim($_POST['account_number']  ?? '');
        $bankBranch     = trim($_POST['bank_branch']     ?? '');
        $brandPrimaryColor = trim((string)($_POST['brand_primary_color'] ?? '#1a2a72'));
        $brandAccentColor = trim((string)($_POST['brand_accent_color'] ?? '#fc7f10'));
        $brandFontFamily = trim((string)($_POST['brand_font_family'] ?? 'DM Sans'));
        $stampMode      = (string)($_POST['stamp_mode'] ?? 'generated');
        $stampBottomText = trim((string)($_POST['stamp_bottom_text'] ?? ''));
        $efrisEnabled   = $canManageEfris ? (isset($_POST['efris_enabled']) ? '1' : '0') : setting_value($storedEfrisSettings, 'efris_enabled', '0');
        $efrisEnvironment = $canManageEfris ? trim((string)($_POST['efris_environment'] ?? 'uat')) : setting_value($storedEfrisSettings, 'efris_environment', 'uat');
        $efrisTaxpayerType = $canManageEfris ? trim((string)($_POST['efris_taxpayer_type'] ?? 'vat_registered')) : setting_value($storedEfrisSettings, 'efris_taxpayer_type', 'vat_registered');
        $efrisBranchId  = $canManageEfris ? trim((string)($_POST['efris_branch_id'] ?? '')) : setting_value($storedEfrisSettings, 'efris_branch_id');
        $efrisDeviceId  = $canManageEfris ? trim((string)($_POST['efris_device_id'] ?? '')) : setting_value($storedEfrisSettings, 'efris_device_id');

        if ($companyName === '') throw new RuntimeException('Company name is required.');
        if (!in_array($stampMode, ['generated', 'uploaded'], true)) throw new RuntimeException('Select a valid stamp type.');
        if (mb_strlen($stampBottomText, 'UTF-8') > 60) throw new RuntimeException('Stamp bottom text must be 60 characters or fewer.');
        if (strlen($companyTagline) > 180) throw new RuntimeException('Company tagline must be 180 characters or fewer.');
        if ($companyEmail !== '' && !filter_var($companyEmail, FILTER_VALIDATE_EMAIL))
            throw new RuntimeException('Please enter a valid company email address.');
        if ($paymentTerms !== '' && !is_numeric($paymentTerms))
            throw new RuntimeException('Payment terms must be a number.');
        if ($vatRate !== '' && !is_numeric($vatRate))
            throw new RuntimeException('VAT rate must be a number.');
        foreach ([$brandPrimaryColor, $brandAccentColor] as $brandColor) if (!preg_match('/^#[0-9a-fA-F]{6}$/', $brandColor)) throw new RuntimeException('Brand colors must be valid six-digit hex colors.');
        if (!in_array($brandFontFamily, ['DM Sans', 'Arial', 'Georgia', 'System'], true)) throw new RuntimeException('Select a supported font family.');
        if (!in_array($efrisEnvironment, ['uat', 'production'], true)) throw new RuntimeException('Select a valid EFRIS environment.');
        if (!in_array($efrisTaxpayerType, ['vat_registered', 'non_vat_registered'], true)) throw new RuntimeException('Select a valid EFRIS taxpayer type.');
        if (strlen($efrisBranchId) > 100 || strlen($efrisDeviceId) > 150) throw new RuntimeException('EFRIS branch and device identifiers are too long.');

        $logoPath = trim($_POST['existing_company_logo'] ?? '');
        $faviconPath = trim($_POST['existing_company_favicon'] ?? 'assets/img/favicon.png');
        $stampPath = trim($_POST['existing_company_stamp'] ?? '');

        if (!empty($_FILES['company_logo_file']['name'])) {
            $file = $_FILES['company_logo_file'];
            if (!isset($file['error']) || is_array($file['error']))
                throw new RuntimeException('Invalid logo upload.');
            if ($file['error'] !== UPLOAD_ERR_OK)
                throw new RuntimeException('Logo upload failed. Error code: ' . $file['error']);
            if ($file['size'] > 5 * 1024 * 1024)
                throw new RuntimeException('Logo file too large. Maximum 5 MB.');

            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime  = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);

            $allowedMime = [
                'image/jpeg' => 'jpg','image/png' => 'png',
                'image/webp' => 'webp','image/gif' => 'gif','image/svg+xml' => 'svg'
            ];
            if (!isset($allowedMime[$mime]))
                throw new RuntimeException('Only JPG, PNG, WEBP, GIF or SVG logos are allowed.');

            $ext       = $allowedMime[$mime];
            $uploadDir = __DIR__ . '/assets/img/uploads/settings';
            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true))
                throw new RuntimeException('Failed to create upload directory.');

            $fileName = 'company_logo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $fileName))
                throw new RuntimeException('Failed to save uploaded logo.');

            $logoPath = 'assets/img/uploads/settings/' . $fileName;
        }

        if (!empty($_FILES['company_favicon_file']['name'])) {
            $file = $_FILES['company_favicon_file'];
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) throw new RuntimeException('Favicon upload failed.');
            if ($file['size'] > 1024 * 1024) throw new RuntimeException('Favicon must be 1 MB or smaller.');
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);
            $allowedFavicon = ['image/png'=>'png','image/x-icon'=>'ico','image/vnd.microsoft.icon'=>'ico','image/svg+xml'=>'svg'];
            if (!isset($allowedFavicon[$mime])) throw new RuntimeException('Favicon must be PNG, ICO or SVG.');
            $dir = __DIR__ . '/assets/img/uploads/settings';
            if (!is_dir($dir) && !mkdir($dir, 0775, true)) throw new RuntimeException('Failed to create favicon upload directory.');
            $filename = 'favicon_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $allowedFavicon[$mime];
            if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $filename)) throw new RuntimeException('Failed to save favicon.');
            $faviconPath = 'assets/img/uploads/settings/' . $filename;
        }

        if (!empty($_FILES['company_stamp_file']['name'])) {
            $file = $_FILES['company_stamp_file'];
            if (!isset($file['error']) || is_array($file['error']))
                throw new RuntimeException('Invalid stamp upload.');
            if ($file['error'] !== UPLOAD_ERR_OK)
                throw new RuntimeException('Stamp upload failed. Error code: ' . $file['error']);
            if ($file['size'] > 5 * 1024 * 1024)
                throw new RuntimeException('Stamp file too large. Maximum 5 MB.');

            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime  = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);

            $allowedMime = [
                'image/jpeg' => 'jpg','image/png' => 'png',
                'image/webp' => 'webp','image/gif' => 'gif','image/svg+xml' => 'svg'
            ];
            if (!isset($allowedMime[$mime]))
                throw new RuntimeException('Only JPG, PNG, WEBP, GIF or SVG stamps are allowed.');

            $ext       = $allowedMime[$mime];
            $uploadDir = __DIR__ . '/assets/img/uploads/settings';
            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true))
                throw new RuntimeException('Failed to create upload directory.');

            $fileName = 'company_stamp_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $fileName))
                throw new RuntimeException('Failed to save uploaded stamp.');

            $stampPath = 'assets/img/uploads/settings/' . $fileName;
            $stampMode = 'uploaded'; // a freshly uploaded stamp is the one to use
        }
        if ($stampMode === 'uploaded' && ($stampPath === '' || !is_file(__DIR__ . '/' . ltrim($stampPath, '/\\'))))
            throw new RuntimeException('Upload a stamp image or choose the auto-generated stamp.');

        $pdo->beginTransaction();
        foreach ([
            'company_name'    => $companyName,
            'company_tagline' => $companyTagline,
            'company_address' => $companyAddress,
            'company_email'   => $companyEmail,
            'company_phone'   => $companyPhone,
            'company_tin'     => $companyTin,
            'company_website' => $companyWebsite,
            'currency'        => $currency,
            'currency_symbol' => $currencySymbol,
            'invoice_footer'  => $invoiceFooter,
            'invoice_prefix'  => $invoicePrefix,
            'order_prefix'    => $orderPrefix,
            'receipt_prefix'  => $receiptPrefix,
            'payment_terms'   => $paymentTerms,
            'vat_rate'        => $vatRate,
            'bank_name'       => $bankName,
            'account_name'    => $accountName,
            'account_number'  => $accountNumber,
            'bank_branch'     => $bankBranch,
            'company_logo'    => $logoPath,
            'company_favicon' => $faviconPath,
            'company_stamp'   => $stampPath,
            'stamp_mode'      => $stampMode,
            'stamp_bottom_text' => $stampBottomText,
            'brand_primary_color' => $brandPrimaryColor,
            'brand_accent_color' => $brandAccentColor,
            'brand_font_family' => $brandFontFamily,
            'auto_reminders_enabled' => $autoReminders,
            'reminder_interval_days' => $reminderDays,
        ] as $k => $v) saveSetting($pdo, $k, $v);
        if ($canManageEfris) {
            foreach ([
                'efris_enabled' => $efrisEnabled,
                'efris_environment' => $efrisEnvironment,
                'efris_taxpayer_type' => $efrisTaxpayerType,
                'efris_branch_id' => $efrisBranchId,
                'efris_device_id' => $efrisDeviceId,
            ] as $key => $value) saveSetting($pdo, $key, $value);
        }
        if ($canManagePrint) {
            foreach (PRINT_DOCUMENT_TYPES as $printType) {
                foreach (['paper_size', 'orientation', 'margins', 'scale'] as $field) {
                    saveSetting($pdo, "{$printType}_{$field}", printLayoutClean($printType, $field, $_POST["{$printType}_{$field}"] ?? ''));
                }
            }
        }
        $pdo->commit();

        $success = 'Settings updated successfully.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    }
}

$settings    = getSettings();
$currentLogo = setting_value($settings, 'company_logo');
$currentFavicon = setting_value($settings, 'company_favicon', 'assets/img/favicon.png');
$currentStamp = setting_value($settings, 'company_stamp');
$currentStampMode = setting_value($settings, 'stamp_mode') ?: ($currentStamp !== '' ? 'uploaded' : 'generated');
$activeStamp = uh_stamp_resolve($settings, __DIR__) ?? '';
$pageTitle   = 'System Settings';
include 'includes/header.php';
?>

<div class="section-header">
    <span class="section-title">System Settings</span>
</div>

<?php if ($success !== ''): ?>
    <div class="settings-alert settings-alert-success"><?= h($success) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <div class="settings-alert settings-alert-danger"><?= h($error) ?></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data">
<div class="settings-tabs" role="tablist" aria-label="Settings sections">
    <button type="button" class="settings-tab active" role="tab" aria-selected="true" aria-controls="settings-company">Company Information</button>
    <button type="button" class="settings-tab" role="tab" aria-selected="false" aria-controls="settings-logo">Company Logo</button>
    <button type="button" class="settings-tab" role="tab" aria-selected="false" aria-controls="settings-branding">Branding &amp; Fonts</button>
    <button type="button" class="settings-tab" role="tab" aria-selected="false" aria-controls="settings-bank">Bank Details</button>
    <button type="button" class="settings-tab" role="tab" aria-selected="false" aria-controls="settings-invoice">Invoice &amp; Receipt Settings</button>
    <?php if ($canManageEfris): ?><button type="button" class="settings-tab" role="tab" aria-selected="false" aria-controls="settings-efris">Uganda EFRIS</button><?php endif; ?>
</div>
<div class="settings-grid">

    <!-- Company Information -->
    <div class="settings-card settings-panel active" id="settings-company" role="tabpanel">
        <div class="settings-card-header">
            <span class="settings-card-title">Company Information</span>
        </div>
        <div class="settings-card-body">
            <div class="form-grid">
                <div class="form-group settings-full-col">
                    <label>Company Name *</label>
                    <input type="text" name="company_name" required
                           value="<?= h(setting_value($settings,'company_name')) ?>">
                </div>
                <div class="form-group settings-full-col">
                    <label for="company_tagline">Company Tagline / Subtitle</label>
                    <input type="text" id="company_tagline" name="company_tagline" maxlength="180" value="<?= h(setting_value($settings,'company_tagline')) ?>" placeholder="A short line displayed under your company name">
                </div>
                <div class="form-group">
                    <label>Email</label>
                    <input type="email" name="company_email"
                           value="<?= h(setting_value($settings,'company_email')) ?>">
                </div>
                <div class="form-group">
                    <label>Phone</label>
                    <input type="text" name="company_phone"
                           value="<?= h(setting_value($settings,'company_phone')) ?>">
                </div>
                <div class="form-group">
                    <label>TIN</label>
                    <input type="text" name="company_tin"
                           value="<?= h(setting_value($settings,'company_tin')) ?>">
                </div>
                <div class="form-group">
                    <label>Website</label>
                    <input type="text" name="company_website"
                           value="<?= h(setting_value($settings,'company_website')) ?>">
                </div>
                <div class="form-group settings-full-col">
                    <label>Address</label>
                    <textarea name="company_address"><?= h(setting_value($settings,'company_address')) ?></textarea>
                </div>
            </div>
        </div>
    </div>

    <!-- Logo -->
    <div class="settings-card settings-panel" id="settings-logo" role="tabpanel" hidden>
        <div class="settings-card-header">
            <span class="settings-card-title">Company Logo</span>
        </div>
        <div class="settings-card-body">
            <div class="settings-logo-wrap">
                <div class="settings-logo-preview" id="logoPreviewBox">
                    <?php if ($currentLogo && file_exists(__DIR__ . '/' . ltrim($currentLogo,'/'))): ?>
                        <img src="<?= h($currentLogo) ?>" alt="Logo" id="logoPreviewImage">
                    <?php else: ?>
                        <span class="settings-logo-placeholder" id="logoPreviewPlaceholder">No logo</span>
                        <img src="" alt="Logo" id="logoPreviewImage" class="settings-logo-hidden">
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label>Favicon (PNG, ICO or SVG)</label>
                    <input type="file" name="company_favicon_file" accept=".png,.ico,.svg,image/png,image/x-icon,image/svg+xml">
                    <input type="hidden" name="existing_company_favicon" value="<?= h($currentFavicon) ?>">
                    <?php if ($currentFavicon && is_file(__DIR__ . '/' . ltrim($currentFavicon, '/'))): ?><img src="<?= h($currentFavicon) ?>" alt="Current favicon" style="width:40px;height:40px;object-fit:contain;margin-top:8px"><?php endif; ?>
                </div>
                <div class="settings-logo-fields">
                    <div class="form-group">
                        <label>Upload Logo</label>
                        <input type="file" id="company_logo_file" name="company_logo_file"
                               accept=".jpg,.jpeg,.png,.webp,.gif,.svg,image/*">
                        <span class="settings-hint">Transparent PNG or SVG recommended.</span>
                    </div>
                    <input type="hidden" name="existing_company_logo" value="<?= h($currentLogo) ?>">
                    <div class="form-group">
                        <label>Or Manual Path</label>
                        <input type="text" id="company_logo_manual"
                               value="<?= h($currentLogo) ?>" placeholder="assets/img/logo.png">
                        <span class="settings-hint">Optional path override.</span>
                    </div>
                </div>
            </div>

            <div class="settings-logo-wrap" style="margin-top:18px;padding-top:18px;border-top:1px dashed var(--border)">
                <div class="settings-logo-preview">
                    <?php if ($activeStamp !== ''): ?>
                        <img src="<?= h($activeStamp) ?>?v=<?= (int)@filemtime(__DIR__ . '/' . $activeStamp) ?>" alt="Stamp" id="stampPreviewImage">
                    <?php else: ?>
                        <span class="settings-logo-placeholder" id="stampPreviewPlaceholder">No stamp</span>
                        <img src="" alt="Stamp" id="stampPreviewImage" class="settings-logo-hidden">
                    <?php endif; ?>
                </div>
                <div class="settings-logo-fields">
                    <div class="form-group">
                        <label>Stamp Type</label>
                        <select name="stamp_mode" id="stamp_mode">
                            <option value="generated" <?= $currentStampMode !== 'uploaded' ? 'selected' : '' ?>>Auto-generate around company logo</option>
                            <option value="uploaded" <?= $currentStampMode === 'uploaded' ? 'selected' : '' ?>>Use uploaded stamp image</option>
                        </select>
                        <span class="settings-hint">The generated seal puts the company name around the top, the bottom text below and your logo in the centre. Save to refresh the preview.</span>
                    </div>
                    <div class="form-group">
                        <label>Stamp Bottom Text</label>
                        <input type="text" name="stamp_bottom_text" maxlength="60"
                               value="<?= h(setting_value($settings, 'stamp_bottom_text')) ?>"
                               placeholder="<?= h(setting_value($settings, 'company_tagline') ?: 'Official Stamp') ?>">
                        <span class="settings-hint">Optional. Defaults to the company tagline.</span>
                    </div>
                    <div class="form-group">
                        <label>Official Stamp / Seal</label>
                        <input type="file" id="company_stamp_file" name="company_stamp_file"
                               accept=".jpg,.jpeg,.png,.webp,.gif,.svg,image/*">
                        <span class="settings-hint">Transparent PNG recommended. Uploading switches the stamp type to the uploaded image.</span>
                    </div>
                    <input type="hidden" name="existing_company_stamp" value="<?= h($currentStamp) ?>">
                    <div class="form-group">
                        <label>Or Manual Path</label>
                        <input type="text" id="company_stamp_manual"
                               value="<?= h($currentStamp) ?>" placeholder="assets/img/stamp.png">
                        <span class="settings-hint">Optional path override.</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bank Details -->
    <div class="settings-card settings-panel" id="settings-bank" role="tabpanel" hidden>
        <div class="settings-card-header">
            <span class="settings-card-title">Bank Details</span>
        </div>
        <div class="settings-card-body">
            <div class="form-grid">
                <div class="form-group">
                    <label>Bank Name</label>
                    <input type="text" name="bank_name"
                           value="<?= h(setting_value($settings,'bank_name')) ?>">
                </div>
                <div class="form-group">
                    <label>Bank Branch</label>
                    <input type="text" name="bank_branch"
                           value="<?= h(setting_value($settings,'bank_branch')) ?>">
                </div>
                <div class="form-group">
                    <label>Account Name</label>
                    <input type="text" name="account_name"
                           value="<?= h(setting_value($settings,'account_name')) ?>">
                </div>
                <div class="form-group">
                    <label>Account Number</label>
                    <input type="text" name="account_number"
                           value="<?= h(setting_value($settings,'account_number')) ?>">
                </div>
            </div>
        </div>
    </div>

    <!-- Invoice & Receipt -->
    <!-- Invoice & Receipt -->
    <div class="settings-card settings-panel" id="settings-invoice" role="tabpanel" hidden>
        <div class="settings-card-header">
            <span class="settings-card-title">Invoice &amp; Receipt Settings</span>
        </div>
        <div class="settings-card-body">
            <h3 class="settings-subhead">Numbering</h3>
            <div class="form-grid settings-grid-3">
                <div class="form-group">
                    <label>Invoice Prefix</label>
                    <input type="text" name="invoice_prefix" value="<?= h(setting_value($settings,'invoice_prefix','INV')) ?>">
                </div>
                <div class="form-group">
                    <label>Receipt Prefix</label>
                    <input type="text" name="receipt_prefix" value="<?= h(setting_value($settings,'receipt_prefix','RCP')) ?>">
                </div>
                <div class="form-group">
                    <label>Order Prefix</label>
                    <input type="text" name="order_prefix" value="<?= h(setting_value($settings,'order_prefix','ORD')) ?>">
                </div>
            </div>

            <h3 class="settings-subhead">Money &amp; tax</h3>
            <div class="form-grid settings-grid-4">
                <div class="form-group">
                    <label>Currency</label>
                    <input type="text" name="currency" value="<?= h(setting_value($settings,'currency','UGX')) ?>">
                </div>
                <div class="form-group">
                    <label>Currency Symbol</label>
                    <input type="text" name="currency_symbol" value="<?= h(setting_value($settings,'currency_symbol','UGX')) ?>">
                </div>
                <div class="form-group">
                    <label>VAT Rate (%)</label>
                    <input type="number" name="vat_rate" min="0" step="0.01" value="<?= h(setting_value($settings,'vat_rate','18')) ?>">
                </div>
                <div class="form-group">
                    <label>Payment Terms (Days)</label>
                    <input type="number" name="payment_terms" min="0" value="<?= h(setting_value($settings,'payment_terms','30')) ?>">
                </div>
            </div>

            <h3 class="settings-subhead">Payment instructions &amp; reminders</h3>
            <div class="form-grid">
                <div class="form-group settings-full-col">
                    <label>Invoice Footer / Payment Instructions</label>
                    <textarea name="invoice_footer"><?= h(setting_value($settings,'invoice_footer')) ?></textarea>
                </div>
                <div class="form-group settings-full-col">
                    <label class="settings-check"><input type="checkbox" name="auto_reminders_enabled" value="1" <?= setting_value($settings, 'auto_reminders_enabled') !== '0' ? 'checked' : '' ?>> Automatically email payment reminders to clients with pending invoices</label>
                </div>
                <div class="form-group">
                    <label for="reminder_interval_days">Reminder Interval (Days)</label>
                    <input type="number" id="reminder_interval_days" name="reminder_interval_days" min="1"
                           value="<?= h(setting_value($settings, 'reminder_interval_days') !== '' ? setting_value($settings, 'reminder_interval_days') : '7') ?>">
                </div>
            </div>

            <h3 class="settings-subhead">Print &amp; PDF layout</h3>
            <p class="settings-help">Used when printing from the invoice, proforma and receipt pages, and for the PDFs attached to emails.<?php if (!$canManagePrint): ?> <strong>Only an admin can change these.</strong><?php endif; ?></p>
            <div class="print-layout-grid">
            <?php foreach (['invoice' => 'Invoices &amp; proforma invoices', 'receipt' => 'Receipts'] as $printType => $printTitle):
                $layout = printLayout($settings, $printType); ?>
                <fieldset class="print-layout-card" data-print-type="<?= $printType ?>" <?= $canManagePrint ? '' : 'disabled' ?>>
                    <legend><?= $printTitle ?></legend>
                    <div class="print-layout-fields">
                        <div class="form-group">
                            <label for="<?= $printType ?>_paper_size">Paper size</label>
                            <select id="<?= $printType ?>_paper_size" name="<?= $printType ?>_paper_size">
                                <?php foreach (PRINT_PAPER_SIZES as $key => $paper): ?>
                                    <option value="<?= h($key) ?>" data-w="<?= $paper['mm'][0] ?>" data-h="<?= $paper['mm'][1] ?>" <?= $layout['size'] === $key ? 'selected' : '' ?>><?= h($paper['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <span class="print-layout-label">Orientation</span>
                            <div class="print-orientation">
                                <?php foreach (PRINT_ORIENTATIONS as $key => $label): ?>
                                    <label><input type="radio" name="<?= $printType ?>_orientation" value="<?= $key ?>" <?= $layout['orientation'] === $key ? 'checked' : '' ?>> <?= $label ?></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="<?= $printType ?>_margins">Margins</label>
                            <select id="<?= $printType ?>_margins" name="<?= $printType ?>_margins">
                                <?php foreach (PRINT_MARGINS as $key => $margin): ?>
                                    <option value="<?= $key ?>" data-mm="<?= $margin['mm'] ?>" <?= $layout['margins'] === $key ? 'selected' : '' ?>><?= h($margin['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="<?= $printType ?>_scale">Content size</label>
                            <select id="<?= $printType ?>_scale" name="<?= $printType ?>_scale">
                                <?php foreach (PRINT_SCALES as $key => $label): ?>
                                    <option value="<?= $key ?>" <?= $layout['scale_key'] === (string)$key ? 'selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="print-preview" aria-hidden="true"><div class="print-preview-page"><div class="print-preview-area"><span></span><span></span><span></span><span></span></div></div></div>
                    <p class="print-preview-caption" aria-live="polite"></p>
                </fieldset>
            <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="settings-card settings-panel" id="settings-branding" role="tabpanel" hidden>
        <div class="settings-card-header"><span class="settings-card-title">Branding &amp; Fonts</span></div>
        <div class="settings-card-body"><div class="form-grid">
            <div class="form-group"><label for="brand_primary_color">Primary brand color</label><input type="color" id="brand_primary_color" name="brand_primary_color" value="<?= h(setting_value($settings, 'brand_primary_color', '#1a2a72')) ?>"></div>
            <div class="form-group"><label for="brand_accent_color">Accent color</label><input type="color" id="brand_accent_color" name="brand_accent_color" value="<?= h(setting_value($settings, 'brand_accent_color', '#fc7f10')) ?>"></div>
            <div class="form-group"><label for="brand_font_family">Application font</label><select id="brand_font_family" name="brand_font_family"><?php foreach (['DM Sans','Arial','Georgia','System'] as $font): ?><option value="<?= h($font) ?>" <?= setting_value($settings, 'brand_font_family', 'DM Sans') === $font ? 'selected' : '' ?>><?= h($font) ?></option><?php endforeach; ?></select></div>
        </div></div>
    </div>

    <?php if ($canManageEfris): ?><div class="settings-card settings-panel" id="settings-efris" role="tabpanel" hidden>
        <div class="settings-card-header"><span class="settings-card-title">Uganda EFRIS Configuration</span></div>
        <div class="settings-card-body">
            <p class="settings-hint">Configure company registration details for EFRIS. The company TIN is shared with Company Information. No invoice is sent to URA until an approved system-to-system connection has been configured and tested.</p>
            <div class="form-grid">
                <div class="form-group settings-full-col"><label><input type="checkbox" name="efris_enabled" value="1" <?= setting_value($settings, 'efris_enabled') === '1' ? 'checked' : '' ?>> Enable EFRIS workflow</label></div>
                <div class="form-group"><label for="efris_environment">Environment</label><select id="efris_environment" name="efris_environment"><option value="uat" <?= setting_value($settings, 'efris_environment', 'uat') === 'uat' ? 'selected' : '' ?>>UAT / Testing</option><option value="production" <?= setting_value($settings, 'efris_environment') === 'production' ? 'selected' : '' ?>>Production</option></select></div>
                <div class="form-group"><label for="efris_taxpayer_type">Taxpayer registration</label><select id="efris_taxpayer_type" name="efris_taxpayer_type"><option value="vat_registered" <?= setting_value($settings, 'efris_taxpayer_type', 'vat_registered') === 'vat_registered' ? 'selected' : '' ?>>VAT registered (e-invoice)</option><option value="non_vat_registered" <?= setting_value($settings, 'efris_taxpayer_type') === 'non_vat_registered' ? 'selected' : '' ?>>Non-VAT registered (e-receipt)</option></select></div>
                <div class="form-group"><label for="efris_branch_id">URA/EFRIS branch identifier</label><input id="efris_branch_id" name="efris_branch_id" maxlength="100" value="<?= h(setting_value($settings, 'efris_branch_id')) ?>"></div>
                <div class="form-group"><label for="efris_device_id">EFRIS device / integration identifier</label><input id="efris_device_id" name="efris_device_id" maxlength="150" value="<?= h(setting_value($settings, 'efris_device_id')) ?>"></div>
            </div>
            <p class="settings-hint" style="margin-top:14px">Direct URA integration requires taxpayer onboarding, the current URA interface specification, secure keys/certificates, and UAT approval. Keep credentials outside this settings form and never commit them to source control.</p>
        </div>
    </div><?php endif; ?>

    <!-- Actions -->
    <div class="settings-card settings-full-col">
        <div class="settings-card-body settings-actions-bar">
            <a href="dashboard.php" class="btn btn-ghost">Cancel</a>
            <button type="submit" class="btn btn-primary">Save Settings</button>
        </div>
    </div>

</div><!-- /.settings-grid -->
</form>

<style>
.settings-tabs{display:flex;gap:6px;overflow-x:auto;border-bottom:1px solid var(--border);margin-bottom:18px}.settings-tab{flex:0 0 auto;padding:12px 16px;border:0;border-bottom:2px solid transparent;background:transparent;color:var(--text-muted);font:inherit;font-weight:600;cursor:pointer}.settings-tab.active{color:var(--navy);border-bottom-color:var(--gold)}.settings-panel[hidden]{display:none!important}
#settings-invoice{grid-column:1 / -1}
.settings-subhead{margin:22px 0 12px;padding-top:18px;border-top:1px solid var(--border);color:var(--navy);font-size:.95rem;font-weight:700}
.settings-card-body > .settings-subhead:first-child{margin-top:0;padding-top:0;border-top:0}
.settings-grid-3{grid-template-columns:repeat(auto-fit,minmax(min(180px,100%),1fr))}.settings-grid-4{grid-template-columns:repeat(auto-fit,minmax(min(160px,100%),1fr))}
.settings-help{margin:-4px 0 14px;color:var(--text-muted);font-size:.84rem}
.settings-check{display:flex!important;align-items:center;gap:8px;text-transform:none!important;letter-spacing:0!important;font-size:.88rem!important;color:var(--text)!important}.settings-check input{width:auto}
.print-layout-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(340px,100%),1fr));gap:16px}
.print-layout-card{display:grid;grid-template-columns:1fr 130px;gap:6px 18px;align-items:start;margin:0;padding:16px;border:1px solid var(--border);border-radius:var(--radius);min-width:0}
.print-layout-card legend{padding:0 6px;color:var(--navy);font-weight:700;font-size:.9rem}
.print-layout-card[disabled]{opacity:.7}
.print-layout-fields{display:grid;gap:12px;min-width:0}
.print-layout-label{font-size:.78rem;font-weight:600;color:var(--text-muted);letter-spacing:.4px;text-transform:uppercase}
.print-orientation{display:flex;gap:8px;flex-wrap:wrap}.print-orientation label{display:flex;align-items:center;gap:6px;padding:8px 12px;border:1px solid var(--border);border-radius:var(--radius-sm);cursor:pointer;font-size:.86rem;text-transform:none;letter-spacing:0;color:var(--text)}.print-orientation input{width:auto;margin:0}.print-orientation label:has(input:checked){border-color:var(--gold);background:var(--gold-dim)}
.print-preview{grid-column:2;grid-row:1;display:flex;align-items:center;justify-content:center;height:170px}
.print-preview-page{background:#fff;border:1px solid #cbd5e1;box-shadow:0 4px 14px rgba(15,23,42,.12);box-sizing:border-box;transition:width .2s,height .2s,padding .2s}
.print-preview-area{height:100%;border:1px dashed #cbd5e1;display:flex;flex-direction:column;gap:5px;padding:5px;box-sizing:border-box;overflow:hidden}
.print-preview-area span{display:block;height:5px;border-radius:2px;background:#e2e8f0}.print-preview-area span:first-child{width:45%;height:9px;background:var(--gold)}.print-preview-area span:nth-child(3){width:80%}.print-preview-area span:last-child{width:60%}
.print-preview-caption{grid-column:1 / -1;margin:4px 0 0;color:var(--text-muted);font-size:.8rem}
@media (max-width:520px){.print-layout-card{grid-template-columns:1fr}.print-preview{grid-column:1;grid-row:auto;height:150px}}
</style>
<script>
// Paper preview: draws the chosen paper, orientation and margins to scale.
document.querySelectorAll('.print-layout-card').forEach(card => {
    const type = card.dataset.printType;
    const page = card.querySelector('.print-preview-page');
    const caption = card.querySelector('.print-preview-caption');
    const draw = () => {
        const paper = card.querySelector(`[name="${type}_paper_size"]`).selectedOptions[0];
        const landscape = card.querySelector(`[name="${type}_orientation"]:checked`)?.value === 'landscape';
        const margin = Number(card.querySelector(`[name="${type}_margins"]`).selectedOptions[0].dataset.mm);
        let w = Number(paper.dataset.w), h = Number(paper.dataset.h);
        if (landscape) [w, h] = [h, w];
        const px = Math.min(120 / w, 160 / h);
        page.style.width = `${w * px}px`; page.style.height = `${h * px}px`; page.style.padding = `${Math.max(2, margin * px)}px`;
        const scale = card.querySelector(`[name="${type}_scale"]`);
        const fit = Math.min(1, (w - 2 * margin) / (210 - 2 * 6.35));
        const size = scale.value === 'auto' ? Math.round(fit * 100) : Number(scale.value);
        caption.textContent = `${paper.value} ${landscape ? 'landscape' : 'portrait'}, ${Math.round(margin)} mm margins, content at ${size}%.`;
    };
    card.addEventListener('change', draw);
    draw();
});
(function () {
    const tabs = [...document.querySelectorAll('.settings-tab')];
    tabs.forEach(tab => tab.addEventListener('click', () => {
        tabs.forEach(item => { const active = item === tab; item.classList.toggle('active', active); item.setAttribute('aria-selected', active ? 'true' : 'false'); document.getElementById(item.getAttribute('aria-controls')).hidden = !active; });
    }));
    const fileInput   = document.getElementById('company_logo_file');
    const manualInput = document.getElementById('company_logo_manual');
    const hiddenPath  = document.querySelector('input[name="existing_company_logo"]');
    const previewImg  = document.getElementById('logoPreviewImage');
    const placeholder = document.getElementById('logoPreviewPlaceholder');

    if (manualInput && hiddenPath) {
        manualInput.addEventListener('change', () => hiddenPath.value = manualInput.value.trim());
    }

    if (fileInput) {
        fileInput.addEventListener('change', function () {
            const file = this.files && this.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = ev => {
                previewImg.src = ev.target.result;
                previewImg.classList.remove('settings-logo-hidden');
                if (placeholder) placeholder.style.display = 'none';
            };
            reader.readAsDataURL(file);
        });
    }

    const stampFileInput   = document.getElementById('company_stamp_file');
    const stampManualInput = document.getElementById('company_stamp_manual');
    const stampHiddenPath  = document.querySelector('input[name="existing_company_stamp"]');
    const stampPreviewImg  = document.getElementById('stampPreviewImage');
    const stampPlaceholder = document.getElementById('stampPreviewPlaceholder');

    if (stampManualInput && stampHiddenPath) {
        stampManualInput.addEventListener('change', () => stampHiddenPath.value = stampManualInput.value.trim());
    }

    if (stampFileInput) {
        stampFileInput.addEventListener('change', function () {
            const file = this.files && this.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = ev => {
                if (stampPreviewImg) {
                    stampPreviewImg.src = ev.target.result;
                    stampPreviewImg.classList.remove('settings-logo-hidden');
                }
                if (stampPlaceholder) stampPlaceholder.style.display = 'none';
            };
            reader.readAsDataURL(file);
        });
    }
})();
</script>

<?php include 'includes/footer.php'; ?>
