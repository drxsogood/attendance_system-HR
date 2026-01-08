<?php
/**
 * Test script to verify PDF generation capabilities
 */

// Load autoloader
$autoload_paths = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../vendor/autoload.php',
];

foreach ($autoload_paths as $path) {
    if (file_exists($path)) {
        require_once $path;
        break;
    }
}

$results = [];

// Test 1: FPDI
try {
    if (class_exists('setasign\Fpdi\Fpdi')) {
        $pdf = new setasign\Fpdi\Fpdi();
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->Cell(0, 10, 'FPDI Test - Success!', 0, 1);
        
        $testFile = __DIR__ . '/../uploads/temp/fpdi_test.pdf';
        if (!file_exists(dirname($testFile))) {
            mkdir(dirname($testFile), 0777, true);
        }
        
        $pdf->Output($testFile, 'F');
        
        $results['fpdi'] = [
            'status' => 'SUCCESS',
            'file_created' => file_exists($testFile),
            'file_size' => file_exists($testFile) ? filesize($testFile) : 0
        ];
        
        @unlink($testFile);
    } else {
        $results['fpdi'] = ['status' => 'CLASS_NOT_FOUND'];
    }
} catch (Exception $e) {
    $results['fpdi'] = ['status' => 'ERROR', 'message' => $e->getMessage()];
}

// Test 2: TCPDF
try {
    if (class_exists('TCPDF')) {
        $pdf = new TCPDF();
        $pdf->AddPage();
        $pdf->SetFont('helvetica', '', 12);
        $pdf->Cell(0, 10, 'TCPDF Test - Success!', 0, 1);
        
        $testFile = __DIR__ . '/../uploads/temp/tcpdf_test.pdf';
        $pdf->Output($testFile, 'F');
        
        $results['tcpdf'] = [
            'status' => 'SUCCESS',
            'file_created' => file_exists($testFile),
            'file_size' => file_exists($testFile) ? filesize($testFile) : 0
        ];
        
        @unlink($testFile);
    } else {
        $results['tcpdf'] = ['status' => 'CLASS_NOT_FOUND'];
    }
} catch (Exception $e) {
    $results['tcpdf'] = ['status' => 'ERROR', 'message' => $e->getMessage()];
}

// Test 3: mPDF
try {
    if (class_exists('Mpdf\Mpdf')) {
        $mpdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4']);
        $mpdf->WriteHTML('<h1>mPDF Test - Success!</h1>');
        
        $testFile = __DIR__ . '/../uploads/temp/mpdf_test.pdf';
        $mpdf->Output($testFile, 'F');
        
        $results['mpdf'] = [
            'status' => 'SUCCESS',
            'file_created' => file_exists($testFile),
            'file_size' => file_exists($testFile) ? filesize($testFile) : 0
        ];
        
        @unlink($testFile);
    } else {
        $results['mpdf'] = ['status' => 'CLASS_NOT_FOUND'];
    }
} catch (Exception $e) {
    $results['mpdf'] = ['status' => 'ERROR', 'message' => $e->getMessage()];
}

// Test 4: PHPWord
try {
    if (class_exists('PhpOffice\PhpWord\IOFactory')) {
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $section = $phpWord->addSection();
        $section->addText('PHPWord Test - Success!');
        
        $testFile = __DIR__ . '/../uploads/temp/phpword_test.docx';
        $writer = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($testFile);
        
        $results['phpword'] = [
            'status' => 'SUCCESS',
            'file_created' => file_exists($testFile),
            'file_size' => file_exists($testFile) ? filesize($testFile) : 0
        ];
        
        @unlink($testFile);
    } else {
        $results['phpword'] = ['status' => 'CLASS_NOT_FOUND'];
    }
} catch (Exception $e) {
    $results['phpword'] = ['status' => 'ERROR', 'message' => $e->getMessage()];
}

// Test 5: PHPSpreadsheet
try {
    if (class_exists('PhpOffice\PhpSpreadsheet\Spreadsheet')) {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'PHPSpreadsheet Test');
        $sheet->setCellValue('A2', 'Success!');
        
        $testFile = __DIR__ . '/../uploads/temp/phpspreadsheet_test.xlsx';
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($testFile);
        
        $results['phpspreadsheet'] = [
            'status' => 'SUCCESS',
            'file_created' => file_exists($testFile),
            'file_size' => file_exists($testFile) ? filesize($testFile) : 0
        ];
        
        @unlink($testFile);
    } else {
        $results['phpspreadsheet'] = ['status' => 'CLASS_NOT_FOUND'];
    }
} catch (Exception $e) {
    $results['phpspreadsheet'] = ['status' => 'ERROR', 'message' => $e->getMessage()];
}

// Output results
header('Content-Type: application/json');
echo json_encode($results, JSON_PRETTY_PRINT);
