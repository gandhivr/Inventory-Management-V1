<?php
/**
 * Shared helpers for buyer/supplier profile addresses and order shipping snapshots.
 */

/**
 * Ensure the orders table has shipping address columns on older databases.
 */
function ensureOrderShippingColumns(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
        $alters = [];
        if (!in_array('shipping_name', $cols, true)) {
            $alters[] = "ADD COLUMN shipping_name VARCHAR(255) NULL AFTER status";
        }
        if (!in_array('shipping_phone', $cols, true)) {
            $alters[] = "ADD COLUMN shipping_phone VARCHAR(30) NULL AFTER shipping_name";
        }
        if (!in_array('shipping_address', $cols, true)) {
            $alters[] = "ADD COLUMN shipping_address TEXT NULL AFTER shipping_phone";
        }
        if (!in_array('delivery_notes', $cols, true)) {
            $alters[] = "ADD COLUMN delivery_notes VARCHAR(500) NULL AFTER shipping_address";
        }
        if (!empty($alters)) {
            $pdo->exec("ALTER TABLE orders " . implode(', ', $alters));
        }
    } catch (Throwable $e) {
        error_log("ensureOrderShippingColumns warning: " . $e->getMessage());
    }
}

/**
 * Fetch buyer address and phone from buyer_profile.
 */
function getBuyerProfile(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare("SELECT address, phone FROM buyer_profile WHERE user_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return [
        'address' => trim((string) ($row['address'] ?? '')),
        'phone' => trim((string) ($row['phone'] ?? '')),
    ];
}

/**
 * Upsert buyer address and phone into buyer_profile.
 */
function saveBuyerProfile(PDO $pdo, int $userId, string $address, string $phone): void
{
    $stmt = $pdo->prepare("SELECT id FROM buyer_profile WHERE user_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$userId]);
    $existingId = $stmt->fetchColumn();

    if ($existingId) {
        $upd = $pdo->prepare("UPDATE buyer_profile SET address = ?, phone = ? WHERE id = ?");
        $upd->execute([$address, $phone, $existingId]);
    } else {
        $ins = $pdo->prepare("INSERT INTO buyer_profile (user_id, address, phone) VALUES (?, ?, ?)");
        $ins->execute([$userId, $address, $phone]);
    }
}

/**
 * Fetch supplier company name, address, and phone from supplier_profile.
 */
function getSupplierProfile(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare("SELECT company_name, address, phone FROM supplier_profile WHERE user_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return [
        'company_name' => trim((string) ($row['company_name'] ?? '')),
        'address' => trim((string) ($row['address'] ?? '')),
        'phone' => trim((string) ($row['phone'] ?? '')),
    ];
}

/**
 * Upsert supplier store name, address, and phone into supplier_profile.
 */
function saveSupplierProfile(PDO $pdo, int $userId, string $companyName, string $address, string $phone): void
{
    $stmt = $pdo->prepare("SELECT id FROM supplier_profile WHERE user_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$userId]);
    $existingId = $stmt->fetchColumn();

    if ($existingId) {
        // A rejected store that updates its profile goes back to the admin for review
        $upd = $pdo->prepare("UPDATE supplier_profile SET company_name = ?, address = ?, phone = ?,
                                     approval_status = IF(approval_status = 'rejected', 'pending', approval_status)
                              WHERE id = ?");
        $upd->execute([$companyName, $address, $phone, $existingId]);
    } else {
        // Only old accounts (from before store approval existed) have no profile row yet: keep them approved
        $ins = $pdo->prepare("INSERT INTO supplier_profile (user_id, company_name, address, phone, approval_status, review_note) VALUES (?, ?, ?, ?, 'approved', 'Approved automatically (seller existed before approval was added)')");
        $ins->execute([$userId, $companyName, $address, $phone]);
    }
}
