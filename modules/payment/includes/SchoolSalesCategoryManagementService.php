<?php
declare(strict_types=1);

final class SchoolSalesCategoryException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}

/**
 * SS-BR-01: Flexible, non-hardcoded School Sales product category management (Accounting Admin owned).
 * Categories are never restricted to Uniforms, Books, or School Supplies.
 * Deactivation preserves historical catalog and transaction references.
 */
final class SchoolSalesCategoryManagementService
{
    public function __construct(private readonly PDO $pdo) {}

    public function listCategories(bool $activeOnly = false): array
    {
        $sql = 'SELECT sale_category_id, category_code, category_name, sort_order, status, created_by, updated_by, created_at, updated_at
                FROM school_sale_categories'
            . ($activeOnly ? " WHERE status = 'Active'" : '')
            . ' ORDER BY sort_order ASC, category_name ASC, sale_category_id ASC';
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createCategory(string $categoryCode, string $categoryName, int $sortOrder, int $adminId): array
    {
        $code = strtoupper(trim($categoryCode));
        $name = trim($categoryName);
        if ($adminId <= 0) throw new SchoolSalesCategoryException('ACTOR_INVALID', 'Valid Accounting Admin actor required.', 403);
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,59}$/', $code)) {
            throw new SchoolSalesCategoryException('CATEGORY_CODE_INVALID', 'Category code must be 2–60 uppercase letters, digits, underscores, or hyphens.');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new SchoolSalesCategoryException('CATEGORY_NAME_INVALID', 'Category name must be 1 to 120 characters.');
        }
        if ($sortOrder < 0 || $sortOrder > 65535) {
            throw new SchoolSalesCategoryException('SORT_ORDER_INVALID', 'Sort order must be between 0 and 65535.');
        }

        $dup = $this->pdo->prepare('SELECT sale_category_id FROM school_sale_categories WHERE category_code = ? OR LOWER(TRIM(category_name)) = LOWER(?) LIMIT 1');
        $dup->execute([$code, $name]);
        if ($dup->fetchColumn()) {
            throw new SchoolSalesCategoryException('CATEGORY_DUPLICATE', 'A category with that code or name already exists.', 409);
        }

        $q = $this->pdo->prepare("INSERT INTO school_sale_categories (category_code, category_name, sort_order, status, created_by, updated_by) VALUES (?, ?, ?, 'Active', ?, ?)");
        $q->execute([$code, $name, $sortOrder, $adminId, $adminId]);
        return $this->getCategory((int)$this->pdo->lastInsertId());
    }

    public function renameCategory(int $categoryId, string $newName, ?int $sortOrder, int $adminId): array
    {
        $name = trim($newName);
        if ($categoryId <= 0 || $adminId <= 0) throw new SchoolSalesCategoryException('VALIDATION_FAILED', 'Valid category and admin required.');
        if ($name === '' || mb_strlen($name) > 120) {
            throw new SchoolSalesCategoryException('CATEGORY_NAME_INVALID', 'Category name must be 1 to 120 characters.');
        }
        $existing = $this->getCategory($categoryId);
        $dup = $this->pdo->prepare('SELECT sale_category_id FROM school_sale_categories WHERE LOWER(TRIM(category_name)) = LOWER(?) AND sale_category_id <> ? LIMIT 1');
        $dup->execute([$name, $categoryId]);
        if ($dup->fetchColumn()) {
            throw new SchoolSalesCategoryException('CATEGORY_DUPLICATE', 'Another category already uses that name.', 409);
        }
        $order = $sortOrder !== null ? $sortOrder : (int)$existing['sort_order'];
        if ($order < 0 || $order > 65535) throw new SchoolSalesCategoryException('SORT_ORDER_INVALID', 'Sort order must be between 0 and 65535.');

        $this->pdo->prepare('UPDATE school_sale_categories SET category_name = ?, sort_order = ?, updated_by = ? WHERE sale_category_id = ?')
            ->execute([$name, $order, $adminId, $categoryId]);
        return $this->getCategory($categoryId);
    }

    public function setCategoryStatus(int $categoryId, string $status, int $adminId): array
    {
        if ($categoryId <= 0 || $adminId <= 0) throw new SchoolSalesCategoryException('VALIDATION_FAILED', 'Valid category and admin required.');
        if (!in_array($status, ['Active', 'Inactive'], true)) {
            throw new SchoolSalesCategoryException('CATEGORY_STATUS_INVALID', 'Status must be Active or Inactive.');
        }
        $this->getCategory($categoryId);
        $this->pdo->prepare('UPDATE school_sale_categories SET status = ?, updated_by = ? WHERE sale_category_id = ?')
            ->execute([$status, $adminId, $categoryId]);
        return $this->getCategory($categoryId);
    }

    public function getCategory(int $categoryId): array
    {
        $q = $this->pdo->prepare('SELECT sale_category_id, category_code, category_name, sort_order, status, created_by, updated_by, created_at, updated_at FROM school_sale_categories WHERE sale_category_id = ?');
        $q->execute([$categoryId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new SchoolSalesCategoryException('CATEGORY_NOT_FOUND', 'School Sales category not found.', 404);
        return $row;
    }
}
