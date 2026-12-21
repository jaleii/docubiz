<?php
declare(strict_types=1);

/**
 * Per-account access policy. The login role is used ONLY to distinguish
 * administrators from ordinary accounts; ordinary users have explicit grants.
 */
final class DbzAccess
{
    private const COMMON = ['dashboard', 'messages', 'projects', 'calendar', 'settings', 'polls', 'own_events', 'own_tasks'];
    private const ADMIN_ONLY = ['manage_permissions'];
    private const REQUIREMENTS = [
        'inventory' => ['inventory_view', 'inventory_manage'],
        'inventory_manage' => ['inventory_manage'],
        'documents' => ['documents'],
        'finances' => ['finances'],
        'staff' => ['staff'],
        'projects_manage' => ['projects_manage'],
        'project_download' => ['projects_manage'],
    ];

    private int $userId;
    private bool $admin;
    private array $grants;

    public function __construct(int $userId, bool $admin, array $grants)
    {
        $this->userId = $userId;
        $this->admin = $admin;
        $this->grants = array_fill_keys(array_intersect($grants, array_keys(dbzAssignableNodes())), true);
    }

    public function userId(): int { return $this->userId; }
    public function isAdmin(): bool { return $this->admin; }
    public function label(): string { return $this->admin ? 'Admin Staff' : 'User'; }

    public function can(string $permission): bool
    {
        if (in_array($permission, self::COMMON, true)) return true;
        if (in_array($permission, self::ADMIN_ONLY, true)) return $this->admin;
        if (!isset(self::REQUIREMENTS[$permission])) return false;
        if ($this->admin) return true;
        foreach (self::REQUIREMENTS[$permission] as $node) {
            if (isset($this->grants[$node])) return true;
        }
        return false;
    }
}

/** Stable machine keys; only these permissions may be granted by the UI. */
function dbzAssignableNodes(): array
{
    return [
        'inventory_manage' => ['label' => 'Inventory', 'description' => 'View, add, edit and delete inventory; manage rental inventory links.'],
        'inventory_view' => ['label' => 'Inventory (view only)', 'description' => 'View stock and rental availability without editing. Not required if Inventory is selected.'],
        'documents' => ['label' => 'Documents', 'description' => 'Upload, view and download permitted files; delete own uploads.'],
        'finances' => ['label' => 'Finances', 'description' => 'View, create, edit, delete and export shared finance records.'],
        'staff' => ['label' => 'Staff Management', 'description' => 'Manage staff records, but not login accounts or their permissions.'],
        'projects_manage' => ['label' => 'Manage Projects', 'description' => 'Create, edit and delete projects; download agreements and quotations.'],
    ];
}

function dbzCan(DbzAccess $access, string $permission): bool
{
    return $access->can($permission);
}

function dbzReject(int $status, string $message, bool $json = false): void
{
    http_response_code($status);
    header('Cache-Control: private, no-store');
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Docubiz — Access denied</title><body style="font-family:Arial,sans-serif;padding:32px;color:#122b49"><h2>'
            . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</h2><p><a href="dashboard.php">Return to Dashboard</a></p></body></html>';
    }
    exit;
}

/** Resolve authorization using the current database state, once per request.
 * A single query observes the account and its grants consistently.
 * No permission is accepted from a client request or stored in the session.
 */
function dbzAuthorize(mysqli $conn, string $permission, bool $json = false): DbzAccess
{
    header('Cache-Control: private, no-store');
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if ($uid <= 0) {
        if ($json) dbzReject(401, 'Please sign in.', true);
        header('Location: login.php');
        exit;
    }

    try {
        $stmt = $conn->prepare(
            'SELECT u.full_name, u.email, u.role, p.node_key
             FROM users u LEFT JOIN user_node_permissions p ON p.user_id = u.id
             WHERE u.id = ?'
        );
        if (!$stmt || !$stmt->bind_param('i', $uid) || !$stmt->execute()) {
            throw new RuntimeException('Could not query account permissions.');
        }
        $result = $stmt->get_result();
        if (!$result) throw new RuntimeException('Could not read account permissions.');
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $error) {
        error_log('Node authorization: ' . $error->getMessage());
        dbzReject(503, 'Unable to verify account access. Contact an administrator.', $json);
    }

    $account = $rows[0] ?? null;
    if (!$account || !in_array($account['role'], ['admin', 'user'], true)) {
        $_SESSION = [];
        session_destroy();
        if ($json) dbzReject(401, 'Please sign in.', true);
        header('Location: login.php');
        exit;
    }
    $access = new DbzAccess($uid, $account['role'] === 'admin', array_filter(array_column($rows, 'node_key'), 'is_string'));

    // Keep existing non-authorization profile consumers compatible.
    $_SESSION['user_role'] = $_SESSION['role'] = $account['role'];
    $_SESSION['user_name'] = $_SESSION['full_name'] = $account['full_name'];
    $_SESSION['user_email'] = $account['email'];

    if (!$access->can($permission)) dbzReject(403, 'You do not have permission to access this module.', $json);
    return $access;
}
