<?php

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * Audit event logging and activity timeline queries.
 */
class AuditEvent
{
    /**
     * Log an audit event.
     *
     * @param int|null    $userId
     * @param int|null    $projectId
     * @param string      $action
     * @param string|null $targetType
     * @param int|null    $targetId
     * @param array|null  $metadata
     * @return void
     */
    public static function log($userId, $projectId, $action, $targetType = null, $targetId = null, $metadata = null)
    {
        $db = Database::connection();
        $stmt = $db->prepare(
            'INSERT INTO audit_events (user_id, project_id, action, target_type, target_id, metadata, ip_address, created_at) 
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            $projectId,
            $action,
            $targetType,
            $targetId,
            $metadata ? json_encode($metadata) : null,
            getClientIp(),
            date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Retrieve recent audit events for a project with actor details.
     *
     * @param int $projectId
     * @param int $limit
     * @return array
     */
    public static function getForProject($projectId, $limit = 50, $beforeId = null, $actionPrefix = null)
    {
        $db = Database::connection();
        $limit = max(1, min(200, (int)$limit));

        // Keyset pagination on id (newest first): stable even while new events arrive
        $where = 'ae.project_id = :project_id';
        if ($beforeId !== null && (int)$beforeId > 0) {
            $where .= ' AND ae.id < :before_id';
        }
        if ($actionPrefix !== null && $actionPrefix !== '') {
            $where .= ' AND ae.action LIKE :action_prefix';
        }

        $stmt = $db->prepare('
            SELECT ae.*, u.name AS user_name, u.email AS user_email
            FROM audit_events ae
            LEFT JOIN users u ON u.id = ae.user_id
            WHERE ' . $where . '
            ORDER BY ae.id DESC
            LIMIT :limit
        ');
        $stmt->bindValue(':project_id', (int)$projectId, PDO::PARAM_INT);
        if ($beforeId !== null && (int)$beforeId > 0) {
            $stmt->bindValue(':before_id', (int)$beforeId, PDO::PARAM_INT);
        }
        if ($actionPrefix !== null && $actionPrefix !== '') {
            $stmt->bindValue(':action_prefix', $actionPrefix . '%', PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
