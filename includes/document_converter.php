<?php
/**
 * Document Converter Helper
 * Converts DOC, DOCX, XLS, XLSX files to PDF for signature embedding
 */

require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use PhpOffice\PhpWord\Settings as WordSettings;
use PhpOffice\PhpSpreadsheet\IOFactory as SpreadsheetIOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Pdf\Mpdf as SpreadsheetPdfWriter;
use Dompdf\Dompdf;
use Dompdf\Options;

class DocumentConverter {
    
    private $tempDir;
    private $logFile;
    
    public function __construct() {
        $this->tempDir = __DIR__ . '/../uploads/temp/';
        $this->logFile = __DIR__ . '/../logs/conversion.log';
        
        // Create temp directory if not exists
        if (!file_exists($this->tempDir)) {
            mkdir($this->tempDir, 0777, true);
        }
        
        // Create logs directory if not exists
        $logDir = dirname($this->logFile);
        if (!file_exists($logDir)) {
            mkdir($logDir, 0777, true);
        }
    }
    
    /**
     * Log messages for debugging
     */
    private function log($message) {
        $timestamp = date('Y-m-d H:i:s');
        file_put_contents($this->logFile, "[$timestamp] $message\n", FILE_APPEND);
        error_log("DocumentConverter: $message");
    }
    
    /**
     * Convert document to PDF based on file type
     * @param string $inputPath Path to input document
     * @param string $outputPath Path to save PDF
     * @return bool Success status
     */
    public function convertToPDF($inputPath, $outputPath) {
        $this->log("Converting $inputPath to PDF");
        
        if (!file_exists($inputPath)) {
            $this->log("Error: Input file not found: $inputPath");
            return false;
        }
        
        $extension = strtolower(pathinfo($inputPath, PATHINFO_EXTENSION));
        
        try {
            switch ($extension) {
                case 'doc':
                case 'docx':
                    return $this->convertWordToPDF($inputPath, $outputPath);
                    
                case 'xls':
                case 'xlsx':
                    return $this->convertExcelToPDF($inputPath, $outputPath);
                    
                case 'pdf':
                    // Already PDF, just copy
                    return copy($inputPath, $outputPath);
                    
                default:
                    $this->log("Error: Unsupported file type: $extension");
                    return false;
            }
        } catch (Exception $e) {
            $this->log("Conversion error: " . $e->getMessage());
            $this->log("Stack trace: " . $e->getTraceAsString());
            return false;
        }
    }
    
    /**
     * Convert Word document to PDF
     */
    private function convertWordToPDF($inputPath, $outputPath) {
        $this->log("Converting Word document to PDF");
        
        try {
            // Load Word document
            $phpWord = WordIOFactory::load($inputPath);
            $this->log("Word document loaded successfully");
            
            // Set PDF renderer
            WordSettings::setPdfRendererName(WordSettings::PDF_RENDERER_MPDF);
            WordSettings::setPdfRendererPath(__DIR__ . '/../vendor/mpdf/mpdf');
            
            // Save as HTML first (more reliable)
            $htmlFile = $this->tempDir . 'temp_' . uniqid() . '.html';
            $htmlWriter = WordIOFactory::createWriter($phpWord, 'HTML');
            $htmlWriter->save($htmlFile);
            $this->log("HTML file created: $htmlFile");
            
            // Convert HTML to PDF using mPDF
            $mpdf = new \Mpdf\Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'margin_left' => 15,
                'margin_right' => 15,
                'margin_top' => 20,
                'margin_bottom' => 20,
                'margin_header' => 9,
                'margin_footer' => 9,
            ]);
            
            $html = file_get_contents($htmlFile);
            $mpdf->WriteHTML($html);
            $mpdf->Output($outputPath, 'F');
            
            // Clean up temp HTML file
            @unlink($htmlFile);
            
            $this->log("Word to PDF conversion successful");
            return file_exists($outputPath);
            
        } catch (Exception $e) {
            $this->log("Word conversion error: " . $e->getMessage());
            
            // Fallback: Try direct PDF writer if available
            try {
                $pdfWriter = WordIOFactory::createWriter($phpWord, 'PDF');
                $pdfWriter->save($outputPath);
                $this->log("PDF conversion successful (using direct writer)");
                return file_exists($outputPath);
            } catch (Exception $e2) {
                $this->log("Fallback conversion also failed: " . $e2->getMessage());
                return false;
            }
        }
    }
    
    /**
     * Convert Excel spreadsheet to PDF
     */
    private function convertExcelToPDF($inputPath, $outputPath) {
        $this->log("Converting Excel document to PDF");
        
        try {
            // Load spreadsheet
            $spreadsheet = SpreadsheetIOFactory::load($inputPath);
            $this->log("Excel document loaded successfully");
            
            // Configure PDF writer
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Pdf\Mpdf($spreadsheet);
            
            // Set orientation to landscape if many columns
            $activeSheet = $spreadsheet->getActiveSheet();
            $highestColumn = $activeSheet->getHighestColumn();
            $columnCount = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestColumn);
            
            if ($columnCount > 8) {
                $activeSheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE);
            }
            
            // Set paper size
            $activeSheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4);
            
            // Fit to page
            $activeSheet->getPageSetup()->setFitToWidth(1);
            $activeSheet->getPageSetup()->setFitToHeight(0);
            
            // Save as PDF
            $writer->save($outputPath);
            
            $this->log("Excel to PDF conversion successful");
            return file_exists($outputPath);
            
        } catch (Exception $e) {
            $this->log("Excel conversion error: " . $e->getMessage());
            
            // Fallback: Convert to HTML then PDF
            try {
                $this->log("Trying HTML fallback for Excel");
                
                $htmlFile = $this->tempDir . 'temp_' . uniqid() . '.html';
                $htmlWriter = new \PhpOffice\PhpSpreadsheet\Writer\Html($spreadsheet);
                $htmlWriter->save($htmlFile);
                
                $mpdf = new \Mpdf\Mpdf([
                    'mode' => 'utf-8',
                    'format' => 'A4-L', // Landscape for spreadsheets
                    'margin_left' => 10,
                    'margin_right' => 10,
                    'margin_top' => 10,
                    'margin_bottom' => 10,
                ]);
                
                $html = file_get_contents($htmlFile);
                $mpdf->WriteHTML($html);
                $mpdf->Output($outputPath, 'F');
                
                @unlink($htmlFile);
                
                $this->log("Excel to PDF conversion successful (HTML fallback)");
                return file_exists($outputPath);
                
            } catch (Exception $e2) {
                $this->log("Fallback conversion also failed: " . $e2->getMessage());
                return false;
            }
        }
    }
    
    /**
     * Get file type info
     */
    public function getFileInfo($filePath) {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        
        $types = [
            'pdf' => ['name' => 'PDF Document', 'convertible' => false],
            'doc' => ['name' => 'Microsoft Word Document (.doc)', 'convertible' => true],
            'docx' => ['name' => 'Microsoft Word Document (.docx)', 'convertible' => true],
            'xls' => ['name' => 'Microsoft Excel Spreadsheet (.xls)', 'convertible' => true],
            'xlsx' => ['name' => 'Microsoft Excel Spreadsheet (.xlsx)', 'convertible' => true],
            'jpg' => ['name' => 'JPEG Image', 'convertible' => false],
            'jpeg' => ['name' => 'JPEG Image', 'convertible' => false],
            'png' => ['name' => 'PNG Image', 'convertible' => false],
            'gif' => ['name' => 'GIF Image', 'convertible' => false],
        ];
        
        return $types[$extension] ?? ['name' => 'Unknown File Type', 'convertible' => false];
    }
    
    /**
     * Check if file type is supported
     */
    public function isSupported($filePath) {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $supported = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'jpg', 'jpeg', 'png', 'gif'];
        return in_array($extension, $supported);
    }
    
    /**
     * Check if file needs conversion to PDF for signing
     */
    public function needsConversion($filePath) {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $needsConversion = ['doc', 'docx', 'xls', 'xlsx'];
        return in_array($extension, $needsConversion);
    }
}
