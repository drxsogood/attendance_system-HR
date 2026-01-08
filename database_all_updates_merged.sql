-- ============================================================
-- MERGED SQL UPDATES FOR ATTENDANCE SYSTEM
-- Generated automatically (includes v1.2, fixes, v1.3, v2, schema_complete)
-- NOTE: Stored procedures (DELIMITER blocks) are omitted for compatibility with simple import tools.
-- ============================================================


-- -------------------- database_updates_v1.2.sql --------------------

-- ============================================================
-- Database Updates for Version 1.2
-- Document Management & Device Management Enhancements
-- ============================================================

-- Add reference_number column to requests table if it doesn't exist
-- This enables search by document reference number
ALTER TABLE requests 
ADD COLUMN IF NOT EXISTS reference_number VARCHAR(50) DEFAULT NULL 
AFTER id;

-- Add index for faster searching
ALTER TABLE requests 
ADD INDEX IF NOT EXISTS idx_reference_number (reference_number);

-- Add index for document title search
ALTER TABLE requests 
ADD INDEX IF NOT EXISTS idx_title (title);

-- Add composite index for efficient filtering
ALTER TABLE requests 
ADD INDEX IF NOT EXISTS idx_status_type (status, request_type);

-- Ensure document_status column exists (from v1.1)
ALTER TABLE requests 
ADD COLUMN IF NOT EXISTS document_status VARCHAR(50) DEFAULT 'pending_signature' 
AFTER status;

-- Add index for document_status
ALTER TABLE requests 
ADD INDEX IF NOT EXISTS idx_document_status (document_status);

-- Update existing NULL document_status for approved requests
UPDATE requests 
SET document_status = 'pending_signature' 
WHERE status = 'approved' 
AND (document_status IS NULL OR document_status = '');

-- Add connection_status column to device_config if needed
ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS connection_status ENUM('unknown', 'connected', 'disconnected') 
DEFAULT 'unknown' 
AFTER is_active;

-- Add last_connection_test timestamp
ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS last_connection_test DATETIME DEFAULT NULL 
AFTER last_sync;

-- ============================================================
-- Auto-generate reference numbers for existing requests
-- Format: DOC-YYYY-NNNN (e.g., DOC-2024-0001)
-- ============================================================

-- Create stored procedure to generate reference numbers

-- Execute the procedure to generate reference numbers
CALL GenerateReferenceNumbers();

-- Drop the procedure after use
DROP PROCEDURE IF EXISTS GenerateReferenceNumbers;

-- ============================================================
-- Add trigger to auto-generate reference numbers for new requests
-- ============================================================


-- ============================================================
-- Optimize sync_logs table for better performance
-- ============================================================

-- Add indexes to sync_logs
ALTER TABLE sync_logs 
ADD INDEX IF NOT EXISTS idx_sync_time (sync_time);

ALTER TABLE sync_logs 
ADD INDEX IF NOT EXISTS idx_status (status);

-- ============================================================
-- Optimization for employee search
-- ============================================================

-- Add indexes to employees table for faster searching
ALTER TABLE employees 
ADD INDEX IF NOT EXISTS idx_name (name);

ALTER TABLE employees 
ADD INDEX IF NOT EXISTS idx_employee_id (employee_id);

ALTER TABLE employees 
ADD INDEX IF NOT EXISTS idx_department_id (department_id);

-- ============================================================
-- Create view for document statistics
-- ============================================================

CREATE OR REPLACE VIEW v_document_statistics AS
SELECT 
    d.department_name,
    COUNT(*) as total_documents,
    SUM(CASE WHEN r.status = 'pending' THEN 1 ELSE 0 END) as pending_count,
    SUM(CASE WHEN r.status = 'approved' THEN 1 ELSE 0 END) as approved_count,
    SUM(CASE WHEN r.status = 'rejected' THEN 1 ELSE 0 END) as rejected_count,
    SUM(CASE WHEN r.document_status = 'signed' THEN 1 ELSE 0 END) as signed_count,
    SUM(CASE WHEN r.status = 'approved' AND (r.document_status IS NULL OR r.document_status = 'pending_signature') THEN 1 ELSE 0 END) as needs_signature_count
FROM requests r
LEFT JOIN employees e ON r.employee_id = e.id
LEFT JOIN departments d ON e.department_id = d.id
GROUP BY d.department_name;

-- ============================================================
-- Create view for device status summary
-- ============================================================

CREATE OR REPLACE VIEW v_device_status_summary AS
SELECT 
    dc.id,
    dc.device_name,
    dc.device_ip,
    dc.device_port,
    dc.is_active,
    dc.connection_status,
    dc.last_sync,
    dc.last_connection_test,
    COUNT(DISTINCT al.employee_id) as total_employees_synced,
    COUNT(al.id) as total_logs_synced,
    MAX(al.attendance_date) as latest_attendance_date
FROM device_config dc
LEFT JOIN attendance_logs al ON dc.id = al.device_id
GROUP BY dc.id, dc.device_name, dc.device_ip, dc.device_port, dc.is_active, dc.connection_status, dc.last_sync, dc.last_connection_test;

-- ============================================================
-- Completion Message
-- ============================================================

SELECT 'Database updates for v1.2 completed successfully!' as message,
       CONCAT('Total requests: ', COUNT(*)) as total_requests,
       CONCAT('With reference numbers: ', SUM(CASE WHEN reference_number IS NOT NULL THEN 1 ELSE 0 END)) as with_refs
FROM requests;

-- Show statistics
SELECT * FROM v_document_statistics;

-- ============================================================
-- End of Database Updates
-- ============================================================


-- -------------------- database_fix.sql --------------------

-- Database Fix for Attendance System
-- This SQL file fixes the missing document_status column and adds notification support
-- Run this file to fix the errors

-- ========================================
-- 1. Check and Add document_status column to requests table
-- ========================================

-- Add admin signature columns if they don't exist
ALTER TABLE requests
ADD COLUMN IF NOT EXISTS admin_signature VARCHAR(255) DEFAULT NULL AFTER e_signature;

ALTER TABLE requests
ADD COLUMN IF NOT EXISTS admin_signed_date DATETIME DEFAULT NULL AFTER admin_signature;

-- Add document_status column for tracking document signing workflow
ALTER TABLE requests
ADD COLUMN IF NOT EXISTS document_status ENUM('pending_signature', 'signed', 'returned') DEFAULT NULL AFTER admin_signed_date;

-- ========================================
-- 2. Add first_name and last_name to employees table
-- ========================================

ALTER TABLE employees 
ADD COLUMN IF NOT EXISTS first_name VARCHAR(100) DEFAULT NULL AFTER name;

ALTER TABLE employees
ADD COLUMN IF NOT EXISTS last_name VARCHAR(100) DEFAULT NULL AFTER first_name;

-- Update existing employee names (split full names)
UPDATE employees 
SET first_name = SUBSTRING_INDEX(name, ' ', 1),
    last_name = SUBSTRING_INDEX(name, ' ', -1)
WHERE first_name IS NULL AND name IS NOT NULL;

-- ========================================
-- 3. Ensure address field exists in employees table
-- ========================================

ALTER TABLE employees 
ADD COLUMN IF NOT EXISTS address TEXT DEFAULT NULL AFTER position;

-- ========================================
-- 4. Create document_views table for tracking
-- ========================================

CREATE TABLE IF NOT EXISTS document_views (
    id INT(11) AUTO_INCREMENT PRIMARY KEY,
    request_id INT(11) NOT NULL,
    viewer_id INT(11) NOT NULL,
    viewer_type ENUM('admin', 'employee') NOT NULL,
    view_date DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE,
    INDEX idx_request_id (request_id),
    INDEX idx_viewer (viewer_id, viewer_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ========================================
-- 5. Update admin_users table structure
-- ========================================

ALTER TABLE admin_users
ADD COLUMN IF NOT EXISTS first_name VARCHAR(100) DEFAULT NULL AFTER full_name;

ALTER TABLE admin_users
ADD COLUMN IF NOT EXISTS last_name VARCHAR(100) DEFAULT NULL AFTER first_name;

-- Update existing admin names
UPDATE admin_users 
SET first_name = SUBSTRING_INDEX(full_name, ' ', 1),
    last_name = SUBSTRING_INDEX(full_name, ' ', -1)
WHERE first_name IS NULL AND full_name IS NOT NULL;

-- ========================================
-- 6. Create notifications table (if not exists)
-- ========================================

CREATE TABLE IF NOT EXISTS notifications (
    id INT(11) AUTO_INCREMENT PRIMARY KEY,
    user_id INT(11) NOT NULL,
    user_type ENUM('admin', 'employee') NOT NULL DEFAULT 'employee',
    title VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    link VARCHAR(255) DEFAULT NULL,
    is_read TINYINT(1) DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user (user_id, user_type),
    INDEX idx_read (is_read),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ========================================
-- 7. Add indexes for better performance
-- ========================================

-- Index for faster request queries
ALTER TABLE requests
ADD INDEX IF NOT EXISTS idx_status (status);

ALTER TABLE requests
ADD INDEX IF NOT EXISTS idx_document_status (document_status);

ALTER TABLE requests
ADD INDEX IF NOT EXISTS idx_submitted_date (submitted_date);

-- ========================================
-- 8. Verify columns exist
-- ========================================

-- This will show all columns in requests table
-- SHOW COLUMNS FROM requests;

-- Success message
SELECT 'Database updates completed successfully!' AS status;
SELECT 'Please check if document_status column now exists in requests table' AS note;


-- -------------------- database_fix_connection_type.sql --------------------

-- Database Fix: Add connection_type column to device_config table
-- This fixes the "Undefined array key 'connection_type'" error
-- Run this SQL to update your database

-- ========================================
-- Add connection_type column to device_config table
-- ========================================

-- Add connection_type column with default value 'tcp'
ALTER TABLE device_config
ADD COLUMN IF NOT EXISTS connection_type ENUM('tcp', 'udp', 'wifi') DEFAULT 'tcp' 
AFTER device_port;

-- Update existing records to have 'tcp' as connection type
UPDATE device_config 
SET connection_type = 'tcp' 
WHERE connection_type IS NULL;

-- Success message
SELECT 'Database update completed successfully!' AS status;
SELECT 'connection_type column added to device_config table' AS note;


-- -------------------- database_updates_v1.3_zktech_enhancement.sql --------------------

-- ============================================================
-- Database Updates for Version 1.3
-- ZKTeco Device Enhancement: LAN/WAN Connectivity Support
-- ============================================================

-- Add connection_mode column to device_config
ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS connection_mode ENUM('lan', 'wan') DEFAULT 'lan' 
AFTER device_port
COMMENT 'Connection mode: LAN (local network) or WAN (internet)';

-- Add polling configuration columns
ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS auto_sync_enabled TINYINT(1) DEFAULT 0 
AFTER connection_status
COMMENT 'Enable/disable automatic polling';

ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS polling_interval INT DEFAULT 300 
AFTER auto_sync_enabled
COMMENT 'Polling interval in seconds (default: 300 = 5 minutes)';

ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS last_poll_time DATETIME DEFAULT NULL 
AFTER last_connection_test
COMMENT 'Timestamp of last polling attempt';

-- Add device location/description for better management
ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS device_location VARCHAR(200) DEFAULT NULL 
AFTER device_name
COMMENT 'Physical location or description of device';

-- Add connection timeout setting
ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS connection_timeout INT DEFAULT 5 
AFTER polling_interval
COMMENT 'Connection timeout in seconds';

-- Modify attendance_logs to store more device information
ALTER TABLE attendance_logs 
ADD COLUMN IF NOT EXISTS sync_source VARCHAR(50) DEFAULT 'manual' 
AFTER device_id
COMMENT 'Source of sync: manual, auto_poll, realtime';

ALTER TABLE attendance_logs 
ADD COLUMN IF NOT EXISTS raw_data TEXT DEFAULT NULL 
AFTER sync_source
COMMENT 'Raw data from device for debugging';

-- Update sync_logs table structure
ALTER TABLE sync_logs 
ADD COLUMN IF NOT EXISTS device_id INT DEFAULT NULL 
AFTER id;

ALTER TABLE sync_logs 
ADD COLUMN IF NOT EXISTS sync_type VARCHAR(50) DEFAULT 'manual' 
AFTER status
COMMENT 'Type of sync: manual, scheduled, auto_poll';

ALTER TABLE sync_logs 
ADD COLUMN IF NOT EXISTS total_records_processed INT DEFAULT 0 
AFTER records_synced;

ALTER TABLE sync_logs 
ADD COLUMN IF NOT EXISTS new_records INT DEFAULT 0 
AFTER total_records_processed;

ALTER TABLE sync_logs 
ADD COLUMN IF NOT EXISTS duplicate_records INT DEFAULT 0 
AFTER new_records;

-- Add indexes for better performance
ALTER TABLE sync_logs 
ADD INDEX IF NOT EXISTS idx_device_id (device_id);

ALTER TABLE sync_logs 
ADD INDEX IF NOT EXISTS idx_sync_type (sync_type);

ALTER TABLE attendance_logs 
ADD INDEX IF NOT EXISTS idx_sync_source (sync_source);

ALTER TABLE attendance_logs 
ADD INDEX IF NOT EXISTS idx_biometric_date (biometric_id, attendance_date);

-- Create device_connection_log table for connection history
CREATE TABLE IF NOT EXISTS device_connection_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_id INT NOT NULL,
    connection_type ENUM('test', 'sync', 'poll') NOT NULL,
    connection_mode ENUM('lan', 'wan') NOT NULL,
    connection_status ENUM('success', 'failed', 'timeout') NOT NULL,
    response_time INT DEFAULT NULL COMMENT 'Response time in milliseconds',
    error_message TEXT DEFAULT NULL,
    attempted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_device_id (device_id),
    INDEX idx_attempted_at (attempted_at),
    INDEX idx_connection_status (connection_status),
    FOREIGN KEY (device_id) REFERENCES device_config(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Track all device connection attempts';

-- Create device_sync_queue table for background polling
CREATE TABLE IF NOT EXISTS device_sync_queue (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_id INT NOT NULL,
    scheduled_time DATETIME NOT NULL,
    status ENUM('pending', 'processing', 'completed', 'failed') DEFAULT 'pending',
    started_at DATETIME DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    records_synced INT DEFAULT 0,
    error_message TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_device_id (device_id),
    INDEX idx_status (status),
    INDEX idx_scheduled_time (scheduled_time),
    FOREIGN KEY (device_id) REFERENCES device_config(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Queue for scheduled device syncs';

-- ============================================================
-- Create views for device monitoring
-- ============================================================

-- View: Device Health Summary
CREATE OR REPLACE VIEW v_device_health_summary AS
SELECT 
    dc.id,
    dc.device_name,
    dc.device_location,
    dc.device_ip,
    dc.device_port,
    dc.connection_mode,
    dc.is_active,
    dc.connection_status,
    dc.auto_sync_enabled,
    dc.polling_interval,
    dc.last_sync,
    dc.last_connection_test,
    dc.last_poll_time,
    COUNT(DISTINCT dcl.id) as total_connection_attempts,
    SUM(CASE WHEN dcl.connection_status = 'success' THEN 1 ELSE 0 END) as successful_connections,
    SUM(CASE WHEN dcl.connection_status = 'failed' THEN 1 ELSE 0 END) as failed_connections,
    AVG(CASE WHEN dcl.connection_status = 'success' THEN dcl.response_time ELSE NULL END) as avg_response_time,
    COUNT(DISTINCT al.employee_id) as total_employees,
    COUNT(al.id) as total_attendance_records,
    MAX(al.attendance_date) as latest_attendance_date
FROM device_config dc
LEFT JOIN device_connection_log dcl ON dc.id = dcl.device_id 
    AND dcl.attempted_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
LEFT JOIN attendance_logs al ON dc.id = al.device_id
GROUP BY 
    dc.id, dc.device_name, dc.device_location, dc.device_ip, dc.device_port, 
    dc.connection_mode, dc.is_active, dc.connection_status, dc.auto_sync_enabled, 
    dc.polling_interval, dc.last_sync, dc.last_connection_test, dc.last_poll_time;

-- View: Sync Performance Statistics
CREATE OR REPLACE VIEW v_sync_performance AS
SELECT 
    dc.id as device_id,
    dc.device_name,
    dc.connection_mode,
    COUNT(sl.id) as total_syncs,
    SUM(sl.records_synced) as total_records_synced,
    AVG(sl.records_synced) as avg_records_per_sync,
    SUM(CASE WHEN sl.status = 'success' THEN 1 ELSE 0 END) as successful_syncs,
    SUM(CASE WHEN sl.status = 'failed' THEN 1 ELSE 0 END) as failed_syncs,
    MAX(sl.sync_time) as last_sync_time,
    DATE(sl.sync_time) as sync_date
FROM device_config dc
LEFT JOIN sync_logs sl ON dc.id = sl.device_id
WHERE sl.sync_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)
GROUP BY dc.id, dc.device_name, dc.connection_mode, DATE(sl.sync_time)
ORDER BY sync_date DESC;

-- ============================================================
-- Stored Procedures
-- ============================================================

-- Procedure: Clean old connection logs (keep last 30 days)

-- ============================================================
-- Initial data updates
-- ============================================================

-- Set default connection mode for existing devices
UPDATE device_config 
SET connection_mode = 'lan' 
WHERE connection_mode IS NULL;

-- Set default polling interval
UPDATE device_config 
SET polling_interval = 300 
WHERE polling_interval IS NULL OR polling_interval = 0;

-- Set default connection timeout
UPDATE device_config 
SET connection_timeout = 5 
WHERE connection_timeout IS NULL OR connection_timeout = 0;

-- ============================================================
-- Event Scheduler for Auto-Polling (Optional - requires event scheduler enabled)
-- ============================================================

-- Enable event scheduler (if not already enabled)
-- SET GLOBAL event_scheduler = ON;

-- Create event for automatic polling

-- ============================================================
-- Indexes optimization
-- ============================================================

-- Add composite indexes for common queries
ALTER TABLE device_config 
ADD INDEX IF NOT EXISTS idx_active_mode (is_active, connection_mode);

ALTER TABLE device_config 
ADD INDEX IF NOT EXISTS idx_auto_sync (auto_sync_enabled, is_active);

-- ============================================================
-- Completion summary
-- ============================================================

SELECT 'Database updates for v1.3 (ZKTeco Enhancement) completed successfully!' as message;

-- Display device summary
SELECT 
    COUNT(*) as total_devices,
    SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_devices,
    SUM(CASE WHEN connection_mode = 'lan' THEN 1 ELSE 0 END) as lan_devices,
    SUM(CASE WHEN connection_mode = 'wan' THEN 1 ELSE 0 END) as wan_devices,
    SUM(CASE WHEN auto_sync_enabled = 1 THEN 1 ELSE 0 END) as auto_sync_devices
FROM device_config;

-- ============================================================
-- End of Database Updates
-- ============================================================


-- -------------------- database_updates_v2.sql --------------------

-- Additional Database Updates for Enhanced System
-- Run this SQL to update your existing database

-- 1. Update employees table - add first_name and last_name columns
ALTER TABLE employees 
ADD COLUMN first_name VARCHAR(100) DEFAULT NULL AFTER name,
ADD COLUMN last_name VARCHAR(100) DEFAULT NULL AFTER first_name;

-- 2. Update existing employee names (split full names if needed)
-- This is a one-time migration script
UPDATE employees 
SET first_name = SUBSTRING_INDEX(name, ' ', 1),
    last_name = SUBSTRING_INDEX(name, ' ', -1)
WHERE first_name IS NULL;

-- 3. Ensure address field exists (if not already added)
ALTER TABLE employees 
ADD COLUMN IF NOT EXISTS address TEXT DEFAULT NULL AFTER position;

-- 4. Add document signing status to requests table
ALTER TABLE requests
ADD COLUMN admin_signature VARCHAR(255) DEFAULT NULL AFTER e_signature,
ADD COLUMN admin_signed_date DATETIME DEFAULT NULL AFTER admin_signature,
ADD COLUMN document_status ENUM('pending_signature', 'signed', 'returned') DEFAULT NULL AFTER admin_signed_date;

-- 5. Create document_views table to track who viewed what
CREATE TABLE IF NOT EXISTS document_views (
    id INT(11) AUTO_INCREMENT PRIMARY KEY,
    request_id INT(11) NOT NULL,
    viewer_id INT(11) NOT NULL,
    viewer_type ENUM('admin', 'employee') NOT NULL,
    view_date DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE,
    INDEX idx_request_id (request_id),
    INDEX idx_viewer (viewer_id, viewer_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 6. Update admin_users table to include first_name and last_name
ALTER TABLE admin_users
ADD COLUMN IF NOT EXISTS first_name VARCHAR(100) DEFAULT NULL AFTER full_name,
ADD COLUMN IF NOT EXISTS last_name VARCHAR(100) DEFAULT NULL AFTER first_name;

-- Update existing admin names
UPDATE admin_users 
SET first_name = SUBSTRING_INDEX(full_name, ' ', 1),
    last_name = SUBSTRING_INDEX(full_name, ' ', -1)
WHERE first_name IS NULL;


-- -------------------- database_schema_complete.sql --------------------

-- ============================================================
-- COMPLETE DATABASE SCHEMA FOR BIOMETRIC ATTENDANCE SYSTEM
-- ZKTeco K30 Integration with Remote Enrollment
-- Version: 2.0
-- ============================================================

-- Existing tables enhancement + New tables for complete biometric system

-- ============================================================
-- 1. BIOMETRIC TEMPLATES TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS biometric_templates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id VARCHAR(50) NOT NULL,
    biometric_id INT NOT NULL UNIQUE,
    finger_index TINYINT NOT NULL COMMENT '0-9 representing which finger',
    template_data BLOB NOT NULL COMMENT 'Encrypted fingerprint template',
    template_format VARCHAR(20) DEFAULT 'zkteco_v10' COMMENT 'Template format version',
    encryption_key_version INT DEFAULT 1 COMMENT 'Encryption key version for rotation',
    quality_score TINYINT DEFAULT NULL COMMENT '0-100, template quality score',
    enrolled_by INT NOT NULL COMMENT 'User ID who enrolled',
    enrollment_method ENUM('device', 'scanner', 'remote') DEFAULT 'device',
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    last_verified_at TIMESTAMP NULL DEFAULT NULL,
    
    INDEX idx_employee_id (employee_id),
    INDEX idx_biometric_id (biometric_id),
    INDEX idx_is_active (is_active),
    INDEX idx_created_at (created_at),
    
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE,
    
    UNIQUE KEY unique_employee_finger (employee_id, finger_index)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Encrypted biometric fingerprint templates';

-- ============================================================
-- 2. DEVICE SYNC QUEUE TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS device_sync_queue (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_id INT NOT NULL,
    employee_id VARCHAR(50) NOT NULL,
    biometric_id INT NOT NULL,
    operation_type ENUM('add', 'update', 'delete') NOT NULL,
    command_payload TEXT NOT NULL COMMENT 'Serialized command data',
    priority TINYINT DEFAULT 5 COMMENT '1-10, higher = more urgent',
    status ENUM('pending', 'processing', 'success', 'failed', 'cancelled') DEFAULT 'pending',
    retry_count INT DEFAULT 0,
    max_retries INT DEFAULT 5,
    last_error TEXT DEFAULT NULL,
    queued_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    processed_at TIMESTAMP NULL DEFAULT NULL,
    completed_at TIMESTAMP NULL DEFAULT NULL,
    
    INDEX idx_status (status),
    INDEX idx_device_id (device_id),
    INDEX idx_priority (priority),
    INDEX idx_queued_at (queued_at),
    INDEX idx_operation_type (operation_type),
    
    FOREIGN KEY (device_id) REFERENCES device_config(id) ON DELETE CASCADE,
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Queue for device synchronization operations';

-- ============================================================
-- 3. ENROLLMENT AUDIT LOGS TABLE (Enhanced)
-- ============================================================
CREATE TABLE IF NOT EXISTS enrollment_audit_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id VARCHAR(50) NOT NULL,
    biometric_id INT NOT NULL,
    operation ENUM('create', 'update', 'delete', 'push', 'pull', 'verify') NOT NULL,
    operation_details TEXT DEFAULT NULL COMMENT 'JSON data with operation specifics',
    device_id INT DEFAULT NULL,
    performed_by INT NOT NULL COMMENT 'User ID',
    ip_address VARCHAR(45) DEFAULT NULL,
    user_agent TEXT DEFAULT NULL,
    status ENUM('initiated', 'in_progress', 'success', 'failed', 'rolled_back') NOT NULL,
    error_message TEXT DEFAULT NULL,
    timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    
    INDEX idx_employee_id (employee_id),
    INDEX idx_operation (operation),
    INDEX idx_status (status),
    INDEX idx_timestamp (timestamp),
    INDEX idx_performed_by (performed_by),
    
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE,
    FOREIGN KEY (device_id) REFERENCES device_config(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Complete audit trail for biometric operations';

-- ============================================================
-- 4. DEVICE FINGERPRINT SYNC STATUS TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS device_fingerprint_sync (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_id INT NOT NULL,
    employee_id VARCHAR(50) NOT NULL,
    biometric_id INT NOT NULL,
    template_id INT NOT NULL COMMENT 'Reference to biometric_templates.id',
    sync_status ENUM('pending', 'synced', 'failed', 'out_of_sync') DEFAULT 'pending',
    last_sync_at TIMESTAMP NULL DEFAULT NULL,
    sync_attempts INT DEFAULT 0,
    last_error TEXT DEFAULT NULL,
    checksum VARCHAR(64) DEFAULT NULL COMMENT 'Template checksum for verification',
    
    INDEX idx_device_id (device_id),
    INDEX idx_employee_id (employee_id),
    INDEX idx_sync_status (sync_status),
    INDEX idx_last_sync_at (last_sync_at),
    
    UNIQUE KEY unique_device_employee (device_id, employee_id),
    
    FOREIGN KEY (device_id) REFERENCES device_config(id) ON DELETE CASCADE,
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE,
    FOREIGN KEY (template_id) REFERENCES biometric_templates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Track fingerprint sync status per device';

-- ============================================================
-- 5. ENROLLMENT SESSIONS TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS enrollment_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_token VARCHAR(64) NOT NULL UNIQUE,
    employee_id VARCHAR(50) NOT NULL,
    biometric_id INT NOT NULL,
    enrollment_method ENUM('device', 'scanner', 'remote') NOT NULL,
    device_id INT DEFAULT NULL,
    scanner_id VARCHAR(100) DEFAULT NULL,
    status ENUM('initiated', 'scanning', 'captured', 'processing', 'completed', 'failed', 'expired') DEFAULT 'initiated',
    fingers_captured JSON DEFAULT NULL COMMENT 'Array of captured finger indices',
    session_data JSON DEFAULT NULL COMMENT 'Additional session metadata',
    expires_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    completed_at TIMESTAMP NULL DEFAULT NULL,
    
    INDEX idx_session_token (session_token),
    INDEX idx_employee_id (employee_id),
    INDEX idx_status (status),
    INDEX idx_expires_at (expires_at),
    
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE,
    FOREIGN KEY (device_id) REFERENCES device_config(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Track enrollment sessions for multi-step enrollment';

-- ============================================================
-- 6. DATA PRIVACY COMPLIANCE TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS biometric_consent (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id VARCHAR(50) NOT NULL,
    consent_type ENUM('collection', 'storage', 'processing', 'sharing') NOT NULL,
    consent_given TINYINT(1) NOT NULL DEFAULT 0,
    consent_text TEXT NOT NULL COMMENT 'Full consent statement',
    purpose VARCHAR(500) NOT NULL COMMENT 'Purpose of biometric collection',
    consent_given_at TIMESTAMP NULL DEFAULT NULL,
    consent_withdrawn_at TIMESTAMP NULL DEFAULT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    digital_signature TEXT DEFAULT NULL COMMENT 'Base64 encoded signature',
    witnessed_by INT DEFAULT NULL COMMENT 'User ID of witness (if applicable)',
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    
    INDEX idx_employee_id (employee_id),
    INDEX idx_consent_type (consent_type),
    INDEX idx_is_active (is_active),
    
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='PH Data Privacy Act compliance - consent management';

-- ============================================================
-- 7. DATA RETENTION POLICY TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS biometric_retention_policy (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id VARCHAR(50) NOT NULL,
    biometric_id INT NOT NULL,
    retention_period_days INT DEFAULT 2555 COMMENT 'Default 7 years',
    retention_start_date DATE NOT NULL,
    retention_end_date DATE NOT NULL,
    deletion_scheduled TINYINT(1) DEFAULT 0,
    scheduled_deletion_date DATE DEFAULT NULL,
    deletion_reason TEXT DEFAULT NULL,
    deleted_at TIMESTAMP NULL DEFAULT NULL,
    deleted_by INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    
    INDEX idx_employee_id (employee_id),
    INDEX idx_retention_end_date (retention_end_date),
    INDEX idx_deletion_scheduled (deletion_scheduled),
    INDEX idx_scheduled_deletion_date (scheduled_deletion_date),
    
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Data retention and deletion scheduling';

-- ============================================================
-- 8. ENCRYPTION KEYS MANAGEMENT TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS encryption_keys (
    id INT AUTO_INCREMENT PRIMARY KEY,
    key_version INT NOT NULL UNIQUE,
    key_purpose ENUM('biometric_template', 'pii_data', 'communication') NOT NULL,
    key_hash VARCHAR(128) NOT NULL COMMENT 'SHA-512 hash of the key (not the key itself)',
    algorithm VARCHAR(50) DEFAULT 'AES-256-GCM',
    is_active TINYINT(1) DEFAULT 1,
    activated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    deactivated_at TIMESTAMP NULL DEFAULT NULL,
    rotation_due_date DATE NOT NULL COMMENT 'Next key rotation date',
    created_by INT NOT NULL,
    
    INDEX idx_key_version (key_version),
    INDEX idx_is_active (is_active),
    INDEX idx_key_purpose (key_purpose)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Encryption key version tracking (NOT storing actual keys)';

-- ============================================================
-- 9. DEVICE CAPABILITIES TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS device_capabilities (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_id INT NOT NULL,
    supports_fingerprint TINYINT(1) DEFAULT 1,
    supports_face TINYINT(1) DEFAULT 0,
    supports_card TINYINT(1) DEFAULT 0,
    supports_password TINYINT(1) DEFAULT 1,
    max_users INT DEFAULT 3000,
    max_fingerprints INT DEFAULT 9000,
    max_faces INT DEFAULT 3000,
    max_cards INT DEFAULT 3000,
    max_logs INT DEFAULT 100000,
    template_algorithm VARCHAR(50) DEFAULT 'ZKFinger10',
    firmware_version VARCHAR(50) DEFAULT NULL,
    device_model VARCHAR(50) DEFAULT 'K30',
    last_capability_check TIMESTAMP NULL DEFAULT NULL,
    
    UNIQUE KEY unique_device_id (device_id),
    
    FOREIGN KEY (device_id) REFERENCES device_config(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Device capabilities and limitations';

-- ============================================================
-- 10. SYSTEM CONFIGURATION TABLE
-- ============================================================
CREATE TABLE IF NOT EXISTS system_config (
    id INT AUTO_INCREMENT PRIMARY KEY,
    config_key VARCHAR(100) NOT NULL UNIQUE,
    config_value TEXT NOT NULL,
    config_type ENUM('string', 'integer', 'boolean', 'json', 'encrypted') DEFAULT 'string',
    config_category VARCHAR(50) DEFAULT 'general',
    description TEXT DEFAULT NULL,
    is_editable TINYINT(1) DEFAULT 1,
    updated_by INT DEFAULT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    
    INDEX idx_config_category (config_category),
    INDEX idx_config_key (config_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='System-wide configuration settings';

-- ============================================================
-- INSERT DEFAULT SYSTEM CONFIGURATIONS
-- ============================================================
INSERT INTO system_config (config_key, config_value, config_type, config_category, description, is_editable) VALUES
('biometric_consent_required', '1', 'boolean', 'compliance', 'Require explicit consent before enrollment', 1),
('biometric_retention_days', '2555', 'integer', 'compliance', 'Default retention period (7 years)', 1),
('auto_delete_on_termination', '0', 'boolean', 'compliance', 'Automatically delete biometric data on employee termination', 1),
('encryption_algorithm', 'AES-256-GCM', 'string', 'security', 'Encryption algorithm for biometric templates', 0),
('key_rotation_days', '90', 'integer', 'security', 'Encryption key rotation period', 1),
('max_enrollment_attempts', '3', 'integer', 'enrollment', 'Maximum enrollment attempts before requiring admin intervention', 1),
('min_template_quality', '60', 'integer', 'enrollment', 'Minimum acceptable template quality score (0-100)', 1),
('sync_retry_max', '5', 'integer', 'device_sync', 'Maximum retry attempts for device sync operations', 1),
('sync_retry_delay', '60', 'integer', 'device_sync', 'Delay in seconds between sync retries', 1),
('device_connection_timeout', '5', 'integer', 'device_sync', 'Device connection timeout in seconds', 1),
('enable_audit_logging', '1', 'boolean', 'security', 'Enable comprehensive audit logging', 0),
('device_service_url', 'http://localhost:5000', 'string', 'integration', 'Device service API endpoint', 1),
('device_service_auth_token', '', 'encrypted', 'integration', 'Authentication token for device service', 1)
ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP;

-- ============================================================
-- ENHANCE EXISTING TABLES
-- ============================================================

-- Add columns to employees table if not exist
ALTER TABLE employees 
ADD COLUMN IF NOT EXISTS biometric_consent_given TINYINT(1) DEFAULT 0 
AFTER biometric_enrolled
COMMENT 'Whether employee has given consent for biometric collection';

ALTER TABLE employees 
ADD COLUMN IF NOT EXISTS biometric_consent_date TIMESTAMP NULL DEFAULT NULL 
AFTER biometric_consent_given
COMMENT 'Date when consent was given';

ALTER TABLE employees 
ADD COLUMN IF NOT EXISTS termination_date DATE NULL DEFAULT NULL
AFTER is_active
COMMENT 'Employee termination date for retention policy';

-- Add columns to device_config table if not exist
ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS supports_remote_enrollment TINYINT(1) DEFAULT 1 
AFTER connection_timeout
COMMENT 'Whether device supports remote biometric enrollment';

ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS device_serial_number VARCHAR(100) DEFAULT NULL 
AFTER device_model
COMMENT 'Unique device serial number';

ALTER TABLE device_config 
ADD COLUMN IF NOT EXISTS last_maintenance_date DATE DEFAULT NULL
AFTER last_poll_time
COMMENT 'Last maintenance/service date';

-- Enhance attendance_logs table
ALTER TABLE attendance_logs 
ADD COLUMN IF NOT EXISTS verification_quality TINYINT DEFAULT NULL 
AFTER verify_type
COMMENT 'Quality score of the verification (0-100)';

ALTER TABLE attendance_logs 
ADD COLUMN IF NOT EXISTS device_timestamp TIMESTAMP NULL DEFAULT NULL 
AFTER attendance_date
COMMENT 'Original timestamp from device (may differ from server time)';

-- ============================================================
-- CREATE VIEWS FOR REPORTING
-- ============================================================

-- View: Enrollment Status per Employee
CREATE OR REPLACE VIEW v_enrollment_status AS
SELECT 
    e.id,
    e.employee_id,
    e.name,
    e.email,
    e.department_id,
    d.department_name,
    e.biometric_id,
    e.biometric_enrolled,
    e.biometric_consent_given,
    e.biometric_consent_date,
    COUNT(DISTINCT bt.id) as template_count,
    COUNT(DISTINCT dfs.device_id) as synced_device_count,
    MAX(bt.created_at) as last_enrollment_date,
    MAX(dfs.last_sync_at) as last_sync_date
FROM employees e
LEFT JOIN departments d ON e.department_id = d.id
LEFT JOIN biometric_templates bt ON e.employee_id = bt.employee_id AND bt.is_active = 1
LEFT JOIN device_fingerprint_sync dfs ON e.employee_id = dfs.employee_id AND dfs.sync_status = 'synced'
WHERE e.is_active = 1
GROUP BY e.id, e.employee_id, e.name, e.email, e.department_id, d.department_name, 
         e.biometric_id, e.biometric_enrolled, e.biometric_consent_given, e.biometric_consent_date;

-- View: Device Sync Queue Status
CREATE OR REPLACE VIEW v_device_sync_queue_status AS
SELECT 
    dc.id as device_id,
    dc.device_name,
    dc.device_ip,
    dc.is_active as device_active,
    COUNT(CASE WHEN dsq.status = 'pending' THEN 1 END) as pending_operations,
    COUNT(CASE WHEN dsq.status = 'processing' THEN 1 END) as processing_operations,
    COUNT(CASE WHEN dsq.status = 'failed' THEN 1 END) as failed_operations,
    COUNT(CASE WHEN dsq.status = 'success' THEN 1 END) as completed_operations,
    MAX(dsq.queued_at) as last_queue_time,
    MAX(dsq.completed_at) as last_completion_time
FROM device_config dc
LEFT JOIN device_sync_queue dsq ON dc.id = dsq.device_id
WHERE dc.is_active = 1
GROUP BY dc.id, dc.device_name, dc.device_ip, dc.is_active;

-- View: Biometric Compliance Dashboard
CREATE OR REPLACE VIEW v_biometric_compliance AS
SELECT 
    COUNT(DISTINCT e.id) as total_employees,
    COUNT(DISTINCT CASE WHEN e.biometric_consent_given = 1 THEN e.id END) as with_consent,
    COUNT(DISTINCT CASE WHEN e.biometric_enrolled = 1 THEN e.id END) as enrolled_employees,
    COUNT(DISTINCT bt.id) as total_templates,
    COUNT(DISTINCT CASE WHEN brp.deletion_scheduled = 1 THEN e.id END) as scheduled_deletions,
    AVG(bt.quality_score) as avg_template_quality
FROM employees e
LEFT JOIN biometric_templates bt ON e.employee_id = bt.employee_id AND bt.is_active = 1
LEFT JOIN biometric_retention_policy brp ON e.employee_id = brp.employee_id
WHERE e.is_active = 1;

-- ============================================================
-- CREATE INDEXES FOR PERFORMANCE
-- ============================================================

-- Optimize employee lookups
ALTER TABLE employees ADD INDEX IF NOT EXISTS idx_biometric_enrolled (biometric_enrolled);
ALTER TABLE employees ADD INDEX IF NOT EXISTS idx_biometric_consent (biometric_consent_given);
ALTER TABLE employees ADD INDEX IF NOT EXISTS idx_termination_date (termination_date);

-- Optimize template operations
ALTER TABLE biometric_templates ADD INDEX IF NOT EXISTS idx_enrollment_method (enrollment_method);
ALTER TABLE biometric_templates ADD INDEX IF NOT EXISTS idx_quality_score (quality_score);

-- Optimize queue processing
ALTER TABLE device_sync_queue ADD INDEX IF NOT EXISTS idx_status_priority (status, priority, queued_at);

-- ============================================================
-- CREATE STORED PROCEDURES
-- ============================================================


-- ============================================================
-- CREATE TRIGGERS
-- ============================================================


-- ============================================================
-- GRANT PERMISSIONS (Adjust as needed)
-- ============================================================
-- GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_system.* TO 'attendance_user'@'localhost';
-- GRANT EXECUTE ON PROCEDURE attendance_system.sp_* TO 'attendance_user'@'localhost';

-- ============================================================
-- END OF SCHEMA
-- ============================================================
