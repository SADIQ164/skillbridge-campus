<?php
/**
 * SkillBridge Campus - MySQLi Database Connection & Transaction Helpers
 *
 * Requirements:
 * - PHP 8.0+ with the mysqli extension enabled.
 * - MySQL Native Driver (mysqlnd) is REQUIRED for mysqli_stmt::get_result(),
 *   which is enabled by default in PHP 8 and standard XAMPP distributions.
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/**
 * Return a shared MySQLi connection instance configured for UTF-8mb4.
 */
function db(): mysqli
{
    static $conn = null;

    if ($conn instanceof mysqli) {
        return $conn;
    }

    if (!extension_loaded('mysqli')) {
        throw new RuntimeException('The PHP mysqli extension is required.');
    }

    if (!function_exists('mysqli_fetch_all')) {
        throw new RuntimeException('The PHP MySQL Native Driver (mysqlnd) is required for get_result().');
    }

    try {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
        $conn->set_charset('utf8mb4');
        return $conn;
    } catch (mysqli_sql_exception $e) {
        error_log('[SkillBridge DB Connection Error] ' . $e->getMessage());
        if (APP_ENV !== 'production') {
            throw new RuntimeException('Database connection failed. Check DB configuration and MySQL service status.', 0, $e);
        }
        http_response_code(500);
        exit('A database connection error occurred. Please try again later.');
    }
}

/**
 * Execute a callback inside an atomic MySQL transaction.
 *
 * @template T
 * @param callable(mysqli): T $callback
 * @return T
 */
function db_transaction(callable $callback): mixed
{
    $conn = db();
    $conn->begin_transaction();

    try {
        $result = $callback($conn);
        $conn->commit();
        return $result;
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackEx) {
            error_log('[SkillBridge DB Rollback Error] ' . $rollbackEx->getMessage());
        }
        throw $e;
    }
}

/**
 * Prepare, validate, bind parameters, execute, and return the mysqli_stmt.
 * Caller is responsible for closing the returned mysqli_stmt.
 *
 * @param array<int, mixed> $params
 */
function db_exec(mysqli $conn, string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $paramCount = count($params);
    $typeLength = strlen($types);

    if ($typeLength !== $paramCount) {
        throw new InvalidArgumentException(
            sprintf('Prepared statement type/parameter count mismatch: %d type(s) vs %d parameter(s).', $typeLength, $paramCount)
        );
    }

    if ($types !== '' && preg_match('/^[idsb]+$/', $types) !== 1) {
        throw new InvalidArgumentException('Prepared statement types may only contain i, d, s, or b.');
    }

    $stmt = $conn->prepare($sql);
    if (!$stmt instanceof mysqli_stmt) {
        throw new RuntimeException('Failed to prepare SQL statement.');
    }

    try {
        if ($types !== '' && $paramCount > 0) {
            $bindValues = array_values($params);
            $stmt->bind_param($types, ...$bindValues);
        }
        $stmt->execute();
        return $stmt;
    } catch (Throwable $e) {
        $stmt->close();
        error_log('[SkillBridge DB Query Error] ' . $e->getMessage());
        throw $e;
    }
}

/**
 * Fetch a single associative row or null. Always closes the statement.
 * Requires mysqlnd for mysqli_stmt::get_result().
 *
 * @param array<int, mixed> $params
 * @return array<string, mixed>|null
 */
function db_fetch_one(mysqli $conn, string $sql, string $types = '', array $params = []): ?array
{
    $stmt = db_exec($conn, $sql, $types, $params);
    try {
        $result = $stmt->get_result();
        if ($result === false) {
            return null;
        }
        $row = $result->fetch_assoc();
        $result->free();
        return $row ?: null;
    } finally {
        $stmt->close();
    }
}

/**
 * Fetch all matching associative rows. Always closes the statement.
 * Requires mysqlnd for mysqli_stmt::get_result().
 *
 * @param array<int, mixed> $params
 * @return array<int, array<string, mixed>>
 */
function db_fetch_all(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = db_exec($conn, $sql, $types, $params);
    try {
        $result = $stmt->get_result();
        if ($result === false) {
            return [];
        }
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
        return $rows;
    } finally {
        $stmt->close();
    }
}
