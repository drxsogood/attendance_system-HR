<?php
class Database {
    private $host = 'localhost';
    private $db_name = 'attendance_system';
    private $username = 'root';
    private $password = '';
    private $conn;

    public function connect() {
        $this->conn = null;

        try {
            $this->conn = new PDO(
                'mysql:host=' . $this->host . ';dbname=' . $this->db_name,
                $this->username,
                $this->password
            );
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $this->conn->exec("SET NAMES utf8mb4");
        } catch(PDOException $e) {
            // Log error instead of echoing (which breaks JSON responses)
            error_log('Database Connection Error: ' . $e->getMessage());
            // Return null so calling code can handle the error
        }

        return $this->conn;
    }
}
?>