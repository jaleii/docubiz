<?php
declare(strict_types=1);
require_once __DIR__ . '/node_permissions.php';

/** Reject unrecognized keys and malformed requests rather than silently granting or revoking. */
function dbzValidateNodes($input): array
{
    $allowed = dbzAssignableNodes();
    if (!is_array($input) || count($input) > count($allowed)) {
        throw new InvalidArgumentException('Invalid permission selection.');
    }
    foreach ($input as $node) {
        if (!is_string($node) || !isset($allowed[$node])) {
            throw new InvalidArgumentException('Invalid permission selection.');
        }
    }
    $nodes = array_values(array_unique($input));
    sort($nodes, SORT_STRING);
    return $nodes;
}

function dbzNodeRevision(array $nodes): string
{
    sort($nodes, SORT_STRING);
    return hash('sha256', json_encode(array_values($nodes), JSON_THROW_ON_ERROR));
}

function dbzAdminAccounts(mysqli $conn, DbzAccess $actor): array
{
    if (!$actor->can('manage_permissions')) throw new DomainException('Access denied.');
    $result = $conn->query(
        'SELECT u.id, u.full_name, u.email, u.role, p.node_key
         FROM users u LEFT JOIN user_node_permissions p ON p.user_id = u.id
         ORDER BY u.full_name, u.id, p.node_key'
    );
    if (!$result) throw new RuntimeException('Cannot load user permissions.');
    $accounts = [];
    while ($row = $result->fetch_assoc()) {
        $id = (int) $row['id'];
        if (!isset($accounts[$id])) {
            $accounts[$id] = ['id' => $id, 'full_name' => $row['full_name'], 'email' => $row['email'], 'role' => $row['role'], 'nodes' => []];
        }
        if ($row['node_key'] !== null) $accounts[$id]['nodes'][] = $row['node_key'];
    }
    $result->free();
    return array_values($accounts);
}

/** Atomic replacement, with reauthorization, optimistic stale-form detection and audit. */
function dbzSaveUserNodes(mysqli $conn, DbzAccess $actor, int $target, array $nodes, string $revision): void
{
    if (!$actor->can('manage_permissions') || $target === $actor->userId()) {
        throw new DomainException('Only an administrator may change another user’s permissions.');
    }
    $nodes = dbzValidateNodes($nodes);
    $actorId = $actor->userId();
    if (!$conn->begin_transaction()) throw new RuntimeException('Cannot start permission transaction.');
    try {
        // Lock both accounts in a consistent order, serializing edits for this target.
        $stmt = $conn->prepare('SELECT id, role FROM users WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
        if (!$stmt || !$stmt->bind_param('ii', $actorId, $target) || !$stmt->execute()) throw new RuntimeException('Cannot lock accounts.');
        $result = $stmt->get_result();
        if (!$result) throw new RuntimeException('Cannot read locked accounts.');
        $roles = [];
        while ($row = $result->fetch_assoc()) $roles[(int) $row['id']] = $row['role'];
        $stmt->close();
        if (($roles[$actorId] ?? '') !== 'admin' || ($roles[$target] ?? '') !== 'user') {
            throw new DomainException('The selected account is unavailable or protected.');
        }

        $stmt = $conn->prepare('SELECT node_key FROM user_node_permissions WHERE user_id = ? ORDER BY node_key FOR UPDATE');
        if (!$stmt || !$stmt->bind_param('i', $target) || !$stmt->execute()) throw new RuntimeException('Cannot read existing grants.');
        $result = $stmt->get_result();
        if (!$result) throw new RuntimeException('Cannot read existing grants.');
        $previous = array_column($result->fetch_all(MYSQLI_ASSOC), 'node_key');
        $stmt->close();
        if (!hash_equals(dbzNodeRevision($previous), $revision)) {
            throw new DomainException('Permissions changed in another session. Review the current selections before saving again.');
        }

        if ($previous !== $nodes) {
            $stmt = $conn->prepare('DELETE FROM user_node_permissions WHERE user_id = ?');
            if (!$stmt || !$stmt->bind_param('i', $target) || !$stmt->execute()) throw new RuntimeException('Cannot remove existing grants.');
            $stmt->close();
            if ($nodes) {
                $stmt = $conn->prepare('INSERT INTO user_node_permissions (user_id, node_key) VALUES (?, ?)');
                if (!$stmt || !$stmt->bind_param('is', $target, $node)) throw new RuntimeException('Cannot prepare new grants.');
                foreach ($nodes as $node) if (!$stmt->execute()) throw new RuntimeException('Cannot save grant.');
                $stmt->close();
            }
            $before = json_encode($previous, JSON_THROW_ON_ERROR);
            $after = json_encode($nodes, JSON_THROW_ON_ERROR);
            $stmt = $conn->prepare('INSERT INTO user_node_permission_audit (actor_user_id, target_user_id, previous_nodes, new_nodes) VALUES (?, ?, ?, ?)');
            if (!$stmt || !$stmt->bind_param('iiss', $actorId, $target, $before, $after) || !$stmt->execute()) throw new RuntimeException('Cannot audit grants.');
            $stmt->close();
        }
        if (!$conn->commit()) throw new RuntimeException('Cannot commit grants.');
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}
