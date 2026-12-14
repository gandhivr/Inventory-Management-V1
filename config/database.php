<?php
// 127.0.0.1 instead of 'localhost': on Windows, 'localhost' first tries IPv6 (::1) and waits about
// 2 seconds before falling back, which made every page 2 seconds slower. Use your host's DB server
// name here when you deploy (for example the one shown in the hosting control panel).
$host = '127.0.0.1';
$dbname = 'inventory_management';
$username = 'root';
$password = '';

// The shop runs on Indian time. PHP's date() and MySQL's NOW()/CURDATE() must use the same clock,
// otherwise "today", order times and report stamps drift apart (XAMPP's PHP defaults to Europe/Berlin,
// and a hosting company's MySQL server is often on UTC).
date_default_timezone_set('Asia/Kolkata');

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec("SET time_zone = '+05:30'"); // India has no daylight saving, so a fixed offset is exact
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}
?>
