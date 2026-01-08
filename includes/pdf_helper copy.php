<?php
// Simple PDF helper file

// Check if PDF library is available
function isPdfLibraryAvailable() {
    // For now, we'll use a simplified approach
    return true; // Always return true since we're saving signatures separately
}

// Format bytes to human readable format
function formatBytes($bytes, $precision = 2) {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}
?>