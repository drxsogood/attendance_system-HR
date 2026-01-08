<?php
/**
 * Test script to check library availability
 * Access via AJAX to verify all required libraries are installed
 */

// Try to load autoloader
$autoload_paths = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../vendor/autoload.php',
    dirname(dirname(__DIR__)) . '/vendor/autoload.php'
];

$autoload_found = false;
foreach ($autoload_paths as $path) {
    if (file_exists($path)) {
        require_once $path;
        $autoload_found = true;
        break;
    }
}

// Check libraries
$result = [
    'autoload' => $autoload_found,
    'gd' => extension_loaded('gd'),
    'fpdi' => class_exists('setasign\Fpdi\Fpdi') || class_exists('FPDI'),
    'tcpdf' => class_exists('TCPDF'),
    'phpword' => class_exists('PhpOffice\PhpWord\IOFactory'),
    'phpspreadsheet' => class_exists('PhpOffice\PhpSpreadsheet\IOFactory'),
    'mpdf' => class_exists('Mpdf\Mpdf'),
    'dompdf' => class_exists('Dompdf\Dompdf'),
];

// Additional details
$result['php_version'] = PHP_VERSION;
$result['memory_limit'] = ini_get('memory_limit');
$result['upload_max_filesize'] = ini_get('upload_max_filesize');
$result['post_max_size'] = ini_get('post_max_size');
$result['max_execution_time'] = ini_get('max_execution_time');

// Check vendor directory
$result['vendor_exists'] = file_exists(__DIR__ . '/../vendor');
$result['composer_installed'] = file_exists(__DIR__ . '/../vendor/composer/installed.json');

header('Content-Type: application/json');
echo json_encode($result, JSON_PRETTY_PRINT);
